<?php
// Candidate Sourcing: places + distance, the hard rules, must-have gates, scoring (never invented), Approve → Atlas
// (guard, one push per approval, resume after an error), the Excel file, SharePoint upload, the LinkedIn research queue.
declare(strict_types=1);

use SignalDesk\AppError;
use SignalDesk\AtlasClient;
use SignalDesk\AtlasConflict;
use SignalDesk\AtlasGuard;
use SignalDesk\BePlaces;
use SignalDesk\CreditLedger;
use SignalDesk\ForbiddenWriteError;
use SignalDesk\MockAtlas;
use SignalDesk\MockLlm;
use SignalDesk\ProspeoClient;
use SignalDesk\SharePointFiles;
use SignalDesk\SharePointGuard;
use SignalDesk\Sourcing;
use SignalDesk\SourcingLimiter;
use SignalDesk\SourcingRules;
use SignalDesk\SourcingStore;
use SignalDesk\XlsxWriter;

const T_SRC_USER = 'mock.user@swooscale.example';

/** One fake Prospeo person (search-person result shape). */
function t_pp(string $id, string $name, string $title, string $company, ?string $city, ?string $country, int $since, string $skills, ?string $slug = null, string $headline = ''): array
{
    return ['person' => ['person_id' => $id, 'full_name' => $name, 'linkedin_url' => $slug === '' ? null : 'https://www.linkedin.com/in/' . ($slug ?? strtolower(str_replace(' ', '-', $name))),
        'current_job_title' => $title, 'headline' => $headline, 'location' => ['city' => $city, 'country' => $country],
        'job_history' => [['title' => $title, 'company_name' => $company, 'start_year' => $since, 'current' => true]], 'skills' => $skills === '' ? [] : explode(', ', $skills)],
        'company' => ['name' => $company]];
}

/** The people the fake Prospeo finds: one per rule. */
function t_src_people(): array
{
    return [
        t_pp('p1', 'Alice Janssens', 'Data Engineer', 'Acme NV', 'Ghent', 'Belgium', 2015, 'Python, Airflow, SQL'),
        t_pp('p2', 'Bob Visser', 'Data Engineer', 'Dutch Data BV', 'Rotterdam', 'Netherlands', 2014, 'Python'),
        t_pp('p3', 'Carl Lambert', 'Data Engineer', 'Lux Data', 'Arlon', 'Belgium', 2012, 'Python'),
        t_pp('p4', 'Dana Peeters', 'Freelance Data Engineer', 'Self-employed', 'Antwerp', 'Belgium', 2013, 'Python'),
        t_pp('p5', 'Eve Maes', 'Data Engineer', 'ML6', 'Ghent', 'Belgium', 2016, 'Python'),
        t_pp('p6', 'Frank Wouters', 'Co-founder & Data Engineer', 'Wouters Data', 'Brussels', 'Belgium', 2010, 'Python'),
        t_pp('p7', 'Gina Smets', 'Data Engineer', 'Remote Co', null, null, 2017, 'Python'),
        t_pp('p8', 'Hugo Claes', 'Data Engineer', 'Java Shop', 'Leuven', 'Belgium', 2012, 'Java, Scala'),
        t_pp('p9', 'Ivy Goossens', 'Junior Data Engineer', 'Start NV', 'Mechelen', 'Belgium', 2024, 'Python'),
        t_pp('p10', 'Jan Already', 'Data Engineer', 'Example Company 05', 'Ghent', 'Belgium', 2015, 'Python', 'example-person-005'),
        t_pp('p11', 'Kim Earlier', 'Data Engineer', 'Old Search NV', 'Ghent', 'Belgium', 2015, 'Python', 'kim-earlier'),
        t_pp('p12', 'Alice Janssens', 'Data Engineer', 'Acme NV', 'Ghent', 'Belgium', 2015, 'Python', ''), // duplicate of p1 (name + company)
    ];
}

/** Fake Prospeo transport: search (25 per page), suggestions, enrich. Records every call. */
final class TSrcProspeo
{
    public array $calls = [];
    public function __construct(public array $people) {}
    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $b = json_decode((string) $body, true) ?: [];
        $this->calls[] = [$path, $b];
        $ok = fn (array $d) => ['status' => 200, 'headers' => [], 'body' => json_encode($d)];
        if ($path === '/search-suggestions') return $ok(['error' => false, 'location_suggestions' => [['name' => 'Belgium', 'type' => 'COUNTRY']]]);
        if ($path === '/search-person') {
            $page = (int) ($b['page'] ?? 1);
            $rows = array_slice($this->people, ($page - 1) * 25, 25);
            if (!$rows) return ['status' => 400, 'headers' => [], 'body' => json_encode(['error' => true, 'error_code' => 'NO_RESULTS'])];
            return $ok(['error' => false, 'free' => false, 'results' => $rows, 'pagination' => ['current_page' => $page, 'total_page' => (int) ceil(count($this->people) / 25), 'total_count' => count($this->people)]]);
        }
        if ($path === '/enrich-person') {
            return $ok(['error' => false, 'free_enrichment' => false, 'person' => ['email' => ['status' => 'VERIFIED', 'email' => 'candidate.' . ($b['data']['person_id'] ?? 'x') . '@example.test'],
                'mobile' => ['status' => 'VERIFIED', 'mobile' => '+32 470 11 22 33']]]);
        }
        return ['status' => 404, 'headers' => [], 'body' => '{}'];
    }
    public function count(string $path): int
    {
        return count(array_filter($this->calls, fn ($c) => $c[0] === $path));
    }
}

/** A Sourcing service on fakes. @return array{0:Sourcing,1:MockAtlas,2:TSrcProspeo,3:string,4:MockLlm} */
function t_src(array $cfg = [], ?array $people = null): array
{
    $dir = tmpdir();
    $config = $cfg + ['STORAGE_DIR' => $dir, 'WORKBOOK_BACKEND' => 'mock', 'ATLAS_BACKEND' => 'mock', 'SOURCING_WRITES' => 'off', 'ATLAS_WRITES' => 'off', 'SOURCING_SHAREPOINT' => 'off'];
    $atlasMock = new MockAtlas([]);
    $atlasMock->projectCandidates[MockAtlas::uuid('proj-1')] = [['personId' => MockAtlas::uuid('person-5'), 'stage' => 'Rejected', 'rejectedAt' => '2026-11-01T10:00:00Z']];
    $atlas = new AtlasClient('https://mock.atlas.test', 'k');
    $atlas->transport = $atlasMock;
    $atlas->sleep = fn () => null;
    $pros = new TSrcProspeo($people ?? t_src_people());
    $client = new ProspeoClient('test-key');
    $client->transport = $pros;
    $client->sleep = fn () => null;
    $llm = new MockLlm(null, 0.01);
    $s = new Sourcing($config, T_SRC_USER, $llm, $client, new CreditLedger("$dir/prospeo-credits.json", 200), $atlas, null, new SharePointFiles($config), new SourcingStore("$dir/sourcing"));
    return [$s, $atlasMock, $pros, $dir, $llm];
}

function t_src_ad(string $extra = ''): string
{
    return "Title: Data Engineer\nCompany: Example MSSP NV\nOffice: Gent\nSearch: Data Engineer, Data Ingenieur\nMust: Python\nMust: 5 years experience\nMust: Dutch\nNice: Airflow\n$extra"
        . "Permanent role in our Ghent office with two office days a week. You build data pipelines for our customers and work in a small, friendly team of engineers.";
}

/** Brief -> edits (Dutch may be unverified) -> start -> steps until done. */
function t_src_run(Sourcing $s, array $edit = []): string
{
    $v = $s->createBrief('https://jobs.example.test/data-engineer', t_src_ad());
    $id = $v['search']['id'];
    $brief = $v['search']['brief'];
    foreach ($brief['mustHaves'] as &$m) if ($m['check'] === 'language') $m['allowUnverified'] = true;
    unset($m);
    $limits = $edit['limits'] ?? null;
    unset($edit['limits']);
    $s->save($id, $edit + ['brief' => $brief]);
    if ($limits) (new \ReflectionProperty($s, 'store'))->getValue($s)->update($id, function ($x) use ($limits) { $x['limits'] = $limits; return $x; });
    $s->start($id);
    for ($i = 0; $i < 40; $i++) {
        $st = $s->step($id)['search']['status'];
        if ($st !== 'running') break;
    }
    return $id;
}

function t_src_by(array $view, string $name): array
{
    foreach ($view['candidates'] as $c) if ($c['name'] === $name) return $c;
    fail("no candidate $name");
}

/** The stored candidate (every field; the page view leaves out phone, email, skills and gaps). */
function t_src_raw(Sourcing $s, string $id, string $name): array
{
    foreach ((new \ReflectionProperty($s, 'store'))->getValue($s)->get($id)['candidates'] as $c) if ($c['name'] === $name) return $c;
    fail("no candidate $name");
}

test('sourcing places: Belgian towns (NL/FR/EN names, postcodes), regions, countries, straight-line km', function () {
    $gent = BePlaces::find('Ghent, Flemish Region, Belgium');
    ok($gent !== null && $gent['region'] === 'F', 'Ghent is in Flanders');
    eq('F', BePlaces::find('Gent')['region']);
    eq('B', BePlaces::find('Brussels Metropolitan Area')['region']);
    eq('W', BePlaces::find('Liège')['region']);
    eq('W', BePlaces::find('Luik')['region']);
    ok(BePlaces::find('9000') !== null, 'postcode');
    eq('F', BePlaces::region('Flemish Region, Belgium'));
    eq(null, BePlaces::find('Remote'));
    eq('Netherlands', BePlaces::country('Rotterdam, South Holland, Netherlands'));
    eq('Belgium', BePlaces::country('Leuven, Belgium'));
    $km = BePlaces::km($gent, BePlaces::find('Brussel'));
    ok($km > 40 && $km < 60, "Gent-Brussel is about 50 km, got $km");
    ok(BePlaces::km($gent, BePlaces::find('Arlon')) > 180, 'Arlon is far from Gent');
});

test('sourcing rules: employment markers (freelance, interim, founder, own BV) and client match', function () {
    eq('freelance', SourcingRules::employment('Freelance Data Engineer', '', 'X', 'Dana Peeters')[0]);
    eq('freelance', SourcingRules::employment('Data Engineer', 'Zelfstandige consultant', 'X', 'A B')[0]);
    eq('interim', SourcingRules::employment('Interim IT Manager', '', 'X', 'A B')[0]);
    eq('founder', SourcingRules::employment('Co-founder & CTO', '', 'X', 'A B')[0]);
    eq('own_company', SourcingRules::employment('Consultant', '', 'Wouters Consulting BV', 'Frank Wouters')[0]);
    eq('unknown', SourcingRules::employment('Data Engineer', '', 'Acme NV', 'Alice Janssens')[0]);
    eq('ML6', SourcingRules::client('ML6 NV', ['Beaulieu', 'ML6']));
    eq('Beaulieu', SourcingRules::client('Beaulieu International Group', ['Beaulieu', 'ML6']));
    eq(null, SourcingRules::client('HTML6 Studio', ['ML6']));
    eq(['li:alice', 'nc:alice janssens|' . \SignalDesk\LeadSearch::companyKey('Acme NV')], SourcingRules::keys(['linkedin' => 'https://linkedin.com/in/Alice/', 'name' => 'Alice Janssens', 'company' => 'Acme NV']));
});

test('sourcing: brief from the ad (Claude), Atlas job pre-selected by company + title, permanent from the ad, default 120 km', function () {
    [$s, , , , $llm] = t_src();
    $v = $s->createBrief('https://jobs.example.test/x', t_src_ad());
    $b = $v['search']['brief'];
    eq('Data Engineer', $b['title']);
    eq('Example MSSP NV', $b['company']);
    eq(['Python', '5 years experience', 'Dutch'], array_column($b['mustHaves'], 'text'));
    eq(['tech', 'years', 'language'], array_column($b['mustHaves'], 'check'));
    eq(MockAtlas::uuid('proj-1'), $v['search']['project']['id']);
    eq('permanent', $v['search']['contract']);
    eq(120, $v['search']['distanceKm']);
    eq('F', $v['search']['office']['region']);
    eq(['sourcing_brief'], $llm->purposes);
    throws(fn () => $s->createBrief('', 'too short'), AppError::class, 'too short');
    throws(fn () => $s->save($v['search']['id'], ['distanceKm' => 500]), AppError::class, 'between 5 and 120');
});

test('sourcing: every rule gives a reason (distance, abroad, freelance, founder, client held back, in the job, earlier search, must-have gates, unverified)', function () {
    [$s, , $pros, $dir] = t_src();
    // an earlier search for the same Atlas job found Kim
    (new SourcingStore("$dir/sourcing"))->create(['id' => 's20261101000000abcd', 'createdAt' => '2026-11-01T00:00:00+00:00', 'createdBy' => T_SRC_USER, 'status' => 'done', 'phase' => 'done',
        'brief' => ['title' => 'Data Engineer', 'company' => 'Example MSSP NV'], 'project' => ['id' => MockAtlas::uuid('proj-1'), 'name' => 'Security Architect', 'company' => 'Example MSSP NV'],
        'candidates' => [['name' => 'Kim Earlier', 'linkedin' => 'https://www.linkedin.com/in/kim-earlier', 'status' => 'shortlist']], 'file' => null, 'research' => ['waiting' => false], 'contract' => 'permanent']);
    $id = t_src_run($s);
    $v = $s->view($id);
    eq('linkedin', $v['search']['status'], 'Atlas + Prospeo finished; the shortlist waits for the LinkedIn check');
    eq(11, count($v['candidates']), 'p12 merged into p1 (same name + company)');
    $a = t_src_by($v, 'Alice Janssens');
    eq('shortlist', $a['status']);
    ok($a['distanceKm'] !== null && $a['distanceKm'] < 5, 'Ghent office, Ghent home');
    eq('Likely (lives in Flanders, confirm)', $a['dutch']);
    ok(in_array('Unverified – check on LinkedIn: Dutch', $a['flags'], true), 'Dutch not visible: kept, to check on LinkedIn');
    eq('unverified', $a['mustHaves'][2]['status']);
    eq(80, $a['score'], '"allow unverified" must-haves cost no points');
    eq(11, $a['years']);
    eq(['Python', 'Airflow'], t_src_raw($s, $id, 'Alice Janssens')['skills']);
    eq('Employee', $a['employment']);
    ok(str_contains(t_src_by($v, 'Bob Visser')['why'], 'outside Belgium'), 'abroad');
    ok(preg_match('~Lives \d+ km from the office \(limit 120 km\)~', t_src_by($v, 'Carl Lambert')['why']) === 1, 'distance');
    ok(str_contains(t_src_by($v, 'Dana Peeters')['why'], 'Freelancer'), 'freelance');
    ok(str_contains(t_src_by($v, 'Frank Wouters')['why'], 'Founder'), 'founder');
    eq('held', t_src_by($v, 'Eve Maes')['status']);
    eq('Held back: works at client (ML6)', t_src_by($v, 'Eve Maes')['why']);
    $g = t_src_by($v, 'Gina Smets');
    eq('shortlist', $g['status']);
    ok(in_array('Location unverified', $g['flags'], true), 'unknown location kept + flagged');
    eq('Score 55 below the minimum (60)', t_src_by($v, 'Hugo Claes')['why'], 'Python not visible does not exclude; the low score does');
    ok(in_array('Unverified – check on LinkedIn: Python', t_src_by($v, 'Hugo Claes')['flags'], true));
    eq('Missing must-have: 5 years experience', t_src_by($v, 'Ivy Goossens')['why']);
    eq('Already in Atlas job (Rejected)', t_src_by($v, 'Jan Already')['why']);
    eq('Already found in search Data Engineer – Example MSSP NV on 2026-11-01', t_src_by($v, 'Kim Earlier')['why']);
    eq(null, t_src_by($v, 'Kim Earlier')['score'], 'known people are never scored');
    // excluded people are never scored; no reveal happened
    eq(null, t_src_by($v, 'Bob Visser')['score']);
    eq(0, $pros->count('/enrich-person'));
    eq(1, $v['search']['usage']['prospeoCredits']);
    ok($v['search']['usage']['claudeEur'] > 0, 'Claude spend tracked');
    eq(['Alice Janssens', 'Gina Smets'], array_column(array_values(array_filter($v['candidates'], fn ($c) => $c['status'] === 'shortlist')), 'name'), 'sorted by score');
    // held back -> released by JP: goes to the shortlist (its gates passed)
    $eve = t_src_by($v, 'Eve Maes');
    $v = $s->release($id, $eve['id']);
    eq('shortlist', t_src_by($v, 'Eve Maes')['status']);
});

test('sourcing: a must-have not visible is kept as "Unverified – check on LinkedIn" (small score cost); the LinkedIn check decides; freelance search wants freelancers', function () {
    [$s] = t_src();
    $v = $s->createBrief('https://jobs.example.test/x', t_src_ad());
    $id = $v['search']['id'];
    $s->start($id);
    for ($i = 0; $i < 40 && $s->step($id)['search']['status'] === 'running'; $i++);
    $v = $s->view($id);
    $a = t_src_by($v, 'Alice Janssens');
    eq('shortlist', $a['status'], 'Dutch not visible on Prospeo no longer excludes');
    eq('', $a['why']);
    eq(75, $a['score'], '80 minus 5 for one unverified must-have');
    ok(str_contains($a['reason'], '(−5: 1 must-have unverified)'), $a['reason']);
    ok(in_array('Unverified – check on LinkedIn: Dutch', $a['flags'], true));
    eq('Missing must-have: 5 years experience', t_src_by($v, 'Ivy Goossens')['why'], 'a clear contradiction still excludes straight away');
    $item = array_values(array_filter($s->researchQueue()['searches'][0]['verify'], fn ($c) => $c['name'] === 'Alice Janssens'))[0];
    eq(['Dutch'], $item['unverified'], 'the research page shows what to check');
    // LinkedIn shows Dutch -> kept, must-have met, no score cost
    $base = ['id' => $id, 'title' => 'Data Engineer', 'company' => 'Acme NV', 'location' => 'Ghent, Belgium', 'employment' => 'permanent', 'years' => '11', 'skills' => 'Python, Airflow'];
    $r = $s->verify($id, $a['id'], $base + ['dutch' => 'Nederlands (moedertaal) under Languages']);
    $a = t_src_by($r, 'Alice Janssens');
    eq('shortlist', $a['status']);
    eq('met', $a['mustHaves'][2]['status']);
    eq(95, $a['score'], 'Dutch now met (mock: +15), no unverified cost');
    ok(!in_array('Unverified – check on LinkedIn: Dutch', $a['flags'], true), 'flag gone after the check');
    // LinkedIn does not show Dutch either -> clearly absent: excluded, the best reserve moves up
    $g = t_src_by($r, 'Gina Smets');
    ok(in_array('Unverified – check on LinkedIn: Dutch', $g['flags'], true));
    $r = $s->verify($id, $g['id'], $base + ['company' => 'Smets BV']);
    $g = t_src_by($r, 'Gina Smets');
    eq('excluded', $g['status']);
    eq('Must-have not on the LinkedIn profile: Dutch', $g['why']);

    $search = ['contract' => 'freelance', 'brief' => ['mustHaves' => []]];
    $c = Sourcing::candidate(['source' => 'prospeo', 'name' => 'Free Lancer', 'profile' => 'Current: Freelance Data Engineer']) + [];
    $c['ruled'] = true;
    $s->applyScore($search, $c, ['score' => 80, 'reason' => 'ok', 'employment' => 'freelance', 'employmentEvidence' => 'Freelance Data Engineer', 'mustHaves' => []]);
    eq('shortlist', $c['status']);
    $e = Sourcing::candidate(['source' => 'prospeo', 'name' => 'Em Ployee', 'profile' => 'Current: Data Engineer at Acme']);
    $s->applyScore($search, $e, ['score' => 80, 'reason' => 'ok', 'employment' => 'employee', 'employmentEvidence' => 'Data Engineer at Acme', 'mustHaves' => []]);
    eq('excluded', $e['status']);
    ok(str_contains($e['why'], 'freelance search'), $e['why']);
});

test('sourcing scoring never invents: skills not in the profile, years without dates and quote-less "met" are dropped; unclear employment flagged', function () {
    [$s] = t_src();
    $search = ['contract' => 'permanent', 'brief' => ['mustHaves' => [['text' => 'Kubernetes', 'check' => 'tech', 'allowUnverified' => true], ['text' => 'Dutch', 'check' => 'language', 'allowUnverified' => true]]]];
    $c = Sourcing::candidate(['source' => 'prospeo', 'name' => 'A B', 'profile' => "Current: Engineer\nSkills: Python\nLanguages: English", 'location' => 'Wavre, Belgium']);
    $c['region'] = 'W';
    $s->applyScore($search, $c, ['score' => 140, 'reason' => 'r', 'skills' => ['Python', 'Kubernetes'], 'years' => 12, 'yearsEvidence' => '', 'languagesListed' => ['Dutch', 'English'],
        'profileLanguage' => 'english', 'employment' => 'unclear', 'employmentEvidence' => '', 'mustHaves' => [['index' => 0, 'status' => 'met', 'evidence' => ''], ['index' => 1, 'status' => 'met', 'evidence' => 'Dutch']]]);
    eq(100, $c['score']);
    eq(['Python'], $c['skills']);
    eq(null, $c['years']);
    eq('Unknown', $c['dutch'], 'the AI says Dutch is listed but the profile only lists English');
    eq('Listed on profile', $c['english']);
    eq('Likely (lives in Wallonia, confirm)', $c['french']);
    eq('unverified', $c['mustHaves'][0]['status']);
    ok(in_array('Unverified – check on LinkedIn: Kubernetes', $c['flags'], true));
    eq(100, $c['score'], '"allow unverified": no score cost');
    ok(in_array('Freelance status unclear', $c['flags'], true));
    eq('shortlist', $c['status']);
});

test('sourcing: Claude budget per search stops scoring (people kept, flagged "Not scored"); Prospeo credit limit stops paging', function () {
    $many = array_map(fn ($i) => t_pp("q$i", "Person $i", 'Data Engineer', "Co $i", 'Ghent', 'Belgium', 2015, 'Python'), range(1, 80));
    [$s2, , $pros] = t_src([], $many);
    $v = $s2->createBrief('https://jobs.example.test/x', t_src_ad());
    $sid = $v['search']['id'];
    // limit: €0.015 of Claude (the brief already cost €0.01): the first scoring batch does not fit
    (new \ReflectionProperty($s2, 'store'))->getValue($s2)->update($sid, function ($x) { $x['limits'] = ['maxClaudeEur' => 0.015, 'maxProspeoCredits' => 8]; return $x; });
    $s2->start($sid);
    for ($i = 0; $i < 40 && $s2->step($sid)['search']['status'] === 'running'; $i++);
    $v = $s2->view($sid);
    eq(1, $pros->count('/search-person'), 'no more pages: nothing more can be scored');
    eq(25, count($v['candidates']));
    $flagged = array_filter($v['candidates'], fn ($c) => (bool) array_filter($c['flags'], fn ($f) => str_starts_with($f, 'Not scored: the Claude budget')));
    eq(25, count($flagged));
    eq(['excluded'], array_values(array_unique(array_column($v['candidates'], 'status'))), 'not scored = not qualified (kept in the Excluded tab)');
    ok(in_array('Claude budget for this search reached: 25 people not scored', $v['search']['log'], true));
    // Prospeo credit limit: 2 pages, then stop (200 needed, so the target does not stop it first)
    [$s3, , $pros3] = t_src([], $many);
    $id3 = t_src_run($s3, ['needed' => 200, 'limits' => ['maxClaudeEur' => 1.0, 'maxProspeoCredits' => 2]]);
    $v3 = $s3->view($id3);
    eq(2, $v3['search']['usage']['prospeoCredits']);
    eq(50, count($v3['candidates']));
    eq(2, $pros3->count('/search-person'));
});

test('atlas guard (sourcing): create person + add to job allowed with exact bodies; stage moves, edits, deletes refused', function () {
    $pid = MockAtlas::uuid('x');
    $proj = MockAtlas::uuid('proj-1');
    eq('POST /api/v1/projects/{id}/candidates', AtlasGuard::assertWrite('POST', "/api/v1/projects/$proj/candidates", ['personId' => $pid]));
    $person = ['firstName' => 'A', 'lastName' => 'B', 'addedByEmail' => 'jp@x.test', 'source' => ['system' => 'signal-desk', 'externalId' => 'sourcing-abcdef12'],
        'identities' => [['type' => 'linkedin', 'value' => 'https://www.linkedin.com/in/a-b']], 'headline' => ['role' => 'Engineer', 'company' => 'Acme'], 'location' => ['name' => 'Gent']];
    eq('POST /api/v1/people', AtlasGuard::assertWrite('POST', '/api/v1/people', $person));
    throws(fn () => AtlasGuard::assertWrite('POST', "/api/v1/projects/$proj/candidates", ['personId' => $pid, 'stageId' => $pid]), ForbiddenWriteError::class, 'no stage');
    throws(fn () => AtlasGuard::assertWrite('PATCH', "/api/v1/projects/$proj/candidates/$pid", ['stageId' => $pid]), ForbiddenWriteError::class);
    throws(fn () => AtlasGuard::assertWrite('DELETE', "/api/v1/projects/$proj/candidates/$pid", []), ForbiddenWriteError::class);
    throws(fn () => AtlasGuard::assertWrite('PATCH', "/api/v1/people/$pid", ['firstName' => 'X']), ForbiddenWriteError::class);
    throws(fn () => AtlasGuard::assertWrite('POST', '/api/v1/people', $person + ['customAttributes' => []]), ForbiddenWriteError::class);
    throws(fn () => AtlasGuard::assertWrite('POST', '/api/v1/people', ['source' => ['system' => 'other', 'externalId' => 'abcdefgh1']] + $person), ForbiddenWriteError::class, 'signal-desk');
    throws(fn () => AtlasGuard::assertWrite('POST', '/api/v1/people', array_merge($person, ['identities' => [['type' => 'github', 'value' => 'x']]])), ForbiddenWriteError::class);
    throws(fn () => AtlasGuard::assertWrite('POST', '/api/v1/projects/not-a-uuid/candidates', ['personId' => $pid]), ForbiddenWriteError::class);
    eq('/api/v1/projects/{id}/candidates', AtlasGuard::assert('GET', "/api/v1/projects/$proj/candidates"));
    // 409: the existing person's id comes back as AtlasConflict
    $mock = new MockAtlas([]);
    $c = new AtlasClient('https://mock.atlas.test', 'k');
    $c->transport = $mock;
    $e = throws(fn () => $c->write('POST', '/api/v1/people', array_merge($person, ['identities' => [['type' => 'linkedin', 'value' => 'https://www.linkedin.com/in/example-person-007']]])), AtlasConflict::class);
    eq(MockAtlas::uuid('person-7'), $e->personId);
});

test('sourcing approve: confirm first; preview only while a switch is off (nothing revealed or written)', function () {
    [$s, $atlas, $pros] = t_src(['SOURCING_WRITES' => 'on', 'ATLAS_WRITES' => 'off']);
    $id = t_src_run($s);
    $alice = t_src_by($s->view($id), 'Alice Janssens');
    throws(fn () => $s->approve($id, $alice['id'], false), AppError::class, 'Prospeo reveals their email and mobile');
    throws(fn () => $s->approve($id, $alice['id'], true), AppError::class, 'Preview only');
    eq(0, $pros->count('/enrich-person'));
    eq([], $atlas->writes);
    eq('shortlist', t_src_by($s->view($id), 'Alice Janssens')['status']);
    throws(fn () => $s->approve($id, t_src_by($s->view($id), 'Bob Visser')['id'], true), AppError::class, 'Only shortlisted');
});

test('sourcing approve → Atlas: reveal once, create person, add to the job (first stage), note; a double click never pushes twice', function () {
    [$s, $atlas, $pros] = t_src(['SOURCING_WRITES' => 'on', 'ATLAS_WRITES' => 'on']);
    $id = t_src_run($s);
    $alice = t_src_by($s->view($id), 'Alice Janssens');
    $r = $s->approve($id, $alice['id'], true);
    eq('Alice Janssens is in Atlas ✓', $r['message']);
    $a = t_src_by($r, 'Alice Janssens');
    eq('approved', $a['status']);
    eq('done', $a['push']['state']);
    eq('+32 470 11 22 33', t_src_raw($s, $id, 'Alice Janssens')['phone']);
    ok(!array_key_exists('phone', $a) && !array_key_exists('email', $a), 'contact details not on the page (they are in Atlas)');
    eq(1, $pros->count('/enrich-person'));
    $enrich = array_values(array_filter($pros->calls, fn ($c) => $c[0] === '/enrich-person'))[0][1];
    eq(['data' => ['person_id' => 'p1'], 'only_verified_email' => true, 'enrich_mobile' => true], $enrich);
    $proj = MockAtlas::uuid('proj-1');
    eq(['POST /api/v1/people', "POST /api/v1/projects/$proj/candidates", 'PUT /api/v1/people/notes'], array_map(fn ($w) => $w[0] . ' ' . $w[1], $atlas->writes));
    $create = $atlas->writes[0][2];
    eq('Alice', $create['firstName']);
    eq(['system', 'externalId'], array_keys($create['source']));
    eq(['linkedin', 'email', 'phone'], array_column($create['identities'], 'type'));
    eq(['personId'], array_keys($atlas->writes[1][2]));
    ok(str_contains($atlas->writes[2][2]['note'], 'Score: '), 'note has the score');
    // double click: nothing new
    $r = $s->approve($id, $alice['id'], true);
    eq('Alice Janssens is already in Atlas ✓', $r['message']);
    eq(3, count($atlas->writes));
    eq(1, $pros->count('/enrich-person'));
    // the Excel file was rebuilt: phone of the approved person only
    $x = $s->excel($id);
    ok(str_contains($x['bytes'], '+32 470 11 22 33'), 'phone in the Candidates sheet');
    // audit: ids only, never the phone or email
    $log = json_encode($GLOBALS['__events']);
    ok(!str_contains($log, '470 11 22 33') && !str_contains($log, 'candidate.p1@'), 'no contact data in the audit log');
});

test('sourcing approve: an Atlas error stops the push; the retry continues where it stopped (no second reveal or add)', function () {
    [$s, $atlas, $pros] = t_src(['SOURCING_WRITES' => 'on', 'ATLAS_WRITES' => 'on']);
    $id = t_src_run($s);
    $gina = t_src_by($s->view($id), 'Gina Smets');
    $atlas->failWrites = 500;
    $r = $s->approve($id, $gina['id'], true);
    ok(str_starts_with($r['message'], 'Not finished: Atlas error 500'), $r['message']);
    eq('error', t_src_by($r, 'Gina Smets')['push']['state']);
    eq('shortlist', t_src_by($r, 'Gina Smets')['status']);
    $atlas->failWrites = 0;
    $atlas->writes = [];
    $r = $s->approve($id, $gina['id'], true);
    eq('approved', t_src_by($r, 'Gina Smets')['status']);
    eq(1, $pros->count('/enrich-person'), 'revealed once');
    eq(3, count($atlas->writes), 'create (retried, the first attempt failed), add, note');
    // not an Atlas user: refused before anything is revealed
    [$s3, $atlas3, $pros3] = t_src(['SOURCING_WRITES' => 'on', 'ATLAS_WRITES' => 'on']);
    $id3 = t_src_run($s3);
    $atlas3->users = [['id' => MockAtlas::uuid('u-x'), 'name' => 'Other', 'email' => 'other@x.test']];
    $r = $s3->approve($id3, t_src_by($s3->view($id3), 'Alice Janssens')['id'], true);
    ok(str_contains($r['message'], 'No Atlas user with your login email'), $r['message']);
    eq(0, $pros3->count('/enrich-person'), 'no credits spent');
    eq([], $atlas3->writes);
    // already in the job: no second add
    [$s2, $atlas2] = t_src(['SOURCING_WRITES' => 'on', 'ATLAS_WRITES' => 'on']);
    $id2 = t_src_run($s2);
    $al = t_src_by($s2->view($id2), 'Alice Janssens');
    $s2->approve($id2, $al['id'], true);
    eq(3, count($atlas2->writes));
});

test('sourcing Excel: file name, sheets (Ready for JP first, Candidates with Score last, Excluded - held back with reasons, Notes with usage)', function () {
    [$s] = t_src();
    $id = t_src_run($s);
    $x = $s->excel($id);
    eq('Example MSSP NV - Data Engineer - ' . gmdate('Y-m-d') . '.xlsx', $x['name']);
    $b = $x['bytes'];
    eq("PK\x03\x04", substr($b, 0, 4));
    foreach (['<sheet name="Ready for JP"', '<sheet name="Candidates"', '<sheet name="Reserve"', '<sheet name="Excluded - held back"', '<sheet name="Notes"'] as $want) ok(str_contains($b, $want), $want);
    foreach (['Skills for this job', 'Distance to office (km)', 'Held back: works at client (ML6)', 'LinkedIn status', 'Changes found', 'Not verified', 'Candidates needed',
        'Already in Atlas job (Rejected)', 'Prospeo search credits', 'Claude spend', 'Must-haves', 'Location unverified', 'Excluded as already known'] as $want) {
        ok(str_contains($b, htmlspecialchars($want, ENT_XML1 | ENT_QUOTES)), "xlsx contains $want");
    }
    eq('Score', Sourcing::COLUMNS[count(Sourcing::COLUMNS) - 1]);
    if (class_exists(ZipArchive::class)) {
        $f = tmpdir() . '/x.xlsx';
        file_put_contents($f, $b);
        $z = new ZipArchive();
        eq(true, $z->open($f));
        ok($z->locateName('xl/worksheets/sheet5.xml') !== false, 'sheet5');
        $z->close();
    }
    eq('C', XlsxWriter::col(2));
    eq('AA', XlsxWriter::col(26));
});

test('sourcing SharePoint: only .xlsx in the Searches folder (never the master workbook); a 403 says which permission to grant', function () {
    SharePointGuard::assertUpload('PUT', '/drives/b!abc123/root:/Searches/' . rawurlencode('Acme - Dev - 2026-12-07.xlsx') . ':/content', 'Searches');
    throws(fn () => SharePointGuard::assertUpload('PUT', '/drives/b!abc123/root:/Other/a.xlsx:/content', 'Searches'), ForbiddenWriteError::class);
    throws(fn () => SharePointGuard::assertUpload('PUT', '/drives/b!abc123/root:/Searches/' . rawurlencode('SwooScale Master Data.xlsx') . ':/content', 'Searches'), ForbiddenWriteError::class, 'master');
    throws(fn () => SharePointGuard::assertUpload('DELETE', '/drives/b!abc123/root:/Searches/a.xlsx:/content', 'Searches'), ForbiddenWriteError::class);
    throws(fn () => SharePointGuard::assertUpload('PUT', '/drives/b!abc123/items/01ABC/workbook', 'Searches'), ForbiddenWriteError::class);
    [$s, , , $dir] = t_src(['WORKBOOK_BACKEND' => 'graph', 'SOURCING_SHAREPOINT' => 'on', 'GRAPH_DRIVE_ID' => 'b!drive123', 'AZURE_TENANT_ID' => 't', 'AZURE_CLIENT_ID' => 'c', 'AZURE_CLIENT_SECRET' => 's']);
    $files = (new \ReflectionProperty($s, 'files'))->getValue($s);
    $sent = [];
    $files->transport = function ($m, $url, $h, $body) use (&$sent) {
        $sent[] = [$m, $url];
        if (str_contains($url, '/oauth2/')) return ['status' => 200, 'headers' => [], 'body' => '{"access_token":"tok","expires_in":3600}'];
        return ['status' => 403, 'headers' => [], 'body' => '{"error":{"code":"accessDenied"}}'];
    };
    $id = t_src_run($s);
    $v = $s->view($id);
    eq(false, $v['search']['file']['saved']);
    ok(str_contains((string) $v['search']['file']['permission'], 'Sites.Selected'), 'permission help');
    eq('PUT', $sent[1][0]);
    ok(str_starts_with($sent[1][1], 'https://graph.microsoft.com/v1.0/drives/b!drive123/root:/Searches/Example%20MSSP%20NV%20-%20Data%20Engineer%20-%20'), $sent[1][1]);
    $files->transport = fn ($m, $url) => str_contains($url, '/oauth2/') ? ['status' => 200, 'headers' => [], 'body' => '{"access_token":"tok","expires_in":3600}']
        : ['status' => 201, 'headers' => [], 'body' => '{"webUrl":"https://swooscale.sharepoint.com/sites/shared/Documents/Searches/x.xlsx"}'];
    $f = $s->publish($id);
    eq(true, $f['saved']);
    eq('https://swooscale.sharepoint.com/sites/shared/Documents/Searches/x.xlsx', $f['url']);
});

test('sourcing LinkedIn research queue: waiting by default, lists rules + people already known; added people get the same rules and scoring, no reveal', function () {
    [$s, , $pros] = t_src();
    $id = t_src_run($s);
    $q = $s->researchQueue();
    eq(1, count($q['searches']));
    $w = $q['searches'][0];
    eq($id, $w['id']);
    eq(['date' => Sourcing::brussels(time())->format('Y-m-d'), 'opened' => 0, 'limit' => 100, 'used' => false], array_intersect_key($q['budget'], ['date' => 1, 'opened' => 1, 'limit' => 1, 'used' => 1]));
    ok(in_array('https://www.linkedin.com/in/bob-visser', array_column($w['known'], 'linkedin'), true), 'people of this search listed');
    ok(in_array('https://www.linkedin.com/in/example-person-005', array_column($w['known'], 'linkedin'), true), 'people in the Atlas job listed');
    ok((bool) array_filter($w['rules'], fn ($r) => str_contains($r, 'within 120 km')), 'distance rule');
    ok((bool) array_filter($w['rules'], fn ($r) => str_contains($r, 'ML6')), 'client list');
    eq(['Alice Janssens', 'Gina Smets', 'Kim Earlier'], array_column($w['verify'], 'name'), 'shortlisted Atlas/Prospeo people to verify, highest score first');
    $r = $s->addResearch($id, ['name' => 'Lena Linked', 'linkedin' => 'https://www.linkedin.com/in/lena-linked/', 'company' => 'Data Co', 'title' => 'Data Engineer',
        'location' => 'Ghent, Belgium', 'years' => '8', 'dutch' => 'Profile in Dutch', 'employment' => 'Employee', 'skills' => 'Python, dbt', 'notes' => 'Job: Data Engineer at Data Co (2018 – now)']);
    $l = t_src_by($r, 'Lena Linked');
    eq('shortlist', $l['status'], json_encode($l));
    eq(['linkedin'], $l['source']);
    ok($l['score'] !== null, 'scored');
    ok(str_starts_with($l['linkedinStatus'], 'Verified '), 'LinkedIn-discovered people count as verified');
    throws(fn () => $s->addResearch($id, ['name' => 'Bob V', 'linkedin' => 'https://www.linkedin.com/in/Bob-Visser?trk=x', 'location' => 'Rotterdam, Netherlands']), AppError::class,
        'Already known – in this search (Lives outside Belgium');
    throws(fn () => $s->addResearch($id, ['name' => 'Jan A', 'linkedin' => 'https://www.linkedin.com/in/example-person-005/']), AppError::class, 'Already known – Already in Atlas job (Rejected)');
    $r = $s->addResearch($id, ['name' => 'Far Away', 'linkedin' => 'https://www.linkedin.com/in/far-away', 'location' => 'Paris, France', 'title' => 'Data Engineer']);
    ok(str_contains($r['message'], 'outside Belgium'), $r['message']);
    throws(fn () => $s->addResearch($id, ['name' => 'X', 'linkedin' => 'https://example.com/x']), AppError::class, 'linkedin.com/in/');
    eq(0, $pros->count('/enrich-person'));
    // discovery finished, but Alice and Gina are not verified yet: still waiting
    $v = $s->researchDone($id);
    eq('linkedin', $v['search']['status']);
    ok(str_contains($v['search']['linkedin']['text'], '3 shortlisted people still to verify'), $v['search']['linkedin']['text']);
    foreach (['Alice Janssens', 'Gina Smets', 'Kim Earlier'] as $n) $s->verify($id, t_src_by($s->view($id), $n)['id'], ['notFound' => true]);
    $v = $s->view($id);
    eq('done', $v['search']['status']);
    eq('Finished – only 4 found', $v['search']['label']);
    eq('Not found', t_src_by($v, 'Gina Smets')['linkedinStatus']);
    ok(in_array('Not verified on LinkedIn', t_src_by($v, 'Gina Smets')['flags'], true));
    eq([], $s->researchQueue()['searches']);
});

test('sourcing: settings (clients, distance, limits) validated; per-user hourly limiter; dashboard rows with counts', function () {
    [$s, , , $dir] = t_src(['SOURCING_MAX_CLAUDE_EUR' => '2']);
    eq(['clients' => ['Beaulieu', 'ML6'], 'distanceKm' => 120, 'maxClaudeEur' => 2.0, 'maxProspeoCredits' => 8, 'minScore' => 60, 'linkedinDailyLimit' => 100], $s->settings());
    $saved = $s->saveSettings(['clients' => "Beaulieu\nML6\nAcme", 'distanceKm' => 80, 'maxClaudeEur' => 1.5, 'maxProspeoCredits' => 6, 'minScore' => 65, 'linkedinDailyLimit' => 80]);
    eq(['Beaulieu', 'ML6', 'Acme'], $saved['clients']);
    eq([65, 80], [$saved['minScore'], $saved['linkedinDailyLimit']]);
    throws(fn () => $s->saveSettings(['clients' => '', 'distanceKm' => 80, 'maxClaudeEur' => 1, 'maxProspeoCredits' => 6, 'minScore' => 101]), AppError::class, 'minScore');
    $s->saveSettings(['clients' => "Beaulieu\nML6\nAcme", 'distanceKm' => 80, 'maxClaudeEur' => 1.5, 'maxProspeoCredits' => 6, 'minScore' => 60, 'linkedinDailyLimit' => 80]);
    throws(fn () => $s->saveSettings(['clients' => '', 'distanceKm' => 900, 'maxClaudeEur' => 1, 'maxProspeoCredits' => 6]), AppError::class, 'distanceKm');
    $l = new SourcingLimiter("$dir/limits.json");
    for ($i = 0; $i < SourcingLimiter::LIMITS['brief']; $i++) $l->hit('a@x.test', 'brief');
    throws(fn () => $l->hit('a@x.test', 'brief'), AppError::class, 'per hour');
    $l->hit('b@x.test', 'brief');
    $id = t_src_run($s);
    $rows = $s->list()['searches'];
    eq($id, $rows[0]['id']);
    eq(80, $s->view($id)['search']['distanceKm']);
    ok($rows[0]['counts']['shortlist'] >= 1 && $rows[0]['counts']['excluded'] >= 5, json_encode($rows[0]['counts']));
    eq('Example MSSP NV - Data Engineer - ' . gmdate('Y-m-d') . '.xlsx', $rows[0]['file']['name']);
});
