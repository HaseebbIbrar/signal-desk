<?php
// Candidate Sourcing (Dec 2026): job ad -> Claude brief (JP edits it) -> Prospeo people search + Atlas pool (read-only)
// -> hard rules (each excluded person gets a reason) -> Claude scoring in batches of 20 -> shortlist
// -> "Approve → Atlas" (Prospeo email + mobile reveal, Atlas person + project candidate + note) -> one Excel file per search.
//
//   BePlaces          bundled Belgian places table (private/be-places.json, GeoNames CC BY 4.0): lat/long + region, straight-line km
//   SourcingRules     employment markers (freelance / interim / founder / own company), client match, names and dedupe keys
//   SourcingStore     storage/sourcing/<id>.json per search + index.json (dashboard rows); searches older than 12 months are pruned
//   Sourcing          the service: brief, background steps (browser + cron), results, approve / reject / release, research queue
//   XlsxWriter        a small .xlsx writer (no Composer, no zip extension needed)
//   SharePointGuard   the ONE SharePoint write: PUT <drive>/root:/Searches/<file>.xlsx:/content (never the master workbook)
//   SharePointFiles   that upload over Microsoft Graph (same app credentials as the master sheet), or a local copy in mock mode
//
// Nothing here ever contacts a candidate. Switches: SOURCING_WRITES + ATLAS_WRITES (Atlas + Prospeo reveal), SOURCING_SHAREPOINT (upload).
// Never invented: anything a profile does not show is "Unverified" / "confirm on call" (rules below enforce it after the AI answer).
declare(strict_types=1);

namespace SignalDesk;

final class BePlaces
{
    private static array $data = [];

    public static function load(?string $file = null): array
    {
        $file ??= dirname(__DIR__) . '/be-places.json';
        if (!isset(self::$data[$file])) {
            $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            self::$data[$file] = is_array($d) ? $d : ['places' => [], 'postcodes' => []];
        }
        return self::$data[$file];
    }

    public static function norm(string $s): string
    {
        $s = Phrases::lower($s);
        $s = strtr($s, ['à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i',
            'î' => 'i', 'ï' => 'i', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c',
            'ñ' => 'n', 'ÿ' => 'y', 'ý' => 'y', 'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss']);
        return trim((string) preg_replace('~[^a-z0-9]+~', ' ', $s));
    }

    private const NOISE = ['greater', 'area', 'metropolitan', 'metro', 'region', 'province', 'provincie', 'arrondissement', 'belgium', 'belgie', 'belgique', 'belgien',
        'the', 'of', 'and', 'en', 'et', 'capital', 'hoofdstedelijk', 'gewest', 'district'];
    /** Region-only places (no point on the map): region letter. */
    private const REGIONS = ['flanders' => 'F', 'vlaanderen' => 'F', 'flemish' => 'F', 'flandre' => 'F', 'wallonia' => 'W', 'wallonie' => 'W', 'walloon' => 'W', 'wallonne' => 'W'];

    /** @return array{lat:float,lng:float,region:string,name:string}|null a place in Belgium */
    public static function find(string $loc, ?string $file = null): ?array
    {
        $d = self::load($file);
        if (preg_match('/\b([1-9]\d{3})\b/', $loc, $m) && isset($d['postcodes'][$m[1]])) {
            [$lat, $lng, $r] = $d['postcodes'][$m[1]];
            return ['lat' => (float) $lat, 'lng' => (float) $lng, 'region' => (string) $r, 'name' => $m[1]];
        }
        foreach (preg_split('~[,;/|(]~', $loc) ?: [] as $part) {
            $n = self::norm($part);
            if ($n === '') continue;
            if (isset($d['places'][$n])) return self::hit($d['places'][$n], $n);
            $words = array_values(array_filter(explode(' ', $n), fn ($w) => !in_array($w, self::NOISE, true)));
            for ($len = min(4, count($words)); $len >= 1; $len--) {
                for ($i = 0; $i + $len <= count($words); $i++) {
                    $k = implode(' ', array_slice($words, $i, $len));
                    if (isset($d['places'][$k])) return self::hit($d['places'][$k], $k);
                }
            }
        }
        return null;
    }

    private static function hit(array $p, string $name): array
    {
        return ['lat' => (float) $p[0], 'lng' => (float) $p[1], 'region' => (string) $p[2], 'name' => $name];
    }

    /** Region letter (F Flanders, W Wallonia, B Brussels) of a place or a region-only location ("Flemish Region"), else null. */
    public static function region(string $loc, ?string $file = null): ?string
    {
        $p = self::find($loc, $file);
        if ($p) return $p['region'];
        $n = self::norm($loc);
        foreach (self::REGIONS as $w => $r) if (preg_match('~\b' . $w . '\b~', $n)) return $r;
        return null;
    }

    public static function km(array $a, array $b): float
    {
        $r = 6371.0;
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLng = deg2rad($b['lng'] - $a['lng']);
        $x = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLng / 2) ** 2;
        return $r * 2 * atan2(sqrt($x), sqrt(1 - $x));
    }

    private const COUNTRIES = ['belgium' => 'Belgium', 'belgie' => 'Belgium', 'belgique' => 'Belgium', 'belgien' => 'Belgium', 'netherlands' => 'Netherlands',
        'nederland' => 'Netherlands', 'the netherlands' => 'Netherlands', 'france' => 'France', 'frankrijk' => 'France', 'germany' => 'Germany', 'deutschland' => 'Germany',
        'luxembourg' => 'Luxembourg', 'united kingdom' => 'United Kingdom', 'uk' => 'United Kingdom', 'england' => 'United Kingdom', 'spain' => 'Spain', 'portugal' => 'Portugal',
        'italy' => 'Italy', 'poland' => 'Poland', 'romania' => 'Romania', 'india' => 'India', 'united states' => 'United States', 'usa' => 'United States', 'switzerland' => 'Switzerland',
        'ireland' => 'Ireland', 'turkey' => 'Turkey', 'morocco' => 'Morocco', 'ukraine' => 'Ukraine', 'greece' => 'Greece', 'bulgaria' => 'Bulgaria', 'serbia' => 'Serbia',
        'czechia' => 'Czechia', 'czech republic' => 'Czechia', 'hungary' => 'Hungary', 'austria' => 'Austria', 'denmark' => 'Denmark', 'sweden' => 'Sweden', 'norway' => 'Norway',
        'finland' => 'Finland', 'brazil' => 'Brazil', 'egypt' => 'Egypt', 'tunisia' => 'Tunisia', 'pakistan' => 'Pakistan', 'philippines' => 'Philippines', 'canada' => 'Canada'];

    /** The country named in a location string ("Ghent, Flemish Region, Belgium" -> Belgium), else null. */
    public static function country(string $loc): ?string
    {
        $n = ' ' . self::norm($loc) . ' ';
        foreach (self::COUNTRIES as $k => $v) if (str_contains($n, ' ' . $k . ' ')) return $v;
        return null;
    }
}

final class SourcingRules
{
    public const EMPLOYMENT_LABELS = ['employee' => 'Employee', 'freelance' => 'Freelance', 'interim' => 'Interim', 'own_company' => 'Own company', 'founder' => 'Founder', 'unclear' => 'Unclear'];
    private const FREELANCE = '~\b(freelance|freelancer|self[- ]employed|zelfstandige?|independent consultant|independant|ind[ée]pendante?|eigen zaak|own business|contractor|zzp|consultant ind[ée]pendant)\b~u';
    private const INTERIM = '~\b(interim|ad interim|interimair|intérimaire)\b~u';
    private const FOUNDER = '~\b(founder|co-?founder|cofounder|oprichter|fondateur|fondatrice|owner|eigenaar|zaakvoerder|zaakvoerster|g[ée]rante?|propri[ée]taire|managing director & owner)\b~u';
    private const LEGAL = '~\b(bv|bvba|srl|sprl|comm\.?\s?v|commv|vof|eenmanszaak|sole proprietorship)\b~u';

    /**
     * Employment markers visible in the title, headline and company (rule-based, before the AI): the first match wins.
     * @return array{0:string,1:string} [employee|freelance|interim|own_company|founder|unknown, evidence]
     */
    public static function employment(string $title, string $headline, string $company, string $name): array
    {
        $text = Phrases::lower(trim($title . ' | ' . $headline));
        foreach (['founder' => self::FOUNDER, 'freelance' => self::FREELANCE, 'interim' => self::INTERIM] as $type => $re) {
            if (preg_match($re, $text, $m)) return [$type, '"' . $m[1] . '" in the title or headline'];
        }
        $co = BePlaces::norm($company);
        $parts = array_values(array_filter(explode(' ', BePlaces::norm($name)), fn ($w) => mb_strlen($w) >= 4));
        $last = $parts ? end($parts) : '';
        if ($co !== '' && $last !== '' && preg_match('~\b' . preg_quote($last, '~') . '\b~', $co)) return ['own_company', 'company name contains their surname'];
        if ($co !== '' && preg_match(self::LEGAL, Phrases::lower($company)) && $last !== '' && str_contains($co, $last)) return ['own_company', 'own BV'];
        return ['unknown', ''];
    }

    /** The client the company belongs to (whole-word match on the normalised names), else null. */
    public static function client(string $company, array $clients): ?string
    {
        $co = ' ' . BePlaces::norm($company) . ' ';
        if (trim($co) === '') return null;
        foreach ($clients as $cl) {
            $n = BePlaces::norm((string) $cl);
            if ($n !== '' && str_contains($co, ' ' . $n . ' ')) return (string) $cl;
        }
        return null;
    }

    public static function slug(string $url): ?string
    {
        return preg_match('~linkedin\.com/in/([^/?#]+)~i', $url, $m) ? Phrases::lower(rawurldecode($m[1])) : null;
    }

    public static function nameKey(string $name): string
    {
        return BePlaces::norm($name);
    }

    /** Dedupe keys: the LinkedIn profile, then name + company. */
    public static function keys(array $c): array
    {
        $k = [];
        if ($s = self::slug((string) ($c['linkedin'] ?? ''))) $k[] = 'li:' . $s;
        $n = self::nameKey((string) ($c['name'] ?? ''));
        if ($n !== '') $k[] = 'nc:' . $n . '|' . LeadSearch::companyKey((string) ($c['company'] ?? ''));
        return $k;
    }

    public static function linkedinUrl(string $url): string
    {
        $s = self::slug($url);
        return $s ? 'https://www.linkedin.com/in/' . rawurlencode($s) : '';
    }

    /** Which language a language must-have is about (dutch / french / english), else null. */
    public static function language(string $text): ?string
    {
        $t = Phrases::lower($text);
        if (preg_match('~dutch|nederlands|n[ée]erlandais|flemish|vlaams~u', $t)) return 'dutch';
        if (preg_match('~french|frans|fran[çc]ais~u', $t)) return 'french';
        if (preg_match('~english|engels|anglais~u', $t)) return 'english';
        return null;
    }
}

final class SourcingStore
{
    public const KEEP_DAYS = 365;

    public function __construct(public readonly string $dir) {}

    public function file(string $id): string
    {
        if (!preg_match('/^s[0-9]{14}[a-f0-9]{4}$/', $id)) throw new ValidationError('Unknown search');
        return $this->dir . '/' . $id . '.json';
    }

    public function get(string $id): array
    {
        $s = JsonStore::read($this->file($id), null);
        if (!is_array($s)) throw new NotFoundError('This search no longer exists.');
        return $s;
    }

    public function exists(string $id): bool
    {
        return is_file($this->file($id));
    }

    /** Read-modify-write one search under its lock; the dashboard row follows. */
    public function update(string $id, callable $fn): array
    {
        $file = $this->file($id);
        $s = JsonStore::update($file, null, function ($s) use ($fn) {
            if (!is_array($s)) throw new NotFoundError('This search no longer exists.');
            return $fn($s);
        });
        $this->index($s);
        return $s;
    }

    public function create(array $s): array
    {
        JsonStore::write($this->file($s['id']), $s);
        $this->index($s);
        return $s;
    }

    public static function counts(array $s): array
    {
        $n = ['raw' => count($s['candidates'] ?? []), 'shortlist' => 0, 'excluded' => 0, 'held' => 0, 'approved' => 0, 'rejected' => 0, 'pending' => 0];
        foreach ($s['candidates'] ?? [] as $c) {
            $st = (string) ($c['status'] ?? 'pending');
            if (isset($n[$st])) $n[$st]++;
        }
        return $n;
    }

    private function index(array $s): void
    {
        $row = ['id' => $s['id'], 'createdAt' => $s['createdAt'], 'createdBy' => $s['createdBy'], 'title' => (string) ($s['brief']['title'] ?? ''),
            'company' => (string) ($s['brief']['company'] ?? ''), 'project' => $s['project'], 'status' => $s['status'], 'phase' => $s['phase'] ?? '',
            'counts' => self::counts($s), 'file' => ['name' => $s['file']['name'] ?? null, 'url' => $s['file']['url'] ?? null],
            'research' => !empty($s['research']['waiting']), 'contract' => $s['contract']];
        JsonStore::update($this->dir . '/index.json', [], function ($d) use ($row) {
            $d = is_array($d) ? $d : [];
            $d[$row['id']] = $row;
            return $d;
        });
    }

    /** Dashboard rows, newest first. Searches older than 12 months are deleted (files and rows). */
    public function all(int $now): array
    {
        $rows = JsonStore::read($this->dir . '/index.json', []) ?: [];
        $old = array_filter($rows, fn ($r) => strtotime((string) ($r['createdAt'] ?? '')) < $now - self::KEEP_DAYS * 86400);
        if ($old) {
            JsonStore::update($this->dir . '/index.json', [], function ($d) use ($old) {
                foreach (array_keys($old) as $id) unset($d[$id]);
                return $d;
            });
            foreach (array_keys($old) as $id) {
                @unlink($this->dir . '/' . $id . '.json');
                @unlink($this->dir . '/' . $id . '.json.lock');
                @unlink($this->dir . '/' . $id . '.step.lock');
                foreach (glob($this->dir . '/' . $id . '.*.approve.lock') ?: [] as $f) @unlink($f);
            }
            $rows = array_diff_key($rows, $old);
        }
        usort($rows, fn ($a, $b) => strcmp((string) $b['createdAt'], (string) $a['createdAt']));
        return array_values($rows);
    }
}

final class Sourcing
{
    public const TARGET_RAW = 150;
    public const PROSPEO_PAGE = 25;
    public const SCORE_BATCH = 20;
    public const ATLAS_POOL_MAX = 40;
    public const ATLAS_READS_PER_STEP = 20;
    public const DEFAULTS = ['clients' => ['Beaulieu', 'ML6'], 'distanceKm' => 120, 'maxClaudeEur' => 1.0, 'maxProspeoCredits' => 8];
    public const CHECKS = ['years', 'tech', 'language', 'other'];
    public const SETTINGS_FILE = 'sourcing-settings.json';
    public const PROJECTS_FILE = 'sourcing-projects.json';

    /** @var callable(): int */
    public $now;
    public ?JobPageFetcher $fetcher = null;

    public function __construct(
        private array $config,
        private string $user,
        private ?Llm $llm,
        private ?ProspeoClient $prospeo,
        private CreditLedger $ledger,
        public ?AtlasClient $atlas,
        private ?AtlasListsSource $pool,
        private SharePointFiles $files,
        private SourcingStore $store,
    ) {
        $this->now = fn () => time();
    }

    /** The service with the configured backends (web requests and the cron). */
    public static function make(array $config, string $user, string $privateDir, ?AtlasListsSource $pool = null): self
    {
        $atlasOn = Atlas::mode($config) !== 'off';
        $pool ??= $atlasOn ? Atlas::source($config, $privateDir) : null;
        return new self($config, $user, Llms::build($config), Prospeo::client($config), Prospeo::ledger($config),
            $atlasOn ? Atlas::client($config, $privateDir) : null, $pool, new SharePointFiles($config), new SourcingStore($config['STORAGE_DIR'] . '/sourcing'));
    }

    /** Ids of the searches that are still running (for the cron). */
    public function running(): array
    {
        return array_values(array_map(fn ($r) => $r['id'], array_filter($this->store->all(($this->now)()), fn ($r) => $r['status'] === 'running')));
    }

    // ------------------------------------------------------------------ switches, settings

    public function writesOn(): bool
    {
        return ($this->config['SOURCING_WRITES'] ?? 'off') === 'on' && Atlas::writesOn($this->config);
    }

    public function status(): array
    {
        return ['ai' => $this->llm !== null, 'prospeo' => $this->prospeo !== null, 'atlas' => $this->atlas !== null, 'writes' => $this->writesOn(),
            'sourcingWrites' => ($this->config['SOURCING_WRITES'] ?? 'off') === 'on', 'atlasWrites' => Atlas::writesOn($this->config),
            'sharepoint' => $this->files->on(), 'settings' => $this->settings()];
    }

    public function settings(): array
    {
        $d = JsonStore::read($this->store->dir . '/../' . self::SETTINGS_FILE, null);
        $d = is_array($d) ? $d : [];
        $def = self::DEFAULTS;
        if (($this->config['SOURCING_MAX_CLAUDE_EUR'] ?? '') !== '') $def['maxClaudeEur'] = (float) $this->config['SOURCING_MAX_CLAUDE_EUR'];
        if (($this->config['SOURCING_MAX_PROSPEO_CREDITS'] ?? '') !== '') $def['maxProspeoCredits'] = (int) $this->config['SOURCING_MAX_PROSPEO_CREDITS'];
        return ['clients' => is_array($d['clients'] ?? null) ? array_values($d['clients']) : $def['clients'],
            'distanceKm' => (int) ($d['distanceKm'] ?? $def['distanceKm']), 'maxClaudeEur' => (float) ($d['maxClaudeEur'] ?? $def['maxClaudeEur']),
            'maxProspeoCredits' => (int) ($d['maxProspeoCredits'] ?? $def['maxProspeoCredits'])];
    }

    public function saveSettings(array $in): array
    {
        $clients = [];
        foreach (is_array($in['clients'] ?? null) ? $in['clients'] : (preg_split('~\R|,~', (string) ($in['clients'] ?? '')) ?: []) as $c) {
            $c = trim((string) $c);
            if ($c === '') continue;
            if (mb_strlen($c) > 80) throw new ValidationError('A client name is too long.');
            if (!in_array($c, $clients, true)) $clients[] = $c;
        }
        if (count($clients) > 200) throw new ValidationError('At most 200 clients.');
        $num = function (string $k, float $min, float $max) use ($in): float {
            $v = $in[$k] ?? null;
            if (!is_numeric($v) || (float) $v < $min || (float) $v > $max) throw new ValidationError("$k must be a number between $min and $max.");
            return (float) $v;
        };
        $s = ['clients' => $clients, 'distanceKm' => (int) $num('distanceKm', 5, 300), 'maxClaudeEur' => round($num('maxClaudeEur', 0.1, 20), 2),
            'maxProspeoCredits' => (int) $num('maxProspeoCredits', 1, 40)];
        JsonStore::write($this->store->dir . '/../' . self::SETTINGS_FILE, $s);
        Audit::event('sourcing_settings', ['user' => $this->user, 'clients' => count($clients), 'distanceKm' => $s['distanceKm'], 'maxClaudeEur' => $s['maxClaudeEur'], 'maxProspeoCredits' => $s['maxProspeoCredits']]);
        return $s;
    }

    // ------------------------------------------------------------------ Atlas jobs

    /** Open Atlas jobs (state active), cached 10 minutes (ids, roles and company names only). */
    public function projects(bool $fresh = false): array
    {
        if (!$this->atlas) return [];
        $file = $this->store->dir . '/../' . self::PROJECTS_FILE;
        $c = JsonStore::read($file, null);
        if (!$fresh && is_array($c) && ($c['t'] ?? 0) > ($this->now)() - 600) return $c['projects'];
        $out = [];
        for ($page = 1; $page <= 10; $page++) {
            $r = $this->atlas->get('/api/v1/projects', ['state' => 'active', 'page' => $page, 'pageSize' => 100]);
            foreach ($r['data'] ?? [] as $p) {
                if (!AtlasGuard::isUuid((string) ($p['id'] ?? '')) || !empty($p['deletedAt'])) continue;
                $out[] = ['id' => (string) $p['id'], 'name' => (string) ($p['jobRole'] ?? ''), 'company' => (string) ($p['company']['name'] ?? '')];
            }
            if ($page >= (int) ($r['pagination']['totalPages'] ?? 1)) break;
        }
        usort($out, fn ($a, $b) => strcasecmp($a['company'] . $a['name'], $b['company'] . $b['name']));
        JsonStore::write($file, ['t' => ($this->now)(), 'projects' => $out]);
        return $out;
    }

    /** The Atlas job that matches the ad: same company, best title overlap (null when no company matches). */
    public static function guessProject(array $projects, string $company, string $title): ?string
    {
        $ck = LeadSearch::companyKey($company);
        $tw = array_filter(explode(' ', BePlaces::norm($title)), fn ($w) => mb_strlen($w) > 2);
        $best = null;
        $bestScore = 0.0;
        foreach ($projects as $p) {
            if ($ck === '' || LeadSearch::companyKey((string) $p['company']) !== $ck) continue;
            $pw = array_filter(explode(' ', BePlaces::norm((string) $p['name'])), fn ($w) => mb_strlen($w) > 2);
            $score = 1 + ($tw && $pw ? count(array_intersect($tw, $pw)) / max(1, count(array_unique(array_merge($tw, $pw)))) : 0);
            if ($score > $bestScore) { $bestScore = $score; $best = (string) $p['id']; }
        }
        return $best;
    }

    // ------------------------------------------------------------------ new search: ad -> brief

    public function fetchJob(mixed $url): array
    {
        $url = is_string($url) ? trim($url) : '';
        if ($url === '' || strlen($url) > 2000 || !preg_match('~^https?://~i', $url)) throw new ValidationError('Paste the job URL (https://…).');
        $r = ($this->fetcher ?? new JobPageFetcher())->fetch($url);
        return $r['ok'] ? ['ok' => true, 'text' => $r['text'], 'host' => $r['host']] : ['ok' => false, 'needPaste' => true, 'reason' => $r['reason']];
    }

    public const BRIEF_SYSTEM = <<<'TXT'
You read one job advert for SwooScale, a Belgian recruitment agency, and turn it into a search brief. Use only what the advert says; leave a field empty (or "unknown") when the advert does not say it. Never invent.
- title: the job title as advertised. company: the hiring company (the end client, not an agency) or "" when hidden.
- officeCity / officeAddress: where the office is. officeDays: "yes" when office days or on-site work are required, "no" when fully remote, else "unknown".
- contractType: "permanent", "freelance" or "unknown".
- mustHaves: hard requirements only (required / must / minimum / vereist / exigé). One short item each, with check: years (years of experience), tech (a technology, tool, certification or method), language (a spoken language), other.
- niceToHaves: the rest of the wanted skills. languages: spoken languages asked for. seniority: junior, medior, senior, lead, head or c-level.
- searchTitles: 3 to 8 job titles that people doing this job use on LinkedIn in Belgium (English, and Dutch or French where common).
- keywords: up to 8 core skills or tools.
Answer with JSON only.
TXT;

    public const BRIEF_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'title' => ['type' => 'string'], 'company' => ['type' => 'string'], 'officeCity' => ['type' => 'string'], 'officeAddress' => ['type' => 'string'],
            'officeDays' => ['type' => 'string', 'enum' => ['yes', 'no', 'unknown']], 'contractType' => ['type' => 'string', 'enum' => ['permanent', 'freelance', 'unknown']],
            'mustHaves' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string'], 'check' => ['type' => 'string', 'enum' => self::CHECKS]],
                'required' => ['text', 'check'], 'additionalProperties' => false]],
            'niceToHaves' => ['type' => 'array', 'items' => ['type' => 'string']], 'languages' => ['type' => 'array', 'items' => ['type' => 'string']],
            'seniority' => ['type' => 'string'], 'searchTitles' => ['type' => 'array', 'items' => ['type' => 'string']], 'keywords' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['title', 'company', 'officeCity', 'officeAddress', 'officeDays', 'contractType', 'mustHaves', 'niceToHaves', 'languages', 'seniority', 'searchTitles', 'keywords'],
        'additionalProperties' => false,
    ];

    private function requireAi(): Llm
    {
        return $this->llm ?? throw new AppError(409, 'AI_OFF', 'Candidate Sourcing needs the Claude API: set ANTHROPIC_BACKEND to anthropic (with ANTHROPIC_API_KEY) in config.php.');
    }

    /** Read the ad with Claude and create a draft search with the brief for JP to edit. */
    public function createBrief(mixed $jobUrl, mixed $jobText): array
    {
        $llm = $this->requireAi();
        $url = is_string($jobUrl) ? trim($jobUrl) : '';
        if ($url !== '' && (strlen($url) > 2000 || !preg_match('~^https?://~i', $url))) throw new ValidationError('The job URL must start with https://');
        $text = is_string($jobText) ? trim($jobText) : '';
        if (mb_strlen($text) < 200) throw new ValidationError('The job text is too short: paste the whole advert.');
        $text = mb_substr($text, 0, 30000);
        $r = $llm->json('sourcing_brief', self::BRIEF_SYSTEM, '<data>' . json_encode(['jobUrl' => $url, 'jobDescription' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</data>',
            self::BRIEF_SCHEMA, 6000, 'low');
        $brief = self::cleanBrief($r['data']);
        $settings = $this->settings();
        $projects = [];
        try {
            $projects = $this->projects();
        } catch (\Throwable) {
            // no Atlas job list: JP picks later
        }
        $pid = self::guessProject($projects, $brief['company'], $brief['title']);
        $project = null;
        foreach ($projects as $p) if ($p['id'] === $pid) $project = $p;
        $now = ($this->now)();
        $s = ['id' => 's' . gmdate('YmdHis', $now) . bin2hex(random_bytes(2)), 'createdAt' => gmdate('c', $now), 'createdBy' => $this->user, 'status' => 'draft', 'phase' => '',
            'jobUrl' => $url, 'jobText' => $text, 'contract' => ($r['data']['contractType'] ?? '') === 'freelance' ? 'freelance' : 'permanent', 'project' => $project,
            'brief' => $brief, 'distanceKm' => $settings['distanceKm'], 'office' => null, 'limits' => ['maxClaudeEur' => $settings['maxClaudeEur'], 'maxProspeoCredits' => $settings['maxProspeoCredits']],
            'clients' => $settings['clients'], 'progress' => ['page' => 1, 'pages' => null, 'prospeoDone' => false, 'atlasDone' => false, 'projectDone' => false, 'log' => []],
            'usage' => ['prospeoCredits' => 0, 'claudeEur' => round((float) $r['eur'], 4), 'claudeCalls' => 1, 'titles' => [], 'location' => ''],
            'inProject' => ['ids' => [], 'slugs' => [], 'names' => []], 'earlier' => [], 'candidates' => [], 'research' => ['waiting' => true, 'doneAt' => null], 'file' => null, 'error' => null];
        $s['office'] = self::office($s['brief']);
        $this->store->create($s);
        Audit::event('sourcing_brief', ['user' => $this->user, 'search' => $s['id'], 'chars' => mb_strlen($text), 'project' => $project ? 'preselected' : 'none', 'eur' => round((float) $r['eur'], 4)]);
        return $this->view($s['id']) + ['projects' => $projects];
    }

    private static function strList(mixed $v, int $max, int $len): array
    {
        $out = [];
        foreach (is_array($v) ? $v : (preg_split('~\R~', (string) $v) ?: []) as $x) {
            $x = is_string($x) ? trim(preg_replace('~\s+~u', ' ', $x) ?? '') : '';
            if ($x !== '' && mb_strlen($x) <= $len && !in_array($x, $out, true)) $out[] = $x;
        }
        return array_slice($out, 0, $max);
    }

    /** A brief from the AI or from JP's edits: known keys only, bounded lengths. */
    public static function cleanBrief(mixed $b): array
    {
        $b = is_array($b) ? $b : [];
        $str = fn (string $k, int $len) => mb_substr(trim((string) (is_scalar($b[$k] ?? null) ? $b[$k] : '')), 0, $len);
        $must = [];
        foreach (is_array($b['mustHaves'] ?? null) ? $b['mustHaves'] : [] as $m) {
            $t = is_array($m) ? trim((string) ($m['text'] ?? '')) : trim((string) $m);
            if ($t === '' || mb_strlen($t) > 200) continue;
            $check = is_array($m) && in_array($m['check'] ?? '', self::CHECKS, true) ? $m['check'] : (SourcingRules::language($t) ? 'language' : (preg_match('~\byears?\b|\bjaar\b|\bans\b~i', $t) ? 'years' : 'other'));
            $must[] = ['text' => $t, 'check' => $check, 'allowUnverified' => is_array($m) && ($m['allowUnverified'] ?? false) === true];
        }
        $days = $b['officeDays'] ?? 'unknown';
        if ($days === true) $days = 'yes';
        if ($days === false) $days = 'no';
        return ['title' => $str('title', 150), 'company' => $str('company', 150), 'officeCity' => $str('officeCity', 100), 'officeAddress' => $str('officeAddress', 200),
            'officeDays' => in_array($days, ['yes', 'no'], true) ? $days : 'unknown', 'mustHaves' => array_slice($must, 0, 12),
            'niceToHaves' => self::strList($b['niceToHaves'] ?? [], 15, 150), 'languages' => self::strList($b['languages'] ?? [], 6, 40),
            'seniority' => $str('seniority', 40), 'titles' => self::strList($b['titles'] ?? $b['searchTitles'] ?? [], 10, 100),
            'keywords' => self::strList($b['keywords'] ?? [], 10, 100)];
    }

    /** The office on the map (address first, then city), or null. */
    public static function office(array $brief): ?array
    {
        foreach ([$brief['officeAddress'] ?? '', $brief['officeCity'] ?? ''] as $q) {
            if (trim((string) $q) !== '' && ($p = BePlaces::find((string) $q))) return $p;
        }
        return null;
    }

    /** JP's edits to a draft: brief, Permanent / Freelance, Atlas job, distance limit. */
    public function save(string $id, array $in): array
    {
        $projects = null;
        $s = $this->store->update($id, function ($s) use ($in, &$projects) {
            if ($s['status'] !== 'draft') throw new AppError(409, 'STARTED', 'This search has started: the brief can no longer change.');
            if (isset($in['brief'])) {
                $s['brief'] = self::cleanBrief($in['brief']);
                $s['office'] = self::office($s['brief']);
            }
            if (isset($in['contract'])) $s['contract'] = $in['contract'] === 'freelance' ? 'freelance' : 'permanent';
            if (isset($in['distanceKm'])) {
                $km = (int) $in['distanceKm'];
                $max = $this->settings()['distanceKm'];
                if ($km < 5 || $km > $max) throw new ValidationError("The distance limit must be between 5 and $max km.");
                $s['distanceKm'] = $km;
            }
            if (array_key_exists('projectId', $in)) {
                $pid = (string) ($in['projectId'] ?? '');
                if ($pid === '') $s['project'] = null;
                else {
                    $projects ??= $this->projects();
                    $hit = array_values(array_filter($projects, fn ($p) => $p['id'] === $pid))[0] ?? null;
                    if (!$hit) throw new ValidationError('That Atlas job is not open (any more).');
                    $s['project'] = $hit;
                }
            }
            return $s;
        });
        return $this->view($s['id']);
    }

    public function start(string $id): array
    {
        $this->requireAi();
        if (!$this->prospeo && !$this->pool) throw new AppError(409, 'NO_SOURCE', 'Neither Prospeo nor the Atlas pool is connected.');
        $s = $this->store->update($id, function ($s) {
            if ($s['status'] !== 'draft') return $s; // a second click: already running
            if (!$s['brief']['titles'] && !$s['brief']['keywords']) throw new ValidationError('Add at least one job title to search for.');
            if (!$s['project']) throw new ValidationError('Pick the Atlas job first (the shortlist is pushed there).');
            $s['status'] = 'running';
            $s['phase'] = 'prospeo';
            $s['startedAt'] = gmdate('c', ($this->now)());
            $s['progress']['log'][] = 'Started by ' . $this->user;
            return $s;
        });
        Audit::event('sourcing_start', ['user' => $this->user, 'search' => $id]);
        return $this->view($s['id']);
    }

    // ------------------------------------------------------------------ the background job (one step per call)

    /**
     * Advance a running search by one bounded unit of work (one Prospeo page, up to 20 Atlas reads, the Atlas job's candidates,
     * the rules, one scoring batch of 20, the Excel file). Called by the browser while the page is open and by the cron.
     * Only one step of a search runs at a time (a second caller gets the current state back).
     */
    public function step(string $id): array
    {
        $this->store->file($id);
        $lock = $this->store->dir . '/' . $id . '.step.lock';
        $fh = fopen($lock, 'c');
        if (!$fh) throw new \RuntimeException('Cannot open lock');
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) return $this->view($id) + ['busy' => true];
            $s = $this->store->get($id);
            if ($s['status'] !== 'running') return $this->view($id);
            try {
                $this->advance($s);
            } catch (AppError $e) {
                // stop cleanly on a hard error (no credits, budget, key refused); what was found so far stays
                $msg = $e->getMessage();
                $this->store->update($id, function ($s) use ($msg, $e) {
                    $s['progress']['log'][] = 'Stopped: ' . $msg;
                    if (in_array($e->errCode, ['PROSPEO_DAILY_CAP', 'PROSPEO_NO_CREDITS', 'PROSPEO_BUSY'], true) && $s['phase'] === 'prospeo') {
                        $s['progress']['prospeoDone'] = true;
                        $s['phase'] = 'atlas';
                    } else {
                        $s['error'] = $msg;
                        $s['status'] = 'failed';
                    }
                    return $s;
                });
            }
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        return $this->view($id);
    }

    private function log(array &$s, string $line): void
    {
        $s['progress']['log'][] = $line;
        $s['progress']['log'] = array_slice($s['progress']['log'], -60);
    }

    private function advance(array $s): void
    {
        $id = $s['id'];
        switch ($s['phase']) {
            case 'prospeo':
                $this->prospeoStep($id);
                return;
            case 'atlas':
                $this->atlasStep($id);
                return;
            case 'project':
                $this->projectStep($id);
                return;
            case 'rules':
                $this->store->update($id, function ($s) {
                    $this->applyRules($s);
                    $s['phase'] = 'score';
                    return $s;
                });
                return;
            case 'score':
                $this->scoreStep($id);
                return;
            case 'finish':
                $this->store->update($id, function ($s) {
                    $s['status'] = 'done';
                    $s['phase'] = 'done';
                    $s['doneAt'] = gmdate('c', ($this->now)());
                    $n = SourcingStore::counts($s);
                    $this->log($s, "Done: {$n['shortlist']} shortlisted, {$n['excluded']} excluded, {$n['held']} held back");
                    return $s;
                });
                $this->publish($id);
                Audit::event('sourcing_done', ['search' => $id] + SourcingStore::counts($this->store->get($id)));
                return;
            default:
                $this->store->update($id, function ($s) {
                    $s['phase'] = 'finish';
                    return $s;
                });
        }
    }

    /** Add people to a search, merging duplicates (LinkedIn profile, then name + company). @return int added */
    private static function merge(array &$s, array $people): int
    {
        $seen = [];
        foreach ($s['candidates'] as $i => $c) foreach (SourcingRules::keys($c) as $k) $seen[$k] = $i;
        $added = 0;
        foreach ($people as $p) {
            $hit = null;
            foreach (SourcingRules::keys($p) as $k) if (isset($seen[$k])) { $hit = $seen[$k]; break; }
            if ($hit !== null) {
                $c = &$s['candidates'][$hit];
                foreach (['atlasId', 'prospeoId', 'linkedin', 'location', 'company', 'title'] as $f) if (($c[$f] ?? '') === '' && ($p[$f] ?? '') !== '') $c[$f] = $p[$f];
                if (($p['profile'] ?? '') !== '' && !str_contains((string) $c['profile'], (string) $p['profile'])) $c['profile'] = mb_substr($c['profile'] . "\n" . $p['profile'], 0, 6000);
                if (!in_array($p['source'], $c['sources'], true)) $c['sources'][] = $p['source'];
                unset($c);
                continue;
            }
            $p['id'] = 'c' . (count($s['candidates']) + 1);
            $s['candidates'][] = $p;
            foreach (SourcingRules::keys($p) as $k) $seen[$k] = count($s['candidates']) - 1;
            $added++;
        }
        return $added;
    }

    public static function candidate(array $f): array
    {
        $name = trim((string) ($f['name'] ?? ''));
        return ['id' => '', 'source' => (string) $f['source'], 'sources' => [(string) $f['source']], 'prospeoId' => (string) ($f['prospeoId'] ?? ''), 'atlasId' => (string) ($f['atlasId'] ?? ''),
            'name' => mb_substr($name, 0, 120), 'linkedin' => SourcingRules::linkedinUrl((string) ($f['linkedin'] ?? '')), 'company' => mb_substr(trim((string) ($f['company'] ?? '')), 0, 150),
            'title' => mb_substr(trim((string) ($f['title'] ?? '')), 0, 200), 'headline' => mb_substr(trim((string) ($f['headline'] ?? '')), 0, 300),
            'location' => mb_substr(trim((string) ($f['location'] ?? '')), 0, 150), 'country' => (string) ($f['country'] ?? ''), 'profile' => mb_substr((string) ($f['profile'] ?? ''), 0, 6000),
            'research' => $f['research'] ?? null, 'distanceKm' => null, 'region' => null, 'employment' => 'unclear', 'employmentNote' => '', 'score' => null, 'reason' => '',
            'skills' => [], 'years' => null, 'dutch' => null, 'french' => null, 'english' => null, 'mustHaves' => [], 'flags' => [], 'status' => 'pending', 'ruled' => false,
            'gate' => null, 'why' => '', 'push' => null, 'email' => null, 'phone' => null, 'addedBy' => $f['addedBy'] ?? null];
    }

    /** One Prospeo person (search-person result) as a candidate; the profile text is what Claude may read (never emails or phones). */
    public static function fromProspeo(array $x): array
    {
        $p = $x['person'] ?? [];
        $co = $x['company'] ?? [];
        $loc = $p['location'] ?? [];
        $lines = [];
        $title = (string) ($p['current_job_title'] ?? '');
        $company = (string) ($co['name'] ?? $p['current_company_name'] ?? '');
        if ($title !== '') $lines[] = "Current: $title" . ($company !== '' ? " at $company" : '');
        if (($p['headline'] ?? '') !== '') $lines[] = 'Headline: ' . $p['headline'];
        foreach (array_slice(is_array($p['job_history'] ?? null) ? $p['job_history'] : [], 0, 12) as $j) {
            if (!is_array($j)) continue;
            $from = trim(($j['start_year'] ?? '') . (isset($j['start_month']) ? '-' . $j['start_month'] : ''));
            $to = !empty($j['current']) ? 'now' : trim(($j['end_year'] ?? '') . (isset($j['end_month']) ? '-' . $j['end_month'] : ''));
            $lines[] = 'Job: ' . ($j['title'] ?? '') . ' at ' . ($j['company_name'] ?? '') . ($from !== '' ? " ($from – $to)" : '');
        }
        if (is_array($p['skills'] ?? null) && $p['skills']) $lines[] = 'Skills: ' . implode(', ', array_slice(array_map('strval', $p['skills']), 0, 40));
        if (is_array($p['languages'] ?? null) && $p['languages']) $lines[] = 'Languages: ' . implode(', ', array_map(fn ($l) => is_array($l) ? (string) ($l['name'] ?? '') : (string) $l, $p['languages']));
        if (($p['summary'] ?? '') !== '') $lines[] = 'About: ' . mb_substr((string) $p['summary'], 0, 1500);
        $location = trim(implode(', ', array_filter([$loc['city'] ?? null, $loc['state'] ?? null, $loc['country'] ?? null])));
        if ($location !== '') $lines[] = "Location: $location";
        return self::candidate(['source' => 'prospeo', 'prospeoId' => (string) ($p['person_id'] ?? ''), 'name' => (string) ($p['full_name'] ?? trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''))),
            'linkedin' => (string) ($p['linkedin_url'] ?? ''), 'company' => $company, 'title' => $title, 'headline' => (string) ($p['headline'] ?? ''),
            'location' => $location, 'country' => (string) ($loc['country'] ?? ''), 'profile' => implode("\n", $lines)]);
    }

    private function prospeoStep(string $id): void
    {
        $s = $this->store->get($id);
        $pr = $s['progress'];
        $stop = null;
        if (!$this->prospeo) $stop = 'Prospeo is not connected: skipped';
        elseif (count($s['candidates']) >= self::TARGET_RAW) $stop = 'Prospeo: ' . count($s['candidates']) . ' profiles found';
        elseif ($pr['pages'] !== null && $pr['page'] > $pr['pages']) $stop = 'Prospeo: no more pages';
        elseif ($s['usage']['prospeoCredits'] >= $s['limits']['maxProspeoCredits']) $stop = 'Prospeo: search credit limit for this search reached (' . $s['limits']['maxProspeoCredits'] . ')';
        if ($stop !== null) {
            $this->store->update($id, function ($s) use ($stop) {
                $this->log($s, $stop);
                $s['progress']['prospeoDone'] = true;
                $s['phase'] = 'atlas';
                return $s;
            });
            return;
        }
        $titles = $s['brief']['titles'];
        $location = $s['usage']['location'] ?: $this->belgium();
        $filters = MarketSearch::toProspeo($titles ? ['titles' => $titles, 'locations' => [$location]] : ['keywords' => array_slice($s['brief']['keywords'], 0, 5), 'locations' => [$location]]);
        $this->ledger->assertCan(1, 'a search page');
        $r = $this->prospeo->call('POST', '/search-person', ['page' => $pr['page'], 'filters' => $filters]);
        $results = ($r['error_code'] ?? '') === 'NO_RESULTS' ? [] : (is_array($r['results'] ?? null) ? $r['results'] : []);
        $credits = $results && empty($r['free']) ? 1 : 0;
        $this->ledger->add($credits);
        $people = array_map([self::class, 'fromProspeo'], array_filter($results, fn ($x) => is_array($x) && ($x['person']['person_id'] ?? '') !== ''));
        $pages = (int) ($r['pagination']['total_page'] ?? ($results ? $pr['page'] : 0));
        $this->store->update($id, function ($s) use ($people, $credits, $pages, $titles, $location, $results) {
            $added = self::merge($s, $people);
            $s['usage']['prospeoCredits'] += $credits;
            $s['usage']['titles'] = $titles;
            $s['usage']['location'] = $location;
            $s['progress']['pages'] = $pages;
            $this->log($s, 'Prospeo page ' . $s['progress']['page'] . ': ' . count($results) . " people, $added new" . ($credits ? '' : ' (free)'));
            $s['progress']['page']++;
            if (!$results) {
                $s['progress']['prospeoDone'] = true;
                $s['phase'] = 'atlas';
            }
            return $s;
        });
        Audit::event('sourcing_prospeo', ['search' => $id, 'results' => count($results), 'credits' => $credits]);
    }

    private function belgium(): string
    {
        try {
            $r = $this->prospeo->call('POST', '/search-suggestions', ['location_search' => 'Belgium']);
            foreach ($r['location_suggestions'] ?? [] as $x) if (strcasecmp((string) ($x['name'] ?? ''), 'Belgium') === 0) return (string) $x['name'];
        } catch (AppError) {
        }
        return 'Belgium';
    }

    /** Matching people from the Atlas pool: the title index (current titles), then one read-only GET /people/{id} each. */
    private function atlasStep(string $id): void
    {
        $s = $this->store->get($id);
        $todo = $s['progress']['atlasTodo'] ?? null;
        if ($todo === null) {
            $todo = [];
            $note = 'Atlas pool: not connected';
            if ($this->pool && ($idx = $this->pool->index())) {
                $sw = $this->pool->map()['seniorityWords'] ?? [];
                $terms = array_values(array_unique(array_filter(array_map(fn ($t) => ListMap::normaliseTitle((string) $t, $sw), $s['brief']['titles']))));
                $hits = TitleIndex::matching($idx->entries, $terms);
                $todo = array_slice(array_map(fn ($e) => (string) $e['personId'], $hits), 0, self::ATLAS_POOL_MAX);
                $note = 'Atlas pool: ' . count($hits) . ' matching titles' . (count($hits) > count($todo) ? ', reading the newest ' . count($todo) : '');
            } elseif ($this->pool) {
                $note = 'Atlas pool: title index not built yet (skipped)';
            }
            $this->store->update($id, function ($s) use ($todo, $note) {
                $s['progress']['atlasTodo'] = $todo;
                $this->log($s, $note);
                if (!$todo) { $s['progress']['atlasDone'] = true; $s['phase'] = 'project'; }
                return $s;
            });
            return;
        }
        $batch = array_slice($todo, 0, self::ATLAS_READS_PER_STEP);
        $people = [];
        foreach ($batch as $pid) {
            try {
                $p = $this->atlas->get("/api/v1/people/$pid")['data'] ?? [];
            } catch (NotFoundError) {
                continue;
            }
            $li = '';
            foreach ($p['identities'] ?? [] as $idn) if (($idn['type'] ?? '') === 'linkedin') { $li = (string) $idn['value']; break; }
            $addr = $p['address'] ?? [];
            $loc = trim(implode(', ', array_filter([$addr['city'] ?? null, $addr['country'] ?? null]))) ?: (string) ($addr['formattedAddress'] ?? '');
            $role = (string) ($p['headline']['role'] ?? '');
            $company = (string) ($p['headline']['company'] ?? '');
            $lines = ["Current: $role" . ($company !== '' ? " at $company" : '')];
            foreach (array_slice(is_array($p['experience'] ?? null) ? $p['experience'] : [], 0, 12) as $j) {
                $lines[] = 'Job: ' . ($j['role'] ?? '') . ' at ' . ($j['companyName'] ?? '') . ' (' . substr((string) ($j['startDate'] ?? ''), 0, 7) . ' – ' . (($j['endDate'] ?? null) ? substr((string) $j['endDate'], 0, 7) : 'now') . ')';
            }
            if ($loc !== '') $lines[] = "Location: $loc";
            $people[] = self::candidate(['source' => 'atlas', 'atlasId' => $pid, 'name' => trim(($p['firstName'] ?? '') . ' ' . ($p['lastName'] ?? '')), 'linkedin' => $li,
                'company' => $company, 'title' => $role, 'location' => $loc, 'country' => (string) ($addr['country'] ?? ''), 'profile' => implode("\n", $lines)]);
        }
        $this->store->update($id, function ($s) use ($batch, $people) {
            $s['progress']['atlasTodo'] = array_values(array_slice($s['progress']['atlasTodo'], count($batch)));
            $added = self::merge($s, $people);
            $this->log($s, 'Atlas pool: read ' . count($batch) . " people, $added new");
            if (!$s['progress']['atlasTodo']) { $s['progress']['atlasDone'] = true; $s['phase'] = 'project'; }
            return $s;
        });
    }

    /** Who is already in the Atlas job (any stage, rejected too) and who an earlier search for the same job found. */
    private function projectStep(string $id): void
    {
        $s = $this->store->get($id);
        $in = ['ids' => [], 'slugs' => [], 'names' => []];
        if ($this->atlas && $s['project']) {
            for ($page = 1; $page <= 30; $page++) {
                $r = $this->atlas->get('/api/v1/projects/' . $s['project']['id'] . '/candidates', ['expand' => 'identities', 'page' => $page, 'pageSize' => 100]);
                foreach ($r['data'] ?? [] as $c) {
                    $p = $c['person'] ?? [];
                    $label = !empty($c['rejectedAt']) ? 'rejected' : (string) ($c['stage']['name'] ?? 'in the job');
                    if (($p['id'] ?? '') !== '') $in['ids'][(string) $p['id']] = $label;
                    foreach ($p['identities'] ?? [] as $idn) if (($idn['type'] ?? '') === 'linkedin' && ($sl = SourcingRules::slug((string) $idn['value']))) $in['slugs'][$sl] = $label;
                    $n = SourcingRules::nameKey(trim(($p['firstName'] ?? $c['firstName'] ?? '') . ' ' . ($p['lastName'] ?? $c['lastName'] ?? '')));
                    if ($n !== '') $in['names'][$n] = $label;
                }
                if (empty($r['pagination']['hasMore'])) break;
            }
        }
        // earlier rounds: other searches for the same Atlas job, started before this one
        $earlier = ['slugs' => [], 'names' => []];
        if ($s['project']) {
            foreach ($this->store->all(($this->now)()) as $row) {
                if ($row['id'] === $id || ($row['project']['id'] ?? '') !== $s['project']['id'] || strcmp((string) $row['createdAt'], (string) $s['createdAt']) >= 0) continue;
                try {
                    $o = $this->store->get($row['id']);
                } catch (AppError) {
                    continue;
                }
                $when = substr((string) $o['createdAt'], 0, 10);
                foreach ($o['candidates'] as $c) {
                    if ($sl = SourcingRules::slug((string) $c['linkedin'])) $earlier['slugs'][$sl] ??= $when;
                    $n = SourcingRules::nameKey((string) $c['name']);
                    if ($n !== '') $earlier['names'][$n] ??= $when;
                }
            }
        }
        $this->store->update($id, function ($s) use ($in, $earlier) {
            $s['inProject'] = $in;
            $s['earlier'] = $earlier;
            $s['progress']['projectDone'] = true;
            $this->log($s, 'Atlas job: ' . count($in['ids']) . ' people already in it; earlier searches for this job: ' . count($earlier['slugs'] + $earlier['names']) . ' people');
            $s['phase'] = 'rules';
            return $s;
        });
    }

    /** The hard rules that need no AI, on every new person (each exclusion gets one reason; flags add up). */
    public function applyRules(array &$s): void
    {
        $office = $s['office'];
        foreach ($s['candidates'] as &$c) {
            if (!empty($c['ruled'])) continue;
            $c['ruled'] = true;
            $c['flags'] = [];
            $slug = SourcingRules::slug((string) $c['linkedin']);
            $nk = SourcingRules::nameKey((string) $c['name']);
            $ex = function (string $why) use (&$c) { $c['status'] = 'excluded'; $c['why'] = $why; };
            if (($slug && isset($s['earlier']['slugs'][$slug])) || ($nk !== '' && isset($s['earlier']['names'][$nk]))) {
                $ex('Already in an earlier search for this Atlas job (' . ($s['earlier']['slugs'][$slug] ?? $s['earlier']['names'][$nk] ?? '') . ')');
                continue;
            }
            $inJob = ($c['atlasId'] !== '' ? ($s['inProject']['ids'][$c['atlasId']] ?? null) : null) ?? ($slug ? ($s['inProject']['slugs'][$slug] ?? null) : null) ?? ($nk !== '' ? ($s['inProject']['names'][$nk] ?? null) : null);
            if ($inJob !== null) {
                $ex('Already in the Atlas job (' . $inJob . ')');
                continue;
            }
            // location: in Belgium and within the distance limit (straight line), unknown = keep + flag
            $country = $c['country'] !== '' ? (BePlaces::country($c['country']) ?? $c['country']) : BePlaces::country((string) $c['location']);
            if ($country !== null && $country !== 'Belgium') {
                $ex("Lives outside Belgium ($country)");
                continue;
            }
            $place = BePlaces::find((string) $c['location']);
            $c['region'] = $place['region'] ?? BePlaces::region((string) $c['location']);
            if ($place && $office) {
                $c['distanceKm'] = (int) round(BePlaces::km($office, $place));
                if ($c['distanceKm'] > $s['distanceKm']) {
                    $ex("Lives {$c['distanceKm']} km from the office (limit {$s['distanceKm']} km)");
                    continue;
                }
            } elseif (!$place) {
                $c['flags'][] = 'Location unverified';
            } else {
                $c['flags'][] = 'Office location unknown: distance not checked';
            }
            // employment markers on the profile itself
            [$type, $ev] = SourcingRules::employment((string) $c['title'], (string) $c['headline'], (string) $c['company'], (string) $c['name']);
            if ($type !== 'unknown') { $c['employment'] = $type; $c['employmentNote'] = $ev; }
            if ($s['contract'] === 'permanent' && in_array($type, ['freelance', 'interim', 'founder', 'own_company'], true)) {
                $ex(match ($type) { 'freelance' => 'Freelancer / self-employed', 'interim' => 'Interim', 'founder' => 'Founder / runs a company', default => 'Runs own company (BV)' } . " ($ev): permanent search");
                continue;
            }
            // SwooScale clients' employees are held back (JP can release them)
            if ($cl = SourcingRules::client((string) $c['company'], $s['clients'])) {
                $c['status'] = 'held';
                $c['why'] = "Held back: works at client ($cl)";
            }
        }
        unset($c);
    }

    public const SCORE_SYSTEM = <<<'TXT'
You score candidate profiles against a search brief for SwooScale, a Belgian recruitment agency. Use ONLY facts visible in each profile. Never guess and never invent: when the profile does not say something, answer that it is not visible (status not_visible, years null, empty evidence).
For every candidate (by ref):
- score: 0-100, overall fit with the brief. reason: one line (max 25 words) on why.
- skills: skills and tools from the profile that matter for this job; only words that appear in the profile.
- years: years of relevant professional experience computed from the dates in the profile, else null. yearsEvidence: the dates you used, else "".
- languagesListed: spoken languages the profile explicitly lists. profileLanguage: the language the profile text is written in (dutch, french, english, other, unknown).
- employment: employee (works for an employer), freelance (freelance, self-employed, contractor), interim, own_company (runs their own BV or company), founder (founder, co-founder or owner, also next to a job), unclear. employmentEvidence: a short quote, else "".
- mustHaves: one entry per must-have of the brief (by index): met = the profile clearly shows it (quote the evidence), missing = the profile clearly contradicts it (e.g. fewer years than asked), not_visible = the profile does not say.
Answer with JSON only.
TXT;

    public const SCORE_SCHEMA = [
        'type' => 'object',
        'properties' => ['results' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'properties' => [
                'ref' => ['type' => 'string'], 'score' => ['type' => 'integer'], 'reason' => ['type' => 'string'],
                'skills' => ['type' => 'array', 'items' => ['type' => 'string']], 'years' => ['type' => ['integer', 'null']], 'yearsEvidence' => ['type' => 'string'],
                'languagesListed' => ['type' => 'array', 'items' => ['type' => 'string']],
                'profileLanguage' => ['type' => 'string', 'enum' => ['dutch', 'french', 'english', 'other', 'unknown']],
                'employment' => ['type' => 'string', 'enum' => ['employee', 'freelance', 'interim', 'own_company', 'founder', 'unclear']], 'employmentEvidence' => ['type' => 'string'],
                'mustHaves' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['index' => ['type' => 'integer'],
                    'status' => ['type' => 'string', 'enum' => ['met', 'missing', 'not_visible']], 'evidence' => ['type' => 'string']],
                    'required' => ['index', 'status', 'evidence'], 'additionalProperties' => false]],
            ],
            'required' => ['ref', 'score', 'reason', 'skills', 'years', 'yearsEvidence', 'languagesListed', 'profileLanguage', 'employment', 'employmentEvidence', 'mustHaves'],
            'additionalProperties' => false,
        ]]],
        'required' => ['results'], 'additionalProperties' => false,
    ];

    private function estimate(string $payload): float
    {
        if ($this->llm instanceof MockLlm) return 0.01;
        [$in, $out] = AnthropicLlm::price($this->llm->model());
        $rate = ($this->config['ANTHROPIC_USD_TO_EUR'] ?? '') !== '' ? (float) $this->config['ANTHROPIC_USD_TO_EUR'] : 0.92;
        return (strlen(self::SCORE_SYSTEM . $payload) / 3 * $in + 8000 * 0.6 * $out) / 1_000_000 * $rate;
    }

    private static function toScore(array $c): bool
    {
        return !empty($c['ruled']) && $c['score'] === null && empty($c['notScored']) && in_array($c['status'], ['pending', 'held'], true);
    }

    /** One scoring batch (20 profiles) with Claude, then the must-have gates. Stops at the search's Claude budget. */
    private function scoreStep(string $id): void
    {
        $s = $this->store->get($id);
        $batch = array_slice(array_values(array_filter($s['candidates'], [self::class, 'toScore'])), 0, self::SCORE_BATCH);
        if (!$batch) {
            $this->store->update($id, function ($s) {
                $s['phase'] = 'finish';
                return $s;
            });
            return;
        }
        $brief = ['title' => $s['brief']['title'], 'company' => $s['brief']['company'], 'contract' => $s['contract'], 'seniority' => $s['brief']['seniority'],
            'mustHaves' => array_map(fn ($m, $i) => ['index' => $i, 'text' => $m['text'], 'check' => $m['check']], $s['brief']['mustHaves'], array_keys($s['brief']['mustHaves'])),
            'niceToHaves' => $s['brief']['niceToHaves'], 'languages' => $s['brief']['languages'], 'keywords' => $s['brief']['keywords']];
        $payload = json_encode(['brief' => $brief, 'candidates' => array_map(fn ($c) => ['ref' => $c['id'], 'profile' => $c['profile']], $batch)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $est = $this->estimate((string) $payload);
        if ($s['usage']['claudeEur'] + $est > $s['limits']['maxClaudeEur']) {
            $this->store->update($id, function ($s) {
                $n = 0;
                foreach ($s['candidates'] as &$c) {
                    if (!self::toScore($c)) continue;
                    $c['notScored'] = true;
                    $c['flags'][] = 'Not scored: the Claude budget for this search (€' . number_format($s['limits']['maxClaudeEur'], 2) . ') is used up; check the must-haves yourself';
                    if ($c['status'] === 'pending') $c['status'] = 'shortlist';
                    $n++;
                }
                unset($c);
                $this->log($s, "Claude budget for this search reached: $n people not scored");
                $s['phase'] = 'finish';
                return $s;
            });
            return;
        }
        $r = $this->requireAi()->json('sourcing_score', self::SCORE_SYSTEM, '<data>' . $payload . '</data>', self::SCORE_SCHEMA, 8000, 'medium');
        $byRef = [];
        foreach ($r['data']['results'] ?? [] as $x) if (is_array($x)) $byRef[(string) ($x['ref'] ?? '')] = $x;
        $refs = array_column($batch, 'id');
        $this->store->update($id, function ($s) use ($byRef, $refs, $r) {
            $s['usage']['claudeEur'] = round($s['usage']['claudeEur'] + (float) $r['eur'], 4);
            $s['usage']['claudeCalls']++;
            foreach ($s['candidates'] as &$c) {
                if (!in_array($c['id'], $refs, true)) continue;
                $x = $byRef[$c['id']] ?? null;
                if ($x === null) { // the AI skipped this one: no score, never a made-up one
                    $c['notScored'] = true;
                    $c['flags'][] = 'Not scored (no AI answer): check this profile yourself';
                    if ($c['status'] === 'pending') $c['status'] = 'shortlist';
                    continue;
                }
                $this->applyScore($s, $c, $x);
            }
            unset($c);
            $this->log($s, 'Scored ' . count($refs) . ' profiles (€' . number_format((float) $r['eur'], 3) . ')');
            return $s;
        });
        Audit::event('sourcing_score', ['search' => $id, 'profiles' => count($refs), 'eur' => round((float) $r['eur'], 4)]);
    }

    /** The AI's answer for one person -> score, columns, languages, employment and the must-have gates (nothing invented). */
    public function applyScore(array $s, array &$c, array $x): void
    {
        $profile = Phrases::lower((string) $c['profile'] . ' ' . $c['title'] . ' ' . $c['headline']);
        $c['score'] = max(0, min(100, (int) ($x['score'] ?? 0)));
        $c['reason'] = mb_substr(trim((string) ($x['reason'] ?? '')), 0, 240);
        // skills: only words that are in the profile, spelled as on the profile
        $raw = (string) $c['profile'] . ' ' . $c['title'] . ' ' . $c['headline'];
        $skills = [];
        foreach (is_array($x['skills'] ?? null) ? $x['skills'] : [] as $k) {
            $k = trim((string) $k);
            $pos = $k === '' ? false : mb_stripos($raw, $k);
            if ($pos !== false) $skills[] = mb_substr($raw, $pos, mb_strlen($k));
        }
        $c['skills'] = array_slice(array_values(array_unique($skills)), 0, 12);
        $c['years'] = is_int($x['years'] ?? null) && trim((string) ($x['yearsEvidence'] ?? '')) !== '' && $x['years'] >= 0 && $x['years'] <= 60 ? $x['years'] : null;
        // languages: listed on the profile > profile written in it > where they live (Dutch: Flanders, French: Wallonia)
        $listed = array_map(fn ($l) => Phrases::lower((string) $l), is_array($x['languagesListed'] ?? null) ? $x['languagesListed'] : []);
        $names = ['dutch' => '~\b(dutch|nederlands|n[ée]erlandais|flemish|vlaams)\b~u', 'french' => '~\b(french|frans|fran[çc]ais)\b~u', 'english' => '~\b(english|engels|anglais)\b~u'];
        // "listed" = the AI says so AND the language is named on the profile itself
        $listedOn = fn (string $lang) => (bool) array_filter($listed, fn ($l) => SourcingRules::language($l) === $lang) && preg_match($names[$lang], $profile);
        $pl = (string) ($x['profileLanguage'] ?? 'unknown');
        foreach (['dutch' => ['F', 'Flanders'], 'french' => ['W', 'Wallonia'], 'english' => [null, null]] as $lang => [$reg, $regName]) {
            $c[$lang] = $listedOn($lang) ? 'Listed on profile' : ($pl === $lang ? 'Likely (profile in ' . ucfirst($lang) . ')'
                : ($reg !== null && $c['region'] === $reg ? "Likely (lives in $regName, confirm)" : 'Unknown'));
        }
        // employment: rule markers first; the AI only with a quote
        $emp = (string) ($x['employment'] ?? 'unclear');
        $empEv = trim((string) ($x['employmentEvidence'] ?? ''));
        if ($c['employmentNote'] === '') {
            $c['employment'] = $emp !== 'unclear' && ($emp === 'employee' || $empEv !== '') ? $emp : 'unclear';
            $c['employmentNote'] = $empEv;
        }
        if ($c['employment'] === 'unclear') $c['flags'][] = 'Freelance status unclear';
        // gates
        $gate = ['status' => 'shortlist', 'why' => ''];
        if ($s['contract'] === 'permanent' && in_array($c['employment'], ['freelance', 'interim', 'founder', 'own_company'], true)) {
            $gate = ['status' => 'excluded', 'why' => SourcingRules::EMPLOYMENT_LABELS[$c['employment']] . ($empEv !== '' ? " (\"" . mb_substr($empEv, 0, 80) . "\")" : '') . ': permanent search'];
        } elseif ($s['contract'] === 'freelance' && $c['employment'] === 'employee') {
            $gate = ['status' => 'excluded', 'why' => 'Employee' . ($empEv !== '' ? " (\"" . mb_substr($empEv, 0, 80) . "\")" : '') . ': freelance search'];
        }
        $mh = [];
        foreach (is_array($x['mustHaves'] ?? null) ? $x['mustHaves'] : [] as $m) if (is_array($m)) $mh[(int) ($m['index'] ?? -1)] = $m;
        $c['mustHaves'] = [];
        foreach ($s['brief']['mustHaves'] as $i => $must) {
            $a = $mh[$i] ?? [];
            $st = in_array($a['status'] ?? '', ['met', 'missing', 'not_visible'], true) ? $a['status'] : 'not_visible';
            $ev = mb_substr(trim((string) ($a['evidence'] ?? '')), 0, 200);
            if ($st === 'met' && $ev === '') $st = 'not_visible'; // no quote, no proof
            if ($must['check'] === 'years' && $st === 'met' && $c['years'] === null) $st = 'not_visible';
            if ($must['check'] === 'language' && ($lang = SourcingRules::language($must['text']))) {
                $st = $c[$lang] === 'Listed on profile' ? 'met' : ($st === 'missing' ? 'missing' : 'not_visible');
            }
            $c['mustHaves'][] = ['text' => $must['text'], 'status' => $st, 'evidence' => $ev];
            if ($gate['status'] === 'excluded') continue;
            if ($st === 'missing') $gate = ['status' => 'excluded', 'why' => 'Missing must-have: ' . $must['text']];
            elseif ($st === 'not_visible') {
                if ($must['allowUnverified']) $c['flags'][] = 'Unverified – confirm on call: ' . $must['text'];
                else $gate = ['status' => 'excluded', 'why' => 'Must-have not visible on the profile: ' . $must['text']];
            }
        }
        $c['gate'] = $gate;
        if ($c['status'] === 'pending') {
            $c['status'] = $gate['status'];
            $c['why'] = $gate['why'];
        }
        $c['flags'] = array_values(array_unique($c['flags']));
    }

    // ------------------------------------------------------------------ results

    public function list(): array
    {
        return ['searches' => $this->store->all(($this->now)())] + $this->status();
    }

    public function view(string $id): array
    {
        $s = $this->store->get($id);
        $rank = fn ($c) => $c['score'] ?? -1;
        $cands = $s['candidates'];
        usort($cands, fn ($a, $b) => [$rank($b), $a['name']] <=> [$rank($a), $b['name']]);
        $out = [];
        foreach ($cands as $c) {
            $out[] = ['id' => $c['id'], 'source' => $c['sources'] ?? [$c['source']], 'name' => $c['name'], 'company' => $c['company'], 'title' => $c['title'], 'linkedin' => $c['linkedin'],
                'location' => $c['location'], 'distanceKm' => $c['distanceKm'], 'score' => $c['score'], 'reason' => $c['reason'], 'skills' => $c['skills'],
                'years' => $c['years'], 'dutch' => $c['dutch'] ?? null, 'french' => $c['french'] ?? null, 'english' => $c['english'] ?? null,
                'employment' => SourcingRules::EMPLOYMENT_LABELS[$c['employment']] ?? 'Unclear', 'flags' => $c['flags'], 'mustHaves' => $c['mustHaves'], 'status' => $c['status'],
                'why' => $c['why'], 'phone' => $c['status'] === 'approved' ? $c['phone'] : null, 'email' => $c['status'] === 'approved' ? $c['email'] : null,
                'push' => $c['push'] ? ['state' => $c['push']['state'], 'error' => $c['push']['error'] ?? null, 'steps' => $c['push']['steps'] ?? []] : null];
        }
        $langs = array_values(array_unique(array_filter(array_map(fn ($l) => SourcingRules::language((string) $l), $s['brief']['languages']))));
        foreach ($s['brief']['mustHaves'] as $m) if ($m['check'] === 'language' && ($l = SourcingRules::language($m['text']))) $langs[] = $l;
        $langs = array_values(array_unique(array_merge(['dutch'], $langs)));
        return ['search' => ['id' => $s['id'], 'createdAt' => $s['createdAt'], 'createdBy' => $s['createdBy'], 'status' => $s['status'], 'phase' => $s['phase'],
            'jobUrl' => $s['jobUrl'], 'contract' => $s['contract'], 'project' => $s['project'], 'brief' => $s['brief'], 'distanceKm' => $s['distanceKm'],
            'office' => $s['office'], 'limits' => $s['limits'], 'usage' => $s['usage'], 'clients' => $s['clients'], 'log' => $s['progress']['log'],
            'counts' => SourcingStore::counts($s), 'research' => $s['research'], 'file' => $s['file'], 'error' => $s['error'], 'languages' => $langs,
            'fileName' => $this->fileName($s)], 'candidates' => $out] + ['switches' => $this->status()];
    }

    private function candidateIndex(array $s, string $cid): int
    {
        foreach ($s['candidates'] as $i => $c) if ($c['id'] === $cid) return $i;
        throw new NotFoundError('Unknown candidate');
    }

    public function reject(string $id, string $cid): array
    {
        $this->store->update($id, function ($s) use ($cid) {
            $i = $this->candidateIndex($s, $cid);
            $c = &$s['candidates'][$i];
            if ($c['status'] === 'approved') throw new AppError(409, 'APPROVED', 'Already pushed to Atlas: reject them in Atlas.');
            $c['status'] = 'rejected';
            $c['why'] = 'Rejected by ' . $this->user;
            unset($c);
            return $s;
        });
        Audit::event('sourcing_reject', ['user' => $this->user, 'search' => $id, 'candidate' => $cid]);
        $this->publish($id);
        return $this->view($id);
    }

    /** A held-back client employee goes to the shortlist (or stays out when a must-have gate failed). */
    public function release(string $id, string $cid): array
    {
        $this->store->update($id, function ($s) use ($cid) {
            $i = $this->candidateIndex($s, $cid);
            $c = &$s['candidates'][$i];
            if ($c['status'] !== 'held') throw new AppError(409, 'NOT_HELD', 'Only held-back people can be released.');
            $gate = $c['gate'] ?? ['status' => 'shortlist', 'why' => ''];
            $c['status'] = $gate['status'];
            $c['why'] = $gate['why'];
            $c['flags'][] = 'Released by ' . $this->user . ' (works at a client)';
            unset($c);
            return $s;
        });
        Audit::event('sourcing_release', ['user' => $this->user, 'search' => $id, 'candidate' => $cid]);
        $this->publish($id);
        return $this->view($id);
    }

    // ------------------------------------------------------------------ approve -> Atlas

    /**
     * "Approve → Atlas": Prospeo email + mobile (the ~10-credit phone reveal happens ONLY here), then in Atlas: find the person
     * (LinkedIn URL, email) or create them, add them to the search's Atlas job (first stage) and add a person note.
     * Each step is recorded on the candidate, so a retry continues where it stopped and a double click never pushes twice.
     */
    public function approve(string $id, string $cid, bool $confirm): array
    {
        $s = $this->store->get($id);
        $c = $s['candidates'][$this->candidateIndex($s, $cid)];
        if (!in_array($c['status'], ['shortlist', 'approved'], true)) throw new AppError(409, 'NOT_SHORTLISTED', 'Only shortlisted people can be approved.');
        if (!$s['project']) throw new ValidationError('This search has no Atlas job.');
        if (($c['push']['state'] ?? '') === 'done') return $this->view($id) + ['message' => $c['name'] . ' is already in Atlas ✓'];
        $reveal = $c['source'] !== 'atlas' && empty($c['push']['steps']['enrich']);
        if (!$confirm) {
            throw new AppError(400, 'CONFIRM_REQUIRED', 'Approve ' . $c['name'] . '? ' . ($reveal ? 'Prospeo reveals their email and mobile (up to 11 credits). ' : '')
                . 'They are added to Atlas job "' . $s['project']['name'] . '" (first stage) with a note. Nothing is sent to the candidate.');
        }
        if (!$this->writesOn()) {
            throw new AppError(409, 'WRITES_OFF', 'Preview only: SOURCING_WRITES and ATLAS_WRITES must both be on in config.php. Nothing was revealed or written. Would do: '
                . ($reveal ? 'Prospeo email + mobile, ' : '') . 'find or create the person in Atlas, add them to "' . $s['project']['name'] . '", add a note.');
        }
        $lock = $this->store->dir . '/' . $id . '.' . $cid . '.approve.lock';
        return JsonStore::locked($lock, function () use ($id, $cid) {
            $s = $this->store->get($id);
            $c = $s['candidates'][$this->candidateIndex($s, $cid)];
            if (($c['push']['state'] ?? '') === 'done') return $this->view($id) + ['message' => $c['name'] . ' is already in Atlas ✓'];
            $steps = $c['push']['steps'] ?? [];
            $save = function (array $patch) use ($id, $cid) {
                $this->store->update($id, function ($s) use ($cid, $patch) {
                    $i = $this->candidateIndex($s, $cid);
                    $c = &$s['candidates'][$i];
                    $c['push'] = array_replace_recursive($c['push'] ?? ['state' => 'running', 'steps' => []], $patch);
                    foreach (['email', 'phone'] as $f) if (array_key_exists($f, $patch['contact'] ?? [])) $c[$f] = $patch['contact'][$f];
                    unset($c['push']['contact']);
                    if (($patch['state'] ?? '') === 'done') { $c['status'] = 'approved'; $c['why'] = ''; }
                    unset($c);
                    return $s;
                });
            };
            $save(['state' => 'running', 'error' => null, 'by' => $this->user]);
            try {
                // 0. the logged-in user must be an Atlas user (checked before any credit is spent)
                $owner = $this->owner();
                // 1. Prospeo: email + mobile (once)
                if ($c['source'] !== 'atlas' && empty($steps['enrich'])) {
                    $contact = $this->enrich($c);
                    $steps['enrich'] = true;
                    $save(['steps' => ['enrich' => true], 'contact' => $contact]);
                    $c['email'] = $contact['email'];
                    $c['phone'] = $contact['phone'];
                }
                // 2. Atlas person: known id, LinkedIn URL, email, else create (a 409 returns the existing person)
                $personId = (string) ($steps['personId'] ?? $c['atlasId']);
                if ($personId === '') {
                    $personId = $this->findOrCreate($c, $s);
                    $save(['steps' => ['personId' => $personId]]);
                }
                // 3. the Atlas job (first stage), unless they are in it already
                if (empty($steps['candidate'])) {
                    $already = $this->inJob($s['project']['id'], $personId);
                    if (!$already) {
                        $body = ['personId' => $personId];
                        $this->atlas->write('POST', '/api/v1/projects/' . $s['project']['id'] . '/candidates', $body);
                    }
                    $save(['steps' => ['candidate' => $already ? 'already' : 'added']]);
                }
                // 4. the note
                if (empty($steps['note'])) {
                    $note = 'Candidate Sourcing · ' . trim($s['brief']['title'] . ' · ' . $s['brief']['company'], ' ·') . ' · ' . substr($s['createdAt'], 0, 10) . "\n"
                        . 'Score: ' . ($c['score'] === null ? 'not scored' : $c['score'] . '/100') . ($c['reason'] !== '' ? ' – ' . $c['reason'] : '')
                        . ($c['flags'] ? "\nFlags: " . implode('; ', $c['flags']) : '') . "\nApproved by " . $this->user . ' in Signal Desk';
                    $this->atlas->write('PUT', '/api/v1/people/notes', ['personId' => $personId, 'note' => $note, 'ownerEmail' => $owner]);
                    $save(['steps' => ['note' => true]]);
                }
                $save(['state' => 'done', 'at' => gmdate('c', ($this->now)())]);
                Audit::event('sourcing_approve', ['user' => $this->user, 'search' => $id, 'candidate' => $cid, 'status' => 'done']);
            } catch (AppError $e) {
                $save(['state' => 'error', 'error' => $e->getMessage()]);
                Audit::event('sourcing_approve', ['user' => $this->user, 'search' => $id, 'candidate' => $cid, 'status' => 'error', 'code' => $e->errCode]);
                return $this->view($id) + ['message' => 'Not finished: ' . $e->getMessage()];
            }
            $this->publish($id);
            return $this->view($id) + ['message' => $c['name'] . ' is in Atlas ✓'];
        });
    }

    /** @return array{email:?string,phone:?string} */
    private function enrich(array $c): array
    {
        if (!$this->prospeo) throw new AppError(409, 'PROSPEO_OFF', 'Prospeo is not connected: cannot reveal the email and mobile.');
        $data = $c['prospeoId'] !== '' ? ['person_id' => $c['prospeoId']] : ($c['linkedin'] !== '' ? ['linkedin_url' => $c['linkedin']] : null);
        if ($data === null) return ['email' => null, 'phone' => null];
        $this->ledger->assertCan(11, 'revealing an email and mobile');
        $r = $this->prospeo->whileRevealing(fn () => $this->prospeo->call('POST', '/enrich-person', ['data' => $data, 'only_verified_email' => true, 'enrich_mobile' => true]));
        $p = $r['person'] ?? [];
        $email = (string) ($p['email']['email'] ?? '');
        $mobile = (string) ($p['mobile']['mobile'] ?? '');
        $charged = ($r['error_code'] ?? '') === 'NO_MATCH' || !empty($r['free_enrichment']) ? 0 : ($mobile !== '' ? 10 : 0) + ($email !== '' ? 1 : 0);
        $this->ledger->add($charged);
        Audit::event('prospeo_reveal', ['user' => $this->user, 'what' => 'email+mobile', 'found' => $email !== '' || $mobile !== '', 'credits' => $charged, 'via' => 'sourcing']);
        return ['email' => $email !== '' ? $email : null, 'phone' => $mobile !== '' ? $mobile : null];
    }

    /** The logged-in user's Atlas account (notes and new people are attributed to it). */
    private function owner(): string
    {
        if (!$this->atlas) throw new AppError(409, 'ATLAS_OFF', 'Atlas is not connected.');
        $email = strtolower($this->user);
        $u = $this->atlas->get('/api/v1/users', ['email' => $email, 'page' => 1, 'pageSize' => 1])['data'][0]['id'] ?? null;
        if (!is_string($u) || !AtlasGuard::isUuid($u)) throw new AppError(409, 'NO_ATLAS_USER', "No Atlas user with your login email ($email): nothing was added to Atlas.");
        return $email;
    }

    private function findOrCreate(array $c, array $s): string
    {
        if ($slug = SourcingRules::slug($c['linkedin'])) {
            $hits = $this->pool ? $this->pool->findByLinkedIn(['linkedin.com/in/' . $slug]) : $this->findLinkedIn($slug);
            if (isset($hits[$slug])) return $hits[$slug];
        }
        if ($c['email']) {
            $r = $this->atlas->get('/api/v1/people/search', ['emails' => $c['email']]);
            $ids = array_values(array_unique(array_filter(array_map(fn ($p) => (string) ($p['id'] ?? ''), $r['data'] ?? []), [AtlasGuard::class, 'isUuid'])));
            if (count($ids) === 1) return $ids[0];
        }
        $ids = [];
        if ($c['linkedin'] !== '') $ids[] = ['type' => 'linkedin', 'value' => $c['linkedin']];
        if ($c['email']) $ids[] = ['type' => 'email', 'value' => $c['email']];
        if ($c['phone']) $ids[] = ['type' => 'phone', 'value' => $c['phone']];
        if (!$ids) throw new AppError(409, 'NO_IDENTITY', 'No LinkedIn URL, email or phone: Atlas needs one of them to create the person.');
        $parts = preg_split('~\s+~u', trim($c['name']), 2) ?: [''];
        $body = ['firstName' => $parts[0] !== '' ? $parts[0] : null, 'lastName' => $parts[1] ?? null, 'addedByEmail' => strtolower($this->user),
            'source' => ['system' => 'signal-desk', 'externalId' => 'sourcing-' . substr(hash('sha256', SourcingRules::keys($c)[0] ?? $c['name']), 0, 24)], 'identities' => $ids];
        $head = array_filter(['role' => $c['title'] ?: null, 'company' => $c['company'] ?: null]);
        if ($head) $body['headline'] = $head;
        if ($c['location'] !== '') $body['location'] = ['name' => $c['location']];
        try {
            $r = $this->atlas->write('POST', '/api/v1/people', $body);
        } catch (AtlasConflict $e) {
            return $e->personId;
        }
        $pid = (string) ($r['data']['personId'] ?? '');
        if (!AtlasGuard::isUuid($pid)) throw new UpstreamError('Atlas did not return the new person');
        return $pid;
    }

    private function findLinkedIn(string $slug): array
    {
        $r = $this->atlas->get('/api/v1/people/search', ['linkedinUrls' => 'linkedin.com/in/' . $slug]);
        foreach ($r['data'] ?? [] as $p) if (AtlasGuard::isUuid((string) ($p['id'] ?? ''))) return [$slug => (string) $p['id']];
        return [];
    }

    private function inJob(string $projectId, string $personId): bool
    {
        for ($page = 1; $page <= 30; $page++) {
            $r = $this->atlas->get('/api/v1/projects/' . $projectId . '/candidates', ['page' => $page, 'pageSize' => 100]);
            foreach ($r['data'] ?? [] as $c) if (($c['person']['id'] ?? '') === $personId) return true;
            if (empty($r['pagination']['hasMore'])) break;
        }
        return false;
    }

    // ------------------------------------------------------------------ LinkedIn research queue (for a Claude-in-Chrome task)

    public function setResearch(string $id, bool $waiting): array
    {
        $this->store->update($id, function ($s) use ($waiting) {
            $s['research']['waiting'] = $waiting;
            if ($waiting) $s['research']['doneAt'] = null;
            return $s;
        });
        return $this->view($id);
    }

    /** Waiting searches with everything a researcher needs (brief, rules, must-haves, distance, clients, people already found). */
    public function researchQueue(): array
    {
        $out = [];
        foreach ($this->store->all(($this->now)()) as $row) {
            if (!$row['research'] || $row['status'] !== 'done') continue;
            $s = $this->store->get($row['id']);
            $out[] = ['id' => $s['id'], 'createdAt' => $s['createdAt'], 'title' => $s['brief']['title'], 'company' => $s['brief']['company'], 'project' => $s['project'],
                'contract' => $s['contract'], 'brief' => $s['brief'], 'jobUrl' => $s['jobUrl'], 'office' => $s['brief']['officeCity'] ?: ($s['office']['name'] ?? null),
                'distanceKm' => $s['distanceKm'], 'clients' => $s['clients'],
                'rules' => self::rulesText($s),
                'known' => array_map(fn ($c) => ['name' => $c['name'], 'linkedin' => $c['linkedin'], 'status' => $c['status']], $s['candidates'])];
        }
        return ['searches' => $out];
    }

    public static function rulesText(array $s): array
    {
        $r = ['Lives in Belgium, within ' . $s['distanceKm'] . ' km (straight line) of the office' . (($s['office']['name'] ?? '') !== '' ? ' (' . $s['brief']['officeCity'] . ')' : '')];
        $r[] = $s['contract'] === 'permanent'
            ? 'Permanent: no freelancers, self-employed, interim, own BV, founders / co-founders, or people running a company next to a job'
            : 'Freelance: freelancers / self-employed wanted, no employees';
        if ($s['clients']) $r[] = 'Held back (not added): people working at a client: ' . implode(', ', $s['clients']);
        $r[] = 'Not already in the Atlas job, not found by an earlier search for this job, and not in the list of people already found below';
        foreach ($s['brief']['mustHaves'] as $m) $r[] = 'Must-have: ' . $m['text'] . ($m['allowUnverified'] ? ' (may be unverified: confirm on call)' : ' (must be visible on the profile)');
        return $r;
    }

    /** A person found on LinkedIn by hand (or by a browser task): same rules and scoring as the rest. Never reveals phones. */
    public function addResearch(string $id, array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        $li = trim((string) ($in['linkedin'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) throw new ValidationError('Name is required.');
        if (!SourcingRules::slug($li)) throw new ValidationError('LinkedIn URL must be a linkedin.com/in/… link.');
        $f = fn (string $k, int $len) => mb_substr(trim((string) (is_scalar($in[$k] ?? null) ? $in[$k] : '')), 0, $len);
        $employment = $f('employment', 40);
        $lines = ['Source: LinkedIn research (entered by hand)', 'Current: ' . $f('title', 200) . ($f('company', 150) !== '' ? ' at ' . $f('company', 150) : ''),
            'Location: ' . $f('location', 150), 'Years of experience (as entered): ' . $f('years', 20), 'Dutch evidence: ' . $f('dutch', 300),
            'Employment type (as entered): ' . $employment, 'Skills: ' . $f('skills', 1000), 'Notes: ' . $f('notes', 2000)];
        $c = self::candidate(['source' => 'linkedin', 'name' => $name, 'linkedin' => $li, 'company' => $f('company', 150), 'title' => $f('title', 200),
            'headline' => $employment !== '' ? $employment : '', 'location' => $f('location', 150), 'profile' => implode("\n", array_filter($lines, fn ($l) => !str_ends_with($l, ': '))),
            'addedBy' => $this->user, 'research' => ['years' => $f('years', 20), 'dutch' => $f('dutch', 300), 'employment' => $employment, 'skills' => $f('skills', 1000), 'notes' => $f('notes', 2000)]]);
        $added = 0;
        $this->store->update($id, function ($s) use ($c, &$added) {
            if ($s['status'] !== 'done') throw new AppError(409, 'NOT_DONE', 'Add LinkedIn people after the search has finished.');
            $added = self::merge($s, [$c]);
            if ($added) $this->applyRules($s);
            return $s;
        });
        if (!$added) return $this->view($id) + ['message' => "$name is already in this search."];
        Audit::event('sourcing_research_add', ['user' => $this->user, 'search' => $id]);
        // score it now (the same Claude scoring as the rest)
        $this->store->update($id, function ($s) {
            $s['status'] = 'running';
            $s['phase'] = 'score';
            return $s;
        });
        for ($i = 0; $i < 3; $i++) {
            $s = $this->store->get($id);
            if ($s['status'] !== 'running') break;
            $this->step($id);
        }
        $s = $this->store->get($id);
        $last = null;
        foreach ($s['candidates'] as $x) if (SourcingRules::slug($x['linkedin']) === SourcingRules::slug($li)) $last = $x;
        return $this->view($id) + ['message' => $name . ': ' . ($last ? match ($last['status']) { 'shortlist' => 'shortlisted' . ($last['score'] !== null ? " ({$last['score']}/100)" : ''),
            'held' => $last['why'], 'excluded' => 'excluded: ' . $last['why'], default => $last['status'] } : 'added')];
    }

    public function researchDone(string $id): array
    {
        $this->store->update($id, function ($s) {
            $s['research'] = ['waiting' => false, 'doneAt' => gmdate('c', ($this->now)()), 'by' => $this->user];
            return $s;
        });
        $this->publish($id);
        return $this->view($id);
    }

    // ------------------------------------------------------------------ the Excel file

    public function fileName(array $s): string
    {
        $clean = fn (string $x) => trim((string) preg_replace('~\s+~u', ' ', (string) preg_replace('/["*:<>?\/\\\\|#%{}~&\x00-\x1F]+/u', '-', $x)), ' .-');
        $name = $clean($s['brief']['company'] ?: 'Unknown company') . ' - ' . $clean($s['brief']['title'] ?: 'Job') . ' - ' . substr((string) $s['createdAt'], 0, 10);
        return mb_substr($name, 0, 150) . '.xlsx';
    }

    public const COLUMNS = ['Name', 'Current company', 'Title', 'Skills for this job', 'Years exp.', 'Location', 'Distance to office (km)', 'Dutch', 'Employment type', 'Phone', 'LinkedIn', 'Flags', 'Score'];

    /** @return array{name:string,bytes:string} */
    public function excel(string $id): array
    {
        $s = $this->store->get($id);
        $v = $this->view($id);
        $cands = [$this->sheetHead()];
        $excl = [['Name', 'LinkedIn', 'Reason']];
        foreach ($v['candidates'] as $c) {
            if (in_array($c['status'], ['shortlist', 'approved'], true)) {
                $cands[] = [$c['name'], $c['company'], $c['title'], implode(', ', $c['skills']), $c['years'] ?? 'Unverified', $c['location'], $c['distanceKm'] ?? '',
                    $c['dutch'] ?? 'Unknown', $c['employment'], $c['status'] === 'approved' ? (string) ($c['phone'] ?? '') : '', $c['linkedin'],
                    implode('; ', $c['flags']) . ($c['status'] === 'approved' ? ($c['flags'] ? '; ' : '') . 'In Atlas' : ''), $c['score'] ?? 'Not scored'];
            } elseif ($c['status'] !== 'pending') {
                $excl[] = [$c['name'], $c['linkedin'], $c['why'] !== '' ? $c['why'] : ucfirst($c['status'])];
            }
        }
        $n = SourcingStore::counts($s);
        $b = $s['brief'];
        $notes = [['Item', 'Value'], ['Search', $b['title'] . ' · ' . $b['company']], ['Created', substr($s['createdAt'], 0, 16) . ' UTC by ' . $s['createdBy']],
            ['Job URL', $s['jobUrl']], ['Atlas job', $s['project'] ? $s['project']['name'] . ' (' . $s['project']['company'] . ')' : ''], ['Contract', ucfirst($s['contract'])],
            ['Office', trim($b['officeAddress'] . ' ' . $b['officeCity']) . ($s['office'] ? '' : ' (not found on the map: distance not checked)')],
            ['Office days', $b['officeDays']], ['Distance limit', $s['distanceKm'] . ' km (straight line)'], ['Seniority', $b['seniority']],
            ['Must-haves', implode("\n", array_map(fn ($m) => $m['text'] . ' [' . $m['check'] . ']' . ($m['allowUnverified'] ? ' (unverified allowed)' : ''), $b['mustHaves']))],
            ['Nice-to-haves', implode("\n", $b['niceToHaves'])], ['Languages', implode(', ', $b['languages'])],
            ['Searched (Prospeo titles)', implode(', ', $s['usage']['titles'] ?: $b['titles'])], ['Searched location', $s['usage']['location'] ?: 'Belgium'],
            ['Keywords', implode(', ', $b['keywords'])], ['Rules', implode("\n", self::rulesText($s))], ['Clients held back', implode(', ', $s['clients'])],
            ['Profiles found', (string) $n['raw']], ['Shortlisted', (string) $n['shortlist']], ['Approved (in Atlas)', (string) $n['approved']],
            ['Excluded', (string) $n['excluded']], ['Held back', (string) $n['held']], ['Rejected by JP', (string) $n['rejected']],
            ['Prospeo search credits', $s['usage']['prospeoCredits'] . ' (limit ' . $s['limits']['maxProspeoCredits'] . ')'],
            ['Claude spend', '€' . number_format($s['usage']['claudeEur'], 3) . ' in ' . $s['usage']['claudeCalls'] . ' calls (limit €' . number_format($s['limits']['maxClaudeEur'], 2) . ')'],
            ['LinkedIn research', $s['research']['waiting'] ? 'waiting' : ('done ' . substr((string) ($s['research']['doneAt'] ?? ''), 0, 10))],
            ['Never invented', 'Anything not on a profile is "Unverified" or "confirm on call".']];
        $bytes = XlsxWriter::build(['Candidates' => $cands, 'Excluded - held back' => $excl, 'Notes' => $notes]);
        return ['name' => $this->fileName($s), 'bytes' => $bytes];
    }

    private function sheetHead(): array
    {
        return self::COLUMNS;
    }

    /** (Re)build the Excel file and save it to SharePoint (when SOURCING_SHAREPOINT is on). Never throws: the state is on the search. */
    public function publish(string $id): array
    {
        try {
            $x = $this->excel($id);
            $file = ['name' => $x['name'], 'url' => null, 'at' => gmdate('c', ($this->now)()), 'error' => null, 'permission' => null, 'saved' => false];
            if ($this->files->on()) {
                try {
                    $r = $this->files->upload($x['name'], $x['bytes']);
                    $file['url'] = $r['url'];
                    $file['saved'] = true;
                } catch (AppError $e) {
                    $file['error'] = $e->getMessage();
                    if ($e->errCode === 'SHAREPOINT_PERMISSION') $file['permission'] = SharePointFiles::PERMISSION_HELP;
                }
            }
            $this->store->update($id, function ($s) use ($file) {
                $s['file'] = $file;
                return $s;
            });
            return $file;
        } catch (\Throwable $e) {
            Audit::event('sourcing_file_error', ['search' => $id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            return ['error' => 'Could not build the Excel file'];
        }
    }
}

/** Per-user hourly limits for the costly sourcing actions (timestamps only, storage/sourcing-limits.json). */
final class SourcingLimiter
{
    public const LIMITS = ['brief' => 30, 'approve' => 60, 'research' => 120];
    private const WHAT = ['brief' => 'job ads read', 'approve' => 'approvals', 'research' => 'LinkedIn people added'];
    /** @var callable(): int */
    public $now;

    public function __construct(private string $file)
    {
        $this->now = fn () => time();
    }

    public function hit(string $user, string $bucket): void
    {
        $limit = self::LIMITS[$bucket] ?? 0;
        $now = ($this->now)();
        $key = strtolower(trim($user)) . '|' . $bucket;
        $over = false;
        JsonStore::update($this->file, [], function ($d) use ($key, $now, $limit, &$over) {
            $d = is_array($d) ? $d : [];
            $list = array_values(array_filter($d[$key] ?? [], fn ($t) => (int) $t > $now - 3600));
            if (count($list) >= $limit) $over = true;
            else $list[] = $now;
            $d[$key] = $list;
            foreach ($d as $k => $v) if (!$v || max($v) < $now - 3600) unset($d[$k]);
            return $d;
        });
        if ($over) throw new AppError(429, 'RATE_LIMIT', "Limit reached: at most $limit " . self::WHAT[$bucket] . ' per hour per user. Try again later.');
    }
}

/** A minimal .xlsx writer: inline strings, numbers, a bold frozen header row. Stored (uncompressed) zip, no extension needed. */
final class XlsxWriter
{
    /** @param array<string,array<int,array<int,mixed>>> $sheets sheet name => rows (first row = header) */
    public static function build(array $sheets): string
    {
        $files = [];
        $names = array_keys($sheets);
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($names as $i => $name) {
            $n = $i + 1;
            $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wb .= '<sheet name="' . self::esc(mb_substr($name, 0, 31)) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $files['xl/worksheets/sheet' . $n . '.xml'] = self::sheet($sheets[$name]);
        }
        $rels .= '<Relationship Id="rId' . (count($names) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
        $files = ['[Content_Types].xml' => $ct . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $wb . '</sheets></workbook>', 'xl/_rels/workbook.xml.rels' => $rels,
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf></cellXfs></styleSheet>'] + $files;
        return self::zip($files);
    }

    public static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
        return $s;
    }

    private static function esc(string $s): string
    {
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function sheet(array $rows): string
    {
        $widths = [];
        foreach ($rows as $row) foreach (array_values($row) as $i => $v) $widths[$i] = max($widths[$i] ?? 8, min(60, mb_strlen((string) $v) + 2));
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>';
        foreach ($widths as $i => $w) $x .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        $x .= '</cols><sheetData>';
        foreach (array_values($rows) as $r => $row) {
            $x .= '<row r="' . ($r + 1) . '">';
            foreach (array_values($row) as $i => $v) {
                $ref = self::col($i) . ($r + 1);
                $style = $r === 0 ? ' s="1"' : (is_string($v) && str_contains($v, "\n") ? ' s="2"' : '');
                if ((is_int($v) || is_float($v)) && $r > 0) $x .= '<c r="' . $ref . '"' . $style . '><v>' . $v . '</v></c>';
                elseif ($v !== null && $v !== '') $x .= '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">' . self::esc((string) $v) . '</t></is></c>';
            }
            $x .= '</row>';
        }
        return $x . '</sheetData></worksheet>';
    }

    /** @param array<string,string> $files */
    public static function zip(array $files): string
    {
        $out = '';
        $central = '';
        $time = 0x0000; // 00:00
        $date = (2026 - 1980) << 9 | 1 << 5 | 1;
        foreach ($files as $name => $data) {
            $crc = crc32($data);
            $len = strlen($data);
            $offset = strlen($out);
            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $len, $len, strlen($name), 0) . $name . $data;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $time, $date, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
    }
}

/** The ONE SharePoint write: a new or replaced .xlsx in the Searches folder of the configured drive. Never the master workbook. */
final class SharePointGuard
{
    public static function assertUpload(string $method, string $path, string $folder): void
    {
        if (strtoupper($method) !== 'PUT') throw new ForbiddenWriteError('Refused: SharePoint uploads are PUT only');
        $f = preg_quote(rawurlencode($folder), '#');
        if (!preg_match('#^/drives/[A-Za-z0-9!_.-]{6,200}/root:/' . $f . '/([^/:]+\.xlsx):/content$#', $path, $m)) {
            throw new ForbiddenWriteError('Refused: Signal Desk only saves .xlsx files in the ' . $folder . ' folder');
        }
        if (strcasecmp(rawurldecode($m[1]), Sheet::MASTER_FILE_NAME) === 0) throw new ForbiddenWriteError('Refused: never the master workbook');
    }
}

final class SharePointFiles
{
    public const PERMISSION_HELP = 'In Microsoft Entra, the "Signal Desk" app registration needs Sites.Selected (application) with the "write" role on the site "Swooscale Hub" (/sites/shared), the same grant the master workbook uses. A Global Admin grants it with Graph: POST https://graph.microsoft.com/v1.0/sites/{site-id}/permissions {"roles":["write"],"grantedToIdentities":[{"application":{"id":"<Signal Desk client id>","displayName":"Signal Desk"}}]}. No other permission is needed. Meanwhile use the Download button.';
    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body): array{status:int,headers:array,body:string} */
    public $transport = null;

    public function __construct(private array $config) {}

    public function on(): bool
    {
        return ($this->config['SOURCING_SHAREPOINT'] ?? 'off') === 'on';
    }

    public function folder(): string
    {
        return ($this->config['SOURCING_FOLDER'] ?? '') ?: 'Searches';
    }

    /** @return array{url:?string} */
    public function upload(string $name, string $bytes): array
    {
        if (!preg_match('/^[^\\\\\/:*?"<>|#%]{1,150}\.xlsx$/u', $name)) throw new ValidationError('Invalid file name');
        if (($this->config['WORKBOOK_BACKEND'] ?? '') === 'mock') { // mock mode: a local copy instead of SharePoint
            $dir = $this->config['STORAGE_DIR'] . '/sourcing-files';
            if (!is_dir($dir)) mkdir($dir, 0700, true);
            file_put_contents($dir . '/' . $name, $bytes);
            Audit::event('sharepoint_upload', ['status' => 'mock', 'bytes' => strlen($bytes)]);
            return ['url' => null];
        }
        $drive = ($this->config['SOURCING_DRIVE_ID'] ?? '') ?: (string) ($this->config['GRAPH_DRIVE_ID'] ?? '');
        $path = '/drives/' . $drive . '/root:/' . rawurlencode($this->folder()) . '/' . rawurlencode($name) . ':/content';
        SharePointGuard::assertUpload('PUT', $path, $this->folder());
        $res = $this->send('PUT', 'https://graph.microsoft.com/v1.0' . $path, ['Authorization: Bearer ' . $this->token(), 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], $bytes);
        $s = $res['status'];
        Audit::event('sharepoint_upload', ['status' => $s, 'bytes' => strlen($bytes)]);
        if ($s === 200 || $s === 201) {
            $d = json_decode($res['body'], true);
            $url = is_array($d) ? (string) ($d['webUrl'] ?? '') : '';
            return ['url' => preg_match('~^https://~', $url) ? $url : null];
        }
        if ($s === 401 || $s === 403) throw new AppError(403, 'SHAREPOINT_PERMISSION', 'SharePoint refused the upload (HTTP ' . $s . '): the Signal Desk app cannot write files there yet.');
        if ($s === 404) throw new AppError(502, 'SHAREPOINT_NOT_FOUND', 'SharePoint: drive not found (check GRAPH_DRIVE_ID / SOURCING_DRIVE_ID).');
        if ($s === 423 || $s === 409) throw new AppError(503, 'SHAREPOINT_LOCKED', 'The Excel file is open or locked in SharePoint: it is updated on the next save.');
        throw new AppError(502, 'SHAREPOINT_ERROR', 'SharePoint error ' . $s);
    }

    private function token(): string
    {
        $cache = $this->config['STORAGE_DIR'] . '/graph-token.json';
        $c = JsonStore::read($cache, []);
        if (($c['client'] ?? '') === $this->config['AZURE_CLIENT_ID'] && ($c['expires'] ?? 0) > time() + 120) return (string) $c['token'];
        $res = $this->send('POST', 'https://login.microsoftonline.com/' . rawurlencode((string) $this->config['AZURE_TENANT_ID']) . '/oauth2/v2.0/token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'client_credentials', 'client_id' => $this->config['AZURE_CLIENT_ID'], 'client_secret' => $this->config['AZURE_CLIENT_SECRET'], 'scope' => 'https://graph.microsoft.com/.default']));
        if ($res['status'] !== 200) throw new AppError(502, 'GRAPH_AUTH', 'Could not authenticate to Microsoft Graph (check the AZURE_* settings).');
        $j = json_decode($res['body'], true);
        JsonStore::write($cache, ['client' => $this->config['AZURE_CLIENT_ID'], 'token' => (string) ($j['access_token'] ?? ''), 'expires' => time() + (int) ($j['expires_in'] ?? 3600)]);
        @chmod($cache, 0600);
        return (string) ($j['access_token'] ?? '');
    }

    private function send(string $method, string $url, array $headers, ?string $body): array
    {
        if ($this->transport) return ($this->transport)($method, $url, $headers, $body);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch);
        $status = $out === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status === 0) throw new AppError(502, 'GRAPH_UNREACHABLE', 'Could not reach Microsoft Graph');
        return ['status' => $status, 'headers' => [], 'body' => (string) $out];
    }
}
