<?php
// Set the LinkedIn task keys in config.php:  LINKEDIN_TASK_ID (trig_…) and LINKEDIN_TASK_TOKEN (sk-ant-oat01-…).
// Run it on your own computer, next to your copy of config.php, then upload config.php over SFTP:
//   php bin/set-linkedin-task.php            (asks for both; the token is not echoed on macOS/Linux)
//   php bin/set-linkedin-task.php --clear    (removes both: Start search then never starts the task)
// Nothing is printed except "set" / "removed". The values are never logged.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function ask(string $q, bool $hidden = false): string
{
    fwrite(STDOUT, $q);
    if ($hidden && DIRECTORY_SEPARATOR === '/') system('stty -echo');
    $line = fgets(STDIN);
    if ($hidden && DIRECTORY_SEPARATOR === '/') {
        system('stty echo');
        fwrite(STDOUT, "\n");
    }
    return trim((string) $line);
}

/** Replace (or add) one 'KEY' => '...' line in the config.php source. */
function setKey(string $src, string $key, string $value): string
{
    $line = "    '$key' => " . var_export($value, true) . ',';
    $re = "~^[ \\t]*'" . preg_quote($key, '~') . "'[ \\t]*=>[ \\t]*'(?:[^'\\\\]|\\\\.)*'[ \\t]*,?[ \\t]*(?=\\r?$)~m";
    if (preg_match($re, $src)) return (string) preg_replace_callback($re, fn () => $line, $src); // every copy of the key (CRLF files too)
    $end = strrpos($src, '];');
    if ($end === false) throw new RuntimeException('config.php does not end with "];": add the keys by hand.');
    return substr($src, 0, $end) . $line . "\n" . substr($src, $end);
}

$file = dirname(__DIR__) . '/config.php';
foreach ($argv as $a) if (str_starts_with($a, '--config=')) $file = substr($a, 9);
if (!is_file($file)) {
    fwrite(STDERR, "config.php not found at $file (use --config=/path/to/config.php).\n");
    exit(1);
}
$clear = in_array('--clear', $argv, true);
if ($clear) {
    $id = $token = '';
} else {
    $id = ask('LinkedIn task id (trig_…): ');
    if (!preg_match('/^trig_[A-Za-z0-9]{6,80}$/', $id)) {
        fwrite(STDERR, "That does not look like a task id (trig_…).\n");
        exit(1);
    }
    if (DIRECTORY_SEPARATOR !== '/') fwrite(STDOUT, "(On Windows the token is visible while you type: make sure nobody is watching.)\n");
    $token = ask('Token (sk-ant-oat01-…): ', true);
    if (!preg_match('/^sk-ant-oat01-[A-Za-z0-9_-]{20,300}$/', $token)) {
        fwrite(STDERR, "That does not look like a token (sk-ant-oat01-…).\n");
        exit(1);
    }
}
$src = (string) file_get_contents($file);
$out = setKey(setKey($src, 'LINKEDIN_TASK_ID', $id), 'LINKEDIN_TASK_TOKEN', $token);
$tmp = $file . '.tmp';
file_put_contents($tmp, $out);
$check = (function (string $f) { return require $f; })($tmp);
if (!is_array($check) || ($check['LINKEDIN_TASK_ID'] ?? null) !== $id || ($check['LINKEDIN_TASK_TOKEN'] ?? null) !== $token) {
    @unlink($tmp);
    fwrite(STDERR, "Could not update config.php safely: add LINKEDIN_TASK_ID and LINKEDIN_TASK_TOKEN by hand.\n");
    exit(1);
}
@chmod($tmp, 0600);
rename($tmp, $file);
fwrite(STDOUT, $clear ? "LINKEDIN_TASK_ID and LINKEDIN_TASK_TOKEN removed from config.php.\n"
    : "LINKEDIN_TASK_ID: set\nLINKEDIN_TASK_TOKEN: set\nUpload config.php to the private folder; /health.php shows both as \"set\".\n");
