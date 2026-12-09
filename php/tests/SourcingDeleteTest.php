<?php
// Candidate Sourcing "Delete search": removes the search file, its dashboard row, lock files and run pointer; refused while a step
// or LinkedIn research runs; "keep as already known" (default off) feeds the next search's already-known list for the same Atlas job.
declare(strict_types=1);

use SignalDesk\AppError;
use SignalDesk\JsonStore;
use SignalDesk\NotFoundError;
use SignalDesk\Sourcing;
use SignalDesk\SourcingStore;

test('sourcing delete search: file, dashboard row, lock files and run pointer go; other searches and index.json stay valid; a racing save never brings the row back; audit has ids only', function () {
    [$s, , , $dir] = t_src();
    $id1 = t_src_run($s);
    $s->now = fn () => time() + 120;
    $id2 = t_src_run($s);
    $sd = "$dir/sourcing";
    $old = (new SourcingStore($sd))->get($id1);
    touch("$sd/$id1.c1.approve.lock");
    JsonStore::write("$dir/linkedin-run.json", ['startedAt' => time() - 7200, 'finishedAt' => time() - 3600, 'search' => $id1]);
    $date = substr($old['createdAt'], 0, 10);

    $r = $s->deleteSearch($id1, false);
    eq($id1, $r['deleted']);
    eq(0, $r['kept']);
    eq("Deleted 'Data Engineer – Example MSSP NV' ($date).", $r['message']);
    foreach (["$id1.json", "$id1.json.lock", "$id1.step.lock", "$id1.c1.approve.lock"] as $f) ok(!is_file("$sd/$f"), "$f removed");
    $index = json_decode((string) file_get_contents("$sd/index.json"), true);
    ok(is_array($index), 'index.json is still valid JSON');
    eq([$id2], array_keys($index), 'only the deleted row is gone');
    eq([$id2], array_column($s->list()['searches'], 'id'));
    eq($id2, $s->view($id2)['search']['id'], 'the other search still opens');
    eq(null, JsonStore::read("$dir/linkedin-run.json", null)['search']);
    throws(fn () => $s->view($id1), NotFoundError::class, SourcingStore::GONE);
    throws(fn () => $s->deleteSearch($id1, false), NotFoundError::class, SourcingStore::GONE);
    ok(!in_array($id1, array_column($s->researchQueue()['searches'], 'id'), true), 'no longer on the LinkedIn research page');
    ok(!in_array($id1, $s->running(), true), 'never stepped by the cron');
    // a save that read the search just before the delete and writes its dashboard row just after: the row stays gone
    $index = new \ReflectionMethod(SourcingStore::class, 'index');
    $index->invoke(new SourcingStore($sd), $old);
    eq([$id2], array_keys(JsonStore::read("$sd/index.json", [])));
    // audit: who, which id, when; no names, URLs or emails
    $ev = array_values(array_filter($GLOBALS['__events'], fn ($e) => $e['type'] === 'sourcing_delete'));
    eq(1, count($ev));
    eq(['type', 'time', 'user', 'search', 'keepKnown', 'kept'], array_keys($ev[0]));
    eq($id1, $ev[0]['search']);
    eq(false, $ev[0]['keepKnown']);
});

test('sourcing delete search: refused while a step runs or LinkedIn research is in progress ("Stop or wait for the LinkedIn run first"); nothing is removed', function () {
    [$s, , , $dir] = t_src();
    $id = t_src_run($s);
    $sd = "$dir/sourcing";
    $still = function () use ($s, $sd, $id) {
        ok(is_file("$sd/$id.json"), 'search file kept');
        eq([$id], array_column($s->list()['searches'], 'id'), 'dashboard row kept');
    };
    // a step holds the search's step lock
    $fh = fopen("$sd/$id.step.lock", 'c');
    flock($fh, LOCK_EX);
    try {
        throws(fn () => $s->deleteSearch($id, false), AppError::class, 'This search is running a step right now. Stop or wait for the LinkedIn run first');
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    $still();
    // the hourly LinkedIn task is working on this search (run file only)
    JsonStore::write("$dir/linkedin-run.json", ['startedAt' => time(), 'finishedAt' => null, 'search' => $id]);
    throws(fn () => $s->deleteSearch($id, false), AppError::class, 'LinkedIn research is in progress on this search. Stop or wait for the LinkedIn run first.');
    $still();
    // "Start research" on the research page
    $s->researchStart($id);
    throws(fn () => $s->deleteSearch($id, true), AppError::class, 'Stop or wait for the LinkedIn run first');
    $still();
    eq(0, count(array_filter($GLOBALS['__events'], fn ($e) => $e['type'] === 'sourcing_delete')), 'no audit entry for a refused delete');
    eq([], glob("$sd/known-*.json"), 'a refused delete keeps nobody');
    // stopped ("Waiting for LinkedIn research" off): now it can go
    $s->setResearch($id, false);
    eq($id, $s->deleteSearch($id, false)['deleted']);
    eq([], $s->list()['searches']);
});

test('sourcing delete search: "keep as already known" off = the next search for the same Atlas job does not know these people', function () {
    [$s, , , $dir] = t_src();
    $id1 = t_src_run($s);
    $s->addResearch($id1, ['name' => 'Lena Linked', 'linkedin' => 'https://www.linkedin.com/in/lena-linked', 'company' => 'Data Co', 'title' => 'Data Engineer', 'location' => 'Ghent, Belgium']);
    $s->deleteSearch($id1, false);
    eq([], glob("$dir/sourcing/known-*.json"));
    $s->now = fn () => time() + 120;
    $id2 = t_src_run($s);
    $v = $s->view($id2);
    eq(0, $v['search']['known']['earlier'], 'nothing from the deleted search');
    foreach (['Alice Janssens', 'Bob Visser'] as $n) ok(!str_starts_with((string) t_src_by($v, $n)['why'], 'Already found'), $n . ': ' . t_src_by($v, $n)['why']);
    eq('Already in Atlas job (Rejected)', t_src_by($v, 'Jan Already')['why'], 'the Atlas job itself is still read live');
    ok(str_contains($s->addResearch($id2, ['name' => 'Lena Linked', 'linkedin' => 'https://www.linkedin.com/in/lena-linked', 'company' => 'Data Co', 'title' => 'Data Engineer', 'location' => 'Ghent, Belgium'])['message'], 'Lena Linked'), 'Lena can be added again');
});

test('sourcing delete search: "keep as already known" on = names, LinkedIn URLs and hashed emails kept per Atlas job; the next search excludes them and the add form refuses them', function () {
    [$s, , , $dir] = t_src();
    $id1 = t_src_run($s);
    $s->addResearch($id1, ['name' => 'Lena Linked', 'linkedin' => 'https://www.linkedin.com/in/lena-linked', 'company' => 'Data Co', 'title' => 'Data Engineer', 'location' => 'Ghent, Belgium']);
    (new SourcingStore("$dir/sourcing"))->update($id1, function ($x) {
        $e = Sourcing::candidate(['source' => 'prospeo', 'name' => 'Eli Mail', 'company' => 'Mail NV']);
        $e['id'] = 'c91';
        $e['email'] = 'Eli.Mail@Example.test';
        $x['candidates'][] = $e;
        return $x;
    });
    $old = (new SourcingStore("$dir/sourcing"))->get($id1);
    $n = count($old['candidates']);
    $r = $s->deleteSearch($id1, true);
    eq($n, $r['kept']);
    ok(str_ends_with($r['message'], ": $n people kept as \"already known\" for this Atlas job."), $r['message']);
    $files = glob("$dir/sourcing/known-*.json");
    eq(1, count($files));
    $raw = (string) file_get_contents($files[0]);
    ok(!str_contains(strtolower($raw), 'eli.mail@example.test'), 'emails are stored hashed only');
    $kept = $s->keptKnown((string) $old['project']['id']);
    eq($n, count($kept['people']));
    eq(['name', 'company', 'linkedin', 'atlasId', 'emailKeys', 'search', 'searchId', 'createdAt'], array_keys($kept['people'][0]), 'identifiers only (no profile, notes or scores)');
    eq([], $s->keptKnown('another-atlas-job')['people'], 'per Atlas job');
    $ev = array_values(array_filter($GLOBALS['__events'], fn ($e) => $e['type'] === 'sourcing_delete'));
    eq([true, $n], [$ev[0]['keepKnown'], $ev[0]['kept']]);

    $s->now = fn () => time() + 120;
    $id2 = t_src_run($s);
    $v = $s->view($id2);
    $date = substr($old['createdAt'], 0, 10);
    eq("Already found in deleted search Data Engineer – Example MSSP NV on $date", t_src_by($v, 'Alice Janssens')['why']);
    eq('excluded', t_src_by($v, 'Bob Visser')['status']);
    ok($v['search']['known']['earlier'] >= $n - 1, 'counted as earlier searches');
    throws(fn () => $s->addResearch($id2, ['name' => 'Lena L.', 'linkedin' => 'https://be.linkedin.com/in/Lena-Linked/?trk=public']), AppError::class, 'Already known – Already found in deleted search Data Engineer');
    $known = (new SourcingStore("$dir/sourcing"))->get($id2)['known'];
    ok(Sourcing::knownReason($known, ['name' => 'X Y', 'emailKeys' => [\SignalDesk\SourcingRules::emailKey('eli.mail@example.test')]]) !== null, 'matched on the hashed email');
    $w = array_values(array_filter($s->researchQueue()['searches'], fn ($x) => $x['id'] === $id2))[0];
    ok(in_array('https://www.linkedin.com/in/lena-linked', array_column($w['known'], 'linkedin'), true), 'the research page lists them (names + URLs)');
    // a search without an Atlas job keeps nobody
    (new SourcingStore("$dir/sourcing"))->update($id2, function ($x) { $x['project'] = null; return $x; });
    eq(0, $s->deleteSearch($id2, true)['kept']);
    eq($n, count($s->keptKnown((string) $old['project']['id'])['people']), 'list unchanged');
});
