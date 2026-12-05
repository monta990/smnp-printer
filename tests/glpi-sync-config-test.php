<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/integrations.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: PDO_SQLite is unavailable; V1 configuration migration scenarios require SQLite.\n");
    exit(0);
}
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec(<<<'SQL'
CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, updated_at TEXT NOT NULL);
CREATE TABLE snmp_profiles (
 id INTEGER PRIMARY KEY, name TEXT, version TEXT, port INTEGER, timeout INTEGER, retries INTEGER,
 community_enc TEXT, security_name TEXT, security_level TEXT, auth_protocol TEXT, auth_passphrase_enc TEXT,
 privacy_protocol TEXT, privacy_passphrase_enc TEXT, context_name TEXT, context_engine_id TEXT
);
SQL);
$seed = [
    'glpi_api_base' => 'https://glpi.example.test/api.php/v3.0',
    'glpi_hl_api_base' => 'https://glpi.example.test/api.php/v3.0',
    'glpi_api_mode' => 'hl_v3',
    'glpi_client_id' => 'oauth-client',
    'glpi_client_secret_enc' => 'encrypted-oauth-secret',
    'glpi_username' => 'technical-user',
    'glpi_password_enc' => 'encrypted-oauth-password',
    'glpi_legacy_user_token_enc' => 'encrypted-v1-user-token',
    'glpi_legacy_app_token_enc' => 'encrypted-v1-app-token',
    'glpi_cartridge_catalog_enabled' => '1',
    'glpi_cartridge_catalog_auto_create' => '1',
];
foreach ($seed as $key => $value) app_setting_set($db, $key, $value);
$assertions = 0;
$check = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException($message);
};
$config = app_glpi_sync_config($db);
$check($config['api_base'] === 'https://glpi.example.test/api.php/v1', 'A former V3 shared URL must migrate to its host-equivalent V1 endpoint.');
$check($config['legacy_api_base'] === 'https://glpi.example.test/api.php/v1', 'The V1 base must be retained as the only active endpoint.');
$check($config['legacy_user_token_enc'] === 'encrypted-v1-user-token', 'Existing V1 User Token ciphertext must be preserved.');
$check($config['legacy_app_token_enc'] === 'encrypted-v1-app-token', 'Existing V1 App-Token ciphertext must be preserved.');
$check($config['cartridge_catalog_enabled'] === true && $config['cartridge_catalog_auto_create'] === true, 'Shared catalog settings must survive migration.');
foreach (['api_mode', 'hl_api_base', 'client_secret_enc', 'password_enc', 'username', 'client_id'] as $forbidden) {
    $check(!array_key_exists($forbidden, $config), 'Sync configuration must not expose obsolete V3 key ' . $forbidden . '.');
}
foreach (['glpi_api_base', 'glpi_hl_api_base', 'glpi_api_mode', 'glpi_client_id', 'glpi_client_secret_enc', 'glpi_username', 'glpi_password_enc'] as $key) {
    $check(app_setting_get($db, $key) === '', 'Obsolete setting must be deleted after safe migration: ' . $key);
}
$check(app_setting_get($db, 'glpi_legacy_api_base') === 'https://glpi.example.test/api.php/v1', 'The normalized endpoint must be persisted for later requests.');

// An explicitly saved V1 endpoint takes precedence over the former shared/V3 endpoint.
app_setting_set($db, 'glpi_legacy_api_base', 'https://legacy.example.test/helpdesk/apirest.php');
app_setting_set($db, 'glpi_hl_api_base', 'https://newer.example.test/api.php/v3.0');
$again = app_glpi_sync_config($db);
$check($again['api_base'] === 'https://legacy.example.test/helpdesk/apirest.php', 'A previously configured V1 endpoint must win over stale V3 host data.');
fwrite(STDOUT, 'PASS: ' . $assertions . " GLPI V1 configuration migration assertions.\n");
