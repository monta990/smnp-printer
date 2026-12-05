<?php
declare(strict_types=1);

/** CI guard: these are deterministic fake-session tests, not live SNMP probes. */
if (extension_loaded('snmp')) {
    fwrite(STDERR, "ERROR: run this mocked SNMP suite in the isolated no-snmp step.\\n");
    exit(2);
}
/** Contract tests for Zebra ZBR-MIB values; no real printer is contacted. */
if (!class_exists('SNMP', false)) {
    class SNMP
    {
        public const ERRNO_NOERROR = 0;
        public const ERRNO_ERROR_IN_REPLY = 2;
        public const ERRNO_ANY = 3;

        public array $getCounts = [];
        public bool $failMediaSerialWalk = false;
        public bool $duplicateTargetIp = false;

        private array $values = [
            '.1.3.6.1.4.1.10642.1.1.0' => 'ZT230-203dpi',
            '.1.3.6.1.4.1.10642.1.2.0' => 'V72.18.2Z',
            '.1.3.6.1.4.1.10642.1.3.0' => 'MANUFACTURER:Zebra Technologies;MODEL:ZT230;COMMAND SET:ZPL',
            '.1.3.6.1.4.1.10642.1.6.0' => '1',
            '.1.3.6.1.4.1.10642.1.9.0' => 'ZEBRA-UNIQUE-01',
            '.1.3.6.1.4.1.10642.1.10.0' => 'Zebra ZT230 Device ID',
            '.1.3.6.1.4.1.10642.2.3.27.0' => 'ZT230-SERIAL-CANDIDATE',
            '.1.3.6.1.4.1.10642.21.1.0' => 'MLB-SERIAL-01',
            '.1.3.6.1.4.1.10642.21.13.0' => 'HEAD-SERIAL-01',
            '.1.3.6.1.4.1.10642.3.1.7.0' => '456789',
            '.1.3.6.1.4.1.10642.3.1.8.0' => '123456',
            '.1.3.6.1.4.1.10642.47.1.2.0' => '1',
            '.1.3.6.1.4.1.10642.47.1.3.0' => 'P/N-RIBBON',
            '.1.3.6.1.4.1.10642.47.1.4.0' => 'RIBBON-SERIAL',
            '.1.3.6.1.4.1.10642.47.1.5.0' => 'wax-resin',
            '.1.3.6.1.4.1.10642.47.1.6.0' => '110',
            '.1.3.6.1.4.1.10642.47.1.7.0' => '300',
            '.1.3.6.1.4.1.10642.47.1.8.0' => '120',
        ];

        public function get(string $oid): mixed
        {
            $this->getCounts[$oid] = ($this->getCounts[$oid] ?? 0) + 1;
            return $this->values[$oid] ?? false;
        }

        public function walk(string $oid, bool $suffixAsKey = false): array
        {
            if ($this->failMediaSerialWalk && $oid === '.1.3.6.1.4.1.10642.48.1.4.1.4') {
                return [];
            }
            $rows = [
                '.1.3.6.1.4.1.10642.20.10.20.5.2.1.1' => ['1' => '1', '2' => '2'],
                '.1.3.6.1.4.1.10642.20.10.20.5.2.1.2' => ['1' => '00:07:4D:11:22:33', '2' => '00:07:4D:6B:C2:A8'],
                '.1.3.6.1.4.1.10642.20.10.20.15.2.1.2' => $this->duplicateTargetIp
                    ? ['1' => '10.10.90.158', '2' => '10.10.90.158']
                    : ['1' => '172.16.0.250', '2' => '10.10.90.158'],
                '.1.3.6.1.4.1.10642.48.1.4.1.2' => ['1' => '1'],
                '.1.3.6.1.4.1.10642.48.1.4.1.3' => ['1' => 'MEDIA-PART-01'],
                '.1.3.6.1.4.1.10642.48.1.4.1.4' => ['1' => 'MEDIA-SERIAL-01'],
                '.1.3.6.1.4.1.10642.48.1.4.1.9' => ['1' => '2000'],
                '.1.3.6.1.4.1.10642.48.1.4.1.10' => ['1' => '500'],
            ];
            return $rows[$oid] ?? [];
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
$assert = static function (string $name, mixed $actual, mixed $expected) use (&$failures): void {
    if ($actual !== $expected) {
        $failures[] = $name . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
        return;
    }
    echo "PASS: {$name}\n";
};

$zebra = [
    'object_id' => '.1.3.6.1.4.1.10642.1.1',
    'description' => 'Zebra Technologies ZT230-203dpi / internal wired',
    'ip_address' => '10.10.90.158',
];
$assert('Zebra enterprise OID identifies vendor', app_snmp_vendor_matches($zebra, '10642', ['~\\bzebra\\b~i']), true);
$assert('non-Zebra object is not handled by Zebra collector', app_snmp_collect_zebra_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.99999.1']) === null, true);

$session = new SNMP();
$details = app_snmp_collect_zebra_details($session, $zebra);
$assert('Zebra model OID is read', $details['objects']['model']['value'] ?? null, 'ZT230-203dpi');
$assert('Zebra MAC is joined to the interface whose IP matches the configured printer IP', $details['identity_mac'] ?? null, '00:07:4D:6B:C2:A8');
$assert('Zebra identity interface is the matching wired interface', $details['identity_interface']['type_label'] ?? null, 'Ethernet interno');
$assert('Other Zebra interfaces are retained for diagnostics but not selected as identity', $details['network_interfaces'][0]['mac_address'] ?? null, '00:07:4D:11:22:33');
$assert('Zebra identity status records exact IP match', $details['identity_mac_status'] ?? null, 'matched_configured_ip');
$assert('Zebra firmware OID is read', $details['objects']['firmware']['value'] ?? null, 'V72.18.2Z');
$assert('Zebra Plug-and-Play identification is read', $details['objects']['plug_and_play']['value'] ?? null, 'MANUFACTURER:Zebra Technologies;MODEL:ZT230;COMMAND SET:ZPL');
$assert('Zebra power serial is shown only as a candidate', $details['objects']['power_serial_candidate']['value'] ?? null, 'ZT230-SERIAL-CANDIDATE');
$assert('Zebra unique identifier is not relabeled as printer serial', str_contains($details['objects']['unique_id']['label'] ?? '', 'no validado como serie de impresora'), true);
$assert('main logic board serial is separate component identifier', str_contains($details['objects']['mlb_serial']['label'] ?? '', 'no es la serie del equipo'), true);
$assert('printhead serial is separate component identifier', str_contains($details['objects']['printhead_serial']['label'] ?? '', 'no es la serie del equipo'), true);
$assert('Zebra total label count is read', $details['objects']['total_labels']['value'] ?? null, '456789');
$assert('ribbon remaining percentage is derived only from same unit', $details['objects']['ribbon_remaining_percentage']['value'] ?? null, 40);
$assert('loaded media row selected and remaining labels percentage calculated', $details['loaded_media'][0]['remaining_percentage'] ?? null, 25);
$assert('media roll serial is exposed only as media serial', $details['loaded_media'][0]['serial'] ?? null, 'MEDIA-SERIAL-01');

$metrics = app_snmp_map_page_counter_values($zebra, ['zebra_total_labels' => '456789'], []);
$assert('Zebra total labels maps to PrinterLog prints', $metrics['prints'] ?? null, 456789);
$assert('Zebra label count is not falsely mapped to pages', array_key_exists('total_pages', $metrics), false);
$assert('Zebra lifetime label OID is read only once per diagnostic', $session->getCounts['.1.3.6.1.4.1.10642.3.1.7.0'] ?? 0, 1);
$assert('Zebra media table errors are retained in diagnostics', is_array($details['media_errors'] ?? null), true);
$errorSession = new SNMP();
$errorSession->failMediaSerialWalk = true;
$errorDetails = app_snmp_collect_zebra_details($errorSession, $zebra);
$assert('Missing Zebra media column preserves the SNMP agent error', $errorDetails['media_errors']['serial']['message'] ?? null, 'No such name');

$counterSession = new SNMP();
$counterDetails = app_snmp_collect_zebra_details($counterSession, $zebra);
$integratedMetrics = app_snmp_collect_page_counters($counterSession, $zebra, $counterDetails);
$assert('Zebra integrated counter collector stores label odometer as prints', $integratedMetrics['prints'] ?? null, 456789);
$assert('Integrated Zebra counter collector does not issue a duplicate lifetime GET', $counterSession->getCounts['.1.3.6.1.4.1.10642.3.1.7.0'] ?? 0, 1);
$assert('Power serial candidate is not emitted as the asset serial metric', array_key_exists('serial', $integratedMetrics), false);

$ambiguousNetworkSession = new SNMP();
$ambiguousNetworkSession->duplicateTargetIp = true;
$ambiguousNetworkDetails = app_snmp_collect_zebra_details($ambiguousNetworkSession, $zebra);
$assert('Ambiguous Zebra interface IP does not select an arbitrary MAC', $ambiguousNetworkDetails['identity_mac'] ?? null, null);
$assert('Ambiguous Zebra interface IP is explicitly reported', $ambiguousNetworkDetails['identity_mac_status'] ?? null, 'ambiguous_interface_ip');
$assert('MAC normalization accepts separators and case variants', app_normalize_mac_address('00-07-4d-6b-c2-a8'), '00:07:4D:6B:C2:A8');
$assert('MAC normalization strips the Net-SNMP Hex-STRING type prefix', app_normalize_mac_address('Hex-STRING: 00 07 4D 6B C2 A8'), '00:07:4D:6B:C2:A8');
$assert('MAC normalization rejects multicast addresses', app_normalize_mac_address('01:00:5E:00:00:01'), null);
$assert('GLPI V1 UUID search option resolves dynamically by field/table', app_glpi_v1_search_option_id([
    5 => ['field' => 'serial', 'table' => 'glpi_printers'],
    80 => ['field' => 'uuid', 'table' => 'glpi_printers'],
], 'uuid', 'glpi_printers'), 80);
$assert('GLPI V1 UUID search option rejects unrelated tables', app_glpi_v1_search_option_id([
    8101 => ['field' => 'uuid', 'table' => 'glpi_plugin_fields_printer'],
], 'uuid', 'glpi_printers'), null);

$enabledUi = app_printer_is_enabled(['enabled' => 1]);
$disabledUi = app_printer_is_enabled(['enabled' => 0]);
$assert('active printer diagnostics stay enabled', $enabledUi, true);
$assert('disabled printer diagnostics are blocked by shared enabled policy', $disabledUi, false);

$index = file_get_contents(dirname(__DIR__) . '/public/index.php');
if (!is_string($index)
    || !str_contains($index, "WHERE id = :id AND enabled = 1")
    || !str_contains($index, 'app_printer_is_enabled($printer)')
    || !str_contains($index, 'disabled title="Activa la impresora para ejecutar una prueba SNMP.')) {
    $failures[] = 'The dashboard or POST endpoint does not enforce the disabled-printer SNMP restriction.';
} else {
    echo "PASS: dashboard button and diagnostic POST endpoint reject disabled printers\n";
}

$js = file_get_contents(dirname(__DIR__) . '/public/assets/app.js');
if (!is_string($js) || !str_contains($js, 'if (button.disabled) return;')) {
    $failures[] = 'Disabled SNMP diagnostics are not guarded in the browser event handler.';
} else {
    echo "PASS: browser event handler skips disabled diagnostic buttons\n";
}

$assert('Common network diagnostic identifies the MAC as UUID fallback only when serial is absent', str_contains((string) $js, 'MAC de interfaz · alternativa UUID si falta número de serie'), true);
$assert('Common diagnostic lists network interfaces and their IP/MAC values for all brands', str_contains((string) $js, 'interfaces.forEach'), true);
$assert('Common diagnostic presents the GLPI current-counter fallback', str_contains((string) $js, 'Contador actual propuesto para la ficha GLPI'), true);
$assert('GLPI sync result displays the verified MAC/UUID identity', str_contains((string) $js, 'MAC SNMP ↔ UUID GLPI verificados'), true);

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "All Zebra and disabled-printer regressions passed.\n";
