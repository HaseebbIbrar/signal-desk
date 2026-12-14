<?php
// BD › Trigger signals: the "Trigger signals" tab (A:S), sweep import, dedupe, 🔥 Hot, review, approve (+ lemlist), guard, nav, health.
declare(strict_types=1);

use SignalDesk\ConflictError;
use SignalDesk\ExcelDate;
use SignalDesk\Fixture;
use SignalDesk\ForbiddenWriteError;
use SignalDesk\Guard;
use SignalDesk\Health;
use SignalDesk\LemlistClient;
use SignalDesk\LemlistGuard;
use SignalDesk\MemoryBackend;
use SignalDesk\MockLemlist;
use SignalDesk\Nav;
use SignalDesk\ReadPacer;
use SignalDesk\Service;
use SignalDesk\Sheet;
use SignalDesk\TriggerSignals;
use SignalDesk\ValidationError;

const T_TODAY = '2026-12-14';

/** The mock workbook (Fixture, today = 2026-12-14) with or without the Trigger signals tab, and the service at noon that day. */
function t_trig(bool $withTab = true, array $config = [], ?LemlistClient $lemlist = null): array
{
    $tabs = Fixture::build(new DateTimeImmutable(T_TODAY));
    if (!$withTab) unset($tabs[Sheet::TRIGGERS]);
    $b = new MemoryBackend($tabs, 'TEST');
    $dir = tmpdir();
    $t = new TriggerSignals($b, $dir, $config, 'Europe/Brussels', 0, new Service($b, $dir, 'Europe/Brussels', 0), $lemlist);
    $t->now = fn () => strtotime(T_TODAY . ' 11:00:00 UTC');
    return [$b, $t, $dir];
}

function t_trig_item(TriggerSignals $t, string $company, ?string $type = null): array
{
    foreach ($t->view()['items'] as $i) if ($i['company'] === $company && ($type === null || $i['type'] === $type)) return $i;
    fail("no trigger for $company");
}

function t_trig_row(array $o = []): array
{
    return $o + ['company' => 'Nova Systems NV', 'domain' => 'https://www.nova-systems.test/about', 'trigger_type' => 'funding', 'summary' => 'Raised 12M to grow the platform team.',
        'source_url' => 'https://news.example.com/nova-funding?utm_source=x', 'source_date' => '2026-12-01', 'lag_weeks' => '6–10', 'relevance' => 'high', 'confidence' => 'Low',
        'dm_name' => 'Pat Nova', 'dm_title' => 'CTO', 'dm_linkedin' => 'linkedin.com/in/pat-nova', 'opener' => 'Congratulations on the round.'];
}

function t_trig_writes(MemoryBackend $b, ?string $sheet = null): array
{
    return array_values(array_map(fn ($w) => $w['op'] . ' ' . $w['address'], array_filter($b->writes, fn ($w) => $sheet === null || $w['sheet'] === $sheet)));
}

test('trigger signals: cards newest first, one per company + type + source URL, 🔥 Hot from the Signals tab (14 days), Act by soon / past, counts', function () {
    [$b, $t] = t_trig();
    $v = $t->view();
    eq('ok', $v['tab']);
    eq([], $v['warnings']);
    eq(['Placeholder Cloud SRL', 'Fictional Robotics BV', 'Example Logistics NV', 'Imaginary Retail Group', 'Demo Bank SA', 'Sample MSSP BV'],
        array_column($v['items'], 'company'), 'newest first: by Date found, then the later row on the tab');
    eq(1, $v['duplicates'], 'the second Fictional Robotics row (same article, ?utm_source added) is hidden');
    eq(1, count(array_filter($v['items'], fn ($i) => $i['company'] === 'Fictional Robotics BV')));
    $el = t_trig_item($t, 'Example Logistics NV');
    eq('2026-12-14', $el['hot'], 'hiring signal for Example Logistics today');
    eq(null, t_trig_item($t, 'Fictional Robotics BV')['hot'], 'no hiring signal: not hot');
    eq([true, false, '2026-12-17'], [$el['actSoon'], $el['overdue'], $el['actBy']], 'act by in 3 days: red');
    $bank = t_trig_item($t, 'Demo Bank SA');
    eq([true, true], [$bank['actSoon'], $bank['overdue']], 'act by 2 days ago');
    eq([false, false], [t_trig_item($t, 'Fictional Robotics BV')['actSoon'], t_trig_item($t, 'Fictional Robotics BV')['overdue']]);
    eq(['Jonathan Perkins', '2026-12-06 09:36'], [$bank['reviewedBy'], $bank['reviewedAt']]);
    eq(['New' => 3, 'Verified' => 1, 'Rejected' => 1, 'Approved' => 1, 'In lemlist' => 0], $v['counts']);
    eq(3, $t->newCount(), 'sub-tab badge: New items (the duplicate row is not counted twice)');
    eq(['lastDate' => '2026-12-13', 'rowsFound' => 1, 'total' => 6], array_slice($v['sweep'], 0, 3), 'Fictional Robotics duplicate (13 Dec) is hidden: Placeholder Cloud is the one trigger found that day');
    eq(TriggerSignals::TYPES, $v['types']);
    eq([], $b->writes, 'reading writes nothing');
});

test('trigger signals: the exact sheet columns A:S, the 12 trigger types and the statuses', function () {
    eq(['Date found', 'Company', 'Domain', 'Trigger type', 'Summary', 'Source URL', 'Source date', 'Lag (weeks)', 'Act by', 'Relevance', 'Confidence',
        'Decision maker name', 'Decision maker title', 'Decision maker LinkedIn', 'Opener', 'Status', 'Reviewed by', 'Reviewed at', 'Notes'], Sheet::TRIGGER_HEADERS);
    eq(19, Sheet::TRIGGER_COLS);
    eq(['New tech leader', 'Leader departure', 'Recruiter departure', 'Funding', 'Acquisition/M&A', 'Expansion/new office', 'Product launch', 'Contract win',
        'Regulatory (NIS2/DORA/other)', 'Hiring intent post', 'Team departures', 'Growth guidance'], TriggerSignals::TYPES);
    eq(['New', 'Verified', 'Rejected', 'Approved', 'In lemlist'], TriggerSignals::STATUSES);
    eq('Acquisition/M&A', TriggerSignals::type('acquisition / m&a'));
    eq(null, TriggerSignals::type('Layoffs'));
});

test('trigger signals import: creates the missing tab with its header row, appends New rows (dates, lag as text), skips duplicates, reports bad items', function () {
    [$b, $t] = t_trig(false);
    eq('missing', $t->view()['tab']);
    $r = $t->import(json_encode(['triggers' => [
        t_trig_row(),
        t_trig_row(['source_url' => 'https://news.example.com/nova-funding']), // same as the first (tracking parameter only)
        t_trig_row(['company' => 'Orbit BV', 'trigger_type' => 'Layoffs']),
        t_trig_row(['company' => 'Orbit BV', 'trigger_type' => 'Contract win', 'source_url' => 'ftp://x']),
        t_trig_row(['company' => 'Orbit BV', 'trigger_type' => 'Contract win', 'relevance' => '']),
        t_trig_row(['company' => 'Orbit BV', 'trigger_type' => 'Contract win', 'lag_weeks' => '', 'act_by' => null, 'source_date' => null, 'dm_linkedin' => '', 'summary' => '=1+1 sneaky']),
    ]]), ['email' => 'jp@example.test', 'name' => 'JP']);
    eq([2, 1, 3], [$r['added'], $r['duplicates'], $r['errors']], $r['message']);
    eq(true, $r['createdTab']);
    eq(['added', 'duplicate', 'error', 'error', 'error', 'added'], array_column($r['results'], 'status'));
    ok(str_contains($r['results'][2]['message'], 'trigger_type must be one of'), $r['results'][2]['message']);
    eq('source_url must be a web link (https://…).', $r['results'][3]['message']);
    eq('relevance must be High, Medium or Low.', $r['results'][4]['message']);
    eq('Same company, trigger type and source as item 1 in this paste.', $r['results'][1]['message']);
    eq(['addSheet ', 'writeHeader A1:S1', 'patchValues A2:S2', 'patchNumberFormat A2:S2', 'patchValues A3:S3', 'patchNumberFormat A3:S3'], t_trig_writes($b));
    $g = $b->grid[Sheet::TRIGGERS];
    eq(Sheet::TRIGGER_HEADERS, $g[0]);
    eq([ExcelDate::isoToSerial(T_TODAY), 'Nova Systems NV', 'nova-systems.test', 'Funding'], array_slice($g[1], 0, 4));
    eq([ExcelDate::isoToSerial('2026-12-01'), '6-10', ExcelDate::isoToSerial('2027-01-12'), 'High', 'Low'], array_slice($g[1], 6, 5), 'act by = source date + 6 weeks');
    eq(['https://www.linkedin.com/in/pat-nova', 'Congratulations on the round.', 'New', '', '', ''], array_slice($g[1], 13, 6));
    eq([ExcelDate::isoToSerial('2027-01-11'), '', ''], [$g[2][8], $g[2][7], $g[2][6]], 'no lag, no source date: today + 4 weeks');
    eq('=1+1 sneaky', $g[2][4], 'stored as text (the apostrophe Excel hides is gone in the mock)');
    // a second paste: everything already there
    $r2 = $t->import(json_encode([t_trig_row(['company' => 'NOVA SYSTEMS', 'trigger_type' => 'Funding'])]), ['email' => 'jp@example.test']);
    eq([0, 1], [$r2['added'], $r2['duplicates']]);
    eq('Already on the tab (row 2).', $r2['results'][0]['message']);
    eq(6, count($b->writes), 'nothing more written');
    eq([], t_trig_writes($b, Sheet::SIGNALS));
    $e = $GLOBALS['__events'];
    $imp = array_values(array_filter($e, fn ($x) => ($x['type'] ?? '') === 'trigger_import'));
    ok(count($imp) === 2 && !str_contains(json_encode($e), 'Raised 12M') && !str_contains(json_encode($e), 'pat-nova') && !str_contains(json_encode($e), 'Congratulations'), 'audit: counts only');
    eq('2026-12-14', $t->sweep()['lastDate']);
    eq([1, 0, 1, 0], array_values(array_diff_key($t->sweep()['lastImport'], ['at' => 1])), 'last import: 1 sent, 0 added, 1 already there, 0 errors');
    throws(fn () => $t->import('{"x":1}', ['email' => 'a']), ValidationError::class, 'Paste a JSON list');
    throws(fn () => $t->import(json_encode(array_fill(0, 61, t_trig_row())), ['email' => 'a']), ValidationError::class, 'At most 60');
});

test('trigger signals import: an existing tab with a different header row is never written (header or rows)', function () {
    [$b, $t] = t_trig();
    $b->grid[Sheet::TRIGGERS][0][3] = 'Type';
    ok(str_contains($t->view()['warnings'][0], 'D1 is "Type", expected "Trigger type"'));
    $r = null;
    throws(function () use ($t) { $t->import(json_encode([t_trig_row()]), ['email' => 'a']); }, ConflictError::class, 'header does not match');
    eq([], $b->writes);
    // an existing but empty tab gets its header
    [$b2, $t2] = t_trig();
    $b2->grid[Sheet::TRIGGERS] = [];
    eq('empty', $t2->view()['tab']);
    $t2->import(json_encode([t_trig_row()]), ['email' => 'a']);
    eq(['writeHeader A1:S1', 'patchValues A2:S2', 'patchNumberFormat A2:S2'], t_trig_writes($b2));
});

test('trigger signals review: Verify / Reject (reason -> Notes) write P:R / P:S of the identified row only; a moved row is refused', function () {
    [$b, $t] = t_trig();
    $user = ['email' => 'jp@example.test', 'name' => 'Jonathan Perkins'];
    $i = t_trig_item($t, 'Example Logistics NV');
    eq(2, $i['row']);
    $r = $t->review($i['row'], $i['key'], 'verify', null, $user);
    eq(['saved', 'Verified'], [$r['status'], $r['trigger']]);
    eq(['patchValues P2:R2', 'patchNumberFormat R2'], t_trig_writes($b));
    $g = $b->grid[Sheet::TRIGGERS][1];
    eq(['Verified', 'Jonathan Perkins'], [$g[15], $g[16]]);
    eq('2026-12-14 12:00', TriggerSignals::stamp($g[17]), 'Reviewed at, Brussels time');
    eq('already', $t->review($i['row'], $i['key'], 'verify', null, $user)['status']);
    throws(fn () => $t->review($i['row'], $i['key'], 'reject', '  ', $user), ValidationError::class, 'Give a reason');
    $t->review($i['row'], $i['key'], 'reject', 'Interim CIO, no budget', $user);
    eq(['Rejected', 'Rejected (2026-12-14): Interim CIO, no budget'], [$b->grid[Sheet::TRIGGERS][1][15], $b->grid[Sheet::TRIGGERS][1][18]]);
    eq('patchValues P2:S2', t_trig_writes($b)[2]);
    $bank = t_trig_item($t, 'Demo Bank SA');
    $t->review($bank['row'], $bank['key'], 'reject', 'Second reason', $user);
    $mssp = t_trig_item($t, 'Sample MSSP BV');
    throws(fn () => $t->review($mssp['row'], $mssp['key'], 'reject', 'x', $user), ConflictError::class, 'Already Approved');
    // the row moved (someone sorted the tab): refused, nothing written
    $n = count($b->writes);
    $fr = t_trig_item($t, 'Placeholder Cloud SRL');
    $e = throws(fn () => $t->review($fr['row'] + 1, $fr['key'], 'verify', null, $user), ConflictError::class, 'The sheet changed');
    eq('ROW_CHANGED', $e->errCode);
    throws(fn () => $t->review($fr['row'], 'nothexkey', 'verify', null, $user), ValidationError::class);
    eq($n, count($b->writes));
    eq([], t_trig_writes($b, Sheet::SIGNALS));
});

test('trigger signals: the decision maker (L name, M title, N LinkedIn) is saved in one write of L:N, read back; not on rejected or approved triggers', function () {
    [$b, $t] = t_trig();
    $u = ['email' => 'jp@example.test', 'name' => 'JP'];
    $p = t_trig_item($t, 'Placeholder Cloud SRL');
    throws(fn () => $t->saveDecisionMaker($p['row'], $p['key'], 'Ari', 'COO', 'https://example.com/ari', $u), ValidationError::class, 'linkedin.com');
    throws(fn () => $t->saveDecisionMaker($p['row'], $p['key'], 'Ari', 'COO', 'https://www.linkedin.com/company/x', $u), ValidationError::class);
    throws(fn () => $t->saveDecisionMaker($p['row'], $p['key'], str_repeat('a', 121), 'COO', '', $u), ValidationError::class, 'too long');
    eq([], $b->writes, 'refused before any write');
    $t->review($p['row'], $p['key'], 'verify', null, $u);
    $r = $t->saveDecisionMaker($p['row'], $p['key'], '  Robin   Example ', 'CTO', 'linkedin.com/in/robin-example/', $u);
    eq(['https://www.linkedin.com/in/robin-example', 'ready'], [$r['link'], $r['stage']]);
    eq('patchValues L' . $p['row'] . ':N' . $p['row'], t_trig_writes($b)[2]);
    $g = $b->grid[Sheet::TRIGGERS][$p['row'] - 1];
    eq(['Robin Example', 'CTO', 'https://www.linkedin.com/in/robin-example', 'Verified'], [$g[11], $g[12], $g[13], $g[15]], 'L, M, N saved; status unchanged');
    eq('ready', t_trig_item($t, 'Placeholder Cloud SRL')['stage'], 'with a LinkedIn: Ready to approve');
    $t->saveDecisionMaker($p['row'], $p['key'], '=HYPERLINK("x")', '', '', $u);
    $g = $b->grid[Sheet::TRIGGERS][$p['row'] - 1];
    eq(['=HYPERLINK("x")', '', ''], [$g[11], $g[12], $g[13]], 'a formula-looking name is written with a leading apostrophe (kept as text, not run); empty clears');
    eq('waiting', t_trig_item($t, 'Placeholder Cloud SRL')['stage'], 'LinkedIn cleared: back to Waiting for decision maker');
    $mssp = t_trig_item($t, 'Sample MSSP BV');
    throws(fn () => $t->saveDecisionMaker($mssp['row'], $mssp['key'], 'X', 'Y', 'https://www.linkedin.com/in/x', $u), ConflictError::class, 'already Approved');
    $ir = t_trig_item($t, 'Imaginary Retail Group');
    throws(fn () => $t->saveDecisionMaker($ir['row'], $ir['key'], 'X', 'Y', '', $u), ConflictError::class, 'rejected');
    ok(!str_contains(json_encode($GLOBALS['__events']), 'robin-example') && !str_contains(json_encode($GLOBALS['__events']), 'Robin'), 'audit: no names or links');
});

test('trigger signals: the two lists: Verify moves New -> Verified triggers, Back to New undoes it, Reject hides it from both; stages and the two badges', function () {
    [$b, $t] = t_trig();
    $u = ['email' => 'jp@example.test', 'name' => 'JP'];
    $stages = fn () => array_column($t->view()['items'], 'stage', 'company');
    eq(['Placeholder Cloud SRL' => 'new', 'Fictional Robotics BV' => 'new', 'Example Logistics NV' => 'new', 'Imaginary Retail Group' => 'rejected',
        'Demo Bank SA' => 'ready', 'Sample MSSP BV' => 'approved'], $stages());
    eq(['new' => 3, 'waiting' => 0, 'ready' => 1, 'approved' => 1, 'rejected' => 1], $t->view()['stages']);
    eq(['new' => 3, 'waiting' => 0], $t->badgeCounts(), 'badges: Trigger signals = New, Verified triggers = Verified without a decision maker');
    // Verify: leaves Trigger signals, shows on Verified triggers as Waiting for decision maker (no LinkedIn yet)
    $fr = t_trig_item($t, 'Fictional Robotics BV');
    eq('Verified', $t->review($fr['row'], $fr['key'], 'verify', null, $u)['trigger']);
    eq('waiting', $stages()['Fictional Robotics BV']);
    eq(['new' => 2, 'waiting' => 1], $t->badgeCounts());
    // Approve only with a decision maker LinkedIn
    throws(fn () => $t->approve($fr['row'], $fr['key'], $u), ValidationError::class, 'LinkedIn');
    // Back to New (undo the verify): P:R only, status New again
    $n = count($b->writes);
    $r = $t->review($fr['row'], $fr['key'], 'unverify', null, $u);
    eq(['saved', 'New'], [$r['status'], $r['trigger']]);
    eq(['patchValues P' . $fr['row'] . ':R' . $fr['row'], 'patchNumberFormat R' . $fr['row']], array_slice(t_trig_writes($b), $n));
    eq('new', $stages()['Fictional Robotics BV']);
    eq(['new' => 3, 'waiting' => 0], $t->badgeCounts());
    eq('already', $t->review($fr['row'], $fr['key'], 'unverify', null, $u)['status'], 'already New');
    $ir = t_trig_item($t, 'Imaginary Retail Group');
    throws(fn () => $t->review($ir['row'], $ir['key'], 'unverify', null, $u), ConflictError::class, 'Only a Verified trigger');
    $mssp = t_trig_item($t, 'Sample MSSP BV');
    throws(fn () => $t->review($mssp['row'], $mssp['key'], 'unverify', null, $u), ConflictError::class, 'Already Approved');
    throws(fn () => $t->review($fr['row'], $fr['key'], 'promote', null, $u), ValidationError::class);
    // Reject from Verified triggers: hidden from both lists (rejected stage)
    $bank = t_trig_item($t, 'Demo Bank SA');
    $t->review($bank['row'], $bank['key'], 'reject', 'Programme cancelled', $u);
    eq('rejected', $stages()['Demo Bank SA']);
    // Approve from Ready: approved stage
    $el = t_trig_item($t, 'Example Logistics NV');
    $t->review($el['row'], $el['key'], 'verify', null, $u);
    eq('ready', $stages()['Example Logistics NV'], 'verified with a LinkedIn from the sweep: Ready to approve');
    eq('Approved', $t->approve($el['row'], $el['key'], $u)['trigger']);
    eq('approved', $stages()['Example Logistics NV']);
    eq([], t_trig_writes($b, Sheet::SIGNALS));
});

test('trigger signals approve: Verified + LinkedIn needed; no campaign or LEMLIST_WRITES off = Approved (nothing sent); with a campaign = In lemlist, once', function () {
    $mock = new MockLemlist();
    $client = new LemlistClient('mock-key');
    $client->transport = $mock;
    $client->pacer = new ReadPacer(100000);
    $u = ['email' => 'jp@example.test', 'name' => 'JP'];
    // writes off, a campaign set: preview
    [$b, $t] = t_trig(true, ['LEMLIST_WRITES' => 'off'], $client);
    $t->saveSettings(['New tech leader' => 'cam_it000001', 'Regulatory (NIS2/DORA/other)' => 'cam_it000001', 'Funding' => ''], ['cam_it000001', 'cam_hr000001'], 'jp@example.test');
    eq(['New tech leader' => 'cam_it000001', 'Regulatory (NIS2/DORA/other)' => 'cam_it000001'], $t->settings()['campaigns']);
    $el = t_trig_item($t, 'Example Logistics NV');
    $e = throws(fn () => $t->approve($el['row'], $el['key'], $u), ConflictError::class, 'Verify the trigger first');
    eq('NOT_VERIFIED', $e->errCode);
    $t->review($el['row'], $el['key'], 'verify', null, $u);
    $r = $t->approve($el['row'], $el['key'], $u);
    eq('Approved', $r['trigger']);
    ok(str_contains($r['message'], 'LEMLIST_WRITES is off'), $r['message']);
    eq([], array_filter($mock->calls, fn ($c) => $c[0] === 'POST'), 'nothing sent');
    eq('already', $t->approve($el['row'], $el['key'], $u)['status']);
    // writes on: the Verified Demo Bank decision maker goes into the campaign
    [$b2, $t2] = t_trig(true, ['LEMLIST_WRITES' => 'on'], $client);
    $t2->saveSettings(['Regulatory (NIS2/DORA/other)' => 'cam_it000001'], [], 'jp@example.test');
    $bank = t_trig_item($t2, 'Demo Bank SA');
    $r2 = $t2->approve($bank['row'], $bank['key'], $u);
    eq(['In lemlist', 'Added to the lemlist campaign set for "Regulatory (NIS2/DORA/other)".'], [$r2['trigger'], $r2['message']]);
    $posts = array_values(array_filter($mock->calls, fn ($c) => $c[0] === 'POST'));
    eq(1, count($posts));
    eq(['/campaigns/cam_it000001/leads', ['deduplicate' => 'true']], [$posts[0][1], $posts[0][2]]);
    eq(['linkedinUrl' => 'https://www.linkedin.com/in/example-ict-risk', 'firstName' => 'Sam', 'lastName' => 'Regulator', 'companyName' => 'Demo Bank SA',
        'companyDomain' => 'demo-bank.test', 'jobTitle' => 'Head of ICT Risk', 'icebreaker' => 'Saw the DORA programme announcement. We place ICT risk and resilience specialists in Belgian banks.'], $posts[0][3]);
    eq('In lemlist', $b2->grid[Sheet::TRIGGERS][5][15]);
    // the same person for the same campaign on another trigger: never pushed twice
    $t2->saveSettings(['Regulatory (NIS2/DORA/other)' => 'cam_it000001', 'Funding' => 'cam_it000001'], [], 'jp@example.test');
    $fr = t_trig_item($t2, 'Fictional Robotics BV');
    $t2->saveDecisionMaker($fr['row'], $fr['key'], $fr['dmName'], $fr['dmTitle'], 'https://www.linkedin.com/in/example-ict-risk', $u);
    $t2->review($fr['row'], $fr['key'], 'verify', null, $u);
    eq('In lemlist', $t2->approve($fr['row'], $fr['key'], $u)['trigger']);
    eq(1, count(array_filter($mock->calls, fn ($c) => $c[0] === 'POST')), 'no second push');
    // no LinkedIn: refused
    $pc = t_trig_item($t2, 'Placeholder Cloud SRL');
    $t2->review($pc['row'], $pc['key'], 'verify', null, $u);
    throws(fn () => $t2->approve($pc['row'], $pc['key'], $u), ValidationError::class, 'LinkedIn');
    // no campaign for the type: Approved, nothing sent
    $t2->saveDecisionMaker($pc['row'], $pc['key'], $pc['dmName'], $pc['dmTitle'], 'https://www.linkedin.com/in/ari', $u);
    $r3 = $t2->approve($pc['row'], $pc['key'], $u);
    eq('Approved', $r3['trigger']);
    ok(str_contains($r3['message'], 'No lemlist campaign is set for "Expansion/new office"'));
    eq(1, count(array_filter($mock->calls, fn ($c) => $c[0] === 'POST')));
    ok(!str_contains(json_encode($GLOBALS['__events']), 'example-ict-risk') && !str_contains(json_encode($GLOBALS['__events']), 'DORA programme'), 'audit: no links or text');
    throws(fn () => $t2->saveSettings(['Layoffs' => 'cam_it000001'], [], 'x'), ValidationError::class, 'Unknown trigger type');
    throws(fn () => $t2->saveSettings(['Funding' => 'cam_gone0001'], ['cam_it000001'], 'x'), ValidationError::class, 'not in lemlist');
});

test('trigger signals guard: only L:N, N, P:R, P:S, A:S rows and the A1:S1 header of "Trigger signals"; the tab is the only one the app creates; lemlist add-lead rules', function () {
    eq(5, Guard::assert('values', Sheet::TRIGGERS, 'A5:S5'));
    Guard::assert('values', Sheet::TRIGGERS, 'N7');
    Guard::assert('values', Sheet::TRIGGERS, 'L7:N7');
    throws(fn () => Guard::assert('values', Sheet::TRIGGERS, 'L7:O7'), ForbiddenWriteError::class);
    Guard::assert('values', Sheet::TRIGGERS, 'P7:R7');
    Guard::assert('values', Sheet::TRIGGERS, 'P7:S7');
    Guard::assert('header', Sheet::TRIGGERS, 'A1:S1');
    throws(fn () => Guard::assert('values', Sheet::TRIGGERS, 'A1:S1'), ForbiddenWriteError::class, 'header row');
    throws(fn () => Guard::assert('header', Sheet::TRIGGERS, 'A2:S2'), ForbiddenWriteError::class, 'row 1 only');
    throws(fn () => Guard::assert('header', Sheet::HR, 'A1:U1'), ForbiddenWriteError::class);
    throws(fn () => Guard::assert('values', Sheet::TRIGGERS, 'O7'), ForbiddenWriteError::class, 'not allowed');
    throws(fn () => Guard::assert('values', Sheet::TRIGGERS, 'A5:S6'), ForbiddenWriteError::class, 'single row');
    throws(fn () => Guard::assert('clear', Sheet::TRIGGERS, 'A5:S5'), ForbiddenWriteError::class);
    throws(fn () => Guard::assert('delete', Sheet::TRIGGERS, 'A5:S5'), ForbiddenWriteError::class);
    throws(fn () => Guard::assert('values', Sheet::SIGNALS, 'A5:S5'), ForbiddenWriteError::class, 'Signals');
    Guard::assertAddSheet(Sheet::TRIGGERS);
    throws(fn () => Guard::assertAddSheet(Sheet::HR_DECISION_MAKERS), ForbiddenWriteError::class, 'never creates');
    $b = new MemoryBackend([], 'TEST');
    throws(fn () => $b->addSheet('Signals', 's'), ForbiddenWriteError::class);
    ok(in_array(Sheet::TRIGGERS, Sheet::LOOSE_NAMES, true), '"Trigger signals " with a trailing space is found too');
    eq('POST /campaigns/{id}/leads', LemlistGuard::assert('POST', '/campaigns/cam_it000001/leads', ['linkedinUrl' => 'https://www.linkedin.com/in/x', 'icebreaker' => 'Hi']));
    throws(fn () => LemlistGuard::assert('POST', '/campaigns/cam_it000001/leads', ['linkedinUrl' => 'https://www.linkedin.com/in/x', 'email' => 'a@b.c']), ForbiddenWriteError::class, 'does not take email');
    throws(fn () => LemlistGuard::assert('POST', '/campaigns/cam_it000001/leads', ['linkedinUrl' => 'https://example.com/x']), ForbiddenWriteError::class);
    throws(fn () => LemlistGuard::assert('POST', '/campaigns/cam_it000001/leads/a@b.c', ['linkedinUrl' => 'https://www.linkedin.com/in/x']), ForbiddenWriteError::class);
    throws(fn () => LemlistGuard::assert('DELETE', '/campaigns/cam_it000001/leads', []), ForbiddenWriteError::class);
});

test('trigger signals: BD sub-tabs Trigger signals + Verified triggers with their counts, routes, the screen (filters, Copy, Hot, Act by) and the Health row', function () {
    eq(['signals', 'verified', 'hr', 'triggers', 'vtriggers'], Nav::TOPS['bd'][1]);
    eq(['bd', '/bd/triggers', 'Trigger signals'], Nav::PAGES['triggers']);
    eq(['bd', '/bd/verified-triggers', 'Verified triggers'], Nav::PAGES['vtriggers']);
    eq('vtriggers', Nav::pageFor('/bd/verified-triggers'));
    $app = (string) file_get_contents(__DIR__ . '/../private/src/App.php');
    foreach (["'triggers', 'vtriggers' =>", "'triggers/count' => \$this->triggers()->badgeCounts()", "'triggers/import-bulk' =>", "'triggers/review' =>", "'triggers/decision-maker' =>", "'triggers/approve' =>", "'triggers/settings' =>",
        "\$p === 'triggers' || \$p === 'vtriggers' ? ' <span class=\"sd-sub-count\""] as $s) ok(str_contains($app, $s), $s);
    ok(!str_contains($app, "'triggers/linkedin'"), 'the old N-only route is gone');
    ok(str_contains($app, "Confirm the approval first."), 'approve needs the UI confirm');
    $js = (string) file_get_contents(__DIR__ . '/../public/assets/app.js');
    ok(preg_match('~function triggersPage\(mode\) \{.*?\n  \}\n~s', $js, $m) === 1);
    foreach (['"🔥 Hot"', '"Copy"', '"Act by "', '"Trigger type"', '"Relevance"', '"Search company…"', '"Reject…"', '"✓ Approve decision maker"', 'confirmDialog(', '/api/triggers/import-bulk',
        '"Moved to Verified triggers"', '"Moved back to Trigger signals"', '"Show rejected ("', '"↩ Back to New"', 'action: "unverify"', '"decision-maker"',
        '["pending", "Waiting + Ready to approve"]', '["waiting", "Waiting for decision maker"]', '["ready", "Ready to approve"]', '["approved", "Approved"]', '["all", "All"]',
        'if (t.dmLinkedin) acts.appendChild(act("✓ Approve decision maker"', 'tools.appendChild(V ? settings : add);'] as $s) {
        ok(str_contains($m[0], $s), "screen: $s");
    }
    ok(str_contains($js, 'else if (page === "triggers") triggersPage("new");') && str_contains($js, 'else if (page === "vtriggers") triggersPage("verified");') && str_contains($js, 'refreshTriggerCount();'));
    // Health
    [$b, $t] = t_trig();
    $row = Health::triggerChecks(['STORAGE_DIR' => tmpdir()], $t)[0];
    eq('Trigger signals: last sweep', $row[0]);
    ok(str_contains($row[2], '2026-12-13: 1 trigger(s) found') && str_contains($row[2], '6 on the tab'), $row[2]);
    [, $t0] = t_trig(false);
    eq('WARN', Health::triggerChecks(['STORAGE_DIR' => tmpdir()], $t0)[0][1]);
});
