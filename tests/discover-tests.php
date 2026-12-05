<?php
declare(strict_types=1);
$suite = $argv[1] ?? '';
if (!in_array($suite, ['native', 'mocked-snmp'], true)) { fwrite(STDERR, "Usage: php tests/discover-tests.php native|mocked-snmp\n"); exit(2); }
$manifest = json_decode((string) file_get_contents(__DIR__ . '/test-suites.json'), true);
if (!is_array($manifest) || !isset($manifest['mocked_snmp']) || !is_array($manifest['mocked_snmp'])) { fwrite(STDERR, "Invalid test suite manifest.\n"); exit(2); }
$all = array_map('basename', glob(__DIR__ . '/*-test.php') ?: []);
sort($all, SORT_STRING);
$mocked = $manifest['mocked_snmp'];
$seen = [];
foreach ($mocked as $file) {
    if (!is_string($file) || basename($file) !== $file || !str_ends_with($file, '-test.php') || isset($seen[$file]) || !in_array($file, $all, true)) {
        fwrite(STDERR, "Invalid, duplicate, or missing mocked-SNMP test classification.\n"); exit(2);
    }
    $seen[$file] = true;
}
$selected = $suite === 'mocked-snmp' ? $mocked : array_values(array_filter($all, static fn (string $file): bool => !isset($seen[$file])));
sort($selected, SORT_STRING);
if ($selected === []) { fwrite(STDERR, "No tests discovered for suite {$suite}.\n"); exit(2); }
foreach ($selected as $file) echo 'tests/' . $file . PHP_EOL;
