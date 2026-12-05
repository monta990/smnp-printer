<?php
declare(strict_types=1);

// The production runtime requires mbstring, but this isolated CLI test may run
// in a minimal PHP image. Provide the ASCII-only subset used by this fixture.
if (!function_exists('mb_substr')) {
    function mb_substr(string $string, int $start, ?int $length = null, ?string $encoding = null): string
    {
        return $length === null ? substr($string, $start) : substr($string, $start, $length);
    }
}

/**
 * Verifies the complete SNMPv2c diagnostic path without requiring php_snmp
 * or a physical printer. The fake agent records the constructor arguments.
 */
if (!class_exists('SNMP', false)) {
    class SNMP
    {
        public const VERSION_1 = 0;
        public const VERSION_2C = 1;
        public const VERSION_2c = 1;
        public const VERSION_3 = 3;
        public const ERRNO_NOERROR = 0;
        public const ERRNO_TIMEOUT = 1;
        public const ERRNO_ERROR_IN_REPLY = 2;
        public const ERRNO_ANY = 3;

        public static array $constructorArguments = [];
        public static bool $simulateTimeout = false;
        public static bool $simulateSupplyRows = false;
        public int $valueretrieval = 0;
        public bool $quick_print = false;
        public int $exceptions_enabled = 0;

        public function __construct(int $version, string $hostname, string $community, int $timeout, int $retries)
        {
            self::$constructorArguments = [$version, $hostname, $community, $timeout, $retries];
        }

        public function get(string $oid): mixed
        {
            if (self::$simulateTimeout) {
                return false;
            }
            return match ($oid) {
                '.1.3.6.1.2.1.1.1.0' => 'Mock SNMPv2c printer',
                '.1.3.6.1.2.1.1.5.0' => 'mock-printer',
                '.1.3.6.1.2.1.1.2.0' => '.1.3.6.1.4.1.99999.1',
                default => 'Mock value',
            };
        }

        public function walk(string $oid, bool $suffixAsKey = false): array
        {
            if (!self::$simulateSupplyRows) {
                return [];
            }
            return match ($oid) {
                '.1.3.6.1.2.1.43.11.1.1.3' => ['1.1' => '2'], // supply colorant index
                '.1.3.6.1.2.1.43.11.1.1.4' => ['1.1' => '3'], // consumed supply
                '.1.3.6.1.2.1.43.11.1.1.5' => ['1.1' => '21'], // toner cartridge
                '.1.3.6.1.2.1.43.11.1.1.6' => ['1.1' => 'Toner supply'],
                '.1.3.6.1.2.1.43.12.1.1.4' => ['1.2' => 'Cyan'],
                '.1.3.6.1.2.1.43.11.1.1.7' => ['1.1' => '19'], // percent
                '.1.3.6.1.2.1.43.11.1.1.8' => ['1.1' => '100'],
                '.1.3.6.1.2.1.43.11.1.1.9' => ['1.1' => '61'],
                default => [],
            };
        }

        public function getErrno(): int
        {
            return self::$simulateTimeout ? self::ERRNO_TIMEOUT : self::ERRNO_NOERROR;
        }

        public function getError(): string
        {
            return self::$simulateTimeout ? 'No response from 10.10.90.230' : '';
        }

        public function close(): bool
        {
            return true;
        }
    }
}

if (!defined('SNMP_VALUE_PLAIN')) {
    define('SNMP_VALUE_PLAIN', 0);
}

require_once dirname(__DIR__) . '/app/integrations.php';

$storage = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
$keyPath = $storage . DIRECTORY_SEPARATOR . '.application-key';
$createdKey = false;
if (!is_file($keyPath)) {
    if (file_put_contents($keyPath, random_bytes(32), LOCK_EX) !== 32) {
        fwrite(STDERR, "FAIL: unable to create temporary test encryption key\n");
        exit(1);
    }
    $createdKey = true;
}

try {
    $community = 'test-community-secret-7391';
    $encryptedCommunity = app_encrypt_secret($community);
    $printer = [
        'id' => 1,
        'name' => 'Test printer',
        'ip_address' => '10.10.90.230',
    ];
    $profile = [
        'id' => 22,
        'name' => 'SNMP V2 test',
        'version' => '2c',
        'port' => 161,
        'timeout' => 3,
        'retries' => 1,
        'community_enc' => $encryptedCommunity,
    ];

    $result = app_diagnose_snmp($printer, $profile);
    $arguments = SNMP::$constructorArguments;
    $expected = [SNMP::VERSION_2C, '10.10.90.230:161', $community, 3_000_000, 1];
    if ($arguments !== $expected) {
        fwrite(STDERR, 'FAIL: SNMPv2c constructor arguments mismatch: ' . var_export($arguments, true) . "\n");
        exit(1);
    }
    echo "PASS: v2c uses SNMP::VERSION_2C with the selected community, host, port, timeout and retries\n";

    if (($result['connection']['protocol_constant_name'] ?? null) !== 'SNMP::VERSION_2C'
        || ($result['connection']['protocol_constant_value'] ?? null) !== SNMP::VERSION_2C
        || ($result['connection']['target'] ?? null) !== '10.10.90.230:161'
        || ($result['connection']['protocol'] ?? null) !== 'SNMP v2 / v2c'
        || ($result['connection']['timeout_ms'] ?? null) !== 3000
        || ($result['connection']['retries'] ?? null) !== 1
        || ($result['connection']['credential_configured'] ?? null) !== true) {
        fwrite(STDERR, "FAIL: v2c diagnostic metadata is incomplete or incorrect\n");
        exit(1);
    }
    echo "PASS: diagnostic exposes effective v2c selection and safe connection metadata\n";

    $serialized = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($serialized) || str_contains($serialized, $community) || str_contains($serialized, $encryptedCommunity)) {
        fwrite(STDERR, "FAIL: diagnostic leaked the SNMP community\n");
        exit(1);
    }
    echo "PASS: diagnostic does not expose the SNMP community or encrypted value\n";

    SNMP::$simulateSupplyRows = true;
    $supplyResult = app_diagnose_snmp($printer, $profile);
    $firstSupply = $supplyResult['supplies'][0] ?? [];
    if (($supplyResult['success'] ?? false) !== true
        || ($firstSupply['type'] ?? null) !== 21
        || ($firstSupply['colorant_index'] ?? null) !== 2
        || ($firstSupply['colorant'] ?? null) !== 'Cyan'
        || ($firstSupply['percentage'] ?? null) !== 61
        || ($firstSupply['oids']['colorant_value'] ?? null) !== '.1.3.6.1.2.1.43.12.1.1.4.1.2') {
        fwrite(STDERR, 'FAIL: integrated Printer-MIB supply/colorant join mismatch: ' . var_export($firstSupply, true) . "\n");
        exit(1);
    }
    echo "PASS: SNMP diagnostic joins supply colorant index to the colorant table and calculates its percentage\n";
    SNMP::$simulateSupplyRows = false;

    $sameCommunityProfile = $profile;
    $sameCommunityProfile['community_enc'] = app_encrypt_secret($community);
    $differentCommunityProfile = $profile;
    $differentCommunityProfile['community_enc'] = app_encrypt_secret('another-community-secret');
    if (app_snmp_profile_communities_match($profile, $sameCommunityProfile) !== true
        || app_snmp_profile_communities_match($profile, $differentCommunityProfile) !== false
        || app_snmp_profile_communities_match($profile, ['version' => '3']) !== null) {
        fwrite(STDERR, "FAIL: profile community comparison returned an incorrect result\n");
        exit(1);
    }
    echo "PASS: alternate v1/v2c profile community comparison returns only a match result\n";

    SNMP::$simulateTimeout = true;
    $timeoutResult = app_diagnose_snmp($printer, $profile);
    $timeoutChecks = array_column($timeoutResult['checks'] ?? [], 'message', 'label');
    if (($timeoutResult['success'] ?? true) !== false
        || !isset($timeoutChecks['Interpretación de SNMPv2c'])
        || !str_contains($timeoutChecks['Interpretación de SNMPv2c'], 'SNMP::VERSION_2C')
        || !str_contains($timeoutChecks['Interpretación de SNMPv2c'], 'comunidad')
        || !str_contains($timeoutChecks['Interpretación de SNMPv2c'], 'muestra SNMP V2 habilitado')) {
        fwrite(STDERR, "FAIL: a v2c timeout did not explain the effective protocol and next checks\n");
        exit(1);
    }
    echo "PASS: v2c timeout includes a protocol-specific explanation and community comparison guidance\n";
} finally {
    if ($createdKey && is_file($keyPath)) {
        unlink($keyPath);
    }
}
