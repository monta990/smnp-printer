<?php
declare(strict_types=1);

// Keep protocol-constant mapping testable in CI environments without php_snmp.
if (!class_exists('SNMP', false)) {
    class SNMP
    {
        public const VERSION_1 = 0;
        public const VERSION_2C = 1;
        public const VERSION_3 = 3;
    }
}

require_once dirname(__DIR__) . '/app/integrations.php';

$cases = [
    ['1', SNMP::VERSION_1],
    ['2c', SNMP::VERSION_2C],
    ['3', SNMP::VERSION_3],
];

foreach ($cases as [$version, $expected]) {
    $actual = app_snmp_version_constant($version);
    if ($actual !== $expected) {
        fwrite(STDERR, sprintf("FAIL: SNMP v%s expected constant %d, got %d\n", $version, $expected, $actual));
        exit(1);
    }
    printf("PASS: SNMP v%s maps to its PHP constant (%d)\n", $version, $actual);
}

try {
    app_snmp_version_constant('2');
    fwrite(STDERR, "FAIL: invalid protocol version was accepted\n");
    exit(1);
} catch (InvalidArgumentException) {
    echo "PASS: unsupported version is rejected\n";
}
