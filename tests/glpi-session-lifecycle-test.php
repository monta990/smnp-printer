<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$integrationPath = $root . '/app/integrations.php';
$source = file_get_contents($integrationPath);
if (!is_string($source)) {
    fwrite(STDERR, "FAIL: Could not read app/integrations.php.\n");
    exit(1);
}

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$functionBody = static function (string $name) use ($source, $assert): string {
    $start = strpos($source, 'function ' . $name . '(');
    $assert($start !== false, $name . ' must exist.');
    $nextFunction = strpos($source, "\nfunction ", $start + 1);
    return substr($source, $start, $nextFunction === false ? null : $nextFunction - $start);
};

$sessionFunctions = [
    'app_diagnose_glpi_legacy_v1',
    'app_sync_glpi_printer',
    'app_glpi_link_existing_unreachable_ticket',
    'app_glpi_create_unreachable_incident',
    'app_glpi_process_unreachable_alert',
];

foreach ($sessionFunctions as $functionName) {
    $body = $functionBody($functionName);
    $assert(str_contains($body, '/initSession'), $functionName . ' must initialize its own GLPI API V1 session.');
    $assert(str_contains($body, 'Content-Type: application/json'), $functionName . ' must send the documented JSON Content-Type header.');
    $assert(str_contains($body, 'finally {'), $functionName . ' must use finally for session cleanup.');
    $assert(str_contains($body, '/killSession'), $functionName . ' must close its GLPI API V1 session.');
}

// A token returned by initSession is captured before validating its HTTP status
// in every independently managed session flow, so an unusual error response
// that still contains a token can also be cleaned up.
foreach ([
    'app_diagnose_glpi_legacy_v1' => '$sessionToken = (string) $initJson[\'session_token\'];',
    'app_sync_glpi_printer' => '$sessionToken = (string) $initJson[\'session_token\'];',
    'app_glpi_link_existing_unreachable_ticket' => '$sessionToken = (string) $json[\'session_token\'];',
    'app_glpi_create_unreachable_incident' => '$sessionToken = (string) $initJson[\'session_token\'];',
] as $functionName => $captureCode) {
    $body = $functionBody($functionName);
    $init = strpos($body, '/initSession');
    $capture = strpos($body, $captureCode, $init === false ? 0 : $init);
    $validationCandidates = [
        strpos($body, 'if ((int) ($initResponse', $init === false ? 0 : $init),
        strpos($body, 'if (!app_glpi_sync_response_ok($init)', $init === false ? 0 : $init),
    ];
    $validationCandidates = array_values(array_filter($validationCandidates, static fn ($position): bool => $position !== false));
    $validation = $validationCandidates === [] ? false : min($validationCandidates);
    $assert($capture !== false && $validation !== false && $capture < $validation, $functionName . ' must retain an issued token before validating initSession.');
}

$unreachableBody = $functionBody('app_glpi_process_unreachable_alert');
$tokenCapture = strpos($unreachableBody, '$sessionToken = (string) $json[\'session_token\'];');
$terminalCheck = strpos($unreachableBody, 'app_glpi_consumable_ticket_is_terminal(');
$cleanupFinally = strpos($unreachableBody, 'finally {', $terminalCheck === false ? 0 : $terminalCheck);
$killRequest = strpos($unreachableBody, '$sessionBase . \'/killSession\'', $cleanupFinally === false ? 0 : $cleanupFinally);
$assert($tokenCapture !== false && $terminalCheck !== false && $cleanupFinally !== false && $killRequest !== false, 'Outage-ticket status lookup must retain its token and clean up in finally.');
$assert($tokenCapture < $terminalCheck && $terminalCheck < $cleanupFinally && $cleanupFinally < $killRequest, 'Outage-ticket cleanup must run after the status lookup, including exceptions.');
$assert(str_contains($unreachableBody, "catch (Throwable) {\n                    // GLPI expires abandoned sessions server-side if cleanup cannot reach it."), 'A killSession transport failure must not overwrite the ticket decision.');

// Consumable-alert requests share the main printer-sync session. Opening a
// second session per supply would be redundant and would increase API traffic.
$syncBody = $functionBody('app_sync_glpi_printer');
$consumableCall = strpos($syncBody, 'app_glpi_process_consumable_alerts(');
$assert($consumableCall !== false, 'Consumable-alert processing must run from the primary printer-sync operation.');
$consumableCallEnd = strpos($syncBody, ');', $consumableCall);
$consumableCallSource = substr($syncBody, $consumableCall, $consumableCallEnd === false ? null : $consumableCallEnd - $consumableCall);
$assert(str_contains($consumableCallSource, '$base') && str_contains($consumableCallSource, '$headers') && str_contains($consumableCallSource, '$request'), 'Consumable alerts must reuse the current session URL, token headers and request transport.');

// Exercise the real diagnostic entry point with an injected transport. These
// tests do not need a running GLPI server or the cURL extension.
require_once $root . '/app/bootstrap.php';
require_once $integrationPath;
$keyPath = $root . '/storage/.application-key';
$createdTestKey = !is_file($keyPath);
try {
    $config = [
        'legacy_api_base' => 'https://glpi.example.test/api.php/v1',
        'legacy_user_token_enc' => app_encrypt_secret('test-user-token'),
        'legacy_app_token_enc' => app_encrypt_secret('test-app-token'),
    ];

    $makeTransport = static function (string $mode, array &$calls): Closure {
        return static function (string $url, string $method, array $headers = [], ?string $body = null) use ($mode, &$calls): array {
            $calls[] = ['url' => $url, 'method' => $method, 'headers' => $headers, 'body' => $body];
            if (str_ends_with($url, '/initSession')) {
                if ($mode === 'init_error_with_token') {
                    return ['status' => 503, 'body' => '{"session_token":"session-error"}', 'json' => ['session_token' => 'session-error']];
                }
                return ['status' => 200, 'body' => '{"session_token":"session-test"}', 'json' => ['session_token' => 'session-test']];
            }
            if (str_ends_with($url, '/Printer/?range=0-0')) {
                if ($mode === 'printer_error') {
                    return ['status' => 503, 'body' => '{"message":"temporarily unavailable"}', 'json' => ['message' => 'temporarily unavailable']];
                }
                if ($mode === 'printer_exception') {
                    throw new RuntimeException('Simulated transport failure after initSession.');
                }
                return ['status' => 200, 'body' => '[]', 'json' => []];
            }
            if (str_ends_with($url, '/killSession')) {
                if ($mode === 'kill_error') {
                    return ['status' => 503, 'body' => '{"message":"kill unavailable"}', 'json' => ['message' => 'kill unavailable']];
                }
                return ['status' => 200, 'body' => '{"message":"session killed"}', 'json' => ['message' => 'session killed']];
            }
            return ['status' => 404, 'body' => '{"message":"unexpected request"}', 'json' => ['message' => 'unexpected request']];
        };
    };

    foreach ([
        'success' => true,
        'printer_error' => false,
        'printer_exception' => false,
        'kill_error' => true,
    ] as $mode => $expectedSuccess) {
        $calls = [];
        $result = app_diagnose_glpi_legacy_v1($config, $makeTransport($mode, $calls));
        $urls = array_column($calls, 'url');
        $assert(count($calls) === 3, $mode . ' must issue initSession, one diagnostic request and killSession.');
        $assert(str_ends_with($urls[0], '/initSession') && str_ends_with($urls[2], '/killSession'), $mode . ' must finish with killSession.');
        $assert((bool) $result['success'] === $expectedSuccess, $mode . ' must preserve the diagnostic result regardless of cleanup outcome.');
        $assert(in_array('Session-Token: session-test', $calls[2]['headers'], true), $mode . ' must send the exact Session-Token to killSession.');
        $assert(in_array('App-Token: test-app-token', $calls[2]['headers'], true), $mode . ' must preserve the configured App-Token on killSession.');
        $assert(in_array('Content-Type: application/json', $calls[0]['headers'], true) && $calls[0]['body'] === null, $mode . ' must use JSON Content-Type and an empty GET body on initSession.');
        $assert(in_array('Content-Type: application/json', $calls[2]['headers'], true) && $calls[2]['body'] === null, $mode . ' must use JSON Content-Type and an empty GET body on killSession.');
    }

    $calls = [];
    $initErrorResult = app_diagnose_glpi_legacy_v1($config, $makeTransport('init_error_with_token', $calls));
    $assert($initErrorResult['success'] === false && count($calls) === 2 && str_ends_with($calls[1]['url'], '/killSession'), 'A token issued alongside an initSession error response must still be killed.');
} finally {
    if ($createdTestKey && is_file($keyPath)) {
        unlink($keyPath);
    }
}

fwrite(STDOUT, "GLPI API V1 session lifecycle tests passed: {$assertions} assertions.\n");
