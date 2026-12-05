<?php
declare(strict_types=1);

$index = file_get_contents(dirname(__DIR__) . '/public/index.php');
$integrations = file_get_contents(dirname(__DIR__) . '/app/integrations.php');
if (!is_string($index) || !is_string($integrations)) {
    throw new RuntimeException('Unable to read GLPI integration source files.');
}
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$assert(str_contains($index, 'name="clear_glpi_legacy_app_token"'), 'Settings must expose an independent clear App-Token checkbox.');
$assert(str_contains($index, 'app_setting_delete($db, \'glpi_legacy_app_token_enc\')'), 'Save handler must delete only the legacy App-Token setting.');
$assert(str_contains($index, 'if ($clearLegacyAppToken)'), 'Save handler must run the independent App-Token removal action.');
$assert(str_contains($index, 'Eliminar solamente el App-Token guardado'), 'UI must state that only the App-Token is removed.');
$assert(str_contains($integrations, 'ERROR_WRONG_APP_TOKEN_PARAMETER'), 'Diagnostic must recognize an invalid App-Token response.');
$assert(str_contains($integrations, 'ERROR_APP_TOKEN_PARAMETERS_MISSING'), 'Diagnostic must recognize a required but missing App-Token response.');
$assert(str_contains($integrations, 'El User Token todavía no puede darse por inválido'), 'Diagnostic must not blame User Token when the App-Token is rejected.');
echo "PASS: {$checks} GLPI App-Token clearing/source assertions\n";
