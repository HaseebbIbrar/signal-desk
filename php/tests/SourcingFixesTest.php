<?php
// Candidate Sourcing fixes: a failed read never stops a search (and searches stopped that way resume), the Atlas search terms
// and the per-source funnel in Notes, one LinkedIn banner, the "Ready for JP" view and Excel sheet.
declare(strict_types=1);

use SignalDesk\AppError;
use SignalDesk\AtlasClient;
use SignalDesk\CreditLedger;
use SignalDesk\JsonStore;
use SignalDesk\Llm;
use SignalDesk\MockAtlas;
use SignalDesk\MockLlm;
use SignalDesk\ProspeoClient;
use SignalDesk\SharePointFiles;
use SignalDesk\Sourcing;
use SignalDesk\SourcingStore;

/** An LLM that empties the search file once, during the first scoring call (another request "replacing" it at that moment). */
final class TBlipLlm implements Llm
{
    public ?string $file = null;
    public ?string $saved = null;
    private bool $done = false;
    public function __construct(private MockLlm $inner) {}
    public function json(string $purpose, string $system, string $user, array $schema, int $maxTokens, string $effort): array
    {
        if ($purpose === 'sourcing_score' && !$this->done && $this->file !== null) {
            $this->done = true;
            $this->saved = (string) file_get_contents($this->file);
            file_put_contents($this->file, '');
        }
        return $this->inner->json($purpose, $system, $user, $schema, $maxTokens, $effort);
    }
    public function ping(): array { return $this->inner->ping(); }
    public function model(): string { return $this->inner->model(); }
}

/** t_src() with the blip LLM. @return array{0:Sourcing,1:TBlipLlm,2:string} */
function t_fix_src(): array
{
    $dir = tmpdir();
    $config = ['STORAGE_DIR' => $dir, 'WORKBOOK_BACKEND' => 'mock', 'ATLAS_BACKEND' => 'mock', 'SOURCING_WRITES' => 'off', 'ATLAS_WRITES' => 'off', 'SOURCING_SHAREPOINT' => 'off'];
    $atlas = new AtlasClient('https://mock.atlas.test', 'k');
    $atlas->transport = new MockAtlas([]);
    $atlas->sleep = fn () => null;
    $client = new ProspeoClient('test-key');
    $client->transport = new TSrcProspeo(t_src_people());
    $client->sleep = fn () => null;
    $llm = new TBlipLlm(new MockLlm(null, 0.01));
    $s = new Sourcing($config, T_SRC_USER, $llm, $client, new CreditLedger("$dir/prospeo-credits.json", 200), $atlas, null, new SharePointFiles($config), new SourcingStore("$dir/sourcing"));
    return [$s, $llm, $dir];
}

function t_fix_started(Sourcing $s): string
{
    $v = $s->createBrief('https://jobs.example.test/data-engineer', t_src_ad());
    $id = $v['search']['id'];
    $s->start($id);
    return $id;
}

test('sourcing fix 1: a search file that cannot be read for a moment is retried; the search keeps running (never "no longer exists")', function () {
    SourcingStore::$retryMs = 1;
    [$s, $llm, $dir] = t_fix_src();
    $id = t_fix_started($s);
    $llm->file = "$dir/sourcing/$id.json";
    $tries = 0;
    SourcingStore::$onRetry = function (string $file, int $try) use ($llm, &$tries) { // the other request finishes saving
        $tries++;
        if ($try >= 2 && $llm->saved !== null && filesize($file) === 0) file_put_contents($file, $llm->saved);
    };
    try {
        for ($i = 0; $i < 40 && $s->step($id)['search']['status'] === 'running'; $i++);
    } finally {
        SourcingStore::$onRetry = null;
    }
    ok($tries >= 2, 'the read was retried');
    $v = $s->view($id);
    eq('linkedin', $v['search']['status'], 'finished normally');
    eq(null, $v['search']['error']);
    ok(!array_filter($v['search']['log'], fn ($l) => str_contains($l, 'no longer exists')), 'no "no longer exists" in Notes');
});

test('sourcing fix 1: still unreadable during a step = SEARCH_BUSY, the search is NOT stopped; the next step carries on', function () {
    SourcingStore::$retryMs = 1;
    [$s, $llm, $dir] = t_fix_src();
    $id = t_fix_started($s);
    $llm->file = "$dir/sourcing/$id.json";
    $e = null;
    for ($i = 0; $i < 40; $i++) {
        try {
            if ($s->step($id)['search']['status'] !== 'running') break;
        } catch (AppError $x) {
            $e = $x;
            break;
        }
    }
    ok($e !== null, 'the step reported the busy file');
    eq('SEARCH_BUSY', $e->errCode);
    file_put_contents("$dir/sourcing/$id.json", $llm->saved); // the other request's save lands
    $v = $s->view($id);
    eq('running', $v['search']['status'], 'not stopped');
    eq(null, $v['search']['error']);
    for ($i = 0; $i < 40 && $s->step($id)['search']['status'] === 'running'; $i++);
    eq('linkedin', $s->view($id)['search']['status'], 'carried on and finished');
    // a really missing file is still "no longer exists"
    throws(fn () => (new SourcingStore("$dir/sourcing"))->get('s20260101000000abcd'), \SignalDesk\NotFoundError::class, 'no longer exists');
});

test('sourcing fix 1: searches stopped with "This search no longer exists." resume (cron and page) from where they were', function () {
    SourcingStore::$retryMs = 1;
    [$s, , , $dir] = t_src();
    $id = t_src_run($s);
    $store = new SourcingStore("$dir/sourcing");
    $lose = fn (string $phase) => $store->update($id, function ($x) use ($phase) {
        $x['status'] = 'failed';
        $x['error'] = SourcingStore::GONE;
        $x['phase'] = $phase;
        $x['progress']['log'][] = 'Stopped: ' . SourcingStore::GONE;
        return $x;
    });
    // the cron (running()) resumes it
    $lose('score');
    eq([$id], $s->running());
    $x = $store->get($id);
    eq(['running', null, 'score'], [$x['status'], $x['error'], $x['phase']]);
    eq(Sourcing::RESUMED, end($x['progress']['log']));
    for ($i = 0; $i < 40 && $s->step($id)['search']['status'] === 'running'; $i++);
    eq('linkedin', $s->view($id)['search']['status'], 'back to waiting for LinkedIn research, with what it had');
    // opening the page resumes it too; "done" goes back through "finish"
    $lose('done');
    $v = $s->view($id);
    eq('running', $v['search']['status']);
    eq('finish', $v['search']['phase']);
    // other stops are left alone
    $store->update($id, function ($x) { $x['status'] = 'failed'; $x['error'] = 'Prospeo: key refused'; return $x; });
    eq([], $s->resumeLost());
    eq('failed', $s->view($id)['search']['status']);
});

test('sourcing fix 1: JSON storage never writes an empty file (invalid UTF-8 is replaced)', function () {
    $f = tmpdir() . '/x.json';
    JsonStore::write($f, ['name' => "Caf\xE9 Bad"]);
    ok(filesize($f) > 0, 'not empty');
    $d = JsonStore::read($f, null);
    ok(is_array($d) && str_starts_with($d['name'], 'Caf'), 'readable');
});

test('sourcing fix 2: Atlas search terms split combined titles; known people are skipped before reading; funnel per source in Notes', function () {
    eq(['cloud engineer', 'devops engineer'], Sourcing::atlasTerms(['titles' => ['Cloud Engineer / DevOps Engineer'], 'title' => 'Cloud Engineer / DevOps Engineer']));
    eq(['cloud engineer', 'devops engineer', 'platform engineer'], Sourcing::atlasTerms(['titles' => ['Cloud/DevOps Engineer', 'Platform Engineer'], 'title' => '']));
    eq(['cloud engineer', 'devops engineer'], Sourcing::atlasTerms(['titles' => [], 'title' => 'Senior Cloud & DevOps Engineer'], ['senior']));
    eq(['r&d engineer'], Sourcing::atlasTerms(['titles' => ['R&D Engineer'], 'title' => '']), '"&" inside a word stays');
    $hits = [['personId' => 'a'], ['personId' => 'b'], ['personId' => 'c'], ['personId' => 'd']];
    eq([['a', 'd'], 2], Sourcing::atlasPick($hits, ['id' => ['b' => 'Already in Atlas job (Applied)', 'c' => 'x']], 5));
    eq([['a'], 2], Sourcing::atlasPick($hits, ['id' => ['b' => 1, 'c' => 1]], 1));
    // funnel: before and after each rule, in rule order
    $c = fn (string $st, string $why = '') => ['source' => 'atlas', 'status' => $st, 'why' => $why];
    $s = ['progress' => ['atlasFunnel' => ['index' => 3171, 'matched' => 57, 'known' => 9, 'read' => 48]], 'candidates' => array_merge(
        array_fill(0, 3, $c('shortlist')), [$c('reserve')], array_fill(0, 30, $c('excluded', 'Must-have not visible on the profile: Kubernetes')),
        array_fill(0, 5, $c('excluded', 'Lives 140 km from the office (limit 120 km)')), array_fill(0, 2, $c('excluded', 'Lives outside Belgium (Netherlands)')),
        array_fill(0, 4, $c('excluded', 'Score 50 below the minimum (60)')), array_fill(0, 3, $c('held', 'Held back: works at client (ML6)')),
        [['source' => 'prospeo', 'status' => 'shortlist', 'why' => '']])];
    eq('Atlas funnel (final): title index 3171 → matching title 57 → already known (skipped) −9 → read 48 → profiles 48 → Lives outside Belgium −2 → 46'
        . ' → Too far from the office (over 120 km) −5 → 41 → Works at a client (held back) −3 → 38 → Must-have not visible on the profile: Kubernetes −30 → 8'
        . ' → Score below the minimum (60) −4 → 4 → qualified 4 (shortlist 3, reserve 1)', Sourcing::funnel($s, 'atlas', 'Atlas funnel (final)'));
    // a real run logs the Prospeo and Atlas funnels in Notes
    [$src] = t_src();
    $id = t_src_run($src);
    $log = implode("\n", $src->view($id)['search']['log']);
    ok(preg_match('~Prospeo funnel \(final\): profiles \d+ → Already known .* → qualified \d+ \(shortlist \d+, reserve \d+\)~u', $log) === 1, $log);
    ok(str_contains($log, 'Atlas funnel (final): profiles 0 → qualified 0'), 'Atlas line even when nothing came from Atlas');
});

test('sourcing fix 3: one source of truth for LinkedIn: a run in progress = banner "running since HH:MM – N of M verified", no "not started"', function () {
    [$s] = t_src();
    $now = t_mon(17);
    $s->now = fn () => $now;
    $id = t_src_run($s);
    $v = $s->view($id)['search'];
    eq(null, $v['linkedin']['banner'], 'waiting: no banner');
    // JP's "Start LinkedIn research now" without a trigger: an honest waiting message
    $r = $s->startLinkedIn($id);
    ok(str_starts_with((string) $r['message'], 'LinkedIn research: Waiting'), (string) $r['message']);
    // the hourly watch-mode task starts researching it
    $s->researchStart($id);
    $v = $s->view($id)['search'];
    $hm = Sourcing::brussels($now)->format('H:i');
    eq("LinkedIn research running since $hm – 0 of {$v['verification']['shortlist']} verified", $v['linkedin']['banner']);
    eq("Running since $hm", $v['linkedin']['text']);
    ok(str_starts_with($v['label'], 'LinkedIn research running – '), $v['label']);
    eq(null, $s->startLinkedIn($id)['message'], 'no "not started" message while it runs');
    // the run file alone (the task's run) also counts, even if the search's own state still says waiting
    [$s2, , , $dir2] = t_src();
    $s2->now = fn () => $now;
    $id2 = t_src_run($s2);
    JsonStore::write("$dir2/linkedin-run.json", ['startedAt' => $now - 600, 'finishedAt' => null, 'search' => $id2, 'sessionUrl' => null, 'via' => 'task']);
    $hm2 = Sourcing::brussels($now - 600)->format('H:i');
    eq("LinkedIn research running since $hm2 – 0 of " . $s2->view($id2)['search']['verification']['shortlist'] . ' verified', $s2->view($id2)['search']['linkedin']['banner']);
});

test('sourcing fix 4+5: "Ready for JP" = shortlisted + verified on LinkedIn + no open "check on LinkedIn" flag; first tab and first Excel sheet', function () {
    $c = fn (array $x) => $x + ['status' => 'shortlist', 'li' => ['status' => 'verified', 'at' => '2026-12-07'], 'flags' => []];
    ok(Sourcing::ready($c([])));
    ok(Sourcing::ready($c(['status' => 'approved'])), 'approved (in Atlas) stays');
    ok(Sourcing::ready($c(['flags' => ['Unverified – confirm on call: Dutch', 'Freelance status unclear', 'Works at client – held back']])), 'other flags may stay');
    ok(!Sourcing::ready($c(['flags' => ['Unverified – check on LinkedIn: Kubernetes']])), 'open LinkedIn check');
    ok(!Sourcing::ready($c(['flags' => ['Location unverified']])), 'unverified location');
    ok(!Sourcing::ready($c(['li' => null])), 'not verified');
    ok(!Sourcing::ready($c(['li' => ['status' => 'notfound']])), 'profile not found');
    ok(!Sourcing::ready($c(['status' => 'reserve'])), 'reserve');
    // in a search: verify Alice with Dutch evidence -> ready; the others are not yet
    [$s] = t_src();
    $id = t_src_run($s);
    eq(0, $s->view($id)['search']['ready']);
    $a = t_src_by($s->view($id), 'Alice Janssens');
    $s->verify($id, $a['id'], ['title' => 'Data Engineer', 'company' => 'Acme NV', 'location' => 'Ghent, Belgium', 'employment' => 'permanent', 'years' => '11',
        'skills' => 'Python, Airflow', 'dutch' => 'Nederlands (moedertaal)']);
    $v = $s->view($id);
    eq(1, $v['search']['ready']);
    eq(['Alice Janssens'], array_column(array_values(array_filter($v['candidates'], fn ($x) => $x['ready'])), 'name'));
    ok(count(array_filter($v['candidates'], fn ($x) => $x['status'] === 'shortlist')) > 1, 'All shortlisted still lists everyone');
    // Excel: "Ready for JP" is the first sheet, with the same rule
    $x = $s->excel($id)['bytes'];
    ok(strpos($x, '<sheet name="Ready for JP"') < strpos($x, '<sheet name="Candidates"'), 'first sheet');
    $a1 = strpos($x, 'xl/worksheets/sheet1.xml<?xml');
    $b1 = strpos($x, "PK\x03\x04", $a1);
    $sheet1 = substr($x, $a1, $b1 - $a1);
    eq(1, substr_count($sheet1, '<row ') - 1);
    ok(str_contains($sheet1, '>Alice Janssens<'));
    ok(str_contains($x, 'Ready for JP'), 'in Notes too');
});
