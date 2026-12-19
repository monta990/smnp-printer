<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/bootstrap.php';
require_once $root . '/app/integrations.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$index = (string) file_get_contents($root . '/public/index.php');
$javascript = (string) file_get_contents($root . '/public/assets/app.js');
$integration = (string) file_get_contents($root . '/app/integrations.php');
$migrationPath = $root . '/database/migrations/014_printer_consumable_ticket_toggle.php';
$migrationSource = (string) file_get_contents($migrationPath);
$migration = require $migrationPath;

$assert(isset($migration['id'], $migration['up']) && $migration['id'] === '014' && is_callable($migration['up']), 'Migration 014 must expose a valid executable definition.');
$assert(str_contains($migrationSource, 'DEFAULT 1') && str_contains($migrationSource, 'CHECK (consumable_tickets_enabled IN (0, 1))'), 'Migration must default existing/new printers to enabled and constrain the value to boolean.');
$assert(str_contains($index, "\$action === 'set_consumable_tickets'") && str_contains($index, 'SET consumable_tickets_enabled = :enabled'), 'The dashboard must persist the per-printer preference through its POST action.');
$assert(str_contains($index, 'data-printer-ticket-toggle') && str_contains($index, 'name="enabled" value="1"') && str_contains($index, 'Crear tickets automáticos por consumibles bajos'), 'Each printer row must render an accessible ticket-creation checkbox.');
$assert(str_contains($javascript, "form.submit()") && str_contains($javascript, "querySelectorAll('[data-printer-ticket-toggle]')"), 'Changing the checkbox must submit the preference immediately.');
$assert(str_contains($integration, "\$sourcePrinter['consumable_tickets_enabled'] ?? 1") && str_contains($integration, "'consumable_tickets_enabled' => (int) (\$printer['consumable_tickets_enabled'] ?? 1)"), 'The shared sync runner must carry the local preference into the ticket-alert service.');
$runnerStart = strpos($integration, 'function app_sync_registered_printer(');
$preferenceRefresh = strpos($integration, "\$printer['consumable_tickets_enabled'] = app_printer_consumable_ticket_preference", $runnerStart === false ? 0 : $runnerStart);
$snmpStart = strpos($integration, "\$snmp = app_diagnose_snmp(\$printer", $runnerStart === false ? 0 : $runnerStart);
$assert(function_exists('app_printer_consumable_ticket_preference') && $runnerStart !== false && $preferenceRefresh !== false && $snmpStart !== false && $preferenceRefresh < $snmpStart, 'The shared runner must refresh the preference from SQLite before starting each printer diagnostic.');
$terminalInvalidation = strpos($integration, 'if ($terminalTicketStatus === true)');
$activeEpisodeBranch = strpos($integration, 'if ($wasLow)', $terminalInvalidation === false ? 0 : $terminalInvalidation);
$assert($terminalInvalidation !== false && $activeEpisodeBranch !== false && $activeEpisodeBranch > $terminalInvalidation, 'The previous ticket must be checked for terminal status before reusing an active low episode.');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "Static checks passed ({$assertions} assertions); SQLite scenarios skipped because pdo_sqlite is unavailable.\n");
    exit(0);
}

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');
$baseMigration = require $root . '/database/migrations/001_core_tables.php';
$baseMigration['up']($db);
$db->exec("INSERT INTO printers (name, ip_address, created_at, updated_at) VALUES ('Existing printer', '10.0.0.1', '2026-12-19 00:00:00', '2026-12-19 00:00:00')");
foreach ([
    '010_glpi_consumable_alerts.php',
    '012_glpi_printer_identity_cycles.php',
    '013_glpi_printer_identity_asset_binding.php',
    '014_printer_consumable_ticket_toggle.php',
] as $migrationFile) {
    $definition = require $root . '/database/migrations/' . $migrationFile;
    ($definition['up'])($db);
}

$existingDefault = (int) $db->query('SELECT consumable_tickets_enabled FROM printers WHERE id = 1')->fetchColumn();
$assert($existingDefault === 1, 'Existing printers must retain ticket creation enabled after migration.');
$db->exec("INSERT INTO printers (name, ip_address, created_at, updated_at) VALUES ('New printer', '10.0.0.2', '2026-12-19 00:00:00', '2026-12-19 00:00:00')");
$newDefault = (int) $db->query('SELECT consumable_tickets_enabled FROM printers WHERE id = 2')->fetchColumn();
$assert($newDefault === 1, 'New printers must default to ticket creation enabled.');
$db->exec('UPDATE printers SET consumable_tickets_enabled = 0 WHERE id = 2');
$assert((int) $db->query('SELECT consumable_tickets_enabled FROM printers WHERE id = 2')->fetchColumn() === 0, 'The per-printer setting must persist when disabled.');
$assert((int) $db->query('SELECT consumable_tickets_enabled FROM printers WHERE id = 1')->fetchColumn() === 1, 'Changing one printer must not change another printer preference.');
$assert(app_printer_consumable_ticket_preference($db, 2, ['consumable_tickets_enabled' => 1]) === 0, 'The runner preference helper must ignore an enabled batch snapshot when SQLite now says disabled.');
$db->exec('UPDATE printers SET consumable_tickets_enabled = 1 WHERE id = 2');
$assert(app_printer_consumable_ticket_preference($db, 2, ['consumable_tickets_enabled' => 0]) === 1, 'The runner preference helper must observe a re-enabled value even when its batch snapshot is stale.');
$db->exec('UPDATE printers SET consumable_tickets_enabled = 0 WHERE id = 2');

$settings = [
    'consumable_alerts_enabled' => true,
    'consumable_alert_threshold' => 15,
    'consumable_alert_urgency' => 3,
];
$supply = [[
    'index' => '1.1.1',
    'type' => 3,
    'class' => 3,
    'description' => 'Black Toner',
    'colorant' => 'black',
    'percentage' => 10,
]];
$printerData = ['name' => 'New printer', 'serial' => 'SN-002', 'entities_id' => 0];
$sourcePrinter = ['id' => 2, 'name' => 'New printer', 'ip_address' => '10.0.0.2', 'location' => 'Test'];
$ticketCreates = 0;
$nextTicketId = 500;
$relations = [];
$terminalTicketIds = [];
$requests = 0;
$transport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$ticketCreates, &$nextTicketId, &$relations, &$terminalTicketIds, &$requests): array {
    $requests++;
    if ($method === 'GET' && preg_match('~/Ticket/(\d+)$~', $url, $matches) === 1) {
        $ticketId = (int) $matches[1];
        $status = !empty($terminalTicketIds[$ticketId]) ? 6 : 2;
        return ['status' => 200, 'body' => json_encode(['id' => $ticketId, 'status' => $status]), 'json' => ['id' => $ticketId, 'status' => $status]];
    }
    if ($method === 'POST' && str_ends_with($url, '/Ticket/')) {
        $ticketCreates++;
        $id = $nextTicketId++;
        return ['status' => 201, 'body' => json_encode(['id' => $id]), 'json' => ['id' => $id]];
    }
    if ($method === 'GET' && preg_match('~/Ticket/(\d+)/Item_Ticket/~', $url, $matches) === 1) {
        $ticketId = (int) $matches[1];
        $rows = array_values(array_filter($relations, static fn (array $row): bool => (int) ($row['tickets_id'] ?? 0) === $ticketId));
        $json = ['totalcount' => count($rows), 'count' => count($rows), 'data' => $rows];
        return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
    }
    if ($method === 'POST' && str_ends_with($url, '/Item_Ticket/')) {
        $payload = json_decode((string) $body, true);
        $relation = $payload['input'] ?? [];
        $relation['id'] = count($relations) + 1;
        $relations[] = $relation;
        return ['status' => 201, 'body' => json_encode(['id' => $relation['id']]), 'json' => ['id' => $relation['id']]];
    }
    throw new RuntimeException('Unexpected GLPI request in toggle test: ' . $method . ' ' . $url);
};

// A disabled printer still records a low-consumable episode locally, but makes no GLPI calls.
$result = app_glpi_process_consumable_alerts(
    $db, $settings, $supply, $printerData,
    $sourcePrinter + ['consumable_tickets_enabled' => 0], 2, 77,
    'https://glpi.example/api.php/v1', ['Session-Token: test'], $transport
);
$state = app_glpi_consumable_alert_state($db, 2, app_glpi_consumable_alert_key($supply[0]));
$assert($requests === 0 && $ticketCreates === 0, 'A disabled printer must not call GLPI to create or link a consumable ticket.');
$assert(($result['results'][0]['status'] ?? '') === 'ticket_creation_disabled', 'A disabled low-consumable alert must be clearly reported.');
$assert(is_array($state) && (int) $state['is_low'] === 1 && (string) $state['status'] === 'ticket_creation_disabled', 'The disabled printer alert episode must still be recorded locally.');

// Re-enabling the printer during the same low episode permits exactly one ticket.
$result = app_glpi_process_consumable_alerts(
    $db, $settings, $supply, $printerData,
    $sourcePrinter + ['consumable_tickets_enabled' => 1], 2, 77,
    'https://glpi.example/api.php/v1', ['Session-Token: test'], $transport
);
$assert($ticketCreates === 1, 'Re-enabling a printer during an active low episode must create exactly one ticket.');
$assert(($result['results'][0]['status'] ?? '') === 'created_linked', 'The re-enabled episode must create and verify the printer-ticket relation.');
$assert(count($relations) === 1 && (int) ($relations[0]['items_id'] ?? 0) === 77, 'The created ticket must be linked to the correct GLPI printer.');

// A recovered episode can retain its prior linked ticket. If GLPI closes that
// ticket and a new low episode starts while ticket creation is disabled, clear
// the terminal ticket reference before persisting the suppressed episode.
app_glpi_store_consumable_alert_state(
    $db, 2, app_glpi_consumable_alert_key($supply[0]), 'Black Toner', 85, 15,
    false, 500, true, 'recovered', '', gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), false, 77
);
$recoveredState = app_glpi_consumable_alert_state($db, 2, app_glpi_consumable_alert_key($supply[0]));
$assert(is_array($recoveredState) && (int) $recoveredState['is_low'] === 0 && (int) ($recoveredState['glpi_ticket_id'] ?? 0) === 500, 'The terminal-ticket fixture must begin recovered with its historical ticket ID.');
$terminalTicketIds[500] = true;
$assert(app_glpi_consumable_ticket_is_terminal($transport, 'https://glpi.example/api.php/v1', ['Session-Token: test'], 500) === true, 'The fixture must report the previous ticket as solved or closed.');
$result = app_glpi_process_consumable_alerts(
    $db, $settings, $supply, $printerData,
    $sourcePrinter + ['consumable_tickets_enabled' => 0], 2, 77,
    'https://glpi.example/api.php/v1', ['Session-Token: test'], $transport
);
$state = app_glpi_consumable_alert_state($db, 2, app_glpi_consumable_alert_key($supply[0]));
$assert(($result['results'][0]['status'] ?? '') === 'ticket_creation_disabled', 'A new low episode with ticket creation disabled must be recorded after the old ticket is found terminal.');
$assert(is_array($state) && ($state['glpi_ticket_id'] ?? null) === null && (int) ($state['glpi_ticket_linked'] ?? 0) === 0, 'A terminal previous ticket ID and link must be cleared from the disabled episode; state=' . json_encode($state) . '; result=' . json_encode($result['results'][0] ?? null) . '; ticketCreates=' . $ticketCreates . '.');
$assert($ticketCreates === 1, 'A disabled new low episode must not create a ticket while clearing the old terminal ticket.');

// Re-enabling during that new episode must not reuse the closed ticket ID.
$result = app_glpi_process_consumable_alerts(
    $db, $settings, $supply, $printerData,
    $sourcePrinter + ['consumable_tickets_enabled' => 1], 2, 77,
    'https://glpi.example/api.php/v1', ['Session-Token: test'], $transport
);
$state = app_glpi_consumable_alert_state($db, 2, app_glpi_consumable_alert_key($supply[0]));
$assert($ticketCreates === 2, 'Re-enabling after a closed previous ticket must create a new ticket for the new episode.');
$assert(($result['results'][0]['status'] ?? '') === 'created_linked' && (int) ($result['results'][0]['ticket_id'] ?? 0) === 501, 'The new episode must create and link a new ticket instead of reporting the closed ticket as active.');
$assert(is_array($state) && (int) ($state['glpi_ticket_id'] ?? 0) === 501, 'The new ticket ID must replace the terminal prior ticket ID in local state.');

fwrite(STDOUT, "PASS: {$assertions} per-printer consumable ticket toggle assertions.\n");
