<?php
declare(strict_types=1);

/** CI guard: these are deterministic fake-session tests, not live SNMP probes. */
if (extension_loaded('snmp')) {
    fwrite(STDERR, "ERROR: run this mocked SNMP suite in the isolated no-snmp step.\\n");
    exit(2);
}
/** Contract tests for the expanded Canon, Kyocera, Ricoh, Konica, Brother and Pantum private-MIB readers. */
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

$checks = 0;
$failures = [];
$assert = static function (bool $condition, string $message) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $message;
        fwrite(STDERR, "FAIL: {$message}\n");
    } else {
        echo "PASS: {$message}\n";
    }
};

// Canon C55xx: retain each category independently and never infer a sum.
$canonDevice = ['object_id' => '.1.3.6.1.4.1.1602.1.11.1', 'description' => 'Canon imageRUNNER ADVANCE'];
$canonBase = '.1.3.6.1.4.1.1602.1.11.1.3.1.4';
$canonLpbTypes = '.1.3.6.1.4.1.1602.1.11.2.1.1.2';
$canonLpbValues = '.1.3.6.1.4.1.1602.1.11.2.1.1.3';
$canonSession = new SNMP([], [
    $canonBase => [$canonBase . '.101' => '3400', $canonBase . '.201' => '900', $canonBase . '.501' => '700'],
    $canonLpbTypes => [$canonLpbTypes . '.1' => 'Total 1'],
    $canonLpbValues => [$canonLpbValues . '.1' => '3400'],
]);
$canon = app_snmp_collect_canon_private_details($canonSession, $canonDevice);
$assert(is_array($canon) && $canon['read_only'] === true, 'Canon private counter collector is read-only');
$assert(($canon['sections'][0]['rows'][0]['value'] ?? null) === '3400', 'Canon C55xx counter values are preserved as raw cumulative values');
$assert(str_contains((string) ($canon['sections'][0]['rows'][0]['label'] ?? ''), 'Total 1'), 'Canon C55xx index 101 is labelled as Total 1, not copies');
$assert(str_contains((string) ($canon['sections'][0]['rows'][1]['label'] ?? ''), 'Copy (Total 1)'), 'Canon C55xx index 201 is labelled as the actual copy counter');
$assert(str_contains((string) ($canon['sections'][0]['rows'][2]['label'] ?? ''), 'Escaneos'), 'Canon scan category is identified without being summed into pages');
$assert(count($canonSession->walkCalls) === 3 && count($canon['sections']) === 2, 'Canon C55xx and LPB tables are both queried and shown so complementary sources remain auditable');

// Kyocera: only published read-only general/capability objects are requested.
$kyoceraDevice = ['object_id' => '.1.3.6.1.4.1.1347.43.1', 'description' => 'KYOCERA TASKalfa'];
$kyoceraModelOid = '.1.3.6.1.4.1.1347.43.5.1.1.1.1';
$kyoceraSession = new SNMP([$kyoceraModelOid => 'TASKalfa 3554ci']);
$kyocera = app_snmp_collect_kyocera_private_details($kyoceraSession, $kyoceraDevice);
$assert(is_array($kyocera) && str_starts_with((string) ($kyocera['mib_name'] ?? ''), 'KYOCERA-Private-MIB'), 'Kyocera private MIB detail panel is produced');
$assert(($kyocera['sections'][0]['rows'][0]['value'] ?? null) === 'TASKalfa 3554ci', 'Kyocera model name is read from kcprtGeneralEntry');
$assert(!in_array('.1.3.6.1.4.1.1347.43.5.1.1.4.1', $kyoceraSession->getCalls, true), 'Kyocera write/configuration object is not queried');

// Ricoh: both scalar engine counters and table columns retain their indexes.
$ricohDevice = ['object_id' => '.1.3.6.1.4.1.367.3.2.1', 'description' => 'RICOH IM C3000'];
$ricohTotalOid = '.1.3.6.1.4.1.367.3.2.1.2.19.1.0';
$ricohTypeBase = '.1.3.6.1.4.1.367.3.2.1.2.19.5.1.2';
$ricohValueBase = '.1.3.6.1.4.1.367.3.2.1.2.19.5.1.9';
$ricohSession = new SNMP([$ricohTotalOid => '9800'], [
    $ricohTypeBase => [$ricohTypeBase . '.4' => '10'],
    $ricohValueBase => [$ricohValueBase . '.4' => '2450'],
]);
$ricoh = app_snmp_collect_ricoh_private_details($ricohSession, $ricohDevice);
$assert(is_array($ricoh) && $ricoh['read_only'] === true, 'Ricoh private MIB collector is read-only');
$assert(($ricoh['sections'][0]['rows'][0]['value'] ?? null) === '9800', 'Ricoh total engine counter is collected');
$assert(($ricoh['sections'][1]['rows'][0]['value'] ?? null) === '2450', 'Ricoh counter table value is joined by original row index');
$assert(!in_array('.1.3.6.1.4.1.367.3.2.1.2.19.5.1.10', array_column($ricohSession->walkCalls, 0), true), 'Ricoh table reader does not walk unverified/write-capable columns');

// Konica Minolta and legacy Konica/Minolta enterprise identifiers.
$konicaDevice = ['object_id' => '.1.3.6.1.4.1.18334.1.1.1.2.1', 'description' => 'bizhub C300i'];
$legacyKonica = ['object_id' => '.1.3.6.1.4.1.2364.1', 'description' => 'IP Controller'];
$minoltaLegacy = ['object_id' => '.1.3.6.1.4.1.2590.1', 'description' => 'Minolta PCL'];
$assert(app_snmp_is_konica_family($konicaDevice), 'Konica Minolta enterprise 18334 is recognized');
$assert(app_snmp_is_konica_family($legacyKonica), 'Legacy Konica enterprise 2364 is recognized');
$assert(app_snmp_is_konica_family($minoltaLegacy), 'Legacy Minolta enterprise 2590 is recognized');
$konicaBlackCopyOid = '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.1.1';
$konicaSession = new SNMP([$konicaBlackCopyOid => '1200']);
$konica = app_snmp_collect_konica_private_details($konicaSession, $konicaDevice);
$assert(is_array($konica) && $konica['read_only'] === true, 'Konica Minolta private counter panel is read-only');
$assert(($konica['sections'][0]['rows'][4]['value'] ?? null) === '1200', 'Konica Minolta black-copy counter uses the documented OID path');
$assert(!in_array('.1.3.6.1.4.1.18334.1.1.1.5.7.2.2.1.5.1.1', $konicaSession->getCalls, true), 'Incorrect legacy Konica counter path is no longer queried');
$assert(in_array('.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.1.1', $konicaSession->getCalls, true), 'Corrected Konica Minolta private counter OID is queried');
$legacyKonicaSession = new SNMP();
$legacyKonicaDetails = app_snmp_collect_konica_private_details($legacyKonicaSession, $legacyKonica);
$assert(is_array($legacyKonicaDetails) && $legacyKonicaDetails['available_object_count'] === 0, 'Legacy Konica device is recognized without claiming unsupported private counters');
$assert($legacyKonicaSession->getCalls === [], 'Legacy Konica identity does not trigger unverified 18334 OID queries');
$oldKonicaNameOnly = ['object_id' => '.1.3.6.1.4.1.2364.1', 'description' => 'Konica printer controller'];
$oldKonicaNameSession = new SNMP();
app_snmp_collect_konica_private_details($oldKonicaNameSession, $oldKonicaNameOnly);
$assert($oldKonicaNameSession->getCalls === [], 'A generic legacy Konica name alone does not activate modern 18334 OID queries');

// Brother: documented RO status/toner/information objects; no reset objects.
$brotherDevice = ['object_id' => '.1.3.6.1.4.1.2435.2.3.9.1', 'description' => 'Brother MFC-L8900CDW'];
$brotherJamOid = '.1.3.6.1.4.1.2435.2.3.9.1.1.2.9.0';
$brotherTonerOid = '.1.3.6.1.4.1.2435.2.3.9.1.1.2.10.1.0';
$brotherSession = new SNMP([$brotherJamOid => '0', $brotherTonerOid => '1']);
$brother = app_snmp_collect_brother_private_details($brotherSession, $brotherDevice);
$assert(is_array($brother) && $brother['read_only'] === true, 'Brother private MIB collector is read-only');
$assert(($brother['sections'][0]['rows'][0]['value'] ?? null) === '0', 'Brother paper-jam location status is collected');
$assert(($brother['sections'][0]['rows'][1]['value'] ?? null) === '1', 'Brother black-toner state is collected as an enum, not a percentage');
$assert(!in_array('.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.22.0', $brotherSession->getCalls, true), 'Brother jam-count reset object is never queried');

// Pantum: global lifetime counter is distinct from per-toner page counter.
$pantumDevice = ['object_id' => '.1.3.6.1.4.1.40093.1.1', 'description' => 'Pantum BM5100FDW'];
$pantumGlobalOid = '.1.3.6.1.4.1.40093.10.3.1.1';
$pantumCartridgeOid = '.1.3.6.1.4.1.40093.1.1.3.10';
$pantumSession = new SNMP([$pantumGlobalOid => '78000', $pantumCartridgeOid => '3500']);
$pantum = app_snmp_collect_pantum_private_details($pantumSession, $pantumDevice);
$assert(is_array($pantum) && $pantum['read_only'] === true, 'Pantum private MIB collector is read-only');
$assert(($pantum['sections'][0]['rows'][0]['value'] ?? null) === '78000', 'Pantum lifetime/global counter is exposed separately');
$assert(($pantum['sections'][0]['rows'][1]['value'] ?? null) === '3500', 'Pantum current-toner page counter is separately exposed');
$pantumMetrics = app_snmp_map_page_counter_values($pantumDevice, ['pantum_total' => '78000'], []);
$assert(($pantumMetrics['total_pages'] ?? null) === 78000, 'Pantum global counter is used as total only when the standard total is absent');
$pantumStandardPreferred = app_snmp_map_page_counter_values($pantumDevice, ['pantum_total' => '78000'], []);
$assert(!isset($pantumStandardPreferred['prints']) && !isset($pantumStandardPreferred['copies']), 'Unverified Pantum table indexes are not mislabeled as print/copy counters');

// Cross-vendor matching and read-only contract checks.
$assert(app_snmp_collect_canon_private_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.641.1']) === null, 'Canon collector does not query a non-Canon device');
$assert(app_snmp_collect_kyocera_private_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.253.1']) === null, 'Kyocera collector does not query a Xerox device');
$assert(app_snmp_collect_ricoh_private_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.11.1']) === null, 'Ricoh collector does not query an HP device');
$assert(app_snmp_collect_brother_private_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.11.1']) === null, 'Brother collector does not query an HP device');
$assert(app_snmp_collect_pantum_private_details(new SNMP(), ['object_id' => '.1.3.6.1.4.1.11.1']) === null, 'Pantum collector does not query an HP device');

// The generic UI uses textContent-backed textElement output and all sections are covered.
$ui = file_get_contents(dirname(__DIR__) . '/public/assets/app.js');
foreach (['canon_private', 'kyocera_private', 'ricoh_private', 'konica_private', 'brother_private', 'pantum_private'] as $deviceKey) {
    $assert(is_string($ui) && str_contains($ui, "key: '{$deviceKey}'"), 'Diagnostic UI has a generic panel for ' . $deviceKey);
}
$css = file_get_contents(dirname(__DIR__) . '/public/assets/app.css');
$assert(is_string($css) && str_contains($css, 'max-width: none'), 'Main application shell uses the full available viewport width');
$assert(is_string($css) && str_contains($css, '.app-dialog#diagnostics-modal { width: 96vw'), 'SNMP diagnostic modal uses nearly full viewport width');

printf("%d comprobaciones; %d fallidas.\n", $checks, count($failures));
exit($failures === [] ? 0 : 1);
