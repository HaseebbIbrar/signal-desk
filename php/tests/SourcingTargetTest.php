<?php
// Candidate Sourcing update (Dec 2026): A the "Candidates needed" target (shortlist = top N, Reserve, move-up, "only N found"),
// B no repeats across searches for the same Atlas job, C the LinkedIn task trigger, D the live LinkedIn check of every candidate.
// Uses the fakes from SourcingTest.php (t_src, t_pp, t_src_run, t_src_by).
declare(strict_types=1);

use SignalDesk\AppError;
use SignalDesk\Sourcing;
use SignalDesk\SourcingRules;
use SignalDesk\SourcingStore;

const T_TASK_ID = 'trig_01TestTaskId';
const T_TASK_TOKEN = 'sk-ant-oat01-TEST-not-a-real-token-000000';

/** Monday 7 Dec 2026, $h:00 Brussels (UTC+1). */
function t_mon(int $h, int $day = 7): int
{
    return gmmktime($h - 1, 0, 0, 12, $day, 2026);
}

/** 25 qualified people per Prospeo page: the first 5 also list Airflow (score 80), the rest 75. */
function t_many(int $n): array
{
    return array_map(fn ($i) => t_pp("q$i", "Person $i", 'Data Engineer', "Co $i", 'Ghent', 'Belgium', 2015, $i <= 5 ? 'Python, Airflow' : 'Python'), range(1, $n));
}

/** Records every call to the routine API and answers with the next status. */
final class TSrcTask
{
    public array $calls = [];
    public function __construct(public array $statuses = [200]) {}
    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $this->calls[] = [$method, $url, $headers, json_decode((string) $body, true)];
        $st = count($this->statuses) > 1 ? array_shift($this->statuses) : $this->statuses[0];
        return ['status' => $st, 'headers' => [], 'body' => $st === 200 ? '{"type":"routine_fire","session_url":"https://claude.ai/code/session_01TEST"}' : '{"type":"error"}'];
    }
}

/** A sourcing service with the LinkedIn task configured, at a fixed time. */
function t_src_task(int $now, array $statuses = [200], ?array $people = null): array
{
    $r = t_src(['LINKEDIN_TASK_ID' => T_TASK_ID, 'LINKEDIN_TASK_TOKEN' => T_TASK_TOKEN], $people);
    $r[0]->now = fn () => $now;
    $task = new TSrcTask($statuses);
    $r[0]->task->transport = $task;
    return [$r[0], $task, $r[3]];
}

function t_status(array $view): array
{
    $n = [];
    foreach ($view['candidates'] as $c) $n[$c['status']][] = $c['name'];
    return $n;
}

test('sourcing target: "Candidates needed" (5-200, default 50, editable in the brief); Prospeo stops paging at N; shortlist = top N, the rest in Reserve', function () {
    [$s, , $pros] = t_src([], t_many(80));
    $v = $s->createBrief('https://jobs.example.test/x', t_src_ad());
    eq(50, $v['search']['needed']);
    throws(fn () => $s->save($v['search']['id'], ['needed' => 4]), AppError::class, 'from 5 to 200');
    throws(fn () => $s->save($v['search']['id'], ['needed' => 201]), AppError::class, 'from 5 to 200');
    throws(fn () => $s->createBrief('', t_src_ad(), 'x'), AppError::class, 'from 5 to 200');
    $id = t_src_run($s, ['needed' => 10]);
    $v = $s->view($id);
    eq(1, $pros->count('/search-person'), 'one page (25 qualified) is enough for 10');
    $st = t_status($v);
    eq(10, count($st['shortlist']));
    eq(15, count($st['reserve']));
    foreach (['Person 1', 'Person 2', 'Person 3', 'Person 4', 'Person 5'] as $n) ok(in_array($n, $st['shortlist'], true), "$n (score 80) is on the shortlist");
    eq('10 of 10 found (Atlas 0, Prospeo 25, LinkedIn 0; 15 in reserve)', $v['search']['progress']['text']);
    ok(str_starts_with($v['search']['label'], 'Waiting for LinkedIn research – 10 of 10 found'), $v['search']['label']);
    ok(in_array('Target reached: 25 qualified for 10 places, no more Prospeo pages', $v['search']['log'], true));
    // LinkedIn discovery stops at N (verification still to do)
    throws(fn () => $s->addResearch($id, ['name' => 'New Person', 'linkedin' => 'https://www.linkedin.com/in/new-person', 'location' => 'Gent']), AppError::class, 'Target reached');
    eq(true, $s->researchQueue()['searches'][0]['targetReached']);
    // Excel: Ready for JP (nobody verified yet) first, Candidates = the 10, Reserve sheet = the other 15
    $x = $s->excel($id)['bytes'];
    $sheet = function (int $n) use ($x): string {
        $a = strpos($x, "xl/worksheets/sheet$n.xml<?xml");
        $b = strpos($x, "PK\x03\x04", $a);
        return substr($x, $a, $b === false ? null : $b - $a);
    };
    eq(0, substr_count($sheet(1), '<row ') - 1, 'Ready for JP: nobody verified on LinkedIn yet');
    eq(10, substr_count($sheet(2), '<row ') - 1);
    eq(15, substr_count($sheet(3), '<row ') - 1);
    ok(!str_contains($sheet(2), '>' . $st['reserve'][0] . '<'), 'a reserve person is not in the Candidates sheet');
    ok(str_contains($sheet(3), '>' . $st['reserve'][0] . '<'), 'but in the Reserve sheet');
    ok(str_contains($x, '<sheet name="Reserve"'), 'Reserve sheet');
});

test('sourcing target: a reject moves the best reserve person up (logged in Notes); minimum score from Settings', function () {
    [$s] = t_src([], t_many(30));
    $id = t_src_run($s, ['needed' => 10]);
    $first = t_src_by($s->view($id), 'Person 1');
    $v = $s->reject($id, $first['id']);
    $st = t_status($v);
    eq(10, count($st['shortlist']));
    eq(14, count($st['reserve']));
    $moved = array_values(array_filter($v['search']['log'], fn ($l) => str_starts_with($l, 'Moved up from Reserve: ')));
    eq(1, count($moved));
    ok(str_ends_with($moved[0], '– Person 1 was rejected'), $moved[0]);
    $name = preg_replace('~^Moved up from Reserve: (.+?) \(.*$~', '$1', $moved[0]);
    eq('shortlist', t_src_by($v, $name)['status']);
    ok((bool) array_filter(t_src_by($v, $name)['flags'], fn ($f) => str_starts_with($f, 'Moved up from Reserve')), 'flagged');
    // minimum score: 76 -> only the five 80s qualify
    [$s2] = t_src([], t_many(30));
    $s2->saveSettings(['clients' => ['ML6'], 'distanceKm' => 120, 'maxClaudeEur' => 1, 'maxProspeoCredits' => 8, 'minScore' => 76]);
    $id2 = t_src_run($s2, ['needed' => 10]);
    $v2 = $s2->view($id2);
    eq(5, count(t_status($v2)['shortlist']));
    eq('Score 75 below the minimum (76)', t_src_by($v2, 'Person 6')['why']);
});

test('sourcing target: sources exhausted below N -> "Finished – only N found" with the main reasons in Notes', function () {
    [$s] = t_src();
    $id = t_src_run($s);
    $v = $s->setResearch($id, false); // no LinkedIn research for this search
    eq('done', $v['search']['status']);
    eq('Finished – only 3 found', $v['search']['label']);
    $line = array_values(array_filter($v['search']['log'], fn ($l) => str_starts_with($l, 'Finished – only 3 found. All sources are exhausted. Most people were removed by: ')));
    eq(1, count($line), json_encode($v['search']['log']));
    eq('Off (no LinkedIn research for this search)', $v['search']['linkedin']['text']);
    $rows = $s->list()['searches'];
    eq('Finished – only 3 found', $rows[0]['label']);
    eq('Too far from the office (over 120 km)', Sourcing::reasonKey('Lives 190 km from the office (limit 120 km)'));
    eq('Must-have not visible on the profile: Dutch', Sourcing::reasonKey('Must-have not visible on the profile: Dutch'));
    eq('Freelancer / self-employed: permanent search', Sourcing::reasonKey('Freelancer / self-employed ("freelance" in the title or headline): permanent search'));
});

test('sourcing no repeats: a second search for the same Atlas job excludes everyone found before (every source, any status) and everyone in the Atlas job; nothing is spent on them', function () {
    [$s, , $pros, $dir, $llm] = t_src();
    $id1 = t_src_run($s);
    $s->addResearch($id1, ['name' => 'Lena Linked', 'linkedin' => 'https://www.linkedin.com/in/lena-linked', 'company' => 'Data Co', 'title' => 'Data Engineer', 'location' => 'Ghent, Belgium']);
    // an Atlas-pool person and a person known only by email in the first search
    (new SourcingStore("$dir/sourcing"))->update($id1, function ($x) {
        $a = Sourcing::candidate(['source' => 'atlas', 'atlasId' => '0b0b0b0b-0000-4000-8000-000000000001', 'name' => 'Ann Atlas', 'company' => 'Pool NV']);
        $a['id'] = 'c90';
        $a['status'] = 'rejected';
        $e = Sourcing::candidate(['source' => 'prospeo', 'name' => 'Eli Mail', 'company' => 'Mail NV']);
        $e['id'] = 'c91';
        $e['status'] = 'approved';
        $e['email'] = 'Eli.Mail@Example.test';
        $x['candidates'][] = $a;
        $x['candidates'][] = $e;
        return $x;
    });
    $before = count($llm->purposes);
    $s->now = fn () => time() + 120;
    $id2 = t_src_run($s);
    $v = $s->view($id2);
    eq(11, count($v['candidates']));
    foreach ($v['candidates'] as $c) {
        eq('excluded', $c['status'], $c['name']);
        ok(str_starts_with($c['why'], 'Already '), $c['why']);
        eq(null, $c['score'], 'never scored');
    }
    $date = substr($s->view($id1)['search']['createdAt'], 0, 10);
    eq("Already found in search Data Engineer – Example MSSP NV on $date", t_src_by($v, 'Alice Janssens')['why']);
    eq("Already found in search Data Engineer – Example MSSP NV on $date", t_src_by($v, 'Bob Visser')['why'], 'excluded people too');
    eq('Already in Atlas job (Rejected)', t_src_by($v, 'Jan Already')['why']);
    eq(['sourcing_brief'], array_slice($llm->purposes, $before), 'no Claude scoring for known people');
    eq(0, $pros->count('/enrich-person'));
    eq(11, $v['search']['known']['excluded']);
    eq(1, $v['search']['known']['atlas']);
    ok((bool) preg_grep('~^Excluded as already known: 11 \(earlier searches \d+, in Atlas job 1\)$~', $v['search']['log']), json_encode($v['search']['log']));
    eq('Finished – only 0 found', $s->setResearch($id2, false)['search']['label']);
    // every source: Atlas pool (by Atlas id), LinkedIn (by URL), email; and the add form refuses them
    $s->setResearch($id2, true);
    $known = (new SourcingStore("$dir/sourcing"))->get($id2)['known'];
    ok(str_starts_with((string) Sourcing::knownReason($known, ['atlasId' => '0b0b0b0b-0000-4000-8000-000000000001', 'name' => 'Someone Else']), 'Already found in search'), 'Atlas id');
    ok(Sourcing::knownReason($known, ['name' => 'X Y', 'emailKeys' => [SourcingRules::emailKey('eli.mail@example.test ')]]) !== null, 'email (case and spaces ignored)');
    throws(fn () => $s->addResearch($id2, ['name' => 'Lena L.', 'linkedin' => 'https://be.linkedin.com/in/Lena-Linked/?trk=public']), AppError::class, 'Already known – Already found in search Data Engineer');
    $w = array_values(array_filter($s->researchQueue()['searches'], fn ($x) => $x['id'] === $id2))[0];
    ok(in_array('https://www.linkedin.com/in/lena-linked', array_column($w['known'], 'linkedin'), true), 'the research page lists earlier people (names + URLs)');
});

test('sourcing no repeats: matching on the LinkedIn /in/ slug, then name (accents, case) + current company, then email', function () {
    $k = Sourcing::NO_KNOWN;
    foreach (SourcingRules::keys(['linkedin' => 'https://www.linkedin.com/in/zoe-muller-123/', 'name' => 'Zoë Müller', 'company' => 'Acme NV']) as $key) {
        [$t, $v] = explode(':', $key, 2);
        $k[$t][$v] = 'r1';
    }
    $k['em'][SourcingRules::emailKey('Someone@Example.test')] = 'r2';
    eq('r1', Sourcing::knownReason($k, ['linkedin' => 'http://BE.linkedin.com/in/Zoe-Muller-123?trk=abc', 'name' => 'Other']));
    eq('r1', Sourcing::knownReason($k, ['linkedin' => '', 'name' => 'ZOE MULLER', 'company' => 'acme']));
    eq(null, Sourcing::knownReason($k, ['linkedin' => '', 'name' => 'Zoe Muller', 'company' => 'Other Company']), 'same name, other company');
    eq('r2', Sourcing::knownReason($k, ['name' => 'Nobody', 'email' => ' someone@example.test']));
    eq(null, Sourcing::knownReason($k, ['name' => 'Nobody', 'email' => '']));
    eq('', SourcingRules::emailKey(''));
});

test('sourcing LinkedIn trigger: Start search fires the task once in working hours (exact request); never twice while a run is in progress; outside hours it waits', function () {
    [$s, $task, $dir] = t_src_task(t_mon(10));
    $id = t_src_run($s);
    eq(1, count($task->calls));
    [$m, $url, $headers, $body] = $task->calls[0];
    eq('POST', $m);
    eq('https://api.anthropic.com/v1/claude_code/routines/' . T_TASK_ID . '/fire', $url);
    eq(['Authorization: Bearer ' . T_TASK_TOKEN, 'anthropic-version: 2026-10-21', 'Content-Type: application/json'], $headers);
    eq(['text' => "Research search $id: Data Engineer - Example MSSP NV, 50 candidates needed. Then continue with any other waiting searches."], $body);
    $v = $s->view($id);
    eq('running', $v['search']['linkedin']['state']);
    eq('Running since 10:00', $v['search']['linkedin']['text']);
    eq('https://claude.ai/code/session_01TEST', $v['search']['linkedin']['sessionUrl']);
    // a second search while the run is in progress: no second POST
    $id2 = t_src_run($s);
    eq(1, count($task->calls));
    eq('Waiting (another search is being researched)', $s->view($id2)['search']['linkedin']['text']);
    $r = $s->startLinkedIn($id2);
    eq(1, count($task->calls));
    eq('LinkedIn research: Waiting (another search is being researched)', $r['message']);
    // the run finishes ("Research done" on the first search): the waiting search starts the task once more
    $s->researchDone($id);
    eq(2, count($task->calls));
    ok(str_starts_with($task->calls[1][3]['text'], "Research search $id2: "), 'fired for the next waiting search');
    // after 3 hours without "Research done" the run no longer counts as in progress
    $s->now = fn () => t_mon(13) + 60;
    eq(null, $s->runInProgress());
    // outside working hours (Saturday, or Monday 18:00) nothing is sent
    foreach ([gmmktime(9, 0, 0, 12, 12, 2026), t_mon(18), t_mon(8)] as $t) {
        [$s3, $task3] = t_src_task($t);
        $id3 = t_src_run($s3);
        eq(0, count($task3->calls));
        eq('Waiting (outside working hours)', $s3->view($id3)['search']['linkedin']['text']);
    }
    ok(Sourcing::workingHours(t_mon(9)) && Sourcing::workingHours(t_mon(17) + 3599) && !Sourcing::workingHours(t_mon(18)), 'weekdays 09:00-18:00 Brussels');
    // the token is never logged or stored with the search
    ok(!str_contains(json_encode($GLOBALS['__events']), T_TASK_TOKEN), 'not in the audit log');
    foreach (glob("$dir/sourcing/*.json") ?: [] as $f) ok(!str_contains((string) file_get_contents($f), T_TASK_TOKEN), 'not in ' . basename($f));
});

test('sourcing LinkedIn trigger errors: 401/403/404 not connected, 429 queued, 400 paused, others not started; never retried; the search itself never fails', function () {
    foreach ([401 => 'Not started (LinkedIn task not connected, check the token)', 403 => 'Not started (LinkedIn task not connected, check the token)',
        404 => 'Not started (LinkedIn task not connected, check the token)', 429 => 'Waiting (Too many runs this hour, queued)', 400 => 'Not started (Task is paused)',
        500 => 'Not started (LinkedIn task could not be started (HTTP 500))'] as $code => $text) {
        [$s, $task] = t_src_task(t_mon(11), [$code]);
        $id = t_src_run($s);
        eq(1, count($task->calls), "HTTP $code: one POST, no automatic retry");
        $v = $s->view($id);
        eq($text, $v['search']['linkedin']['text'], "HTTP $code");
        eq('linkedin', $v['search']['status'], 'the Atlas/Prospeo search finished normally');
        eq(null, $s->runInProgress());
    }
    // not configured: never calls out
    [$s] = t_src();
    $s->now = fn () => t_mon(11);
    $id = t_src_run($s);
    eq('Waiting – LinkedIn research picks this up within ~5 min (weekdays 09:00–18:00)', $s->view($id)['search']['linkedin']['text'], 'not set up: waiting, not an error');
    eq('waiting', $s->view($id)['search']['linkedin']['state']);
    // a 429 is queued: only JP's button tries again (one POST per click)
    [$s, $task] = t_src_task(t_mon(11), [429, 200]);
    $id = t_src_run($s);
    eq('LinkedIn research started.', $s->startLinkedIn($id)['message']);
    eq(2, count($task->calls));
});

test('sourcing LinkedIn check: the verify form updates values, flags changes, re-applies every rule and re-scores; failures are replaced from Reserve', function () {
    [$s, , , , $llm] = t_src([], t_many(30));
    $id = t_src_run($s, ['needed' => 10]);
    $v = $s->view($id);
    $p1 = t_src_by($v, 'Person 1');
    eq('Not verified', $p1['linkedinStatus']);
    $calls = count($llm->purposes);
    // still fine: new title, moved within Belgium, years from the job dates
    $r = $s->verify($id, $p1['id'], ['linkedin' => 'https://www.linkedin.com/in/person-1', 'title' => 'Senior Data Engineer', 'company' => 'Co 1', 'start' => '2021-03',
        'location' => 'Antwerp, Belgium', 'employment' => 'permanent', 'years' => '9', 'dutch' => 'Profile in Dutch', 'skills' => 'Python, Airflow', 'notes' => '']);
    $a = t_src_by($r, 'Person 1');
    eq('shortlist', $a['status']);
    eq('Verified ' . gmdate('Y-m-d'), $a['linkedinStatus']);
    eq(['Title changed: Data Engineer → Senior Data Engineer', 'Moved to Antwerp', 'Relevant years: 11 → 9'], $a['changes']);
    eq(9, $a['years']);
    eq('Senior Data Engineer', $a['title']);
    ok($a['distanceKm'] > 40, 'distance from the new city');
    eq($calls + 1, count($llm->purposes), 'scored again by Claude');
    $store = (new \ReflectionProperty($s, 'store'))->getValue($s);
    $raw = array_values(array_filter($store->get($id)['candidates'], fn ($c) => $c['name'] === 'Person 1'))[0];
    eq(['Data Engineer', 'Co 1', 'Ghent, Belgium'], [$raw['history'][0]['title'], $raw['history'][0]['company'], $raw['history'][0]['location']], 'old values kept in the history');
    // now at a client -> held back; now freelance -> excluded; moved abroad -> excluded. Each is replaced from Reserve.
    foreach ([['Person 2', ['title' => 'Data Engineer', 'company' => 'ML6', 'location' => 'Ghent, Belgium', 'employment' => 'permanent'], 'held', 'Held back: works at client (ML6)', 'Company changed: Co 2 → ML6'],
        ['Person 3', ['title' => 'Freelance Data Engineer', 'company' => 'Self-employed', 'location' => 'Ghent', 'employment' => 'freelance'], 'excluded', 'Freelancer / self-employed (LinkedIn check): permanent search', 'Now freelance'],
        ['Person 4', ['title' => 'Data Engineer', 'company' => 'Co 4', 'location' => 'Paris, France', 'employment' => 'permanent'], 'excluded', 'Lives outside Belgium (France)', 'Moved to Paris']] as [$who, $in, $status, $why, $change]) {
        $c = t_src_by($s->view($id), $who);
        $r = $s->verify($id, $c['id'], $in);
        $x = t_src_by($r, $who);
        eq($status, $x['status'], $who);
        eq($why, $x['why'], $who);
        ok(in_array($change, $x['changes'], true), json_encode($x['changes']));
        ok((bool) preg_grep('~^Moved up from Reserve: .+ – after the LinkedIn check of ' . $who . '$~', $r['search']['log']), "$who replaced from Reserve");
        eq(10, count(t_status($r)['shortlist']), 'still 10 on the shortlist');
    }
    // profile not found: kept, flagged
    $c = t_src_by($s->view($id), 'Person 5');
    $r = $s->verify($id, $c['id'], ['notFound' => '1']);
    eq('shortlist', t_src_by($r, 'Person 5')['status']);
    eq('Not found', t_src_by($r, 'Person 5')['linkedinStatus']);
    throws(fn () => $s->verify($id, $c['id'], ['title' => 'X', 'linkedin' => 'https://example.com/x']), AppError::class, 'linkedin.com/in/');
    throws(fn () => $s->verify($id, t_src_by($s->view($id), 'Person 3')['id'], ['title' => 'X']), AppError::class, 'Only shortlisted');
    ok(str_starts_with($s->view($id)['search']['verification']['text'], 'LinkedIn: 1 of 10 verified (1 not found), 0 new found'), $s->view($id)['search']['verification']['text']);
});

test('sourcing done state: "Done" only when N is reached and every shortlisted person is verified or not found; the daily profile budget stops a run, the next day resumes', function () {
    [$s, $task] = t_src_task(t_mon(10), [200], t_many(30));
    $id = t_src_run($s, ['needed' => 10]);
    eq('linkedin', $s->view($id)['search']['status']);
    // daily budget used: the run stops, nothing else is opened, no new run today
    $s->saveBudget(100);
    eq(null, $s->runInProgress());
    $q = $s->researchQueue();
    eq('profiles opened today: 100 of 100', $q['budget']['text']);
    ok(str_starts_with($q['searches'][0]['linkedin']['text'], 'Waiting (daily LinkedIn profile budget used up (100 of 100)'), $q['searches'][0]['linkedin']['text']);
    throws(fn () => $s->verify($id, $q['searches'][0]['verify'][0]['id'], ['notFound' => true]), AppError::class, 'Daily LinkedIn profile budget used up');
    $r = $s->startLinkedIn($id);
    eq('LinkedIn research: Waiting (daily LinkedIn profile budget used up)', $r['message']);
    eq(1, count($task->calls));
    // next day: the budget is new, the next run resumes the same search
    $s->now = fn () => t_mon(10, 8);
    eq(0, $s->budget()['opened']);
    eq('LinkedIn research started.', $s->startLinkedIn($id)['message']);
    eq(2, count($task->calls));
    $s->researchStart($id);
    ok($s->runInProgress() !== null, 'Start research marks the run in progress');
    // verify the shortlist one by one (highest score first); done after the last one
    for ($i = 0; $i < 40; $i++) {
        $w = $s->researchQueue()['searches'];
        if (!$w || !$w[0]['verify']) break;
        $c = $w[0]['verify'][0];
        eq('linkedin', $s->view($id)['search']['status'], 'not done while someone is unverified');
        $s->verify($id, $c['id'], $i % 4 === 3 ? ['notFound' => true] : ['title' => $c['title'], 'company' => $c['company'], 'location' => $c['location'], 'employment' => 'permanent']);
    }
    $v = $s->view($id);
    eq('done', $v['search']['status']);
    eq('Done – 10 of 10 found', $v['search']['label']);
    eq('Done', $v['search']['linkedin']['text']);
    eq(0, $v['search']['verification']['open']);
    // a reject now moves an unverified reserve person up: back to waiting for the LinkedIn check
    $first = array_values(array_filter($v['candidates'], fn ($c) => $c['status'] === 'shortlist'))[0];
    $v = $s->reject($id, $first['id']);
    eq('linkedin', $v['search']['status']);
    ok(in_array('Back to "Waiting for LinkedIn research": 1 shortlisted people to verify', $v['search']['log'], true), json_encode(array_slice($v['search']['log'], -3)));
});
