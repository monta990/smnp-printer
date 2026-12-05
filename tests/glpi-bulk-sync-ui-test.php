<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$index = file_get_contents($root . '/public/index.php');
$javascript = file_get_contents($root . '/public/assets/app.js');
$css = file_get_contents($root . '/public/assets/app.css');
$integrations = file_get_contents($root . '/app/integrations.php');
$checks = [
    'bulk button is rendered in the printer list' => str_contains($index, 'id="sync-all-glpi"') && str_contains($index, 'Sincronizar todo a GLPI') && str_contains($index, 'count($bulkSyncTargets)'),
    'bulk modal count uses all active registered printers, not the visible filter' => str_contains($index, '$diagnosticPrinters as $syncPrinter') && str_contains($index, '(int) ($syncPrinter[\'enabled\'] ?? 0) === 1'),
    'bulk target JSON is HTML-safe' => str_contains($index, 'JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT'),
    'bulk UI exposes accessible progress feedback' => str_contains($index, 'id="sync-all-glpi-status"') && str_contains($index, 'aria-live="polite"'),
    'bulk confirmation uses an in-app dialog element' => str_contains($index, 'id="bulk-sync-confirm-modal"') && str_contains($javascript, 'bulkConfirmModal.showModal()'),
    'bulk confirmation is not a browser-native confirm prompt' => !str_contains($javascript, 'window.confirm('),
    'bulk confirmation identifies the fixed REST API V1 integration' => str_contains($javascript, 'REST API V1 · User Token') && !str_contains($javascript, 'High-Level API V3'),
    'bulk action sends one server-side batch request and poll token' => str_contains($javascript, "body.set('action', 'sync_glpi_bulk')") && str_contains($javascript, "body.set('poll_token', runToken)") && !str_contains($javascript, 'expected_api_mode'),
    'bulk request does not POST a separate request per printer' => !str_contains($javascript, "body.set('action', 'sync_glpi')") && !str_contains($javascript, 'function syncNext(index)'),
    'server-side batch loads every active printer without list filters' => str_contains($integrations, "SELECT * FROM printers WHERE enabled = 1 ORDER BY id"),
    'server-side batch loops sequentially and continues after one printer throws' => str_contains($integrations, 'foreach ($printers as $index => $printer)') && str_contains($integrations, "app_sync_registered_printer(\$db, \$printer, 'bulk', true, \$syncConfig)"),
    'one shared lock is acquired around the complete server-side batch' => str_contains($integrations, 'function app_run_glpi_bulk_sync') && str_contains($integrations, 'app_glpi_sync_lock_acquire(600)') && str_contains($integrations, 'app_glpi_sync_lock_release($lock)'),
    'bulk request releases PHP session mutex and polls committed progress separately' => str_contains($index, "\$action === 'poll_glpi_bulk'") && str_contains($index, 'session_write_close()') && str_contains($javascript, "pollBody.set('action', 'poll_glpi_bulk')") && str_contains($javascript, 'window.setTimeout(pollBulkProgress, 650)'),
    'progress polling is independent of IIS/FastCGI response streaming' => str_contains($javascript, 'createPollToken()') && str_contains($javascript, 'serverRequestSettled') && !str_contains($javascript, 'response.body.getReader()') && !str_contains($index, 'application/x-ndjson'),
    'poll token is stored only as SHA-256 and indexed uniquely' => str_contains($integrations, "hash('sha256', \$pollToken)") && str_contains(file_get_contents($root . '/database/migrations/009_glpi_bulk_sync_poll_token.php'), 'CREATE UNIQUE INDEX') && str_contains(file_get_contents($root . '/database/migrations/009_glpi_bulk_sync_poll_token.php'), 'poll_token_hash'),
    'poll progress returns only results after the requested offset' => str_contains($integrations, 'function app_glpi_bulk_sync_progress') && str_contains($integrations, 'array_slice($results, $offset)') && str_contains($index, 'app_glpi_bulk_sync_progress($db, $pollToken, $after)'),
    'bulk history stores full per-printer JSON and final counts in SQLite' => str_contains($integrations, 'glpi_bulk_sync_runs') && str_contains($integrations, 'result_json = :result_json') && str_contains($integrations, 'printers_processed = :processed'),
    'bulk summary exposes verified daily PrinterLog outcomes per run' => str_contains($integrations, '$printerLogStats') && str_contains($integrations, 'PrinterLog: %d nuevos') && str_contains($integrations, "'printer_log' => \$printerLogStats"),
    'bulk results display full summary, checks and catalog reasons without slicing' => str_contains($javascript, 'bulk-sync-summary') && str_contains($javascript, 'check.message') && str_contains($javascript, 'item.reason') && !str_contains($javascript, 'detail.slice(0, 260)'),
    'bulk results expose expandable raw JSON and individual/global copy controls' => str_contains($javascript, 'Ver datos completos de esta impresora (JSON)') && str_contains($javascript, 'Copiar reporte completo') && str_contains($javascript, 'copyDiagnosticPayload(payload, button)') && str_contains($css, '.bulk-sync-entry > summary'),
    'single printer action is blocked while global synchronization is active' => str_contains($javascript, 'if (bulkSyncRunning) return;'),
    'bulk JavaScript contains no V3 selector or adapter references' => !str_contains($javascript, 'hl_v3') && !str_contains($javascript, 'High-Level API'),
];
foreach ($checks as $label => $passed) {
    echo ($passed ? 'PASS: ' : 'FAIL: ') . $label . PHP_EOL;
}
if (in_array(false, $checks, true)) {
    exit(1);
}
echo 'PASS: ' . count($checks) . " server-side global GLPI synchronization assertions.\n";
