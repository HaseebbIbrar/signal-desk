<?php
// Candidate Sourcing: carries running searches on in the background (the search page does the same while it is open).
// For the 20i cron job ("Scheduled Tasks"), every 5 or 15 minutes:
//
//   php /home/sites/<your site>/<private folder>/bin/sourcing-run.php
//
// Each run lasts at most --max-seconds (default 240). Searches only: Prospeo search pages (no phone reveals), the Atlas pool
// and the Atlas job (read-only), the rules and Claude scoring. Nothing is written to Atlas and nobody is contacted.
// Output: ids and counts only (no names, no personal data). Exit code 0 = OK, 1 = error.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$privateDir = dirname(__DIR__);
require $privateDir . '/src/bootstrap.php';

use SignalDesk\Audit;
use SignalDesk\Config;
use SignalDesk\Sourcing;
use SignalDesk\SourcingStore;

$opts = getopt('', ['max-seconds::']);
$maxSeconds = max(10, min(3000, (int) ($opts['max-seconds'] ?? 240)));
$t0 = time();
try {
    $config = Config::load($privateDir);
    date_default_timezone_set($config['TIMEZONE']);
    Audit::$file = $config['STORAGE_DIR'] . '/audit.log';
    $config['PRIVATE_DIR'] = $privateDir;
    @set_time_limit($maxSeconds + 120);
    $ids = Sourcing::make($config, 'cron', $privateDir)->running();
    if (!$ids) {
        fwrite(STDOUT, "sourcing-run: no running search\n");
        exit(0);
    }
    $store = new SourcingStore($config['STORAGE_DIR'] . '/sourcing');
    foreach ($ids as $id) {
        // one search that cannot be read right now (another request is saving it) never stops the others: retried next run
        try {
            $s = Sourcing::make($config, (string) $store->get($id)['createdBy'], $privateDir);
            $steps = 0;
            do {
                $v = $s->step($id);
                $steps++;
            } while ($v['search']['status'] === 'running' && empty($v['busy']) && time() - $t0 < $maxSeconds);
            $n = $v['search']['counts'];
            fwrite(STDOUT, "sourcing-run: $id status={$v['search']['status']} phase={$v['search']['phase']} steps=$steps found={$n['raw']} shortlist={$n['shortlist']}\n");
        } catch (\SignalDesk\AppError $e) {
            fwrite(STDOUT, "sourcing-run: $id skipped this run ({$e->errCode}); retried on the next run\n");
        }
        if (time() - $t0 >= $maxSeconds) break;
    }
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'sourcing-run: ' . $e->getMessage() . "\n");
    exit(1);
}
