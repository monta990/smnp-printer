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

$assert(APP_NAME === 'SMNP Printer', 'The application name must be SMNP Printer.');
$assert(APP_ENCRYPTION_CONTEXT === 'SMNP Printer settings', 'New OpenSSL secret writes must use the new branding context.');
$assert(APP_ENCRYPTION_CONTEXT_LEGACY === 'Printer IP Manager settings', 'The legacy OpenSSL context must remain available for old encrypted settings.');
$indexSource = file_get_contents($root . '/public/index.php');
$readmeSource = file_get_contents($root . '/README.md');
$installTaskSource = file_get_contents($root . '/scripts/install-glpi-auto-sync-task.ps1');
$assert(is_string($indexSource) && str_contains($indexSource, '<strong>SMNP Printer</strong>') && str_contains($indexSource, '<div class="brand-mark">SM</div>'), 'The application navigation and login branding must use the new product name/monogram.');
$assert(
    is_string($readmeSource)
    && str_starts_with($readmeSource, '<p align="center">')
    && str_contains($readmeSource, '<img src="logo.png"')
    && preg_match('/^\\*\\*Versión:\\*\\*/mi', $readmeSource) !== 1
    && !str_contains($readmeSource, 'APP_VERSION'),
    'The main documentation must render the project logo first and remain independent of release metadata.'
);
$assert(is_string($installTaskSource) && str_contains($installTaskSource, '$TaskName = \'SMNP Printer - GLPI Auto Sync\''), 'The Windows task installer must use the new display name.');

if (!function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')) {
    fwrite(STDERR, "ERROR: OpenSSL is required for encryption compatibility regression tests.\n");
    exit(2);
}

$storage = $root . DIRECTORY_SEPARATOR . 'storage';
if (!is_dir($storage) && !mkdir($storage, 0770, true) && !is_dir($storage)) {
    throw new RuntimeException('Unable to create test storage directory.');
}
$keyPath = $storage . DIRECTORY_SEPARATOR . '.application-key';
$createdKey = false;
if (!is_file($keyPath)) {
    if (file_put_contents($keyPath, random_bytes(32), LOCK_EX) !== 32) {
        throw new RuntimeException('Unable to create isolated test application key.');
    }
    $createdKey = true;
}
$key = file_get_contents($keyPath);
if (!is_string($key) || strlen($key) !== 32) {
    throw new RuntimeException('Test application key is invalid.');
}

$encryptWithContext = static function (string $value, string $context) use ($key): string {
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $context, 16);
    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new RuntimeException('Unable to create AES-GCM test fixture.');
    }
    return 'openssl:v1:' . base64_encode($nonce . $tag . $ciphertext);
};

try {
    $legacyCiphertext = $encryptWithContext('legacy-secret-preserved', APP_ENCRYPTION_CONTEXT_LEGACY);
    $newCiphertext = $encryptWithContext('new-brand-secret', APP_ENCRYPTION_CONTEXT);
    $assert(app_decrypt_secret($legacyCiphertext) === 'legacy-secret-preserved', 'Existing OpenSSL secrets encrypted with the former product context must still decrypt.');
    $assert(app_decrypt_secret($newCiphertext) === 'new-brand-secret', 'OpenSSL secrets encrypted with the new product context must decrypt.');

    $assert(!is_dir($root . '/glpi-plugin'), 'The application package must not contain a companion GLPI plugin.');
} finally {
    if ($createdKey && is_file($keyPath)) {
        unlink($keyPath);
    }
}

echo "PASS: {$assertions} SMNP Printer branding and encryption-compatibility assertions\n";
