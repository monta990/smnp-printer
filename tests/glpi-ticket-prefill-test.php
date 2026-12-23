<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/integrations.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "ERROR: PDO_SQLite is required for GLPI ticket prefill tests.\n");
    exit(2);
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
$db->exec(<<<'SQL'
    CREATE TABLE snmp_profiles (
        id INTEGER PRIMARY KEY,
        name TEXT NOT NULL,
        version TEXT NOT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE TABLE printers (
        id INTEGER PRIMARY KEY,
        name TEXT NOT NULL,
        snmp_profile_id INTEGER NULL
    );
    INSERT INTO snmp_profiles (id, name, version, created_at, updated_at)
        VALUES (7, 'Office printers', '2c', '2026-01-01', '2026-01-01');
    INSERT INTO printers (id, name, snmp_profile_id)
        VALUES (11, 'Printer One', 7);
SQL);

$migrationPath = dirname(__DIR__) . '/database/migrations/015_snmp_ticket_category.php';
$migration = require $migrationPath;
$assert(is_array($migration)
    && ($migration['id'] ?? '') === '015'
    && is_callable($migration['up'] ?? null)
    && preg_match('/^015_/', basename($migrationPath)) === 1,
    'The ticket-category migration must be valid and match its filename.');
($migration['up'])($db);
($migration['up'])($db);

$columns = array_column($db->query('PRAGMA table_info(snmp_profiles)')->fetchAll(PDO::FETCH_ASSOC), 'name');
$assert(in_array('itilcategories_id', $columns, true), 'The migration must add the profile ITIL category ID.');
$assert((int) $db->query('SELECT itilcategories_id FROM snmp_profiles WHERE id = 7')->fetchColumn() === 0,
    'Existing profiles must retain a safe default category of zero.');

$db->exec('UPDATE snmp_profiles SET itilcategories_id = 42 WHERE id = 7');
$assert(app_glpi_profile_ticket_category($db, 11) === 42,
    'A printer must resolve its ticket category through its assigned SNMP profile.');
$assert(app_glpi_profile_ticket_category($db, 999) === 0,
    'An unknown local printer must not inherit a category.');

$asset = ['users_id' => 123, 'users_id_tech' => 456, 'locations_id' => 789, 'entities_id' => 4];
$fields = app_glpi_ticket_prefill_fields($asset, 42);
$assert(($fields['_users_id_requester'] ?? null) === 123, 'Printer.users_id must become the Ticket requester.');
$assert(($fields['_users_id_assign'] ?? null) === 456, 'Printer.users_id_tech must become the assigned Ticket technician.');
$assert(($fields['locations_id'] ?? null) === 789, 'The Ticket must inherit Printer.locations_id.');
$assert(($fields['itilcategories_id'] ?? null) === 42, 'The Ticket must inherit the ITIL category from the printer profile.');
$assert(!isset($fields['entities_id']), 'The prefill helper must not override the entity derived from the asset.');
$assert(app_glpi_ticket_prefill_fields(['users_id' => 0, 'users_id_tech' => null, 'locations_id' => 0], 0) === [],
    'Missing IDs and category zero must leave GLPI defaults untouched.');

$integration = file_get_contents(dirname(__DIR__) . '/app/integrations.php');
$index = file_get_contents(dirname(__DIR__) . '/public/index.php');
$bootstrap = file_get_contents(dirname(__DIR__) . '/app/bootstrap.php');
$assert(is_string($integration)
    && str_contains($integration, '$ticketInput += app_glpi_ticket_prefill_fields(')
    && str_contains($integration, '$input += app_glpi_ticket_prefill_fields('),
    'Both automatic-ticket creation paths must use the shared field mapper.');
$assert(is_string($index)
    && str_contains($index, 'name="profile_itilcategories_id"')
    && str_contains($index, "':itilcategories_id' => (int) \$itilCategoryId"),
    'The SNMP profile editor must save the numeric ITIL category ID.');
$prefillPosition = strpos($integration, '$ticketInput += app_glpi_ticket_prefill_fields(');
$payloadPosition = is_int($prefillPosition)
    ? strpos($integration, '$ticketPayload = json_encode(', $prefillPosition)
    : false;
$creatingMarkerPosition = is_int($payloadPosition)
    ? strpos($integration, "true, null, false, 'creating'", $payloadPosition)
    : false;
$ticketPostPosition = is_int($creatingMarkerPosition)
    ? strpos($integration, '$ticketResponse = $request($base . \'/Ticket/\'', $creatingMarkerPosition)
    : false;
$assert(is_int($prefillPosition)
    && is_int($payloadPosition)
    && is_int($creatingMarkerPosition)
    && is_int($ticketPostPosition)
    && $prefillPosition < $payloadPosition
    && $payloadPosition < $creatingMarkerPosition
    && $creatingMarkerPosition < $ticketPostPosition,
    'Ticket prefill and JSON encoding must finish before the creating marker, which must still precede the GLPI POST.');

$assert(is_string($bootstrap)
    && str_contains($bootstrap, "const APP_VERSION = '" . APP_VERSION . "';")
    && str_contains($bootstrap, 'const APP_SCHEMA_TARGET = ' . APP_SCHEMA_TARGET . ';'),
    'Bootstrap must declare the loaded application version and schema constants.');

fwrite(STDOUT, "PASS: {$assertions} GLPI ticket prefill assertions.\n");
