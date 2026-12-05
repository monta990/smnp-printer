<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$worker = file_get_contents($root . '/bin/glpi-auto-sync.php');
$integrations = file_get_contents($root . '/app/integrations.php');
$index = file_get_contents($root . '/public/index.php');
$checks = [
    'CLI-only worker is guarded against web execution' => str_contains($worker, "PHP_SAPI !== 'cli'"),
    'worker obtains a non-blocking exclusive lock' => str_contains($worker, 'LOCK_EX | LOCK_NB'),
    'worker selects active printers only' => str_contains($worker, 'WHERE enabled = 1'),
    'worker uses the shared registered-printer runner with the selected mode snapshot' => str_contains($worker, "app_sync_registered_printer(\$db, \$printer, 'scheduled', true, \$syncConfig)") && str_contains($worker, '$syncConfig = app_glpi_sync_config($db)'),
    'shared runner accepts one REST V1 configuration snapshot for bulk and scheduled execution' => str_contains($integrations, '$syncConfigOverride ?? app_glpi_sync_config($db)'),
        'shared configuration retains only the V1 endpoint' => str_contains($integrations, '\'legacy_api_base\' => $legacyApiBase') && !str_contains($integrations, '\'hl_api_base\' =>'),
    'shared configuration carries V1 credentials only' => str_contains($integrations, '\'legacy_user_token_enc\' => app_setting_get($db, \'glpi_legacy_user_token_enc\')') && !str_contains($integrations, '\'client_secret_enc\' => app_setting_get'),
    'manual sync endpoint uses the same registered-printer runner' => str_contains($index, 'app_sync_registered_printer($db, $printer, $syncTrigger)'),
    'worker records per-printer outcomes without clipping exception text' => str_contains($worker, 'app_sync_registered_printer($db, $printer, \'scheduled\', true, $syncConfig)') && !str_contains($worker, 'substr($e->getMessage(), 0, 500)'),
    'scheduled summary counts PrinterLog writes and omissions separately' => str_contains($worker, '$printerLogStats') && str_contains($worker, 'PrinterLog: %d nuevos'),
    'scheduled exceptions are included in failed PrinterLog outcome counts' => str_contains($worker, "\$printerLogStats['failed']++"),
    'worker honors configured interval' => str_contains($worker, "glpi_auto_sync_interval"),
    'settings expose enable toggle and interval' => str_contains($index, 'glpi_auto_sync_enabled') && str_contains($index, 'glpi_auto_sync_interval'),
    'new installations default to enabled at 60 minutes' => str_contains($index, "glpi_auto_sync_enabled', '1'") && str_contains($worker, "glpi_auto_sync_enabled', '1'"),
    'Windows installer registers one-minute trigger' => str_contains(file_get_contents($root . '/scripts/install-glpi-auto-sync-task.ps1'), '-Minutes 1'),
    'Windows task uses the SMNP Printer product name and removes the former task name' => str_contains(file_get_contents($root . '/scripts/install-glpi-auto-sync-task.ps1'), '$TaskName = \'SMNP Printer - GLPI Auto Sync\'') && str_contains(file_get_contents($root . '/scripts/install-glpi-auto-sync-task.ps1'), '$LegacyTaskName = \'Printer IP Manager - GLPI Auto Sync\''),
    'Task uninstaller recognizes both current and legacy display names' => str_contains(file_get_contents($root . '/scripts/uninstall-glpi-auto-sync-task.ps1'), "'SMNP Printer - GLPI Auto Sync'") && str_contains(file_get_contents($root . '/scripts/uninstall-glpi-auto-sync-task.ps1'), "'Printer IP Manager - GLPI Auto Sync'"),
    'task runs as SYSTEM' => str_contains(file_get_contents($root . '/scripts/install-glpi-auto-sync-task.ps1'), "-UserId 'SYSTEM'"),
    'Windows installer tolerates native stderr under Windows PowerShell 5.1' => str_contains(file_get_contents($root . '/scripts/install-glpi-auto-sync-task.ps1'), "\$ErrorActionPreference = 'Continue'") && str_contains(file_get_contents($root . '/scripts/install-glpi-auto-sync-task.ps1'), '$PhpExitCode = $LASTEXITCODE'),
    'Windows installer filters SNMP MIB path diagnostics from module names' => str_contains(file_get_contents($root . '/scripts/install-glpi-auto-sync-task.ps1'), "-notmatch '^MIB search path:'"),
    'automatic run history migration exists' => is_file($root . '/database/migrations/007_automatic_glpi_sync.php'),
];
foreach ($checks as $label => $passed) {
    echo ($passed ? 'PASS: ' : 'FAIL: ') . $label . PHP_EOL;
}
if (in_array(false, $checks, true)) {
    exit(1);
}
echo 'PASS: ' . count($checks) . ' automatic GLPI synchronization assertions.' . PHP_EOL;
