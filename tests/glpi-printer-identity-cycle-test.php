<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/integrations.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: PDO_SQLite is required for printer identity-cycle tests.\\n");
    exit(0);
}

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE printers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
$db->exec("INSERT INTO printers (id, name) VALUES (11, 'Printer GLPI 11')");
$db->exec(<<<'SQL'
    CREATE TABLE glpi_sync_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        printer_id INTEGER NULL,
        success INTEGER NOT NULL,
        result_json TEXT NOT NULL,
        created_at TEXT NOT NULL
    )
SQL);
$migration = require dirname(__DIR__) . '/database/migrations/012_glpi_printer_identity_cycles.php';
$migration['up']($db);

$insert = $db->prepare('INSERT INTO glpi_sync_runs (printer_id, success, result_json, created_at) VALUES (11, 1, :json, :created)');
$oldResult = [
    'identity_type' => 'serial',
    'identity_value' => 'OLD-SERIAL',
    'serial' => 'OLD-SERIAL',
    'sync_at' => '2026-12-16T08:00:00-07:00',
    'printer_log' => ['date' => '2026-12-16', 'status' => 'updated_verified'],
];
$newResult = [
    'identity_type' => 'serial',
    'identity_value' => 'NEW-SERIAL',
    'serial' => 'NEW-SERIAL',
    'sync_at' => '2026-12-16T12:51:38-07:00',
    'printer_log' => ['date' => '2026-12-16', 'status' => 'updated_verified_with_reset_fields'],
];
$insert->execute([':json' => json_encode($oldResult), ':created' => '2026-12-16 15:00:00']);
$insert->execute([':json' => json_encode($newResult), ':created' => '2026-12-16 19:51:38']);

$detected = app_glpi_prepare_printer_identity_cycle($db, 11, 'serial', 'NEW-SERIAL', '2026-12-16');
$assert(($detected['action'] ?? '') === 'defer', 'The detection day must defer all new-device counters.');
$assert(($detected['effective_date'] ?? '') === '2026-12-17', 'The new counter cycle must start on the calendar day after detection.');
$state = $db->query('SELECT * FROM glpi_printer_identity_state WHERE printer_id = 11')->fetch();
$assert(($state['active_identity_value'] ?? '') === 'OLD-SERIAL' && ($state['pending_identity_value'] ?? '') === 'NEW-SERIAL', 'The old physical identity must remain active until the next-day reset is verified.');

$nextDay = app_glpi_prepare_printer_identity_cycle($db, 11, 'serial', 'NEW-SERIAL', '2026-12-17');
$assert(($nextDay['action'] ?? '') === 'reset', 'The new identity must be allowed to reset counters on the next GLPI day.');
app_glpi_commit_printer_identity_cycle($db, 11, 'serial', 'NEW-SERIAL');
$state = $db->query('SELECT * FROM glpi_printer_identity_state WHERE printer_id = 11')->fetch();
$assert(($state['active_identity_value'] ?? '') === 'NEW-SERIAL' && $state['pending_identity_value'] === null, 'After verified reset, the new serial becomes active and the pending state is cleared.');

$normal = app_glpi_prepare_printer_identity_cycle($db, 11, 'serial', 'NEW-SERIAL', '2026-12-18');
$assert(($normal['action'] ?? '') === 'normal', 'Future readings from the active device must return to normal monotonic protection.');

$db2 = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db2->exec('PRAGMA foreign_keys = ON');
$db2->exec('CREATE TABLE printers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
$db2->exec("INSERT INTO printers (id, name) VALUES (11, 'Printer GLPI 11')");
$db2->exec(<<<'SQL'
    CREATE TABLE glpi_sync_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        printer_id INTEGER NULL,
        success INTEGER NOT NULL,
        result_json TEXT NOT NULL,
        created_at TEXT NOT NULL
    )
SQL);
$migration['up']($db2);
$insertOld = $db2->prepare('INSERT INTO glpi_sync_runs (printer_id, success, result_json, created_at) VALUES (11, 1, :json, :created)');
$insertOld->execute([':json' => json_encode($oldResult), ':created' => '2026-12-16 15:00:00']);
$firstSeen = app_glpi_prepare_printer_identity_cycle($db2, 11, 'serial', 'NEW-SERIAL', '2026-12-16');
$assert(($firstSeen['action'] ?? '') === 'defer' && ($firstSeen['effective_date'] ?? '') === '2026-12-17', 'When the new serial is first seen after upgrade, old successful history must still detect and defer the transition.');

fwrite(STDOUT, "Printer identity-cycle tests passed: {$assertions} assertions.\\n");
