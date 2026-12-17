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
$alertMigration = require dirname(__DIR__) . '/database/migrations/010_glpi_consumable_alerts.php';
$alertMigration['up']($db);
$migration = require dirname(__DIR__) . '/database/migrations/012_glpi_printer_identity_cycles.php';
$migration['up']($db);
$assetBindingMigration = require dirname(__DIR__) . '/database/migrations/013_glpi_printer_identity_asset_binding.php';
$assetBindingMigration['up']($db);

$insert = $db->prepare('INSERT INTO glpi_sync_runs (printer_id, success, result_json, created_at) VALUES (11, 1, :json, :created)');
$oldResult = [
    'identity_type' => 'serial',
    'identity_value' => 'OLD-SERIAL',
    'serial' => 'OLD-SERIAL',
    'sync_at' => '2026-12-16T08:00:00-07:00',
    'printer_log' => ['date' => '2026-12-16', 'status' => 'updated_verified'],
];
$oldResultWithoutGlpiDate = [
    'identity_type' => 'serial',
    'identity_value' => 'OLD-SERIAL',
    'serial' => 'OLD-SERIAL',
    'sync_at' => '2026-12-15T18:00:00-08:00',
    'printer_log' => ['date' => null, 'status' => 'glpi_date_unavailable'],
];
$newResult = [
    'identity_type' => 'serial',
    'identity_value' => 'NEW-SERIAL',
    'serial' => 'NEW-SERIAL',
    'sync_at' => '2026-12-16T12:51:38-07:00',
    'printer_log' => ['date' => '2026-12-16', 'status' => 'updated_verified_with_reset_fields'],
];

// If the earlier build saved a local timestamp but not GLPI's calendar date,
// bootstrap must use the current authoritative GLPI date (Dec 16), not Dec 15.
$noDateDb = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$noDateDb->exec('PRAGMA foreign_keys = ON');
$noDateDb->exec('CREATE TABLE printers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
$noDateDb->exec("INSERT INTO printers (id, name) VALUES (11, 'Printer GLPI 11')");
$noDateDb->exec(<<<'SQL'
    CREATE TABLE glpi_sync_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        printer_id INTEGER NULL,
        success INTEGER NOT NULL,
        result_json TEXT NOT NULL,
        created_at TEXT NOT NULL
    )
SQL);
$alertMigration['up']($noDateDb);
$migration['up']($noDateDb);
$assetBindingMigration['up']($noDateDb);
$noDateInsert = $noDateDb->prepare('INSERT INTO glpi_sync_runs (printer_id, success, result_json, created_at) VALUES (11, 1, :json, :created)');
$noDateInsert->execute([':json' => json_encode($oldResultWithoutGlpiDate), ':created' => '2026-12-16 02:00:00']);
$noDateInsert->execute([':json' => json_encode($newResult), ':created' => '2026-12-16 16:00:00']);
$noDateBootstrap = app_glpi_prepare_printer_identity_cycle($noDateDb, 11, 'serial', 'NEW-SERIAL', '2026-12-16');
$assert(($noDateBootstrap['detected_date'] ?? '') === '2026-12-16' && ($noDateBootstrap['effective_date'] ?? '') === '2026-12-17'
    && ($noDateBootstrap['action'] ?? '') === 'defer', 'Bootstrap without a historical GLPI date must defer from the current verified GLPI date, never from sync_at/local time.');
$insert->execute([':json' => json_encode($oldResult), ':created' => '2026-12-16 15:00:00']);
$insert->execute([':json' => json_encode($newResult), ':created' => '2026-12-16 19:51:38']);

// A serial-to-MAC identity fallback with matching corroborating MAC is the same
// physical printer and must retain normal monotonic protection.
$fallbackDb = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$fallbackDb->exec('PRAGMA foreign_keys = ON');
$fallbackDb->exec('CREATE TABLE printers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
$fallbackDb->exec("INSERT INTO printers (id, name) VALUES (11, 'Printer GLPI 11')");
$fallbackDb->exec(<<<'SQL'
    CREATE TABLE glpi_sync_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        printer_id INTEGER NULL,
        success INTEGER NOT NULL,
        result_json TEXT NOT NULL,
        created_at TEXT NOT NULL
    )
SQL);
$alertMigration['up']($fallbackDb);
$migration['up']($fallbackDb);
$assetBindingMigration['up']($fallbackDb);
app_glpi_prepare_printer_identity_cycle($fallbackDb, 11, 'serial', 'SERIAL-11', '2026-12-16', 55, 'SERIAL-11', '00:11:22:33:44:55');
$fallback = app_glpi_prepare_printer_identity_cycle($fallbackDb, 11, 'uuid_mac', '00:11:22:33:44:55', '2026-12-16', 55, '', '00:11:22:33:44:55');
$assert(($fallback['action'] ?? '') === 'normal', 'A verified MAC fallback with the same corroborating MAC must not be treated as a physical replacement.');
$fallbackState = app_glpi_printer_identity_state($fallbackDb, 11);
$assert(($fallbackState['active_identity_type'] ?? '') === 'serial' && ($fallbackState['active_identity_value'] ?? '') === 'SERIAL-11', 'Serial-to-MAC fallback must preserve the active canonical identity and its asset binding.');
$assert(!app_glpi_printer_identity_equivalent(
    ['identity' => ['type' => 'serial', 'value' => 'SERIAL-A'], 'serial' => 'SERIAL-A', 'mac' => '00:11:22:33:44:55'],
    ['identity' => ['type' => 'serial', 'value' => 'SERIAL-B'], 'serial' => 'SERIAL-B', 'mac' => '00:11:22:33:44:55']
), 'A shared MAC must never override two different verified serial numbers.');
$assert(app_glpi_printer_identity_equivalent(
    ['identity' => ['type' => 'serial', 'value' => 'SERIAL-A'], 'serial' => 'SERIAL-A', 'mac' => '00:11:22:33:44:55'],
    ['identity' => ['type' => 'uuid_mac', 'value' => '00:11:22:33:44:55'], 'serial' => '', 'mac' => '00:11:22:33:44:55']
), 'A matching verified MAC may bridge a missing serial, but not conflicting serials.');

// A different MAC without corroborating serial evidence remains a replacement.
$replacement = app_glpi_prepare_printer_identity_cycle($fallbackDb, 11, 'uuid_mac', '00:11:22:33:44:66', '2026-12-16', 55, '', '00:11:22:33:44:66');
$assert(($replacement['action'] ?? '') === 'defer', 'A different verified physical MAC must still start a replacement cycle.');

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
$alertMigration['up']($db2);
$migration['up']($db2);
$assetBindingMigration['up']($db2);
$insertOld = $db2->prepare('INSERT INTO glpi_sync_runs (printer_id, success, result_json, created_at) VALUES (11, 1, :json, :created)');
$insertOld->execute([':json' => json_encode($oldResult), ':created' => '2026-12-16 15:00:00']);
// More than 100 successful rows from the current physical identity must not
// hide the immediately preceding identity during the upgrade bootstrap.
for ($i = 0; $i < 120; $i++) {
    $insertOld->execute([
        ':json' => json_encode($newResult),
        ':created' => sprintf('2026-12-17 %02d:%02d:00', intdiv($i, 60), $i % 60),
    ]);
}
$firstSeen = app_glpi_prepare_printer_identity_cycle($db2, 11, 'serial', 'NEW-SERIAL', '2026-12-16');
$assert(($firstSeen['action'] ?? '') === 'defer' && ($firstSeen['effective_date'] ?? '') === '2026-12-17', 'When the new serial is first seen after upgrade, old identity history beyond 100 successful polls must still detect and defer the transition.');

fwrite(STDOUT, "Printer identity-cycle tests passed: {$assertions} assertions.\\n");
