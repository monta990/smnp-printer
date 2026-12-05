<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$index = file_get_contents($root . '/public/index.php');
$integrations = file_get_contents($root . '/app/integrations.php');
$bootstrap = file_get_contents($root . '/app/bootstrap.php');
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$assert(str_contains($index, 'name="glpi_legacy_api_base"'), 'Settings must expose the REST V1 endpoint.');
$assert(str_contains($index, 'name="glpi_legacy_user_token"'), 'Settings must expose the V1 User Token.');
$assert(str_contains($index, 'name="glpi_legacy_app_token"'), 'Settings must expose the optional V1 App-Token.');
foreach (['name="glpi_hl_api_base"', 'name="glpi_api_mode"', 'OAuth Client', 'High-Level API V3', 'glpi-api-mode', 'data-api-mode'] as $forbidden) {
    $assert(!str_contains($index, $forbidden), 'The UI must not contain V3 setting/control: ' . $forbidden);
}
$assert(str_contains($integrations, 'function app_glpi_migrate_v1_settings'), 'Legacy installations must be migrated to V1 configuration.');
$assert(str_contains($integrations, "app_setting_get(\$db, 'glpi_legacy_api_base')"), 'Migration must prefer a previously configured V1 endpoint.');
$assert(str_contains($integrations, "app_setting_get(\$db, 'glpi_hl_api_base')"), 'Migration may recover the GLPI host from the former V3 endpoint.');
$assert(str_contains($integrations, "'glpi_client_secret_enc'"), 'Migration must remove obsolete OAuth client secret setting.');
$assert(str_contains($integrations, "'glpi_password_enc'"), 'Migration must remove obsolete OAuth password setting.');
$assert(str_contains($integrations, "'legacy_user_token_enc' => app_setting_get(\$db, 'glpi_legacy_user_token_enc')"), 'V1 User Token must remain the sync credential.');
$assert(!str_contains($integrations, 'function app_glpi_v3_compat_request'), 'No V3 transport adapter may remain.');
$assert(str_contains($bootstrap, "const APP_VERSION = '1.1.57'"), 'The application release must be 1.1.57.');
$assert(!is_dir($root . '/glpi-plugin'), 'No GLPI plugin folder may be distributed.');
fwrite(STDOUT, 'PASS: ' . $assertions . " GLPI V1 configuration/migration assertions.\n");
