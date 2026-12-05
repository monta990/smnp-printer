<?php
declare(strict_types=1);

/** CI guard: these are deterministic fake-session tests, not live SNMP probes. */
if (extension_loaded('snmp')) {
    fwrite(STDERR, "ERROR: run this mocked SNMP suite in the isolated no-snmp step.\\n");
    exit(2);
}
/** Read-only contract tests for the documented Lexmark Private MIB objects; no live printer is contacted. */
if (!class_exists('SNMP', false)) {
    class SNMP
    {
        public const ERRNO_NOERROR = 0;
        public const ERRNO_ERROR_IN_REPLY = 2;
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

        public function getErrno(): int
        {
            return self::ERRNO_ERROR_IN_REPLY;
        }

        public function getError(): string
        {
            return 'No such name';
        }
    }
}

require_once dirname(__DIR__) . '/app/integrations.php';

$failures = [];
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$assertions): void {
    $assertions++;
    if (!$condition) {
        $failures[] = $message;
        echo "FAIL: {$message}\n";
        return;
    }
    echo "PASS: {$message}\n";
};

$device = [
    'object_id' => 'iso.3.6.1.4.1.641.52.71107184',
    'description' => 'Lexmark MX522adhe version MXTGM.250.257 kernel 6.6.86-yocto-standard All-N-1',
    'ip_address' => '10.10.71.142',
    'counter_details' => [['index' => '1.1', 'value' => 102061, 'unit' => 7]],
];
$assert(app_snmp_vendor_matches($device, '641', ['~\\blexmark\\b~i']), 'MX522adhe enterprise OID and description identify Lexmark');
$assert(app_snmp_vendor_name($device) === 'Lexmark', 'Lexmark MX522adhe resolves to Lexmark, not a model-family guess');
$assert(!app_snmp_vendor_matches($device, '2385', ['~\\bsharp\\b~i', '~mx[- ]?\\d~i']), 'Lexmark enterprise OID blocks Sharp MX model-name false positives');
$sharpProbe = new SNMP();
$assert(app_snmp_collect_sharp_private_details($sharpProbe, $device) === null, 'Lexmark MX522adhe never activates the Sharp private MIB collector');
$assert($sharpProbe->getCalls === [] && $sharpProbe->walkCalls === [], 'No Sharp private OIDs are queried for a Lexmark enterprise identity');
$conflictingText = $device;
$conflictingText['description'] = 'Sharp MX-522 network printer';
$assert(app_snmp_vendor_name($conflictingText) === 'Lexmark', 'A known Lexmark sysObjectID remains authoritative over conflicting description text');
$assert(app_snmp_collect_sharp_private_details(new SNMP(), $conflictingText) === null, 'Conflicting Sharp text cannot override the Lexmark enterprise OID');
$sharpDevice = [
    'object_id' => '.1.3.6.1.4.1.2385.1.1.1',
    'description' => 'SHARP MX-4071 network printer',
];
$assert(app_snmp_vendor_name($sharpDevice) === 'Sharp', 'A Sharp enterprise OID still resolves to Sharp');
$assert(is_array(app_snmp_collect_sharp_private_details(new SNMP(), $sharpDevice)), 'A Sharp enterprise OID activates the Sharp private MIB collector');
$ambiguousMx = ['object_id' => '.1.3.6.1.4.1.99999.1', 'description' => 'MX522adhe network printer'];
$assert(app_snmp_vendor_name($ambiguousMx) === null, 'An unverified generic MX model is not classified as Sharp');
$assert(app_snmp_collect_lexmark_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.99999.1']) === null, 'Non-Lexmark device does not trigger Lexmark private MIB queries');

$values = [
    '.1.3.6.1.4.1.641.2.1.5.1.0' => '102061',
    '.1.3.6.1.4.1.641.2.1.5.2.0' => '98700',
    '.1.3.6.1.4.1.641.2.1.5.3.0' => '3361',
    '.1.3.6.1.4.1.641.1.1.1.0' => 'MXTGM.250.257',
    '.1.3.6.1.4.1.641.1.1.13.0' => 'Network Printer',
    '.1.3.6.1.4.1.641.1.1.14.0' => 'Lexmark Network Adapter',
    '.1.3.6.1.4.1.641.1.1.15.0' => 'SNMP;TCP/IP',
    '.1.3.6.1.4.1.641.1.7.1.0' => 'Ethernet',
    '.1.3.6.1.4.1.641.1.7.2.0' => '1000',
    '.1.3.6.1.4.1.641.1.7.3.0' => '1',
    '.1.3.6.1.4.1.641.1.7.4.0' => '78:8C:77:41:6E:86',
    '.1.3.6.1.4.1.641.1.7.5.0' => '00:00:00:00:00:00',
];
$rows = [
    '.1.3.6.1.4.1.641.2.1.2.1' => [
        '2.1' => 'ImpCuliacan',
        '3.1' => 'MFG:Lexmark;CMD:PCL;MDL:MX522adhe',
        '4.1' => 'MXTGM.250.257',
        '6.1' => '701732840Z6G4',
    ],
    '.1.3.6.1.4.1.641.2.1.3.1' => [
        '2.1' => '1', '3.1' => '1', '4.1' => '1', '5.1' => '1',
        '6.1' => '1', '7.1' => '1', '8.1' => '1', '9.1' => '1',
        '10.1' => '1', '11.1' => '1', '12.1' => '1', '13.1' => '1',
        '14.1' => '1', '15.1' => '1',
    ],
];
$session = new SNMP($values, $rows);
$details = app_snmp_collect_lexmark_details($session, $device);
$assert(is_array($details) && ($details['read_only'] ?? false) === true, 'Lexmark collector is explicitly read-only');
$assert(($details['counters']['total_pages']['value'] ?? null) === 102061, 'Lexmark pgTotal reads the cumulative total');
$assert(($details['counters']['monochrome_pages']['value'] ?? null) === 98700, 'Lexmark pgMono reads monochrome pages');
$assert(($details['counters']['color_pages']['value'] ?? null) === 3361, 'Lexmark pgColor reads color pages when the model publishes them');
$assert(count($details['counters']) === 3, 'Only pgTotal, pgMono and pgColor defined by LEXMARK-PVT-MIB are queried');
$assert(($details['printer_info'][0]['name'] ?? null) === 'ImpCuliacan', 'Lexmark printer information table returns the configured device name');
$assert(($details['printer_info'][0]['peripheral_id'] ?? null) === 'MFG:Lexmark;CMD:PCL;MDL:MX522adhe', 'Lexmark printer information includes IEEE-1284 peripheral ID');
$assert(($details['printer_info'][0]['firmware_revision'] ?? null) === 'MXTGM.250.257', 'Lexmark private printer information includes firmware revision');
$assert(($details['printer_info'][0]['serial'] ?? null) === '701732840Z6G4', 'Lexmark private-MIB serial is visible as informational data');
$assert(($details['printer_info'][0]['serial_is_informational'] ?? false) === true, 'Private-MIB serial is not promoted to identity automatically');
$assert(($details['status'][0]['values'][3]['display'] ?? null) === 'Sin atasco', 'Lexmark printer status enum is decoded');
$assert(($details['status'][0]['values'][9]['display'] ?? null) === 'En línea', 'Lexmark online status enum is decoded');
$assert(($details['adapter']['firmware_revision']['value'] ?? null) === 'MXTGM.250.257', 'Lexmark network adapter firmware is exposed when published');
$assert(($details['adapter']['device_type']['value'] ?? null) === 'Network Printer', 'Lexmark adapter device type is exposed when published');
$assert(($details['adapter']['adapter_name']['value'] ?? null) === 'Lexmark Network Adapter', 'Lexmark adapter name is exposed when published');
$assert(($details['adapter']['mac_uaa']['value'] ?? null) === '78:8C:77:41:6E:86', 'Lexmark adapter UAA MAC is informational only');
$assert(count($details['status']) === 1 && count($details['printer_info']) === 1, 'Only documented printer information and status tables are exposed');
$assert(!in_array('.1.3.6.1.4.1.641.1.1.12.1', array_column($session->walkCalls, 0), true), 'Lexmark current-job table is not queried');
$assert(!in_array('.1.3.6.1.4.1.641.2.1.6.1', array_column($session->walkCalls, 0), true), 'No undocumented Lexmark alert table is queried');
$assert(!in_array('.1.3.6.1.4.1.641.2.1.5.7.0', $session->getCalls, true), 'No undocumented Lexmark private copy counter is queried');
$assert(count($session->getCalls) === count(array_unique($session->getCalls)), 'Each private scalar OID is queried only once per diagnostic');

$metrics = app_snmp_collect_page_counters($session, $device, null, $details);
$assert(($metrics['total_pages'] ?? null) === 102061, 'Standard Printer-MIB total remains the primary total_pages metric');
$assert(($metrics['bw_pages'] ?? null) === 98700, 'Lexmark pgMono maps to PrinterLog bw_pages');
$assert(($metrics['color_pages'] ?? null) === 3361, 'Lexmark pgColor maps to PrinterLog color_pages');
$assert(!array_key_exists('bw_copies', $metrics) && !array_key_exists('color_copies', $metrics), 'Undocumented Lexmark copy counters are not synthesized');
$assert(!array_key_exists('copies', $metrics) && !array_key_exists('faxed', $metrics) && !array_key_exists('scanned', $metrics), 'Undocumented Lexmark copy/fax/scan totals are not created');

$withoutStandardCounter = $device;
$withoutStandardCounter['counter_details'] = [];
$fallbackMetrics = app_snmp_map_page_counter_values($withoutStandardCounter, [
    'lexmark_total' => '102061', 'lexmark_bw_pages' => '98700', 'lexmark_color_pages' => '3361',
], []);
$assert(($fallbackMetrics['total_pages'] ?? null) === 102061 && ($fallbackMetrics['bw_pages'] ?? null) === 98700 && ($fallbackMetrics['color_pages'] ?? null) === 3361, 'Lexmark pgTotal/pgMono/pgColor fill missing Printer-MIB counter metrics');
$assert(app_snmp_map_page_counter_values(['object_id' => '.1.3.6.1.4.1.99999.1'], ['lexmark_total' => '999'], []) === [], 'Lexmark private counters are not mapped onto other vendors');

$emptySession = new SNMP();
$emptyDetails = app_snmp_collect_lexmark_details($emptySession, $device);
$assert(($emptyDetails['available_counter_count'] ?? null) === 0, 'Unsupported Lexmark private OIDs remain unavailable, not fabricated');
$emptyDevice = $device;
$emptyDevice['counter_details'] = [];
$emptyMetrics = app_snmp_collect_page_counters($emptySession, $emptyDevice, null, $emptyDetails);
$assert(!array_key_exists('total_pages', $emptyMetrics) && !array_key_exists('bw_pages', $emptyMetrics) && !array_key_exists('color_pages', $emptyMetrics), 'Unsupported private counters do not create empty history fields');

if ($failures !== []) {
    fwrite(STDERR, 'Lexmark MIB tests failed: ' . count($failures) . " of {$assertions} assertions\n");
    exit(1);
}
echo "Lexmark MIB tests passed: {$assertions} assertions\n";
