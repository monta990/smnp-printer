<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/integrations.php';

$cases = [
    ['10.10.90.230', 161, '10.10.90.230:161'],
    ['192.0.2.15', 1161, '192.0.2.15:1161'],
    ['2001:db8::230', 161, '[2001:db8::230]:161'],
    ['fe80::1', 1161, '[fe80::1]:1161'],
];

foreach ($cases as [$ip, $port, $expected]) {
    $actual = app_snmp_hostname($ip, $port);
    if ($actual !== $expected) {
        fwrite(STDERR, sprintf("FAIL: %s:%d expected %s, got %s\n", $ip, $port, $expected, $actual));
        exit(1);
    }
    printf("PASS: %s => %s\n", $ip, $actual);
}
