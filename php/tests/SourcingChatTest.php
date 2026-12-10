<?php
// Candidate Sourcing "Claude chat" searches: JP pastes a brief (any format), Claude reads it once, our Claude chat "Candidates
// filtering and scoring" does the research and writes its full results back with Bulk add (its score kept, ranked, top N shortlisted).
declare(strict_types=1);

use SignalDesk\AppError;
use SignalDesk\MockAtlas;
use SignalDesk\Sourcing;
use SignalDesk\SourcingRules;
use SignalDesk\SourcingStore;
use SignalDesk\ValidationError;

function t_chat_text(array $over = []): string
{
    $l = $over + ['Title' => 'Security Architect', 'Client' => 'Example MSSP NV', 'Location' => 'Gent', 'Engagement' => 'Permanent', 'Target' => '6 candidates'];
    $out = '';
    foreach ($l as $k => $v) if ($v !== null) $out .= "$k: $v\n";
    return $out . "Must: 10 years experience\nMust: French\nMust: Python\nNice: Kubernetes\nWeight: Must-haves = 40%\nWeight: Experience = 30%\n"
        . "Include: Nina Named (referred by the client)\nExclude: Xavier Skip (works at the client)\n"
        . "NEVERHACK / Thales style brief: the client builds a SOC for critical infrastructure and wants a hands-on architect.";
}

/** A Bulk add row from the chat (snake_case, every field). */
function t_chat_row(string $first, string $last, int $score, array $over = []): array
{
    $slug = strtolower("$first-$last");
    return $over + ['first_name' => $first, 'last_name' => $last, 'linkedin_url' => "https://www.linkedin.com/in/$slug", 'current_title' => 'Security Architect',
        'current_company' => "Comp $last NV", 'location' => 'Gent, Belgium', 'employment_type' => 'Permanent', 'freelance_evidence' => '', 'phone' => '+32 470 12 34 ' . sprintf('%02d', $score),
        'phone_verified' => 'Verified', 'email' => "$slug@mail.example", 'french' => 'Fluent', 'english' => 'Native', 'score' => $score,
        'score_breakdown' => ['Must-haves' => 40, 'Experience' => $score - 40], 'skills' => ['Python' => 'Yes', 'Kubernetes' => 'No'], 'in_atlas' => false, 'cv_on_file' => true,
        'gaps' => 'No cloud certificate', 'notes' => "$first: SOC architect since 2015"];
}

function t_chat_raw(Sourcing $s, string $id, string $name): array
{
    return t_src_raw($s, $id, $name);
}

test('sourcing chat brief: one paste, Claude reads it once (title, client, location, engagement, target, must-haves, weights, include / exclude); Atlas job matched; nothing runs', function () {
    [$s, , $pros, , $llm] = t_src();
    $text = t_chat_text();
    $v = $s->createChat("  $text  ");
    $x = $v['search'];
    eq('claude', $x['source']);
    eq('claude', $x['status']);
    eq('Waiting for Claude – 0 of 6 found', $x['label']);
    eq(6, $x['needed']);
    eq('permanent', $x['contract']);
    eq(['Security Architect', 'Example MSSP NV', 'Gent'], [$x['brief']['title'], $x['brief']['company'], $x['brief']['officeCity']]);
    eq(['10 years experience', 'French', 'Python'], array_column($x['brief']['mustHaves'], 'text'));
    eq([['criterion' => 'Must-haves', 'weight' => '40%'], ['criterion' => 'Experience', 'weight' => '30%']], $x['brief']['weights']);
    eq([['name' => 'Nina Named', 'linkedin' => '', 'note' => 'referred by the client']], $x['brief']['include']);
    eq('Xavier Skip', $x['brief']['exclude'][0]['name']);
    eq($text, $x['briefText'], 'the full original brief is kept');
    eq(MockAtlas::uuid('proj-1'), $x['project']['id'], 'the only open Atlas job of the client');
    eq(['french'], $x['mandatoryLangs']);
    ok($x['office'] !== null, 'office found on the map');
    eq(['sourcing_chat_brief'], $llm->purposes, 'Claude reads the brief once');
    eq([], $pros->calls, 'no Prospeo');
    eq('claude', $s->step($x['id'])['search']['status'], 'no automatic run');
    eq([], $s->running(), 'never stepped by the cron');
    eq(1, $x['known']['atlas'] ?? null, 'already-known list built for the Atlas job');
    $ev = array_values(array_filter($GLOBALS['__events'], fn ($e) => $e['type'] === 'sourcing_brief'));
    eq('claude chat', $ev[0]['kind']);
    eq('matched', $ev[0]['project']);
    // More options override what the brief says; an empty target = 50; freelance from the brief
    $o = $s->createChat($text, ['needed' => 12, 'contract' => 'freelance'])['search'];
    eq([12, 'freelance'], [$o['needed'], $o['contract']]);
    $f = $s->createChat(t_chat_text(['Engagement' => 'Freelance (6 months)', 'Target' => null]))['search'];
    eq([50, 'freelance'], [$f['needed'], $f['contract']]);
    // input errors: nothing is sent to Claude
    $n = count($llm->purposes);
    throws(fn () => $s->createChat(str_repeat('x', 50001)), ValidationError::class, 'at most 50,000 characters');
    throws(fn () => $s->createChat('too short'), ValidationError::class, 'Paste the job brief');
    throws(fn () => $s->createChat($text, ['needed' => 2]), ValidationError::class, 'Candidates needed');
    throws(fn () => $s->createChat($text, ['projectId' => MockAtlas::uuid('nope')]), ValidationError::class, 'not open');
    eq($n, count($llm->purposes));
    ok(mb_strlen($s->createChat(str_repeat('Brief line. ', 4166))['search']['briefText']) > 49000, 'up to 50,000 characters');
});

test('sourcing chat Atlas job: matched only when clear, else "not linked – choose"; choosing it later builds the already-known list and moves known people to Excluded', function () {
    $p = [['id' => 'a', 'name' => 'Security Architect', 'company' => 'Acme NV'], ['id' => 'b', 'name' => 'Data Engineer', 'company' => 'Acme NV'], ['id' => 'c', 'name' => 'Developer', 'company' => 'Solo NV']];
    eq('a', Sourcing::matchProject($p, 'ACME nv', 'Senior Security Architect'));
    eq(null, Sourcing::matchProject($p, 'Acme NV', 'Project Manager'), 'two jobs at the client, no title match: unsure');
    eq('c', Sourcing::matchProject($p, 'Solo NV', 'Anything'), 'the only job of that client');
    eq(null, Sourcing::matchProject($p, '', 'Security Architect'), 'no client');
    eq(null, Sourcing::matchProject($p, 'Other NV', 'Security Architect'));

    [$s] = t_src();
    $x = $s->createChat(t_chat_text(['Client' => 'Unknown Client BV']))['search'];
    eq(null, $x['project']);
    ok(in_array('Atlas job: not linked – choose it on the search page', $x['log'], true), json_encode($x['log']));
    $r = $s->addBulk($x['id'], json_encode([t_chat_row('Jan', 'Already', 91, ['linkedin_url' => 'https://www.linkedin.com/in/example-person-005/'])]));
    eq('Saved – shortlisted (91/100)', $r['results'][0]['message'], 'not known yet: no Atlas job');
    throws(fn () => $s->approve($x['id'], t_chat_raw($s, $x['id'], 'Jan Already')['id'], true), ValidationError::class, 'no Atlas job');
    throws(fn () => $s->save($x['id'], ['brief' => ['title' => 'X']]), AppError::class, 'cannot change');
    $v = $s->save($x['id'], ['projectId' => MockAtlas::uuid('proj-1')]);
    eq('Security Architect', $v['search']['project']['name']);
    eq(1, $v['search']['known']['atlas']);
    eq('excluded', t_src_by($v, 'Jan Already')['status']);
    eq('Already in Atlas job (Rejected)', t_src_by($v, 'Jan Already')['why']);
    ok((bool) preg_grep('~^Atlas job linked by ~', $v['search']['log']));
});

test('sourcing chat research page: "Waiting for Claude" oldest first with the full brief, target, Atlas job and already-known list; Start research / Research done', function () {
    [$s] = t_src();
    $t0 = time();
    $s->now = fn () => $t0;
    $a = $s->createChat(t_chat_text())['search']['id'];
    $s->now = fn () => $t0 + 60;
    $b = $s->createChat(t_chat_text(['Title' => 'SOC Analyst']))['search']['id'];
    $q = $s->researchQueue();
    eq([$a, $b], array_column($q['claude'], 'id'), 'oldest first');
    eq([], $q['searches'], 'not in the LinkedIn research list');
    $w = $q['claude'][0];
    eq(t_chat_text(), $w['briefText']);
    eq(6, $w['needed']);
    eq('Security Architect', $w['project']['name']);
    eq('Waiting for Claude – 0 of 6 found', $w['label']);
    $jan = array_values(array_filter($w['known'], fn ($k) => $k['reason'] === 'Already in Atlas job (Rejected)'));
    eq(1, count($jan));
    eq('https://www.linkedin.com/in/example-person-005', $jan[0]['linkedin']);
    // Start research: "Claude researching since HH:MM"; no LinkedIn run is started or recorded
    $q = $s->researchStart($a);
    $since = Sourcing::brussels($t0 + 60)->format('H:i');
    eq("Claude researching since $since – 0 of 6 found", $q['claude'][0]['label']);
    eq(null, $s->runInProgress());
    throws(fn () => $s->deleteSearch($a, false), AppError::class, 'Claude is researching this search');
    // the chat's people are listed as known in this search
    $s->addBulk($a, json_encode([t_chat_row('Anna', 'Top', 92)]));
    $w = array_values(array_filter($s->researchQueue()['claude'], fn ($x) => $x['id'] === $a))[0];
    ok(in_array('https://www.linkedin.com/in/anna-top', array_column($w['known'], 'linkedin'), true));
    // Research done: Done (X of N), off the list
    $v = $s->researchDone($a);
    eq('done', $v['search']['status']);
    eq('Done (1 of 6)', $v['search']['label']);
    eq([$b], array_column($s->researchQueue()['claude'], 'id'));
    $rows = array_column($s->list()['searches'], null, 'id');
    eq('claude', $rows[$a]['source']);
    eq('Done (1 of 6)', $rows[$a]['label']);
    // the chat can still save results after Done
    eq(true, $s->addBulk($a, json_encode([t_chat_row('Late', 'Find', 70)]))['results'][0]['ok']);
});

test('sourcing chat Bulk add: the full results keep the chat\'s score (no re-scoring), top N shortlisted, rest Reserve; excluded rows, already known, named excludes, duplicates and bad rows per row', function () {
    [$s, , $pros, , $llm] = t_src();
    $id = $s->createChat(t_chat_text(), ['needed' => 5])['search']['id'];
    $rows = [
        t_chat_row('Anna', 'Top', 92), t_chat_row('Ben', 'Two', 88), t_chat_row('Carl', 'Three', 80), t_chat_row('Dina', 'Four', 75), t_chat_row('Eva', 'Five', 70),
        t_chat_row('Fred', 'Six', 60),                                                                                       // 6th: Reserve
        ['first_name' => 'Lou', 'last_name' => 'Lille', 'linkedin_url' => 'https://www.linkedin.com/in/lou-lille', 'excluded' => true, 'reason' => 'Lives in Lille (France)'],
        t_chat_row('Jan', 'Already', 95, ['linkedin_url' => 'https://www.linkedin.com/in/example-person-005']),             // in the Atlas job
        t_chat_row('Xavier', 'Skip', 90),                                                                                    // named in the brief: exclude
        t_chat_row('Nina', 'Named', 50),                                                                                     // named: include (Reserve)
        t_chat_row('Anna', 'Top', 99),                                                                                       // duplicate in the batch
        t_chat_row('Bad', 'Score', 150),
        t_chat_row('Bad', 'Phone', 70, ['phone_verified' => 'Maybe']),
        ['linkedin_url' => 'https://www.linkedin.com/in/no-name', 'score' => 50],
        ['name' => 'No Reason', 'excluded' => true],
        t_chat_row('Bad', 'Url', 60, ['linkedin_url' => 'https://example.com/me']),
    ];
    $before = $llm->purposes;
    $r = $s->addBulk($id, json_encode($rows));
    eq('Bulk add: 10 of 16 saved', $r['message']);
    $msg = array_column($r['results'], 'message');
    eq('Saved – shortlisted (92/100)', $msg[0]);
    eq('Saved – shortlisted (70/100)', $msg[4]);
    eq('Saved – Reserve (60/100)', $msg[5]);
    eq('Saved – excluded: Excluded by Claude: Lives in Lille (France)', $msg[6]);
    eq('Saved – excluded: Already in Atlas job (Rejected)', $msg[7]);
    eq('Saved – excluded: Named in the brief: exclude (works at the client)', $msg[8]);
    eq('Saved – Reserve (50/100)', $msg[9]);
    eq('Duplicate of row 1 in this save', $msg[10]);
    eq('score must be a number from 0 to 100.', $msg[11]);
    eq('phone_verified must be Verified, Unverified or None.', $msg[12]);
    eq('Give name, or first_name + last_name.', $msg[13]);
    eq('An excluded row needs a reason.', $msg[14]);
    eq('linkedin_url must be a linkedin.com/in/… link.', $msg[15]);
    eq(['Bad Score', 'Bad Phone'], [$r['results'][11]['who'], $r['results'][12]['who']]);
    eq($before, $llm->purposes, 'no Claude re-scoring');
    eq([], $pros->calls, 'no Prospeo');
    $v = $s->view($id);
    eq([5, 2, 3], [$v['search']['counts']['shortlist'], $v['search']['counts']['reserve'], $v['search']['counts']['excluded']]);
    eq('Waiting for Claude – 5 of 5 found', $v['search']['label']);
    $a = t_src_by($v, 'Anna Top');
    eq(92, $a['score']);
    eq('Must-haves: 40; Experience: 52', $a['breakdown']);
    $raw = t_chat_raw($s, $id, 'Anna Top');
    eq(['Python=Yes', 'Kubernetes=No'], $raw['skills']);
    eq(['+32 470 12 34 92', 'anna-top@mail.example', 'No cloud certificate'], [$raw['phone'], $raw['email'], $raw['chat']['gaps']]);
    eq(['Verified', 'Fluent', 'Native', false, true, 'Permanent'], [$a['phoneVerified'], $a['french'], $a['english'], $a['inAtlas'], $a['cvOnFile'], $a['employmentType']]);
    eq('French (fluent), English (native)', $a['languages']);
    eq(['Named in the brief: include'], t_src_by($v, 'Nina Named')['flags']);
    eq([], t_src_by($v, 'Anna Top')['flags'], 'a new person is never "moved up from Reserve"');
    ok(!preg_grep('~^Moved up from Reserve~', $v['search']['log']), 'no moved-up noise in Notes');
    ok(t_src_by($v, 'Jan Already')['known']);
    $raw = t_chat_raw($s, $id, 'Anna Top');
    eq([SourcingRules::emailKey('anna-top@mail.example')], $raw['emailKeys']);
    // a later save with a better person re-ranks: the 5th moves to Reserve
    $r = $s->addBulk($id, json_encode([t_chat_row('Zoe', 'Best', 97), ['name' => 'Anna Top', 'linkedin_url' => 'https://www.linkedin.com/in/anna-top', 'score' => 10]]));
    eq('Saved – shortlisted (97/100)', $r['results'][0]['message']);
    ok(str_starts_with($r['results'][1]['message'], 'Already in this search'), $r['results'][1]['message']);
    eq('reserve', t_src_by($s->view($id), 'Eva Five')['status']);
    // a rejected person makes room for the best reserve person
    $s->reject($id, t_src_by($s->view($id), 'Zoe Best')['id']);
    eq('shortlist', t_src_by($s->view($id), 'Eva Five')['status']);
    ok((bool) preg_grep('~^Moved up from Reserve: Eva Five \(70/100\) – Zoe Best was rejected$~', $s->view($id)['search']['log']), 'a real move up is logged');
    // input errors refuse the whole save
    throws(fn () => $s->addBulk($id, '{"first_name":"x"}'), ValidationError::class, 'Paste a JSON array');
    throws(fn () => $s->addBulk($id, json_encode(array_fill(0, 51, t_chat_row('A', 'B', 50)))), ValidationError::class, 'At most 50');
    // phones and emails: in the search file only, never in the audit log; deleted with the search
    $log = json_encode($GLOBALS['__events']);
    ok(!str_contains($log, '470 12 34') && !str_contains($log, 'mail.example'), 'no contact data in the audit log');
    $x = $s->excel($id);
    ok(str_contains($x['bytes'], '+32 470 12 34 92') && str_contains($x['bytes'], 'Score breakdown'), 'Excel: the chat columns');
    ok(str_contains($x['bytes'], 'NEVERHACK / Thales style brief'), 'Excel: the brief in Notes');
    $s->deleteSearch($id, false);
    throws(fn () => $s->view($id), \SignalDesk\NotFoundError::class, SourcingStore::GONE);
});

test('sourcing chat Ready for JP: shortlisted + phone Verified + employment type as the brief + mandatory French confirmed + within the distance limit', function () {
    [$s] = t_src();
    $id = $s->createChat(t_chat_text(), ['needed' => 10])['search']['id'];
    $s->addBulk($id, json_encode([
        t_chat_row('Anna', 'Ready', 90),
        t_chat_row('Ben', 'Unverified', 89, ['phone_verified' => 'Unverified']),
        t_chat_row('Carl', 'Freelance', 88, ['employment_type' => 'Freelance (own BV)', 'freelance_evidence' => 'Owner of Carl BV']),
        t_chat_row('Dina', 'Nofrench', 87, ['french' => 'Unconfirmed', 'english' => 'Unconfirmed']),
        t_chat_row('Eva', 'Far', 86, ['location' => 'Arlon, Belgium']),
        t_chat_row('Fay', 'Abroad', 85, ['location' => 'Paris, France']),
        t_chat_row('Gus', 'Noenglish', 84, ['english' => 'Unconfirmed']),                                  // English is not mandatory here
        t_chat_row('Hal', 'Nophone', 83, ['phone' => '', 'phone_verified' => 'None']),
    ]));
    $v = $s->view($id);
    eq(['Anna Ready', 'Gus Noenglish'], array_values(array_column(array_filter($v['candidates'], fn ($c) => $c['ready']), 'name')));
    eq(2, $v['search']['ready']);
    $why = fn (string $n) => implode('; ', t_src_by($v, $n)['notReady']);
    eq('phone not verified', $why('Ben Unverified'));
    eq('employment type Freelance (brief: Permanent)', $why('Carl Freelance'));
    eq('Owner of Carl BV', t_src_by($v, 'Carl Freelance')['employmentEvidence']);
    eq('French unconfirmed (mandatory)', $why('Dina Nofrench'));
    ok(preg_match('~^\d+ km from the office \(limit 120 km\)$~', $why('Eva Far')) === 1, $why('Eva Far'));
    eq('lives outside Belgium', $why('Fay Abroad'));
    eq('phone not verified', $why('Hal Nophone'));
    // freelance brief: the freelancer is the one that matches (another client: the same people under the same Atlas job would be
    // "already found in an earlier search" once the clock passes a second)
    $f = $s->createChat(t_chat_text(['Engagement' => 'Freelance', 'Client' => 'Other Client BV']), ['needed' => 5])['search']['id'];
    $s->addBulk($f, json_encode([t_chat_row('Carl', 'Freelance', 88, ['employment_type' => 'Freelance']), t_chat_row('Anna', 'Ready', 90)]));
    eq(['Carl Freelance'], array_values(array_column(array_filter($s->view($f)['candidates'], fn ($c) => $c['ready']), 'name')));
    // Excel: Ready for JP sheet first
    ok(str_contains($s->excel($id)['bytes'], 'Not ready because'), 'Excel: what is missing');
});

test('sourcing chat approve → Atlas: the imported phone and email are used first; Prospeo only for what is missing', function () {
    [$s, $atlas, $pros] = t_src(['SOURCING_WRITES' => 'on', 'ATLAS_WRITES' => 'on']);
    $id = $s->createChat(t_chat_text(), ['needed' => 5])['search']['id'];
    $s->addBulk($id, json_encode([t_chat_row('Anna', 'Top', 92), t_chat_row('Ben', 'Two', 88, ['email' => ''])]));
    $v = $s->view($id);
    $anna = t_src_by($v, 'Anna Top')['id'];
    throws(fn () => $s->approve($id, $anna, false), AppError::class, 'The imported phone and email are used (no Prospeo credits).');
    $r = $s->approve($id, $anna, true);
    eq('Anna Top is in Atlas ✓', $r['message']);
    eq(0, $pros->count('/enrich-person'), 'no Prospeo for Anna');
    $create = $atlas->writes[0][2];
    eq(['linkedin', 'email', 'phone'], array_column($create['identities'], 'type'));
    eq(['https://www.linkedin.com/in/anna-top', 'anna-top@mail.example', '+32 470 12 34 92'], array_column($create['identities'], 'value'));
    ok(str_contains($atlas->writes[2][2]['note'], 'Score: 92/100'), 'note has the chat score');
    // Ben has a phone but no email: Prospeo looks up the email only, the imported phone is kept
    $ben = t_src_by($v, 'Ben Two')['id'];
    throws(fn () => $s->approve($id, $ben, false), AppError::class, 'Prospeo looks up the missing email');
    $r = $s->approve($id, $ben, true);
    eq(1, $pros->count('/enrich-person'));
    $b = t_chat_raw($s, $id, 'Ben Two');
    eq('+32 470 12 34 88', $b['phone'], 'imported phone kept (Prospeo found another one)');
    eq('candidate.x@example.test', $b['email']);
    eq(true, t_src_by($r, 'Ben Two')['inAtlas'], 'In Atlas badge once approved');
    $log = json_encode($GLOBALS['__events']);
    ok(!str_contains($log, '470 12 34') && !str_contains($log, '@mail.example') && !str_contains($log, 'candidate.x@'), 'no contact data in the audit log');
});

test('sourcing Atlas jobs: cached 2 minutes; "↻ Refresh Atlas jobs" (fresh) reloads at once; at most 60 refreshes an hour per user', function () {
    [$s, $atlas] = t_src();
    $t0 = time();
    $s->now = fn () => $t0;
    eq(Sourcing::PROJECTS_TTL, 120);
    $n = count($s->projects());
    eq(2, $n);
    $calls = $atlas->calls;
    $s->projects();
    eq($calls, $atlas->calls, 'cached');
    $s->now = fn () => $t0 + 119;
    $s->projects();
    eq($calls, $atlas->calls, 'still cached at 1:59');
    $s->now = fn () => $t0 + 121;
    $s->projects();
    ok($atlas->calls > $calls, 'reloaded after 2 minutes');
    $calls = $atlas->calls;
    eq($n, count($s->projects(true)));
    ok($atlas->calls > $calls, 'fresh skips the cache');
    $lim = new \SignalDesk\SourcingLimiter(sys_get_temp_dir() . '/sd-lim-' . bin2hex(random_bytes(4)) . '.json');
    for ($i = 0; $i < 60; $i++) $lim->hit('jp', 'projects');
    throws(fn () => $lim->hit('jp', 'projects'), AppError::class, 'Atlas job refreshes');
    $lim->hit('other', 'projects');
});

test('sourcing candidate table: Languages = one short list of the languages the person has ("Unknown" / "Unconfirmed" left out, "–" if none)', function () {
    $l = fn (array $c) => Sourcing::languageSummary($c);
    eq('French (native), English (professional), Dutch (likely)', $l(['french' => 'Native', 'english' => 'Professional', 'dutch' => 'Likely (lives in Flanders, confirm)']));
    eq('Dutch (listed)', $l(['french' => 'Unconfirmed', 'english' => 'Unknown', 'dutch' => 'Listed on profile']));
    eq('Dutch (likely)', $l(['dutch' => 'Likely (profile in Dutch)', 'french' => 'Not confirmed', 'english' => 'None']));
    eq('French (native), English', $l(['french' => 'Native (mother tongue)', 'english' => 'Yes', 'dutch' => 'No']));
    eq('English (professional working…)', $l(['english' => 'Professional working proficiency']));
    eq('French (native)', $l(['french' => 'Native', 'english' => 'N/A', 'dutch' => '–']));
    eq('–', $l(['french' => 'Unknown', 'english' => 'unconfirmed', 'dutch' => null]));
    eq('–', $l([]));
});

test('sourcing candidate table: phone, email, skills and gaps are not sent to the page (both kinds of search) but stay in the Excel file; In Atlas / CV on file as badges', function () {
    // Claude chat search
    [$s] = t_src();
    $id = $s->createChat(t_chat_text(), ['needed' => 5])['search']['id'];
    $s->addBulk($id, json_encode([t_chat_row('Anna', 'Top', 92, ['in_atlas' => true, 'cv_on_file' => 'yes', 'skills' => 'SIEM=Yes;Splunk=No', 'gaps' => 'No CISSP yet'])]));
    $v = $s->view($id);
    $a = t_src_by($v, 'Anna Top');
    foreach (['phone', 'email', 'skills', 'gaps'] as $k) ok(!array_key_exists($k, $a), "chat: no $k on the page");
    $page = json_encode($v, JSON_UNESCAPED_UNICODE);
    foreach (['+32 470 12 34 92', 'anna-top@mail.example', 'SIEM=Yes', 'No CISSP yet'] as $x) ok(!str_contains($page, $x), "chat: '$x' not in the page data");
    eq([true, true], [$a['inAtlas'], $a['cvOnFile']]);
    eq('French (fluent), English (native)', $a['languages']);
    eq('Must-haves: 40; Experience: 52', $a['breakdown'], 'score breakdown kept for the hover');
    $x = $s->excel($id)['bytes'];
    foreach (['+32 470 12 34 92', 'anna-top@mail.example', 'SIEM=Yes', 'No CISSP yet', 'Fluent', 'Native', 'Gaps', 'Skills', 'Phone', 'Email', 'French', 'English'] as $want) {
        ok(str_contains($x, $want), "chat Excel keeps '$want'");
    }
    // automatic search
    [$s2] = t_src();
    $id2 = t_src_run($s2);
    $v2 = $s2->view($id2);
    $alice = t_src_by($v2, 'Alice Janssens');
    foreach (['phone', 'email', 'skills', 'gaps'] as $k) ok(!array_key_exists($k, $alice), "auto: no $k on the page");
    ok(is_string($alice['languages']) && $alice['languages'] !== '', 'auto: languages summary');
    ok(is_bool($alice['inAtlas']) && is_bool($alice['cvOnFile']), 'auto: badges');
    foreach ($v2['candidates'] as $c) {
        $raw = t_src_raw($s2, $id2, $c['name']);
        eq(($raw['atlasId'] ?? '') !== '' || $raw['status'] === 'approved', $c['inAtlas'], "auto: In Atlas badge for {$c['name']}");
    }
    [$s3] = t_src(['SOURCING_WRITES' => 'on', 'ATLAS_WRITES' => 'on']);
    $id3 = t_src_run($s3);
    $r3 = $s3->approve($id3, t_src_by($s3->view($id3), 'Alice Janssens')['id'], true);
    eq(true, t_src_by($r3, 'Alice Janssens')['inAtlas'], 'auto: approved = In Atlas badge');
    ok(!array_key_exists('phone', t_src_by($r3, 'Alice Janssens')), 'auto: the revealed phone is in Atlas and the Excel, not on the page');
    $x2 = $s2->excel($id2)['bytes'];
    ok(str_contains($x2, 'Skills for this job') && str_contains($x2, 'Airflow') && str_contains($x2, 'Dutch'), 'auto Excel keeps skills and Dutch');
});

test('sourcing candidate table (app.js): Actions first, LinkedIn as an icon next to the name; no Phone / Email / Skills / Gaps / French / English / Dutch / LinkedIn columns', function () {
    $js = (string) file_get_contents(__DIR__ . '/../public/assets/app.js');
    ok((bool) preg_match('~function candTable\(s, rows, chat\) \{\s*var cols = (\[.*?\]);~s', $js, $m), 'candTable columns');
    preg_match_all('~\["(\w+)", "([^"]+)"\]~', $m[1], $cols);
    eq(['Actions', 'Score', 'Name', 'Current title', 'Current company', 'Location', 'Employment type', 'Languages', 'Years exp.'], $cols[2], 'no Flags / LinkedIn status column');
    eq([1, 1], [substr_count($js, 'candTable(s, rows, false)'), substr_count($js, 'candTable(s, rows, true)')], 'both kinds of search use it');
    preg_match('~function candTable\(.*?\n    \}\n~s', $js, $fn);
    foreach (['c.phone', 'c.email', 'c.skills', 'c.gaps', 'c.french', 'c.english', 'c.dutch', 'c.flags', 'c.changes', 'c.linkedinStatus', 'Unverified'] as $no) ok(!str_contains($fn[0], $no), "the table does not show $no");
    ok(str_contains($fn[0], 'c.yearsTotal + " yrs"') && str_contains($fn[0], 'c.years + " relevant"'), 'Years: "12 yrs" / "7 relevant"');
    ok(str_contains($fn[0], 'class: "sd-s-li"') && str_contains($fn[0], 'target: "_blank"'), 'LinkedIn icon next to the name, new tab');
    $css = (string) file_get_contents(__DIR__ . '/../public/assets/extra.css');
    ok(str_contains($css, '.sd-s-cands th:nth-child(-n+3), .sd-s-cands td:nth-child(-n+3) { position: sticky;'), 'Actions, Score, Name sticky');
});

test('sourcing Years exp.: years_experience given wins; else from the earliest job start (whole years until today); else the relevant years; else none', function () {
    $now = gmmktime(12, 0, 0, 12, 10, 2026);
    eq(14, Sourcing::totalYears(['years_experience' => 14, 'years' => 6, 'profile' => "Job: A at B (2001 – now)"], $now), 'given wins');
    eq(11, Sourcing::totalYears(['profile' => "Current: Data Engineer at Acme NV\nJob: Data Engineer at Acme NV (2015 – now)\nJob: Intern at X (2016 – 2017)", 'years' => 6], $now), 'earliest start 2015');
    eq(8, Sourcing::totalYears(['profile' => "Job: Consultant at Y (2018-03 – 2021-12)\nJob: Lead at Z (2022-01 – now)"], $now), 'Atlas dates YYYY-MM');
    eq(6, Sourcing::totalYears(['profile' => "Job: Dev at Q (2019-12 – now)"], gmmktime(0, 0, 0, 11, 1, 2026)), 'Dec 2019 to Nov 2026 = 6 whole years');
    eq(9, Sourcing::totalYears(['profile' => "Earlier record, current then: X\nJob: Analyst at W (2017 – 2020)", 'live' => ['start' => '2021-05']], $now), 'older data kept after a LinkedIn check');
    eq(5, Sourcing::totalYears(['profile' => 'Current: X', 'live' => ['start' => '2021-05']], $now), 'LinkedIn check start date');
    eq(6, Sourcing::totalYears(['profile' => 'Skills: Python (2015 certificate)', 'years' => 6], $now), 'no job dates: the relevant years');
    eq(null, Sourcing::totalYears(['profile' => 'Current: X'], $now), 'nothing known: "–"');
    eq(null, Sourcing::totalYears(['profile' => "Job: X at Y (2031 – now)"], $now), 'a future date is ignored');
});

test('sourcing Years exp.: Bulk add / Bulk verify / chat Bulk add accept years_experience (relevantYears as before); page shows total + relevant; Excel has both', function () {
    [$s] = t_src();
    $s->now = fn () => gmmktime(12, 0, 0, 12, 10, 2026);
    $id = t_src_run($s);
    $v = $s->view($id);
    $alice = t_src_by($v, 'Alice Janssens');
    eq(11, $alice['yearsTotal'], 'from the Prospeo job dates (2015)');
    // Bulk verify: years_experience stored, relevantYears still accepted
    $r = $s->verifyBulk($id, json_encode([['personId' => $alice['id'], 'currentTitle' => 'Data Engineer', 'currentCompany' => 'Acme NV', 'relevantYears' => 7, 'years_experience' => 12],
        ['personId' => $alice['id'], 'currentTitle' => 'Data Engineer', 'currentCompany' => 'Acme NV', 'years_experience' => 'lots']]));
    eq(true, $r['results'][0]['ok'], json_encode($r['results'][0]));
    eq('years_experience must be a whole number of years (0 to 60).', $r['results'][1]['message']);
    eq(12, t_src_raw($s, $id, 'Alice Janssens')['years_experience']);
    $a = t_src_by($s->view($id), 'Alice Janssens');
    eq([12, 7], [$a['yearsTotal'], $a['years']], '"12 yrs" / "7 relevant"');
    // Bulk add (automatic search): years_experience + relevantYears
    [$s2] = t_src();
    $id2 = t_bulk_run($s2, 60);
    $r2 = $s2->addBulk($id2, json_encode([['name' => 'Yara Years', 'linkedinUrl' => 'https://www.linkedin.com/in/yara-years', 'currentTitle' => 'Data Engineer',
        'currentCompany' => 'Y NV', 'city' => 'Gent, Belgium', 'relevantYears' => 5, 'years_experience' => '15 yrs'],
        ['name' => 'Bad Years', 'linkedinUrl' => 'https://www.linkedin.com/in/bad-years', 'years_experience' => 99]]));
    eq(true, $r2['results'][0]['ok'], json_encode($r2['results'][0]));
    eq(false, $r2['results'][1]['ok']);
    eq(15, t_src_raw($s2, $id2, 'Yara Years')['years_experience']);
    eq(15, t_src_by($s2->view($id2), 'Yara Years')['yearsTotal']);
    // Claude chat: years_experience + relevant_years; missing = from nothing = null ("–")
    [$s3] = t_src();
    $id3 = $s3->createChat(t_chat_text(), ['needed' => 5])['search']['id'];
    $s3->addBulk($id3, json_encode([t_chat_row('Anna', 'Top', 92, ['years_experience' => 12, 'relevant_years' => 7]), t_chat_row('Ben', 'Two', 80)]));
    $v3 = $s3->view($id3);
    eq([12, 7], [t_src_by($v3, 'Anna Top')['yearsTotal'], t_src_by($v3, 'Anna Top')['years']]);
    eq([null, null], [t_src_by($v3, 'Ben Two')['yearsTotal'], t_src_by($v3, 'Ben Two')['years']]);
    $bad = $s3->addBulk($id3, json_encode([t_chat_row('Cid', 'Bad', 70, ['years_experience' => -2])]));
    eq('years_experience must be a whole number of years (0 to 60).', $bad['results'][0]['message']);
    // Excel: the total in Candidates and Ready for JP (both kinds); flags kept
    $x = $s3->excel($id3)['bytes'];
    ok(str_contains($x, 'Years of experience (total)') && str_contains($x, 'Relevant years'), 'chat Excel: total + relevant');
    $x1 = $s->excel($id)['bytes'];
    ok(str_contains($x1, 'Years of experience (total)') && str_contains($x1, 'Flags') && str_contains($x1, 'LinkedIn status'), 'auto Excel: total, flags and LinkedIn status kept');
    // the flags are still in the data (Ready for JP and the Excluded / Held back tabs use them)
    ok(array_key_exists('flags', $a) && array_key_exists('linkedinStatus', $a), 'flags still in the page data for the rules and tabs');
});

test('sourcing Years exp.: the Bulk format texts name years_experience', function () {
    $js = (string) file_get_contents(__DIR__ . '/../public/assets/app.js');
    preg_match('~function bulkFormat\(s, kind\) \{.*?\n    \}\n~s', $js, $fn);
    eq(3, substr_count($fn[0], '"  years_experience'), 'chat, verify and add format texts');
    eq(3, substr_count($fn[0], 'years_experience: '), 'and in the three examples');
});
