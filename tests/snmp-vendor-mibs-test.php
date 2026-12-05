<?php
declare(strict_types=1);

/** CI guard: these are deterministic fake-session tests, not live SNMP probes. */
if (extension_loaded('snmp')) {
    fwrite(STDERR, "ERROR: run this mocked SNMP suite in the isolated no-snmp step.\\n");
    exit(2);
}
/** Read-only HP, Samsung and Xerox vendor MIB contract tests using mocked SNMP replies. */
if (!class_exists('SNMP', false)) {
    class SNMP
    {
        public const ERRNO_NOERROR = 0;
        public const ERRNO_ERROR_IN_REPLY = 2;
        public const ERRNO_TIMEOUT = 4;
        public const ERRNO_ANY = 3;

        public array $getCalls = [];
        public array $walkCalls = [];
        private array $values;
        private array $rows;

        public function __construct(array $values = [], array $rows = [])
        {
            $this->values = $values;
            $this->rows = $rows;
        }
        public function get(string $oid): mixed
        {
            $this->getCalls[] = $oid;
            return $this->values[$oid] ?? false;
        }
        public function walk(string $oid, bool $suffixAsKey = false): array
        {
            $this->walkCalls[] = [$oid, $suffixAsKey];
            return $this->rows[$oid] ?? [];
        }
        public function getErrno(): int { return self::ERRNO_ERROR_IN_REPLY; }
        public function getError(): string { return 'No such name'; }
    }
}

require_once dirname(__DIR__) . '/app/integrations.php';

$assertions = 0;
$failures = [];
$assert = static function (bool $condition, string $message) use (&$assertions, &$failures): void {
    $assertions++;
    if (!$condition) {
        $failures[] = $message;
        fwrite(STDERR, "FAIL: {$message}\n");
    } else {
        echo "PASS: {$message}\n";
    }
};

// HP LaserJet Common MIB fixture reproducing the 131/133/135-138 family.
$hpDevice = [
    'object_id' => '.1.3.6.1.4.1.11.2.3.9.1',
    'description' => 'HP Laser MFP 131 133 135-138; V3.82.01.25',
    'snmp_printer_name' => 'HP Laser MFP 137fnw',
];
$hpValues = [
    '.1.3.6.1.4.1.11.2.3.9.1.1.3.0' => 'Ready',
    '.1.3.6.1.4.1.11.2.3.9.1.1.5.0' => 'Printer',
    '.1.3.6.1.4.1.11.2.3.9.1.1.2.9.0' => '0',
    '.1.3.6.1.4.1.11.2.3.9.1.1.2.10.0' => '0',
    '.1.3.6.1.4.1.11.2.3.9.1.1.2.17.0' => '0',
];
$hpRows = [
    '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.1.1.1' => ['1' => '1573'],
    '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.1.1.3' => ['1' => '0'],
    '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.20' => ['1' => '310'],
    '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.21' => ['1' => '44'],
    '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.23' => ['1' => '2'],
    '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.5.1.1' => ['1' => '35'],
    '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.5.1.2' => ['1' => '19'],
    '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.11' => ['1' => '1000'],
];
$hpSession = new SNMP($hpValues, $hpRows);
$hp = app_snmp_collect_hp_private_details($hpSession, $hpDevice);
$assert(is_array($hp) && $hp['read_only'] === true, 'HP LaserJet Common MIB collector is marked read-only');
$assert(($hp['scalars']['status_display']['value'] ?? null) === 'Ready', 'HP panel status is collected when published');
$assert(($hp['scalars']['paper_jam']['value'] ?? null) === '0', 'HP paper-jam state is collected');
$assert(($hp['page_counters'][0]['values'][0]['value'] ?? null) === '1573', 'HP simplex/media counter is preserved as a separate diagnostic value');
$assert(($hp['scanner']['adf_sheet_count']['rows'][0]['value'] ?? null) === '310', 'HP ADF processed-sheet count is collected');
$assert(($hp['scanner']['flatbed_scan_count']['rows'][0]['value'] ?? null) === '44', 'HP flatbed scan count is collected');
$assert(($hp['supplies']['remaining_life']['rows'][0]['value'] ?? null) === '35', 'HP supply remaining-life information is collected');
$assert(($hp['supplies']['pages_on_supply']['rows'][0]['value'] ?? null) === '1000', 'HP pages printed with the supply are collected');
$hpWalkOids = array_column($hpSession->walkCalls, 0);
$assert(!in_array('.1.3.6.1.4.1.11.2.3.9.1.1.4', $hpWalkOids, true), 'HP job-name object is never queried');
$assert(!in_array('.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.43', $hpWalkOids, true), 'HP scanner charge/configuration writable object is never queried');
$assert(!in_array('.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.16', $hpWalkOids, true), 'HP write-capable supply object is never queried');

// Samsung private MIB: component life is not a page metric; table column 7 is RW.
$samsungDevice = [
    'object_id' => '.1.3.6.1.4.1.236.11.5.11.55.1',
    'description' => 'Samsung network printer',
];
$samsungValues = [
    '.1.3.6.1.4.1.236.11.5.11.55.20.1.1.0' => '12000',
    '.1.3.6.1.4.1.236.11.5.11.55.20.1.3.0' => '8000',
    '.1.3.6.1.4.1.236.11.5.11.55.20.1.5.0' => '6500',
    '.1.3.6.1.4.1.236.11.5.11.55.20.1.7.0' => '3000',
];
$samsungRows = [
    '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.2' => ['1' => '1'],
    '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.3' => ['1' => '2'],
    '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.4' => ['1' => 'A4'],
    '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.5' => ['1' => 'Black'],
    '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.6' => ['1' => '1'],
    '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.8' => ['1' => '1'],
    '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.9' => ['1' => '1500'],
];
$samsungSession = new SNMP($samsungValues, $samsungRows);
$samsung = app_snmp_collect_samsung_private_details($samsungSession, $samsungDevice);
$assert(is_array($samsung) && $samsung['read_only'] === true, 'Samsung extension MIB collector is marked read-only');
$assert(($samsung['component_counters']['drum']['value'] ?? null) === 12000, 'Samsung drum-life counter is collected as component telemetry');
$assert(($samsung['component_counters']['fuser']['value'] ?? null) === 6500, 'Samsung fuser-life counter is collected');
$assert(($samsung['counter_rows'][0]['values'][0]['value'] ?? null) === '1', 'Samsung scmPrtCountTable preserves row index and device type');
$assert(($samsung['counter_rows'][0]['values'][count($samsung['counter_rows'][0]['values']) - 1]['value'] ?? null) === '1500', 'Samsung scmPrtCountTable collects its read-only value column');
$samsungWalkOids = array_column($samsungSession->walkCalls, 0);
$assert(!in_array('.1.3.6.1.4.1.236.11.5.11.55.20.2.1.7', $samsungWalkOids, true), 'Samsung read-write resolution column is excluded');
$assert(!in_array('.1.3.6.1.4.1.236.11.5.11.55.20.1.2.0', $samsungSession->getCalls, true), 'Samsung resettable component-life object is excluded');
$assert(!array_key_exists('total_pages', app_snmp_map_page_counter_values($samsungDevice, [], [])), 'Samsung component-life counters are never misreported as total pages');

// Xerox Host Resources / Printer extension MIB: only allowed read-only columns.
$xeroxDevice = [
    'object_id' => '.1.3.6.1.4.1.253.8.53.1',
    'description' => 'Xerox VersaLink network printer',
];
$xeroxValues = [];
$xeroxRows = [
    '.1.3.6.1.4.1.253.8.55.1.2.1.6' => ['1' => '0x1F'],
    '.1.3.6.1.4.1.253.8.53.3.2.1.5' => ['1' => 'Ready'],
    '.1.3.6.1.4.1.253.8.53.3.2.1.6' => ['1' => '0'],
    '.1.3.6.1.4.1.253.8.53.3.2.1.7' => ['1' => '0'],
    '.1.3.6.1.4.1.253.8.53.20.1.1.2' => ['1' => '.1.3.6.1.2.1.43.11.1.1.9.1.1'],
    '.1.3.6.1.4.1.253.8.53.20.1.1.3' => ['1' => '1'],
    '.1.3.6.1.4.1.253.8.53.20.1.1.4' => ['1' => '3'],
    '.1.3.6.1.4.1.253.8.53.20.1.1.5' => ['1' => 'Black Toner'],
    '.1.3.6.1.4.1.253.8.53.20.1.1.6' => ['1' => '106R'],
    '.1.3.6.1.4.1.253.8.53.17.2.1.3' => ['1' => '3'],
    '.1.3.6.1.4.1.253.8.53.17.2.1.5' => ['1' => '100'],
    '.1.3.6.1.4.1.253.8.53.17.2.1.7' => ['1' => 'Paper tray low'],
    '.1.3.6.1.4.1.253.8.53.17.2.1.10' => ['1' => 'Paper supply alert'],
];
$xeroxSession = new SNMP($xeroxValues, $xeroxRows);
$xerox = app_snmp_collect_xerox_private_details($xeroxSession, $xeroxDevice);
$assert(is_array($xerox) && $xerox['read_only'] === true, 'Xerox extension MIB collector is marked read-only');
$assert(($xerox['printer_mib_group_support']['value'] ?? null) === '0x1F', 'Xerox Printer-MIB implementation mask is collected');
$assert(in_array('.1.3.6.1.4.1.253.8.55.1.2.1.6', array_column($xeroxSession->walkCalls, 0), true), 'Xerox Printer-MIB group support is read from xcmPrtBaseTable row 1');
$assert(($xerox['tables']['device_status']['rows'][0]['values']['x_status'] ?? null) === 'Ready', 'Xerox extended device status is collected');
$assert(($xerox['tables']['supplies']['rows'][0]['values']['description'] ?? null) === 'Black Toner', 'Xerox supply metadata includes description');
$assert(($xerox['tables']['supplies']['rows'][0]['values']['part_number'] ?? null) === '106R', 'Xerox supply metadata includes part number');
$assert(($xerox['tables']['alerts']['rows'][0]['values']['description'] ?? null) === 'Paper tray low', 'Xerox alert table exposes read-only description');
$xeroxWalkOids = array_column($xeroxSession->walkCalls, 0);
$assert(!in_array('.1.3.6.1.4.1.253.8.53.17.2.1.2', $xeroxWalkOids, true), 'Xerox alert RowStatus writable column is excluded');
foreach (['.1.3.6.1.4.1.253.8.53.17.2.1.12', '.1.3.6.1.4.1.253.8.53.17.2.1.13', '.1.3.6.1.4.1.253.8.53.17.2.1.14', '.1.3.6.1.4.1.253.8.53.17.2.1.15'] as $writeColumn) {
    $assert(!in_array($writeColumn, $xeroxWalkOids, true), 'Xerox writable alert reference column is excluded: ' . $writeColumn);
}
$assert(!in_array('.1.3.6.1.4.1.253.8.53.20.2.1.6', $xeroxWalkOids, true), 'Xerox detailed supplies write-capable columns are excluded');

$assert(app_snmp_collect_hp_private_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.641.1', 'description' => 'Lexmark MX522']) === null, 'HP collector does not query non-HP devices');
$assert(app_snmp_collect_samsung_private_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.11.1', 'description' => 'HP LaserJet']) === null, 'Samsung collector does not query HP devices');
$assert(app_snmp_collect_xerox_private_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.11.1', 'description' => 'HP LaserJet']) === null, 'Xerox collector does not query HP devices');
$assert((app_snmp_collect_hp_private_details(new SNMP(), $hpDevice)['available_object_count'] ?? -1) === 0, 'HP firmware that rejects every private OID reports zero available, not a false-positive result');
$assert((app_snmp_collect_samsung_private_details(new SNMP(), $samsungDevice)['available_object_count'] ?? -1) === 0, 'Samsung firmware that rejects every private OID reports zero available');
$assert((app_snmp_collect_xerox_private_details(new SNMP(), $xeroxDevice)['available_object_count'] ?? -1) === 0, 'Xerox firmware that rejects every private OID reports zero available');
$uiSource = file_get_contents(dirname(__DIR__) . '/public/assets/app.js');
$assert(is_string($uiSource) && str_contains($uiSource, 'Detalles HP LaserJet Common MIB'), 'HP private MIB diagnostics are rendered in the diagnostic UI');
$assert(is_string($uiSource) && str_contains($uiSource, 'Detalles SAMSUNG-PRINTER-EXT-MIB'), 'Samsung private MIB diagnostics are rendered in the diagnostic UI');
$assert(is_string($uiSource) && str_contains($uiSource, 'Detalles Xerox Host Resources / Printer MIB'), 'Xerox private MIB diagnostics are rendered in the diagnostic UI');

if ($failures !== []) {
    fwrite(STDERR, 'Vendor MIB tests failed: ' . count($failures) . " of {$assertions} assertions\n");
    exit(1);
}
echo "Vendor MIB tests passed: {$assertions} assertions\n";
