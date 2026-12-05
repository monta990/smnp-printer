<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$bootstrap = file_get_contents($root . '/app/bootstrap.php');
$integrations = file_get_contents($root . '/app/integrations.php');
$worker = file_get_contents($root . '/bin/glpi-auto-sync.php');
$index = file_get_contents($root . '/public/index.php');
$bulkFunctionStart = strpos($integrations, 'function app_run_glpi_bulk_sync');
$singleFunctionStart = strpos($integrations, 'function app_sync_registered_printer');
$bulkFunction = $bulkFunctionStart !== false && $singleFunctionStart !== false
    ? substr($integrations, $bulkFunctionStart, $singleFunctionStart - $bulkFunctionStart)
    : '';

$checks = [
    'SQLite busy timeout is set before WAL mode inspection' => strpos($bootstrap, 'PRAGMA busy_timeout = 60000') < strpos($bootstrap, 'PRAGMA journal_mode'),
    'WAL mode is not reset on every request' => str_contains($bootstrap, "if (\$journalMode !== 'wal')") && str_contains($bootstrap, 'PRAGMA journal_mode = WAL'),
    'SQLite uses NORMAL synchronous mode after WAL setup' => str_contains($bootstrap, 'PRAGMA synchronous = NORMAL'),
    'all sync paths share a named file lock in storage' => str_contains($integrations, 'glpi-sync.lock') && str_contains($integrations, 'function app_glpi_sync_lock_acquire'),
    'single sync runner acquires the common lock unless it is already held' => str_contains($integrations, '$syncLockAlreadyHeld') && str_contains($integrations, 'app_glpi_sync_lock_acquire(180)'),
    'single sync runner releases its acquired lock in finally' => str_contains($integrations, 'app_glpi_sync_lock_release($lock)'),
    'automatic worker acquires the shared lock for the complete run' => str_contains($worker, '$syncLock = app_glpi_sync_lock_acquire(300)'),
    'automatic worker uses a stable selected API configuration snapshot' => str_contains($worker, "app_sync_registered_printer(\$db, \$printer, 'scheduled', true, \$syncConfig)") && str_contains($worker, '$syncConfig = app_glpi_sync_config($db)'),
    'manual sync request has an execution window for lock contention' => str_contains($index, "set_time_limit(\$action === 'sync_glpi' ? 420 : 60)"),
    'global batch acquires one shared lock around the complete operation' => str_contains($bulkFunction, 'app_glpi_sync_lock_acquire(600)') && str_contains($bulkFunction, 'app_glpi_sync_lock_release($lock)'),
    'global batch fixes REST V1 mode after lock acquisition' => str_contains($bulkFunction, '$syncConfig = app_glpi_sync_config($db)') && str_contains($bulkFunction, "\$apiMode = 'legacy_v1'") && !str_contains($bulkFunction, '$expectedApiMode'),
    'global batch never releases the common lock in its per-printer loop' => substr_count($bulkFunction, 'app_glpi_sync_lock_acquire') === 1 && str_contains($bulkFunction, "app_sync_registered_printer(\$db, \$printer, 'bulk', true, \$syncConfig)"),
];

foreach ($checks as $label => $passed) {
    echo ($passed ? 'PASS: ' : 'FAIL: ') . $label . PHP_EOL;
}
if (in_array(false, $checks, true)) {
    exit(1);
}
echo 'PASS: ' . count($checks) . " shared SQLite/synchronization lock assertions.\n";
require __DIR__ . '/glpi-sync-lock-process-test.php';
