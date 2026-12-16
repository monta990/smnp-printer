<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/integrations.php';

$assertions = 0;
function alert_check(bool $condition, string $message): void
{
    global $assertions;
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$integrationSource = file_get_contents(dirname(__DIR__) . '/app/integrations.php');
$settingsSource = file_get_contents(dirname(__DIR__) . '/public/index.php');
$migrationPath = dirname(__DIR__) . '/database/migrations/010_glpi_consumable_alerts.php';
$migrationSource = file_get_contents($migrationPath);
$migrationDefinition = require $migrationPath;
alert_check(is_array($migrationDefinition) && isset($migrationDefinition['id'], $migrationDefinition['up']) && is_callable($migrationDefinition['up']) && preg_match('/^' . preg_quote((string) $migrationDefinition['id'], '/') . '_/', basename($migrationPath)) === 1, 'Consumable-alert migration must expose a valid ID matching its filename and an executable migration.');
alert_check(is_string($integrationSource) && !str_contains($integrationSource, "(\$config['api_mode'] ?? 'legacy_v1') !== 'legacy_v1'"), 'V1 ticket creation must not depend on a selectable API mode.');
alert_check(is_string($integrationSource) && str_contains($integrationSource, "\$base . '/Ticket/'") && str_contains($integrationSource, "\$base . '/Item_Ticket/'"), 'Tickets and asset relations must use native REST V1 resources.');
alert_check(is_string($integrationSource) && str_contains($integrationSource, "'itemtype' => 'Printer'"), 'Ticket relation must target the native Printer asset type.');
alert_check(is_string($integrationSource) && str_contains($integrationSource, "app_snmp_supply_percentage_semantics"), 'Supply percentage direction must be resolved with model-specific SNMP semantics.');
alert_check(is_string($integrationSource) && str_contains($integrationSource, "remaining_space"), 'Canon MF1538C II waste-toner free space must be represented separately from receptacle fill.');
alert_check(is_string($settingsSource) && str_contains($settingsSource, 'exclusivamente GLPI REST API V1'), 'Settings must display the REST V1-only integration.');
alert_check(is_string($migrationSource) && str_contains($migrationSource, 'glpi_consumable_alert_state'), 'The migration must create local alert state.');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "Static alert checks passed ({$assertions} assertions); SQLite alert scenarios skipped because pdo_sqlite is not loaded in this PHP runtime.\n");
    exit(0);
}

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE printers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
$db->exec("INSERT INTO printers (id, name) VALUES (1, 'Printer One'), (2, 'Printer Two'), (3, 'Printer Three'), (4, 'Printer Four'), (5, 'Canon MF1538C II')");
$migration = require dirname(__DIR__) . '/database/migrations/010_glpi_consumable_alerts.php';
$migration['up']($db);

$config = [
    'consumable_alerts_enabled' => true,
    'consumable_alert_threshold' => 15,
    'consumable_alert_urgency' => 3,
];
$supply = static fn (int $percentage): array => [[
    'index' => '1.1.1',
    'type' => 3,
    'class' => 3,
    'description' => 'Black Toner Cartridge',
    'colorant' => 'black',
    'percentage' => $percentage,
]];
$printerData = ['name' => 'Printer One', 'serial' => 'SN-001', 'entities_id' => 4];
$sourcePrinter = ['id' => 1, 'name' => 'Printer One', 'ip_address' => '10.10.1.20', 'location' => 'CEDIS'];

$ticketCreates = 0;
$itemTicketCreates = 0;
$itemTicketRelations = [];
$ticketStatus = 2;
$nextTicketId = 100;
$linkShouldFail = false;
$ticketShouldFail = false;
$transport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$ticketCreates, &$itemTicketCreates, &$itemTicketRelations, &$ticketStatus, &$nextTicketId, &$linkShouldFail, &$ticketShouldFail): array {
    if ($method === 'GET' && preg_match('~/Ticket/(\\d+)/Item_Ticket/~', $url, $matches) === 1) {
        $ticketId = (int) $matches[1];
        $rows = array_values(array_filter($itemTicketRelations, static fn (array $row): bool => (int) ($row['tickets_id'] ?? 0) === $ticketId));
        $json = ['totalcount' => count($rows), 'data' => $rows];
        return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
    }
    if ($method === 'POST' && str_ends_with($url, '/Ticket/')) {
        if ($ticketShouldFail) {
            $ticketShouldFail = false;
            return ['status' => 403, 'body' => '{"message":"Forbidden"}', 'json' => ['message' => 'Forbidden']];
        }
        $ticketCreates++;
        $payload = json_decode((string) $body, true);
        alert_check(($payload['input']['type'] ?? null) === 2, 'Consumable request must use the native GLPI demand ticket type.');
        alert_check(($payload['input']['urgency'] ?? null) === 3, 'Configured GLPI urgency must be sent.');
        alert_check(($payload['input']['entities_id'] ?? null) === 4, 'New ticket must inherit the printer entity.');
        alert_check((str_contains((string) ($payload['input']['content'] ?? ''), '10 %') || str_contains((string) ($payload['input']['content'] ?? ''), '85 %') || str_contains((string) ($payload['input']['content'] ?? ''), '15 %')),  'Ticket description must include the measured SNMP percentage.');
        $id = $nextTicketId++;
        return ['status' => 201, 'body' => json_encode(['id' => $id]), 'json' => ['id' => $id]];
    }
    if ($method === 'POST' && str_ends_with($url, '/Item_Ticket/')) {
        $itemTicketCreates++;
        $payload = json_decode((string) $body, true);
        alert_check(($payload['input']['itemtype'] ?? null) === 'Printer', 'Item_Ticket relation must target the native Printer itemtype.');
        alert_check((int) ($payload['input']['items_id'] ?? 0) > 0, 'Item_Ticket must include the GLPI printer ID.');
        if ($linkShouldFail) {
            $linkShouldFail = false;
            return ['status' => 403, 'body' => '{"message":"Forbidden"}', 'json' => ['message' => 'Forbidden']];
        }
        $input = $payload['input'] ?? [];
        $input['id'] = $itemTicketCreates;
        $itemTicketRelations[] = $input;
        return ['status' => 201, 'body' => json_encode(['id' => $itemTicketCreates]), 'json' => ['id' => $itemTicketCreates]];
    }
    if ($method === 'GET' && preg_match('~/Ticket/(\d+)$~', $url)) {
        return ['status' => 200, 'body' => json_encode(['id' => 100, 'status' => $ticketStatus]), 'json' => ['id' => 100, 'status' => $ticketStatus]];
    }
    throw new RuntimeException('Unexpected GLPI request in test: ' . $method . ' ' . $url);
};

// First threshold crossing creates one native ticket and its Item_Ticket relation.
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 1, 'First threshold crossing must create exactly one Ticket.');
alert_check($itemTicketCreates === 1, 'First threshold crossing must relate the ticket to the printer.');
alert_check(($result['results'][0]['status'] ?? '') === 'created_linked', 'First crossing should report a created and linked ticket.');
alert_check(($result['writes'][1]['verified_by_readback'] ?? false) === true, 'A new Item_Ticket relation must be confirmed by a subsequent GET.');

// Repeated polls in the same low episode must not create any duplicate ticket.
$result = app_glpi_process_consumable_alerts($db, $config, $supply(8), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 1, 'Repeated low readings must not create duplicate tickets.');
alert_check($itemTicketCreates === 1, 'An existing exact Item_Ticket relation must not be POSTed again on repeated alerts.');
alert_check(($result['results'][0]['status'] ?? '') === 'already_created_linked', 'Repeated low readings should preserve the current ticket episode.');

// If Ticket creation succeeds but Item_Ticket fails, later polls retry only the relation.
$linkShouldFail = true;
$printerTwo = ['id' => 2, 'name' => 'Printer Two', 'ip_address' => '10.10.1.21'];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 2, 'Second printer should create one separate ticket.');
alert_check($itemTicketCreates === 2, 'The first Item_Ticket attempt for printer two should be made once.');
alert_check(($result['results'][0]['status'] ?? '') === 'created_link_pending', 'A failed Item_Ticket must be reported as pending.');
$result = app_glpi_process_consumable_alerts($db, $config, $supply(9), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 2, 'Retrying an association must never create a second Ticket.');
alert_check($itemTicketCreates === 3, 'A failed Item_Ticket must be retried only after GET confirms that the relation is absent.');
alert_check(($result['results'][0]['status'] ?? '') === 'already_created_linked', 'A later poll should retry and complete only the Item_Ticket relation.');
alert_check(($result['writes'][0]['verified_by_readback'] ?? false) === true, 'A retried Item_Ticket relation must also be verified by GET.');

// A replaced consumable rearms only after the configured recovery hysteresis.
app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$row = app_glpi_consumable_alert_state($db, 1, app_glpi_consumable_alert_key($supply(10)[0]));
alert_check(is_array($row) && (int) $row['is_low'] === 0, 'Recovery above hysteresis should rearm the alert.');

// If the prior ticket is still open, reuse it rather than opening another one.
$ticketStatus = 2;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 2, 'A new low episode must reuse a still-open prior ticket.');
alert_check(($result['results'][0]['status'] ?? '') === 'reused_existing_ticket', 'Still-open prior ticket must be reused.');

// A terminal prior ticket permits a new ticket on a later low episode.
app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$ticketStatus = 6;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 3, 'A terminal prior ticket allows a new ticket for a later low episode.');
alert_check(($result['results'][0]['status'] ?? '') === 'created_linked', 'New episode after terminal ticket should create and link a new ticket.');


// Filled receptacles report the percentage of capacity used, so their alert
// threshold is inverted relative to supplies with remaining-life percentages.
$wasteSupply = static fn (int $percentage): array => [[
    'index' => '2.1.1',
    'type' => 4,
    'class' => 4,
    'description' => 'Waste Toner Container',
    'percentage' => $percentage,
]];
$printerThree = ['id' => 3, 'name' => 'Printer Three', 'ip_address' => '10.10.1.22'];
$result = app_glpi_process_consumable_alerts($db, $config, $wasteSupply(84), $printerData, $printerThree, 3, 57, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 3, 'Filled receptacle below 85% must not trigger a ticket with a 15% remaining-life setting.');
$result = app_glpi_process_consumable_alerts($db, $config, $wasteSupply(85), $printerData, $printerThree, 3, 57, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 4, 'Filled receptacle reaching 85% full must trigger one ticket.');
alert_check(($result['results'][0]['direction'] ?? '') === 'filled', 'Receptacle alerts must expose filled-level direction.');
alert_check((int) ($result['results'][0]['threshold'] ?? 0) === 85, 'Receptacle alert threshold must be inverted to 85% full.');

// Canon MF1538C II exposes the waste-toner box's remaining free space.
// A full 100% free-space reading must not open an alert; 15% remaining must.
$canonDevice = [
    'description' => 'Canon MF1538C II /P',
    'hostname' => 'MF1538C II',
    'object_id' => 'iso.3.6.1.4.1.1602.4.7',
];
$canonSemantics = app_snmp_supply_percentage_semantics($canonDevice, 4, 4, 'Waste Toner');
alert_check(($canonSemantics['direction'] ?? '') === 'remaining' && ($canonSemantics['semantics'] ?? '') === 'remaining_space', 'Canon MF1538C II waste-toner level must represent free space remaining, not fill percentage.');
$otherCanonSemantics = app_snmp_supply_percentage_semantics([
    'description' => 'Canon imageRUNNER other model',
    'object_id' => 'iso.3.6.1.4.1.1602.4.99',
], 4, 4, 'Waste Toner');
alert_check(($otherCanonSemantics['direction'] ?? '') === 'filled', 'The MF1538C II exception must not change the default direction for other Canon printers.');
$canonWasteSupply = static fn (int $percentage): array => [[
    'index' => '1.5',
    'type' => 4,
    'class' => 4,
    'description' => 'Waste Toner',
    'percentage' => $percentage,
    'percentage_direction' => $canonSemantics['direction'],
    'percentage_label' => $canonSemantics['label'],
    'percentage_semantics' => $canonSemantics['semantics'],
]];
$canonPrinter = ['id' => 5, 'name' => 'Canon MF1538C II', 'ip_address' => '10.10.1.24'];
$oldInterpretation = app_glpi_process_consumable_alerts(
    $db, $config,
    [[ 'index' => '1.5', 'type' => 4, 'class' => 4, 'description' => 'Waste Toner', 'percentage' => 100 ]],
    $printerData, $canonPrinter, 5, 59, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport
);
alert_check(($oldInterpretation['results'][0]['status'] ?? '') === 'created_linked', 'Regression fixture must reproduce the former false 100%-full alert.');
$falseTicketId = (int) ($oldInterpretation['results'][0]['ticket_id'] ?? 0);
alert_check($falseTicketId > 0, 'The former false alert fixture must return its ticket ID.');
// Simulate the user's email: the old build reported created_linked even though
// the ticket's Item_Ticket relation is absent in GLPI.
$itemTicketRelations = array_values(array_filter(
    $itemTicketRelations,
    static fn (array $row): bool => (int) ($row['tickets_id'] ?? 0) !== $falseTicketId
));
$itemTicketCountBeforeRecovery = $itemTicketCreates;
$ticketCountAfterFalseAlert = $ticketCreates;
$result = app_glpi_process_consumable_alerts($db, $config, $canonWasteSupply(100), $printerData, $canonPrinter, 5, 59, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === $ticketCountAfterFalseAlert, 'A corrected 100%-remaining reading must not create another ticket.');
alert_check(($result['results'][0]['status'] ?? '') === 'recovered', 'The previous false low episode must rearm when Canon reports 100% free space.');
alert_check($itemTicketCreates === $itemTicketCountBeforeRecovery + 1, 'Recovery must repair a legacy ticket relation that is missing in GLPI.');
alert_check(($result['writes'][0]['verified_by_readback'] ?? false) === true, 'A repaired legacy ticket relation must be confirmed by GET.');
$canonState = app_glpi_consumable_alert_state($db, 5, app_glpi_consumable_alert_key($canonWasteSupply(100)[0]));
alert_check(is_array($canonState) && (int) $canonState['is_low'] === 0, 'Correcting the direction must clear the false active-alert state without deleting the old ticket.');
$result = app_glpi_process_consumable_alerts($db, $config, $canonWasteSupply(15), $printerData, $canonPrinter, 5, 59, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['direction'] ?? '') === 'remaining' && (int) ($result['results'][0]['threshold'] ?? 0) === 15, 'Canon MF1538C II waste-toner alert must use the same 15% remaining threshold as toner.');
alert_check(str_contains((string) ($result['results'][0]['message'] ?? ''), 'Ticket'), 'A 15%-remaining Canon waste-toner reading must create a ticket after the false alert is rearmed.');

$otherClassWasteType = [[
    'index' => '2.1.2',
    'type' => 4,
    'class' => 3,
    'description' => 'Waste Toner Type, but consumed-class row',
    'percentage' => 10,
]];
$result = app_glpi_process_consumable_alerts($db, $config, $otherClassWasteType, $printerData, $printerThree, 3, 57, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 7, 'Supply type 4 must not invert the threshold when the class is not receptacleThatIsFilled.');
alert_check(($result['results'][0]['direction'] ?? '') === 'remaining', 'Only the MIB supply class, not its separate type value, determines fill direction.');

// A definitive 4xx rejection can be retried on the next ordinary sync after permissions are fixed.
$printerFour = ['id' => 4, 'name' => 'Printer Four', 'ip_address' => '10.10.1.23'];
$ticketShouldFail = true;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerFour, 4, 58, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'creation_rejected_retryable', 'A definite GLPI 4xx rejection must be marked retryable.');
$retryState = app_glpi_consumable_alert_state($db, 4, app_glpi_consumable_alert_key($supply(10)[0]));
alert_check(is_array($retryState) && (int) $retryState['is_low'] === 0, 'A definite 4xx rejection must rearm the state for the next sync.');
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerFour, 4, 58, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'created_linked', 'A later sync must retry and create the ticket after the rejection is cleared.');
alert_check($ticketCreates === 8, 'The retry must create exactly one successful ticket after the separate class test.');

fwrite(STDOUT, 'GLPI consumable alert tests passed: ' . $assertions . " assertions.\n");
