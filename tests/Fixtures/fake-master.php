<?php

// Minimal stand-in for a `pam start` master: records every SIGHUP it receives
// and, when given an entry script, runs a worker-like child whose command line
// mirrors PAM's (`... __zygote <canonical entry script>`).
declare(strict_types=1);

$marker = $argv[1] ?? '';
$entry = $argv[2] ?? '';
$child = null;
if ($entry !== '') {
    $child = proc_open(
        [PHP_BINARY, __DIR__.'/fake-worker.php', '__zygote', $entry],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
}
pcntl_async_signals(true);
pcntl_signal(SIGHUP, static function () use ($marker): void {
    file_put_contents($marker, "reload\n", FILE_APPEND | LOCK_EX);
});
pcntl_signal(SIGTERM, static function () use (&$child): void {
    if (is_resource($child)) {
        proc_terminate($child);
        proc_close($child);
    }
    exit(0);
});
$deadline = microtime(true) + 60;
while (microtime(true) < $deadline) {
    usleep(20_000);
}
