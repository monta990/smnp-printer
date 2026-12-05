<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/integrations.php';

$storage = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
$lockPath = $storage . DIRECTORY_SEPARATOR . 'glpi-auto-sync.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false) {
    fwrite(STDERR, "No se pudo abrir el archivo de bloqueo.\n");
    exit(2);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "SKIPPED: ya existe una sincronización en ejecución.\n");
    fclose($lock);
    exit(0);
}


$syncLock = null;
try {
    $db = app_db();
    if (app_setting_get($db, 'glpi_auto_sync_enabled', '1') !== '1') {
        fwrite(STDOUT, "DISABLED: la sincronización automática está desactivada.\n");
        exit(0);
    }
    $interval = filter_var(app_setting_get($db, 'glpi_auto_sync_interval', '60'), FILTER_VALIDATE_INT);
    if ($interval === false || !in_array($interval, [15, 30, 60, 120, 240, 480, 1440], true)) {
        $interval = 60;
    }
    $now = time();
    $lastRun = (int) app_setting_get($db, 'glpi_auto_sync_last_epoch', '0');
    if ($lastRun > 0 && ($now - $lastRun) < ($interval * 60)) {
        fwrite(STDOUT, "NOT_DUE: próxima ejecución en " . max(0, ($interval * 60) - ($now - $lastRun)) . " segundos.\n");
        exit(0);
    }

    // Share the same process lock as manual and bulk operations. The task's own
    // lock prevents duplicate workers; this second lock prevents a scheduled run
    // from writing SQLite/catalog/history while a manual or bulk sync is active.
    $syncLock = app_glpi_sync_lock_acquire(300);

    // Snapshot the V1 endpoint and credentials once, after acquiring the
    // shared lock. Every printer in this scheduled run uses that same native
    // REST V1 configuration.
    $syncConfig = app_glpi_sync_config($db);

    // Claim the execution time before doing network work. The OS lock prevents
    // overlap; the persisted timestamp prevents a rapid repeat after task retries.
    app_setting_set($db, 'glpi_auto_sync_last_epoch', (string) $now);
    $started = gmdate('Y-m-d H:i:s');
    $insert = $db->prepare('INSERT INTO glpi_auto_sync_runs (started_at, success, summary) VALUES (:started, 0, :summary)');
    $insert->execute([':started' => $started, ':summary' => 'Ejecución iniciada.']);
    $runId = (int) $db->lastInsertId();

    $printers = $db->query('SELECT * FROM printers WHERE enabled = 1 ORDER BY id')->fetchAll();
    $ok = 0;
    $failed = 0;
    $printerLogStats = ['created' => 0, 'updated' => 0, 'no_metrics' => 0, 'blocked' => 0, 'failed' => 0, 'not_attempted' => 0];

    foreach ($printers as $printer) {
        $printerId = (int) $printer['id'];
        try {
            // Uses the exact same V1 configuration and sync pipeline as
            // manual and bulk execution.
            $result = app_sync_registered_printer($db, $printer, 'scheduled', true, $syncConfig);
            !empty($result['success']) ? $ok++ : $failed++;
            $logBucket = app_glpi_printer_log_run_bucket($result);
            $printerLogStats[$logBucket]++;
        } catch (Throwable $e) {
            $failed++;
            // Count an exception as a failed PrinterLog outcome too; otherwise
            // the scheduled summary would not account for every active printer.
            $printerLogStats['failed']++;
            app_record_glpi_sync($db, $printerId, [
                'success' => false,
                'title' => 'Error de sincronización automática',
                'summary' => $e->getMessage(),
                'serial' => null,
                'writes' => [],
                'checks' => [],
                'trigger' => 'scheduled',
            ]);
            error_log('[SMNP Printer auto-sync] Printer #' . $printerId . ': ' . $e->getMessage());
        }
    }

    $total = count($printers);
    $summary = sprintf(
        'Impresoras activas: %d; correctas: %d; con error: %d. PrinterLog: %d nuevos, %d actualizados, %d sin métricas, %d bloqueados y %d con error/no verificados.',
        $total,
        $ok,
        $failed,
        $printerLogStats['created'],
        $printerLogStats['updated'],
        $printerLogStats['no_metrics'],
        $printerLogStats['blocked'],
        $printerLogStats['failed'] + $printerLogStats['not_attempted']
    );
    $finish = $db->prepare('UPDATE glpi_auto_sync_runs SET finished_at = :finished, success = :success, printers_total = :total, printers_ok = :ok, printers_failed = :failed, summary = :summary WHERE id = :id');
    $finish->execute([
        ':finished' => gmdate('Y-m-d H:i:s'),
        ':success' => $failed === 0 ? 1 : 0,
        ':total' => $total,
        ':ok' => $ok,
        ':failed' => $failed,
        ':summary' => $summary,
        ':id' => $runId,
    ]);
    fwrite(STDOUT, $summary . "\n");
    exit($failed === 0 ? 0 : 1);
} catch (Throwable $e) {
    error_log('[SMNP Printer auto-sync] ' . $e->getMessage());
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} finally {
    app_glpi_sync_lock_release($syncLock);
    flock($lock, LOCK_UN);
    fclose($lock);
}
