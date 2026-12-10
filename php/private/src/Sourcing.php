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
//   LinkedInTask      starts the LinkedIn task (a Claude Code routine) for waiting searches: one POST, never retried
//
// Dec 2026 update: a target number N ("Candidates needed"): shortlist = top N qualified, the rest = Reserve (moves up when someone
// drops out); no repeats across searches for the same Atlas job; every shortlisted Atlas/Prospeo person is checked live on LinkedIn.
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

    /** An email as a match key (hashed: the known list never stores the address itself). */
    public static function emailKey(string $email): string
    {
        $e = strtolower(trim($email));
        return $e === '' ? '' : substr(hash('sha256', $e), 0, 32);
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
    public const GONE = 'This search no longer exists.';
    /** A read that fails while the file is there (being replaced by another request, slow network storage) is retried. */
    public const READ_TRIES = 8;
    public static int $retryMs = 150;
    /** Tests: called before each retry (file, try number). */
    public static ?\Closure $onRetry = null;

    public function __construct(public readonly string $dir) {}

    public function file(string $id): string
    {
        if (!preg_match('/^s[0-9]{14}[a-f0-9]{4}$/', $id)) throw new ValidationError('Unknown search');
        return $this->dir . '/' . $id . '.json';
    }

    public function get(string $id): array
    {
        return self::upgrade($this->readRetry($this->file($id)));
    }

    /**
     * The search's data. A failed read is retried (up to READ_TRIES): another request may be replacing the file at that moment.
     * Still unreadable while the file is there = SEARCH_BUSY (try again), never "no longer exists" (that stopped running searches).
     */
    private function readRetry(string $file): array
    {
        for ($try = 1; ; $try++) {
            clearstatcache(true, $file);
            $s = JsonStore::read($file, null);
            if (is_array($s)) return $s;
            if (is_file($this->deletedMark($file))) throw new NotFoundError(self::GONE); // deleted on purpose: no retries
            if ($try >= self::READ_TRIES) {
                clearstatcache(true, $file);
                if (is_file($file)) throw new AppError(503, 'SEARCH_BUSY', 'The search could not be read just now. Try again in a moment.');
                throw new NotFoundError(self::GONE);
            }
            if (self::$onRetry) (self::$onRetry)($file, $try);
            usleep(self::$retryMs * 1000);
        }
    }

    /** Searches saved by the first version (before the target number, the known list and LinkedIn verification) get the new keys. */
    public static function upgrade(array $s): array
    {
        $s['needed'] = (int) ($s['needed'] ?? Sourcing::DEFAULTS['needed']);
        $s['minScore'] = (int) ($s['minScore'] ?? Sourcing::DEFAULTS['minScore']);
        $s['known'] = is_array($s['known'] ?? null) ? $s['known'] + Sourcing::NO_KNOWN : Sourcing::NO_KNOWN;
        $s['research'] = (is_array($s['research'] ?? null) ? $s['research'] : []) + ['waiting' => true, 'exhausted' => false, 'doneAt' => null, 'state' => 'waiting', 'reason' => '', 'since' => null, 'sessionUrl' => null];
        foreach ($s['candidates'] ?? [] as $i => $c) {
            $s['candidates'][$i] = $c + ['li' => null, 'changes' => [], 'history' => [], 'live' => null, 'emailKeys' => [], 'known' => false, 'ai' => null];
        }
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
        $s = JsonStore::locked($file . '.lock', function () use ($file, $fn) {
            $new = $fn(self::upgrade($this->readRetry($file)));
            JsonStore::write($file, $new);
            return $new;
        });
        $this->index($s);
        return $s;
    }

    public function create(array $s): array
    {
        JsonStore::write($this->file($s['id']), $s);
        $this->index(self::upgrade($s));
        return $s;
    }

    public static function counts(array $s): array
    {
        $n = ['raw' => count($s['candidates'] ?? []), 'shortlist' => 0, 'reserve' => 0, 'excluded' => 0, 'held' => 0, 'approved' => 0, 'rejected' => 0, 'pending' => 0];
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
            'research' => !empty($s['research']['waiting']) && in_array($s['status'], ['running', 'linkedin'], true), 'contract' => $s['contract'],
            'needed' => (int) ($s['needed'] ?? 0), 'label' => Sourcing::label($s), 'progress' => Sourcing::progress($s)['text'], 'source' => $s['source'] ?? 'auto'];
        $mark = $this->deletedMark($this->file($s['id']));
        JsonStore::update($this->dir . '/index.json', [], function ($d) use ($row, $mark) {
            $d = is_array($d) ? $d : [];
            if (is_file($mark)) unset($d[$row['id']]); // deleted while this request was saving it: the row stays gone
            else $d[$row['id']] = $row;
            return $d;
        });
    }

    /** Marker left by "Delete search" (no data in it): a save that raced the delete never brings the dashboard row back. */
    private function deletedMark(string $file): string
    {
        return substr($file, 0, -5) . '.deleted';
    }

    /**
     * "Delete search": under the search's own lock, $before runs first (it refuses, or keeps people as known) and the file is
     * removed; then its dashboard row (under the index lock) and its lock files. The SharePoint Excel file is never touched.
     */
    public function delete(string $id, callable $before): array
    {
        $file = $this->file($id);
        $s = JsonStore::locked($file . '.lock', function () use ($file, $before) {
            $s = self::upgrade($this->readRetry($file));
            $before($s);
            touch($this->deletedMark($file));
            if (!@unlink($file)) {
                clearstatcache(true, $file);
                if (is_file($file)) {
                    @unlink($this->deletedMark($file));
                    throw new AppError(503, 'SEARCH_BUSY', 'The search could not be deleted just now. Try again in a moment.');
                }
            }
            return $s;
        });
        JsonStore::update($this->dir . '/index.json', [], function ($d) use ($id) {
            $d = is_array($d) ? $d : [];
            unset($d[$id]);
            return $d;
        });
        @unlink($file . '.lock');
        foreach (glob($this->dir . '/' . $id . '.*.approve.lock') ?: [] as $f) @unlink($f);
        return $s;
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
    public const MAX_RAW = 600;
    public const PROSPEO_PAGE = 25;
    public const SCORE_BATCH = 20;
    public const ATLAS_POOL_MAX = 120;
    public const ATLAS_READS_PER_STEP = 20;
    public const DEFAULTS = ['clients' => ['Beaulieu', 'ML6'], 'distanceKm' => 120, 'maxClaudeEur' => 1.0, 'maxProspeoCredits' => 8, 'minScore' => 60, 'linkedinDailyLimit' => 100, 'needed' => 50];
    /** The "already known" list of a search (Part B): match keys -> reason, plus the names + URLs shown on the research page. */
    public const NO_KNOWN = ['li' => [], 'nc' => [], 'em' => [], 'id' => [], 'list' => [], 'earlier' => 0, 'atlas' => 0, 'built' => false];
    public const QUALIFIED = ['shortlist', 'reserve', 'approved'];
    public const RUN_HOURS = 3;
    /** "Ready for JP": open flags that still need a LinkedIn check (a "confirm on call" note may stay). */
    public const OPEN_FLAG = '~unverified|check on linkedin~i';
    public const RESUMED = 'Resumed: it had stopped with "This search no longer exists." (a storage read failed for a moment while the search was there)';
    /** No task trigger in config.php: not an error, the LinkedIn routine's own schedule picks the search up. */
    public const SCHEDULED = 'LinkedIn research picks this up within ~5 min (weekdays 09:00–18:00)';
    public const UNVERIFIED = 'Unverified – check on LinkedIn';
    public const UNVERIFIED_PENALTY = 5; // score points per unverified must-have
    public const UNVERIFIED_MAX = 15;
    public const CHECKS = ['years', 'tech', 'language', 'other'];
    /** "Claude chat" searches: JP pastes a brief, our Claude chat "Candidates filtering and scoring" does the research and writes the people back. */
    public const CHAT = 'claude';
    public const CHAT_MAX = 50000;
    public const PHONE_STATES = ['verified' => 'Verified', 'unverified' => 'Unverified', 'none' => 'None'];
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
        ?LinkedInTask $task = null,
    ) {
        $this->now = fn () => time();
        $this->task = $task ?? new LinkedInTask($config);
    }

    public LinkedInTask $task;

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
        $this->resumeLost();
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
            'sharepoint' => $this->files->on(), 'settings' => $this->settings(), 'linkedinTask' => $this->task->configured()];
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
            'maxProspeoCredits' => (int) ($d['maxProspeoCredits'] ?? $def['maxProspeoCredits']), 'minScore' => (int) ($d['minScore'] ?? $def['minScore']),
            'linkedinDailyLimit' => (int) ($d['linkedinDailyLimit'] ?? $def['linkedinDailyLimit'])];
    }

    public function saveSettings(array $in): array
    {
        $cur = $this->settings();
        $in += ['minScore' => $cur['minScore'], 'linkedinDailyLimit' => $cur['linkedinDailyLimit']];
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
            'maxProspeoCredits' => (int) $num('maxProspeoCredits', 1, 40), 'minScore' => (int) $num('minScore', 0, 100),
            'linkedinDailyLimit' => (int) $num('linkedinDailyLimit', 1, 1000)];
        JsonStore::write($this->store->dir . '/../' . self::SETTINGS_FILE, $s);
        Audit::event('sourcing_settings', ['user' => $this->user, 'clients' => count($clients), 'distanceKm' => $s['distanceKm'], 'maxClaudeEur' => $s['maxClaudeEur'], 'maxProspeoCredits' => $s['maxProspeoCredits'], 'minScore' => $s['minScore'], 'linkedinDailyLimit' => $s['linkedinDailyLimit']]);
        return $s;
    }

    // ------------------------------------------------------------------ Atlas jobs

    /** Open Atlas jobs (state active), cached 2 minutes (ids, roles and company names only); $fresh skips the cache ("↻ Refresh Atlas jobs"). */
    public const PROJECTS_TTL = 120;

    public function projects(bool $fresh = false): array
    {
        if (!$this->atlas) return [];
        $file = $this->store->dir . '/../' . self::PROJECTS_FILE;
        $c = JsonStore::read($file, null);
        if (!$fresh && is_array($c) && ($c['t'] ?? 0) > ($this->now)() - self::PROJECTS_TTL) return $c['projects'];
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
    public function createBrief(mixed $jobUrl, mixed $jobText, mixed $needed = null): array
    {
        $llm = $this->requireAi();
        $needed = self::needed($needed ?? self::DEFAULTS['needed']);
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
            'jobUrl' => $url, 'jobText' => $text, 'needed' => $needed, 'minScore' => $settings['minScore'], 'contract' => ($r['data']['contractType'] ?? '') === 'freelance' ? 'freelance' : 'permanent', 'project' => $project,
            'brief' => $brief, 'distanceKm' => $settings['distanceKm'], 'office' => null, 'limits' => ['maxClaudeEur' => $settings['maxClaudeEur'], 'maxProspeoCredits' => $settings['maxProspeoCredits']],
            'clients' => $settings['clients'], 'progress' => ['page' => 1, 'pages' => null, 'prospeoDone' => false, 'atlasDone' => false, 'projectDone' => false, 'log' => []],
            'usage' => ['prospeoCredits' => 0, 'claudeEur' => round((float) $r['eur'], 4), 'claudeCalls' => 1, 'titles' => [], 'location' => ''],
            'known' => self::NO_KNOWN, 'candidates' => [], 'file' => null, 'error' => null,
            'research' => ['waiting' => true, 'exhausted' => false, 'doneAt' => null, 'state' => 'waiting', 'reason' => '', 'since' => null, 'sessionUrl' => null]];
        $s['office'] = self::office($s['brief']);
        $this->store->create($s);
        Audit::event('sourcing_brief', ['user' => $this->user, 'search' => $s['id'], 'chars' => mb_strlen($text), 'project' => $project ? 'preselected' : 'none', 'eur' => round((float) $r['eur'], 4)]);
        return $this->view($s['id']) + ['projects' => $projects];
    }

    public const CHAT_SYSTEM = <<<'TXT'
You read one job brief for SwooScale, a Belgian recruitment agency. The brief can be in any format (an e-mail, a client brief, a table, notes, several languages). Extract only what it says; leave a field empty ([] or "" or null) when the brief does not say it. Never invent.
- title: the job title. company: the end client (not an agency). location: the city or region of the job. officeAddress: the office address if given.
- engagement: "permanent", "freelance" or "unknown".
- target: the number of candidates the brief asks for, else null.
- mustHaves: the mandatory criteria (must-haves, knock-outs, required), one short item each, with check: years (years of experience), tech (a technology, tool, certification or method), language (a spoken language), other.
- niceToHaves: the other wanted skills. languages: spoken languages asked for. seniority: junior, medior, senior, lead, head or c-level, else "".
- weights: the scoring weights table, only when the brief has one: one entry per criterion with the weight as written (e.g. "30%", "3", "x2").
- include: people the brief names to include or to approach (name, LinkedIn URL if given, a short note). exclude: people the brief names to exclude or skip (same fields).
Answer with JSON only.
TXT;

    private const CHAT_PERSON = ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'linkedin' => ['type' => 'string'], 'note' => ['type' => 'string']],
        'required' => ['name', 'linkedin', 'note'], 'additionalProperties' => false];

    public const CHAT_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'title' => ['type' => 'string'], 'company' => ['type' => 'string'], 'location' => ['type' => 'string'], 'officeAddress' => ['type' => 'string'],
            'engagement' => ['type' => 'string', 'enum' => ['permanent', 'freelance', 'unknown']], 'target' => ['type' => ['integer', 'null']],
            'mustHaves' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string'], 'check' => ['type' => 'string', 'enum' => self::CHECKS]],
                'required' => ['text', 'check'], 'additionalProperties' => false]],
            'niceToHaves' => ['type' => 'array', 'items' => ['type' => 'string']], 'languages' => ['type' => 'array', 'items' => ['type' => 'string']], 'seniority' => ['type' => 'string'],
            'weights' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['criterion' => ['type' => 'string'], 'weight' => ['type' => 'string']],
                'required' => ['criterion', 'weight'], 'additionalProperties' => false]],
            'include' => ['type' => 'array', 'items' => self::CHAT_PERSON], 'exclude' => ['type' => 'array', 'items' => self::CHAT_PERSON],
        ],
        'required' => ['title', 'company', 'location', 'officeAddress', 'engagement', 'target', 'mustHaves', 'niceToHaves', 'languages', 'seniority', 'weights', 'include', 'exclude'],
        'additionalProperties' => false,
    ];

    /** The parsed brief of a Claude chat search: the usual brief keys plus the weights table and the people named to include / exclude. */
    public static function chatBrief(mixed $d): array
    {
        $d = is_array($d) ? $d : [];
        $brief = self::cleanBrief(['title' => $d['title'] ?? '', 'company' => $d['company'] ?? '', 'officeCity' => $d['location'] ?? '', 'officeAddress' => $d['officeAddress'] ?? '',
            'officeDays' => 'unknown', 'mustHaves' => $d['mustHaves'] ?? [], 'niceToHaves' => $d['niceToHaves'] ?? [], 'languages' => $d['languages'] ?? [],
            'seniority' => $d['seniority'] ?? '', 'titles' => [], 'keywords' => []]);
        $str = fn (mixed $v, int $len) => mb_substr(trim((string) (is_scalar($v) ? $v : '')), 0, $len);
        $people = function (mixed $v) use ($str): array {
            $out = [];
            foreach (is_array($v) ? $v : [] as $p) {
                $p = is_array($p) ? $p : ['name' => $p];
                $name = $str($p['name'] ?? '', 120);
                if ($name === '') continue;
                $li = $str($p['linkedin'] ?? '', 300);
                $out[] = ['name' => $name, 'linkedin' => SourcingRules::slug($li) ? SourcingRules::linkedinUrl($li) : '', 'note' => $str($p['note'] ?? '', 200)];
            }
            return array_slice($out, 0, 50);
        };
        $weights = [];
        foreach (is_array($d['weights'] ?? null) ? $d['weights'] : [] as $w) {
            if (!is_array($w) || ($c = $str($w['criterion'] ?? '', 150)) === '') continue;
            $weights[] = ['criterion' => $c, 'weight' => $str($w['weight'] ?? '', 30)];
        }
        return $brief + ['weights' => array_slice($weights, 0, 25), 'include' => $people($d['include'] ?? []), 'exclude' => $people($d['exclude'] ?? [])];
    }

    /** The Atlas job for a brief only when it is clear: the only open job of that company, or a clearly best title match. Else null ("not linked"). */
    public static function matchProject(array $projects, string $company, string $title): ?string
    {
        $ck = LeadSearch::companyKey($company);
        if ($ck === '') return null;
        $same = array_values(array_filter($projects, fn ($p) => LeadSearch::companyKey((string) $p['company']) === $ck));
        if (count($same) === 1) return (string) $same[0]['id'];
        $words = fn (string $x) => array_values(array_unique(array_filter(explode(' ', BePlaces::norm($x)), fn ($w) => mb_strlen($w) > 2)));
        $tw = $words($title);
        $scores = [];
        foreach ($same as $p) $scores[(string) $p['id']] = $tw ? count(array_intersect($tw, $words((string) $p['name']))) / max(1, count($tw)) : 0;
        arsort($scores);
        $top = array_slice($scores, 0, 2, true);
        $ids = array_keys($top);
        if (!$ids || $top[$ids[0]] <= 0 || (isset($ids[1]) && $top[$ids[1]] >= $top[$ids[0]])) return null;
        return $ids[0];
    }

    /**
     * New search, Claude chat: JP pastes the brief (any format) and sends it. Claude reads it once (title, client, location, engagement,
     * target, must-haves, weights, people to include / exclude); the Atlas job is matched when clear. Nothing is searched automatically:
     * the Claude chat "Candidates filtering and scoring" picks it up on the LinkedIn research page and writes the people back.
     */
    public function createChat(mixed $text, array $opt = []): array
    {
        $llm = $this->requireAi();
        $text = is_string($text) ? trim(str_replace("\r\n", "\n", $text)) : '';
        if (mb_strlen($text) < 30) throw new ValidationError('Paste the job brief (the whole text).');
        if (mb_strlen($text) > self::CHAT_MAX) throw new ValidationError('The brief is too long: at most 50,000 characters (this has ' . number_format(mb_strlen($text)) . ').');
        $neededIn = $opt['needed'] ?? null;
        $needed = $neededIn === null || $neededIn === '' ? null : self::needed($neededIn);
        $contract = in_array($opt['contract'] ?? '', ['permanent', 'freelance'], true) ? (string) $opt['contract'] : null;
        $projects = [];
        try {
            $projects = $this->projects();
        } catch (\Throwable) {
            // no Atlas job list: "not linked – choose"
        }
        $pid = is_string($opt['projectId'] ?? null) ? trim($opt['projectId']) : '';
        $pick = fn (?string $id) => $id === null ? null : (array_values(array_filter($projects, fn ($p) => $p['id'] === $id))[0] ?? null);
        if ($pid !== '' && !$pick($pid)) throw new ValidationError('That Atlas job is not open (any more).');
        $r = $llm->json('sourcing_chat_brief', self::CHAT_SYSTEM, '<data>' . json_encode(['brief' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</data>',
            self::CHAT_SCHEMA, 8000, 'low');
        $d = is_array($r['data'] ?? null) ? $r['data'] : [];
        $brief = self::chatBrief($d);
        $needed ??= is_int($d['target'] ?? null) && $d['target'] > 0 ? max(5, min(200, $d['target'])) : self::DEFAULTS['needed'];
        $contract ??= ($d['engagement'] ?? '') === 'freelance' ? 'freelance' : 'permanent';
        $project = $pid !== '' ? $pick($pid) : $pick(self::matchProject($projects, $brief['company'], $brief['title']));
        $settings = $this->settings();
        $now = ($this->now)();
        $s = ['id' => 's' . gmdate('YmdHis', $now) . bin2hex(random_bytes(2)), 'createdAt' => gmdate('c', $now), 'createdBy' => $this->user, 'source' => self::CHAT, 'status' => 'claude', 'phase' => '',
            'jobUrl' => '', 'jobText' => $text, 'needed' => $needed, 'minScore' => 0, 'contract' => $contract, 'project' => $project,
            'brief' => $brief, 'distanceKm' => $settings['distanceKm'], 'office' => null, 'limits' => ['maxClaudeEur' => $settings['maxClaudeEur'], 'maxProspeoCredits' => 0],
            'clients' => $settings['clients'], 'progress' => ['page' => 1, 'pages' => null, 'prospeoDone' => true, 'atlasDone' => true, 'projectDone' => true, 'log' => []],
            'usage' => ['prospeoCredits' => 0, 'claudeEur' => round((float) ($r['eur'] ?? 0), 4), 'claudeCalls' => 1, 'titles' => [], 'location' => ''],
            'known' => self::NO_KNOWN, 'candidates' => [], 'file' => null, 'error' => null, 'ranked' => true,
            'research' => ['waiting' => true, 'exhausted' => false, 'doneAt' => null, 'state' => 'waiting', 'reason' => '', 'since' => null, 'sessionUrl' => null]];
        $s['office'] = self::office($s['brief']);
        $s['progress']['log'][] = 'Brief sent to the Claude chat "Candidates filtering and scoring" by ' . $this->user . ': ' . $needed . ' candidates needed (no Atlas / Prospeo / LinkedIn run)';
        $s['progress']['log'][] = $project ? 'Atlas job ' . ($pid !== '' ? 'chosen' : 'matched automatically') . ': ' . $project['name'] . ' · ' . $project['company'] : 'Atlas job: not linked – choose it on the search page';
        $this->store->create($s);
        if ($project) $this->refreshKnown($s['id']);
        Audit::event('sourcing_brief', ['user' => $this->user, 'search' => $s['id'], 'chars' => mb_strlen($text), 'project' => $project ? ($pid !== '' ? 'chosen' : 'matched') : 'none',
            'eur' => round((float) ($r['eur'] ?? 0), 4), 'kind' => 'claude chat']);
        return $this->view($s['id']);
    }

    /** "Candidates needed": a whole number from 5 to 200. */
    public static function needed(mixed $v): int
    {
        if (!is_numeric($v) || (int) $v != $v || (int) $v < 5 || (int) $v > 200) throw new ValidationError('Candidates needed must be a whole number from 5 to 200.');
        return (int) $v;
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
            $chat = ($s['source'] ?? '') === self::CHAT;
            if ($s['status'] !== 'draft' && !$chat) throw new AppError(409, 'STARTED', 'This search has started: the brief can no longer change.');
            if ($chat && isset($in['brief'])) throw new AppError(409, 'CHAT_BRIEF', 'The brief of a Claude chat search cannot change: delete the search and paste the brief again.');
            if (isset($in['brief'])) {
                $s['brief'] = self::cleanBrief($in['brief']);
                $s['office'] = self::office($s['brief']);
            }
            if (isset($in['contract'])) $s['contract'] = $in['contract'] === 'freelance' ? 'freelance' : 'permanent';
            if (isset($in['needed'])) $s['needed'] = self::needed($in['needed']);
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
                if ($chat) $this->log($s, $s['project'] ? 'Atlas job linked by ' . $this->user . ': ' . $s['project']['name'] . ' · ' . $s['project']['company'] : 'Atlas job unlinked by ' . $this->user);
            }
            if ($chat) $this->rerank($s);
            return $s;
        });
        if (($s['source'] ?? '') === self::CHAT) {
            if (array_key_exists('projectId', $in) && $s['project']) $this->refreshKnown($s['id']);
            Audit::event('sourcing_save', ['user' => $this->user, 'search' => $s['id']]);
            $this->publish($s['id']);
        }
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
            $s['phase'] = 'known';
            $s['startedAt'] = gmdate('c', ($this->now)());
            $s['progress']['log'][] = 'Started by ' . $this->user . ': ' . $s['needed'] . ' candidates needed';
            return $s;
        });
        Audit::event('sourcing_start', ['user' => $this->user, 'search' => $id]);
        // the Atlas/Prospeo job is queued; now the LinkedIn task (never makes the search fail)
        $fire = null;
        if ($s['status'] === 'running' && !empty($s['research']['waiting'])) {
            try {
                $fire = $this->fireLinkedIn($id, 'start');
            } catch (\Throwable $e) {
                Audit::event('linkedin_fire', ['search' => $id, 'result' => 'error', 'error' => mb_substr($e->getMessage(), 0, 120)]);
            }
        }
        return $this->view($s['id']) + ($fire ? ['linkedin' => $fire] : []);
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
                if ($e->errCode === 'SEARCH_BUSY' || ($e instanceof NotFoundError && $e->getMessage() === SourcingStore::GONE && $this->store->exists($id))) {
                    // the search file could not be read for a moment (another request was saving it): not a reason to stop,
                    // the next step (browser or cron) carries on from the same phase
                    try {
                        $this->store->update($id, function ($s) { $this->log($s, 'Storage read failed for a moment: carried on with the next step'); return $s; });
                    } catch (\Throwable) {
                    }
                    return $this->view($id);
                }
                // stop cleanly on a hard error (no credits, budget, key refused); what was found so far stays
                $msg = $e->getMessage();
                $this->store->update($id, function ($s) use ($msg, $e) {
                    $s['progress']['log'][] = 'Stopped: ' . $msg;
                    if (in_array($e->errCode, ['PROSPEO_DAILY_CAP', 'PROSPEO_NO_CREDITS', 'PROSPEO_BUSY'], true) && $s['phase'] === 'prospeo') {
                        $s['progress']['prospeoDone'] = true;
                        $s['phase'] = 'finish';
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
            case 'known':
            case 'project': // first version
                $this->knownStep($id);
                return;
            case 'atlas':
                $this->atlasStep($id);
                return;
            case 'prospeo':
                $this->prospeoStep($id);
                return;
            case 'score':
            case 'rules': // first version
                $this->scoreStep($id);
                return;
            case 'finish':
                $this->store->update($id, function ($s) {
                    $s['phase'] = 'done';
                    $this->rerank($s);
                    $first = empty($s['ranked']);
                    $s['ranked'] = true;
                    if ($first) {
                        $n = SourcingStore::counts($s);
                        $p = self::progress($s);
                        $this->log($s, 'Atlas + Prospeo finished: ' . $p['text'] . "; {$n['excluded']} excluded, {$n['held']} held back");
                        $k = $s['known'];
                        $kn = count(array_filter($s['candidates'], fn ($c) => !empty($c['known'])));
                        $this->log($s, "Excluded as already known: $kn (earlier searches {$k['earlier']}, in Atlas job {$k['atlas']})");
                        foreach (['atlas' => 'Atlas', 'prospeo' => 'Prospeo'] as $src => $name) $this->log($s, self::funnel($s, $src, "$name funnel (final)"));
                    }
                    $this->finishState($s);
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
                $c['emailKeys'] = array_values(array_unique(array_merge($c['emailKeys'] ?? [], $p['emailKeys'] ?? [])));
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
            'skills' => [], 'years' => null, 'years_experience' => is_int($f['years_experience'] ?? null) ? $f['years_experience'] : null, 'dutch' => null, 'french' => null, 'english' => null, 'mustHaves' => [], 'flags' => [], 'status' => 'pending', 'ruled' => false,
            'gate' => null, 'why' => '', 'push' => null, 'email' => null, 'phone' => null, 'addedBy' => $f['addedBy'] ?? null,
            'emailKeys' => array_values(array_unique(array_map([SourcingRules::class, 'emailKey'], array_filter((array) ($f['emails'] ?? []))))),
            'li' => $f['li'] ?? null, 'changes' => [], 'history' => [], 'live' => null, 'known' => false, 'ai' => null];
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
        elseif (self::qualified($s) >= $s['needed']) $stop = 'Prospeo: not needed, ' . self::qualified($s) . ' qualified people for ' . $s['needed'] . ' places';
        elseif (count($s['candidates']) >= self::MAX_RAW) $stop = 'Prospeo: ' . count($s['candidates']) . ' profiles found (maximum per search)';
        elseif ($pr['pages'] !== null && $pr['page'] > $pr['pages']) $stop = 'Prospeo: no more pages';
        elseif ($s['usage']['prospeoCredits'] >= $s['limits']['maxProspeoCredits']) $stop = 'Prospeo: search credit limit for this search reached (' . $s['limits']['maxProspeoCredits'] . ')';
        if ($stop !== null) {
            $this->store->update($id, function ($s) use ($stop) {
                $this->log($s, $stop);
                $s['progress']['prospeoDone'] = true;
                $s['phase'] = 'finish';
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
            $this->applyRules($s);
            $s['usage']['prospeoCredits'] += $credits;
            $s['usage']['titles'] = $titles;
            $s['usage']['location'] = $location;
            $s['progress']['pages'] = $pages;
            $this->log($s, 'Prospeo page ' . $s['progress']['page'] . ': ' . count($results) . " people, $added new" . ($credits ? '' : ' (free)'));
            $s['progress']['page']++;
            if (!$results) $s['progress']['prospeoDone'] = true;
            $s['phase'] = 'score'; // score the new people before the next page (stop paging once the target is reached)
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
                $terms = self::atlasTerms($s['brief'], $this->pool->map()['seniorityWords'] ?? []);
                $hits = TitleIndex::matching($idx->entries, $terms);
                [$todo, $knownSkipped] = self::atlasPick($hits, $s['known'], self::ATLAS_POOL_MAX);
                $note = 'Atlas pool: ' . count($idx->entries) . ' people in the title index; search terms: ' . ($terms ? implode(', ', $terms) : '(none: add search titles to the brief)')
                    . '; ' . count($hits) . ' with a matching title; ' . $knownSkipped . ' already known (skipped before reading); reading ' . count($todo)
                    . (count($hits) - $knownSkipped > count($todo) ? ' (the newest; max ' . self::ATLAS_POOL_MAX . ')' : '');
                $funnel = ['index' => count($idx->entries), 'matched' => count($hits), 'known' => $knownSkipped, 'read' => count($todo)];
            } elseif ($this->pool) {
                $note = 'Atlas pool: title index not built yet (skipped)';
            }
            $this->store->update($id, function ($s) use ($todo, $note, &$funnel) {
                $s['progress']['atlasTodo'] = $todo;
                $s['progress']['atlasFunnel'] = $funnel ?? null;
                $this->log($s, $note);
                if (!$todo) { $s['progress']['atlasDone'] = true; $s['phase'] = 'score'; }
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
            $emails = [];
            foreach ($p['identities'] ?? [] as $idn) {
                if (($idn['type'] ?? '') === 'linkedin' && $li === '') $li = (string) $idn['value'];
                if (($idn['type'] ?? '') === 'email') $emails[] = (string) $idn['value'];
            }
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
                'company' => $company, 'title' => $role, 'location' => $loc, 'country' => (string) ($addr['country'] ?? ''), 'profile' => implode("\n", $lines), 'emails' => $emails]);
        }
        $this->store->update($id, function ($s) use ($batch, $people) {
            $s['progress']['atlasTodo'] = array_values(array_slice($s['progress']['atlasTodo'], count($batch)));
            $added = self::merge($s, $people);
            $this->applyRules($s);
            $this->log($s, 'Atlas pool: read ' . count($batch) . " people, $added new");
            if (!$s['progress']['atlasTodo']) {
                $s['progress']['atlasDone'] = true;
                $s['phase'] = 'score';
                $this->log($s, self::funnel($s, 'atlas', 'Atlas funnel after the rules (before scoring)'));
            }
            return $s;
        });
    }

    /**
     * Part B, before any external search: the "already known" list for the Atlas job. Everyone found by ANY earlier search for the
     * same Atlas job (any source, any status) and everyone in the Atlas job now (any stage, rejected too, read live).
     * Keys: LinkedIn /in/ slug, normalised name + current company, email (hashed), Atlas person id.
     */
    private function buildKnown(array $s): array
    {
        $id = $s['id'];
        $k = self::NO_KNOWN;
        $add = function (array $c, string $why, string $kind) use (&$k) {
            $hit = false;
            if (($c['atlasId'] ?? '') !== '' && !isset($k['id'][$c['atlasId']])) { $k['id'][$c['atlasId']] = $why; $hit = true; }
            foreach (SourcingRules::keys($c) as $key) {
                [$t, $v] = explode(':', $key, 2);
                if (!isset($k[$t][$v])) { $k[$t][$v] = $why; $hit = true; }
            }
            foreach (array_filter(array_merge($c['emailKeys'] ?? [], ($c['email'] ?? '') !== '' ? [SourcingRules::emailKey((string) $c['email'])] : [])) as $e) {
                if (!isset($k['em'][$e])) { $k['em'][$e] = $why; $hit = true; }
            }
            if ($hit && count($k['list']) < 3000) {
                $k['list'][] = ['name' => (string) ($c['name'] ?? ''), 'linkedin' => SourcingRules::linkedinUrl((string) ($c['linkedin'] ?? '')), 'reason' => $why];
                $k[$kind]++;
            }
        };
        if ($this->atlas && $s['project']) {
            for ($page = 1; $page <= 30; $page++) {
                $r = $this->atlas->get('/api/v1/projects/' . $s['project']['id'] . '/candidates', ['expand' => 'identities', 'page' => $page, 'pageSize' => 100]);
                foreach ($r['data'] ?? [] as $pc) {
                    $p = $pc['person'] ?? [];
                    $stage = !empty($pc['rejectedAt']) ? 'Rejected' : (string) ($pc['stage']['name'] ?? 'in the job');
                    $li = '';
                    $emails = [];
                    foreach ($p['identities'] ?? [] as $idn) {
                        if (($idn['type'] ?? '') === 'linkedin' && $li === '') $li = (string) $idn['value'];
                        if (($idn['type'] ?? '') === 'email') $emails[] = SourcingRules::emailKey((string) $idn['value']);
                    }
                    $add(['atlasId' => (string) ($p['id'] ?? ''), 'name' => trim(($p['firstName'] ?? '') . ' ' . ($p['lastName'] ?? '')), 'linkedin' => $li,
                        'company' => (string) ($p['headline']['company'] ?? ''), 'emailKeys' => $emails], "Already in Atlas job ($stage)", 'atlas');
                }
                if (empty($r['pagination']['hasMore'])) break;
            }
        }
        if ($s['project']) {
            foreach ($this->store->all(($this->now)()) as $row) {
                if ($row['id'] === $id || ($row['project']['id'] ?? '') !== $s['project']['id'] || strcmp((string) $row['createdAt'], (string) $s['createdAt']) >= 0) continue;
                try {
                    $o = $this->store->get($row['id']);
                } catch (AppError) {
                    continue;
                }
                $why = 'Already found in search ' . trim(($o['brief']['title'] ?? '') . ' – ' . ($o['brief']['company'] ?? ''), ' –') . ' on ' . substr((string) $o['createdAt'], 0, 10);
                foreach ($o['candidates'] as $c) $add($c, $why, 'earlier');
            }
            // people of deleted searches that were kept as "already known" for this Atlas job (tick box on Delete search)
            foreach ($this->keptKnown((string) $s['project']['id'])['people'] as $p) {
                if (strcmp((string) ($p['createdAt'] ?? ''), (string) $s['createdAt']) >= 0) continue;
                $add($p, 'Already found in deleted search ' . ($p['search'] ?? '') . ' on ' . substr((string) ($p['createdAt'] ?? ''), 0, 10), 'earlier');
            }
        }
        $k['built'] = true;
        return $k;
    }

    private function knownStep(string $id): void
    {
        $k = $this->buildKnown($this->store->get($id));
        $this->store->update($id, function ($s) use ($k) {
            $s['known'] = $k;
            $s['progress']['projectDone'] = true;
            $this->log($s, "Already known for this Atlas job: {$k['atlas']} in the Atlas job, {$k['earlier']} from earlier searches (skipped by every source)");
            $s['phase'] = 'atlas';
            return $s;
        });
    }

    /**
     * Claude chat search: (re)build the "already known" list for its Atlas job (people in the job now, earlier searches, people kept
     * from deleted searches). People of this search found to be known are moved to Excluded with the reason.
     */
    private function refreshKnown(string $id): void
    {
        $s = $this->store->get($id);
        if (!$s['project']) return;
        try {
            $k = $this->buildKnown($s);
        } catch (\Throwable $e) {
            $this->store->update($id, function ($s) use ($e) {
                $this->log($s, 'Already-known list not refreshed: ' . mb_substr($e->getMessage(), 0, 160));
                return $s;
            });
            return;
        }
        $this->store->update($id, function ($s) use ($k) {
            $s['known'] = $k;
            $moved = 0;
            foreach ($s['candidates'] as &$c) {
                if (!in_array($c['status'], ['shortlist', 'reserve'], true) || !($why = self::knownReason($k, $c))) continue;
                $c['status'] = 'excluded';
                $c['why'] = $why;
                $c['known'] = true;
                $moved++;
            }
            unset($c);
            $this->log($s, "Already known for this Atlas job: {$k['atlas']} in the Atlas job, {$k['earlier']} from earlier searches" . ($moved ? "; $moved people of this search moved to Excluded" : ''));
            $this->rerank($s);
            return $s;
        });
    }

    /** Why this person is already known (Part B), else null. Order: Atlas id, LinkedIn, name + company, email. */
    public static function knownReason(array $known, array $c): ?string
    {
        if (($c['atlasId'] ?? '') !== '' && isset($known['id'][$c['atlasId']])) return $known['id'][$c['atlasId']];
        foreach (SourcingRules::keys($c) as $key) {
            [$t, $v] = explode(':', $key, 2);
            if (isset($known[$t][$v])) return $known[$t][$v];
        }
        foreach (array_merge($c['emailKeys'] ?? [], ($c['email'] ?? '') !== '' ? [SourcingRules::emailKey((string) $c['email'])] : []) as $e) {
            if (isset($known['em'][$e])) return $known['em'][$e];
        }
        return null;
    }

    /** The hard rules that need no AI, on every new person (each exclusion gets one reason; flags add up). */
    public function applyRules(array &$s): void
    {
        $office = $s['office'];
        foreach ($s['candidates'] as &$c) {
            if (!empty($c['ruled'])) continue;
            $c['ruled'] = true;
            $c['flags'] = [];
            $ex = function (string $why) use (&$c) { $c['status'] = 'excluded'; $c['why'] = $why; };
            if ($c['status'] === 'approved') continue; // already in Atlas: never re-judged
            // Part B: already known for this Atlas job (earlier searches, in the Atlas job): never scored, never revealed
            if ($why = self::knownReason($s['known'] ?? self::NO_KNOWN, $c)) {
                $c['known'] = true;
                $ex($why);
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
            $live = (string) ($c['live']['employment'] ?? '');
            if (in_array($live, ['employee', 'freelance'], true)) { $type = $live; $ev = 'LinkedIn check'; }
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
                $this->rerank($s);
                $q = self::qualified($s);
                if ($q >= $s['needed']) {
                    if (empty($s['progress']['prospeoDone'])) $this->log($s, "Target reached: $q qualified for {$s['needed']} places, no more Prospeo pages");
                    $s['progress']['prospeoDone'] = true;
                    $s['phase'] = 'finish';
                } else {
                    $s['phase'] = empty($s['progress']['prospeoDone']) ? 'prospeo' : 'finish';
                }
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
                    $this->notScored($c, 'Not scored: the Claude budget for this search (€' . number_format($s['limits']['maxClaudeEur'], 2) . ') is used up; check the must-haves yourself');
                    $n++;
                }
                unset($c);
                $this->log($s, "Claude budget for this search reached: $n people not scored");
                $s['progress']['prospeoDone'] = true;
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
                    $this->notScored($c, 'Not scored (no AI answer): check this profile yourself');
                    continue;
                }
                $this->applyScore($s, $c, $x);
            }
            unset($c);
            $this->rerank($s);
            $this->log($s, 'Scored ' . count($refs) . ' profiles (€' . number_format((float) $r['eur'], 3) . ')');
            return $s;
        });
        Audit::event('sourcing_score', ['search' => $id, 'profiles' => count($refs), 'eur' => round((float) $r['eur'], 4)]);
    }

    /** No score = not qualified (it cannot count towards the target): kept in the Excluded tab with the reason and a flag. */
    private function notScored(array &$c, string $why): void
    {
        $c['notScored'] = true;
        $c['flags'][] = $why;
        $c['gate'] = ['status' => 'excluded', 'why' => $why];
        if ($c['status'] === 'pending') { $c['status'] = 'excluded'; $c['why'] = $why; }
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
        $c['ai'] = $x;
        $c['years'] = is_int($x['years'] ?? null) && trim((string) ($x['yearsEvidence'] ?? '')) !== '' && $x['years'] >= 0 && $x['years'] <= 60 ? $x['years'] : null;
        if (is_int($c['live']['years'] ?? null)) $c['years'] = $c['live']['years']; // from the job dates on LinkedIn (live check)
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
        $liChecked = ($c['li']['status'] ?? '') === 'verified';
        $unverified = 0;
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
            $said = $c['live']['mustHaves'][$must['text']] ?? null; // Bulk verify: the researcher checked it on LinkedIn
            if ($said === 'confirmed') { $st = 'met'; $ev = $ev !== '' ? $ev : 'Confirmed on LinkedIn'; }
            elseif ($said === 'not_on_profile') { $st = 'not_visible'; $ev = ''; }
            // Not visible on an Atlas/Prospeo profile: kept, "Unverified – check on LinkedIn"; the LinkedIn check decides.
            // Only a clear contradiction (missing) excludes straight away. After the LinkedIn check, not on LinkedIn = absent.
            if ($st === 'not_visible' && !$liChecked) $st = 'unverified';
            $c['mustHaves'][] = ['text' => $must['text'], 'status' => $st, 'evidence' => $ev];
            if ($st === 'unverified') {
                $c['flags'][] = self::UNVERIFIED . ': ' . $must['text'];
                if (!$must['allowUnverified']) $unverified++;
            }
            if ($gate['status'] === 'excluded') continue;
            if ($st === 'missing') $gate = ['status' => 'excluded', 'why' => 'Missing must-have: ' . $must['text']];
            elseif ($st === 'not_visible') {
                if ($must['allowUnverified']) $c['flags'][] = 'Unverified – confirm on call: ' . $must['text'];
                else $gate = ['status' => 'excluded', 'why' => 'Must-have not on the LinkedIn profile: ' . $must['text']];
            }
        }
        $min = (int) ($s['minScore'] ?? self::DEFAULTS['minScore']);
        if ($gate['status'] === 'shortlist' && $c['score'] < $min) $gate = ['status' => 'excluded', 'why' => "Score {$c['score']} below the minimum ($min)"];
        // unverified must-haves lower the score slightly (ranking), after the minimum check: they never exclude on their own
        $pen = min(self::UNVERIFIED_MAX, self::UNVERIFIED_PENALTY * $unverified);
        if ($pen > 0) {
            $c['score'] = max(0, $c['score'] - $pen);
            $c['reason'] = mb_substr(trim($c['reason'] . " (−$pen: $unverified must-have" . ($unverified > 1 ? 's' : '') . ' unverified)'), 0, 280);
        }
        $c['gate'] = $gate;
        if ($c['status'] === 'pending') {
            $c['status'] = $gate['status'];
            $c['why'] = $gate['why'];
        }
        $c['flags'] = array_values(array_unique($c['flags']));
    }

    // ------------------------------------------------------------------ target number, shortlist / reserve, done state (Part A, D)

    /** Qualified = passes every rule and scores at least the minimum: shortlist + reserve + approved. */
    public static function qualified(array $s): int
    {
        return count(array_filter($s['candidates'] ?? [], fn ($c) => in_array($c['status'] ?? '', self::QUALIFIED, true)));
    }

    /**
     * Shortlist = the top N qualified by score (approved people keep their place), the rest = Reserve. After the first ranking,
     * every reserve person who moves up is logged in Notes (with what caused it).
     */
    private function rerank(array &$s, string $cause = ''): void
    {
        $approved = count(array_filter($s['candidates'], fn ($c) => $c['status'] === 'approved'));
        $slots = max(0, (int) $s['needed'] - $approved);
        $q = array_keys(array_filter($s['candidates'], fn ($c) => in_array($c['status'], ['shortlist', 'reserve'], true)));
        usort($q, fn ($a, $b) => [$s['candidates'][$b]['score'] ?? -1, $a] <=> [$s['candidates'][$a]['score'] ?? -1, $b]);
        foreach ($q as $rank => $i) {
            $c = &$s['candidates'][$i];
            $new = $rank < $slots ? 'shortlist' : 'reserve';
            if (!empty($s['ranked']) && $c['status'] === 'reserve' && $new === 'shortlist') {
                $this->log($s, 'Moved up from Reserve: ' . $c['name'] . ' (' . ($c['score'] ?? '–') . '/100)' . ($cause !== '' ? ' – ' . $cause : ''));
                $c['flags'][] = 'Moved up from Reserve ' . gmdate('Y-m-d', ($this->now)());
                $c['flags'] = array_values(array_unique($c['flags']));
            }
            $c['status'] = $new;
            $c['why'] = '';
            unset($c);
        }
    }

    /** "32 of 50 found (Atlas 12, Prospeo 9, LinkedIn 11)". */
    public static function progress(array $s): array
    {
        if (($s['source'] ?? '') === self::CHAT) {
            $q = self::qualified($s);
            $n = (int) ($s['needed'] ?? 0);
            return ['found' => $q, 'needed' => $n, 'bySource' => ['claude' => $q], 'text' => min($q, $n) . " of $n found (Claude chat" . ($q > $n ? '; ' . ($q - $n) . ' in reserve' : '') . ')'];
        }
        $by = ['atlas' => 0, 'prospeo' => 0, 'linkedin' => 0];
        foreach ($s['candidates'] ?? [] as $c) if (in_array($c['status'] ?? '', self::QUALIFIED, true)) $by[$c['source'] ?? 'prospeo'] = ($by[$c['source'] ?? 'prospeo'] ?? 0) + 1;
        $q = array_sum($by);
        $n = (int) ($s['needed'] ?? 0);
        $parts = 'Atlas ' . $by['atlas'] . ', Prospeo ' . $by['prospeo'] . ', LinkedIn ' . $by['linkedin'] . ($q > $n ? '; ' . ($q - $n) . ' in reserve' : '');
        return ['found' => $q, 'needed' => $n, 'bySource' => $by, 'text' => min($q, $n) . " of $n found ($parts)"];
    }

    /** "LinkedIn: 34 of 50 verified, 11 new found". */
    public static function verification(array $s): array
    {
        $short = array_filter($s['candidates'] ?? [], fn ($c) => in_array($c['status'] ?? '', ['shortlist', 'approved'], true));
        $ver = count(array_filter($short, fn ($c) => ($c['li']['status'] ?? '') === 'verified'));
        $nf = count(array_filter($short, fn ($c) => ($c['li']['status'] ?? '') === 'notfound'));
        $new = count(array_filter($s['candidates'] ?? [], fn ($c) => ($c['source'] ?? '') === 'linkedin'));
        return ['verified' => $ver, 'notFound' => $nf, 'shortlist' => count($short), 'new' => $new, 'open' => count($short) - $ver - $nf,
            'text' => "LinkedIn: $ver of " . count($short) . ' verified' . ($nf ? " ($nf not found)" : '') . ", $new new found"];
    }

    /** The status line shown on the dashboard and the search page. */
    public static function label(array $s): string
    {
        if (($s['source'] ?? '') === self::CHAT) return self::chatLabel($s);
        $p = self::progress($s);
        return match ($s['status'] ?? '') {
            'draft' => 'Draft brief',
            'running' => 'Searching – ' . $p['text'],
            'linkedin' => (($s['research']['state'] ?? '') === 'running' ? 'LinkedIn research running' : 'Waiting for LinkedIn research') . ' – ' . $p['text'],
            'done' => $p['found'] >= $p['needed'] ? "Done – {$p['needed']} of {$p['needed']} found" : "Finished – only {$p['found']} found",
            'failed' => 'Stopped',
            default => (string) ($s['status'] ?? ''),
        };
    }

    /** Claude chat search: "Waiting for Claude" / "Claude researching since HH:MM" / "Done (X of N)". */
    public static function chatLabel(array $s): string
    {
        $q = min(self::qualified($s), (int) $s['needed']);
        $n = (int) $s['needed'];
        if (($s['status'] ?? '') === 'done') return "Done ($q of $n)";
        $st = self::chatState($s);
        return ($st['state'] === 'running' ? 'Claude researching since ' . $st['since'] : 'Waiting for Claude') . " – $q of $n found";
    }

    /** @return array{state:string,since:?string} waiting | running | done */
    public static function chatState(array $s): array
    {
        $r = $s['research'] ?? [];
        if (($s['status'] ?? '') === 'done') return ['state' => 'done', 'since' => null];
        if (($r['state'] ?? '') === 'running' && !empty($r['since'])) return ['state' => 'running', 'since' => self::brussels((int) strtotime((string) $r['since']))->format('H:i')];
        return ['state' => 'waiting', 'since' => null];
    }

    /**
     * After the Atlas/Prospeo job and after every LinkedIn change: "done" only when N qualified are reached (or the sources are
     * exhausted) AND every shortlisted person is verified or marked not found; else "linkedin" (waiting for LinkedIn research).
     * LinkedIn research switched off = done straight away (unverified people stay "Not verified").
     */
    private function finishState(array &$s): void
    {
        if (($s['source'] ?? '') === self::CHAT) { // no LinkedIn verification: the chat's ranking is the result
            $this->rerank($s);
            return;
        }
        if (!in_array($s['status'], ['running', 'linkedin', 'done'], true) || ($s['status'] === 'running' && $s['phase'] !== 'done')) return;
        $this->rerank($s);
        $q = self::qualified($s);
        $reached = $q >= $s['needed'];
        $open = self::verification($s)['open'];
        $was = $s['status'];
        $done = empty($s['research']['waiting']) || (($reached || !empty($s['research']['exhausted'])) && $open === 0);
        $s['status'] = $done ? 'done' : 'linkedin';
        if ($done && !empty($s['research']['waiting'])) {
            $s['research']['state'] = 'done';
            $s['research']['doneAt'] ??= gmdate('c', ($this->now)());
        }
        if (!$done && ($s['research']['state'] ?? '') === 'done') $s['research']['state'] = 'waiting';
        if ($done && $was !== 'done') {
            $s['doneAt'] = gmdate('c', ($this->now)());
            if ($reached) $this->log($s, "Done: {$s['needed']} of {$s['needed']} found" . (!empty($s['research']['waiting']) ? ', shortlist verified on LinkedIn' : ''));
            else $this->log($s, "Finished – only $q found. " . self::shortfall($s));
        }
        if (!$done && $was === 'done') $this->log($s, 'Back to "Waiting for LinkedIn research": ' . ($open ? "$open shortlisted people to verify" : 'fewer than ' . $s['needed'] . ' qualified'));
    }

    /** Why a search ended below N: the rules that removed most people. */
    public static function shortfall(array $s): string
    {
        $n = [];
        foreach ($s['candidates'] as $c) {
            if ($c['status'] !== 'excluded' && $c['status'] !== 'held') continue;
            $k = self::reasonKey((string) $c['why']);
            $n[$k] = ($n[$k] ?? 0) + 1;
        }
        if (!$n) return 'All sources are exhausted: too few people matched the search titles.';
        arsort($n);
        $top = array_slice($n, 0, 3, true);
        return 'All sources are exhausted. Most people were removed by: ' . implode('; ', array_map(fn ($k, $v) => "$k ($v)", array_keys($top), $top)) . '.';
    }

    public static function reasonKey(string $why): string
    {
        if (preg_match('~^Lives \d+ km from the office \(limit (\d+) km\)~', $why, $m)) return "Too far from the office (over {$m[1]} km)";
        if (str_starts_with($why, 'Lives outside Belgium')) return 'Lives outside Belgium';
        if (str_starts_with($why, 'Already ')) return 'Already known (earlier search or Atlas job)';
        if (preg_match('~^Score \d+ below the minimum \((\d+)\)~', $why, $m)) return "Score below the minimum ({$m[1]})";
        if (str_starts_with($why, 'Held back')) return 'Works at a client (held back)';
        if (str_starts_with($why, 'Not scored')) return 'Not scored (Claude budget)';
        return trim((string) preg_replace('~\s*\((?:"[^"]*"|[^)]*)\)~u', '', $why)) ?: 'Other';
    }

    // ------------------------------------------------------------------ results

    public function list(): array
    {
        return ['searches' => $this->store->all(($this->now)())] + $this->status();
    }

    /**
     * The search page data. Display only: phone, email, skills and gaps are not sent to the page (they stay in the search file and the
     * Excel, see fullView); "In Atlas" / "CV on file" become badges, the languages one short summary.
     */
    public function view(string $id): array
    {
        $v = $this->fullView($id);
        foreach ($v['candidates'] as &$c) {
            $c['inAtlas'] = $c['status'] === 'approved' || ($v['search']['source'] === self::CHAT ? $c['inAtlas'] === 'Yes' : $c['atlasLinked']);
            $c['cvOnFile'] = ($c['cvOnFile'] ?? '') === 'Yes';
            unset($c['phone'], $c['email'], $c['skills'], $c['gaps'], $c['atlasLinked']);
        }
        unset($c);
        return $v;
    }

    /** Every column of every candidate (the Excel file and view()). */
    private function fullView(string $id): array
    {
        $s = $this->store->get($id);
        if (self::lost($s)) {
            $this->resume($id);
            $s = $this->store->get($id);
        }
        $rank = fn ($c) => $c['score'] ?? -1;
        $chat = ($s['source'] ?? '') === self::CHAT;
        $cands = $s['candidates'];
        usort($cands, fn ($a, $b) => [$rank($b), $a['name']] <=> [$rank($a), $b['name']]);
        $out = [];
        foreach ($cands as $c) {
            $out[] = ['id' => $c['id'], 'source' => $c['sources'] ?? [$c['source']], 'name' => $c['name'], 'company' => $c['company'], 'title' => $c['title'], 'linkedin' => $c['linkedin'],
                'location' => $c['location'], 'distanceKm' => $c['distanceKm'], 'score' => $c['score'], 'reason' => $c['reason'], 'skills' => $c['skills'],
                'years' => $c['years'], 'yearsTotal' => self::totalYears($c, ($this->now)()), 'dutch' => $c['dutch'] ?? null, 'french' => $c['french'] ?? null, 'english' => $c['english'] ?? null, 'languages' => self::languageSummary($c),
                'atlasLinked' => ($c['atlasId'] ?? '') !== '', 'inAtlas' => '', 'cvOnFile' => '',
                'employment' => SourcingRules::EMPLOYMENT_LABELS[$c['employment']] ?? 'Unclear', 'flags' => $c['flags'], 'mustHaves' => $c['mustHaves'], 'status' => $c['status'],
                'why' => $c['why'], 'phone' => $c['status'] === 'approved' ? $c['phone'] : null, 'email' => $c['status'] === 'approved' ? $c['email'] : null,
                'push' => $c['push'] ? ['state' => $c['push']['state'], 'error' => $c['push']['error'] ?? null, 'steps' => $c['push']['steps'] ?? []] : null,
                'linkedinStatus' => self::liStatus($c), 'changes' => $c['changes'], 'known' => !empty($c['known']), 'ready' => self::readyFor($s, $c)];
            if ($chat) { // the chat's own results (phone, email, skills and gaps stay in the search file and the Excel, not on screen)
                $x = $c['chat'] ?? [];
                $out[count($out) - 1] = array_replace($out[count($out) - 1], ['phone' => $c['phone'], 'email' => $c['email'], 'phoneVerified' => $x['phoneVerified'] ?? 'None',
                    'employmentType' => ($x['employmentType'] ?? '') !== '' ? $x['employmentType'] : (SourcingRules::EMPLOYMENT_LABELS[$c['employment']] ?? 'Unclear'),
                    'employmentEvidence' => $c['employmentNote'], 'breakdown' => $x['breakdown'] ?? '', 'inAtlas' => $x['inAtlas'] ?? '', 'cvOnFile' => $x['cvOnFile'] ?? '',
                    'gaps' => $x['gaps'] ?? '', 'notes' => $x['notes'] ?? '', 'notReady' => self::chatNotReady($s, $c)]);
            }
        }
        $langs = array_values(array_unique(array_filter(array_map(fn ($l) => SourcingRules::language((string) $l), $s['brief']['languages']))));
        foreach ($s['brief']['mustHaves'] as $m) if ($m['check'] === 'language' && ($l = SourcingRules::language($m['text']))) $langs[] = $l;
        $langs = array_values(array_unique(array_merge(['dutch'], $langs)));
        return ['search' => ['id' => $s['id'], 'createdAt' => $s['createdAt'], 'createdBy' => $s['createdBy'], 'status' => $s['status'], 'phase' => $s['phase'],
            'jobUrl' => $s['jobUrl'], 'contract' => $s['contract'], 'project' => $s['project'], 'brief' => $s['brief'], 'distanceKm' => $s['distanceKm'],
            'office' => $s['office'], 'limits' => $s['limits'], 'usage' => $s['usage'], 'clients' => $s['clients'], 'log' => $s['progress']['log'],
            'counts' => SourcingStore::counts($s), 'research' => $s['research'], 'file' => $s['file'], 'error' => $s['error'], 'languages' => $langs,
            'fileName' => $this->fileName($s), 'needed' => $s['needed'], 'minScore' => $s['minScore'], 'progress' => self::progress($s), 'label' => $this->label2($s, $li = $this->linkedinState($s)),
            'verification' => self::verification($s), 'linkedin' => $li, 'ready' => count(array_filter($s['candidates'], fn ($c) => self::readyFor($s, $c))),
            'source' => $s['source'] ?? 'auto', 'briefText' => $chat ? $s['jobText'] : null, 'chat' => $chat ? self::chatState($s) : null, 'mandatoryLangs' => self::mandatoryLangs($s),
            'known' => ['earlier' => $s['known']['earlier'], 'atlas' => $s['known']['atlas'], 'excluded' => count(array_filter($s['candidates'], fn ($c) => !empty($c['known'])))]],
            'candidates' => $out] + ['switches' => $this->status()];
    }

    /**
     * The search page's Languages column: the languages the person has, e.g. "French (native), English (professional), Dutch (likely)".
     * From the stored French / English / Dutch fields; "Unknown", "Unconfirmed", "No"… are left out; "–" when none is known.
     */
    public static function languageSummary(array $c): string
    {
        $out = [];
        foreach (['french' => 'French', 'english' => 'English', 'dutch' => 'Dutch'] as $k => $name) {
            $v = trim((string) preg_replace('~\s+~u', ' ', (string) ($c[$k] ?? '')));
            if ($v === '' || preg_match('~^(unknown|unconfirmed|not confirmed|not known|not listed|none|no|nee|non|n/a|na|-|–|—|\?)(\W|$)~iu', $v)) continue;
            if (preg_match('~^(yes|ja|oui|true|y)\W*$~iu', $v)) { $out[] = $name; continue; }
            if (preg_match('~^likely\b~iu', $v)) $level = 'likely';
            elseif (preg_match('~^listed on (the )?profile\b~iu', $v)) $level = 'listed';
            else {
                $level = mb_strtolower((string) preg_replace('~^(yes|ja|oui)\s*[,:;–-]\s*~iu', '', $v));
                $level = trim((string) preg_replace('~\s*\(.*$~u', '', $level)) ?: $level; // "Native (mother tongue)" -> "native"
                if (mb_strlen($level) > 24) $level = (preg_match('~^(.{1,24})\s~u', $level, $m) ? $m[1] : mb_substr($level, 0, 23)) . '…'; // at a word end
            }
            $out[] = "$name ($level)";
        }
        return $out ? implode(', ', $out) : '–';
    }

    /**
     * "Ready for JP": on the shortlist (or approved), verified on LinkedIn, and no open "Unverified" / "check on LinkedIn" flag.
     * Other flags (works at a client, "confirm on call" notes, freelance status unclear) may stay.
     */
    public static function ready(array $c): bool
    {
        if (!in_array($c['status'] ?? '', ['shortlist', 'approved'], true) || ($c['li']['status'] ?? '') !== 'verified') return false;
        foreach ($c['flags'] ?? [] as $f) if (preg_match(self::OPEN_FLAG, (string) $f) && !preg_match('~confirm on call~i', (string) $f)) return false;
        return true;
    }

    /** "Ready for JP" for either kind of search. */
    public static function readyFor(array $s, array $c): bool
    {
        return ($s['source'] ?? '') === self::CHAT ? !self::chatNotReady($s, $c) : self::ready($c);
    }

    /** Spoken languages the brief makes mandatory (must-haves of type language) among French and English. */
    public static function mandatoryLangs(array $s): array
    {
        $out = [];
        foreach ($s['brief']['mustHaves'] ?? [] as $m) {
            $l = ($m['check'] ?? '') === 'language' ? SourcingRules::language((string) $m['text']) : null;
            if (in_array($l, ['french', 'english'], true)) $out[] = $l;
        }
        return array_values(array_unique($out));
    }

    /**
     * Claude chat "Ready for JP": shortlisted, phone Verified, employment type matches the brief, French / English not "Unconfirmed"
     * when the brief makes them mandatory, and the location within the distance limit (when the office is known).
     * @return string[] what is still missing (empty = ready)
     */
    public static function chatNotReady(array $s, array $c): array
    {
        if (!in_array($c['status'] ?? '', ['shortlist', 'approved'], true)) return ['not shortlisted'];
        $why = [];
        if (($c['chat']['phoneVerified'] ?? 'None') !== 'Verified') $why[] = 'phone not verified';
        $want = $s['contract'] === 'freelance' ? 'freelance' : 'employee';
        if (($c['employment'] ?? '') !== $want) $why[] = 'employment type ' . (SourcingRules::EMPLOYMENT_LABELS[$c['employment'] ?? 'unclear'] ?? 'Unclear') . ' (brief: ' . ($want === 'freelance' ? 'Freelance' : 'Permanent') . ')';
        foreach (self::mandatoryLangs($s) as $l) {
            $v = trim((string) ($c[$l] ?? ''));
            if ($v === '' || preg_match('~unconfirm|unknown|not confirmed|^(none|no|n/?a|-)$~i', $v)) $why[] = ucfirst($l) . ' unconfirmed (mandatory)';
        }
        if (!empty($c['abroad'])) $why[] = 'lives outside Belgium';
        elseif ($s['office'] && ($c['distanceKm'] ?? null) === null) $why[] = 'location not checked';
        elseif ($s['office'] && $c['distanceKm'] > $s['distanceKm']) $why[] = "{$c['distanceKm']} km from the office (limit {$s['distanceKm']} km)";
        return $why;
    }

    /** The status line, with the LinkedIn state as the one source of truth (a run in progress = "LinkedIn research running"). */
    private function label2(array $s, array $li): string
    {
        if ($li['state'] === 'running' && in_array($s['status'], ['running', 'linkedin'], true)) return 'LinkedIn research running – ' . self::progress($s)['text'];
        return self::label($s);
    }

    /** Stopped by the old read error while the search was there (Part 1 fix): resumed by the cron and when the page opens. */
    public static function lost(array $s): bool
    {
        return ($s['status'] ?? '') === 'failed' && ($s['error'] ?? null) === SourcingStore::GONE;
    }

    /** @return string[] ids of the searches resumed */
    public function resumeLost(): array
    {
        $ids = [];
        foreach ($this->store->all(($this->now)()) as $row) {
            if (($row['status'] ?? '') !== 'failed') continue;
            try {
                if (self::lost($this->store->get($row['id'])) && $this->resume($row['id'])) $ids[] = $row['id'];
            } catch (AppError) {
                continue;
            }
        }
        return $ids;
    }

    private function resume(string $id): bool
    {
        $done = false;
        $this->store->update($id, function ($s) use (&$done) {
            if (!self::lost($s)) return $s;
            $s['status'] = 'running';
            $s['error'] = null;
            if ($s['phase'] === 'done') $s['phase'] = 'finish';
            foreach (['atlas' => 'Atlas', 'prospeo' => 'Prospeo'] as $src => $name) $this->log($s, self::funnel($s, $src, "$name funnel (when it stopped)"));
            $this->log($s, self::RESUMED);
            $done = true;
            return $s;
        });
        if ($done) Audit::event('sourcing_resumed', ['search' => $id]);
        return $done;
    }

    /**
     * Title-index search terms: the brief's search titles and job title, split on "/", "|", ",", ";", " - ", " or ", "&"
     * ("Cloud Engineer / DevOps Engineer" -> cloud engineer, devops engineer; "Cloud/DevOps Engineer" -> cloud engineer,
     * devops engineer), normalised like the index (seniority words dropped). One-word leftovers get the role noun of the group.
     */
    public static function atlasTerms(array $brief, array $seniorityWords = []): array
    {
        $out = [];
        foreach (array_merge($brief['titles'] ?? [], [$brief['title'] ?? '']) as $t) {
            $parts = array_values(array_filter(array_map('trim', preg_split('~\s*(?:/|\||,|;|\s[-–—]\s|\s+or\s+|\s+of\s+|\s+&\s+|\s+and\s+|\s+en\s+|\s+ou\s+)\s*~ui', (string) $t) ?: [])));
            if (!$parts) continue;
            $parts = array_values(array_filter(array_map(fn ($p) => ListMap::normaliseTitle($p, $seniorityWords), $parts)));
            if (!$parts) continue;
            $last = preg_split('~\s+~u', end($parts));
            $noun = count($last) > 1 ? end($last) : '';
            foreach ($parts as $n) {
                if ($noun !== '' && count($parts) > 1 && !preg_match('~\s~u', $n)) $n .= ' ' . $noun; // "cloud" + "devops engineer" -> "cloud engineer"
                if (mb_strlen($n) >= 3 && !in_array($n, $out, true)) $out[] = $n;
            }
        }
        return array_slice($out, 0, 20);
    }

    /**
     * The Atlas people to read: title matches (newest first) minus the people already known for this Atlas job (skipped before
     * reading, so the read budget goes to new people). @return array{0:string[],1:int} ids, known skipped
     */
    public static function atlasPick(array $hits, array $known, int $max): array
    {
        $ids = [];
        $skipped = 0;
        foreach ($hits as $e) {
            $pid = (string) ($e['personId'] ?? '');
            if ($pid === '') continue;
            if (isset($known['id'][$pid])) { $skipped++; continue; }
            if (count($ids) < $max) $ids[] = $pid;
        }
        return [$ids, $skipped];
    }

    /**
     * One source's funnel for the Notes: how many people were left before and after each rule, in rule order, e.g.
     * "Atlas funnel: index 3171 → title match 57 → already known −9 → read 48 → outside Belgium −2 → 46 → … → qualified 12".
     */
    public static function funnel(array $s, string $source, string $label): string
    {
        $mine = array_values(array_filter($s['candidates'] ?? [], fn ($c) => in_array($source, $c['sources'] ?? [$c['source'] ?? ''], true)));
        $parts = [];
        $f = $source === 'atlas' ? ($s['progress']['atlasFunnel'] ?? null) : null;
        if (is_array($f)) $parts[] = "title index {$f['index']} → matching title {$f['matched']} → already known (skipped) −{$f['known']} → read {$f['read']}";
        $left = count($mine);
        $parts[] = "profiles $left";
        $order = ['~^Already known~', '~^Lives outside Belgium~', '~^Too far~', '~^Location~', '~(Freelancer|Self-employed|Interim|Founder|Own company|Employee).*search$~i',
            '~^Works at a client~', '~^Missing must-have~', '~^Must-have not~', '~^Not scored~', '~^Score below~', '~^Rejected~'];
        $by = [];
        $pending = 0;
        foreach ($mine as $c) {
            $st = $c['status'] ?? 'pending';
            if ($st === 'pending') { $pending++; continue; }
            if (in_array($st, self::QUALIFIED, true)) continue;
            $k = $st === 'rejected' ? 'Rejected by JP' : self::reasonKey((string) ($c['why'] ?? ''));
            $by[$k] = ($by[$k] ?? 0) + 1;
        }
        $rank = function (string $k) use ($order): int {
            foreach ($order as $i => $re) if (preg_match($re, $k)) return $i;
            return count($order);
        };
        uksort($by, fn ($a, $b) => [$rank($a), $a] <=> [$rank($b), $b]);
        foreach ($by as $k => $n) {
            $left -= $n;
            $parts[] = "$k −$n → $left";
        }
        if ($pending) $parts[] = "not scored yet $pending";
        $q = array_filter($mine, fn ($c) => in_array($c['status'] ?? '', self::QUALIFIED, true));
        $sl = count(array_filter($q, fn ($c) => in_array($c['status'], ['shortlist', 'approved'], true)));
        $parts[] = 'qualified ' . count($q) . " (shortlist $sl, reserve " . (count($q) - $sl) . ')';
        return "$label: " . implode(' → ', $parts);
    }

    /** LinkedIn status column: Verified <date> / Not found / Not verified. */
    public static function liStatus(array $c): string
    {
        return match ($c['li']['status'] ?? '') { 'verified' => 'Verified ' . substr((string) $c['li']['at'], 0, 10), 'notfound' => 'Not found', default => 'Not verified' };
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
            $name = $c['name'];
            unset($c);
            $this->rerank($s, "$name was rejected");
            $this->finishState($s);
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
            $this->rerank($s);
            $this->finishState($s);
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
        $reveal = self::needsReveal($c);
        $have = $c['source'] !== 'atlas' && !$reveal && empty($c['push']['steps']['enrich']);
        if (!$confirm) {
            throw new AppError(400, 'CONFIRM_REQUIRED', 'Approve ' . $c['name'] . '? ' . ($reveal ? (($c['phone'] || $c['email']) ? 'Prospeo looks up the missing ' . ($c['phone'] ? 'email' : 'mobile') . ' (up to 11 credits; the imported ' . ($c['phone'] ? 'phone' : 'email') . ' is kept). ' : 'Prospeo reveals their email and mobile (up to 11 credits). ') : '')
                . ($have ? 'The imported phone and email are used (no Prospeo credits). ' : '')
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
                if (self::needsReveal($c) && empty($steps['enrich'])) {
                    $found = $this->enrich($c);
                    $contact = ['email' => $c['email'] ?: $found['email'], 'phone' => $c['phone'] ?: $found['phone']]; // the imported ones first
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

    /** Prospeo only for what is missing: Atlas people never, people with an imported phone AND email never. */
    private static function needsReveal(array $c): bool
    {
        return $c['source'] !== 'atlas' && empty($c['push']['steps']['enrich']) && !($c['phone'] && $c['email']);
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

    // ------------------------------------------------------------------ LinkedIn research (a Claude-in-Chrome task works the /sourcing/research page)

    public const RUN_FILE = 'linkedin-run.json';
    public const BUDGET_FILE = 'linkedin-budget.json';

    private function sfile(string $name): string
    {
        return $this->store->dir . '/../' . $name;
    }

    // ------------------------------------------------------------------ Delete search

    public const KEPT_MAX = 5000;

    /** The small per-Atlas-job list of people kept from deleted searches: name, company, LinkedIn URL, Atlas id, hashed emails. */
    private function keptFile(string $projectId): string
    {
        return $this->store->dir . '/known-' . substr(hash('sha256', $projectId), 0, 24) . '.json';
    }

    public function keptKnown(string $projectId): array
    {
        $d = $projectId === '' ? null : JsonStore::read($this->keptFile($projectId), null);
        return is_array($d) && is_array($d['people'] ?? null) ? $d : ['project' => $projectId, 'people' => []];
    }

    /**
     * "Delete search": removes the search (its shortlist, reserve, excluded list and notes) from Signal Desk. Refused while a step
     * runs or LinkedIn research is in progress on it. People approved to Atlas stay in Atlas; the Excel file in SharePoint stays.
     * $keepKnown: keep its people as "already known" for the same Atlas job (default off, so a test search blocks nobody).
     */
    public function deleteSearch(string $id, bool $keepKnown): array
    {
        $this->store->file($id);
        if (!$this->store->exists($id)) throw new NotFoundError(SourcingStore::GONE);
        $lock = $this->store->dir . '/' . $id . '.step.lock';
        $fh = fopen($lock, 'c');
        if (!$fh) throw new \RuntimeException('Cannot open lock');
        $kept = 0;
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) throw new AppError(409, 'SEARCH_RUNNING', 'This search is running a step right now. Stop or wait for the LinkedIn run first, then try again.');
            $s = $this->store->delete($id, function (array $s) use ($keepKnown, &$kept) {
                if ($this->linkedinState($s)['state'] === 'running') throw new AppError(409, 'LINKEDIN_RUNNING', 'LinkedIn research is in progress on this search. Stop or wait for the LinkedIn run first.');
                $cs = ($s['source'] ?? '') === self::CHAT ? self::chatState($s) : null;
                if ($cs && $cs['state'] === 'running' && (int) strtotime((string) $s['research']['since']) > ($this->now)() - self::RUN_HOURS * 3600) {
                    throw new AppError(409, 'CLAUDE_RUNNING', 'Claude is researching this search (since ' . $cs['since'] . '). Press "Research done" on the research page first, or wait.');
                }
                if ($keepKnown && $s['project']) $kept = $this->keepKnown($s);
            });
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        @unlink($lock);
        // a finished LinkedIn run that pointed at this search no longer does
        JsonStore::update($this->sfile(self::RUN_FILE), null, function ($r) use ($id) {
            if (is_array($r) && ($r['search'] ?? '') === $id) $r['search'] = null;
            return $r;
        });
        Audit::event('sourcing_delete', ['user' => $this->user, 'search' => $id, 'keepKnown' => $keepKnown && $s['project'] !== null, 'kept' => $kept]);
        $name = trim(($s['brief']['title'] ?? '') . ' – ' . ($s['brief']['company'] ?? ''), ' –');
        return ['deleted' => $id, 'kept' => $kept, 'message' => "Deleted '$name' (" . substr((string) $s['createdAt'], 0, 10) . ')'
            . ($kept ? ": $kept people kept as \"already known\" for this Atlas job." : '.')];
    }

    /** Adds every person of the search (any status) to the Atlas job's kept list: identifiers only, emails hashed. */
    private function keepKnown(array $s): int
    {
        $pid = (string) $s['project']['id'];
        $search = trim(($s['brief']['title'] ?? '') . ' – ' . ($s['brief']['company'] ?? ''), ' –');
        $rows = [];
        foreach ($s['candidates'] as $c) {
            $em = array_values(array_unique(array_filter(array_merge($c['emailKeys'] ?? [], ($c['email'] ?? '') !== '' ? [SourcingRules::emailKey((string) $c['email'])] : []))));
            $rows[] = ['name' => (string) ($c['name'] ?? ''), 'company' => (string) ($c['company'] ?? ''), 'linkedin' => SourcingRules::linkedinUrl((string) ($c['linkedin'] ?? '')),
                'atlasId' => (string) ($c['atlasId'] ?? ''), 'emailKeys' => $em, 'search' => $search, 'searchId' => $s['id'], 'createdAt' => $s['createdAt']];
        }
        JsonStore::update($this->keptFile($pid), null, function ($d) use ($pid, $rows, $s) {
            $d = is_array($d) && is_array($d['people'] ?? null) ? $d : ['project' => $pid, 'people' => []];
            $d['people'] = array_values(array_filter($d['people'], fn ($p) => ($p['searchId'] ?? '') !== $s['id'])); // a retried delete never doubles them
            $d['people'] = array_slice(array_merge($d['people'], $rows), -self::KEPT_MAX);
            return $d;
        });
        return count($rows);
    }

    /** JP's switch "Waiting for LinkedIn research": off = the search is done without LinkedIn (unverified people stay "Not verified"). */
    public function setResearch(string $id, bool $waiting): array
    {
        $this->store->update($id, function ($s) use ($waiting) {
            $s['research']['waiting'] = $waiting;
            if ($waiting) {
                $s['research']['doneAt'] = null;
                $s['research']['exhausted'] = false;
                if ($s['research']['state'] === 'done') $s['research']['state'] = 'waiting';
            }
            $this->finishState($s);
            return $s;
        });
        Audit::event('sourcing_research_switch', ['user' => $this->user, 'search' => $id, 'waiting' => $waiting]);
        $this->publish($id);
        return $this->view($id);
    }

    public static function brussels(int $t): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone('Europe/Brussels'));
    }

    /** Weekdays 09:00-18:00 Europe/Brussels. */
    public static function workingHours(int $t): bool
    {
        $d = self::brussels($t);
        $hm = (int) $d->format('Hi');
        return (int) $d->format('N') <= 5 && $hm >= 900 && $hm < 1800;
    }

    /** The LinkedIn run in progress (started less than 3 hours ago and not finished), else null. */
    public function runInProgress(): ?array
    {
        $r = JsonStore::read($this->sfile(self::RUN_FILE), null);
        if (!is_array($r) || empty($r['startedAt']) || !empty($r['finishedAt'])) return null;
        return (int) $r['startedAt'] > ($this->now)() - self::RUN_HOURS * 3600 ? $r : null;
    }

    private function endRun(string $why): void
    {
        JsonStore::update($this->sfile(self::RUN_FILE), null, function ($r) use ($why) {
            if (!is_array($r) || !empty($r['finishedAt'])) return $r;
            $r['finishedAt'] = ($this->now)();
            $r['endedBy'] = $why;
            return $r;
        });
    }

    /** LinkedIn profiles opened today (Brussels date) of the daily limit. */
    public function budget(): array
    {
        $today = self::brussels(($this->now)())->format('Y-m-d');
        $b = JsonStore::read($this->sfile(self::BUDGET_FILE), null);
        $opened = is_array($b) && ($b['date'] ?? '') === $today ? (int) $b['opened'] : 0;
        $limit = $this->settings()['linkedinDailyLimit'];
        return ['date' => $today, 'opened' => $opened, 'limit' => $limit, 'used' => $opened >= $limit, 'text' => "profiles opened today: $opened of $limit"];
    }

    /** The task (or JP) records how many profiles it opened today; at the limit the run stops and the next run resumes. */
    public function saveBudget(mixed $opened): array
    {
        if (is_string($opened) && preg_match('~^\s*\+\s*(\d{1,4})\s*$~', $opened, $m)) $opened = $this->budget()['opened'] + (int) $m[1]; // "+N": N more opened
        if (is_string($opened)) $opened = trim($opened);
        if (!is_numeric($opened) || (int) $opened != $opened || (int) $opened < 0 || (int) $opened > 5000) throw new ValidationError('Profiles opened today must be a whole number, or +N to add N.');
        $today = self::brussels(($this->now)())->format('Y-m-d');
        JsonStore::write($this->sfile(self::BUDGET_FILE), ['date' => $today, 'opened' => (int) $opened]);
        $b = $this->budget();
        if ($b['used']) {
            $this->endRun('daily budget');
            foreach ($this->store->all(($this->now)()) as $row) {
                if (!in_array($row['status'], ['running', 'linkedin'], true)) continue;
                $this->store->update($row['id'], function ($s) use ($b) {
                    if ($s['research']['state'] === 'running') {
                        $s['research']['state'] = 'waiting';
                        $s['research']['reason'] = "daily LinkedIn profile budget used up ({$b['opened']} of {$b['limit']}): the next run continues";
                        $this->log($s, 'LinkedIn run stopped: ' . $s['research']['reason']);
                    }
                    return $s;
                });
            }
        }
        Audit::event('linkedin_budget', ['user' => $this->user, 'opened' => $b['opened'], 'limit' => $b['limit']]);
        return ['budget' => $b];
    }

    private function assertBudget(): void
    {
        $b = $this->budget();
        if ($b['used']) throw new AppError(409, 'LINKEDIN_BUDGET', "Daily LinkedIn profile budget used up ({$b['opened']} of {$b['limit']}): continue tomorrow.");
    }

    /** LinkedIn status of a search: Off / Waiting (why) / Running since HH:MM (session link) / Done / Not started (reason). */
    public function linkedinState(array $s): array
    {
        if (($s['source'] ?? '') === self::CHAT) return ['state' => 'off', 'text' => 'Not used (Claude chat search)', 'since' => null, 'sessionUrl' => null, 'reason' => '', 'banner' => null];
        $r = $s['research'];
        if (empty($r['waiting'])) return ['state' => 'off', 'text' => 'Off (no LinkedIn research for this search)', 'since' => null, 'sessionUrl' => null, 'reason' => ''];
        $state = (string) $r['state'];
        $reason = (string) $r['reason'];
        if ($state === 'running' && (int) strtotime((string) $r['since']) < ($this->now)() - self::RUN_HOURS * 3600) {
            $state = 'waiting';
            $reason = 'the last run ended without "Research done": the next run continues';
        }
        if ($state === 'done' && $s['status'] !== 'done') $state = 'waiting';
        $session = $r['sessionUrl'];
        $sinceTs = $r['since'] ? (int) strtotime((string) $r['since']) : null;
        // a run in progress for this search (the hourly watch-mode task or a trigger) is the source of truth
        if ($state !== 'running' && in_array($s['status'], ['running', 'linkedin'], true) && ($run = $this->runInProgress()) && ($run['search'] ?? '') === $s['id']) {
            $state = 'running';
            $reason = '';
            $sinceTs = (int) ($run['startedAt'] ?? 0) ?: null;
            $session = $run['sessionUrl'] ?? null;
        }
        $since = $sinceTs ? self::brussels($sinceTs)->format('H:i') : null;
        $text = match ($state) {
            'running' => 'Running since ' . $since,
            'done' => 'Done',
            'not_started' => 'Not started (' . $reason . ')',
            default => $reason === self::SCHEDULED ? 'Waiting – ' . $reason : 'Waiting' . ($reason !== '' ? ' (' . $reason . ')' : ''),
        };
        $v = self::verification($s);
        $banner = $state === 'running' ? "LinkedIn research running since $since – {$v['verified']} of {$v['shortlist']} verified" : null;
        return ['state' => $state, 'text' => $text, 'since' => $since, 'sessionUrl' => $state === 'running' ? $session : null, 'reason' => $reason, 'banner' => $banner];
    }

    /**
     * Start the LinkedIn task (a Claude Code routine) for a search: only on weekdays 09:00-18:00 Brussels, only when no run is in
     * progress and the daily profile budget is not used up. One POST, never retried (the routine API has no idempotency).
     * @return array{fired:bool,state:string,reason:string}
     */
    public function fireLinkedIn(string $id, string $via): array
    {
        return JsonStore::locked($this->sfile(self::RUN_FILE) . '.fire', function () use ($id, $via) {
            $s = $this->store->get($id);
            $set = function (string $state, string $reason, array $extra = []) use ($id) {
                $this->store->update($id, function ($s) use ($state, $reason, $extra) {
                    $s['research'] = array_replace($s['research'], ['state' => $state, 'reason' => $reason], $extra);
                    $this->log($s, 'LinkedIn: ' . match ($state) { 'running' => 'task started', 'not_started' => 'not started: ' . $reason, default => 'waiting: ' . $reason });
                    return $s;
                });
                return ['fired' => $state === 'running', 'state' => $state, 'reason' => $reason];
            };
            if (empty($s['research']['waiting'])) return ['fired' => false, 'state' => 'off', 'reason' => 'LinkedIn research is off for this search'];
            if (!in_array($s['status'], ['running', 'linkedin'], true)) return ['fired' => false, 'state' => (string) $s['research']['state'], 'reason' => 'this search is not waiting for LinkedIn research'];
            if (!$this->task->configured()) return $set('waiting', self::SCHEDULED);
            $now = ($this->now)();
            if (!self::workingHours($now)) return $set('waiting', 'outside working hours');
            if ($run = $this->runInProgress()) return $set('waiting', ($run['search'] ?? '') === $id ? 'already being researched' : 'another search is being researched');
            if ($this->budget()['used']) return $set('waiting', 'daily LinkedIn profile budget used up');
            $text = 'Research search ' . $s['id'] . ': ' . ($s['brief']['title'] ?: 'job') . ' - ' . ($s['brief']['company'] ?: 'company unknown') . ', ' . $s['needed']
                . ' candidates needed. Then continue with any other waiting searches.';
            $r = $this->task->fire($text);
            Audit::event('linkedin_fire', ['user' => $this->user, 'search' => $id, 'via' => $via, 'status' => $r['status'], 'result' => $r['state']]);
            if ($r['state'] !== 'running') return $set($r['state'], $r['message']);
            JsonStore::write($this->sfile(self::RUN_FILE), ['startedAt' => $now, 'finishedAt' => null, 'search' => $id, 'sessionUrl' => $r['sessionUrl'], 'via' => $via]);
            return $set('running', '', ['since' => gmdate('c', $now), 'sessionUrl' => $r['sessionUrl'], 'firedAt' => gmdate('c', $now)]);
        });
    }

    /** Search page button "Start LinkedIn research now" (the same checks as on Start search). */
    public function startLinkedIn(string $id): array
    {
        $r = $this->fireLinkedIn($id, 'button');
        $v = $this->view($id);
        return $v + ['message' => $r['fired'] ? 'LinkedIn research started.' : ($v['search']['linkedin']['state'] === 'running' ? null : 'LinkedIn research: ' . $v['search']['linkedin']['text'])];
    }

    /** Research page "Start research": the task (or JP) marks this search as being researched now. */
    public function researchStart(string $id): array
    {
        $now = ($this->now)();
        if (($this->store->get($id)['source'] ?? '') === self::CHAT) { // "Claude researching since HH:MM" (no LinkedIn run, no task trigger)
            $this->refreshKnown($id);
            $this->store->update($id, function ($s) use ($now) {
                $s['status'] = 'claude';
                $s['research'] = array_replace($s['research'], ['state' => 'running', 'reason' => '', 'since' => gmdate('c', $now), 'doneAt' => null]);
                $this->log($s, 'Claude research started (' . $this->user . ')');
                return $s;
            });
            Audit::event('claude_research_start', ['user' => $this->user, 'search' => $id]);
            return $this->researchQueue();
        }
        $this->store->update($id, function ($s) use ($now) {
            if (!in_array($s['status'], ['running', 'linkedin'], true)) throw new AppError(409, 'NOT_WAITING', 'This search is not waiting for LinkedIn research.');
            $s['research'] = array_replace($s['research'], ['state' => 'running', 'reason' => '', 'since' => gmdate('c', $now)]);
            $this->log($s, 'LinkedIn research started by ' . $this->user);
            return $s;
        });
        $run = $this->runInProgress();
        JsonStore::write($this->sfile(self::RUN_FILE), ['startedAt' => $now, 'finishedAt' => null, 'search' => $id, 'sessionUrl' => $run['sessionUrl'] ?? null, 'via' => 'research page']);
        Audit::event('linkedin_research_start', ['user' => $this->user, 'search' => $id]);
        return $this->researchQueue();
    }

    /** Waiting searches with everything a researcher needs: brief, rules, who to verify, who is already known, progress. */
    public function researchQueue(): array
    {
        $out = [];
        foreach ($this->store->all(($this->now)()) as $row) {
            if (!$row['research'] || !in_array($row['status'], ['running', 'linkedin'], true)) continue;
            $s = $this->store->get($row['id']);
            $verify = array_values(array_filter($s['candidates'], fn ($c) => in_array($c['status'], ['shortlist', 'approved'], true) && $c['li'] === null));
            usort($verify, fn ($a, $b) => ($b['score'] ?? -1) <=> ($a['score'] ?? -1));
            $known = array_merge($s['known']['list'], array_map(fn ($c) => ['name' => $c['name'], 'linkedin' => $c['linkedin'],
                'reason' => 'in this search (' . (in_array($c['status'], ['excluded', 'held', 'rejected'], true) ? $c['why'] : $c['status']) . ')'], $s['candidates']));
            $out[] = ['id' => $s['id'], 'createdAt' => $s['createdAt'], 'title' => $s['brief']['title'], 'company' => $s['brief']['company'], 'project' => $s['project'],
                'contract' => $s['contract'], 'brief' => $s['brief'], 'jobUrl' => $s['jobUrl'], 'office' => $s['brief']['officeCity'] ?: ($s['office']['name'] ?? null),
                'distanceKm' => $s['distanceKm'], 'clients' => $s['clients'], 'needed' => $s['needed'], 'minScore' => $s['minScore'], 'status' => $s['status'],
                'label' => self::label($s), 'progress' => self::progress($s), 'verification' => self::verification($s), 'linkedin' => $this->linkedinState($s),
                'targetReached' => self::qualified($s) >= $s['needed'], 'rules' => self::rulesText($s),
                'verify' => array_map(fn ($c) => ['id' => $c['id'], 'name' => $c['name'], 'linkedin' => $c['linkedin'], 'company' => $c['company'], 'title' => $c['title'],
                    'location' => $c['location'], 'score' => $c['score'], 'source' => $c['source'], 'years' => $c['years'],
                    'employment' => SourcingRules::EMPLOYMENT_LABELS[$c['employment']] ?? 'Unclear',
                    'unverified' => array_values(array_column(array_filter($c['mustHaves'], fn ($m) => ($m['status'] ?? '') === 'unverified'), 'text'))], $verify),
                'known' => $known];
        }
        return ['searches' => $out, 'claude' => $this->chatQueue(), 'budget' => $this->budget(), 'run' => $this->runInProgress()];
    }

    /** "Waiting for Claude" on the research page, oldest first: the full brief, target, Atlas job and the already-known list. */
    public function chatQueue(): array
    {
        $rows = array_filter($this->store->all(($this->now)()), fn ($r) => ($r['status'] ?? '') === 'claude');
        usort($rows, fn ($a, $b) => strcmp((string) $a['createdAt'], (string) $b['createdAt']));
        $out = [];
        foreach ($rows as $row) {
            try {
                $s = $this->store->get($row['id']);
            } catch (AppError) {
                continue;
            }
            $known = array_merge(array_map(fn ($k) => ['name' => $k['name'], 'linkedin' => $k['linkedin'], 'reason' => $k['reason']], $s['known']['list']),
                array_map(fn ($c) => ['name' => $c['name'], 'linkedin' => $c['linkedin'], 'reason' => 'in this search (' . ($c['why'] !== '' ? $c['why'] : $c['status']) . ')'], $s['candidates']));
            $out[] = ['id' => $s['id'], 'createdAt' => $s['createdAt'], 'createdBy' => $s['createdBy'], 'title' => $s['brief']['title'], 'company' => $s['brief']['company'],
                'briefText' => $s['jobText'], 'brief' => $s['brief'], 'needed' => $s['needed'], 'contract' => $s['contract'], 'project' => $s['project'],
                'office' => $s['brief']['officeCity'] ?: ($s['office']['name'] ?? null), 'distanceKm' => $s['distanceKm'], 'state' => self::chatState($s), 'label' => self::chatLabel($s),
                'progress' => self::progress($s), 'counts' => SourcingStore::counts($s), 'knownBuilt' => !empty($s['known']['built']), 'known' => $known];
        }
        return $out;
    }

    public static function rulesText(array $s): array
    {
        $r = ['Lives in Belgium, within ' . $s['distanceKm'] . ' km (straight line) of the office' . (($s['office']['name'] ?? '') !== '' ? ' (' . $s['brief']['officeCity'] . ')' : '')];
        $r[] = $s['contract'] === 'permanent'
            ? 'Permanent: no freelancers, self-employed, interim, own BV, founders / co-founders, or people running a company next to a job'
            : 'Freelance: freelancers / self-employed wanted, no employees';
        if ($s['clients']) $r[] = 'Held back (not added): people working at a client: ' . implode(', ', $s['clients']);
        $r[] = 'Skip everyone in the "Already known" list (earlier searches for this Atlas job, people in the Atlas job, people in this search)';
        foreach ($s['brief']['mustHaves'] as $m) $r[] = 'Must-have: ' . $m['text'] . ($m['allowUnverified'] ? ' (may be unverified: confirm on call)' : ' (not visible on Atlas/Prospeo = "Unverified – check on LinkedIn": confirm it on LinkedIn; clearly absent there = excluded)');
        $r[] = 'Qualified = passes every rule and scores at least ' . ($s['minScore'] ?? self::DEFAULTS['minScore']) . '/100; ' . ($s['needed'] ?? self::DEFAULTS['needed']) . ' candidates needed';
        $r[] = 'Work order: verify the shortlisted Atlas/Prospeo people first (highest score first), then find new people until the target is reached';
        return $r;
    }

    private function researchable(array $s): void
    {
        if (!in_array($s['status'], ['running', 'linkedin', 'done'], true)) throw new AppError(409, 'NOT_STARTED', 'Start the search first.');
    }

    /** A person found on LinkedIn (by the browser task or by hand): the same rules and scoring as the rest. Never reveals phones. */
    public function addResearch(string $id, array $in): array
    {
        [$name, $li, $running] = $this->addOne($id, $in);
        if (!$running) {
            for ($i = 0; $i < 4; $i++) {
                if ($this->store->get($id)['status'] !== 'running') break;
                $this->step($id);
            }
        }
        return $this->view($id) + ['message' => $this->addResult($id, $name, $li)];
    }

    /** "<name>: shortlisted (78/100)" / "excluded: …" for a person just added. */
    private function addResult(string $id, string $name, string $li): string
    {
        $last = null;
        foreach ($this->store->get($id)['candidates'] as $x) if (SourcingRules::slug($x['linkedin']) === SourcingRules::slug($li)) $last = $x;
        return $name . ': ' . ($last ? match ($last['status']) {
            'shortlist' => 'shortlisted' . ($last['score'] !== null ? " ({$last['score']}/100)" : ''),
            'reserve' => 'qualified, in Reserve' . ($last['score'] !== null ? " ({$last['score']}/100)" : ''),
            'held' => $last['why'], 'excluded' => 'excluded: ' . $last['why'], 'pending' => 'added (scored by the running search)', default => $last['status'] } : 'added');
    }

    /** Add one LinkedIn person (form or Bulk add row), not yet scored. @return array{0:string,1:string,2:bool} name, LinkedIn URL, search was already running */
    private function addOne(string $id, array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        $li = trim((string) ($in['linkedin'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) throw new ValidationError('Name is required.');
        if (!SourcingRules::slug($li)) throw new ValidationError('LinkedIn URL must be a linkedin.com/in/… link.');
        $f = fn (string $k, int $len) => mb_substr(trim((string) (is_scalar($in[$k] ?? null) ? $in[$k] : '')), 0, $len);
        $employment = $f('employment', 40);
        $lines = ['Source: LinkedIn research (checked live on LinkedIn)', 'Current: ' . $f('title', 200) . ($f('company', 150) !== '' ? ' at ' . $f('company', 150) : ''),
            'Location: ' . $f('location', 150), 'Years of experience (as entered): ' . $f('years', 20), 'Dutch evidence: ' . $f('dutch', 300), 'French evidence: ' . $f('french', 300),
            'Employment type (as entered): ' . $employment, 'Skills: ' . $f('skills', 1000), 'Notes: ' . $f('notes', 2000)];
        $c = self::candidate(['source' => 'linkedin', 'name' => $name, 'linkedin' => $li, 'company' => $f('company', 150), 'title' => $f('title', 200),
            'headline' => $employment, 'location' => $f('location', 150), 'profile' => implode("\n", array_filter($lines, fn ($l) => !str_ends_with($l, ': '))),
            'years_experience' => is_int($in['years_experience'] ?? null) ? $in['years_experience'] : null,
            'addedBy' => $this->user, 'research' => ['years' => $f('years', 20), 'dutch' => $f('dutch', 300), 'employment' => $employment, 'skills' => $f('skills', 1000), 'notes' => $f('notes', 2000)],
            'li' => ['status' => 'verified', 'at' => gmdate('c', ($this->now)()), 'by' => $this->user]]);
        $this->assertBudget();
        $running = false;
        $this->store->update($id, function ($s) use ($c, &$running) {
            $this->researchable($s);
            if (self::qualified($s) >= $s['needed']) {
                throw new AppError(409, 'TARGET_REACHED', 'Target reached (' . self::qualified($s) . ' qualified for ' . $s['needed'] . ' places): no more LinkedIn discovery for this search. Finish the verification of the shortlist.');
            }
            if ($why = self::knownReason($s['known'], $c)) throw new AppError(409, 'ALREADY_KNOWN', "Already known – $why");
            foreach ($s['candidates'] as $x) {
                if (array_intersect(SourcingRules::keys($x), SourcingRules::keys($c))) {
                    throw new AppError(409, 'ALREADY_KNOWN', 'Already known – in this search (' . (in_array($x['status'], ['excluded', 'held', 'rejected'], true) ? $x['why'] : $x['status']) . ')');
                }
            }
            self::merge($s, [$c]);
            $this->applyRules($s);
            $running = $s['status'] === 'running';
            if (!$running) { // score it now (the same Claude scoring as the rest); a running search scores it in its own steps
                $s['status'] = 'running';
                $s['phase'] = 'score';
            }
            return $s;
        });
        Audit::event('sourcing_research_add', ['user' => $this->user, 'search' => $id]);
        return [$name, $li, $running];
    }

    public const BULK_MAX = 50;

    /** The pasted JSON array (at most BULK_MAX objects). */
    private static function bulkItems(mixed $json): array
    {
        $d = is_array($json) ? $json : json_decode(trim((string) $json), true);
        if (!is_array($d) || ($d && !array_is_list($d))) throw new ValidationError('Paste a JSON array: [ {…}, {…} ] (see the format above the box).');
        if (!$d) throw new ValidationError('The JSON array is empty.');
        if (count($d) > self::BULK_MAX) throw new ValidationError('At most ' . self::BULK_MAX . ' people per save (this has ' . count($d) . ').');
        return $d;
    }

    /** A text field of a bulk row (lists joined with ", "; numbers as text). */
    /** A whole number of years from a Bulk row (default: years_experience = total career years); null when not given. */
    private static function bulkYears(array $r, string ...$keys): ?int
    {
        $keys = $keys ?: ['years_experience', 'yearsExperience'];
        foreach ($keys as $k) {
            if (!array_key_exists($k, $r) || $r[$k] === null || $r[$k] === '') continue;
            $v = $r[$k];
            if (is_string($v) && preg_match('~^\s*(\d{1,2})\s*(\+|yrs?|years?|jaar|ans)?\s*$~i', $v, $m)) $v = (int) $m[1];
            if (is_float($v) && $v == floor($v)) $v = (int) $v;
            if (!is_int($v) || $v < 0 || $v > 60) throw new ValidationError("$keys[0] must be a whole number of years (0 to 60).");
            return $v;
        }
        return null;
    }

    /**
     * Total years of professional experience for the Years column: years_experience when given; else from the earliest job start
     * date on the profile / LinkedIn check (whole years until today); else the relevant years; else null ("–").
     */
    public static function totalYears(array $c, int $now): ?int
    {
        if (is_int($c['years_experience'] ?? null)) return $c['years_experience'];
        $starts = [];
        if (preg_match_all('~^(?:Job|Earlier record[^:\n]*):[^\n]*?\((19[5-9]\d|20\d\d)(?:-(\d{1,2}))?\s*[–-]~mu', (string) ($c['profile'] ?? ''), $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $starts[] = [(int) $x[1], max(1, min(12, (int) ($x[2] ?? 0) ?: 1))];
        }
        foreach ([$c['live']['start'] ?? '', ...array_map(fn ($h) => $h['start'] ?? '', $c['history'] ?? [])] as $s) {
            if (preg_match('~^(19[5-9]\d|20\d\d)(?:-(\d{1,2}))?~', (string) $s, $x)) $starts[] = [(int) $x[1], max(1, min(12, (int) ($x[2] ?? 0) ?: 1))];
        }
        $yNow = (int) gmdate('Y', $now);
        $mNow = (int) gmdate('n', $now);
        $best = null;
        foreach ($starts as [$y, $mo]) {
            $years = $yNow - $y - ($mNow < $mo ? 1 : 0);
            if ($years >= 0 && $years <= 60 && ($best === null || $years > $best)) $best = $years;
        }
        if ($best !== null) return $best;
        return is_int($c['years'] ?? null) ? $c['years'] : null;
    }

    private static function bulkStr(array $r, string $k): string
    {
        $v = $r[$k] ?? '';
        if (is_array($v)) $v = implode(', ', array_filter(array_map(fn ($x) => is_scalar($x) ? trim((string) $x) : '', $v)));
        return is_scalar($v) && !is_bool($v) ? trim((string) $v) : '';
    }

    private static function bulkWho(mixed $r): string
    {
        if (!is_array($r)) return '';
        foreach (['name', 'personId', 'linkedinUrl'] as $k) if (($v = self::bulkStr($r, $k)) !== '') return mb_substr($v, 0, 120);
        return '';
    }

    private static function bulkRow(mixed $r): array
    {
        if (!is_array($r) || ($r && array_is_list($r))) throw new ValidationError('Each row must be an object { … }.');
        return $r;
    }

    /** The search's person for a Bulk verify row: personId (the id on this page, or the Atlas person id), else the LinkedIn URL. */
    private function bulkCandidate(array $s, array $r): array
    {
        $pid = self::bulkStr($r, 'personId');
        $slug = SourcingRules::slug(self::bulkStr($r, 'linkedinUrl'));
        foreach ($s['candidates'] as $c) {
            if ($pid !== '' ? ($c['id'] === $pid || ($c['atlasId'] ?? '') === $pid) : ($slug && SourcingRules::slug($c['linkedin']) === $slug)) return $c;
        }
        if ($pid === '' && !$slug) throw new ValidationError('Give personId (from this page) or linkedinUrl.');
        throw new AppError(404, 'NOT_IN_SEARCH', 'Not in this search: ' . ($pid !== '' ? "personId \"$pid\"" : 'linkedinUrl ' . self::bulkStr($r, 'linkedinUrl')));
    }

    /**
     * Bulk verify: several LinkedIn checks in one go. Each row runs exactly what one Verify form does (history, change flags, rules,
     * re-score, reserve moves up); a bad row gets its own error and never blocks the others. The Excel file is rebuilt once.
     */
    public function verifyBulk(string $id, mixed $json): array
    {
        $items = self::bulkItems($json);
        $this->researchable($this->store->get($id));
        $results = [];
        $saved = 0;
        foreach ($items as $i => $r) {
            try {
                $r = self::bulkRow($r);
                $c = $this->bulkCandidate($this->store->get($id), $r);
                $emp = strtolower(self::bulkStr($r, 'employmentType'));
                $in = ['linkedin' => self::bulkStr($r, 'linkedinUrl'), 'title' => self::bulkStr($r, 'currentTitle'), 'company' => self::bulkStr($r, 'currentCompany'),
                    'start' => self::bulkStr($r, 'startDate'), 'location' => self::bulkStr($r, 'city'), 'employment' => $emp === 'employee' ? 'permanent' : $emp,
                    'years' => self::bulkStr($r, 'relevantYears'), 'dutch' => self::bulkStr($r, 'dutchEvidence'), 'french' => self::bulkStr($r, 'frenchEvidence'),
                    'skills' => self::bulkStr($r, 'skills'), 'notes' => self::bulkStr($r, 'notes'), 'notFound' => ($r['profileNotFound'] ?? false) === true,
                    'years_experience' => self::bulkYears($r),
                    'mustHaves' => $r['mustHaves'] ?? []];
                $msg = $this->verifyOne($id, $c['id'], $in);
                $results[] = ['row' => $i + 1, 'who' => $c['name'], 'ok' => true, 'message' => 'Saved – ' . $msg];
                $saved++;
            } catch (AppError $e) {
                $results[] = ['row' => $i + 1, 'who' => self::bulkWho($r), 'ok' => false, 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                $results[] = ['row' => $i + 1, 'who' => self::bulkWho($r), 'ok' => false, 'message' => 'Not saved: ' . mb_substr($e->getMessage(), 0, 200)];
            }
        }
        if ($saved) $this->publish($id);
        Audit::event('sourcing_verify_bulk', ['user' => $this->user, 'search' => $id, 'rows' => count($items), 'saved' => $saved]);
        return $this->researchQueue() + ['results' => $results, 'search' => $id, 'kind' => 'verify', 'message' => "Bulk verify: $saved of " . count($items) . ' saved'];
    }

    /**
     * Bulk add: several new LinkedIn people in one go (the Add candidate fields). Known and duplicate people are refused per row
     * with the reason; the others are added, then scored together (the same rules and Claude scoring as one Add).
     */
    public function addBulk(string $id, mixed $json): array
    {
        $items = self::bulkItems($json);
        if (($this->store->get($id)['source'] ?? '') === self::CHAT) return $this->addChatBulk($id, $items);
        $this->researchable($this->store->get($id));
        $results = [];
        $added = [];
        foreach ($items as $i => $r) {
            try {
                $r = self::bulkRow($r);
                $in = ['name' => self::bulkStr($r, 'name'), 'linkedin' => self::bulkStr($r, 'linkedinUrl'), 'company' => self::bulkStr($r, 'currentCompany'),
                    'title' => self::bulkStr($r, 'currentTitle'), 'location' => self::bulkStr($r, 'city'), 'years' => self::bulkStr($r, 'relevantYears'),
                    'years_experience' => self::bulkYears($r),
                    'dutch' => self::bulkStr($r, 'dutchEvidence'), 'french' => self::bulkStr($r, 'frenchEvidence'), 'employment' => self::bulkStr($r, 'employmentType'),
                    'skills' => self::bulkStr($r, 'skills'), 'notes' => self::bulkStr($r, 'notes')];
                [$name, $li] = $this->addOne($id, $in);
                $added[$i] = [$name, $li];
                $results[$i] = ['row' => $i + 1, 'who' => $name, 'ok' => true, 'message' => 'Saved'];
            } catch (AppError $e) {
                $results[$i] = ['row' => $i + 1, 'who' => self::bulkWho($r), 'ok' => false, 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                $results[$i] = ['row' => $i + 1, 'who' => self::bulkWho($r), 'ok' => false, 'message' => 'Not saved: ' . mb_substr($e->getMessage(), 0, 200)];
            }
        }
        if ($added) { // score them now: Claude scores 20 per step
            for ($n = 0; $n < 4 + 2 * (int) ceil(count($added) / 20); $n++) {
                if ($this->store->get($id)['status'] !== 'running') break;
                $this->step($id);
            }
            foreach ($added as $i => [$name, $li]) $results[$i]['message'] = 'Saved – ' . $this->addResult($id, $name, $li);
        }
        ksort($results);
        Audit::event('sourcing_add_bulk', ['user' => $this->user, 'search' => $id, 'rows' => count($items), 'saved' => count($added)]);
        return $this->researchQueue() + ['results' => array_values($results), 'search' => $id, 'kind' => 'add', 'message' => 'Bulk add: ' . count($added) . ' of ' . count($items) . ' saved'];
    }

    /** A field of a bulk row under any of its names (snake_case from the chat, camelCase from the older format). */
    private static function bulkAny(array $r, string ...$keys): string
    {
        foreach ($keys as $k) if (($v = self::bulkStr($r, $k)) !== '') return $v;
        return '';
    }

    /** Yes / No fields (true/false, "yes"/"no"); anything else as written. */
    private static function bulkYesNo(array $r, string ...$keys): string
    {
        foreach ($keys as $k) {
            if (!array_key_exists($k, $r) || $r[$k] === null) continue;
            $v = $r[$k];
            if (is_bool($v)) return $v ? 'Yes' : 'No';
            $t = strtolower(trim((string) (is_scalar($v) ? $v : '')));
            if (in_array($t, ['yes', 'true', '1', 'y', 'ja', 'oui'], true)) return 'Yes';
            if (in_array($t, ['no', 'false', '0', 'n', 'nee', 'non'], true)) return 'No';
            return mb_substr(trim((string) (is_scalar($v) ? $v : '')), 0, 40);
        }
        return '';
    }

    /** One row of the Claude chat's results as a candidate (validated). The chat's score is kept; phones and emails stay in the search file only. */
    public static function chatCandidate(array $r): array
    {
        $name = self::bulkAny($r, 'name');
        if ($name === '') $name = trim(self::bulkAny($r, 'first_name', 'firstName') . ' ' . self::bulkAny($r, 'last_name', 'lastName'));
        if ($name === '' || mb_strlen($name) > 120) throw new ValidationError('Give name, or first_name + last_name.');
        $li = self::bulkAny($r, 'linkedin_url', 'linkedinUrl', 'linkedin');
        if ($li !== '' && !SourcingRules::slug($li)) throw new ValidationError('linkedin_url must be a linkedin.com/in/… link.');
        $excluded = ($r['excluded'] ?? false) === true || in_array(strtolower(self::bulkStr($r, 'excluded')), ['yes', 'true'], true);
        $reason = self::bulkAny($r, 'reason', 'exclusion_reason');
        if ($excluded && $reason === '') throw new ValidationError('An excluded row needs a reason.');
        $score = $r['score'] ?? null;
        if (is_string($score)) $score = trim($score) === '' ? null : (is_numeric(trim($score)) ? trim($score) + 0 : 'bad');
        if ($score !== null && (!(is_int($score) || is_float($score)) || $score < 0 || $score > 100)) throw new ValidationError('score must be a number from 0 to 100.');
        if (!$excluded && $score === null) throw new ValidationError('score (0-100) is required, or "excluded": true with a reason.');
        $phone = self::bulkAny($r, 'phone');
        if ($phone !== '' && !preg_match('~^\+?[0-9 ()./-]{6,40}$~', $phone)) throw new ValidationError('phone must be a phone number (digits, +, spaces).');
        $pv = strtolower(self::bulkAny($r, 'phone_verified', 'phoneVerified'));
        if ($pv === '') $pv = $phone !== '' ? 'unverified' : 'none';
        if (!isset(self::PHONE_STATES[$pv])) throw new ValidationError('phone_verified must be Verified, Unverified or None.');
        $email = self::bulkAny($r, 'email');
        if ($email !== '' && (mb_strlen($email) > 200 || !filter_var($email, FILTER_VALIDATE_EMAIL))) throw new ValidationError('email is not a valid address.');
        $empRaw = mb_substr(self::bulkAny($r, 'employment_type', 'employmentType'), 0, 60);
        $e = strtolower($empRaw);
        $emp = preg_match('~freelan|self[- ]?employ|zelfstandig|ind[eé]pend|contractor|zzp~u', $e) ? 'freelance'
            : (preg_match('~interim~', $e) ? 'interim' : (preg_match('~perman|employ|cdi|vast|loondienst|salari~', $e) ? 'employee' : 'unclear'));
        $sk = $r['skills'] ?? null;
        $skills = [];
        if (is_array($sk) && $sk && !array_is_list($sk)) {
            foreach ($sk as $k => $v) $skills[] = trim((string) $k) . '=' . (is_bool($v) ? ($v ? 'Yes' : 'No') : (is_scalar($v) ? trim((string) $v) : ''));
        } elseif (is_array($sk)) {
            foreach ($sk as $v) if (is_scalar($v)) $skills[] = trim((string) $v);
        } elseif (is_string($sk)) {
            $skills = array_map('trim', preg_split('~[;\n]|,(?![^(]*\))~', $sk) ?: []);
        }
        $skills = array_slice(array_values(array_filter(array_map(fn ($x) => mb_substr($x, 0, 120), $skills), fn ($x) => $x !== '' && $x !== '=')), 0, 40);
        $bd = $r['score_breakdown'] ?? $r['scoreBreakdown'] ?? '';
        if (is_array($bd)) {
            $parts = [];
            foreach ($bd as $k => $v) $parts[] = (is_int($k) ? '' : $k . ': ') . (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
            $bd = implode('; ', $parts);
        }
        $notes = mb_substr(self::bulkAny($r, 'notes'), 0, 2000);
        $c = self::candidate(['source' => self::CHAT, 'name' => $name, 'linkedin' => $li, 'company' => self::bulkAny($r, 'current_company', 'currentCompany', 'company'),
            'title' => self::bulkAny($r, 'current_title', 'currentTitle', 'title'), 'location' => self::bulkAny($r, 'location', 'city'), 'emails' => $email !== '' ? [$email] : []]);
        $c['score'] = $score === null ? null : (int) round($score);
        $c['reason'] = mb_substr($notes, 0, 300);
        $c['skills'] = $skills;
        $c['employment'] = $emp;
        $c['employmentNote'] = mb_substr(self::bulkAny($r, 'freelance_evidence', 'freelanceEvidence', 'employment_evidence'), 0, 300);
        $c['years_experience'] = self::bulkYears($r);
        $c['years'] = self::bulkYears($r, 'relevant_years', 'relevantYears');
        $c['french'] = mb_substr(self::bulkAny($r, 'french'), 0, 120) ?: null;
        $c['english'] = mb_substr(self::bulkAny($r, 'english'), 0, 120) ?: null;
        $c['phone'] = $phone !== '' ? $phone : null;
        $c['email'] = $email !== '' ? $email : null;
        $c['ruled'] = true; // the chat applied the brief's rules; ours never re-judge or re-score them
        $c['li'] = null;
        $c['chat'] = ['phoneVerified' => self::PHONE_STATES[$pv], 'employmentType' => $empRaw, 'breakdown' => mb_substr(is_scalar($bd) ? trim((string) $bd) : '', 0, 1000),
            'inAtlas' => self::bulkYesNo($r, 'in_atlas', 'inAtlas'), 'cvOnFile' => self::bulkYesNo($r, 'cv_on_file', 'cvOnFile'), 'gaps' => mb_substr(self::bulkAny($r, 'gaps'), 0, 1000),
            'notes' => $notes, 'excluded' => $excluded ? mb_substr($reason, 0, 300) : null];
        $c['status'] = 'shortlist'; // placed by the ranking right after (a new person is never "moved up from Reserve")
        return $c;
    }

    /** Distance to the office for a chat result (never excludes: "location in range" is part of Ready for JP). */
    private static function placeChat(array $s, array &$c): void
    {
        $country = BePlaces::country((string) $c['location']);
        $place = BePlaces::find((string) $c['location']);
        $c['region'] = $place['region'] ?? BePlaces::region((string) $c['location']);
        $c['distanceKm'] = $place && $s['office'] ? (int) round(BePlaces::km($s['office'], $place)) : null;
        $c['abroad'] = $country !== null && $country !== 'Belgium';
        if (!$place && !$c['abroad']) $c['flags'][] = 'Location unverified';
    }

    /**
     * Bulk add for a Claude chat search: the chat's full results. Its score and breakdown are kept (no Claude re-scoring); ranked by
     * score, top N = shortlist, the rest = Reserve. Duplicates are refused per row; already-known people, people the brief says to
     * exclude and rows the chat marked "excluded" go to the Excluded tab with the reason.
     */
    private function addChatBulk(string $id, array $items): array
    {
        $s0 = $this->store->get($id);
        if (!in_array($s0['status'], ['claude', 'done'], true)) throw new AppError(409, 'NOT_CHAT', 'This search is not waiting for Claude.');
        if ($s0['project'] && empty($s0['known']['built'])) $this->refreshKnown($id);
        $results = [];
        $prepared = [];
        foreach ($items as $i => $r) {
            try {
                $prepared[$i] = self::chatCandidate(self::bulkRow($r));
                $prepared[$i]['addedBy'] = $this->user;
            } catch (AppError $e) {
                $results[$i] = ['row' => $i + 1, 'who' => self::bulkWho($r) ?: (is_array($r) ? trim(self::bulkAny($r, 'first_name') . ' ' . self::bulkAny($r, 'last_name')) : ''), 'ok' => false, 'message' => $e->getMessage()];
            }
        }
        $ids = [];
        if ($prepared) {
            $this->store->update($id, function ($s) use ($prepared, &$results, &$ids) {
                $named = function (array $list, array $c): ?array {
                    foreach ($list as $p) {
                        if (($p['linkedin'] !== '' && SourcingRules::slug($p['linkedin']) === SourcingRules::slug($c['linkedin'])) || SourcingRules::nameKey($p['name']) === SourcingRules::nameKey($c['name'])) return $p;
                    }
                    return null;
                };
                $added = $out = 0;
                $batch = []; // match key => row number in this save
                foreach ($prepared as $i => $c) {
                    $keys = array_merge(SourcingRules::keys($c), array_map(fn ($e) => 'em:' . $e, $c['emailKeys']));
                    $twin = null;
                    foreach ($keys as $k) if (isset($batch[$k])) { $twin = $batch[$k]; break; }
                    if ($twin !== null) {
                        $results[$i] = ['row' => $i + 1, 'who' => $c['name'], 'ok' => false, 'message' => "Duplicate of row $twin in this save"];
                        continue;
                    }
                    $dup = null;
                    foreach ($s['candidates'] as $x) {
                        if (array_intersect(SourcingRules::keys($x), SourcingRules::keys($c)) || array_intersect($x['emailKeys'] ?? [], $c['emailKeys'])) { $dup = $x; break; }
                    }
                    if ($dup) {
                        $results[$i] = ['row' => $i + 1, 'who' => $c['name'], 'ok' => false, 'message' => 'Already in this search (' . ($dup['why'] !== '' ? $dup['why'] : $dup['status']) . ')'];
                        continue;
                    }
                    self::placeChat($s, $c);
                    if ($c['chat']['excluded'] !== null) {
                        $c['status'] = 'excluded';
                        $c['why'] = 'Excluded by Claude: ' . $c['chat']['excluded'];
                    } elseif ($why = self::knownReason($s['known'], $c)) {
                        $c['status'] = 'excluded';
                        $c['why'] = $why;
                        $c['known'] = true;
                    } elseif ($p = $named($s['brief']['exclude'] ?? [], $c)) {
                        $c['status'] = 'excluded';
                        $c['why'] = 'Named in the brief: exclude' . ($p['note'] !== '' ? ' (' . $p['note'] . ')' : '');
                    } elseif ($named($s['brief']['include'] ?? [], $c)) {
                        $c['flags'][] = 'Named in the brief: include';
                    }
                    if ($c['status'] === 'excluded') $out++;
                    self::merge($s, [$c]);
                    foreach ($keys as $k) $batch[$k] = $i + 1;
                    $ids[$i] = $s['candidates'][count($s['candidates']) - 1]['id'];
                    $added++;
                }
                $this->rerank($s, 'Claude chat results');
                $s['ranked'] = true;
                if ($added) $this->log($s, "Claude chat results: $added people added by " . $this->user . ($out ? " ($out excluded)" : '') . ' · ' . self::progress($s)['text']);
                return $s;
            });
        }
        $after = $this->store->get($id);
        foreach ($ids as $i => $cid) {
            $c = $after['candidates'][$this->candidateIndex($after, $cid)];
            $sc = $c['score'] !== null ? " ({$c['score']}/100)" : '';
            $results[$i] = ['row' => $i + 1, 'who' => $c['name'], 'ok' => true, 'message' => 'Saved – ' . match ($c['status']) {
                'shortlist' => 'shortlisted' . $sc, 'reserve' => 'Reserve' . $sc, 'excluded' => 'excluded: ' . $c['why'], default => $c['status'] }];
        }
        ksort($results);
        if ($ids) $this->publish($id);
        Audit::event('sourcing_add_bulk', ['user' => $this->user, 'search' => $id, 'rows' => count($items), 'saved' => count($ids), 'kind' => 'claude chat']);
        return $this->researchQueue() + ['results' => array_values($results), 'search' => $id, 'kind' => 'add', 'message' => 'Bulk add: ' . count($ids) . ' of ' . count($items) . ' saved'];
    }

    /**
     * Part D: the live LinkedIn check of a shortlisted Atlas/Prospeo person. Old values go to the history, differences are flagged,
     * every rule runs again with the live values and Claude scores again; someone who now fails is replaced from Reserve.
     * "Profile not found" keeps the person, flagged "Not verified on LinkedIn".
     */
    public function verify(string $id, string $cid, array $in): array
    {
        $msg = $this->verifyOne($id, $cid, $in);
        $this->publish($id);
        return $this->view($id) + ['message' => $msg];
    }

    /** One LinkedIn check (the Verify form, or one row of Bulk verify), without rebuilding the Excel file. @return string the result */
    public function verifyOne(string $id, string $cid, array $in): string
    {
        $f = fn (string $k, int $len) => mb_substr(trim((string) (is_scalar($in[$k] ?? null) ? $in[$k] : '')), 0, $len);
        $notFound = ($in['notFound'] ?? false) === true || in_array($in['notFound'] ?? '', ['1', 'on', 'yes', 'true'], true);
        $li = $f('linkedin', 300);
        if ($li !== '' && !SourcingRules::slug($li)) throw new ValidationError('LinkedIn URL must be a linkedin.com/in/… link.');
        $emp = $f('employment', 20);
        if (!in_array($emp, ['', 'permanent', 'freelance', 'unclear'], true)) throw new ValidationError('Employment type: permanent, freelance or unclear.');
        $years = $f('years', 3);
        if ($years !== '' && (!ctype_digit($years) || (int) $years > 60)) throw new ValidationError('Relevant years must be a whole number (from the job dates).');
        if (!$notFound && $f('title', 200) === '' && $f('company', 150) === '') throw new ValidationError('Enter the current title and company (or tick "Profile not found").');
        // Bulk verify: the researcher's own reading of each must-have ("confirmed" / "not_on_profile") overrides the AI's
        $mhIn = $in['mustHaves'] ?? [];
        if (!is_array($mhIn)) throw new ValidationError('mustHaves must be an object: {"<must-have>": "confirmed" | "not_on_profile"}.');
        foreach ($mhIn as $k => $v) {
            if (!in_array($v, ['confirmed', 'not_on_profile'], true)) throw new ValidationError("Must-have \"$k\": use \"confirmed\" or \"not_on_profile\".");
        }
        $this->assertBudget();
        $now = gmdate('c', ($this->now)());
        $rescore = false;
        $this->store->update($id, function ($s) use ($cid, $f, $notFound, $li, $emp, $years, $now, $mhIn, $in, &$rescore) {
            $this->researchable($s);
            $i = $this->candidateIndex($s, $cid);
            $c = &$s['candidates'][$i];
            if (!in_array($c['status'], ['shortlist', 'reserve', 'approved'], true)) throw new AppError(409, 'NOT_SHORTLISTED', 'Only shortlisted (or reserve) people are verified.');
            if ($notFound) {
                $c['li'] = ['status' => 'notfound', 'at' => $now, 'by' => $this->user];
                $c['flags'][] = 'Not verified on LinkedIn';
                $c['flags'] = array_values(array_unique($c['flags']));
                $this->log($s, 'LinkedIn check: ' . $c['name'] . ' – profile not found (kept, flagged)');
                unset($c);
                $this->finishState($s);
                return $s;
            }
            $live = [];
            foreach ($mhIn as $k => $v) {
                $hit = null;
                foreach ($s['brief']['mustHaves'] as $m) if (Phrases::lower(trim($m['text'])) === Phrases::lower(trim((string) $k))) $hit = $m['text'];
                if ($hit === null) throw new ValidationError("Unknown must-have \"$k\" (this search's must-haves: " . implode(', ', array_column($s['brief']['mustHaves'], 'text')) . ').');
                $live[$hit] = $v;
            }
            $old = ['at' => $now, 'source' => $c['source'], 'title' => $c['title'], 'company' => $c['company'], 'location' => $c['location'], 'linkedin' => $c['linkedin'],
                'employment' => $c['employment'], 'years' => $c['years']];
            $new = ['title' => $f('title', 200), 'company' => $f('company', 150), 'location' => $f('location', 150), 'linkedin' => $li !== '' ? SourcingRules::linkedinUrl($li) : ''];
            $changes = [];
            if ($new['title'] !== '' && Phrases::lower($new['title']) !== Phrases::lower($c['title'])) $changes[] = 'Title changed: ' . ($c['title'] ?: '–') . ' → ' . $new['title'];
            if ($new['company'] !== '' && LeadSearch::companyKey($new['company']) !== LeadSearch::companyKey($c['company'])) $changes[] = 'Company changed: ' . ($c['company'] ?: '–') . ' → ' . $new['company'];
            if ($new['location'] !== '') {
                $a = BePlaces::find($c['location']);
                $b = BePlaces::find($new['location']);
                $moved = $a && $b ? BePlaces::km($a, $b) > 5 : BePlaces::norm($c['location']) !== BePlaces::norm($new['location']);
                if ($moved) $changes[] = 'Moved to ' . trim(explode(',', $new['location'])[0]);
            }
            if ($emp === 'freelance' && $c['employment'] !== 'freelance') $changes[] = 'Now freelance';
            if ($emp === 'permanent' && in_array($c['employment'], ['freelance', 'interim', 'own_company', 'founder'], true)) $changes[] = 'Now employed';
            if ($years !== '' && $c['years'] !== null && (int) $years !== $c['years']) $changes[] = 'Relevant years: ' . $c['years'] . ' → ' . (int) $years;
            if ($new['linkedin'] !== '' && SourcingRules::slug($new['linkedin']) !== SourcingRules::slug($c['linkedin'])) $changes[] = 'LinkedIn URL ' . ($c['linkedin'] === '' ? 'found' : 'updated');
            $c['history'][] = $old;
            $c['changes'] = $changes;
            $c['li'] = ['status' => 'verified', 'at' => $now, 'by' => $this->user];
            foreach ($new as $k => $v) if ($v !== '') $c[$k] = $v;
            if ($new['location'] !== '') $c['country'] = '';
            $block = ['LinkedIn check ' . substr($now, 0, 10) . ' (current: this overrides the older data below)',
                'Current: ' . $c['title'] . ($c['company'] !== '' ? ' at ' . $c['company'] : '') . ($f('start', 20) !== '' ? ' (since ' . $f('start', 20) . ')' : ''),
                'Location: ' . $c['location'], 'Employment: ' . ($emp ?: 'unclear'), 'Relevant years (from LinkedIn job dates): ' . $years,
                'Dutch evidence: ' . $f('dutch', 300), 'French evidence: ' . $f('french', 300), 'Skills: ' . $f('skills', 1000), 'Notes: ' . $f('notes', 2000)];
            foreach ($live as $k => $v) $block[] = ($v === 'confirmed' ? 'Must-have confirmed on LinkedIn: ' : 'Must-have not on the LinkedIn profile: ') . $k;
            $older = (string) preg_replace('~^Current:~m', 'Earlier record, current then:', (string) $c['profile']);
            $c['profile'] = mb_substr(implode("\n", array_filter($block, fn ($l) => !str_ends_with($l, ': '))) . "\n--- older data (Atlas / Prospeo) ---\n" . $older, 0, 6000);
            if (is_int($in['years_experience'] ?? null)) $c['years_experience'] = $in['years_experience'];
            $c['live'] = ['employment' => $emp === 'permanent' ? 'employee' : ($emp === 'freelance' ? 'freelance' : 'unclear'), 'years' => $years !== '' ? (int) $years : null,
                'start' => $f('start', 20), 'mustHaves' => $live];
            $name = $c['name'];
            $this->log($s, "LinkedIn check: $name – " . ($changes ? implode('; ', $changes) : 'no changes'));
            if ($c['status'] === 'approved') { // in Atlas already: recorded, not judged again
                unset($c);
                $this->finishState($s);
                return $s;
            }
            // every rule again with the live values; Claude scores again (below)
            $c['ruled'] = false;
            $c['score'] = null;
            unset($c['notScored']);
            $c['status'] = 'pending';
            $c['why'] = '';
            $c['headline'] = '';
            $c['employmentNote'] = '';
            $c['employment'] = 'unclear';
            unset($c);
            $this->applyRules($s);
            $rescore = true;
            return $s;
        });
        if ($rescore) $this->rescore($id, $cid);
        $c = null;
        foreach ($this->store->get($id)['candidates'] as $x) if ($x['id'] === $cid) $c = $x;
        Audit::event('sourcing_verify', ['user' => $this->user, 'search' => $id, 'candidate' => $cid, 'result' => $notFound ? 'not_found' : (string) ($c['status'] ?? '')]);
        $msg = $c['name'] . ': ' . ($notFound ? 'profile not found, kept and flagged "Not verified on LinkedIn"'
            : (in_array($c['status'], ['shortlist', 'reserve'], true) ? 'verified, still qualified (' . $c['score'] . '/100' . ($c['status'] === 'reserve' ? ', now in Reserve' : '') . ')'
            : ($c['status'] === 'approved' ? 'verified (already in Atlas)' : 'verified, now ' . ($c['status'] === 'held' ? 'held back' : 'excluded') . ': ' . $c['why'])));
        return $msg;
    }

    /** Claude scores one verified person again (the search's budget applies; over budget the last AI answer is applied to the live values). */
    private function rescore(string $id, string $cid): void
    {
        $s = $this->store->get($id);
        $c = $s['candidates'][$this->candidateIndex($s, $cid)];
        $x = null;
        $eur = 0.0;
        if (self::toScore($c)) {
            $brief = ['title' => $s['brief']['title'], 'company' => $s['brief']['company'], 'contract' => $s['contract'], 'seniority' => $s['brief']['seniority'],
                'mustHaves' => array_map(fn ($m, $i) => ['index' => $i, 'text' => $m['text'], 'check' => $m['check']], $s['brief']['mustHaves'], array_keys($s['brief']['mustHaves'])),
                'niceToHaves' => $s['brief']['niceToHaves'], 'languages' => $s['brief']['languages'], 'keywords' => $s['brief']['keywords']];
            $payload = (string) json_encode(['brief' => $brief, 'candidates' => [['ref' => $c['id'], 'profile' => $c['profile']]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($s['usage']['claudeEur'] + $this->estimate($payload) <= $s['limits']['maxClaudeEur']) {
                $r = $this->requireAi()->json('sourcing_score', self::SCORE_SYSTEM, '<data>' . $payload . '</data>', self::SCORE_SCHEMA, 8000, 'medium');
                $eur = (float) $r['eur'];
                foreach ($r['data']['results'] ?? [] as $y) if (is_array($y) && (string) ($y['ref'] ?? '') === $c['id']) $x = $y;
            } elseif (is_array($c['ai'])) {
                $x = $c['ai'];
            }
        }
        $this->store->update($id, function ($s) use ($cid, $x, $eur) {
            $i = $this->candidateIndex($s, $cid);
            $c = &$s['candidates'][$i];
            $s['usage']['claudeEur'] = round($s['usage']['claudeEur'] + $eur, 4);
            if ($eur > 0) $s['usage']['claudeCalls']++;
            $name = $c['name'];
            if (self::toScore($c)) {
                if ($x === null) $this->notScored($c, 'Not scored after the LinkedIn check (no AI answer): check this profile yourself');
                else $this->applyScore($s, $c, $x);
            }
            $st = $c['status'];
            $why = $c['why'];
            unset($c);
            if (!in_array($st, ['shortlist', 'reserve'], true)) $this->log($s, "LinkedIn check: $name now " . ($st === 'held' ? 'held back' : $st) . ": $why");
            $this->rerank($s, "after the LinkedIn check of $name");
            $this->finishState($s);
            return $s;
        });
    }

    /** The task (or JP) has no more LinkedIn people to find for this search; the run ends and another waiting search may start. */
    public function researchDone(string $id): array
    {
        if (($this->store->get($id)['source'] ?? '') === self::CHAT) {
            $this->store->update($id, function ($s) {
                $this->rerank($s);
                $s['status'] = 'done';
                $s['research'] = array_replace($s['research'], ['state' => 'done', 'exhausted' => true, 'doneAt' => gmdate('c', ($this->now)())]);
                $s['doneAt'] = gmdate('c', ($this->now)());
                $this->log($s, 'Claude research done (' . $this->user . '): ' . self::progress($s)['text']);
                return $s;
            });
            Audit::event('claude_research_done', ['user' => $this->user, 'search' => $id]);
            $this->publish($id);
            return $this->view($id);
        }
        $this->store->update($id, function ($s) {
            $s['research']['exhausted'] = true;
            if ($s['research']['state'] === 'running') $s['research']['state'] = 'waiting';
            $s['research']['reason'] = '';
            $this->log($s, 'LinkedIn discovery finished by ' . $this->user);
            $this->finishState($s);
            if ($s['status'] === 'linkedin') $s['research']['reason'] = 'discovery finished; ' . self::verification($s)['open'] . ' shortlisted people still to verify';
            return $s;
        });
        $this->endRun('research done');
        $this->publish($id);
        // a run finished: another waiting search during working hours starts the task once more (same checks, one POST)
        try {
            foreach ($this->store->all(($this->now)()) as $row) {
                if ($row['id'] === $id || !$row['research'] || $row['status'] !== 'linkedin') continue;
                $this->fireLinkedIn($row['id'], 'chain');
                break;
            }
        } catch (\Throwable $e) {
            Audit::event('linkedin_fire', ['search' => $id, 'result' => 'error', 'error' => mb_substr($e->getMessage(), 0, 120)]);
        }
        return $this->view($id);
    }

    // ------------------------------------------------------------------ the Excel file

    public function fileName(array $s): string
    {
        $clean = fn (string $x) => trim((string) preg_replace('~\s+~u', ' ', (string) preg_replace('/["*:<>?\/\\\\|#%{}~&\x00-\x1F]+/u', '-', $x)), ' .-');
        $name = $clean($s['brief']['company'] ?: 'Unknown company') . ' - ' . $clean($s['brief']['title'] ?: 'Job') . ' - ' . substr((string) $s['createdAt'], 0, 10);
        return mb_substr($name, 0, 150) . '.xlsx';
    }

    public const COLUMNS = ['Name', 'Current company', 'Title', 'Skills for this job', 'Years exp.', 'Years of experience (total)', 'Location', 'Distance to office (km)', 'Dutch', 'Employment type', 'Phone', 'LinkedIn',
        'Flags', 'LinkedIn status', 'Changes found', 'Score'];

    private static function row(array $c): array
    {
        return [$c['name'], $c['company'], $c['title'], implode(', ', $c['skills']), $c['years'] ?? 'Unverified', $c['yearsTotal'] ?? '', $c['location'], $c['distanceKm'] ?? '',
            $c['dutch'] ?? 'Unknown', $c['employment'], $c['status'] === 'approved' ? (string) ($c['phone'] ?? '') : '', $c['linkedin'],
            implode('; ', $c['flags']) . ($c['status'] === 'approved' ? ($c['flags'] ? '; ' : '') . 'In Atlas' : ''), $c['linkedinStatus'], implode('; ', $c['changes']),
            $c['score'] ?? 'Not scored'];
    }

    public const CHAT_COLUMNS = ['Score', 'Score breakdown', 'Name', 'Title', 'Company', 'Location', 'Distance to office (km)', 'Years of experience (total)', 'Relevant years',
        'Employment type', 'Employment evidence',
        'Phone', 'Phone verified', 'Email', 'French', 'English', 'Skills', 'In Atlas', 'CV on file', 'Gaps', 'LinkedIn', 'Notes', 'Not ready because'];

    private static function chatRow(array $c): array
    {
        return [$c['score'] ?? '', $c['breakdown'], $c['name'], $c['title'], $c['company'], $c['location'], $c['distanceKm'] ?? '', $c['yearsTotal'] ?? '', $c['years'] ?? '',
            $c['employmentType'], $c['employmentEvidence'],
            (string) ($c['phone'] ?? ''), $c['phoneVerified'], (string) ($c['email'] ?? ''), $c['french'] ?? '', $c['english'] ?? '', implode('; ', $c['skills']), $c['inAtlas'],
            $c['cvOnFile'], $c['gaps'], $c['linkedin'], $c['notes'], implode('; ', $c['notReady'])];
    }

    /** Excel of a Claude chat search: the chat's columns; the full brief in the Notes sheet. */
    private function chatExcel(array $s, array $v): array
    {
        $ready = $cands = $reserve = [self::CHAT_COLUMNS];
        $excl = [['Name', 'LinkedIn', 'Score', 'Reason']];
        foreach ($v['candidates'] as $c) {
            if ($c['ready']) $ready[] = self::chatRow($c);
            if (in_array($c['status'], ['shortlist', 'approved'], true)) $cands[] = self::chatRow($c);
            elseif ($c['status'] === 'reserve') $reserve[] = self::chatRow($c);
            else $excl[] = [$c['name'], $c['linkedin'], $c['score'] ?? '', $c['why'] !== '' ? $c['why'] : ucfirst($c['status'])];
        }
        $b = $s['brief'];
        $n = SourcingStore::counts($s);
        $notes = [['Item', 'Value'], ['Search', $b['title'] . ' · ' . $b['company']], ['Source', 'Claude chat "Candidates filtering and scoring"'], ['Status', self::chatLabel($s)],
            ['Created', substr($s['createdAt'], 0, 16) . ' UTC by ' . $s['createdBy']], ['Atlas job', $s['project'] ? $s['project']['name'] . ' (' . $s['project']['company'] . ')' : 'not linked'],
            ['Engagement', ucfirst($s['contract'])], ['Candidates needed', (string) $s['needed']], ['Location', trim($b['officeAddress'] . ' ' . $b['officeCity'])],
            ['Must-haves', implode("\n", array_map(fn ($m) => $m['text'], $b['mustHaves']))], ['Nice-to-haves', implode("\n", $b['niceToHaves'])],
            ['Scoring weights', implode("\n", array_map(fn ($w) => $w['criterion'] . ': ' . $w['weight'], $b['weights'] ?? []))],
            ['Named to include', implode("\n", array_map(fn ($p) => trim($p['name'] . ' ' . $p['linkedin'] . ' ' . $p['note']), $b['include'] ?? []))],
            ['Named to exclude', implode("\n", array_map(fn ($p) => trim($p['name'] . ' ' . $p['linkedin'] . ' ' . $p['note']), $b['exclude'] ?? []))],
            ['Ready for JP', count($ready) - 1 . ' (shortlisted, phone verified, employment type as the brief, mandatory French / English confirmed, within ' . $s['distanceKm'] . ' km)'],
            ['Shortlisted', (string) $n['shortlist']], ['Reserve', (string) $n['reserve']], ['Approved (in Atlas)', (string) $n['approved']], ['Excluded', (string) $n['excluded']],
            ['Rejected by JP', (string) $n['rejected']], ['Progress log', implode("\n", array_slice($s['progress']['log'], -40))]];
        foreach (mb_str_split($s['jobText'] !== '' ? $s['jobText'] : ' ', 30000) as $i => $part) $notes[] = [$i === 0 ? 'Brief (as pasted)' : 'Brief (continued)', $part];
        $bytes = XlsxWriter::build(['Ready for JP' => $ready, 'Candidates' => $cands, 'Reserve' => $reserve, 'Excluded' => $excl, 'Notes' => $notes]);
        return ['name' => $this->fileName($s), 'bytes' => $bytes];
    }

    /** @return array{name:string,bytes:string} */
    public function excel(string $id): array
    {
        $s = $this->store->get($id);
        $v = $this->fullView($id);
        if (($s['source'] ?? '') === self::CHAT) return $this->chatExcel($s, $v);
        $cands = [self::COLUMNS];
        $ready = [self::COLUMNS];
        $reserve = [self::COLUMNS];
        $excl = [['Name', 'LinkedIn', 'Reason']];
        foreach ($v['candidates'] as $c) {
            if ($c['ready']) $ready[] = self::row($c);
            if (in_array($c['status'], ['shortlist', 'approved'], true)) $cands[] = self::row($c);
            elseif ($c['status'] === 'reserve') $reserve[] = self::row($c);
            elseif ($c['status'] !== 'pending') $excl[] = [$c['name'], $c['linkedin'], $c['why'] !== '' ? $c['why'] : ucfirst($c['status'])];
        }
        $n = SourcingStore::counts($s);
        $b = $s['brief'];
        $p = self::progress($s);
        $ver = self::verification($s);
        $kn = count(array_filter($s['candidates'], fn ($c) => !empty($c['known'])));
        $notes = [['Item', 'Value'], ['Search', $b['title'] . ' · ' . $b['company']], ['Status', self::label($s)], ['Created', substr($s['createdAt'], 0, 16) . ' UTC by ' . $s['createdBy']],
            ['Job URL', $s['jobUrl']], ['Atlas job', $s['project'] ? $s['project']['name'] . ' (' . $s['project']['company'] . ')' : ''], ['Contract', ucfirst($s['contract'])],
            ['Candidates needed', (string) $s['needed']], ['Found', $p['text']], ['Minimum score', $s['minScore'] . '/100'],
            ['Office', trim($b['officeAddress'] . ' ' . $b['officeCity']) . ($s['office'] ? '' : ' (not found on the map: distance not checked)')],
            ['Office days', $b['officeDays']], ['Distance limit', $s['distanceKm'] . ' km (straight line)'], ['Seniority', $b['seniority']],
            ['Must-haves', implode("\n", array_map(fn ($m) => $m['text'] . ' [' . $m['check'] . ']' . ($m['allowUnverified'] ? ' (unverified allowed)' : ''), $b['mustHaves']))],
            ['Nice-to-haves', implode("\n", $b['niceToHaves'])], ['Languages', implode(', ', $b['languages'])],
            ['Searched (Prospeo titles)', implode(', ', $s['usage']['titles'] ?: $b['titles'])], ['Searched location', $s['usage']['location'] ?: 'Belgium'],
            ['Keywords', implode(', ', $b['keywords'])], ['Rules', implode("\n", self::rulesText($s))], ['Clients held back', implode(', ', $s['clients'])],
            ['Excluded as already known', "$kn (earlier searches {$s['known']['earlier']}, in Atlas job {$s['known']['atlas']})"],
            ['Ready for JP', count($ready) - 1 . ' (shortlisted, verified on LinkedIn, nothing left to check on LinkedIn)'],
            ['Profiles found', (string) $n['raw']], ['Shortlisted', (string) $n['shortlist']], ['Reserve', (string) $n['reserve']], ['Approved (in Atlas)', (string) $n['approved']],
            ['Excluded', (string) $n['excluded']], ['Held back', (string) $n['held']], ['Rejected by JP', (string) $n['rejected']],
            ['LinkedIn', $ver['text'] . ' · ' . $this->linkedinState($s)['text']],
            ['Prospeo search credits', $s['usage']['prospeoCredits'] . ' (limit ' . $s['limits']['maxProspeoCredits'] . ')'],
            ['Claude spend', '€' . number_format($s['usage']['claudeEur'], 3) . ' in ' . $s['usage']['claudeCalls'] . ' calls (limit €' . number_format($s['limits']['maxClaudeEur'], 2) . ')'],
            ['Progress log', implode("\n", array_slice($s['progress']['log'], -40))],
            ['Never invented', 'Anything not on a profile is "Unverified" or "confirm on call".']];
        $bytes = XlsxWriter::build(['Ready for JP' => $ready, 'Candidates' => $cands, 'Reserve' => $reserve, 'Excluded - held back' => $excl, 'Notes' => $notes]);
        return ['name' => $this->fileName($s), 'bytes' => $bytes];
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

/**
 * The LinkedIn task: a Claude Code routine (Claude in Chrome works the /sourcing/research page). Signal Desk only STARTS it:
 * POST /v1/claude_code/routines/{LINKEDIN_TASK_ID}/fire, once, never retried. The token stays in config.php (never logged or shown).
 */
final class LinkedInTask
{
    public const URL = 'https://api.anthropic.com/v1/claude_code/routines/%s/fire';
    public const VERSION = '2026-10-21';
    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body): array{status:int,headers:array,body:string} */
    public $transport = null;

    public function __construct(private array $config) {}

    public function configured(): bool
    {
        return ($this->config['LINKEDIN_TASK_ID'] ?? '') !== '' && ($this->config['LINKEDIN_TASK_TOKEN'] ?? '') !== '';
    }

    /** @return array{state:string,status:int,message:string,sessionUrl:?string} state running | waiting | not_started */
    public function fire(string $text): array
    {
        $url = sprintf(self::URL, rawurlencode((string) $this->config['LINKEDIN_TASK_ID']));
        $headers = ['Authorization: Bearer ' . $this->config['LINKEDIN_TASK_TOKEN'], 'anthropic-version: ' . self::VERSION, 'Content-Type: application/json'];
        try {
            $res = $this->send('POST', $url, $headers, (string) json_encode(['text' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable) {
            return ['state' => 'not_started', 'status' => 0, 'message' => 'LinkedIn task could not be reached (network): start it again later', 'sessionUrl' => null];
        }
        $st = (int) $res['status'];
        if ($st >= 200 && $st < 300) {
            $d = json_decode((string) $res['body'], true);
            return ['state' => 'running', 'status' => $st, 'message' => '', 'sessionUrl' => is_array($d) ? self::sessionUrl($d) : null];
        }
        return match (true) {
            in_array($st, [401, 403, 404], true) => ['state' => 'not_started', 'status' => $st, 'message' => 'LinkedIn task not connected, check the token', 'sessionUrl' => null],
            $st === 429 => ['state' => 'waiting', 'status' => $st, 'message' => 'Too many runs this hour, queued', 'sessionUrl' => null],
            $st === 400 => ['state' => 'not_started', 'status' => $st, 'message' => 'Task is paused', 'sessionUrl' => null],
            default => ['state' => 'not_started', 'status' => $st, 'message' => "LinkedIn task could not be started (HTTP $st)", 'sessionUrl' => null],
        };
    }

    /** The Claude session link in the answer (only an https link on claude.ai / claude.com is kept). */
    public static function sessionUrl(array $d): ?string
    {
        foreach (['session_url', 'sessionUrl', 'url', 'html_url'] as $k) {
            foreach ([$d, $d['session'] ?? [], $d['data'] ?? []] as $x) {
                $u = is_array($x) ? (string) ($x[$k] ?? '') : '';
                if (preg_match('~^https://([a-z0-9-]+\.)*claude\.(ai|com)/[^\s"<>]*$~i', $u)) return $u;
            }
        }
        return null;
    }

    private function send(string $method, string $url, array $headers, ?string $body): array
    {
        if ($this->transport) return ($this->transport)($method, $url, $headers, $body);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch);
        $status = $out === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status === 0) throw new \RuntimeException('unreachable');
        return ['status' => $status, 'headers' => [], 'body' => (string) $out];
    }
}

/** Per-user hourly limits for the costly sourcing actions (timestamps only, storage/sourcing-limits.json). */
final class SourcingLimiter
{
    public const LIMITS = ['brief' => 30, 'approve' => 60, 'research' => 120, 'verify' => 150, 'linkedin' => 10, 'bulk' => 60, 'delete' => 30, 'projects' => 60];
    private const WHAT = ['brief' => 'job ads read', 'approve' => 'approvals', 'research' => 'LinkedIn people added', 'verify' => 'LinkedIn checks', 'linkedin' => 'LinkedIn task starts', 'bulk' => 'bulk saves', 'delete' => 'searches deleted', 'projects' => 'Atlas job refreshes'];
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
