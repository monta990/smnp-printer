<?php
declare(strict_types=1);

/** CI guard: these are deterministic fake-session tests, not live SNMP probes. */
if (extension_loaded('snmp')) {
    fwrite(STDERR, "ERROR: run this mocked SNMP suite in the isolated no-snmp step.\\n");
    exit(2);
}
/** Contract tests for standard IF-MIB/IP-MIB network discovery and current-counter fallback. */
if (!class_exists('SNMP', false)) {
    class SNMP
    {
        public const ERRNO_NOERROR = 0;
        public const ERRNO_ERROR_IN_REPLY = 2;
        public const ERRNO_ANY = 3;

        public array $walks = [];
        public array $errors = [];

        public function walk(string $oid, bool $suffixAsKey = false): array
        {
            return $this->walks[$oid] ?? [];
        }

        public function get(string $oid): mixed
        {
            return false;
        }

        public function getErrno(): int
        {
            return self::ERRNO_NOERROR;
        }

        public function getError(): string
        {
            return '';
        }
    }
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

$session = new SNMP();
$session->walks = [
    '.1.3.6.1.2.1.4.20.1.2' => [
        '.1.3.6.1.2.1.4.20.1.2.10.10.90.100' => '1',
        '.1.3.6.1.2.1.4.20.1.2.10.10.90.101' => '2',
        '.1.3.6.1.2.1.4.20.1.2.192.168.1.50' => '3',
    ],
    '.1.3.6.1.2.1.4.20.1.3' => [
        '.1.3.6.1.2.1.4.20.1.3.10.10.90.100' => '255.255.255.0',
        '.1.3.6.1.2.1.4.20.1.3.10.10.90.101' => '255.255.255.0',
        '.1.3.6.1.2.1.4.20.1.3.192.168.1.50' => '255.255.255.0',
    ],
    '.1.3.6.1.2.1.2.2.1.6' => [
        '.1.3.6.1.2.1.2.2.1.6.1' => '00:11:22:33:44:55',
        '.1.3.6.1.2.1.2.2.1.6.2' => 'Hex-STRING: 00 07 4D 6B C2 A8',
        '.1.3.6.1.2.1.2.2.1.6.3' => "\x00\x25\x96\x12\x34\x56",
    ],
    '.1.3.6.1.2.1.2.2.1.2' => [
        '.1.3.6.1.2.1.2.2.1.2.1' => 'ethernet0',
        '.1.3.6.1.2.1.2.2.1.2.2' => 'ethernet1',
        '.1.3.6.1.2.1.2.2.1.2.3' => 'wireless0',
    ],
    '.1.3.6.1.2.1.2.2.1.3' => [
        '.1.3.6.1.2.1.2.2.1.3.1' => '6',
        '.1.3.6.1.2.1.2.2.1.3.2' => '6',
        '.1.3.6.1.2.1.2.2.1.3.3' => '71',
    ],
];

$device = ['ip_address' => '10.10.90.101', 'description' => 'HP LaserJet network printer'];
$network = app_snmp_collect_standard_network_details($session, $device);
$assert('IF-MIB MAC rows are joined to IP-MIB address rows by ifIndex', count($network['network_interfaces']), 3);
$assert('MAC selection uses the exact configured management IP', $network['identity_mac'] ?? null, '00:07:4D:6B:C2:A8');
$assert('MAC selection points to the matching interface description', $network['identity_interface']['description'] ?? null, 'ethernet1');
$assert('IP address and netmask are exposed for the selected interface', [$network['identity_interface']['ip_address'] ?? null, $network['identity_interface']['netmask'] ?? null], ['10.10.90.101', '255.255.255.0']);
$assert('MAC selection reports the exact-match state', $network['identity_mac_status'] ?? null, 'matched_configured_ip');
$assert('Interface rows expose MAC and IP details for other network adapters', [$network['network_interfaces'][0]['ip_address'] ?? null, $network['network_interfaces'][0]['mac_address'] ?? null], ['10.10.90.100', '00:11:22:33:44:55']);
$assert('Binary PhysAddress preserves a leading zero octet before normalization', app_normalize_mac_address("\x00\x25\x96\x12\x34\x56"), '00:25:96:12:34:56');
$assert('RFC 4293 ipAddressTable IPv4 index is decoded', app_snmp_ip_address_from_ip_mib_index('1.4.10.20.30.40'), '10.20.30.40');
$ipv4ModernSession = new SNMP();
$ipv4ModernSession->walks = [
    '.1.3.6.1.2.1.4.34.1.3' => ['.1.3.6.1.2.1.4.34.1.3.1.4.10.20.30.40' => '8'],
    '.1.3.6.1.2.1.2.2.1.6' => ['.1.3.6.1.2.1.2.2.1.6.8' => '00:25:96:10:20:30'],
    '.1.3.6.1.2.1.2.2.1.2' => ['.1.3.6.1.2.1.2.2.1.2.8' => 'ethernet-modern-ipv4'],
    '.1.3.6.1.2.1.2.2.1.3' => ['.1.3.6.1.2.1.2.2.1.3.8' => '6'],
];
$ipv4ModernNetwork = app_snmp_collect_standard_network_details($ipv4ModernSession, ['ip_address' => '10.20.30.40']);
$assert('Modern IP-MIB maps an IPv4 address to its IF-MIB MAC without the deprecated table', [$ipv4ModernNetwork['identity_mac'] ?? null, $ipv4ModernNetwork['identity_mac_status'] ?? null], ['00:25:96:10:20:30', 'matched_configured_ip']);
$assert('RFC 4293 ipAddressTable IPv6 index is decoded', app_snmp_ip_address_from_ip_mib_index('2.16.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.1'), '2001:db8::1');
$assert('Scoped IPv6 indexes are not guessed without a verified scope mapping', app_snmp_ip_address_from_ip_mib_index('4.20.254.128.0.0.0.0.0.0.0.0.0.0.0.0.0.1.0.0.0.7'), null);

$ipv6Session = new SNMP();
$ipv6Session->walks = [
    '.1.3.6.1.2.1.4.34.1.3' => [
        '.1.3.6.1.2.1.4.34.1.3.2.16.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.1' => '9',
    ],
    '.1.3.6.1.2.1.2.2.1.6' => ['.1.3.6.1.2.1.2.2.1.6.9' => '00:25:96:AA:BB:CC'],
    '.1.3.6.1.2.1.2.2.1.2' => ['.1.3.6.1.2.1.2.2.1.2.9' => 'ethernet-ipv6'],
    '.1.3.6.1.2.1.2.2.1.3' => ['.1.3.6.1.2.1.2.2.1.3.9' => '6'],
];
$ipv6Network = app_snmp_collect_standard_network_details($ipv6Session, ['ip_address' => '2001:db8::1']);
$assert('Modern IP-MIB maps an IPv6 address to its IF-MIB MAC by ifIndex', [$ipv6Network['identity_mac'] ?? null, $ipv6Network['identity_mac_status'] ?? null], ['00:25:96:AA:BB:CC', 'matched_configured_ip']);
$assert('IPv6 network interfaces do not invent an IPv4 netmask', $ipv6Network['identity_interface']['netmask'] ?? null, null);

$missingIp = app_snmp_collect_standard_network_details($session, ['ip_address' => '10.10.90.250']);
$assert('No exact IP-to-interface match never selects the first available MAC', $missingIp['identity_mac'] ?? null, null);
$assert('No exact match is reported explicitly', $missingIp['identity_mac_status'] ?? null, 'no_exact_interface_ip_match');

$maclessSession = new SNMP();
$maclessSession->walks = [
    '.1.3.6.1.2.1.4.20.1.2' => ['.1.3.6.1.2.1.4.20.1.2.10.10.90.158' => '7'],
    '.1.3.6.1.2.1.2.2.1.2' => ['.1.3.6.1.2.1.2.2.1.2.7' => 'printer-port'],
];
$macless = app_snmp_collect_standard_network_details($maclessSession, ['ip_address' => '10.10.90.158']);
$assert('An interface IP without ifPhysAddress is retained for diagnosis', $macless['network_interfaces'][0]['ip_address'] ?? null, '10.10.90.158');
$assert('A matching IP without a MAC cannot be used as identity', $macless['identity_mac_status'] ?? null, 'matching_ip_without_mac');

$zebra = [
    'object_id' => '.1.3.6.1.4.1.10642.1.1',
    'description' => 'Zebra Technologies ZT230',
    'counter_details' => [],
    'page_counters' => ['prints' => 923098],
];
$standardCounter = app_glpi_prepare_page_counter($zebra);
$logMetrics = app_glpi_prepare_printer_log_metrics($zebra, $standardCounter);
$currentCounter = app_glpi_prepare_current_counter($zebra, $logMetrics);
$assert('A Zebra historical prints metric becomes the current asset counter fallback', $currentCounter['value'] ?? null, 923098);
$assert('Zebra current counter fallback preserves the prints source', $currentCounter['metric'] ?? null, 'prints');
$assert('Zebra current counter is labelled as labels, not pages', [$currentCounter['display_label'] ?? null, $currentCounter['unit_label'] ?? null], ['Contador acumulado de etiquetas', 'etiquetas']);
$assert('Zebra PrinterLog metrics are not reclassified into total_pages', array_keys($logMetrics), ['prints']);

$vendorPages = [
    'counter_details' => [],
    'page_counters' => ['total_pages' => 12345, 'prints' => 12350],
];
$vendorPageMetrics = app_glpi_prepare_printer_log_metrics($vendorPages, app_glpi_prepare_page_counter($vendorPages));
$vendorPageCounter = app_glpi_prepare_current_counter($vendorPages, $vendorPageMetrics);
$assert('Manufacturer total_pages is preferred over secondary prints when Printer-MIB is absent', [$vendorPageCounter['value'] ?? null, $vendorPageCounter['metric'] ?? null], [12345, 'total_pages']);

$printsOnly = ['counter_details' => [], 'page_counters' => ['prints' => 9876]];
$printsMetrics = app_glpi_prepare_printer_log_metrics($printsOnly, app_glpi_prepare_page_counter($printsOnly));
$printsCounter = app_glpi_prepare_current_counter($printsOnly, $printsMetrics);
$assert('A non-Zebra manufacturer prints metric can become its current asset counter', [$printsCounter['value'] ?? null, $printsCounter['unit_label'] ?? null], [9876, 'impresiones']);

$secondaryOnly = ['counter_details' => [], 'page_counters' => ['bw_prints' => 4500, 'color_prints' => 550]];
$secondaryMetrics = app_glpi_prepare_printer_log_metrics($secondaryOnly, app_glpi_prepare_page_counter($secondaryOnly));
$secondaryCounter = app_glpi_prepare_current_counter($secondaryOnly, $secondaryMetrics);
$assert('Separate B/W and color subtotals are not summed into a fabricated current total', $secondaryCounter['value'] ?? null, null);

$zebraConflict = app_snmp_collect_network_details($session, $device, [
    'network_interfaces' => [['index' => '2', 'ip_address' => '10.10.90.101', 'mac_address' => '00:AA:BB:CC:DD:EE']],
    'identity_mac' => '00:AA:BB:CC:DD:EE',
    'identity_mac_status' => 'matched_configured_ip',
    'identity_interface' => ['index' => '2', 'ip_address' => '10.10.90.101'],
]);
$assert('Conflicting vendor and standard MIB MAC results block identity selection', $zebraConflict['identity_mac_status'] ?? null, 'conflicting_mac_sources');
$assert('Conflicting vendor and standard MIB MAC results do not expose an identity MAC', $zebraConflict['identity_mac'] ?? null, null);

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "All standard network MIB and current-counter regressions passed.\n";