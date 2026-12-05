<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/integrations.php';

$assertions = 0;
$check = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$cases = [
    'http://glpi.example.test' => 'http://glpi.example.test/api.php/v1',
    'http://glpi.example.test/' => 'http://glpi.example.test/api.php/v1',
    'http://glpi.example.test/api.php' => 'http://glpi.example.test/api.php/v1',
    'http://glpi.example.test/api.php/v1' => 'http://glpi.example.test/api.php/v1',
    'http://10.10.20.15/glpi/api.php/v1' => 'http://10.10.20.15/glpi/api.php/v1',
    'http://glpi.example.test:8080/helpdesk/apirest.php' => 'http://glpi.example.test:8080/helpdesk/apirest.php',
    'https://glpi.example.test' => 'https://glpi.example.test/api.php/v1',
    'https://glpi.example.test/' => 'https://glpi.example.test/api.php/v1',
    'https://glpi.example.test/api.php' => 'https://glpi.example.test/api.php/v1',
    'https://glpi.example.test/api.php/v1' => 'https://glpi.example.test/api.php/v1',
    'https://glpi.example.test/api.php/v1/Printer' => 'https://glpi.example.test/api.php/v1',
    'https://glpi.example.test/api.php/v3.0' => 'https://glpi.example.test/api.php/v1',
    'https://glpi.example.test:8443/tenant/glpi/api.php/v3.0/Assets/Printer' => 'https://glpi.example.test:8443/tenant/glpi/api.php/v1',
    'https://legacy.example.test/apirest.php' => 'https://legacy.example.test/apirest.php',
    'https://legacy.example.test/helpdesk/apirest.php' => 'https://legacy.example.test/helpdesk/apirest.php',
];
foreach ($cases as $input => $expected) {
    $check(app_validate_glpi_legacy_base_url($input) === $expected, 'V1 endpoint normalization failed for ' . $input);
}
$check(app_validate_glpi_legacy_base_url('javascript://glpi.example.test') === null, 'Non-HTTP schemes must be rejected.');
[$httpBase, $httpChecks] = app_glpi_validate_base(['legacy_api_base' => 'http://glpi.example.test/api.php/v1']);
$check($httpBase === 'http://glpi.example.test/api.php/v1', 'The GLPI diagnostic must accept an explicitly configured HTTP endpoint for local networks.');
$check(($httpChecks[0]['status'] ?? '') === 'warning', 'An HTTP GLPI endpoint must display a clear transport-security warning.');
[$httpsBase, $httpsChecks] = app_glpi_validate_base(['legacy_api_base' => 'https://glpi.example.test/api.php/v1']);
$check($httpsBase === 'https://glpi.example.test/api.php/v1' && ($httpsChecks[0]['status'] ?? '') === 'ok', 'HTTPS endpoints must remain supported with TLS verification enabled.');
$check(app_validate_glpi_legacy_base_url('ftp://glpi.example.test/api.php') === null, 'Non-HTTP transport schemes must remain rejected.');
$check(app_validate_glpi_legacy_base_url('https://user:pass@glpi.example.test/api.php') === null, 'URLs with embedded credentials must be rejected.');
$check(app_glpi_validate_base(['legacy_api_base' => 'https://old.example.test/api.php/v3.0'])[0] === 'https://old.example.test/api.php/v1', 'A legacy saved V3 endpoint must normalize to its V1 endpoint during migration.');

$root = dirname(__DIR__);
$source = file_get_contents($root . '/app/integrations.php');
$index = file_get_contents($root . '/public/index.php');
$check(is_string($source) && !str_contains($source, 'function app_glpi_v3_compat_request'), 'No V3 request adapter may remain.');
$check(is_string($source) && !str_contains($source, 'PrinterTelemetry'), 'No companion PrinterTelemetry route may remain.');
$check(is_string($source) && !str_contains($source, 'function app_diagnose_glpi_high_level_v3'), 'No V3 diagnostic function may remain.');
$check(is_string($index) && !str_contains($index, 'glpi-api-mode') && !str_contains($index, 'glpi_hl_api_base'), 'The settings page must not expose a GLPI API version selector or V3 endpoint.');
$check(!is_dir($root . '/glpi-plugin'), 'The application must not package a GLPI plugin.');

// Verify the actual connection diagnostic uses only native REST V1 tokens/routes.
$keyPath = $root . '/storage/.application-key';
$createdKey = false;
if (!is_file($keyPath)) {
    file_put_contents($keyPath, random_bytes(32), LOCK_EX);
    $createdKey = true;
}
try {
    $calls = [];
    $config = [
        'legacy_api_base' => 'https://glpi.example.test/api.php/v1',
        'legacy_user_token_enc' => app_encrypt_secret('test-user-token'),
        'legacy_app_token_enc' => app_encrypt_secret('test-app-token'),
    ];
    $transport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$calls): array {
        $calls[] = compact('url', 'method', 'headers', 'body');
        if (str_ends_with($url, '/initSession')) {
            return ['status' => 200, 'body' => '{"session_token":"session-test"}', 'json' => ['session_token' => 'session-test']];
        }
        if (str_contains($url, '/Printer/?range=0-0')) {
            return ['status' => 200, 'body' => '{"totalcount":0,"data":[]}', 'json' => ['totalcount' => 0, 'data' => []]];
        }
        if (str_ends_with($url, '/killSession')) {
            return ['status' => 200, 'body' => '{"status":"success"}', 'json' => ['status' => 'success']];
        }
        return ['status' => 404, 'body' => '{}', 'json' => []];
    };
    $diagnostic = app_diagnose_glpi($config, $transport);
    $check(($diagnostic['success'] ?? false) === true, 'The V1 diagnostic should succeed with a simulated User Token session.');
    $check(count($calls) === 3, 'The V1 diagnostic should initialize, read Printer and close the session.');
    $check(str_ends_with($calls[0]['url'], '/initSession') && str_ends_with($calls[1]['url'], '/Printer/?range=0-0') && str_ends_with($calls[2]['url'], '/killSession'), 'All diagnostic requests must use native V1 routes.');
    $check(in_array('Authorization: user_token test-user-token', $calls[0]['headers'], true), 'V1 initSession must send the User Token.');
    $check(in_array('App-Token: test-app-token', $calls[0]['headers'], true), 'V1 initSession must preserve the optional App-Token.');
    $check(in_array('Session-Token: session-test', $calls[1]['headers'], true), 'V1 Printer lookup must use the session token.');
    $check(!str_contains(json_encode($diagnostic, JSON_THROW_ON_ERROR), 'test-user-token'), 'Diagnostics must never disclose the User Token.');
} finally {
    if ($createdKey && is_file($keyPath)) {
        unlink($keyPath);
    }
}

fwrite(STDOUT, 'PASS: ' . $assertions . " GLPI REST V1-only assertions.\n");
