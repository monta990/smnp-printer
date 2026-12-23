<?php
declare(strict_types=1);
$root = dirname(__DIR__);
require_once $root . '/app/bootstrap.php';
$assertions = 0;
$assert = static function (bool $ok, string $message) use (&$assertions): void { $assertions++; if (!$ok) throw new RuntimeException($message); };
$assert(preg_match('/^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$/', APP_VERSION) === 1, 'APP_VERSION must be valid semantic version.');
$readme = file_get_contents($root . '/README.md');
$assert(is_string($readme) && preg_match('/^\\*\\*Versión:\\*\\*/mi', $readme) !== 1, 'README must describe the product without embedding a release version.');
$assert(is_string($readme) && !str_contains($readme, 'APP_VERSION'), 'README must remain independent of application release metadata.');
$assert(is_string($readme) && preg_match('/<img[^>]+src="logo\\.png"/i', $readme) === 1, 'README must render the bundled root logo.');
$assert(is_file($root . '/logo.png'), 'The README logo asset must exist in the repository.');
$packageScript = file_get_contents($root . '/.github/scripts/build-package.sh');
$assert(is_string($packageScript) && str_contains($packageScript, 'README.md CHANGELOG.md logo.png'), 'The deployment ZIP must include the README logo.');
$migrations = [];
foreach (glob($root . '/database/migrations/*.php') ?: [] as $file) {
    if (preg_match('/^([0-9]{3})_[A-Za-z0-9_-]+\\.php$/', basename($file), $m) !== 1) continue;
    $migration = require $file;
    $assert(is_array($migration) && isset($migration['id'], $migration['name'], $migration['up']) && is_string($migration['id']) && preg_match('/^[0-9]{3}$/', $migration['id']) === 1 && is_string($migration['name']) && is_callable($migration['up']), 'Migration definition must be valid: ' . basename($file));
    $assert($migration['id'] === $m[1], 'Migration ID must match filename: ' . basename($file));
    $assert(!isset($migrations[$migration['id']]), 'Migration IDs must be unique: ' . $migration['id']);
    $migrations[$migration['id']] = $file;
}
ksort($migrations, SORT_STRING);
$latest = $migrations === [] ? 0 : (int) array_key_last($migrations);
$assert($latest === APP_SCHEMA_TARGET, 'APP_SCHEMA_TARGET must match the latest migration without a hardcoded schema value.');
foreach (glob(__DIR__ . '/*-test.php') ?: [] as $testFile) {
    $source = file_get_contents($testFile);
    $assert(is_string($source), 'Test source must be readable: ' . basename($testFile));
    $assert(preg_match('/APP_VERSION\\s*(?:===|!==|==|!=)\\s*[\\\'"]\\d+\\.\\d+\\.\\d+/', $source) !== 1, 'Tests must not pin APP_VERSION: ' . basename($testFile));
    $assert(preg_match('/APP_SCHEMA_TARGET\\s*(?:===|!==|==|!=)\\s*\\d+/', $source) !== 1, 'Tests must not pin APP_SCHEMA_TARGET: ' . basename($testFile));
}
fwrite(STDOUT, "PASS: {$assertions} generic release, README and migration-contract assertions.\n");
