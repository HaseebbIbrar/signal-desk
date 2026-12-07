<?php
// LinkedIn research: Bulk verify and Bulk add (one JSON array, per-row results, one bad row never blocks the others), budget "+N".
declare(strict_types=1);

use SignalDesk\Sourcing;
use SignalDesk\ValidationError;

/** A finished search (waiting for LinkedIn research) with a chosen "Candidates needed" (below the form's minimum is allowed here). */
function t_bulk_run(Sourcing $s, int $needed = 50): string
{
    $v = $s->createBrief('https://jobs.example.test/data-engineer', t_src_ad());
    $id = $v['search']['id'];
    $brief = $v['search']['brief'];
    foreach ($brief['mustHaves'] as &$m) if ($m['check'] === 'language') $m['allowUnverified'] = true;
    unset($m);
    $s->save($id, ['brief' => $brief]);
    (new \ReflectionProperty($s, 'store'))->getValue($s)->update($id, function ($x) use ($needed) { $x['needed'] = $needed; return $x; });
    $s->start($id);
    for ($i = 0; $i < 40 && $s->step($id)['search']['status'] === 'running'; $i++);
    return $id;
}

function t_bulk_raw(Sourcing $s, string $id, string $name): array
{
    foreach ((new \ReflectionProperty($s, 'store'))->getValue($s)->get($id)['candidates'] as $c) if ($c['name'] === $name) return $c;
    fail("no candidate $name");
}

test('sourcing bulk verify: one JSON array, per-row results; bad rows (unknown must-have, unknown person, not an object, no title) never block good rows; re-score + reserve moves up', function () {
    [$s] = t_src();
    $id = t_bulk_run($s, 1);
    $v = $s->view($id);
    eq('shortlist', t_src_by($v, 'Alice Janssens')['status']);
    eq('reserve', t_src_by($v, 'Gina Smets')['status']);
    $alice = t_src_by($v, 'Alice Janssens')['id'];
    $good = ['currentTitle' => 'Data Engineer', 'city' => 'Ghent, Belgium', 'employmentType' => 'permanent', 'relevantYears' => 11, 'dutchEvidence' => 'Nederlands (moedertaal)',
        'frenchEvidence' => 'Français – notions', 'skills' => ['Python', 'Airflow'], 'notes' => 'Data Engineer since 2015'];
    $rows = [
        ['personId' => $alice, 'currentCompany' => 'Acme NV', 'mustHaves' => ['Kubernetes' => 'confirmed']] + $good,               // unknown must-have
        ['personId' => 'c999'] + $good,                                                                                            // not in this search
        'hello',                                                                                                                   // not an object
        ['personId' => $alice, 'currentTitle' => '', 'currentCompany' => ''],                                                      // no title / company
        ['personId' => $alice, 'currentCompany' => 'Acme Cloud NV', 'mustHaves' => ['python' => 'not_on_profile', 'Dutch' => 'confirmed']] + $good, // good: now fails
        ['linkedinUrl' => 'https://www.linkedin.com/in/gina-smets/', 'currentCompany' => 'Remote Co', 'mustHaves' => ['Python' => 'confirmed', '5 years experience' => 'confirmed', 'Dutch' => 'confirmed']] + $good,
    ];
    $r = $s->verifyBulk($id, json_encode($rows));
    eq([false, false, false, false, true, true], array_column($r['results'], 'ok'));
    eq([1, 2, 3, 4, 5, 6], array_column($r['results'], 'row'));
    eq('Bulk verify: 2 of 6 saved', $r['message']);
    ok(str_contains($r['results'][0]['message'], 'Unknown must-have "Kubernetes"'), $r['results'][0]['message']);
    eq('Not in this search: personId "c999"', $r['results'][1]['message']);
    eq('Each row must be an object { … }.', $r['results'][2]['message']);
    ok(str_contains($r['results'][3]['message'], 'Enter the current title and company'), $r['results'][3]['message']);
    ok(str_starts_with($r['results'][4]['message'], 'Saved – Alice Janssens: verified, now excluded: Must-have not on the LinkedIn profile: Python'), $r['results'][4]['message']);
    ok(str_starts_with($r['results'][5]['message'], 'Saved – Gina Smets: verified'), $r['results'][5]['message']);
    eq('Gina Smets', $r['results'][5]['who']);
    // the same logic as one Verify form: history, change flags, rules, re-score, reserve moves up
    $a = t_bulk_raw($s, $id, 'Alice Janssens');
    eq(1, count($a['history']), 'only the good row changed her (bad rows left no trace)');
    eq(['Company changed: Acme NV → Acme Cloud NV'], $a['changes']);
    eq('excluded', $a['status']);
    eq(['Python' => 'not_on_profile', 'Dutch' => 'confirmed'], $a['live']['mustHaves'], 'stored with the brief spelling');
    ok(str_contains($a['profile'], 'French evidence: Français – notions'));
    $g = t_bulk_raw($s, $id, 'Gina Smets');
    eq('shortlist', $g['status'], 'moved up from Reserve');
    eq('verified', $g['li']['status']);
    eq(['met', 'met', 'met'], array_column($g['mustHaves'], 'status'));
    ok(Sourcing::ready($g), 'Gina is Ready for JP');
    $log = implode("\n", $s->view($id)['search']['log']);
    ok(str_contains($log, 'Moved up from Reserve: Gina Smets'), 'Notes: moved up');
    ok(str_contains($log, 'LinkedIn check: Alice Janssens – Company changed'), 'Notes: change');
    eq('verify', $r['kind']);
    ok(isset($r['searches'], $r['budget']), 'the page re-renders from the same answer');
});

test('sourcing bulk verify: "profile not found" rows, input errors (not JSON, empty, too many) refuse the whole save', function () {
    [$s] = t_src();
    $id = t_bulk_run($s);
    $alice = t_src_by($s->view($id), 'Alice Janssens')['id'];
    $r = $s->verifyBulk($id, json_encode([['personId' => $alice, 'profileNotFound' => true]]));
    eq([true], array_column($r['results'], 'ok'));
    $a = t_bulk_raw($s, $id, 'Alice Janssens');
    eq('notfound', $a['li']['status']);
    ok(in_array('Not verified on LinkedIn', $a['flags'], true));
    throws(fn () => $s->verifyBulk($id, 'not json'), ValidationError::class, 'Paste a JSON array');
    throws(fn () => $s->verifyBulk($id, '{"personId":"c1"}'), ValidationError::class, 'Paste a JSON array');
    throws(fn () => $s->verifyBulk($id, '[]'), ValidationError::class, 'empty');
    throws(fn () => $s->verifyBulk($id, json_encode(array_fill(0, 51, ['personId' => 'c1']))), ValidationError::class, 'At most 50');
    $r = $s->verifyBulk($id, json_encode([['personId' => $alice, 'currentTitle' => 'X', 'mustHaves' => ['Python' => 'yes']]]));
    ok(str_contains($r['results'][0]['message'], 'use "confirmed" or "not_on_profile"'), $r['results'][0]['message']);
});

test('sourcing bulk add: new people added and scored together; known, already-in-search, duplicate-in-batch and invalid rows refused per row with the reason', function () {
    [$s] = t_src();
    $id = t_bulk_run($s);
    $nora = ['name' => 'Nora Nieuw', 'linkedinUrl' => 'https://www.linkedin.com/in/nora-nieuw', 'currentTitle' => 'Data Engineer', 'currentCompany' => 'Datapunt NV',
        'city' => 'Gent, Belgium', 'employmentType' => 'permanent', 'relevantYears' => 8, 'dutchEvidence' => 'Nederlands (moedertaal)', 'frenchEvidence' => '',
        'skills' => ['Python', 'Airflow'], 'notes' => 'Data Engineer at Datapunt NV (2018 – now)'];
    $rows = [
        $nora,
        ['name' => 'Jan Already', 'linkedinUrl' => 'https://www.linkedin.com/in/example-person-005', 'currentTitle' => 'Data Engineer'],   // in the Atlas job
        ['name' => 'Alice Janssens', 'linkedinUrl' => 'https://www.linkedin.com/in/alice-janssens', 'currentTitle' => 'Data Engineer'],  // in this search
        ['linkedinUrl' => 'https://www.linkedin.com/in/no-name'],                                                                       // no name
        $nora,                                                                                                                          // twice in one batch
        ['name' => 'Bad Url', 'linkedinUrl' => 'https://example.com/bad'],
    ];
    $r = $s->addBulk($id, json_encode($rows));
    eq([true, false, false, false, false, false], array_column($r['results'], 'ok'));
    eq('Bulk add: 1 of 6 saved', $r['message']);
    ok(str_starts_with($r['results'][0]['message'], 'Saved – Nora Nieuw: shortlisted ('), $r['results'][0]['message']);
    eq('Already known – Already in Atlas job (Rejected)', $r['results'][1]['message']);
    eq('Already known – in this search (shortlist)', $r['results'][2]['message']);
    eq('Name is required.', $r['results'][3]['message']);
    ok(str_starts_with($r['results'][4]['message'], 'Already known – in this search'), $r['results'][4]['message']);
    eq('LinkedIn URL must be a linkedin.com/in/… link.', $r['results'][5]['message']);
    $n = t_bulk_raw($s, $id, 'Nora Nieuw');
    eq(['linkedin', 'verified'], [$n['source'], $n['li']['status']]);
    ok($n['score'] !== null, 'scored (same Claude scoring as one Add)');
    ok(str_contains($n['profile'], 'Dutch evidence: Nederlands (moedertaal)'));
    eq(1, count(array_filter($s->view($id)['candidates'], fn ($c) => $c['name'] === 'Nora Nieuw')), 'added once');
    eq('linkedin', $s->view($id)['search']['status'], 'back to waiting for LinkedIn research after scoring');
});

test('sourcing LinkedIn budget: "+N" adds N profiles opened; a total still works; anything else is refused', function () {
    [$s] = t_src();
    eq(3, $s->saveBudget('+3')['budget']['opened']);
    eq(4, $s->saveBudget('+1')['budget']['opened']);
    eq(16, $s->saveBudget(' + 12 ')['budget']['opened']);
    eq(20, $s->saveBudget('20')['budget']['opened']);
    eq(7, $s->saveBudget(7)['budget']['opened']);
    throws(fn () => $s->saveBudget('abc'), ValidationError::class, '+N');
    throws(fn () => $s->saveBudget('-3'), ValidationError::class);
    eq(7, $s->budget()['opened'], 'unchanged after a refused value');
});
