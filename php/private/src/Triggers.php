<?php
// Business Development › Trigger signals: pre-hiring triggers (not job posts), researched weekly by a Claude task and pasted in
// as JSON ("Add sweep results"). The data lives on the master workbook's "Trigger signals" tab, A:S (Sheet::TRIGGER_HEADERS).
//
//   Import   one appended row per new trigger, Status "New". Dedupe: company + trigger type + source URL (never twice).
//            When the tab does not exist the app creates it and writes its header row: the only tab it ever creates, and the only
//            header row it ever writes (and only while row 1 is empty).
//   Review   Verify / Reject (reason -> Notes) write P:R / P:S of ONE identified row. JP edits N (decision maker LinkedIn) only.
//   Approve  a Verified trigger with a decision maker LinkedIn: "In lemlist" when Settings has a lemlist campaign for its trigger
//            type and LEMLIST_WRITES is on (the person is added to that campaign, once), else "Approved".
//
// Rows are found by row number + key and re-read right before every write ("The sheet changed, please refresh" otherwise).
// The Signals tab is never written; this tab is never cleared and rows are never deleted.
// Audit: user, action, row, key (a hash), status, counts. Never summaries, openers, names or links.
declare(strict_types=1);

namespace SignalDesk;

/** Per-user hourly limits for the Trigger signals writes (timestamps only). */
final class TriggerLimiter
{
    public const LIMITS = ['import' => 20, 'review' => 300, 'approve' => 60, 'settings' => 30];
    private const WHAT = ['import' => 'sweep imports', 'review' => 'reviews', 'approve' => 'approvals', 'settings' => 'settings saves'];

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
        JsonStore::update($this->file, [], function (array $d) use ($key, $now, $limit, &$over) {
            $list = array_values(array_filter($d[$key] ?? [], fn ($t) => (int) $t > $now - 3600));
            if (count($list) >= $limit) { $over = true; $d[$key] = $list; return $d; }
            $list[] = $now;
            $d[$key] = $list;
            foreach ($d as $k => $v) if (!$v || max($v) < $now - 3600) unset($d[$k]);
            return $d;
        });
        if ($over) throw new AppError(429, 'RATE_LIMIT', "Limit reached: at most $limit " . self::WHAT[$bucket] . ' per hour per user. Try again later.');
    }
}

final class TriggerSignals
{
    public const TYPES = ['New tech leader', 'Leader departure', 'Recruiter departure', 'Funding', 'Acquisition/M&A', 'Expansion/new office',
        'Product launch', 'Contract win', 'Regulatory (NIS2/DORA/other)', 'Hiring intent post', 'Team departures', 'Growth guidance'];
    public const STATUSES = ['New', 'Verified', 'Rejected', 'Approved', 'In lemlist'];
    public const RELEVANCE = ['High', 'Medium', 'Low'];
    public const CONFIDENCE = ['High', 'Low'];
    public const HOT_DAYS = 14;      // 🔥 Hot: the same company has a hiring signal (Signals tab) found in the last 14 days
    public const SOON_DAYS = 7;      // "Act by" shown red within 7 days or past
    public const MAX_IMPORT = 60;    // triggers per paste
    public const DEFAULT_LAG = 4;    // weeks, for "Act by" when the sweep gives neither Act by nor Lag

    // Column indexes (0-based) on the Trigger signals tab
    public const C_DATE = 0, C_COMPANY = 1, C_DOMAIN = 2, C_TYPE = 3, C_SUMMARY = 4, C_URL = 5, C_SRCDATE = 6, C_LAG = 7, C_ACTBY = 8,
        C_REL = 9, C_CONF = 10, C_DMNAME = 11, C_DMTITLE = 12, C_DMLI = 13, C_OPENER = 14, C_STATUS = 15, C_BY = 16, C_AT = 17, C_NOTES = 18;

    /** @var callable(): int */
    public $now;
    private string $cacheFile;

    public function __construct(
        private WorkbookBackend $wb,
        private string $storageDir,
        private array $config = [],
        private string $tz = 'Europe/Brussels',
        private int $cacheTtl = 0,
        private ?Service $signals = null,
        private ?LemlistClient $lemlist = null,
    ) {
        $this->now = fn () => time();
        $this->cacheFile = $storageDir . '/cache/trig-' . md5(Sheet::TRIGGERS) . '.json';
    }

    // ------------------------------------------------------------------ helpers

    private function today(): string
    {
        return (new \DateTimeImmutable('@' . ($this->now)()))->setTimezone(new \DateTimeZone($this->tz))->format('Y-m-d');
    }

    private static function addDays(string $iso, int $days): string
    {
        return (new \DateTimeImmutable($iso . ' 00:00:00', new \DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    /** Row identity: company + trigger type + source URL (hashed: the browser sends it back with the row number). */
    public static function key(string $company, string $type, string $url): string
    {
        $c = OutreachBusiness::companyKey($company);
        if ($c === '') $c = mb_strtolower(trim($company));
        return substr(sha1($c . '|' . mb_strtolower(trim($type)) . '|' . JobUrl::normalise($url)), 0, 16);
    }

    public static function domainKey(string $d): string
    {
        $d = strtolower(trim($d));
        $d = preg_replace('~^[a-z]+://~', '', $d) ?? $d;
        $d = preg_replace('~^www\.~', '', $d) ?? $d;
        return explode('/', $d)[0];
    }

    /** "acquisition / m&a", "Acquisition/M&A" and "ACQUISITION/M&A" are the same type. null = not on the fixed list. */
    public static function type(string $t): ?string
    {
        $n = fn (string $s) => preg_replace('~[^a-z0-9&]+~', '', strtolower($s));
        foreach (self::TYPES as $x) if ($n($x) === $n($t)) return $x;
        return null;
    }

    private static function cellText(mixed $v): string
    {
        return trim(Sheet::display($v));
    }

    /** Strings Excel would treat as a formula are stored as text (leading apostrophe, which Excel hides). Web text is never a formula. */
    private static function protectText(mixed $v): mixed
    {
        return (is_string($v) && preg_match('/^[=+\-@]/', $v)) ? "'" . $v : $v;
    }

    /** Now as an Excel serial with the time of day (Reviewed at), in the configured timezone. */
    private function nowSerial(): float
    {
        $d = (new \DateTimeImmutable('@' . ($this->now)()))->setTimezone(new \DateTimeZone($this->tz));
        return (float) ExcelDate::isoToSerial($d->format('Y-m-d')) + round(((int) $d->format('G') * 3600 + (int) $d->format('i') * 60) / 86400, 6);
    }

    /** "Reviewed at" for the card: serial -> "yyyy-mm-dd hh:mm", text as it is. */
    public static function stamp(mixed $v): string
    {
        if (is_int($v) || is_float($v)) {
            $iso = ExcelDate::serialToIso($v);
            if ($iso === null) return '';
            $min = (int) round(((float) $v - floor((float) $v)) * 1440);
            return $min > 0 ? sprintf('%s %02d:%02d', $iso, intdiv($min, 60) % 24, $min % 60) : $iso;
        }
        return self::cellText($v);
    }

    // ------------------------------------------------------------------ reads

    /** Rows of the tab (null = the tab does not exist yet). Cached ~60 s in Graph mode; writes clear it. */
    private function read(bool $fresh = false, ?string $sid = null): ?array
    {
        if (!$fresh && $this->cacheTtl > 0) {
            $c = JsonStore::read($this->cacheFile, null);
            if (is_array($c) && ($c['time'] ?? 0) > time() - $this->cacheTtl) return $c['missing'] ? null : $c['rows'];
        }
        $rows = $this->wb->hasSheet(Sheet::TRIGGERS) ? Sheet::toRows($this->wb->usedRange(Sheet::TRIGGERS, $sid), Sheet::TRIGGER_COLS) : null;
        if ($this->cacheTtl > 0) JsonStore::write($this->cacheFile, ['time' => time(), 'missing' => $rows === null, 'rows' => $rows ?? []]);
        return $rows;
    }

    private function invalidate(): void
    {
        @unlink($this->cacheFile);
    }

    private static function header(array $rows): array
    {
        foreach ($rows as $r) if ($r['row'] === 1) return $r['cells'];
        return [];
    }

    /** null when row 1 is exactly the 19 headers; else what is wrong (nothing is written then). */
    public static function headerProblem(array $rows): ?string
    {
        $h = self::header($rows);
        foreach (Sheet::TRIGGER_HEADERS as $i => $want) {
            $got = self::cellText($h[$i] ?? null);
            if ($got !== $want) {
                return 'The "' . Sheet::TRIGGERS . '" tab header does not match: ' . A1::indexToCol($i) . '1 is "' . $got . "\", expected \"$want\". Nothing was written. Fix the header row in Excel (the app never rewrites headers).";
            }
        }
        return null;
    }

    private static function isTabEmpty(array $rows): bool
    {
        foreach ($rows as $r) if (!Sheet::isRowBlank($r['cells'])) return false;
        return true;
    }

    /** Data rows: row 2 onwards with a company and a trigger type. */
    private static function dataRows(array $rows): array
    {
        return array_values(array_filter($rows, fn ($r) => $r['row'] >= 2 && self::cellText($r['cells'][self::C_COMPANY] ?? null) !== '' && self::cellText($r['cells'][self::C_TYPE] ?? null) !== ''));
    }

    private static function rowKey(array $cells): string
    {
        return self::key(self::cellText($cells[self::C_COMPANY] ?? null), self::cellText($cells[self::C_TYPE] ?? null), self::cellText($cells[self::C_URL] ?? null));
    }

    private static function status(mixed $v): string
    {
        $s = self::cellText($v);
        foreach (self::STATUSES as $x) if (strcasecmp($x, $s) === 0) return $x;
        return $s === '' ? 'New' : $s;
    }

    /** Settings: lemlist campaign id per trigger type. */
    public function settings(): array
    {
        $d = JsonStore::read($this->storageDir . '/trigger-settings.json', []);
        $out = [];
        foreach (is_array($d['campaigns'] ?? null) ? $d['campaigns'] : [] as $t => $id) if (in_array($t, self::TYPES, true) && is_string($id) && $id !== '') $out[$t] = $id;
        return ['campaigns' => $out];
    }

    /** @param array<string,mixed> $campaigns trigger type => campaign id ('' = none); $known: the campaign ids lemlist has */
    public function saveSettings(mixed $campaigns, array $known, string $user): array
    {
        if (!is_array($campaigns)) throw new ValidationError('campaigns must be an object: trigger type => campaign id');
        $out = [];
        foreach ($campaigns as $t => $id) {
            $type = is_string($t) ? self::type($t) : null;
            if ($type === null) throw new ValidationError('Unknown trigger type: ' . mb_substr((string) $t, 0, 60));
            if ($id === null || $id === '') continue;
            if (!is_string($id) || !preg_match('/^cam_[A-Za-z0-9]{3,60}$/', $id)) throw new ValidationError("The campaign for $type is not a lemlist campaign id.");
            if ($known && !in_array($id, $known, true)) throw new ValidationError("The campaign for $type is not in lemlist (or is no longer running). Reload the page.");
            $out[$type] = $id;
        }
        JsonStore::write($this->storageDir . '/trigger-settings.json', ['campaigns' => $out]);
        Audit::event('trigger_settings', ['user' => $user, 'types' => count($out)]);
        return ['campaigns' => $out];
    }

    public function writesOn(): bool
    {
        return strtolower((string) ($this->config['LEMLIST_WRITES'] ?? 'off')) === 'on';
    }

    /**
     * The page: one card per trigger (company + type + source URL shown once: the first row on the tab), newest first,
     * with 🔥 Hot when the company has a hiring signal found in the last 14 days, and the Act-by warning.
     */
    public function view(): array
    {
        $rows = $this->read();
        $today = $this->today();
        $warnings = [];
        $tab = 'ok';
        if ($rows === null) $tab = 'missing';
        elseif (self::isTabEmpty($rows)) $tab = 'empty';
        elseif ($p = self::headerProblem($rows)) $warnings[] = $p;
        $recent = ['companies' => [], 'domains' => []];
        if ($this->signals) {
            try {
                $recent = $this->signals->recentCompanies(self::addDays($today, -self::HOT_DAYS));
            } catch (\Throwable) {
                $warnings[] = 'The Signals tab could not be read, so the 🔥 Hot badges are not shown.';
            }
        }
        $items = [];
        $seen = [];
        $dupes = 0;
        foreach (self::dataRows($rows ?? []) as $r) {
            $c = $r['cells'];
            $k = self::rowKey($c);
            if (isset($seen[$k])) { $dupes++; continue; }
            $seen[$k] = true;
            $company = self::cellText($c[self::C_COMPANY]);
            $domain = self::domainKey(self::cellText($c[self::C_DOMAIN] ?? null));
            $hot = $recent['companies'][OutreachBusiness::companyKey($company)] ?? ($domain !== '' ? ($recent['domains'][$domain] ?? null) : null);
            $actBy = ExcelDate::cellToIso($c[self::C_ACTBY] ?? null);
            $li = self::cellText($c[self::C_DMLI] ?? null);
            $items[] = [
                'row' => $r['row'], 'key' => $k,
                'dateFound' => ExcelDate::cellToIso($c[self::C_DATE] ?? null) ?? self::cellText($c[self::C_DATE] ?? null),
                'company' => $company, 'domain' => self::cellText($c[self::C_DOMAIN] ?? null),
                'type' => self::type(self::cellText($c[self::C_TYPE])) ?? self::cellText($c[self::C_TYPE]),
                'summary' => self::cellText($c[self::C_SUMMARY] ?? null), 'sourceUrl' => self::cellText($c[self::C_URL] ?? null),
                'sourceDate' => ExcelDate::cellToIso($c[self::C_SRCDATE] ?? null) ?? self::cellText($c[self::C_SRCDATE] ?? null),
                'lag' => self::cellText($c[self::C_LAG] ?? null), 'actBy' => $actBy ?? self::cellText($c[self::C_ACTBY] ?? null),
                'actSoon' => $actBy !== null && $actBy <= self::addDays($today, self::SOON_DAYS), 'overdue' => $actBy !== null && $actBy < $today,
                'relevance' => self::cellText($c[self::C_REL] ?? null), 'confidence' => self::cellText($c[self::C_CONF] ?? null),
                'dmName' => self::cellText($c[self::C_DMNAME] ?? null), 'dmTitle' => self::cellText($c[self::C_DMTITLE] ?? null), 'dmLinkedin' => $li,
                'opener' => self::cellText($c[self::C_OPENER] ?? null), 'status' => self::status($c[self::C_STATUS] ?? null),
                'reviewedBy' => self::cellText($c[self::C_BY] ?? null), 'reviewedAt' => self::stamp($c[self::C_AT] ?? null),
                'notes' => self::cellText($c[self::C_NOTES] ?? null), 'hot' => $hot,
            ];
            $items[count($items) - 1]['stage'] = self::stage($items[count($items) - 1]['status'], $li);
        }
        usort($items, fn ($a, $b) => $a['dateFound'] === $b['dateFound'] ? $b['row'] <=> $a['row'] : strcmp((string) $b['dateFound'], (string) $a['dateFound']));
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($items as $i) if (isset($counts[$i['status']])) $counts[$i['status']]++;
        $stages = array_fill_keys(['new', 'waiting', 'ready', 'approved', 'rejected'], 0);
        foreach ($items as $i) $stages[$i['stage']]++;
        $settings = $this->settings();
        return ['tab' => $tab, 'warnings' => $warnings, 'items' => $items, 'counts' => $counts, 'stages' => $stages, 'duplicates' => $dupes, 'today' => $today,
            'types' => self::TYPES, 'statuses' => self::STATUSES, 'relevance' => self::RELEVANCE, 'settings' => $settings,
            'writesOn' => $this->writesOn(), 'lemlist' => $this->lemlist !== null, 'sweep' => $this->sweep($items)];
    }

    /**
     * Where a trigger shows: "Trigger signals" = new (and rejected behind "Show rejected"); "Verified triggers" = waiting
     * (Verified, no decision maker LinkedIn yet), ready (Verified with one) and approved (Approved / In lemlist).
     */
    public static function stage(string $status, string $dmLinkedin): string
    {
        return match ($status) {
            'Verified' => trim($dmLinkedin) === '' ? 'waiting' : 'ready',
            'Approved', 'In lemlist' => 'approved',
            'Rejected' => 'rejected',
            default => 'new',
        };
    }

    /** Sub-tab badges (cached read): New triggers, and Verified triggers still waiting for a decision maker. */
    public function badgeCounts(): array
    {
        $rows = $this->read() ?? [];
        $seen = [];
        $n = ['new' => 0, 'waiting' => 0];
        foreach (self::dataRows($rows) as $r) {
            $k = self::rowKey($r['cells']);
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $s = self::stage(self::status($r['cells'][self::C_STATUS] ?? null), self::cellText($r['cells'][self::C_DMLI] ?? null));
            if (isset($n[$s])) $n[$s]++;
        }
        return $n;
    }

    public function newCount(): int
    {
        return $this->badgeCounts()['new'];
    }

    /** Last sweep (Health page): the newest "Date found" on the tab and how many triggers carry it, plus the last import. */
    public function sweep(?array $items = null): array
    {
        $items ??= $this->view()['items'];
        $last = null;
        foreach ($items as $i) if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $i['dateFound']) && ($last === null || $i['dateFound'] > $last)) $last = $i['dateFound'];
        $found = $last === null ? 0 : count(array_filter($items, fn ($i) => $i['dateFound'] === $last));
        $imp = JsonStore::read($this->storageDir . '/trigger-sweeps.json', []);
        return ['lastDate' => $last, 'rowsFound' => $found, 'total' => count($items), 'lastImport' => is_array($imp['last'] ?? null) ? $imp['last'] : null];
    }

    // ------------------------------------------------------------------ import ("Add sweep results")

    private static function field(array $r, string ...$keys): mixed
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $r) && $r[$k] !== null && $r[$k] !== '') return $r[$k];
            $camel = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $k))));
            if (array_key_exists($camel, $r) && $r[$camel] !== null && $r[$camel] !== '') return $r[$camel];
        }
        return null;
    }

    private static function text(array $r, int $max, string ...$keys): string
    {
        $v = self::field($r, ...$keys);
        if ($v === null) return '';
        if (!is_scalar($v)) throw new ValidationError($keys[0] . ' must be text.');
        $v = trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', (string) $v) ?? '');
        if (mb_strlen($v) > $max) throw new ValidationError($keys[0] . " is too long (at most $max characters).");
        return $v;
    }

    private static function date(array $r, string $key): ?string
    {
        $v = self::field($r, $key);
        if ($v === null) return null;
        $iso = is_string($v) ? ExcelDate::cellToIso($v) : null;
        if ($iso === null) throw new ValidationError("$key must be a date (yyyy-mm-dd).");
        return $iso;
    }

    /** One pasted trigger -> the 19 cells of its row (dates as Excel serials) + its key. */
    public function parseRow(array $r): array
    {
        $company = self::text($r, 120, 'company');
        if ($company === '') throw new ValidationError('company is required.');
        $typeIn = self::text($r, 80, 'trigger_type', 'type');
        $type = self::type($typeIn);
        if ($type === null) throw new ValidationError('trigger_type must be one of: ' . implode(', ', self::TYPES) . '.');
        $summary = self::text($r, 500, 'summary');
        if ($summary === '') throw new ValidationError('summary is required (one line).');
        $url = self::text($r, 2000, 'source_url', 'url');
        $u = parse_url($url);
        if ($url === '' || !is_array($u) || !in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true) || empty($u['host']) || preg_match('/\s/', $url)) {
            throw new ValidationError('source_url must be a web link (https://…).');
        }
        $today = $this->today();
        $found = self::date($r, 'date_found') ?? $today;
        $src = self::date($r, 'source_date');
        if ($src !== null && $src > self::addDays($today, 1)) throw new ValidationError('source_date is in the future.');
        $lag = self::text($r, 20, 'lag_weeks', 'lag');
        if ($lag !== '' && !preg_match('/^(\d{1,2})(?:\s*[-–]\s*(\d{1,2}))?$/u', $lag, $lm)) throw new ValidationError('lag_weeks must be weeks like "4-12" or "6".');
        if ($lag !== '') $lag = isset($lm[2]) ? $lm[1] . '-' . $lm[2] : $lm[1];
        $actBy = self::date($r, 'act_by') ?? self::addDays($src ?? $found, 7 * ($lag !== '' ? (int) $lm[1] : self::DEFAULT_LAG));
        $rel = ucfirst(strtolower(self::text($r, 10, 'relevance')));
        if (!in_array($rel, self::RELEVANCE, true)) throw new ValidationError('relevance must be High, Medium or Low.');
        $conf = ucfirst(strtolower(self::text($r, 10, 'confidence')));
        if (!in_array($conf, self::CONFIDENCE, true)) throw new ValidationError('confidence must be High or Low.');
        $li = self::text($r, 300, 'dm_linkedin', 'decision_maker_linkedin');
        if ($li !== '') {
            $n = LinkedIn::normalise($li);
            if (!$n['ok'] || !str_contains($n['url'], '/in/')) throw new ValidationError('dm_linkedin must be a linkedin.com/in/… link.');
            $li = $n['url'];
        }
        $domain = self::domainKey(self::text($r, 200, 'domain'));
        if ($domain !== '' && !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) throw new ValidationError('domain must look like example.com.');
        $cells = [
            ExcelDate::isoToSerial($found), $company, $domain, $type, $summary, $url, $src !== null ? ExcelDate::isoToSerial($src) : '', $lag !== '' ? "'" . $lag : '',
            ExcelDate::isoToSerial($actBy), $rel, $conf, self::text($r, 120, 'dm_name', 'decision_maker_name'), self::text($r, 160, 'dm_title', 'decision_maker_title'),
            $li, self::text($r, 1500, 'opener'), 'New', '', '', self::text($r, 1000, 'notes'),
        ];
        foreach ($cells as $i => $v) if (!in_array($i, [self::C_DATE, self::C_SRCDATE, self::C_ACTBY, self::C_LAG], true)) $cells[$i] = self::protectText($v);
        return ['cells' => $cells, 'key' => self::key($company, $type, $url), 'company' => $company];
    }

    private const FORMATS = [self::C_DATE => 'yyyy-mm-dd', self::C_SRCDATE => 'yyyy-mm-dd', self::C_ACTBY => 'yyyy-mm-dd', self::C_AT => 'yyyy-mm-dd hh:mm'];

    /**
     * "Add sweep results": a JSON list of triggers. Valid new ones are appended (Status New), duplicates skipped, invalid ones
     * reported per item. Creates the tab with its header row when it does not exist.
     */
    public function import(string $json, array $user): array
    {
        $d = json_decode(trim($json), true);
        if (is_array($d) && !array_is_list($d)) $d = $d['triggers'] ?? $d['rows'] ?? null;
        if (!is_array($d) || !array_is_list($d) || !$d) throw new ValidationError('Paste a JSON list of triggers: [ {…}, {…} ].');
        if (count($d) > self::MAX_IMPORT) throw new ValidationError('At most ' . self::MAX_IMPORT . ' triggers per paste.');
        $results = [];
        $valid = [];
        foreach ($d as $i => $r) {
            try {
                if (!is_array($r) || array_is_list($r)) throw new ValidationError('Each trigger must be an object {…}.');
                $p = $this->parseRow($r);
                $results[$i] = ['index' => $i + 1, 'ok' => true, 'status' => 'added', 'company' => $p['company'], 'message' => ''];
                $valid[$i] = $p;
            } catch (ValidationError $e) {
                $results[$i] = ['index' => $i + 1, 'ok' => false, 'status' => 'error', 'company' => is_array($r) ? mb_substr((string) (is_scalar($r['company'] ?? null) ? $r['company'] : ''), 0, 120) : '', 'message' => $e->getMessage()];
            }
        }
        $created = false;
        if ($valid) {
            // (regular closures all the way down: an arrow function would capture $results / $created by value)
            JsonStore::locked($this->storageDir . '/write.lock', function () use (&$valid, &$results, &$created) { return $this->wb->withSession(function (string $sid) use (&$valid, &$results, &$created) {
                $rows = $this->read(true, $sid);
                if ($rows === null) {
                    $this->wb->addSheet(Sheet::TRIGGERS, $sid);
                    $created = true;
                    $rows = [];
                }
                if (self::isTabEmpty($rows)) {
                    $this->wb->writeHeader(Sheet::TRIGGERS, 'A1:S1', [Sheet::TRIGGER_HEADERS], $sid);
                    $rows = [['row' => 1, 'cells' => Sheet::TRIGGER_HEADERS]];
                } elseif ($p = self::headerProblem($rows)) {
                    throw new ConflictError($p, 'TRIGGER_HEADER_MISMATCH');
                }
                $have = [];
                foreach (self::dataRows($rows) as $r) $have[self::rowKey($r['cells'])] ??= $r['row'];
                $target = Sheet::lastValueRow($rows, Sheet::TRIGGER_COLS) + 1;
                $inPaste = [];
                foreach ($valid as $i => $p) {
                    if (isset($inPaste[$p['key']])) {
                        $results[$i] = ['status' => 'duplicate', 'ok' => true, 'message' => 'Same company, trigger type and source as item ' . $inPaste[$p['key']] . ' in this paste.'] + $results[$i];
                        continue;
                    }
                    if (isset($have[$p['key']])) {
                        $results[$i] = ['status' => 'duplicate', 'ok' => true, 'message' => 'Already on the tab (row ' . $have[$p['key']] . ').'] + $results[$i];
                        continue;
                    }
                    $current = $this->wb->range(Sheet::TRIGGERS, "A$target:S$target", $sid)[0] ?? [];
                    if (!Sheet::isRowBlank($current)) throw new ConflictError("Row $target of the Trigger signals tab is not empty. The triggers before it were added; nothing else was written. Tidy it in Excel and paste again (duplicates are skipped).");
                    $this->wb->patchValues(Sheet::TRIGGERS, "A$target:S$target", [$p['cells']], $sid);
                    $fmt = [];
                    for ($c = 0; $c < Sheet::TRIGGER_COLS; $c++) $fmt[] = self::FORMATS[$c] ?? 'General';
                    $this->wb->patchNumberFormat(Sheet::TRIGGERS, "A$target:S$target", [$fmt], $sid);
                    $results[$i]['row'] = $target;
                    $have[$p['key']] = $target;
                    $inPaste[$p['key']] = $i + 1;
                    $target++;
                }
                $this->invalidate();
            }); });
        }
        ksort($results);
        $results = array_values($results);
        $n = fn (string $s) => count(array_filter($results, fn ($r) => $r['status'] === $s));
        $sum = ['at' => gmdate('c', ($this->now)()), 'sent' => count($results), 'added' => $n('added'), 'duplicates' => $n('duplicate'), 'errors' => $n('error')];
        if ($n('added') + $n('duplicate') > 0) JsonStore::write($this->storageDir . '/trigger-sweeps.json', ['last' => $sum]);
        Audit::event('trigger_import', ['user' => $user['email'] ?? '', 'created_tab' => $created] + array_diff_key($sum, ['at' => 1]));
        $msg = "Sweep results: {$sum['added']} added" . ($sum['duplicates'] ? ", {$sum['duplicates']} already there" : '') . ($sum['errors'] ? ", {$sum['errors']} with errors" : '') . ($created ? ' (the Trigger signals tab was created)' : '');
        return ['message' => $msg, 'results' => $results, 'createdTab' => $created] + $sum;
    }

    // ------------------------------------------------------------------ review (one identified row)

    private static function requireRow(mixed $row): int
    {
        if (is_string($row) && ctype_digit($row)) $row = (int) $row;
        if (!is_int($row) || $row < 2 || $row > 1_000_000) throw new ValidationError('A row number is required.');
        return $row;
    }

    private static function requireKey(mixed $key): string
    {
        if (!is_string($key) || !preg_match('/^[a-f0-9]{16}$/', $key)) throw new ValidationError('A trigger key is required.');
        return $key;
    }

    /** Re-read the tab and return the row the browser showed, or refuse ("The sheet changed"). */
    private function identified(string $sid, int $row, string $key): array
    {
        $rows = $this->read(true, $sid) ?? throw new ConflictError('The Trigger signals tab no longer exists. Reload the page.', 'ROW_CHANGED');
        if ($p = self::headerProblem($rows)) throw new ConflictError($p, 'TRIGGER_HEADER_MISMATCH');
        foreach (self::dataRows($rows) as $r) if ($r['row'] === $row && self::rowKey($r['cells']) === $key) return $r['cells'];
        throw new ConflictError('The sheet changed, please refresh.', 'ROW_CHANGED');
    }

    /** Last check right before a write: B, D and F of the row still give the same key. */
    private function confirm(string $sid, int $row, string $key): void
    {
        $c = $this->wb->range(Sheet::TRIGGERS, "A$row:S$row", $sid)[0] ?? [];
        if (self::rowKey($c) !== $key) throw new ConflictError('The sheet changed, please refresh.', 'ROW_CHANGED');
    }

    private function locked(callable $fn): mixed
    {
        return JsonStore::locked($this->storageDir . '/write.lock', fn () => $this->wb->withSession($fn));
    }

    private function audit(array $user, string $action, int $row, string $key, string $status, array $extra = []): void
    {
        Audit::event('trigger_' . $action, ['user' => $user['email'] ?? '', 'row' => $row, 'key' => $key, 'status' => $status] + $extra);
    }

    /** Status, Reviewed by, Reviewed at (and Notes when given) of one row; read back. */
    private function setStatus(string $sid, int $row, string $key, string $status, array $user, ?string $notes = null): void
    {
        $this->confirm($sid, $row, $key);
        $vals = [$status, self::protectText((string) ($user['name'] ?? $user['email'] ?? '')), $this->nowSerial()];
        if ($notes !== null) $vals[] = self::protectText($notes);
        $this->wb->patchValues(Sheet::TRIGGERS, $notes !== null ? "P$row:S$row" : "P$row:R$row", [$vals], $sid);
        $this->wb->patchNumberFormat(Sheet::TRIGGERS, "R$row", [['yyyy-mm-dd hh:mm']], $sid);
        $this->invalidate();
        $back = $this->wb->range(Sheet::TRIGGERS, "A$row:S$row", $sid)[0] ?? [];
        if (self::rowKey($back) !== $key || self::status($back[self::C_STATUS] ?? null) !== $status) {
            throw new UpstreamError('Saved, but the read-back did not match. Please reload and check the row.');
        }
    }

    /**
     * Verify (New / Rejected -> Verified), Back to New (undo a verify: Verified -> New) or Reject with a reason
     * (New / Verified -> Rejected; the reason goes to Notes). Never once the decision maker is approved.
     */
    public function review(mixed $row, mixed $key, string $action, mixed $reason, array $user): array
    {
        $row = self::requireRow($row);
        $key = self::requireKey($key);
        if (!in_array($action, ['verify', 'unverify', 'reject'], true)) throw new ValidationError('action must be verify, unverify or reject');
        $reason = is_string($reason) ? trim($reason) : '';
        if ($action === 'reject' && $reason === '') throw new ValidationError('Give a reason for the reject.');
        if (mb_strlen($reason) > 300) throw new ValidationError('The reason is too long (at most 300 characters).');
        return $this->locked(function (string $sid) use ($row, $key, $action, $reason, $user) {
            $c = $this->identified($sid, $row, $key);
            $was = self::status($c[self::C_STATUS] ?? null);
            $to = ['verify' => 'Verified', 'unverify' => 'New', 'reject' => 'Rejected'][$action];
            if ($was === $to) return ['status' => 'already', 'row' => $row, 'trigger' => $to];
            if (in_array($was, ['Approved', 'In lemlist'], true)) throw new ConflictError("Already $was: change it in Excel if needed.", 'ALREADY_APPROVED');
            if ($action === 'unverify' && $was !== 'Verified') throw new ConflictError("Only a Verified trigger can go back to New (this one is $was).", 'NOT_VERIFIED');
            if ($action !== 'reject') {
                $this->setStatus($sid, $row, $key, $to, $user);
            } else {
                $notes = self::cellText($c[self::C_NOTES] ?? null);
                $line = 'Rejected (' . $this->today() . '): ' . $reason;
                $this->setStatus($sid, $row, $key, 'Rejected', $user, mb_substr($notes === '' ? $line : $notes . "\n" . $line, 0, 3000));
            }
            $this->audit($user, $action, $row, $key, 'ok', ['from' => $was]);
            return ['status' => 'saved', 'row' => $row, 'trigger' => $to];
        });
    }

    /**
     * Save the decision maker (L name, M title, N LinkedIn; '' clears a cell) of one row, like the hiring Verified tab.
     * Not on a rejected trigger, and not once the decision maker is approved.
     */
    public function saveDecisionMaker(mixed $row, mixed $key, mixed $name, mixed $title, mixed $link, array $user): array
    {
        $row = self::requireRow($row);
        $key = self::requireKey($key);
        $name = is_string($name) ? trim(preg_replace('/\s+/u', ' ', $name)) : '';
        $title = is_string($title) ? trim(preg_replace('/\s+/u', ' ', $title)) : '';
        if (mb_strlen($name) > 120 || mb_strlen($title) > 200) throw new ValidationError('The name or title is too long.');
        $link = is_string($link) ? trim($link) : '';
        if ($link !== '') {
            $n = LinkedIn::normalise($link);
            if (!$n['ok']) throw new ValidationError($n['error']);
            if (!str_contains($n['url'], '/in/')) throw new ValidationError('Use a linkedin.com/in/… profile link.');
            $link = $n['url'];
        }
        return $this->locked(function (string $sid) use ($row, $key, $name, $title, $link, $user) {
            $c = $this->identified($sid, $row, $key);
            $st = self::status($c[self::C_STATUS] ?? null);
            if (in_array($st, ['Approved', 'In lemlist'], true)) throw new ConflictError("This decision maker is already $st: change it in Excel if needed.", 'ALREADY_APPROVED');
            if ($st === 'Rejected') throw new ConflictError('This trigger is rejected: re-open it first.', 'ROW_CHANGED');
            $this->confirm($sid, $row, $key);
            $this->wb->patchValues(Sheet::TRIGGERS, "L$row:N$row", [[self::protectText($name), self::protectText($title), $link]], $sid);
            $this->invalidate();
            $back = $this->wb->range(Sheet::TRIGGERS, "A$row:S$row", $sid)[0] ?? [];
            if (self::rowKey($back) !== $key || self::cellText($back[self::C_DMLI] ?? null) !== $link
                || ltrim(self::cellText($back[self::C_DMNAME] ?? null), "'") !== ltrim($name, "'") || ltrim(self::cellText($back[self::C_DMTITLE] ?? null), "'") !== ltrim($title, "'")) {
                throw new UpstreamError('Saved, but the read-back did not match. Please reload and check the row.');
            }
            $this->audit($user, 'decision_maker', $row, $key, 'ok', ['linkedin' => $link !== '']);
            return ['row' => $row, 'link' => $link, 'stage' => self::stage($st, $link)];
        });
    }

    /**
     * Approve the decision maker of a Verified trigger. With a campaign set for its trigger type (Settings) and LEMLIST_WRITES on,
     * the person is added to that campaign (once: storage/trigger-pushes.json + lemlist's own dedupe) and the status becomes
     * "In lemlist"; otherwise "Approved" (and nothing is sent).
     */
    public function approve(mixed $row, mixed $key, array $user): array
    {
        $row = self::requireRow($row);
        $key = self::requireKey($key);
        return $this->locked(function (string $sid) use ($row, $key, $user) {
            $c = $this->identified($sid, $row, $key);
            $st = self::status($c[self::C_STATUS] ?? null);
            if (in_array($st, ['Approved', 'In lemlist'], true)) return ['status' => 'already', 'row' => $row, 'trigger' => $st];
            if ($st !== 'Verified') throw new ConflictError('Verify the trigger first.', 'NOT_VERIFIED');
            $li = LinkedIn::normalise(self::cellText($c[self::C_DMLI] ?? null));
            if (!$li['ok'] || !str_contains($li['url'], '/in/')) throw new ValidationError('Add the decision maker\'s LinkedIn (linkedin.com/in/…) before approving.');
            $type = self::type(self::cellText($c[self::C_TYPE] ?? null)) ?? '';
            $campaign = $this->settings()['campaigns'][$type] ?? null;
            $message = $campaign === null ? "No lemlist campaign is set for \"$type\" in Settings: marked Approved (nothing sent)." : '';
            $to = 'Approved';
            if ($campaign !== null && $this->lemlist === null) $message = 'lemlist is not configured: marked Approved (nothing sent).';
            elseif ($campaign !== null && !$this->writesOn()) $message = 'Preview mode (LEMLIST_WRITES is off): marked Approved, nothing was sent to lemlist.';
            elseif ($campaign !== null) {
                $this->confirm($sid, $row, $key);
                $pushKey = $campaign . '|' . LinkedIn::key($li['url']);
                $pushes = JsonStore::read($this->storageDir . '/trigger-pushes.json', []);
                if (!isset($pushes[$pushKey])) {
                    $name = preg_split('/\s+/', self::cellText($c[self::C_DMNAME] ?? null), 2) ?: [''];
                    $body = array_filter(['linkedinUrl' => preg_replace('~^https://(?:[a-z]{2}\.)?linkedin~', 'https://www.linkedin', rtrim($li['url'], '/')),
                        'firstName' => $name[0] ?? '', 'lastName' => $name[1] ?? '', 'companyName' => self::cellText($c[self::C_COMPANY] ?? null),
                        'companyDomain' => self::domainKey(self::cellText($c[self::C_DOMAIN] ?? null)), 'jobTitle' => self::cellText($c[self::C_DMTITLE] ?? null),
                        'icebreaker' => mb_substr(self::cellText($c[self::C_OPENER] ?? null), 0, 2000)], fn ($v) => $v !== '');
                    try {
                        $this->lemlist->write('POST', "/campaigns/$campaign/leads", $body, ['deduplicate' => 'true']);
                    } catch (ConflictError) {
                        // lemlist already has this lead: nothing new was sent
                    } catch (AppError $e) {
                        $this->audit($user, 'approve', $row, $key, 'error', ['campaign' => $campaign]);
                        throw new AppError($e->status, $e->errCode, 'Not approved: lemlist refused the lead (' . $e->getMessage() . '). Nothing was written.');
                    }
                    JsonStore::update($this->storageDir . '/trigger-pushes.json', [], function ($d) use ($pushKey) { $d[$pushKey] = gmdate('c', ($this->now)()); return $d; });
                }
                $to = 'In lemlist';
                $message = 'Added to the lemlist campaign set for "' . $type . '".';
            }
            $this->setStatus($sid, $row, $key, $to, $user);
            $this->audit($user, 'approve', $row, $key, 'ok', ['to' => $to, 'campaign' => $campaign]);
            return ['status' => 'saved', 'row' => $row, 'trigger' => $to, 'message' => $message];
        });
    }
}
