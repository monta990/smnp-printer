<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$integration = file_get_contents($root . '/app/integrations.php');
$index = file_get_contents($root . '/public/index.php');
$css = file_get_contents($root . '/public/assets/app.css');
$migrationPath = $root . '/database/migrations/011_glpi_unreachable_alerts.php';
$migration = file_get_contents($migrationPath);
$migrationDefinition = require $migrationPath;

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$assert(is_string($integration) && is_string($index) && is_string($css) && is_string($migration), 'All required files must be readable.');
$assert(is_array($migrationDefinition) && isset($migrationDefinition['id'], $migrationDefinition['up']) && is_callable($migrationDefinition['up']) && preg_match('/^' . preg_quote((string) $migrationDefinition['id'], '/') . '_/', basename($migrationPath)) === 1, 'Unreachable-alert migration must expose a valid ID matching its filename and an executable migration.');
$assert(str_contains($migration, 'CREATE TABLE IF NOT EXISTS glpi_unreachable_alert_state'), 'The migration must create local per-printer outage state.');
$assert(str_contains($migration, 'glpi_printer_id INTEGER NULL') && str_contains($migration, 'glpi_ticket_id INTEGER NULL'), 'Outage state must retain verified GLPI asset and ticket IDs.');
$assert(str_contains($integration, '\'unreachable_alerts_enabled\' => app_setting_get($db, \'glpi_unreachable_alerts_enabled\', \'0\') === \'1\''), 'Unreachable-printer alerts must default to disabled.');
$assert(str_contains($integration, '\'unreachable_alert_threshold\' => max(1, min(20, (int) app_setting_get($db, \'glpi_unreachable_alert_threshold\', \'3\'))'), 'Default threshold must be three attempts and constrained to 1–20.');
$assert(str_contains($integration, 'if ((string) ($snmp[\'title\'] ?? \'\') === \'Sin respuesta SNMP\')'), 'Outage alerts must run only after an explicit SNMP no-response result.');
$assert(str_contains($integration, "'title' => 'Impresora sin perfil SNMP'"), 'A missing SNMP profile must be handled separately and must not count as an outage.');
$assert(str_contains($integration, 'function app_glpi_last_verified_printer_mapping'), 'The app must retrieve a previous successful local-to-GLPI mapping.');
$assert(str_contains($integration, 'WHERE printer_id = :printer_id AND success = 1 ORDER BY id DESC LIMIT 25'), 'Only successful GLPI sync records may provide a mapping.');
$assert(str_contains($integration, '\'/Printer/\' . $glpiPrinterId'), 'The GLPI Printer asset must be re-verified before ticket creation.');
$assert(str_contains($integration, "'/Ticket/'"), 'An outage must create a native GLPI Ticket.');
$assert(str_contains($integration, "'/Item_Ticket/'"), 'The outage ticket must be linked to the existing Printer with native Item_Ticket.');
$assert(str_contains($integration, 'No se creó el ticket porque esta impresora todavía no tiene una asociación verificada'), 'No orphan ticket may be created without a verified GLPI Printer mapping.');
$assert(str_contains($integration, '\'creating\''), 'A durable creation marker must be saved before the external Ticket POST.');
$assert(str_contains($integration, 'creation_uncertain'), 'Ambiguous Ticket results must be protected against automatic duplicate creation.');
$assert(str_contains($integration, 'function app_glpi_link_existing_unreachable_ticket'), 'A previously created ticket must have a relation-only retry path.');
$assert(str_contains($integration, 'app_glpi_link_existing_unreachable_ticket($config, $ticketId'), 'A failed Item_Ticket relation must retry the link, not create another ticket.');
$assert(str_contains($integration, 'Primera detección de esta incidencia (UTC):'), 'Ticket content must contain outage start time.');
$assert(str_contains($integration, 'Dirección IP configurada:'), 'Ticket content must include the known configured IP.');
$assert(str_contains($integration, 'Número de serie conocido:'), 'Ticket content must include a previously known serial when available.');
$assert(str_contains($index, 'Crear ticket si la impresora no responde'), 'The settings UI must expose the unreachable-printer ticket option.');
$assert(str_contains($index, 'app_setting_set($db, \'glpi_config_diagnostic_baseline_id\', (string) $diagnosticBaselineId)'), 'Saving GLPI settings must establish the baseline diagnostic ID.');
$assert(str_contains($index, "'Sin probar'") && str_contains($index, "'Conectado'") && str_contains($index, "'Revisar conexión'"), 'Connection UI must distinguish untested, connected and failed states.');
$assert(substr_count($index, "['result']['api_mode'] ?? ''") >= 2 && substr_count($index, "['id'] ?? 0) <= " . '$glpiDiagnosticBaselineId') >= 2, 'Connection UI must reject old V3 diagnostics instead of treating them as V1 tests.');
$assert(str_contains($integration, "'api_mode' => 'legacy_v1'"), 'Connection diagnostics, including missing cURL, must identify their V1 mode.');
$assert(str_contains($index, "'Falta configurar'"), 'Unconfigured SNMP community must not be labelled as permanently pending.');
$assert(!preg_match('/GLPI\s+12/i', $index), 'The UI must not hardcode a specific GLPI release number.');
$assert(str_contains($css, '.form-grid .check-row') && str_contains($css, 'flex: 0 0 16px !important;'), 'Checkboxes in settings grids must keep fixed size and left alignment.');

fwrite(STDOUT, "PASS: {$assertions} unreachable-ticket, status, migration and UI assertions.\n");
