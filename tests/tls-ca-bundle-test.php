<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/integrations.php';

$tests = 0;
$failures = [];
$assert = static function (bool $condition, string $message) use (&$tests, &$failures): void {
    $tests++;
    if (!$condition) {
        $failures[] = $message;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};

$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pim-ca-' . bin2hex(random_bytes(5));
if (!mkdir($tempDir, 0700, true)) {
    throw new RuntimeException('Could not create temporary CA test directory.');
}
$tempCa = $tempDir . DIRECTORY_SEPARATOR . 'cacert.pem';
file_put_contents($tempCa, "-----BEGIN CERTIFICATE-----\nTEST\n-----END CERTIFICATE-----\n");

putenv('CYALIMENTOS_CA_BUNDLE=' . $tempCa);
$info = app_tls_ca_bundle_info();
$assert($info['path'] === $tempCa, 'Environment override path is used.');
$assert($info['exists'] === true, 'Existing CA bundle is detected.');
$assert($info['readable'] === true, 'Readable CA bundle is reported readable.');
$assert(app_tls_ca_bundle_path() === $tempCa, 'Readable override is returned for CURLOPT_CAINFO.');

putenv('CYALIMENTOS_CA_BUNDLE=' . $tempDir . DIRECTORY_SEPARATOR . 'missing.pem');
$missing = app_tls_ca_bundle_info();
$assert($missing['exists'] === false, 'Missing CA bundle is reported missing.');
$assert(app_tls_ca_bundle_path() === null, 'Missing bundle is not passed to cURL.');

putenv('CYALIMENTOS_CA_BUNDLE');
$default = app_tls_ca_bundle_info();
$assert($default['path'] === 'C:\\ProgramData\\CYAlimentos\\certs\\cacert.pem', 'Default shared Windows path is stable.');

unlink($tempCa);
rmdir($tempDir);

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " of {$tests} tests failed.\n");
    exit(1);
}

echo "PASS: {$tests} shared CA bundle tests.\n";
