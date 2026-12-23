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
alert_check(is_string($integrationSource) && str_contains($integrationSource, 'ITILFollowup/') && str_contains($integrationSource, "'is_private' => 0"), 'Consumable recovery must add a public native GLPI ticket follow-up before closing.');
alert_check(is_string($integrationSource) && str_contains($integrationSource, 'SMNP-RECOVERY-') && str_contains($integrationSource, 'verified_by_readback'), 'Consumable follow-ups must use a stable idempotency reference and read-back verification.');
alert_check(is_string($integrationSource) && str_contains($integrationSource, "app_snmp_supply_percentage_semantics"), 'Supply percentage direction must be resolved with model-specific SNMP semantics.');
alert_check(is_string($integrationSource) && str_contains($integrationSource, "remaining_space"), 'Canon MF1538C II waste-toner free space must be represented separately from receptacle fill.');
alert_check(is_string($settingsSource) && str_contains($settingsSource, 'exclusivamente GLPI REST API V1'), 'Settings must display the REST V1-only integration.');
alert_check(is_string($settingsSource) && str_contains($settingsSource, 'glpi_consumable_alert_recovery_threshold'), 'Settings must expose the consumable recovery threshold.');
alert_check(is_string($settingsSource) && str_contains($settingsSource, '<code>ITILFollowup</code>'), 'The settings permission note must include read/create access for native ticket follow-ups.');
alert_check(is_string($settingsSource) && preg_match('/name="glpi_consumable_alert_threshold" min="1" max="99"/', $settingsSource) === 1, 'Activation threshold input must cap at 99%.');
alert_check(is_string($settingsSource) && str_contains($settingsSource, '$consumableAlertThreshold > 99'), 'Server-side validation must reject a 100% activation threshold.');
alert_check(is_string($settingsSource) && preg_match('/name="glpi_consumable_alert_recovery_threshold" min="1"/', $settingsSource) === 1, 'The recovery threshold browser minimum must remain stable when the trigger changes.');
alert_check(is_string($integrationSource) && str_contains($integrationSource, "'consumable_alert_recovery_threshold'"), 'GLPI sync configuration must carry the configurable recovery threshold.');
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
$db->exec("INSERT INTO printers (id, name) VALUES (1, 'Printer One'), (2, 'Printer Two'), (3, 'Printer Three'), (4, 'Printer Four'), (5, 'Canon MF1538C II'), (6, 'Printer Six'), (7, 'Printer Seven'), (8, 'Printer Eight')");
$db->exec(<<<'SQL'
    CREATE TABLE glpi_sync_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        printer_id INTEGER NULL,
        success INTEGER NOT NULL,
        result_json TEXT NOT NULL,
        created_at TEXT NOT NULL
    )
SQL);
$migration = require dirname(__DIR__) . '/database/migrations/010_glpi_consumable_alerts.php';
$migration['up']($db);
$identityMigration = require dirname(__DIR__) . '/database/migrations/012_glpi_printer_identity_cycles.php';
$identityMigration['up']($db);
$assetBindingMigration = require dirname(__DIR__) . '/database/migrations/013_glpi_printer_identity_asset_binding.php';
$assetBindingMigration['up']($db);
$alertColumns = $db->query('PRAGMA table_info(glpi_consumable_alert_state)')->fetchAll();
alert_check(in_array('glpi_printer_id', array_column($alertColumns, 'name'), true), 'The full migration chain must add the GLPI asset binding column used by alert persistence.');

$config = [
    'consumable_alerts_enabled' => true,
    'consumable_alert_threshold' => 15,
    'consumable_alert_recovery_threshold' => 25,
    'consumable_alert_urgency' => 3,
];

$threshold100Config = $config;
$threshold100Config['consumable_alert_threshold'] = 99;
$threshold100Config['consumable_alert_recovery_threshold'] = 100;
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
$ticketDescriptions = [];
$ticketDescriptionsByName = [];
$expectedTicketPercentage = 10;
$expectedTicketThreshold = 15;
$itemTicketCreates = 0;
$itemTicketAttempts = 0;
$itemTicketRelations = [];
$ticketStatus = 2;
$nextTicketId = 100;
$linkShouldFail = false;
$ticketShouldFail = false;
$ticketPutShouldFail = false;
$ticketPutAfterStatus = null;
$ticketPutThrowsAfterApply = false;
$ticketStatusAfterRelationRead = null;
$ticketFollowups = [];
$nextFollowupId = 900;
$followupShouldFail = false;
$followupCommitWithError = false;
$requestLog = [];
$transport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$ticketCreates, &$ticketDescriptions, &$ticketDescriptionsByName, &$expectedTicketPercentage, &$expectedTicketThreshold, &$itemTicketCreates, &$itemTicketAttempts, &$itemTicketRelations, &$ticketStatus, &$nextTicketId, &$linkShouldFail, &$ticketShouldFail, &$ticketPutShouldFail, &$ticketPutAfterStatus, &$ticketPutThrowsAfterApply, &$ticketStatusAfterRelationRead, &$ticketFollowups, &$nextFollowupId, &$followupShouldFail, &$followupCommitWithError, &$requestLog): array {
    $requestLog[] = ['method' => $method, 'url' => $url];
    if ($method === 'GET' && preg_match('~/Ticket/(\\d+)/ITILFollowup/~', $url, $followupMatch) === 1) {
        $followupTicketId = (int) $followupMatch[1];
        $allRows = array_values(array_filter($ticketFollowups, static fn (array $row): bool => (int) ($row['items_id'] ?? 0) === $followupTicketId && ($row['itemtype'] ?? '') === 'Ticket'));
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $range = (string) ($query['range'] ?? '0-99');
        if (preg_match('/^(\\d+)-(\\d+)$/', $range, $rangeMatches) !== 1) {
            throw new RuntimeException('Invalid ITILFollowup range in test request: ' . $range);
        }
        $offset = (int) $rangeMatches[1];
        $end = (int) $rangeMatches[2];
        $rows = array_slice($allRows, $offset, max(0, $end - $offset + 1));
        $json = ['totalcount' => count($allRows), 'data' => $rows];
        return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
    }
    if ($method === 'POST' && str_ends_with($url, '/ITILFollowup/')) {
        $payload = json_decode((string) $body, true);
        $input = $payload['input'] ?? [];
        alert_check(($input['itemtype'] ?? '') === 'Ticket', 'Follow-up must use the native Ticket itemtype.');
        $followupTicketId = (int) ($input['items_id'] ?? 0);
        alert_check($followupTicketId > 0, 'Follow-up must target a valid ticket ID.');
        alert_check((int) ($input['is_private'] ?? 1) === 0, 'Consumable recovery follow-up must be public.');
        alert_check((int) ($input['requesttypes_id'] ?? 0) === 1, 'Follow-up must include a valid request type.');
        $content = (string) ($input['content'] ?? '');
        alert_check(str_contains($content, 'Consumible instalado: <strong>'), 'Follow-up must identify the installed consumable.');
        alert_check(str_contains($content, 'Porcentaje actual reportado por SNMP: <strong>'), 'Follow-up must include the current measured consumable percentage.');
        if ($followupShouldFail) {
            $followupShouldFail = false;
            return ['status' => 403, 'body' => '{"message":"Forbidden"}', 'json' => ['message' => 'Forbidden']];
        }
        $followupId = $nextFollowupId++;
        $ticketFollowups[] = ['id' => $followupId, 'items_id' => $followupTicketId, 'itemtype' => 'Ticket', 'content' => $content, 'is_private' => 0];
        if ($followupCommitWithError) {
            $followupCommitWithError = false;
            return ['status' => 500, 'body' => '{"message":"Simulated ambiguous response"}', 'json' => ['message' => 'Simulated ambiguous response']];
        }
        return ['status' => 201, 'body' => json_encode(['id' => $followupId]), 'json' => ['id' => $followupId]];
    }
    if ($method === 'GET' && preg_match('~/Ticket/(\\d+)/Item_Ticket/~', $url, $matches) === 1) {
        $ticketId = (int) $matches[1];
        $rows = array_values(array_filter($itemTicketRelations, static fn (array $row): bool => (int) ($row['tickets_id'] ?? 0) === $ticketId));
        $json = ['totalcount' => count($rows), 'data' => $rows];
        if ($ticketStatusAfterRelationRead !== null) {
            $ticketStatus = $ticketStatusAfterRelationRead;
            $ticketStatusAfterRelationRead = null;
        }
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
        $content = (string) ($payload['input']['content'] ?? '');
        $ticketDescriptions[] = $content;
        $ticketDescriptionsByName[$expectedTicketPercentage . ':' . $ticketCreates] = $content;
        alert_check(
            str_contains($content, 'reportado por SNMP: ' . $expectedTicketPercentage . ' %'),
            'Ticket description must contain the exact measured percentage for this specific alert.'
        );
        if (str_contains($content, 'Consumible: Waste Toner Container')) {
            alert_check(
                str_contains($content, 'Espacio libre restante') && str_contains($content, 'reportado por SNMP: 15 %'),
                'Class-4 ticket must contain the remaining-space label and its exact measured SNMP percentage.'
            );
        }
        alert_check(
            str_contains((string) ($payload['input']['content'] ?? ''), 'Umbral de alerta: ' . $expectedTicketThreshold . ' %'),
            'Ticket description must report the configured alert threshold separately from the measured percentage.'
        );
        $id = $nextTicketId++;
        return ['status' => 201, 'body' => json_encode(['id' => $id]), 'json' => ['id' => $id]];
    }
    if ($method === 'POST' && str_ends_with($url, '/Item_Ticket/')) {
        $itemTicketAttempts++;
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
    if ($method === 'PUT' && preg_match('~/Ticket/(\\d+)$~', $url, $ticketMatch)) {
        $payload = json_decode((string) $body, true);
        alert_check((int) ($payload['input']['id'] ?? 0) === (int) $ticketMatch[1], 'Ticket close must update only the tracked ticket ID.');
        alert_check((int) ($payload['input']['status'] ?? 0) === 6, 'Recovered consumable ticket must be moved to GLPI closed status 6.');
        if ($ticketPutShouldFail) {
            $ticketPutShouldFail = false;
            return ['status' => 403, 'body' => '{"message":"Forbidden"}', 'json' => ['message' => 'Forbidden']];
        }
        if ($ticketPutThrowsAfterApply) {
            $ticketPutThrowsAfterApply = false;
            $ticketStatus = 6;
            throw new RuntimeException('Simulated connection loss after GLPI committed the PUT.');
        }
        $ticketStatus = $ticketPutAfterStatus ?? 6;
        $ticketPutAfterStatus = null;
        return ['status' => 200, 'body' => '{"id":' . (int) $ticketMatch[1] . '}', 'json' => ['id' => (int) $ticketMatch[1]]];
    }
    if ($method === 'GET' && preg_match('~/Ticket/(\d+)$~', $url)) {
        preg_match('~/Ticket/(\\d+)$~', $url, $ticketMatch);
        $requestedTicketId = (int) ($ticketMatch[1] ?? 0);
        return ['status' => 200, 'body' => json_encode(['id' => $requestedTicketId, 'status' => $ticketStatus]), 'json' => ['id' => $requestedTicketId, 'status' => $ticketStatus]];
    }
    throw new RuntimeException('Unexpected GLPI request in test: ' . $method . ' ' . $url);
};


// A private note with the same episode reference must not satisfy the public
// follow-up requirement. The helper must add and verify a separate public note.
$privateFollowupTicketId = 998;
$privateFollowupReference = 'SMNP-RECOVERY-PRIVATE-TEST';
$ticketFollowups[] = [
    'id' => 898,
    'items_id' => $privateFollowupTicketId,
    'itemtype' => 'Ticket',
    'content' => 'Private technician note ' . $privateFollowupReference,
    'is_private' => 1,
];
$requestLog = [];
$privateFollowupResult = app_glpi_ensure_consumable_recovery_followup(
    $transport, 'https://glpi.test/api.php/v1', ['Session-Token: test'],
    $privateFollowupTicketId, 'Printer Private Test', 'Black Toner Cartridge',
    30, 'Vida restante', $privateFollowupReference
);
$privateFollowupPosts = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/ITILFollowup/')
));
$privateFollowupPublicRows = array_values(array_filter(
    $ticketFollowups,
    static fn (array $row): bool => (int) ($row['items_id'] ?? 0) === $privateFollowupTicketId
        && (int) ($row['is_private'] ?? 1) === 0
        && str_contains((string) ($row['content'] ?? ''), $privateFollowupReference)
));
alert_check(!empty($privateFollowupResult['success']) && count($privateFollowupPosts) === 1 && count($privateFollowupPublicRows) === 1,
    'A private follow-up with the recovery reference must not be accepted as the required public note.');
$ticketFollowups = array_values(array_filter($ticketFollowups,
    static fn (array $row): bool => (int) ($row['items_id'] ?? 0) !== $privateFollowupTicketId
));


// A matching reference with unknown visibility is inconclusive. Do not POST
// another follow-up because it may already exist as a private/hidden entry.
$unknownVisibilityTicketId = 997;
$unknownVisibilityReference = 'SMNP-RECOVERY-UNKNOWN-VISIBILITY';
$ticketFollowups[] = [
    'id' => 897,
    'items_id' => $unknownVisibilityTicketId,
    'itemtype' => 'Ticket',
    'content' => 'Existing recovery ' . $unknownVisibilityReference,
];
$requestLog = [];
$unknownVisibilityResult = app_glpi_ensure_consumable_recovery_followup(
    $transport, 'https://glpi.test/api.php/v1', ['Session-Token: test'],
    $unknownVisibilityTicketId, 'Printer Visibility Test', 'Black Toner Cartridge',
    30, 'Vida restante', $unknownVisibilityReference
);
$unknownVisibilityPosts = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/ITILFollowup/')
));
alert_check(empty($unknownVisibilityResult['success']) && $unknownVisibilityPosts === [],
    'A matching follow-up without an explicit visibility value must remain pending without a potentially duplicate POST.');
$ticketFollowups = array_values(array_filter($ticketFollowups,
    static fn (array $row): bool => (int) ($row['items_id'] ?? 0) !== $unknownVisibilityTicketId
));

// The lookup must honour GLPI range paging and find a matching public reference
// on page two without trying to create a second follow-up.
$paginatedFollowupTicketId = 999;
$paginatedFollowupReference = 'SMNP-RECOVERY-SECOND-PAGE';
for ($index = 0; $index < 100; $index++) {
    $ticketFollowups[] = [
        'id' => 1000 + $index,
        'items_id' => $paginatedFollowupTicketId,
        'itemtype' => 'Ticket',
        'content' => 'Historical follow-up #' . $index,
        'is_private' => 0,
    ];
}
$ticketFollowups[] = [
    'id' => 1100,
    'items_id' => $paginatedFollowupTicketId,
    'itemtype' => 'Ticket',
    'content' => 'Recovery already recorded ' . $paginatedFollowupReference,
    'is_private' => 0,
];
$requestLog = [];
$paginatedFollowupResult = app_glpi_ensure_consumable_recovery_followup(
    $transport, 'https://glpi.test/api.php/v1', ['Session-Token: test'],
    $paginatedFollowupTicketId, 'Printer Pagination Test', 'Black Toner Cartridge',
    99, 'Vida restante', $paginatedFollowupReference
);
$paginatedGetCalls = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'GET' && str_contains($call['url'], '/ITILFollowup/')
));
$paginatedPostCalls = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'POST' && str_contains($call['url'], '/ITILFollowup/')
));
alert_check(!empty($paginatedFollowupResult['success']) && !empty($paginatedFollowupResult['already_exists'])
    && count($paginatedGetCalls) === 2 && $paginatedPostCalls === [],
    'The follow-up lookup must find a public reference on page two and avoid another POST.');
$ticketFollowups = array_values(array_filter($ticketFollowups,
    static fn (array $row): bool => (int) ($row['items_id'] ?? 0) !== $paginatedFollowupTicketId));

// First threshold crossing creates one native ticket and its Item_Ticket relation.
$expectedTicketPercentage = 10;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 1, 'First threshold crossing must create exactly one Ticket.');
alert_check($itemTicketCreates === 1, 'First threshold crossing must relate the ticket to the printer.');
alert_check(($result['results'][0]['status'] ?? '') === 'created_linked', 'First crossing should report a created and linked ticket.');
alert_check(($result['writes'][1]['verified_by_readback'] ?? false) === true, 'A new Item_Ticket relation must be confirmed by a subsequent GET.');
$relationSequence = array_values(array_map(
    static fn (array $call): string => $call['method'],
    array_filter($requestLog, static fn (array $call): bool => str_contains($call['url'], '/Item_Ticket/'))
));
alert_check($relationSequence === ['GET', 'POST', 'GET'], 'A new ticket association must be read, posted once and read back in that order.');

// Repeated polls in the same low episode must not create any duplicate ticket.
$result = app_glpi_process_consumable_alerts($db, $config, $supply(8), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 1, 'Repeated low readings must not create duplicate tickets.');
alert_check($itemTicketCreates === 1, 'An existing exact Item_Ticket relation must not be POSTed again on repeated alerts.');
alert_check(($result['results'][0]['status'] ?? '') === 'already_created_linked', 'Repeated low readings should preserve the current ticket episode.');

// If Ticket creation succeeds but Item_Ticket fails, later polls retry only the relation.
$linkShouldFail = true;
$printerTwo = ['id' => 2, 'name' => 'Printer Two', 'ip_address' => '10.10.1.21'];
$expectedTicketPercentage = 10;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 2, 'Second printer should create one separate ticket.');
alert_check($itemTicketAttempts === 2, 'The first Item_Ticket attempt for printer two should be made once.');
alert_check(($result['results'][0]['status'] ?? '') === 'created_link_pending', 'A failed Item_Ticket must be reported as pending.');
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(9), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$retryRelationSequence = array_values(array_map(
    static fn (array $call): string => $call['method'],
    array_filter($requestLog, static fn (array $call): bool => str_contains($call['url'], '/Item_Ticket/'))
));
alert_check($retryRelationSequence === ['GET', 'POST', 'GET'], 'A failed association must be retried only after a missing-relation GET and verified by a final GET.');
alert_check($ticketCreates === 2, 'Retrying an association must never create a second Ticket.');
alert_check($itemTicketAttempts === 3, 'A failed Item_Ticket must be retried only after GET confirms that the relation is absent.');
alert_check(($result['results'][0]['status'] ?? '') === 'already_created_linked', 'A later poll should retry and complete only the Item_Ticket relation.');
alert_check(($result['writes'][0]['verified_by_readback'] ?? false) === true, 'A retried Item_Ticket relation must also be verified by GET.');

// Once the replaced toner recovers above hysteresis, its own open ticket must close.
$ticketStatus = 2;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$row = app_glpi_consumable_alert_state($db, 1, app_glpi_consumable_alert_key($supply(10)[0]));
alert_check(is_array($row) && (int) $row['is_low'] === 0, 'Recovery above hysteresis should rearm the alert.');
$closeCalls = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'PUT' && preg_match('~/Ticket/\\d+$~', $call['url']) === 1));
alert_check(count($closeCalls) === 1, 'Recovering the tracked consumable must close exactly its associated GLPI ticket.');
$followupPostCalls = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/ITILFollowup/')));
alert_check(count($followupPostCalls) === 1, 'The recovery flow must add one follow-up before closing the ticket.');
$followupCallIndex = array_search($followupPostCalls[0], $requestLog, true);
$closeCallIndex = array_search($closeCalls[0], $requestLog, true);
alert_check(is_int($followupCallIndex) && is_int($closeCallIndex) && $followupCallIndex < $closeCallIndex, 'The public installation follow-up must be posted before the ticket close PUT.');
$savedFollowups = array_values(array_filter($ticketFollowups, static fn (array $row): bool => (int) ($row['items_id'] ?? 0) === 100));
alert_check(count($savedFollowups) === 1 && str_contains($savedFollowups[0]['content'], 'Black Toner Cartridge') && str_contains($savedFollowups[0]['content'], '<strong>30 %</strong>'), 'The public follow-up must record the installed consumable and the measured current percentage.');
$closeWrite = array_values(array_filter(
    $result['writes'] ?? [],
    static fn (array $write): bool => ($write['method'] ?? '') === 'PUT'
        && ($write['resource'] ?? '') === 'Ticket/100'
        && (int) ($write['fields']['status'] ?? 0) === 6
        && !empty($write['verified_by_readback'])
));
alert_check(count($closeWrite) === 1, 'The verified ticket close must be included in the sync write report.');
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_closed', 'Recovery result must report the closed ticket state.');

// A technician may reopen a ticket after the automatic close. A later healthy
// sync must not issue another PUT or silently override that human decision.
$ticketStatus = 2;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(99), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$repeatCloseCalls = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'PUT' && preg_match('~/Ticket/\\d+$~', $call['url']) === 1));
$repeatTicketReads = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'GET' && preg_match('~/Ticket/\\d+$~', $call['url']) === 1));
alert_check($repeatCloseCalls === [], 'A reopened ticket must not be closed again on a later healthy sync.');
alert_check($repeatTicketReads === [], 'A previously recovered episode must not query or modify its ticket on every healthy sync.');
$repeatFollowupPosts = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/ITILFollowup/')));
alert_check($repeatFollowupPosts === [] && count($savedFollowups) === 1, 'A finalized recovery must not add a duplicate follow-up on later healthy syncs.');

// Real production case (2026-12-23): Canon imageFORCE 1643/P, T06 Black
// at 99% with an old "recovered" row and native GLPI ticket #1597 still open.
// The row has no saved asset binding, but GLPI's existing exact Item_Ticket
// relation proves that this ticket belongs to Printer #7.
$recoveredKey = app_glpi_consumable_alert_key($supply(10)[0]);
$realRecoveredTicketId = 1597;
$itemTicketRelations[] = [
    'id' => 15970,
    'tickets_id' => $realRecoveredTicketId,
    'itemtype' => 'Printer',
    'items_id' => 7,
];
app_glpi_store_consumable_alert_state(
    $db, 2, $recoveredKey, 'Canon Toner T06 Black', 99, 15, false,
    $realRecoveredTicketId, true, 'recovered', '', gmdate('Y-m-d H:i:s'),
    gmdate('Y-m-d H:i:s'), false, null
);
// The upsert intentionally preserves a known asset when passed NULL. Reset the
// row explicitly to reproduce a schema-013-era unbound historical record.
$retroactiveReset = $db->prepare('UPDATE glpi_consumable_alert_state SET glpi_printer_id = NULL WHERE printer_id = :printer_id AND consumable_key = :consumable_key');
$retroactiveReset->execute([':printer_id' => 2, ':consumable_key' => $recoveredKey]);
$ticketStatus = 2;
$requestLog = [];
$result = app_glpi_process_consumable_alerts(
    $db, $config, $supply(99), $printerData, $printerTwo, 2, 7,
    'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport
);
$retroactivePuts = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'PUT'
        && str_ends_with($call['url'], '/Ticket/' . $realRecoveredTicketId)
));
$retroactiveLinks = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'POST'
        && str_ends_with($call['url'], '/Item_Ticket/')
));
alert_check(
    count($retroactivePuts) === 1,
    'An old recovered ticket that is still open must be closed retroactively when SNMP shows 99% remaining; result='
        . json_encode($result, JSON_UNESCAPED_SLASHES)
        . '; row=' . json_encode(app_glpi_consumable_alert_state($db, 2, $recoveredKey), JSON_UNESCAPED_SLASHES)
        . '; calls=' . json_encode($requestLog, JSON_UNESCAPED_SLASHES)
);
alert_check($retroactiveLinks === [], 'The existing exact Item_Ticket relation must be reused; no duplicate relation should be posted.');
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_closed', 'The historical recovered Canon T06 case must report a verified closed ticket.');
$realRecoveredState = app_glpi_consumable_alert_state($db, 2, $recoveredKey);
alert_check(is_array($realRecoveredState)
    && (int) ($realRecoveredState['glpi_printer_id'] ?? 0) === 7
    && (int) ($realRecoveredState['glpi_ticket_id'] ?? 0) === $realRecoveredTicketId,
    'A verified legacy relation must bind the historical episode to the exact current GLPI Printer and preserve ticket #1597.');

// Once the retroactive close is verified, a later technician reopen must be
// respected; healthy polls never issue another close for the same episode.
$ticketStatus = 2;
$requestLog = [];
$result = app_glpi_process_consumable_alerts(
    $db, $config, $supply(99), $printerData, $printerTwo, 2, 7,
    'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport
);
$retroactiveRepeatWrites = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'PUT'
        && preg_match('~/Ticket/\\d+$~', $call['url']) === 1
));
$retroactiveRepeatReads = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'GET'
        && preg_match('~/Ticket/\\d+$~', $call['url']) === 1
));
alert_check($retroactiveRepeatWrites === [] && $retroactiveRepeatReads === [], 'A technician reopening a retroactively closed ticket must not be overridden on later healthy syncs.');

// An unbound historical ticket without an exact Item_Ticket relation is not safe
// to attach automatically. Keep it visible as pending for manual verification.
$unboundSupply = [[
    'index' => '8.1.1',
    'type' => 3,
    'class' => 3,
    'description' => 'Legacy Unbound Toner',
    'colorant' => 'black',
    'percentage' => 99,
]];
$unboundKey = app_glpi_consumable_alert_key($unboundSupply[0]);
$unboundTicketId = 1776;
app_glpi_store_consumable_alert_state(
    $db, 2, $unboundKey, 'Legacy Unbound Toner', 99, 15, false,
    $unboundTicketId, false, 'recovered', '', gmdate('Y-m-d H:i:s'),
    gmdate('Y-m-d H:i:s'), false, null
);
$ticketStatus = 2;
$requestLog = [];
$result = app_glpi_process_consumable_alerts(
    $db, $config, $unboundSupply, $printerData, $printerTwo, 2, 56,
    'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport
);
$unsafeUnboundWrites = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'PUT'
        || ($call['method'] === 'POST' && str_ends_with($call['url'], '/Item_Ticket/'))
));
$unboundState = app_glpi_consumable_alert_state($db, 2, $unboundKey);
alert_check($unsafeUnboundWrites === [], 'An unbound historical ticket without a verified exact relation must not be closed or linked to a possibly different asset.');
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_link_pending', 'An unbound historical ticket without an exact relation must remain visibly pending.');
alert_check(is_array($unboundState) && ($unboundState['glpi_printer_id'] ?? null) === null, 'A blocked unbound historical episode must not acquire an unverified GLPI asset binding.');

// A changed GLPI asset must not inherit a previous asset's ticket ID or association.
app_glpi_store_consumable_alert_state(
    $db, 2, $recoveredKey, 'Black Toner Cartridge', 90, 15, false,
    1771, true, 'recovered', '', gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), false, 55
);
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(90), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$mismatchPuts = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'PUT' && preg_match('~/Ticket/\\d+$~', $call['url']) === 1));
$mismatchLinks = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/Item_Ticket/')));
$mismatchState = app_glpi_consumable_alert_state($db, 2, $recoveredKey);
alert_check($mismatchPuts === [] && $mismatchLinks === [], 'A new GLPI asset mapping must not close or relink the previous asset ticket.');
alert_check(is_array($mismatchState) && (int) ($mismatchState['glpi_printer_id'] ?? 0) === 56 && empty($mismatchState['glpi_ticket_id']), 'Asset mismatch recovery must clear the old ticket ID and bind the new GLPI asset.');

// A failed close is persisted and retried on the next ordinary healthy sync.
$retryTicketId = 1772;
$itemTicketRelations[] = ['id' => 17720, 'tickets_id' => $retryTicketId, 'itemtype' => 'Printer', 'items_id' => 56];
app_glpi_store_consumable_alert_state(
    $db, 2, $recoveredKey, 'Black Toner Cartridge', 10, 15, true,
    $retryTicketId, true, 'created_linked', '', gmdate('Y-m-d H:i:s'), null, false, 56
);
$ticketStatus = 2;
$ticketPutShouldFail = true;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$pendingState = app_glpi_consumable_alert_state($db, 2, $recoveredKey);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_close_pending', 'A rejected close must be reported as pending; result=' . json_encode($result, JSON_UNESCAPED_SLASHES) . '; state=' . json_encode($pendingState, JSON_UNESCAPED_SLASHES) . '; calls=' . json_encode($requestLog, JSON_UNESCAPED_SLASHES));
alert_check(is_array($pendingState) && ($pendingState['status'] ?? '') === 'recovered_ticket_close_pending', 'A rejected close must persist the retryable pending state.');
alert_check((int) ($result['failures'] ?? 0) === 1, 'A failed close due on the recovery transition must count as a failure.');
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(20), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_closed', 'A pending close must retry when the reading is above the alert trigger even if it is still below the recovery threshold.');
$retryCloseCalls = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'PUT' && preg_match('~/Ticket/\\d+$~', $call['url']) === 1));
alert_check(count($retryCloseCalls) === 1, 'A pending close must be retried exactly once on the next sync.');

// A successful PUT response is not enough: a GET that still reports an open
// ticket must leave a pending state that can be retried.
$verifyTicketId = 1773;
$itemTicketRelations[] = ['id' => 17730, 'tickets_id' => $verifyTicketId, 'itemtype' => 'Printer', 'items_id' => 56];
app_glpi_store_consumable_alert_state(
    $db, 2, $recoveredKey, 'Black Toner Cartridge', 10, 15, true,
    $verifyTicketId, true, 'created_linked', '', gmdate('Y-m-d H:i:s'), null, false, 56
);
$ticketStatus = 2;
$ticketPutAfterStatus = 2;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_close_pending', 'A read-back that does not show status 6 must remain pending.');
$ticketPutAfterStatus = null;
$ticketStatus = 2;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(35), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_closed', 'A close whose first read-back failed must be retryable and eventually verified.');

// A transport exception may happen after GLPI committed the PUT; read-back must
// discover the closed status and avoid a false failed-sync result.
$ambiguousTicketId = 1774;
$itemTicketRelations[] = ['id' => 17740, 'tickets_id' => $ambiguousTicketId, 'itemtype' => 'Printer', 'items_id' => 56];
app_glpi_store_consumable_alert_state(
    $db, 2, $recoveredKey, 'Black Toner Cartridge', 10, 15, true,
    $ambiguousTicketId, true, 'created_linked', '', gmdate('Y-m-d H:i:s'), null, false, 56
);
$ticketStatus = 2;
$ticketPutThrowsAfterApply = true;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_closed', 'A PUT transport exception followed by GET status 6 must be reported as a verified close.');
alert_check((int) ($result['failures'] ?? 0) === 0, 'A PUT committed remotely before a transport exception must not remain a failed sync.');

// A solved ticket (5) is not reported as closed (6), and a foreign relation on
// an already terminal ticket must not create a recurring failure.
$solvedTicketId = 1775;
$itemTicketRelations[] = ['id' => 17750, 'tickets_id' => $solvedTicketId, 'itemtype' => 'Printer', 'items_id' => 999];
app_glpi_store_consumable_alert_state(
    $db, 2, $recoveredKey, 'Black Toner Cartridge', 10, 15, true,
    $solvedTicketId, true, 'created_linked', '', gmdate('Y-m-d H:i:s'), null, false, 56
);
$ticketStatus = 5;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$solvedPutCalls = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'PUT' && preg_match('~/Ticket/\\d+$~', $call['url']) === 1));
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_solved', 'A status-5 ticket must be classified as solved, not closed.');
alert_check($solvedPutCalls === [] && (int) ($result['failures'] ?? 0) === 0, 'An already solved ticket must not be modified or fail because of an unrelated Item_Ticket link.');

// A technician may solve the ticket after the first GET but before the close
// helper's final read. The fresh read must respect that saved status.
$concurrentTicketId = 1778;
$itemTicketRelations[] = ['id' => 17780, 'tickets_id' => $concurrentTicketId, 'itemtype' => 'Printer', 'items_id' => 56];
app_glpi_store_consumable_alert_state(
    $db, 2, $recoveredKey, 'Black Toner Cartridge', 10, 15, true,
    $concurrentTicketId, true, 'created_linked', '', gmdate('Y-m-d H:i:s'), null, false, 56
);
$ticketStatus = 2;
$ticketStatusAfterRelationRead = 5;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$concurrentPuts = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'PUT' && str_ends_with($call['url'], '/Ticket/' . $concurrentTicketId)
));
$concurrentTicketReads = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'GET' && str_ends_with($call['url'], '/Ticket/' . $concurrentTicketId)
));
alert_check($concurrentPuts === [], 'A ticket solved after its first GET but before the final pre-close GET must not be overwritten to status 6.');
alert_check(count($concurrentTicketReads) >= 2, 'The close flow must re-read the Ticket immediately before the PUT.');
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_solved', 'The concurrent technician update must be recorded as solved, not closed.');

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


// RFC 3805: prtMarkerSuppliesClass=4 denotes a receptacle, and
// prtMarkerSuppliesLevel reports the free space remaining in that receptacle.
// This rule is manufacturer/model independent and must override stale labels.
$receptacleSemantics = app_snmp_supply_percentage_semantics(4);
alert_check(
    app_snmp_supply_class_label(4) === 'Receptáculo (espacio libre)',
    'Class-4 label must describe free-space semantics without implying that 100% means full.'
);
alert_check(
    ($receptacleSemantics['direction'] ?? '') === 'remaining'
        && ($receptacleSemantics['label'] ?? '') === 'Espacio libre restante'
        && ($receptacleSemantics['semantics'] ?? '') === 'remaining_space',
    'Every class-4 supply must expose remaining free space semantics according to RFC 3805.'
);
$otherManufacturerSemantics = app_snmp_supply_percentage_semantics(4);
alert_check($otherManufacturerSemantics === $receptacleSemantics, 'Class-4 receptacle semantics must not depend on manufacturer or model.');
$consumedSupplySemantics = app_snmp_supply_percentage_semantics(3);
alert_check(
    ($consumedSupplySemantics['direction'] ?? '') === 'remaining'
        && ($consumedSupplySemantics['label'] ?? '') === 'Vida restante',
    'Consumed supplies must retain remaining-life semantics.'
);

$wasteSupply = static fn (int $percentage): array => [[
    'index' => '2.1.1',
    'type' => 4,
    'class' => 4,
    'description' => 'Waste Toner Container',
    'percentage' => $percentage,
    // Simulate stale/vendor-specific metadata: class 4 must take precedence.
    'percentage_direction' => 'filled',
    'percentage_label' => 'Nivel de llenado',
    'percentage_semantics' => 'filled',
]];
$printerThree = ['id' => 3, 'name' => 'Printer Three', 'ip_address' => '10.10.1.22'];
$result = app_glpi_process_consumable_alerts($db, $config, $wasteSupply(84), $printerData, $printerThree, 3, 57, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 3, 'A class-4 receptacle with 84% free space must not trigger a 15%-remaining alert.');
$expectedTicketPercentage = 15;
$expectedTicketThreshold = 15;
$result = app_glpi_process_consumable_alerts($db, $config, $wasteSupply(15), $printerData, $printerThree, 3, 57, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 4, 'A class-4 receptacle at 15% free space must trigger one ticket.');
$class4ActiveState = app_glpi_consumable_alert_state($db, 3, app_glpi_consumable_alert_key($wasteSupply(15)[0]));
alert_check(
    is_array($class4ActiveState) && (int) ($class4ActiveState['glpi_ticket_id'] ?? 0) > 0,
    'Class-4 threshold crossing must persist the created GLPI ticket ID and state; result=' . json_encode($result, JSON_UNESCAPED_SLASHES) . '; state=' . json_encode($class4ActiveState, JSON_UNESCAPED_SLASHES)
);
$class4Results = array_values(array_filter(
    $result['results'],
    static fn (array $item): bool => ($item['consumable'] ?? '') === 'Waste Toner Container'
));
$class4Result = $class4Results[0] ?? [];
alert_check($class4Results !== [], 'The class-four waste-toner consumable must be represented in alert results.');
alert_check(($class4Result['percentage_label'] ?? '') === 'Espacio libre restante', 'Class-4 result must use remaining-space label.');
alert_check((int) ($class4Result['threshold'] ?? 0) === 15, 'Class-4 receptacle threshold must use the configured 15% remaining value.');

$ticketStatus = 2;
$result = app_glpi_process_consumable_alerts($db, $config, $wasteSupply(100), $printerData, $printerThree, 3, 57, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_closed', 'A 100%-free class-4 receptacle reading must rearm the alert and close its tracked ticket; result=' . json_encode($result, JSON_UNESCAPED_SLASHES) . '; state=' . json_encode(app_glpi_consumable_alert_state($db, 3, app_glpi_consumable_alert_key($wasteSupply(15)[0])), JSON_UNESCAPED_SLASHES) . '; calls=' . json_encode($requestLog, JSON_UNESCAPED_SLASHES));
alert_check($ticketCreates === 4, 'A healthy 100%-free receptacle must not create another ticket.');

// Simulate an old version's false alert at 100%: the previous build stored
// class-4 as 100%-full. The corrected semantics must recover it and repair the
// old ticket's association without creating a duplicate ticket.
$canonWasteSupply = static fn (int $percentage): array => [[
    'index' => '1.5',
    'type' => 4,
    'class' => 4,
    'description' => 'Waste Toner',
    'percentage' => $percentage,
    'percentage_direction' => 'filled',
    'percentage_label' => 'Nivel de llenado',
    'percentage_semantics' => 'filled',
]];
$canonPrinter = ['id' => 5, 'name' => 'Canon MF1538C II', 'ip_address' => '10.10.1.24'];
$legacyTicketId = 1591;
$legacySupply = $canonWasteSupply(100)[0];
app_glpi_store_consumable_alert_state(
    $db,
    5,
    app_glpi_consumable_alert_key($legacySupply),
    'Waste Toner',
    100,
    85,
    true,
    $legacyTicketId,
    true,
    'created_linked',
    'Legacy class-4 fill-percentage interpretation',
    gmdate('Y-m-d H:i:s'),
    null,
    false,
    59
);
$itemTicketRelations = array_values(array_filter(
    $itemTicketRelations,
    static fn (array $row): bool => (int) ($row['tickets_id'] ?? 0) !== $legacyTicketId
));
$itemTicketCountBeforeRecovery = $itemTicketCreates;
$ticketCountBeforeRecovery = $ticketCreates;
$ticketStatus = 2; // the legacy ticket is still open when the recovered supply is processed.
$result = app_glpi_process_consumable_alerts($db, $config, $canonWasteSupply(100), $printerData, $canonPrinter, 5, 59, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === $ticketCountBeforeRecovery, 'Correcting the class-4 interpretation at 100% remaining must not create another ticket.');
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_closed', 'A legacy false 100%-full alert must rearm and close its tracked ticket at 100% free space.');
alert_check($itemTicketCreates === $itemTicketCountBeforeRecovery + 1, 'Recovery must repair a legacy ticket relation that is missing in GLPI.');
alert_check(($result['writes'][0]['verified_by_readback'] ?? false) === true, 'A repaired legacy ticket relation must be confirmed by GET.');
alert_check(
    count(array_filter($result['writes'] ?? [], static fn (array $write): bool => ($write['resource'] ?? '') === 'Ticket/' . $legacyTicketId && ($write['fields']['status'] ?? null) === 6 && !empty($write['verified_by_readback']))) === 1,
    'A legacy recovered alert must close only its verified historical ticket.'
);
$canonState = app_glpi_consumable_alert_state($db, 5, app_glpi_consumable_alert_key($legacySupply));
alert_check(is_array($canonState) && (int) $canonState['is_low'] === 0, 'Correcting class-4 direction must clear the false active-alert state without deleting its ticket.');
$result = app_glpi_process_consumable_alerts($db, $config, $canonWasteSupply(15), $printerData, $canonPrinter, 5, 59, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['direction'] ?? '') === 'remaining' && (int) ($result['results'][0]['threshold'] ?? 0) === 15, 'Canon class-4 waste-toner alert must use the same 15% remaining threshold as all receptacles.');
alert_check(str_contains((string) ($result['results'][0]['message'] ?? ''), 'Ticket'), 'A 15%-remaining Canon waste-toner reading must create/reuse its demand ticket after the false alert is rearmed.');

$otherClassWasteType = [[
    'index' => '2.1.2',
    'type' => 4,
    'class' => 3,
    'description' => 'Waste Toner Type, but consumed-class row',
    'percentage' => 10,
]];
$expectedTicketPercentage = 10;
$expectedTicketThreshold = 15;
$result = app_glpi_process_consumable_alerts($db, $config, $otherClassWasteType, $printerData, $printerThree, 3, 57, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === 6, 'Supply type 4 must not change remaining-life semantics when the class is not receptacleThatIsFilled.');
alert_check(($result['results'][0]['direction'] ?? '') === 'remaining', 'Only the MIB supply class, not its separate type value, determines fill direction.');

// Activation is capped at 99%; a recovery level of 100% remains valid.
$threshold100Db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$threshold100Db->exec('PRAGMA foreign_keys = ON');
$threshold100Db->exec('CREATE TABLE printers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
$threshold100Db->exec("INSERT INTO printers (id, name) VALUES (6, 'Threshold Ninety-Nine')");
$threshold100Db->exec(<<<'SQL'
    CREATE TABLE glpi_sync_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        printer_id INTEGER NULL,
        success INTEGER NOT NULL,
        result_json TEXT NOT NULL,
        created_at TEXT NOT NULL
    )
SQL);
$migration['up']($threshold100Db);
$identityMigration['up']($threshold100Db);
$assetBindingMigration['up']($threshold100Db);
$expectedTicketPercentage = 99;
$expectedTicketThreshold = 99;
$ticketStatus = 2;
$requestLog = [];
$before99 = $ticketCreates;
$result99 = app_glpi_process_consumable_alerts($threshold100Db, $threshold100Config, $supply(99), $printerData, ['id' => 6, 'name' => 'Threshold Ninety-Nine'], 6, 60, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$threshold99TicketId = (int) ($result99['results'][0]['ticket_id'] ?? 0);
alert_check($ticketCreates === $before99 + 1 && $threshold99TicketId > 0, 'A 99% activation threshold must create a ticket at 99% remaining.');
$requestLog = [];
$expectedTicketPercentage = 100;
$result100Recovery = app_glpi_process_consumable_alerts($threshold100Db, $threshold100Config, $supply(100), $printerData, ['id' => 6, 'name' => 'Threshold Ninety-Nine'], 6, 60, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$threshold99CloseCalls = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'PUT' && str_ends_with($call['url'], '/Ticket/' . $threshold99TicketId)));
alert_check(count($threshold99CloseCalls) === 1 && ($result100Recovery['results'][0]['status'] ?? '') === 'recovered_ticket_closed', 'A 100% recovery threshold must close the ticket created under a 99% activation threshold.');

// Legacy migration rows have no glpi_printer_id. Keep an ambiguous creation
// marker active and never POST another Ticket just because migration 013 bound
// no asset ID to that historical row.
$legacyKey = app_glpi_consumable_alert_key($supply(10)[0]);
app_glpi_store_consumable_alert_state(
    $db, 1, $legacyKey, 'Black Toner Cartridge', 10, 15, true,
    null, false, 'creation_uncertain', 'Previous Ticket POST outcome was ambiguous',
    '2026-12-15 09:00:00', null, false, null
);
// Simulate the exact pre-migration row. The normal upsert intentionally
// preserves a known ticket ID when passed null, so seed this legacy snapshot
// directly instead of inheriting a ticket created by earlier test cases.
$legacyReset = $db->prepare("UPDATE glpi_consumable_alert_state
    SET glpi_printer_id = NULL, glpi_ticket_id = NULL, glpi_ticket_linked = 0,
        status = 'creation_uncertain', last_error = 'Previous Ticket POST outcome was ambiguous'
    WHERE printer_id = :printer_id AND consumable_key = :consumable_key");
$legacyReset->execute([':printer_id' => 1, ':consumable_key' => $legacyKey]);
$beforeLegacyTicket = $ticketCreates;
$legacyResult = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $sourcePrinter, 1, 55, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === $beforeLegacyTicket, 'An unbound legacy ambiguous creation marker must not create a duplicate GLPI ticket.');
alert_check(($legacyResult['results'][0]['status'] ?? '') === 'creation_not_verified', 'An unbound ambiguous legacy episode must remain visible and blocked pending verification; result=' . json_encode($legacyResult['results'] ?? null) . ', state=' . json_encode(app_glpi_consumable_alert_state($db, 1, $legacyKey)));
$legacyAdopted = app_glpi_consumable_alert_state($db, 1, $legacyKey);
alert_check(is_array($legacyAdopted) && (int) ($legacyAdopted['glpi_printer_id'] ?? 0) === 55, 'The legacy alert episode should be bound to the current GLPI asset without losing its creation marker.');

// An old schema-010 episode with a ticket ID and an exact existing link
// must be adopted after schema 013 without creating a replacement ticket.
$legacyLinkedSupply = $supply(10)[0];
$legacyLinkedKey = app_glpi_consumable_alert_key($legacyLinkedSupply);
$legacyLinkedTicket = 1666;
$itemTicketRelations[] = ['id' => 16660, 'tickets_id' => $legacyLinkedTicket, 'itemtype' => 'Printer', 'items_id' => 55];
app_glpi_store_consumable_alert_state(
    $db, 1, $legacyLinkedKey, 'Black Toner Cartridge', 10, 15, true,
    $legacyLinkedTicket, true, 'created_linked', 'Legacy state before asset binding',
    '2026-12-15 10:00:00', null, false, null
);
$db->exec("UPDATE glpi_consumable_alert_state SET glpi_printer_id = NULL WHERE printer_id = 1 AND consumable_key = " . $db->quote($legacyLinkedKey));
// This historical ticket is deliberately open; preceding scenarios exercise terminal states.
$ticketStatus = 2;
$beforeLegacyLinkedTickets = $ticketCreates;
$beforeLegacyLinkedRelations = $itemTicketCreates;
$legacyLinkedResult = app_glpi_process_consumable_alerts(
    $db, $config, $supply(10), $printerData, $sourcePrinter, 1, 55,
    'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport
);
alert_check($ticketCreates === $beforeLegacyLinkedTickets, 'Adopting a legacy ticket already linked to the same printer must not create a second Ticket.');
alert_check($itemTicketCreates === $beforeLegacyLinkedRelations, 'Adopting a legacy exact relation must not POST Item_Ticket again.');
alert_check(($legacyLinkedResult['results'][0]['status'] ?? '') === 'already_created_linked', 'A legacy ticket with a verified exact relation must become the active alert episode.');
$legacyLinkedState = app_glpi_consumable_alert_state($db, 1, $legacyLinkedKey);
alert_check(is_array($legacyLinkedState) && (int) ($legacyLinkedState['glpi_printer_id'] ?? 0) === 55
    && (int) ($legacyLinkedState['glpi_ticket_id'] ?? 0) === $legacyLinkedTicket,
    'Adoption must persist both the exact GLPI asset binding and the original ticket ID.');

// An unbound legacy active-low ticket with no existing exact relation must never
// be attached to the newly mapped asset during adoption.
$legacyUnlinkedSupply = [[
    'index' => '7.1.9',
    'type' => 3,
    'class' => 3,
    'description' => 'Legacy Unlinked Toner',
    'colorant' => 'black',
    'percentage' => 10,
]];
$legacyUnlinkedKey = app_glpi_consumable_alert_key($legacyUnlinkedSupply[0]);
$legacyUnlinkedTicket = 1888;
app_glpi_store_consumable_alert_state(
    $db, 2, $legacyUnlinkedKey, 'Legacy Unlinked Toner', 10, 15, true,
    $legacyUnlinkedTicket, false, 'created_link_pending', 'Legacy relation not verified',
    '2026-12-15 11:00:00', null, false, null
);
$db->exec('UPDATE glpi_consumable_alert_state SET glpi_ticket_linked = 1 WHERE printer_id = 2 AND consumable_key = ' . $db->quote($legacyUnlinkedKey));
$db->exec('UPDATE glpi_consumable_alert_state SET glpi_printer_id = NULL WHERE printer_id = 2 AND consumable_key = ' . $db->quote($legacyUnlinkedKey));
$ticketStatus = 2;
$requestLog = [];
$result = app_glpi_process_consumable_alerts(
    $db, $config, $legacyUnlinkedSupply, $printerData, $printerTwo, 2, 56,
    'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport
);
$unsafeLegacyAdoptionWrites = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'PUT'
        || ($call['method'] === 'POST' && str_ends_with($call['url'], '/Item_Ticket/'))
));
$legacyUnlinkedState = app_glpi_consumable_alert_state($db, 2, $legacyUnlinkedKey);
alert_check($unsafeLegacyAdoptionWrites === [], 'An unbound low-alert legacy ticket without an exact relation must not be closed or linked to the current asset.');
alert_check(($result['results'][0]['status'] ?? '') === 'existing_ticket_link_pending', 'An unbound low-alert legacy ticket without an exact relation must remain visibly pending.');
alert_check(is_array($legacyUnlinkedState) && ($legacyUnlinkedState['glpi_printer_id'] ?? null) === null, 'Read-only legacy adoption must preserve the unknown original asset binding.');

// A solved unbound legacy ticket must not produce a duplicate while the
// same consumable episode remains low; a new ticket is allowed only after recovery.
$legacySolvedSupply = [[
    'index' => '7.1.10',
    'type' => 3,
    'class' => 3,
    'description' => 'Legacy Solved Toner',
    'colorant' => 'black',
    'percentage' => 10,
]];
$legacySolvedKey = app_glpi_consumable_alert_key($legacySolvedSupply[0]);
$legacySolvedTicket = 1890;
app_glpi_store_consumable_alert_state(
    $db, 2, $legacySolvedKey, 'Legacy Solved Toner', 10, 15, true,
    $legacySolvedTicket, false, 'created_linked', '', '2026-12-15 12:00:00', null, false, null
);
$db->exec('UPDATE glpi_consumable_alert_state SET glpi_printer_id = NULL WHERE printer_id = 2 AND consumable_key = ' . $db->quote($legacySolvedKey));
$ticketStatus = 5;
$requestLog = [];
$beforeSolvedLegacyTickets = $ticketCreates;
$result = app_glpi_process_consumable_alerts($db, $config, $legacySolvedSupply, $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$legacySolvedPosts = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/Ticket/')));
$legacySolvedState = app_glpi_consumable_alert_state($db, 2, $legacySolvedKey);
alert_check($ticketCreates === $beforeSolvedLegacyTickets && $legacySolvedPosts === [], 'A solved unbound legacy ticket must not create a duplicate while the current episode remains low.');
alert_check(is_array($legacySolvedState) && (int) $legacySolvedState['is_low'] === 1 && ($legacySolvedState['glpi_ticket_id'] ?? null) === null && ($legacySolvedState['status'] ?? '') === 'legacy_ticket_solved', 'The old ticket reference must clear while the local episode remains active.');
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $legacySolvedSupply, $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$legacySolvedRepeatPosts = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/Ticket/')));
alert_check($ticketCreates === $beforeSolvedLegacyTickets && $legacySolvedRepeatPosts === [], 'Repeated low readings must not create duplicate tickets for the terminal legacy episode.');
$legacySolvedInBand = $legacySolvedSupply;
$legacySolvedInBand[0]['percentage'] = 20;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $legacySolvedInBand, $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$legacySolvedState = app_glpi_consumable_alert_state($db, 2, $legacySolvedKey);
$bandPosts = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/Ticket/')));
alert_check($bandPosts === [] && is_array($legacySolvedState) && (int) $legacySolvedState['is_low'] === 1 && ($legacySolvedState['glpi_ticket_id'] ?? null) === null && ($legacySolvedState['status'] ?? '') === 'legacy_ticket_solved', 'The legacy solved episode must remain active without a ticket throughout the hysteresis band.');
$legacySolvedAtRecovery = $legacySolvedSupply;
$legacySolvedAtRecovery[0]['percentage'] = 25;
$requestLog = [];
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $legacySolvedAtRecovery, $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$legacySolvedState = app_glpi_consumable_alert_state($db, 2, $legacySolvedKey);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered' && is_array($legacySolvedState) && (int) $legacySolvedState['is_low'] === 0, 'The terminal legacy episode must rearm after the recovery threshold is reached.');
$expectedTicketPercentage = 10;
$expectedTicketThreshold = 15;
$result = app_glpi_process_consumable_alerts($db, $config, $legacySolvedSupply, $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === $beforeSolvedLegacyTickets + 1 && ($result['results'][0]['status'] ?? '') === 'created_linked', 'A new low episode after recovery may create one new ticket.');

// A recovered unbound legacy ticket with no exact relation is a manual-review
// warning, not a recurring technical failure when GLPI successfully confirms absence.
$legacyRecoveredSupply = [[
    'index' => '7.1.11',
    'type' => 3,
    'class' => 3,
    'description' => 'Legacy Recovered Toner',
    'colorant' => 'black',
    'percentage' => 30,
]];
$legacyRecoveredKey = app_glpi_consumable_alert_key($legacyRecoveredSupply[0]);
$legacyRecoveredTicket = 1891;
app_glpi_store_consumable_alert_state(
    $db, 2, $legacyRecoveredKey, 'Legacy Recovered Toner', 30, 15, false,
    $legacyRecoveredTicket, false, 'recovered', '', '2026-12-15 13:00:00', '2026-12-15 13:30:00', false, null
);
$db->exec('UPDATE glpi_consumable_alert_state SET glpi_printer_id = NULL WHERE printer_id = 2 AND consumable_key = ' . $db->quote($legacyRecoveredKey));
$ticketStatus = 2;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $legacyRecoveredSupply, $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_link_pending' && (int) ($result['failures'] ?? -1) === 0, 'A successful GLPI read confirming no exact legacy relation must remain pending without incrementing failures.');
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $legacyRecoveredSupply, $printerData, $printerTwo, 2, 56, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_link_pending' && (int) ($result['failures'] ?? -1) === 0, 'Repeated manual-review warnings must not become recurring technical failures.');


// A definitive 4xx rejection can be retried on the next ordinary sync after permissions are fixed.
$expectedTicketPercentage = 10;
$expectedTicketThreshold = 15;
$printerFour = ['id' => 4, 'name' => 'Printer Four', 'ip_address' => '10.10.1.23'];
$ticketsBeforeRetryScenario = $ticketCreates;
$ticketShouldFail = true;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerFour, 4, 58, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'creation_rejected_retryable', 'A definite GLPI 4xx rejection must be marked retryable.');
$retryState = app_glpi_consumable_alert_state($db, 4, app_glpi_consumable_alert_key($supply(10)[0]));
alert_check(is_array($retryState) && (int) $retryState['is_low'] === 0, 'A definite 4xx rejection must rearm the state for the next sync.');
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerFour, 4, 58, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'created_linked', 'A later sync must retry and create the ticket after the rejection is cleared.');
alert_check($ticketCreates === $ticketsBeforeRetryScenario + 1, 'The retry must create exactly one successful ticket after the separate class test.');

// A failed follow-up keeps the ticket open. A later retry writes the note,
// verifies it and only then closes the original ticket, without duplicating it.
$printerSeven = ['id' => 7, 'name' => 'Printer Seven', 'ip_address' => '10.10.1.27'];
$expectedTicketPercentage = 10;
$expectedTicketThreshold = 15;
$beforeFollowupRetryCreates = $ticketCreates;
$followupRetryTicketId = $nextTicketId;
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerSeven, 7, 61, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check($ticketCreates === $beforeFollowupRetryCreates + 1, 'The follow-up retry scenario must create one normal low-consumable ticket.');
$followupShouldFail = true;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $printerSeven, 7, 61, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$pendingFollowupState = app_glpi_consumable_alert_state($db, 7, app_glpi_consumable_alert_key($supply(10)[0]));
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_followup_pending' && is_array($pendingFollowupState) && ($pendingFollowupState['status'] ?? '') === 'recovered_ticket_followup_pending', 'A rejected follow-up must persist a visible pending state.');
$failedFollowupCloseCalls = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'PUT' && str_ends_with($call['url'], '/Ticket/' . $followupRetryTicketId)));
alert_check($failedFollowupCloseCalls === [] && $ticketStatus === 2, 'A ticket must remain open when the installation follow-up cannot be stored and verified.');
$ticketCreatesBeforeLowEpisode = $ticketCreates;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerSeven, 7, 61, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$lowEpisodeNewTicketPosts = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/Ticket/')));
alert_check(($result['results'][0]['status'] ?? '') === 'reused_existing_ticket' && (int) ($result['results'][0]['ticket_id'] ?? 0) === $followupRetryTicketId && $ticketCreates === $ticketCreatesBeforeLowEpisode && $lowEpisodeNewTicketPosts === [], 'A pending recovery that falls back below threshold must reuse its still-open ticket, not skip processing or create a duplicate.');
alert_check(str_contains((string) ($result['results'][0]['message'] ?? ''), 'Forbidden'), 'Reusing an open ticket during a new low episode must preserve the pending recovery diagnostic.');
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $printerSeven, 7, 61, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$retryFollowupPuts = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'PUT' && str_ends_with($call['url'], '/Ticket/' . $followupRetryTicketId)));
$retryFollowupPosts = array_values(array_filter($requestLog, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/ITILFollowup/')));
$printerSevenFollowups = array_values(array_filter($ticketFollowups, static fn (array $row): bool => (int) ($row['items_id'] ?? 0) === $followupRetryTicketId));
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_closed' && count($retryFollowupPuts) === 1 && count($retryFollowupPosts) === 1 && count($printerSevenFollowups) === 1, 'A retry must create the missing follow-up exactly once and then close the previously open ticket.');
$retryFollowupIndex = array_search($retryFollowupPosts[0], $requestLog, true);
$retryCloseIndex = array_search($retryFollowupPuts[0], $requestLog, true);
alert_check(is_int($retryFollowupIndex) && is_int($retryCloseIndex) && $retryFollowupIndex < $retryCloseIndex, 'The retry must preserve follow-up-before-close ordering.');


// If a close was pending but an operator later closes the ticket, a subsequent
// low episode must detect that terminal state and create a new ticket.
$printerEight = ['id' => 8, 'name' => 'Printer Eight', 'ip_address' => '10.10.1.28'];
$expectedTicketPercentage = 10;
$expectedTicketThreshold = 15;
$ticketStatus = 2;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerEight, 8, 62, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$manuallyClosedPendingTicketId = (int) ($result['results'][0]['ticket_id'] ?? 0);
alert_check($manuallyClosedPendingTicketId > 0, 'The terminal pending scenario must start with a tracked consumable ticket.');
$ticketPutShouldFail = true;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(30), $printerData, $printerEight, 8, 62, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
alert_check(($result['results'][0]['status'] ?? '') === 'recovered_ticket_close_pending',
    'A rejected close must leave a retryable recovered-ticket close state.');
$ticketStatus = 6; // Simulate an operator closing the pending ticket in GLPI.
$createsBeforeTerminalLow = $ticketCreates;
$requestLog = [];
$result = app_glpi_process_consumable_alerts($db, $config, $supply(10), $printerData, $printerEight, 8, 62, 'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport);
$terminalLowTicketPosts = array_values(array_filter($requestLog,
    static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/Ticket/')));
$terminalLowOldTicketPuts = array_values(array_filter($requestLog,
    static fn (array $call): bool => $call['method'] === 'PUT' && str_ends_with($call['url'], '/Ticket/' . $manuallyClosedPendingTicketId)));
alert_check($ticketCreates === $createsBeforeTerminalLow + 1
    && count($terminalLowTicketPosts) === 1
    && ($result['results'][0]['status'] ?? '') === 'created_linked'
    && (int) ($result['results'][0]['ticket_id'] ?? 0) !== $manuallyClosedPendingTicketId
    && $terminalLowOldTicketPuts === [],
    'A pending ticket that became terminal must be cleared before creating the next low-episode ticket.');
$ticketStatus = 2;

// The activation and recovery thresholds are independently adjustable in settings.
$customThresholdConfig = $config;
$customThresholdConfig['consumable_alert_threshold'] = 30;
$customThresholdConfig['consumable_alert_recovery_threshold'] = 60;
$adjustableSupply = static fn (int $percentage): array => [[
    'index' => '9.1.1',
    'type' => 3,
    'class' => 3,
    'description' => 'Adjustable Toner',
    'colorant' => 'black',
    'percentage' => $percentage,
]];
$printerSix = ['id' => 6, 'name' => 'Printer Six', 'ip_address' => '10.10.1.26'];
$expectedTicketPercentage = 20;
$expectedTicketThreshold = 30;
$ticketStatus = 2;
$requestLog = [];
$beforeCustomThresholdTicketCreates = $ticketCreates;
$customThresholdTicketId = $nextTicketId;
$result = app_glpi_process_consumable_alerts(
    $db, $customThresholdConfig, $adjustableSupply(20), $printerData, $printerSix, 6, 60,
    'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport
);
alert_check($ticketCreates === $beforeCustomThresholdTicketCreates + 1, 'A custom 30% alert threshold must create one ticket at 20% remaining.');
alert_check((int) ($result['results'][0]['threshold'] ?? 0) === 30, 'The alert result must expose the configured 30% trigger threshold.');
$requestLog = [];
$result = app_glpi_process_consumable_alerts(
    $db, $customThresholdConfig, $adjustableSupply(45), $printerData, $printerSix, 6, 60,
    'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport
);
$prematureCloseCalls = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'PUT'
        && str_ends_with($call['url'], '/Ticket/' . $customThresholdTicketId)
));
$customActiveState = app_glpi_consumable_alert_state($db, 6, app_glpi_consumable_alert_key($adjustableSupply(20)[0]));
alert_check($prematureCloseCalls === [] && is_array($customActiveState) && (int) $customActiveState['is_low'] === 1, 'A 45% reading must remain active until the independently configured 60% recovery level.');
$requestLog = [];
$result = app_glpi_process_consumable_alerts(
    $db, $customThresholdConfig, $adjustableSupply(60), $printerData, $printerSix, 6, 60,
    'https://glpi.test/api.php/v1', ['Session-Token: test'], $transport
);
$customCloseCalls = array_values(array_filter(
    $requestLog,
    static fn (array $call): bool => $call['method'] === 'PUT'
        && str_ends_with($call['url'], '/Ticket/' . $customThresholdTicketId)
));
alert_check(count($customCloseCalls) === 1 && ($result['results'][0]['status'] ?? '') === 'recovered_ticket_closed', 'The custom 60% recovery threshold must close the tracked ticket exactly when reached.');

fwrite(STDOUT, 'GLPI consumable alert tests passed: ' . $assertions . " assertions.\n");
