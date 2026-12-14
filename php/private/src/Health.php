<?php
// /health.php (login required): confirms config and storage are set up and NOT reachable over HTTP.
// Never shows secret values: only "set" / "missing".
declare(strict_types=1);

namespace SignalDesk;

final class Health
{
    /** @return array<int,array{0:string,1:string,2:string}> [check, status OK|WARN|FAIL, detail] */
    public static function checks(array $config, string $privateDir, string $layout, string $origin): array
    {
        return array_merge(self::baseChecks($config, $privateDir, $layout, $origin), self::atlasChecks($config, $privateDir), self::aiChecks($config), self::prospeoChecks($config), self::lemlistChecks($config), self::sourcingChecks($config), self::triggerChecks($config));
    }

    /** BD › Trigger signals: the last weekly sweep (newest "Date found" on the tab and how many triggers carry it) and the last import. */
    public static function triggerChecks(array $config, ?TriggerSignals $t = null): array
    {
        $name = 'Trigger signals: last sweep';
        try {
            $t ??= new TriggerSignals(Config::backend($config), (string) $config['STORAGE_DIR'], $config, (string) ($config['TIMEZONE'] ?? 'Europe/Brussels'));
            $s = $t->sweep();
        } catch (\Throwable) {
            return [[$name, 'WARN', 'could not read the "Trigger signals" tab']];
        }
        $imp = $s['lastImport'];
        $last = $imp ? '; last import ' . substr((string) $imp['at'], 0, 16) . ' UTC: ' . (int) $imp['added'] . ' added, ' . (int) $imp['duplicates'] . ' already there, ' . (int) $imp['errors'] . ' with errors' : '';
        if ($s['lastDate'] === null) return [[$name, 'WARN', 'no sweep yet: the tab is created by the first "Add sweep results"' . $last]];
        $age = (int) round((strtotime($s['lastDate'] . ' 12:00 UTC') - strtotime(gmdate('Y-m-d') . ' 12:00 UTC')) / -86400);
        return [[$name, $age > 8 ? 'WARN' : 'OK', $s['lastDate'] . ': ' . $s['rowsFound'] . ' trigger(s) found' . ($age > 8 ? " ($age days ago: the weekly sweep is late)" : '') . ', ' . $s['total'] . ' on the tab' . $last]];
    }

    /**
     * Candidate Sourcing switches and the LinkedIn task: only "set" / "missing", never the id or the token. The LinkedIn research
     * normally runs as the hourly "watch mode" task (no API trigger): with both keys unset the two rows are not shown at all.
     */
    public static function sourcingChecks(array $config): array
    {
        $set = fn (string $k) => ($config[$k] ?? '') !== '' ? 'set' : 'missing';
        $task = ($config['LINKEDIN_TASK_ID'] ?? '') !== '' && ($config['LINKEDIN_TASK_TOKEN'] ?? '') !== '';
        $any = ($config['LINKEDIN_TASK_ID'] ?? '') !== '' || ($config['LINKEDIN_TASK_TOKEN'] ?? '') !== '';
        $rows = [
            ['Sourcing: Approve → Atlas', 'OK', ($config['SOURCING_WRITES'] ?? 'off') === 'on' && Atlas::writesOn($config) ? 'on' : 'preview only (SOURCING_WRITES and ATLAS_WRITES must both be on)'],
            ['Sourcing: Excel to SharePoint', 'OK', ($config['SOURCING_SHAREPOINT'] ?? 'off') === 'on' ? 'on' : 'off (download only)'],
        ];
        if (!$any) return $rows; // watch mode: nothing to check
        $rows[] = ['LINKEDIN_TASK_ID', $task ? 'OK' : 'WARN', $set('LINKEDIN_TASK_ID')];
        $rows[] = ['LINKEDIN_TASK_TOKEN', $task ? 'OK' : 'WARN', $set('LINKEDIN_TASK_TOKEN') . ($task ? '' : ': Start search does not start the LinkedIn task (run bin/set-linkedin-task.php)')];
        return $rows;
    }

    /**
     * lemlist: key set and reachable, plan + calls API, webhook registered (not disabled) + last event, last sync, leads/tasks synced,
     * who may send. Never shows the key or the webhook secret.
     */
    public static function lemlistChecks(array $config, ?LemlistClient $client = null, ?LemlistStore $store = null, ?int $now = null): array
    {
        $now ??= time();
        $mode = Lemlist::mode($config);
        if ($mode === 'off') return [['lemlist (Dashboard, Calls & Inbox)', 'WARN', 'off: set LEMLIST_API_KEY in config.php to enable it']];
        $rows = [['lemlist (Dashboard, Calls & Inbox)', 'OK', $mode === 'mock' ? 'mock (fake data)' : 'live']];
        if ($mode === 'lemlist') $rows[] = ['LEMLIST_API_KEY', 'OK', 'set'];
        $rows[] = ['lemlist writes (Calls tab)', 'OK', ($config['LEMLIST_WRITES'] ?? 'off') === 'on' ? 'on: calls, tasks, replies and labels are sent to lemlist'
            : 'off: preview mode, nothing is sent (set LEMLIST_WRITES to on after testing)'];
        $rows[] = ['LEMLIST_WEBHOOK_SECRET', ($config['LEMLIST_WEBHOOK_SECRET'] ?? '') !== '' ? 'OK' : 'WARN', ($config['LEMLIST_WEBHOOK_SECRET'] ?? '') !== '' ? 'set' : 'missing: the webhook will refuse all events'];
        $dir = (string) ($config['STORAGE_DIR'] ?? '');
        try {
            $store ??= Lemlist::store($config);
            $dir = $store->dir;
            $rows[] = ['lemlist storage (SQLite)', 'OK', 'storage/lemlist.sqlite, journal ' . $store->one('PRAGMA main.journal_mode')];
        } catch (\Throwable $e) {
            $rows[] = ['lemlist storage (SQLite)', 'FAIL', LemlistDbStatus::reason($e) . '. Run bin/lemlist-sync.php --check-db'];
            $store = null;
        }
        if ($dir !== '') {
            if ($row = LemlistDbStatus::healthRow($dir, $now)) $rows[] = $row;
            $p = HookBuffer::pending($dir);
            if ($p['count']) {
                $late = $p['oldest'] && $p['oldest'] < $now - 3600;
                $rows[] = ['lemlist webhook events waiting', $late ? 'WARN' : 'OK', $p['count'] . ' buffered for the cron' . ($late ? ', the oldest since ' . gmdate('Y-m-d H:i', $p['oldest']) . ' UTC: is bin/lemlist-sync.php running?' : '')];
            }
        }
        $team = [];
        try {
            $client ??= Lemlist::client($config);
            $t = $client->get('/team', ['version' => 'v2']);
            $team = $t['users'] ?? [];
            $rows[] = ['lemlist API reachable', 'OK', 'team "' . ($t['name'] ?? '?') . '", ' . count($team) . ' user(s)'];
            try {
                $plan = (string) ($client->get('/user/channels')['plan'] ?? '');
            } catch (\Throwable) {
                $plan = '';
            }
            try {
                $client->get('/call-statuses');
                $rows[] = ['lemlist plan / calls API', 'OK', ($plan !== '' ? "plan $plan, " : '') . 'calls API available'];
            } catch (AppError $e) {
                $rows[] = ['lemlist plan / calls API', 'WARN', ($plan !== '' ? "plan $plan: " : '') . ($e->errCode === 'LEMLIST_PLAN' ? 'Calls API needs Email Pro+ (the call logger stays off; manual tasks and the inbox still work)' : $e->getMessage())];
            }
            $target = rtrim((string) ($config['APP_ORIGIN'] ?? ''), '/') . '/hooks/lemlist';
            $hook = null;
            foreach ($t['hooks'] ?? [] as $h) if (rtrim((string) ($h['targetUrl'] ?? ''), '/') === $target) $hook = $h;
            if (!$hook) $rows[] = ['lemlist webhook', 'WARN', "not registered for $target: run bin/lemlist-webhook.php --register"];
            elseif (!empty($hook['disabled'])) $rows[] = ['lemlist webhook', 'FAIL', 'registered but DISABLED by lemlist (' . ($hook['disabledReason'] ?? '?') . ', HTTP ' . ($hook['lastErrorStatus'] ?? '?') . '): delete and register it again'];
            else $rows[] = ['lemlist webhook', 'OK', "registered for $target"];
        } catch (\Throwable $e) {
            $rows[] = ['lemlist API reachable', 'FAIL', $e->getMessage()];
        }
        if ($store) {
            $last = (int) $store->live('last_event_at', 0);
            $rej = $store->live('hook_rejected', []) ?: [];
            if (!empty($rej['count']) && (int) ($rej['last']['at'] ?? 0) > $now - 86400) {
                $why = implode(', ', array_map(fn ($k, $v) => "$k: $v", array_keys($rej['reasons']), $rej['reasons']));
                $fix = isset($rej['reasons']['secret mismatch']) || isset($rej['reasons']['no secret field'])
                    ? ': the webhook in lemlist was made with another secret (or none). Run bin/lemlist-webhook.php --status, --delete=<id>, then --register'
                    : '';
                $rows[] = ['lemlist webhook deliveries refused', 'FAIL', $rej['count'] . ' in 24 h (' . $why . '), last ' . gmdate('Y-m-d H:i', (int) $rej['last']['at']) . ' UTC' . $fix];
            }
            $rows[] = ['lemlist last webhook event', $last && $now - $last <= 86400 ? 'OK' : 'WARN', $last ? gmdate('Y-m-d H:i', $last) . ' UTC' . ($now - $last > 86400 ? ': nothing in 24 h' : '') : 'none received yet'];
            $sync = (int) $store->meta('last_sync_at', 0);
            $rows[] = ['lemlist last sync', $sync && $now - $sync <= 3600 ? 'OK' : 'WARN', $sync ? gmdate('Y-m-d H:i', $sync) . ' UTC' . ($now - $sync > 3600 ? ': older than 1 h, check the cron job (bin/lemlist-sync.php)' : '') : 'never: run bin/lemlist-sync.php (cron)'];
            $rows[] = ['lemlist data synced', 'OK', $store->one('SELECT COUNT(*) FROM campaigns') . ' running campaign(s), ' . $store->one('SELECT COUNT(*) FROM leads') . ' leads ('
                . $store->one('SELECT COUNT(*) FROM leads WHERE signal_track IS NOT NULL') . ' linked to approved DMs), ' . $store->one("SELECT COUNT(*) FROM tasks WHERE status IN ('due','upcoming','paused')") . ' open tasks'];
        }
        $senders = [];
        foreach (array_filter(array_map('trim', explode(',', (string) ($config['LEMLIST_SENDER_ALLOWED'] ?? '')))) as $e) {
            $s = LemlistSender::for($config, $e, $team);
            if ($s) $senders[] = "$e → " . $s['name'];
        }
        $shared = (string) ($config['LEMLIST_SHARED_SENDER'] ?? '');
        $known = !$team || $shared === '' || in_array($shared, array_column($team, 'userId'), true);
        $rows[] = ['lemlist users mapped', $senders && $known ? 'OK' : 'WARN', $senders ? implode('; ', $senders) . '; everyone else: view only' . ($known ? '' : " (LEMLIST_SHARED_SENDER $shared is not in the lemlist team)") : 'nobody can send yet: set LEMLIST_SHARED_SENDER and LEMLIST_SENDER_ALLOWED'];
        return $rows;
    }

    /** "In the market" (Prospeo): mode, key set (never shown), reachable via the free account-information, credits left. */
    public static function prospeoChecks(array $config, ?ProspeoClient $client = null): array
    {
        $mode = Prospeo::mode($config);
        if ($mode === 'off') return [['Prospeo (In the market)', 'WARN', 'off: set PROSPEO_API_KEY in config.php to enable it']];
        $rows = [['Prospeo (In the market)', 'OK', $mode === 'mock' ? 'mock (fake people)' : 'live']];
        if ($mode === 'prospeo') $rows[] = ['PROSPEO_API_KEY', ($config['PROSPEO_API_KEY'] ?? '') !== '' ? 'OK' : 'FAIL', ($config['PROSPEO_API_KEY'] ?? '') !== '' ? 'set' : 'missing'];
        try {
            $client ??= Prospeo::client($config);
            $r = $client->call('GET', '/account-information')['response'] ?? [];
            $left = (int) ($r['remaining_credits'] ?? 0);
            $rows[] = ['Prospeo API reachable', 'OK', 'plan ' . ($r['current_plan'] ?? '?')];
            $rows[] = ['Prospeo credits left', $left < 1000 ? 'WARN' : 'OK', number_format($left) . ($left < 1000 ? ' (under 1,000: top up soon)' : '')];
        } catch (\Throwable $e) {
            $rows[] = ['Prospeo API reachable', 'FAIL', $e->getMessage()];
        }
        $l = Prospeo::ledger($config);
        $rows[] = ['Prospeo credits used today', $l->used() >= $l->cap() ? 'WARN' : 'OK', $l->used() . ' of ' . $l->cap() . ' (daily cap)'];
        return $rows;
    }

    /** JD matching (Anthropic): mode, key set (never shown), reachable (no tokens spent), this month's spend. */
    public static function aiChecks(array $config, ?Llm $llm = null): array
    {
        $mode = Llms::mode($config);
        if ($mode === 'off') return [['AI scoring', 'OK', 'off (rule-based)']];
        $rows = [['AI scoring', 'OK', $mode === 'mock' ? 'mock (fake AI)' : 'on (Anthropic)']];
        if ($mode === 'anthropic') $rows[] = ['ANTHROPIC_API_KEY', ($config['ANTHROPIC_API_KEY'] ?? '') !== '' ? 'OK' : 'FAIL', ($config['ANTHROPIC_API_KEY'] ?? '') !== '' ? 'set' : 'missing'];
        try {
            $llm ??= Llms::build($config);
            if ($llm) {
                [$st, $detail] = $llm->ping();
                $rows[] = ['Anthropic API reachable', $st, $detail];
            }
        } catch (\Throwable $e) {
            $rows[] = ['Anthropic API reachable', 'FAIL', $e->getMessage()];
        }
        $g = Llms::spendGuard($config);
        $spent = $g->spent();
        $rows[] = ['AI spend this month', $spent >= $g->limit() ? 'WARN' : 'OK', sprintf('€%.2f of €%.2f', $spent, $g->limit())];
        return $rows;
    }

    /** Candidate Desk (Atlas): mode, API key, list map, API reachable, lists visible. Never shows the key. */
    public static function atlasChecks(array $config, string $privateDir, ?CandidateSource $source = null): array
    {
        $mode = Atlas::mode($config);
        if ($mode === 'off') return [['Atlas (Candidate Desk)', 'WARN', 'off: set ATLAS_API_KEY in config.php to enable it']];
        $rows = [['Atlas (Candidate Desk)', 'OK', $mode === 'mock' ? 'mock (fake candidates)' : 'live']];
        if ($mode === 'atlas') $rows[] = ['ATLAS_API_KEY', ($config['ATLAS_API_KEY'] ?? '') !== '' ? 'OK' : 'FAIL', ($config['ATLAS_API_KEY'] ?? '') !== '' ? 'set' : 'missing'];
        $map = ListMap::load($config['STORAGE_DIR'], $privateDir . '/atlas-list-map.default.json');
        $rows[] = ['Atlas list map', $map['error'] ? 'FAIL' : 'OK', $map['error'] ?? (count($map['map']['families'] ?? []) . ' families (' . basename($map['file']) . ')')];
        try {
            $source ??= Atlas::source($config, $privateDir);
            if ($source) $rows = array_merge($rows, $source->health());
            $rows[] = ['Atlas writes (call panel)', 'OK', Atlas::writesOn($config)
                ? 'on: saving a call adds a person note and a call-back task in Atlas (nothing else). The key needs read-write scope; a read-only key is reported on the first save.'
                : 'off: Atlas stays read-only (set ATLAS_WRITES to on to send call notes and call-back tasks)'];
        } catch (\Throwable $e) {
            $rows[] = ['Atlas API reachable', 'FAIL', $e->getMessage()];
        }
        return $rows;
    }

    /** @return array<int,array{0:string,1:string,2:string}> */
    private static function baseChecks(array $config, string $privateDir, string $layout, string $origin): array
    {
        $out = [];
        $add = function (string $check, string $status, string $detail) use (&$out) { $out[] = [$check, $status, $detail]; };

        $add('PHP version', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'OK' : 'FAIL', PHP_VERSION . ' (needs 8.1+)');
        foreach (['curl', 'json', 'openssl', 'mbstring'] as $ext) {
            $need = $ext === 'mbstring' ? 'WARN' : 'FAIL';
            $add("PHP extension $ext", extension_loaded($ext) ? 'OK' : $need, extension_loaded($ext) ? 'loaded' : 'missing');
        }
        $add('APP_ENV / backend', 'OK', $config['APP_ENV'] . ' / ' . $config['WORKBOOK_BACKEND'] . (Config::label($config) ? ' (' . Config::label($config) . ')' : ''));
        $add('APP_ORIGIN', $config['APP_ORIGIN'] !== '' ? 'OK' : ($config['APP_ENV'] === 'production' ? 'FAIL' : 'WARN'), $config['APP_ORIGIN'] !== '' ? $config['APP_ORIGIN'] : 'not set');
        $add('HTTPS', App::isHttps() ? 'OK' : ($config['APP_ENV'] === 'production' ? 'FAIL' : 'WARN'), App::isHttps() ? 'this request is HTTPS' : 'this request is plain HTTP');
        foreach (['AZURE_TENANT_ID', 'AZURE_CLIENT_ID', 'AZURE_CLIENT_SECRET', 'GRAPH_DRIVE_ID', 'GRAPH_MASTER_ITEM_ID', 'GRAPH_DEV_ITEM_ID'] as $k) {
            $needed = $config['WORKBOOK_BACKEND'] === 'graph' && ($k !== 'GRAPH_DEV_ITEM_ID' || $config['APP_ENV'] === 'development');
            $add($k, $config[$k] !== '' ? 'OK' : ($needed ? 'FAIL' : 'OK'), $config[$k] !== '' ? 'set' : ($needed ? 'missing' : 'not needed'));
        }
        $add('AUTH_USERS', 'OK', count(Auth::parseUsers($config['AUTH_USERS'])) . ' user(s)');

        $storage = $config['STORAGE_DIR'];
        $probe = $storage . '/.write-test-' . bin2hex(random_bytes(4));
        $writable = @file_put_contents($probe, 'x') !== false;
        @unlink($probe);
        $add('storage/ writable', $writable ? 'OK' : 'FAIL', $writable ? 'yes' : 'cannot write to the storage folder');

        $docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
        $priv = realpath($privateDir) ?: $privateDir;
        $inside = $docRoot !== '' && str_starts_with(str_replace('\\', '/', $priv) . '/', rtrim(str_replace('\\', '/', $docRoot), '/') . '/');
        $add('Private folder location', 'OK', $inside
            ? 'layout B: inside the web root (protected by .htaccess "Require all denied")'
            : 'layout A: outside the web root (not reachable over HTTP by design)');

        // A folder outside THIS site's web root can still be inside ANOTHER site's (e.g. public_html/... of the main domain).
        $segments = explode('/', strtolower(str_replace('\\', '/', $priv)));
        $webish = array_intersect($segments, ['public_html', 'www', 'htdocs', 'html', 'httpdocs']);
        if (!$inside && $webish) {
            $add('Private folder placement', 'WARN', 'it is inside a "' . implode('/', $webish) . '" folder, which another domain may serve. Its own .htaccess denies access, but move it next to public_html, not inside it.');
        }
        if (!$inside) {
            $add('config.php over HTTP', 'OK', 'outside this site\'s web root');
            $add('storage/ over HTTP', 'OK', 'outside this site\'s web root');
            return $out;
        }
        if (!function_exists('curl_init')) {
            $add('HTTP reachability self-test', 'WARN', 'curl missing: open the URLs below in a browser yourself and confirm 403/404');
            return $out;
        }
        // Layout B: prove the private files are refused over HTTP.
        $rel = trim(substr(str_replace('\\', '/', $priv), strlen(rtrim(str_replace('\\', '/', $docRoot), '/'))), '/');
        $canary = 'canary-' . bin2hex(random_bytes(8));
        @file_put_contents($storage . '/health-canary.txt', $canary);
        $targets = [
            'config.php' => "/$rel/config.php",
            'config.example.php' => "/$rel/config.example.php",
            'storage/health-canary.txt' => "/$rel/storage/health-canary.txt",
            'storage/audit.log' => "/$rel/storage/audit.log",
            'storage/rejections.json' => "/$rel/storage/rejections.json",
            'src/Service.php' => "/$rel/src/Service.php",
        ];
        foreach ($targets as $label => $path) {
            [$status, $body] = (self::$fetcher ?? [self::class, 'fetch'])($origin . $path);
            [$result, $why] = self::classify($status, $body, $canary);
            $add("$label over HTTP", $result, "GET $path -> $why");
        }
        @unlink($storage . '/health-canary.txt');
        return $out;
    }

    /** Test hook: fn(string $url): array{0:int,1:string} [HTTP status (0 = no response), body]. */
    public static $fetcher = null;

    /**
     * Only a 403 or 404 proves a private file is blocked. A 200 (or any leaked content) is a FAIL.
     * No response, a timeout, or any other status can't prove anything: WARN, check manually.
     * @return array{0:string,1:string} [OK|WARN|FAIL, detail]
     */
    public static function classify(int $status, string $body, string $canary): array
    {
        if (str_contains($body, $canary) || str_contains($body, '<?php') || str_contains($body, 'AZURE_')) {
            return ['FAIL', ($status ?: 'no status') . ' and the file\'s contents came back (REACHABLE: check .htaccess)'];
        }
        if ($status === 200) return ['FAIL', '200 (REACHABLE: check .htaccess)'];
        if ($status === 403 || $status === 404) return ['OK', "$status (blocked)"];
        if ($status === 0) return ['WARN', 'no response or timeout: could not verify, check manually in a browser'];
        return ['WARN', "$status: could not verify, check manually in a browser (expected 403 or 404)"];
    }

    /** @return array{0:int,1:string} */
    private static function fetch(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false, CURLOPT_RANGE => '0-2047']);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, is_string($body) ? $body : ''];
    }

    public static function render(array $checks, string $layout): string
    {
        $fail = count(array_filter($checks, fn ($c) => $c[1] === 'FAIL'));
        $rows = '';
        foreach ($checks as [$check, $status, $detail]) {
            $cls = $status === 'OK' ? 'text-ok' : ($status === 'WARN' ? 'text-warn' : 'text-bad');
            $rows .= '<tr class="border-t border-line/60"><td class="py-1.5 pr-3">' . Views::e($check) . '</td><td class="py-1.5 pr-3 font-semibold ' . $cls . '">' . $status . '</td><td class="py-1.5 text-white/80">' . Views::e($detail) . '</td></tr>';
        }
        $warn = count(array_filter($checks, fn ($c) => $c[1] === 'WARN'));
        $summary = $fail ? "<p class=\"mb-3 text-bad\">$fail check(s) failed.</p>" : '<p class="mb-3 text-ok">All required checks passed.</p>';
        if ($warn) $summary .= "<p class=\"mb-3 text-warn\">$warn check(s) could not be verified (WARN): see the details and check them manually.</p>";
        return '<!doctype html><html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Health · Signal Desk</title>' . Views::styles() . '</head>'
            . '<body class="antialiased"><main class="mx-auto max-w-3xl px-4 py-6"><h1 class="mb-2 text-lg font-semibold">Signal Desk health</h1>' . $summary
            . '<table class="w-full text-left text-sm">' . $rows . '</table><p class="mt-4 text-sm"><a class="text-pink-soft underline" href="/bd/signals">Back to Signals</a> · <a class="text-pink-soft underline" href="/dashboard">Dashboard</a></p></main></body></html>';
    }
}
