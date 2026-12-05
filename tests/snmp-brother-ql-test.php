<?php
declare(strict_types=1);

/** Brother QL status/MIB regression tests; all SNMP responses are simulated. */
// Run the mocked SNMP diagnostic in CI with the native extension disabled; the test fake
// defines SNMP and provides deterministic GET/WALK replies, so live extension loading
// would bypass the mock and make the test environment-dependent.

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

        public int $valueretrieval = 0;
        public bool $quick_print = false;
        public int $exceptions_enabled = 0;
        public static string $statusPayload = '';

        public function __construct(int $version, string $hostname, string $community, int $timeout, int $retries)
        {
        }

        public function get(string $oid): mixed
        {
            return match ($oid) {
                '.1.3.6.1.2.1.1.1.0' => 'Brother NC-36002w, Firmware Ver.1.00, MID 8V7109',
                '.1.3.6.1.2.1.1.5.0' => 'BRWE86F38BAF1E1',
                '.1.3.6.1.2.1.1.2.0' => '.1.3.6.1.4.1.2435.2.3.9.1',
                '.1.3.6.1.4.1.2435.3.3.9.1.6.1.0' => self::$statusPayload,
                default => false,
            };
        }

        public function walk(string $oid, bool $suffixAsKey = false): array
        {
            return match ($oid) {
                '.1.3.6.1.2.1.43.5.1.1.17' => ['1.1' => 'E0Z457965'],
                '.1.3.6.1.2.1.43.5.1.1.16' => ['1.1' => 'Etiquetas Madero'],
                '.1.3.6.1.2.1.43.10.2.1.4' => ['1.1' => '12414'],
                '.1.3.6.1.2.1.43.10.2.1.3' => ['1.1' => '8'],
                '.1.3.6.1.2.1.43.11.1.1.3' => ['1.1' => '1'],
                '.1.3.6.1.2.1.43.11.1.1.4' => ['1.1' => '1'],
                '.1.3.6.1.2.1.43.11.1.1.5' => ['1.1' => '2'],
                '.1.3.6.1.2.1.43.11.1.1.6' => ['1.1' => 'Thermal'],
                '.1.3.6.1.2.1.43.12.1.1.4' => ['1.1' => 'black'],
                '.1.3.6.1.2.1.43.11.1.1.7' => ['1.1' => '2'],
                '.1.3.6.1.2.1.43.11.1.1.8' => ['1.1' => '10'],
                '.1.3.6.1.2.1.43.11.1.1.9' => ['1.1' => '-2'],
                default => [],
            };
        }

        public function getErrno(): int
        {
            return self::ERRNO_NOERROR;
        }

        public function getError(): string
        {
            return '';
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

$failures = [];
$assert = static function (string $name, mixed $actual, mixed $expected) use (&$failures): void {
    if ($actual !== $expected) {
        $failures[] = $name . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
        return;
    }
    echo "PASS: {$name}\n";
};

$base = array_fill(0, 32, 0);
$base[0] = 0x80;
$base[1] = 0x20;
$base[2] = 0x42;
$base[3] = 0x34;
$base[4] = 0x39; // QL-810W
$base[10] = 62;
$base[11] = 0x0B; // Die-cut labels
$base[18] = 0x00; // Normal status reply
$raw = pack('C*', ...$base);
$hex = 'Hex-STRING: ' . strtoupper(implode(' ', array_map(static fn (int $byte): string => sprintf('%02X', $byte), $base)));

$assert('Brother status parser accepts raw 32-byte response', app_snmp_brother_status_bytes($raw), $base);
$assert('Brother status parser accepts Net-SNMP Hex-STRING', app_snmp_brother_status_bytes($hex), $base);
$assert('Brother status parser rejects wrong byte count', app_snmp_brother_status_bytes('80 20 42 34'), null);
$assert('Brother status parser rejects an unrelated payload header', app_snmp_parse_brother_label_status(str_repeat("X", 32)), null);

$parsed = app_snmp_parse_brother_label_status($raw);
$assert('QL-810W model code interpreted', $parsed['model'] ?? null, 'QL-810W');
$assert('die-cut media interpreted', $parsed['media_label'] ?? null, 'Etiquetas troqueladas');
$assert('die-cut media presence interpreted', $parsed['media_present'] ?? null, true);
$assert('normal media status classified healthy', $parsed['state'] ?? null, 'ok');
$assert('Brother status does not invent media remaining percentage', array_key_exists('remaining_percentage', $parsed ?? []), false);
$assert('Brother status preserves 32-byte raw response as hex', strlen((string) ($parsed['raw_hex'] ?? '')), 95);

$noMedia = $base;
$noMedia[11] = 0x00;
$noMediaParsed = app_snmp_parse_brother_label_status(pack('C*', ...$noMedia));
$assert('no-media status interpreted as absent media', $noMediaParsed['media_present'] ?? null, false);
$assert('no-media state is a warning', $noMediaParsed['state'] ?? null, 'warning');

$continuous = $base;
$continuous[11] = 0x0A;
$continuousParsed = app_snmp_parse_brother_label_status(pack('C*', ...$continuous));
$assert('continuous tape interpreted', $continuousParsed['media_label'] ?? null, 'Cinta continua');

$errors = $base;
$errors[8] = 0x04;
$errors[9] = 0x10 | 0x40;
$errors[18] = 0x02;
$errorParsed = app_snmp_parse_brother_label_status(pack('C*', ...$errors));
$assert('cutter jam bit decoded', in_array('Atasco en el cortador', $errorParsed['errors'] ?? [], true), true);
$assert('cover open bit decoded', in_array('Cubierta abierta', $errorParsed['errors'] ?? [], true), true);
$assert('leading edge detection bit decoded', in_array('Error de detección del borde inicial', $errorParsed['errors'] ?? [], true), true);
$assert('error status byte classified', $errorParsed['status_label'] ?? null, 'El equipo informa que ocurrió un error');
$assert('device error state is warning', $errorParsed['state'] ?? null, 'warning');

$brotherDevice = [
    'object_id' => '.1.3.6.1.4.1.2435.2.3.9.1',
    'description' => 'Brother NC-36002w, Firmware Ver.1.00, MID 8V7109',
];
$assert('Brother enterprise OID identifies manufacturer', app_snmp_vendor_matches($brotherDevice, '2435', ['~\\bbrother\\b~i']), true);
$assert('Brother QL Thermal placeholder detected with unknown value tuple', app_snmp_is_brother_ql_thermal_placeholder($parsed, 'Thermal', 1, 2, 2, -2), true);
$assert('ordinary measurable black toner is not hidden', app_snmp_is_brother_ql_thermal_placeholder($parsed, 'Black toner', 3, 21, 8, 80), false);
$assert('Thermal row from non-Brother device is not hidden', app_snmp_is_brother_ql_thermal_placeholder(null, 'Thermal', 1, 2, 2, -2), false);
$assert('negative Printer-MIB sentinel has no percentage method', app_snmp_supply_percentage_method(2, 10, -2), null);
$assert('negative Printer-MIB sentinel has no calculated percentage', app_snmp_supply_percentage(-2, 10, 2), null);

$storage = dirname(__DIR__) . '/storage';
$keyPath = $storage . '/.application-key';
$createdKey = false;
if (!is_file($keyPath)) {
    if (!is_dir($storage)) {
        mkdir($storage, 0770, true);
    }
    file_put_contents($keyPath, random_bytes(32), LOCK_EX);
    $createdKey = true;
}

try {
    SNMP::$statusPayload = $raw;
    $diagnostic = app_diagnose_snmp(
        ['id' => 71, 'name' => 'Etiquetas Madero', 'ip_address' => '10.10.80.1'],
        [
            'id' => 1,
            'name' => 'Test Brother QL',
            'version' => '1',
            'port' => 161,
            'timeout' => 3,
            'retries' => 1,
            'community_enc' => app_encrypt_secret('brother-test-community'),
        ]
    );
    $assert('full QL diagnostic succeeds', $diagnostic['success'] ?? false, true);
    $assert('full diagnostic includes Brother QL model', $diagnostic['device']['brother_label_status']['model'] ?? null, 'QL-810W');
    $assert('full diagnostic includes Brother media state', $diagnostic['device']['brother_label_status']['media_present'] ?? null, true);
    $assert('full diagnostic preserves Printer-MIB cumulative counter', $diagnostic['device']['counter_details'][0]['value'] ?? null, 12414);
    $assert('full diagnostic current counter remains 12414', $diagnostic['device']['current_counter']['value'] ?? null, 12414);
    $assert('full diagnostic preserves the daily total_pages PrinterLog metric', $diagnostic['device']['page_counters']['total_pages'] ?? null, 12414);
    $assert('full diagnostic has no fake Thermal toner supplies', $diagnostic['supplies'] ?? null, []);
    $assert('ignored Brother Thermal row cannot become a GLPI consumable update', app_glpi_prepare_consumable_updates($diagnostic['supplies'] ?? []) , []);
    $assert('full diagnostic retains omitted Thermal row for explanation', $diagnostic['device']['ignored_printer_mib_supply_rows'][0]['description'] ?? null, 'Thermal');
    $supplyCheck = array_values(array_filter($diagnostic['checks'] ?? [], static fn (array $check): bool => ($check['label'] ?? '') === 'Nivel de consumibles (Printer-MIB)'));
    $assert('full diagnostic explains ignored Thermal row', str_contains((string) ($supplyCheck[0]['message'] ?? ''), 'fila genérica Thermal'), true);
    $brotherCheck = array_values(array_filter($diagnostic['checks'] ?? [], static fn (array $check): bool => ($check['label'] ?? '') === 'Estado del medio Brother'));
    $assert('full diagnostic reports Brother media state check', ($brotherCheck[0]['status'] ?? null), 'ok');
} catch (Throwable $exception) {
    $failures[] = 'full Brother diagnostic threw: ' . $exception->getMessage();
} finally {
    if ($createdKey && is_file($keyPath)) {
        unlink($keyPath);
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    exit(1);
}

echo 'Brother QL regression tests passed: 35 assertions' . "\n";
