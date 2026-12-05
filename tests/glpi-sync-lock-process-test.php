<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/integrations.php';

$assertions = 0;
$check = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

if (!function_exists('proc_open')) {
    fwrite(STDOUT, "SKIP: proc_open is not available; cross-process flock could not be exercised.\n");
    exit(0);
}

$token = bin2hex(random_bytes(8));
$attemptPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pim-lock-attempt-' . $token;
$acquiredPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pim-lock-acquired-' . $token;
$parentLock = null;
$process = null;
$pipes = [];

try {
    // Hold the exact storage/glpi-sync.lock used by IIS and Task Scheduler.
    $parentLock = app_glpi_sync_lock_acquire(2);
    $command = [PHP_BINARY, __DIR__ . DIRECTORY_SEPARATOR . 'glpi-sync-lock-worker.php', $attemptPath, $acquiredPath];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    $check(is_resource($process), 'Could not start the independent PHP worker process.');
    fclose($pipes[0]);

    $deadline = microtime(true) + 3.0;
    while (!is_file($attemptPath) && microtime(true) < $deadline) {
        usleep(20000);
    }
    $check(is_file($attemptPath), 'The worker did not start its lock attempt.');
    usleep(350000);
    $check(!is_file($acquiredPath), 'A second PHP process acquired the shared GLPI lock while the first process still held it.');

    app_glpi_sync_lock_release($parentLock);
    $parentLock = null;

    $deadline = microtime(true) + 5.0;
    while (!is_file($acquiredPath) && microtime(true) < $deadline) {
        usleep(20000);
    }
    $check(is_file($acquiredPath), 'The waiting PHP process did not acquire the shared lock after it was released.');

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $process = null;
    $check($exitCode === 0, 'The lock worker exited with an error: ' . trim((string) $stderr . ' ' . (string) $stdout));

    fwrite(STDOUT, 'Cross-process GLPI lock test passed (' . $assertions . " assertions).\n");
} finally {
    app_glpi_sync_lock_release($parentLock);
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    foreach ([$attemptPath, $acquiredPath] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
