<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/integrations.php';

$storage = dirname(__DIR__) . '/storage';
$keyPath = $storage . '/.application-key';
$createdTestKey = false;
if (!is_file($keyPath)) {
    if (!is_dir($storage)) {
        mkdir($storage, 0770, true);
    }
    file_put_contents($keyPath, random_bytes(32), LOCK_EX);
    $createdTestKey = true;
}

$assertions = 0;
function sync_check(bool $condition, string $message): void
{
    global $assertions;
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function sync_snmp_result(string $serial = 'SERIAL-001', int $snmpCounter = 340, array $supplies = []): array
{
    return [
        'success' => true,
        'title' => 'SNMP OK',
        'summary' => 'Simulated response',
        'device' => [
            'serial' => $serial,
            'counter_details' => [
                ['index' => '1.1', 'value' => $snmpCounter, 'unit' => 8],
            ],
        ],
        'supplies' => $supplies,
    ];
}

function sync_config(): array
{
    return [
        'legacy_api_base' => 'https://glpi.example.test/api.php/v1',
        'legacy_user_token_enc' => app_encrypt_secret('user-token-test'),
        'legacy_app_token_enc' => app_encrypt_secret('app-token-test'),
    ];
}

function sync_transport(array &$calls, array $options = []): Closure
{
    $printerLogRows = $options['printer_log_rows'] ?? [];
    $nextPrinterLogId = 900 + count($printerLogRows);
    $printerCounter = (int) ($options['glpi_counter'] ?? 320);
    $printerSerial = (string) ($options['detail_serial'] ?? 'SERIAL-001');
    $printerUuid = (string) ($options['detail_uuid'] ?? '');
    $fixedChildJson = array_key_exists('child_json', $options) ? $options['child_json'] : null;
    $childRows = $options['child_rows'] ?? [
        ['id' => 21, 'printers_id' => 55, 'property' => 'tonerblack', 'value' => '60'],
    ];
    $nextChildId = 1;
    foreach ($childRows as $childRow) {
        $nextChildId = max($nextChildId, (int) ($childRow['id'] ?? 0) + 1);
    }
    $initialChildRows = $childRows;
    $childReadCount = 0;
    return static function (string $url, string $method, array $headers = [], ?string $body = null) use (
        &$calls,
        $options,
        &$printerLogRows,
        &$nextPrinterLogId,
        &$printerCounter,
        &$printerSerial,
        &$printerUuid,
        $fixedChildJson,
        $initialChildRows,
        &$childRows,
        &$nextChildId,
        &$childReadCount
    ): array {
        $calls[] = compact('url', 'method', 'headers', 'body');
        if (str_ends_with($url, '/initSession')) {
            return ['status' => 200, 'body' => '{"session_token":"session-test"}', 'json' => ['session_token' => 'session-test']];
        }
        if (str_ends_with($url, '/getFullSession')) {
            $json = ['session' => ['glpi_currenttime' => $options['glpi_currenttime'] ?? '2026-12-03 10:00:00']];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/listSearchOptions/Printer')) {
            $searchOptions = $options['uuid_search_options'] ?? [
                5 => ['table' => 'glpi_printers', 'field' => 'serial', 'name' => 'Serial number'],
                80 => ['table' => 'glpi_printers', 'field' => 'uuid', 'name' => 'UUID'],
            ];
            return ['status' => 200, 'body' => json_encode($searchOptions), 'json' => $searchOptions];
        }
        if (str_contains($url, '/search/Printer/')) {
            $query = [];
            parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $query);
            $field = $query['criteria'][0]['field'] ?? null;
            if ((string) $field === '80') {
                $rows = $options['uuid_search_rows'] ?? [
                    '55' => ['2' => '55', '80' => $printerUuid],
                ];
            } else {
                $rows = $options['search_rows'] ?? [
                    '55' => ['2' => '55', '5' => 'SERIAL-001'],
                ];
            }
            return ['status' => 200, 'body' => '{}', 'json' => ['totalcount' => count($rows), 'count' => count($rows), 'data' => $rows]];
        }
        if ($method === 'GET' && str_ends_with($url, '/Printer/55')) {
            $json = [
                'id' => 55,
                'serial' => $printerSerial,
                'uuid' => $printerUuid,
                'last_pages_counter' => $printerCounter,
                'init_pages_counter' => 9,
                'name' => 'Do not alter this field',
            ];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'PUT' && str_ends_with($url, '/Printer/55')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            if (array_keys($input) !== ['last_pages_counter']) {
                return ['status' => 400, 'body' => '{"message":"unexpected printer fields"}', 'json' => ['message' => 'unexpected printer fields']];
            }
            if (($options['counter_readback_mismatch'] ?? false) !== true) {
                $printerCounter = (int) $input['last_pages_counter'];
            }
            return ['status' => 200, 'body' => '[{"id":true,"message":""}]', 'json' => [['id' => true, 'message' => '']]];
        }
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => count($printerLogRows), 'count' => count($printerLogRows), 'data' => array_values($printerLogRows)];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/Printer/55/Printer_CartridgeInfo/')) {
            $childReadCount++;
            if ($fixedChildJson !== null) {
                $childJson = $fixedChildJson;
            } elseif (($options['child_readback_mismatch'] ?? false) === true && $childReadCount > 1) {
                $childJson = ['totalcount' => count($initialChildRows), 'data' => $initialChildRows];
            } else {
                $childJson = ['totalcount' => count($childRows), 'data' => array_values($childRows)];
            }
            return ['status' => 200, 'body' => json_encode($childJson), 'json' => $childJson];
        }
        if ($method === 'POST' && str_ends_with($url, '/PrinterLog/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $input['id'] = $nextPrinterLogId++;
            $printerLogRows[] = $input;
            $json = ['id' => $input['id']];
            return ['status' => 201, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'PUT' && preg_match('~/PrinterLog/(\d+)$~', $url, $matches) === 1) {
            $id = (int) $matches[1];
            $input = json_decode((string) $body, true)['input'] ?? [];
            foreach ($printerLogRows as &$row) {
                if ((int) ($row['id'] ?? 0) === $id) {
                    $row = array_merge($row, $input);
                    break;
                }
            }
            unset($row);
            $json = [['id' => true, 'message' => '']];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'PUT' && preg_match('~/Printer_CartridgeInfo/(\d+)$~', $url, $matches) === 1) {
            $id = (int) $matches[1];
            $input = json_decode((string) $body, true)['input'] ?? [];
            foreach ($childRows as &$row) {
                if ((int) ($row['id'] ?? 0) === $id) {
                    $row = array_merge($row, $input);
                    break;
                }
            }
            unset($row);
            return ['status' => 200, 'body' => '[{"id":true,"message":""}]', 'json' => [['id' => true, 'message' => '']]];
        }
        if ($method === 'POST' && str_ends_with($url, '/Printer_CartridgeInfo/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $row = ['id' => $nextChildId++, 'printers_id' => 55] + $input;
            $childRows[] = $row;
            return ['status' => 201, 'body' => json_encode(['id' => $row['id']]), 'json' => ['id' => $row['id']]];
        }
        if ($method === 'DELETE' && preg_match('~/Printer_CartridgeInfo/(\d+)$~', $url, $matches) === 1) {
            $id = (int) $matches[1];
            $childRows = array_values(array_filter($childRows, static fn (array $row): bool => (int) ($row['id'] ?? 0) !== $id));
            return ['status' => 200, 'body' => '{"message":"deleted"}', 'json' => ['message' => 'deleted']];
        }
        if ($method === 'PUT' || $method === 'POST') {
            return ['status' => 200, 'body' => '[{"id":true,"message":""}]', 'json' => [['id' => true, 'message' => '']]];
        }
        if (str_ends_with($url, '/killSession')) {
            return ['status' => 200, 'body' => '{"message":"session killed"}', 'json' => ['message' => 'session killed']];
        }
        return ['status' => 404, 'body' => '{"message":"Unexpected request"}', 'json' => ['message' => 'Unexpected request']];
    };
}

try {
    $counter = app_glpi_prepare_page_counter([
        'counter_details' => [
            ['index' => '1', 'value' => 100, 'unit' => 8],
            ['index' => '2', 'value' => 245, 'unit' => 8],
            ['index' => '3', 'value' => 999, 'unit' => 11],
        ],
    ]);
    sync_check($counter['value'] === 245 && $counter['unit'] === 8, 'The page counter helper should select the largest counter from a single supported page unit.');

    sync_check(app_glpi_session_date(['json' => ['session' => ['glpi_currenttime' => '2026-12-03 23:59:59']]]) === '2026-12-03', 'PrinterLog date must be taken from the authenticated GLPI session clock.');
    sync_check(app_glpi_session_date(['json' => ['session' => ['glpi_currenttime' => '2026-13-03 23:59:59']]]) === null, 'An invalid GLPI session date must be rejected rather than replaced with the IIS date.');

    $sessionReadCalls = 0;
    $sessionRead = app_glpi_read_session_date(
        static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$sessionReadCalls): array {
            $sessionReadCalls++;
            if ($sessionReadCalls === 1) {
                return ['status' => 503, 'body' => '{"message":"temporarily unavailable"}', 'json' => ['message' => 'temporarily unavailable']];
            }
            $json = ['session' => ['glpi_currenttime' => '2026-12-04 00:01:00']];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        },
        'https://glpi.example.test/api.php/v1',
        ['Session-Token: test']
    );
    sync_check(($sessionRead['date'] ?? null) === '2026-12-04' && ($sessionRead['attempts'] ?? 0) === 2 && $sessionReadCalls === 2, 'A transient GLPI session endpoint failure must be retried before suppressing the daily PrinterLog point.');

    $invalidSessionRead = app_glpi_read_session_date(
        static function (string $url, string $method, array $headers = [], ?string $body = null): array {
            $json = ['session' => ['glpi_currenttime' => 'not-a-date']];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        },
        'https://glpi.example.test/api.php/v1',
        ['Session-Token: test']
    );
    sync_check(($invalidSessionRead['date'] ?? null) === null && ($invalidSessionRead['attempts'] ?? 0) === 3, 'An incomplete GLPI session clock must receive bounded retries and must never fall back to the local system date.');

    sync_check(app_snmp_vendor_matches(['object_id' => 'iso.3.6.1.4.1.11.2.3.9'], '11', []), 'Vendor detection must accept the exact enterprise OID root.');
    sync_check(!app_snmp_vendor_matches(['object_id' => 'iso.3.6.1.4.1.999.11.2.3.9'], '11', []), 'Vendor detection must not match an enterprise number appearing later inside another vendor OID.');

    $ambiguousCounter = app_glpi_prepare_page_counter([
        'counter_details' => [
            ['value' => 100, 'unit' => 7],
            ['value' => 200, 'unit' => 8],
        ],
    ]);
    sync_check($ambiguousCounter['value'] === null && $ambiguousCounter['status'] === 'ambiguous', 'Mixed SNMP page units must not be sent to GLPI.');

    $genericPageMetrics = app_snmp_map_page_counter_values([
        'counter_details' => [['value' => 1564, 'unit' => 8]],
        'object_id' => 'iso.3.6.1.4.1.9999.1',
        'description' => 'Generic SNMP printer',
    ], [], []);
    sync_check($genericPageMetrics === ['total_pages' => 1564], 'A generic Printer-MIB life counter must map only to total_pages; B/W and color must not be inferred.');

    $hpPageMetrics = app_snmp_map_page_counter_values([
        'counter_details' => [['value' => 1564, 'unit' => 8]],
        'object_id' => 'iso.3.6.1.4.1.11.2.3.9.1',
        'description' => 'HP LaserJet Enterprise',
    ], ['hp_total' => 1564, 'hp_color' => 320, 'hp_duplex' => 800], []);
    sync_check(($hpPageMetrics['total_pages'] ?? null) === 1564 && ($hpPageMetrics['color_pages'] ?? null) === 320 && ($hpPageMetrics['rv_pages'] ?? null) === 800, 'HP vendor counters must map total, color and duplex fields to the native GLPI names.');
    sync_check(!array_key_exists('bw_pages', $hpPageMetrics), 'HP total pages must never be reclassified as B/W pages when no dedicated B/W counter exists.');

    $kyoceraMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.1347.41.1',
        'description' => 'Kyocera TASKalfa',
    ], [
        'kyocera_total' => '12345', 'kyocera_bw_pages' => '8000', 'kyocera_color_pages' => '4345',
        'kyocera_scanned' => '345', 'kyocera_prints' => '9000', 'kyocera_bw_prints' => '7000',
        'kyocera_color_prints' => '2000', 'kyocera_copies' => '3000', 'kyocera_bw_copies' => '2500',
        'kyocera_color_copies' => '500', 'kyocera_faxed' => '10',
    ], []);
    sync_check(($kyoceraMetrics['total_pages'] ?? null) === 12345 && ($kyoceraMetrics['bw_pages'] ?? null) === 8000 && ($kyoceraMetrics['color_pages'] ?? null) === 4345, 'Kyocera page counters must retain their dedicated cumulative total/BW/color values.');
    sync_check(($kyoceraMetrics['scanned'] ?? null) === 345 && ($kyoceraMetrics['faxed'] ?? null) === 10 && ($kyoceraMetrics['color_copies'] ?? null) === 500, 'Kyocera MFP scan, fax and color-copy counters must be mapped when actually returned.');

    $canonTableMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.1602.4.7',
        'description' => 'Canon imageFORCE 520 /P',
    ], [], ['canon_c55xx' => [101 => 40, 112 => 10, 113 => 20, 122 => 3, 123 => 4, 201 => 22, 301 => 50, 501 => 60]]);
    sync_check(($canonTableMetrics['total_pages'] ?? null) === 40 && ($canonTableMetrics['copies'] ?? null) === 22, 'Canon C55xx 101 maps to Total 1 and 201 maps to Copy Total 1; 101 must never be treated as copies.');
    sync_check(($canonTableMetrics['bw_pages'] ?? null) === 30 && ($canonTableMetrics['color_pages'] ?? null) === 7, 'Canon C55xx 112/113 and 122/123 are B/W/color page-size buckets, not copy sub-counters.');
    sync_check(($canonTableMetrics['prints'] ?? null) === 50 && ($canonTableMetrics['scanned'] ?? null) === 60, 'Canon C55xx 301 and 501 map print and scan counters independently.');

    $canonObservedMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.1602.4.7',
        'description' => 'Canon imageFORCE 520 /P',
    ], [], ['canon_c55xx' => [101 => 560, 201 => 98, 301 => 462, 501 => 41]]);
    sync_check(($canonObservedMetrics['total_pages'] ?? null) === 560 && ($canonObservedMetrics['copies'] ?? null) === 98 && ($canonObservedMetrics['prints'] ?? null) === 462 && ($canonObservedMetrics['scanned'] ?? null) === 41, 'Canon imageFORCE 520/P observed counters map 101/201/301/501 to total/copies/prints/scans without mixing categories.');

    $canonMixedTablesMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.1602.4.7',
        'description' => 'Canon imageRUNNER ADVANCE with C55xx and LPB tables',
    ], [], [
        'canon_c55xx' => [101 => 45533, 201 => 91],
        'canon_lpb_types' => [1 => 'Total 1', 2 => 'Copy (Total 1)'],
        'canon_lpb_counts' => [1 => 45533, 2 => 91],
    ]);
    sync_check(($canonMixedTablesMetrics['copies'] ?? null) === 91 && ($canonMixedTablesMetrics['total_pages'] ?? null) === 45533, 'Canon LPB values complement C55xx without overriding the documented total/copy counters.');

    sync_check(app_glpi_printer_log_run_bucket(['printer_log' => ['status' => 'created_verified']]) === 'created', 'Batch accounting classifies a verified new PrinterLog point as created.');
    sync_check(app_glpi_printer_log_run_bucket(['printer_log' => ['status' => 'updated_verified_with_reset_fields']]) === 'updated', 'Batch accounting classifies a verified same-day PrinterLog update as updated.');
    sync_check(app_glpi_printer_log_run_bucket(['printer_log' => ['status' => 'glpi_date_unavailable']]) === 'failed', 'Batch accounting marks a missing GLPI session date as a PrinterLog failure, not as a successful point.');

    $canonLpbMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.1602.4.7',
        'description' => 'Canon imageRUNNER ADVANCE',
    ], [], [
        'canon_lpb_types' => [1 => 'Total 1', 2 => 'Total (Black/Large)', 3 => 'Total (Black/Small)', 4 => 'Total (Full Color + Single Color/Large)', 5 => 'Total (Full Color + Single Color/Small)', 6 => 'Print (Total 1)', 7 => 'Copy (Total 1)', 8 => 'Scan (Total 1)'],
        'canon_lpb_counts' => [1 => 5000, 2 => 1200, 3 => 800, 4 => 700, 5 => 300, 6 => 2000, 7 => 1500, 8 => 900],
    ]);
    sync_check(($canonLpbMetrics['total_pages'] ?? null) === 5000 && ($canonLpbMetrics['bw_pages'] ?? null) === 2000 && ($canonLpbMetrics['color_pages'] ?? null) === 1000, 'Canon LPB counters must map explicit total/BW/color print page counters, including separately published large/small categories.');
    sync_check(($canonLpbMetrics['prints'] ?? null) === 2000 && ($canonLpbMetrics['copies'] ?? null) === 1500 && ($canonLpbMetrics['scanned'] ?? null) === 900, 'Canon LPB print/copy/scan totals must remain separate from page totals.');

    $ricohMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.367.1.1', 'description' => 'Ricoh IM C3000',
    ], [], [
        'ricoh_types' => [1 => 10, 2 => 200, 3 => 201, 4 => 202, 5 => 203, 6 => 300, 7 => 400, 8 => 401, 9 => 402, 10 => 403, 11 => 870, 12 => 871],
        'ricoh_values' => [1 => 12000, 2 => 4000, 3 => 3000, 4 => 500, 5 => 500, 6 => 12, 7 => 8000, 8 => 6000, 9 => 1000, 10 => 1000, 11 => 500, 12 => 200],
    ]);
    sync_check(($ricohMetrics['total_pages'] ?? null) === 12000 && ($ricohMetrics['color_copies'] ?? null) === 1000 && ($ricohMetrics['scanned'] ?? null) === 700, 'Ricoh type/value counters must map to their GLPI metric and sum only MIB-defined split channels/destinations.');

    $konicaMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.18334.1.1', 'description' => 'Konica Minolta bizhub',
    ], [
        'konica_total' => 9000, 'konica_duplex' => 1000, 'konica_bw_copies' => 3000,
        'konica_bw_prints' => 4000, 'konica_color_copies' => 700, 'konica_color_prints' => 800,
        'konica_scanned' => 250,
    ], []);
    sync_check(($konicaMetrics['total_pages'] ?? null) === 9000 && ($konicaMetrics['rv_pages'] ?? null) === 1000 && !isset($konicaMetrics['scanned']), 'Konica Minolta keeps verified totals/duplex values but does not classify originals as a scan count.');

    $xeroxMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.253.8.1', 'description' => 'Xerox VersaLink',
    ], [
        'xerox_prints' => 7000, 'xerox_color_prints' => 2000, 'xerox_bw_prints' => 5000,
        'xerox_color_copies' => 800, 'xerox_bw_copies' => 1200, 'xerox_scan_email' => 30,
        'xerox_scan_network' => 70,
    ], []);
    sync_check(($xeroxMetrics['prints'] ?? null) === 7000 && ($xeroxMetrics['scanned'] ?? null) === 100, 'Xerox print and scan fields must use the actual mapped MIB counters.');

    $brotherMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.2435.2.3.9', 'description' => 'Brother MFC',
    ], ['brother_scanned' => 765], []);
    sync_check(($brotherMetrics['scanned'] ?? null) === 765 && count($brotherMetrics) === 1, 'Brother page-counter mapping must include only the scan counter that was actually provided.');

    $pantumMetrics = app_snmp_map_page_counter_values([
        'object_id' => 'iso.3.6.1.4.1.40093.1.1', 'description' => 'Pantum MFP',
    ], ['pantum_total' => 78000], []);
    sync_check(($pantumMetrics['total_pages'] ?? null) === 78000 && count($pantumMetrics) === 1, 'Pantum global lifetime counter is used as a total fallback without guessing duplex/copy/print categories from undocumented indexes.');

    $consumables = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'colorant' => 'Black', 'percentage' => 0],
        ['index' => '2', 'type' => 21, 'class' => 3, 'description' => 'Magenta toner', 'colorant' => 'Cyan', 'percentage' => 75],
        ['index' => '3', 'type' => 3, 'class' => 3, 'description' => 'Unknown toner', 'percentage' => null],
        ['index' => '4', 'type' => 4, 'class' => 4, 'description' => 'Waste toner container', 'percentage' => 99],
        ['index' => '5', 'type' => 4, 'class' => 3, 'description' => 'Invalid waste supply class', 'percentage' => 99],
        ['index' => '6', 'type' => 15, 'class' => 3, 'description' => 'Fuser kit', 'percentage' => 37],
        ['index' => '7', 'type' => 9, 'class' => 3, 'description' => 'OPC drum', 'colorant' => 'Black', 'percentage' => 64],
        ['index' => '8', 'type' => 10, 'class' => 3, 'description' => 'Developer cyan', 'colorant' => 'Cyan', 'percentage' => 72],
        ['index' => '9', 'type' => 20, 'class' => 3, 'description' => 'Transfer unit', 'percentage' => 81],
        ['index' => '10', 'type' => 18, 'class' => 3, 'description' => 'Cleaning unit', 'percentage' => 54],
        ['index' => '11', 'type' => 32, 'class' => 3, 'description' => 'Staples', 'percentage' => 90],
        ['index' => '12', 'type' => 11, 'class' => 3, 'description' => 'Fuser oil', 'percentage' => 48],
    ]);
    $byProperty = array_column($consumables, null, 'property');
    sync_check(isset($byProperty['tonerblack']) && $byProperty['tonerblack']['percentage'] === 0, 'A genuinely reported 0% black toner value must be preserved.');
    sync_check(isset($byProperty['tonercyan']) && $byProperty['tonercyan']['percentage'] === 75, 'The standard colorant table must take precedence over a conflicting description when mapping colored toner.');
    sync_check(isset($byProperty['wastetoner']) && $byProperty['wastetoner']['percentage'] === 99, 'Waste receptacles marked as filled must map to GLPI waste-bin information.');
    sync_check(isset($byProperty['fuserkit']) && $byProperty['fuserkit']['percentage'] === 37, 'Printer-MIB fuser type 15 must map to GLPI fuserkit.');
    sync_check(isset($byProperty['photoconductorblack']) && $byProperty['photoconductorblack']['percentage'] === 64, 'OPC type 9 must map to the GLPI black photoconductor property.');
    sync_check(isset($byProperty['developer']) && $byProperty['developer']['percentage'] === 72, 'Developer type 10 must map to GLPI native generic developer property.');
    sync_check(isset($byProperty['transferkit']) && isset($byProperty['cleaningkit']) && isset($byProperty['staples']), 'Transfer unit, cleaner and staples must map to their native GLPI tags.');
    sync_check(isset($byProperty['Fuser oil']) && $byProperty['Fuser oil']['percentage'] === 48, 'Printer-MIB fuser-oil type 11 must remain a separate descriptive supply, not be mislabeled as a maintenance kit.');
    sync_check(!isset($byProperty['invalid']) && count($consumables) === 10, 'Unknown levels and type/class mismatches must be skipped.');
    $specialSupplyRows = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 7, 'class' => 3, 'description' => 'Ink ribbon', 'percentage' => 80],
        ['index' => '2', 'type' => 8, 'class' => 4, 'description' => 'Waste ink bottle', 'percentage' => 20],
        ['index' => '3', 'type' => 14, 'class' => 4, 'description' => 'Waste wax receptacle', 'percentage' => 40],
        ['index' => '4', 'type' => 16, 'class' => 3, 'description' => 'Corona wire', 'percentage' => 75],
        ['index' => '5', 'type' => 17, 'class' => 3, 'description' => 'Fuser oil wick', 'percentage' => 60],
        ['index' => '6', 'type' => 22, 'class' => 3, 'description' => 'Fuser oiler', 'percentage' => 50],
    ]);
    $specialByProperty = array_column($specialSupplyRows, null, 'property');
    foreach (['Ink ribbon', 'Waste ink', 'Waste wax', 'Corona wire', 'Fuser oil wick', 'Fuser oiler'] as $specialName) {
        sync_check(isset($specialByProperty[$specialName]), 'Printer-MIB supply type is preserved with its own semantic label: ' . $specialName . '.');
    }

    // Printer-MIB supply types 23-34 are valid RFC 3805 types too. They must
    // remain visible in GLPI's cartridge-information tab instead of being lost.
    $extendedSupplyRows = app_glpi_prepare_consumable_updates([
        ['index' => '23', 'type' => 23, 'class' => 3, 'description' => 'Water', 'percentage' => 80],
        ['index' => '24', 'type' => 24, 'class' => 4, 'description' => 'Waste water', 'percentage' => 25],
        ['index' => '25', 'type' => 25, 'class' => 3, 'description' => 'Glue water additive', 'percentage' => 75],
        ['index' => '26', 'type' => 26, 'class' => 4, 'description' => 'Waste paper', 'percentage' => 15],
        ['index' => '27', 'type' => 27, 'class' => 3, 'description' => 'Binding supply', 'percentage' => 95],
        ['index' => '28', 'type' => 28, 'class' => 3, 'description' => 'Banding supply', 'percentage' => 90],
        ['index' => '29', 'type' => 29, 'class' => 3, 'description' => 'Stitching wire', 'percentage' => 85],
        ['index' => '30', 'type' => 30, 'class' => 3, 'description' => 'Shrink wrap', 'percentage' => 80],
        ['index' => '31', 'type' => 31, 'class' => 3, 'description' => 'Paper wrap', 'percentage' => 75],
        ['index' => '33', 'type' => 33, 'class' => 3, 'description' => 'Inserts', 'percentage' => 70],
        ['index' => '34', 'type' => 34, 'class' => 3, 'description' => 'Covers', 'percentage' => 65],
    ]);
    $extendedSupplyByProperty = array_column($extendedSupplyRows, null, 'property');
    foreach (['Water', 'Waste water', 'Glue/water additive', 'Waste paper', 'Binding supply', 'Banding supply', 'Stitching wire', 'Shrink wrap', 'Paper wrap', 'Inserts', 'Covers'] as $extendedName) {
        sync_check(isset($extendedSupplyByProperty[$extendedName]), 'Printer-MIB extended supply type remains visible in GLPI: ' . $extendedName . '.');
    }
    $unknownQuantity = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'colorant' => 'Black', 'level' => 55, 'max_capacity' => 100, 'unit' => 2, 'percentage' => null],
    ]);
    sync_check($unknownQuantity === [], 'A non-quantifiable supply unit must not be turned into a GLPI percentage or arbitrary quantity.');

    $quantityRows = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'colorant' => 'Black', 'level' => 2500, 'max_capacity' => 5000, 'unit' => 7, 'percentage' => 50],
    ]);
    $quantityByProperty = array_column($quantityRows, null, 'property');
    sync_check(($quantityByProperty['tonerblack']['value'] ?? null) === '50', 'Printer-MIB percentage remains the primary GLPI toner value.');
    sync_check(($quantityByProperty['tonerblackremaining']['value'] ?? null) === '2500 impressions', 'GLPI native tonerblackremaining receives the explicit remaining page count.');
    sync_check(($quantityByProperty['tonerblackmax']['value'] ?? null) === '5000 impressions', 'GLPI native tonerblackmax receives the explicit maximum page yield.');
    sync_check(($quantityByProperty['tonerblackused']['value'] ?? null) === '2500 impressions', 'GLPI native tonerblackused receives the same-unit max-minus-remaining value.');

    $privateDevice = [
        'hp_private' => ['supplies' => [
            'remaining_life' => ['rows' => [['index' => '1', 'value' => '3500'], ['index' => '2', 'value' => '-2']]],
            'remaining_life_unit' => ['rows' => [['index' => '1', 'value' => '1'], ['index' => '2', 'value' => '3']]],
            'supply_state' => ['rows' => [['index' => '1', 'value' => '5']]],
            'estimated_page_yield' => ['rows' => [['index' => '1', 'value' => '12000']]],
            'estimated_page_yield_unit' => ['rows' => [['index' => '1', 'value' => '2']]],
            'pages_on_supply' => ['rows' => [['index' => '1', 'value' => '800']]],
            'kilo_pixels_on_supply' => ['rows' => [['index' => '1', 'value' => '450']]],
        ]],
        'brother_private' => ['sections' => [['rows' => [
            ['key' => 'toner_black', 'value' => '1'],
            ['key' => 'toner_cyan', 'value' => '2'],
            ['key' => 'toner_magenta', 'value' => '3'],
            ['key' => 'toner_yellow', 'value' => '0'],
            ['key' => 'estimated_pages_remaining', 'value' => '950'],
        ]]]],
        'pantum_private' => ['sections' => [['rows' => [
            ['key' => 'toner_remaining_percent', 'value' => '68'],
            ['key' => 'toner_model', 'value' => 'PT-210 Black'],
            ['key' => 'toner_theoretical_yield', 'value' => '3000'],
            ['key' => 'current_toner_pages', 'value' => '1250'],
            ['key' => 'drum_remaining_percent', 'value' => '82'],
            ['key' => 'drum_model', 'value' => 'OPC Black'],
        ]]]],
        'oki_private' => ['sections' => [['rows' => [
            ['key' => 'toner_description', 'index' => '1', 'value' => 'Black toner'],
            ['key' => 'toner_current', 'index' => '1', 'value' => '33'],
            ['key' => 'toner_maximum', 'index' => '1', 'value' => '100'],
            ['key' => 'toner_unit', 'index' => '1', 'value' => 'levels'],
            ['key' => 'drum_current', 'index' => '1', 'value' => '55'],
            ['key' => 'drum_maximum', 'index' => '1', 'value' => '100'],
        ]]]],
        'xerox_private' => ['tables' => ['supplies' => ['rows' => [[
            'index' => '3', 'values' => ['description' => 'Black toner cartridge', 'part_number' => '106R04348', 'reference_oid' => 'XRX-3', 'type' => '3', 'class' => '3'],
        ]]]]],
        'samsung_private' => ['component_counters' => [
            'drum' => ['label' => 'Drum rotations', 'value' => 12345],
        ]],
    ];
    $privateRows = app_glpi_prepare_private_cartridge_updates($privateDevice, []);
    $privateByProperty = array_column($privateRows, null, 'property');
    sync_check(($privateByProperty['HP supply remaining pages #1']['value'] ?? null) === '3500 pages', 'HP explicitly typed percent life is passed as a GLPI percentage.');
    sync_check(!isset($privateByProperty['HP supply remaining pages #2']), 'HP sentinel -2 never becomes a zero or unknown percentage.');
    sync_check(($privateByProperty['HP supply state code #1']['value'] ?? null) === 'State code 5', 'HP read-only supply state is retained as text, never misinterpreted as a percentage.');
    sync_check(app_glpi_hp_supply_usage_value(1200, 1) === '1200 pages' && app_glpi_hp_supply_usage_value(1200, 2) === '1200 estimated pages', 'HP consumable remaining-life unit enums 1 and 2 map to their documented page meanings.');
    sync_check(app_glpi_hp_supply_usage_value(90, 3) === null && app_glpi_hp_supply_usage_value(90, 7) === null, 'HP unknown units and non-HP Printer-MIB unit codes are never misinterpreted as percentages.');
    sync_check(($privateByProperty['HP estimated supply yield #1']['value'] ?? null) === '12000 page estimated yield', 'HP estimated supply yield is exposed as a page quantity.');
    sync_check(($privateByProperty['HP pages printed with supply #1']['value'] ?? null) === '800 impressions printed', 'HP pages printed with the installed supply is exposed as a separate metric.');
    sync_check(($privateByProperty['HP kilo-pixels on supply #1']['value'] ?? null) === '450 kilo-pixels', 'HP kilo-pixel supply usage is kept as a labeled quantity.');
    sync_check(($privateByProperty['tonerblack']['value'] ?? null) === 'Low', 'Brother toner enum 1 maps to a text-only Low status, never 1%.');
    sync_check(($privateByProperty['tonercyan']['value'] ?? null) === 'No cartridge' && ($privateByProperty['tonermagenta']['value'] ?? null) === 'Empty', 'Brother missing/empty toner enums are retained as text states.');
    sync_check(($privateByProperty['Brother estimated pages remaining']['value'] ?? null) === '950 pages', 'Brother estimated pages remaining is exposed as a labeled quantity.');
    sync_check(($privateByProperty['tonerblack']['value'] ?? null) === 'Low' && ($privateByProperty['drumblack']['percentage'] ?? null) === 82, 'Pantum explicit color identification maps toner/drum levels only when model text states Black.');
    sync_check(($privateByProperty['Pantum toner theoretical yield']['value'] ?? null) === '3000 impression estimated yield' && ($privateByProperty['Pantum pages printed with current toner']['value'] ?? null) === '1250 impressions printed', 'Pantum supply yield and current-toner usage are preserved separately.');
    sync_check(($privateByProperty['OKI toner Black toner current level']['value'] ?? null) === '33 levels', 'OKI current level is exposed as text when its unit is not a known percentage.');
    sync_check(($privateByProperty['OKI Drum current level #1']['value'] ?? null) === '55 (native MIB units)', 'OKI drum value remains visible without inventing a percentage for an unspecified unit.');
    sync_check(($privateByProperty['Xerox supply part number #3']['value'] ?? null) === '106R04348', 'Xerox supply part numbers appear in GLPI cartridge information as text.');
    sync_check(($privateByProperty['Samsung Drum rotations counter']['value'] ?? null) === '12345 counts', 'Samsung component life counters remain labeled text instead of a false percentage.');

    $standardOverrides = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'colorant' => 'Black', 'percentage' => 64],
    ]);
    $privateFallbacks = app_glpi_prepare_private_cartridge_updates($privateDevice, $standardOverrides);
    sync_check(!in_array('tonerblack', array_column($privateFallbacks, 'property'), true), 'Private vendor text states never overwrite a valid standard Printer-MIB percentage.');
    $allCartridgeInfo = app_glpi_prepare_all_cartridge_info_updates([
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'colorant' => 'Black', 'percentage' => 64],
    ], $privateDevice);
    sync_check(($allCartridgeInfo[0]['property'] ?? null) === 'tonerblack' && ($allCartridgeInfo[0]['value'] ?? null) === '64', 'Unified GLPI Cartridge-tab payload preserves standard Printer-MIB priority.');

    // Real HP Laser MFP 137fnw sample: firmware reports four service parts as
    // generic Printer-MIB type 1, but their descriptions identify each component.
    $hpGenericSupplies = app_glpi_prepare_consumable_updates([
        ['index' => '1.1', 'type' => 3, 'class' => 3, 'description' => 'Black Toner S/N:CRUM-200309A6428', 'colorant' => 'Black', 'percentage' => 36],
        ['index' => '1.2', 'type' => 1, 'class' => 3, 'description' => 'Transfer Roller', 'percentage' => 94],
        ['index' => '1.3', 'type' => 15, 'class' => 3, 'description' => 'Fuser Life', 'percentage' => 94],
        ['index' => '1.4', 'type' => 1, 'class' => 3, 'description' => 'Pick-up Roller', 'percentage' => 94],
        ['index' => '1.5', 'type' => 1, 'class' => 3, 'description' => 'ADF Roller', 'percentage' => 99],
        ['index' => '1.6', 'type' => 1, 'class' => 3, 'description' => 'ADF Rubber Pad', 'percentage' => 99],
    ]);
    $hpByProperty = array_column($hpGenericSupplies, null, 'property');
    sync_check(count($hpGenericSupplies) === 6, 'The HP sample must retain all six measurable consumables, including generic type-1 service parts.');
    sync_check(($hpByProperty['tonerblack']['percentage'] ?? null) === 36, 'The HP sample black toner must remain mapped to GLPI tonerblack.');
    sync_check(($hpByProperty['transferkit']['percentage'] ?? null) === 94, 'A type-1 Transfer Roller must use GLPI native transferkit.');
    sync_check(($hpByProperty['fuserkit']['percentage'] ?? null) === 94, 'The HP sample Fuser Life must use GLPI native fuserkit.');
    sync_check(($hpByProperty['Pick-up Roller']['percentage'] ?? null) === 94, 'A type-1 Pick-up Roller must be preserved as a distinct GLPI cartridge information property.');
    sync_check(($hpByProperty['ADF Roller']['percentage'] ?? null) === 99, 'A type-1 ADF Roller must be preserved as a distinct GLPI cartridge information property.');
    sync_check(($hpByProperty['ADF Rubber Pad']['percentage'] ?? null) === 99, 'A type-1 ADF Rubber Pad must be preserved as a distinct GLPI cartridge information property.');

    $genericUnknown = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 1, 'class' => 3, 'description' => 'Unknown service component', 'percentage' => 82],
        ['index' => '2', 'type' => 1, 'class' => 4, 'description' => 'Pick-up Roller', 'percentage' => 82],
    ]);
    sync_check(array_column($genericUnknown, 'property') === ['Unknown service component'], 'Unknown type-1 descriptions remain visible as text, while incompatible supply classes are still excluded.');

    // Canon imageFORCE firmware reports paper-feeding rollers as type 1. Keep
    // the exact tray label so Tray 1 and Tray 2 never overwrite one another.
    $canonImageForceSupplies = app_glpi_prepare_consumable_updates([
        ['index' => '1.1', 'type' => 21, 'class' => 3, 'description' => 'Canon Toner T03 Black', 'colorant' => 'black', 'percentage' => 99],
        ['index' => '1.2', 'type' => 20, 'class' => 3, 'description' => 'Transfer Roller Unit', 'percentage' => 100],
        ['index' => '1.3', 'type' => 1, 'class' => 3, 'description' => 'Tray 1 PaperFeeding Roller Unit', 'percentage' => 100],
    ]);
    $canonByProperty = array_column($canonImageForceSupplies, null, 'property');
    sync_check(($canonByProperty['tonerblack']['percentage'] ?? null) === 99, 'Canon imageFORCE T03 toner must retain its black toner percentage.');
    sync_check(($canonByProperty['transferkit']['percentage'] ?? null) === 100, 'Canon Transfer Roller Unit must map to GLPI transferkit.');
    sync_check(($canonByProperty['Tray 1 PaperFeeding Roller Unit']['percentage'] ?? null) === 100, 'Canon Tray 1 PaperFeeding Roller Unit must be retained as its own native cartridge-information property.');

    $t03Candidate = app_glpi_cartridge_catalog_candidate(
        ['type' => 21, 'class' => 3, 'description' => 'Canon Toner T03 Black', 'colorant' => 'black'],
        ['description' => 'Canon imageFORCE 520 /P']
    );
    $t06Candidate = app_glpi_cartridge_catalog_candidate(
        ['type' => 21, 'class' => 3, 'description' => 'Canon Toner T06 Black', 'colorant' => 'black'],
        ['description' => 'Canon imageFORCE series']
    );
    sync_check(($t03Candidate['reference'] ?? null) === 'T03' && ($t03Candidate['catalog_reference'] ?? null) === '2725C001' && ($t03Candidate['color'] ?? null) === 'black', 'Canon T03 must be identified with Canon Mexico SKU 2725C001 as a black toner catalog candidate.');
    sync_check(($t06Candidate['reference'] ?? null) === 'T06' && ($t06Candidate['catalog_reference'] ?? null) === '3526C001' && ($t06Candidate['name'] ?? null) === 'Canon Toner T06 Black', 'Canon T06 must be identified with Canon Mexico SKU 3526C001 for upcoming SNMP-enabled printers.');
    $catalogSearchCalls = [];
    $catalogSearchTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$catalogSearchCalls): array {
        $catalogSearchCalls[] = compact('url', 'method', 'headers', 'body');
        $json = ['totalcount' => 0, 'data' => []];
        return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
    };
    app_glpi_catalog_search(
        $catalogSearchTransport,
        'https://glpi.example.test/api.php/v1',
        ['Session-Token' => 'session-test'],
        'CartridgeItem',
        34,
        '2725C001',
        [2, 1, 34, 23]
    );
    parse_str((string) parse_url($catalogSearchCalls[0]['url'] ?? '', PHP_URL_QUERY), $catalogSearchQuery);
    sync_check(($catalogSearchQuery['criteria'][0]['value'] ?? null) === '^2725C001$', 'GLPI CartridgeItem searches must use an anchored exact reference query.');
    sync_check(!array_key_exists('itemtype', $catalogSearchQuery['criteria'][0] ?? []), 'GLPI direct search criteria must not include itemtype; the URL itemtype already scopes the search.');
    sync_check(app_glpi_cartridge_catalog_candidate(
        ['type' => 21, 'class' => 4, 'description' => 'Canon Toner T06 Black'],
        ['description' => 'Canon imageFORCE']
    ) === null, 'A toner candidate with an incompatible Printer-MIB supply class must not enter the catalog.');
    sync_check(app_glpi_cartridge_catalog_candidate(
        ['type' => 21, 'class' => 3, 'description' => 'Canon Toner T09 Black'],
        ['description' => 'Canon imageFORCE']
    ) === null, 'Unmapped Canon toner families must not be assigned an invented manufacturer SKU.');

    // Existing native GLPI CartridgeItem model: verify manufacturer, reference,
    // color and exact printer-model relation before deciding it is compatible.
    $catalogCalls = [];
    $catalogTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$catalogCalls): array {
        $catalogCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/search/Manufacturer/')) {
            $json = ['totalcount' => 1, 'data' => ['12' => ['2' => '12', '1' => 'Canon']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/search/CartridgeItem/')) {
            $json = ['totalcount' => 1, 'data' => ['65' => ['2' => '65', '1' => 'Canon Toner T03 Black', '34' => 'T03', '23' => 'Canon']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/CartridgeItem/65/CartridgeItem_PrinterModel/')) {
            $json = ['totalcount' => 1, 'data' => [['id' => 501, 'cartridgeitems_id' => 65, 'printermodels_id' => 77]]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        return ['status' => 404, 'body' => '{"message":"Unexpected catalog request"}', 'json' => ['message' => 'Unexpected catalog request']];
    };
    $catalogSync = app_glpi_sync_cartridge_catalog(
        $catalogTransport,
        'https://glpi.example.test/api.php/v1',
        ['Session-Token' => 'session-test'],
        ['device' => ['description' => 'Canon imageFORCE 520 /P'], 'supplies' => [
            ['type' => 21, 'class' => 3, 'description' => 'Canon Toner T03 Black', 'colorant' => 'black'],
        ]],
        ['printermodels_id' => 77, 'entities_id' => 1],
        true,
        false
    );
    sync_check(($catalogSync['results'][0]['status'] ?? null) === 'linked', 'An existing T03 CartridgeItem must be recognized and already-linked printer compatibility must be retained.');
    sync_check(($catalogSync['results'][0]['cartridge_item_id'] ?? null) === 65 && ($catalogSync['results'][0]['printer_model_id'] ?? null) === 77, 'The catalog result must expose the existing cartridge and the actual GLPI printer model IDs.');
    sync_check(count(array_filter($catalogCalls, static fn (array $call): bool => $call['method'] === 'POST')) === 0, 'Existing cartridge models and compatibility links must not be duplicated.');

    $wrongColorCalls = [];
    $wrongColorTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$wrongColorCalls): array {
        $wrongColorCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/search/Manufacturer/')) {
            $json = ['totalcount' => 1, 'data' => ['12' => ['2' => '12', '1' => 'Canon']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/search/CartridgeItem/')) {
            $json = ['totalcount' => 1, 'data' => ['65' => ['2' => '65', '1' => 'Canon Toner T06 Cyan', '34' => '3526C001', '23' => 'Canon']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        return ['status' => 404, 'body' => '{"message":"Unexpected request"}', 'json' => ['message' => 'Unexpected request']];
    };
    $wrongColorCatalog = app_glpi_sync_cartridge_catalog(
        $wrongColorTransport,
        'https://glpi.example.test/api.php/v1',
        ['Session-Token' => 'session-test'],
        ['device' => ['description' => 'Canon imageFORCE'], 'supplies' => [
            ['type' => 21, 'class' => 3, 'description' => 'Canon Toner T06', 'colorant' => 'black'],
        ]],
        ['printermodels_id' => 77, 'entities_id' => 1],
        true,
        false
    );
    sync_check(($wrongColorCatalog['results'][0]['status'] ?? null) === 'not_found', 'A T06 model explicitly marked cyan must never be matched to a black supply merely because its reference is identical.');
    sync_check(count(array_filter($wrongColorCalls, static fn (array $call): bool => str_contains($call['url'], '/CartridgeItem_PrinterModel/'))) === 0, 'A color-mismatched catalog entry must never receive a printer compatibility link.');

    // A T06 model can be created only when the operator explicitly enables
    // auto-create. The physical Cartridge stock endpoint must never be called.
    $autoCreateCalls = [];
    $autoCreateItems = [];
    $autoCreateRelations = [];
    $autoCreateTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$autoCreateCalls, &$autoCreateItems, &$autoCreateRelations): array {
        $autoCreateCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/search/Manufacturer/')) {
            $json = ['totalcount' => 1, 'data' => ['12' => ['2' => '12', '1' => 'Canon']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/search/CartridgeItem/')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $reference = (string) ($query['criteria'][0]['value'] ?? '');
            $reference = trim($reference, '^$');
            $rows = array_values(array_filter($autoCreateItems, static fn (array $row): bool => strtoupper((string) $row['34']) === strtoupper($reference)));
            $data = [];
            foreach ($rows as $row) {
                $data[(string) $row['2']] = $row;
            }
            $json = ['totalcount' => count($data), 'data' => $data];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/search/CartridgeItemType/')) {
            $json = ['totalcount' => 1, 'data' => ['8' => ['2' => '8', '1' => 'Toner']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'POST' && str_ends_with($url, '/CartridgeItem/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $autoCreateItems[] = ['2' => '91', '1' => (string) ($input['name'] ?? ''), '34' => (string) ($input['ref'] ?? ''), '23' => (string) ($input['manufacturers_id'] ?? '')];
            $json = ['id' => 91];
            return ['status' => 201, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/CartridgeItem/91/CartridgeItem_PrinterModel/')) {
            $json = ['totalcount' => count($autoCreateRelations), 'data' => $autoCreateRelations];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'POST' && str_ends_with($url, '/CartridgeItem_PrinterModel/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $autoCreateRelations[] = ['id' => 92, 'cartridgeitems_id' => (int) ($input['cartridgeitems_id'] ?? 0), 'printermodels_id' => (int) ($input['printermodels_id'] ?? 0)];
            $json = ['id' => 92];
            return ['status' => 201, 'body' => json_encode($json), 'json' => $json];
        }
        return ['status' => 404, 'body' => '{"message":"Unexpected catalog request"}', 'json' => ['message' => 'Unexpected catalog request']];
    };
    $t06AutoCreate = app_glpi_sync_cartridge_catalog(
        $autoCreateTransport,
        'https://glpi.example.test/api.php/v1',
        ['Session-Token' => 'session-test'],
        ['device' => ['description' => 'Canon imageFORCE 1643P'], 'supplies' => [
            ['type' => 21, 'class' => 3, 'description' => 'Canon Toner T06 Black', 'colorant' => 'black'],
        ]],
        ['printermodels_id' => 88, 'entities_id' => 1],
        true,
        true
    );
    sync_check(($t06AutoCreate['results'][0]['status'] ?? null) === 'created_linked', 'Explicit auto-create must create and link a missing Canon T06 CartridgeItem model.');
    $createdT06Payload = null;
    foreach ($autoCreateCalls as $call) {
        if ($call['method'] === 'POST' && str_ends_with($call['url'], '/CartridgeItem/')) {
            $createdT06Payload = json_decode((string) $call['body'], true)['input'] ?? null;
        }
    }
    sync_check(($createdT06Payload['ref'] ?? null) === '3526C001' && ($createdT06Payload['manufacturers_id'] ?? null) === 12, 'An auto-created T06 model must have the official Canon Mexico SKU and manufacturer.');
    sync_check(count(array_filter($autoCreateCalls, static fn (array $call): bool => str_contains($call['url'], '/Cartridge/'))) === 0, 'Auto-create must never create, install, or modify a physical cartridge stock unit.');

    // End-to-end sync must pass the exact serial-verified Printer's model ID
    // to catalog linking and expose the linked SKU in the sync result.
    $pipelineCatalogCalls = [];
    $pipelineLogRows = [];
    $pipelineCatalogTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$pipelineCatalogCalls, &$pipelineLogRows): array {
        $pipelineCatalogCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_ends_with($url, '/initSession')) {
            $json = ['session_token' => 'session-test'];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_ends_with($url, '/getFullSession')) {
            $json = ['session' => ['glpi_currenttime' => '2026-12-03 10:00:00']];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/search/Printer/')) {
            $json = ['totalcount' => 1, 'data' => ['55' => ['2' => '55', '5' => 'CANON-SERIAL']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_ends_with($url, '/Printer/55')) {
            $json = ['id' => 55, 'serial' => 'CANON-SERIAL', 'last_pages_counter' => 340, 'printermodels_id' => 77, 'entities_id' => 1];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => count($pipelineLogRows), 'data' => array_values($pipelineLogRows)];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'POST' && str_ends_with($url, '/PrinterLog/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $input['id'] = 902;
            $pipelineLogRows[] = $input;
            $json = ['id' => 902];
            return ['status' => 201, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/Printer/55/Printer_CartridgeInfo/')) {
            $json = ['totalcount' => 1, 'data' => [['id' => 21, 'printers_id' => 55, 'property' => 'tonerblack', 'value' => '99']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/search/Manufacturer/')) {
            $json = ['totalcount' => 1, 'data' => ['12' => ['2' => '12', '1' => 'Canon']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/search/CartridgeItem/')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $reference = (string) ($query['criteria'][0]['value'] ?? '');
            if ($reference === '^2725C001$') {
                $json = ['totalcount' => 1, 'data' => ['65' => ['2' => '65', '1' => 'Canon Toner T03 Black', '34' => '2725C001', '23' => 'Canon']]];
            } else {
                $json = ['totalcount' => 0, 'data' => []];
            }
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/CartridgeItem/65/CartridgeItem_PrinterModel/')) {
            $json = ['totalcount' => 1, 'data' => [['id' => 501, 'cartridgeitems_id' => 65, 'printermodels_id' => 77]]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_ends_with($url, '/killSession')) {
            return ['status' => 200, 'body' => '{"message":"session killed"}', 'json' => ['message' => 'session killed']];
        }
        return ['status' => 404, 'body' => '{"message":"Unexpected request"}', 'json' => ['message' => 'Unexpected request']];
    };
    $pipelineSnmp = sync_snmp_result('CANON-SERIAL', 340, [
        ['index' => '1.1', 'type' => 21, 'class' => 3, 'description' => 'Canon Toner T03 Black', 'colorant' => 'black', 'percentage' => 99],
    ]);
    $pipelineSnmp['device']['description'] = 'Canon imageFORCE 520 /P';
    $pipelineCatalogResult = app_sync_glpi_printer(
        sync_config() + ['cartridge_catalog_enabled' => true, 'cartridge_catalog_auto_create' => false],
        $pipelineSnmp,
        $pipelineCatalogTransport
    );
    sync_check(($pipelineCatalogResult['catalog'][0]['status'] ?? null) === 'linked', 'The main GLPI sync pipeline must run catalog lookup after exact-serial Printer verification.');
    sync_check(($pipelineCatalogResult['catalog'][0]['printer_model_id'] ?? null) === 77, 'The main GLPI sync pipeline must link compatibility to printermodels_id from the verified GLPI Printer record.');
    sync_check(!str_contains(json_encode($pipelineCatalogCalls, JSON_THROW_ON_ERROR), '/Cartridge/'), 'The end-to-end catalog sync must not create physical cartridge units.');

    $hpCalls = [];
    $hpSync = app_sync_glpi_printer(sync_config(), sync_snmp_result('SERIAL-001', 340, [
        ['index' => '1.1', 'type' => 3, 'class' => 3, 'description' => 'Black Toner S/N:CRUM-200309A6428', 'colorant' => 'Black', 'percentage' => 36],
        ['index' => '1.2', 'type' => 1, 'class' => 3, 'description' => 'Transfer Roller', 'percentage' => 94],
        ['index' => '1.3', 'type' => 15, 'class' => 3, 'description' => 'Fuser Life', 'percentage' => 94],
        ['index' => '1.4', 'type' => 1, 'class' => 3, 'description' => 'Pick-up Roller', 'percentage' => 94],
        ['index' => '1.5', 'type' => 1, 'class' => 3, 'description' => 'ADF Roller', 'percentage' => 99],
        ['index' => '1.6', 'type' => 1, 'class' => 3, 'description' => 'ADF Rubber Pad', 'percentage' => 99],
    ]), sync_transport($hpCalls));
    sync_check($hpSync['success'] === true && count($hpSync['consumables']) === 6, 'The GLPI synchronization pipeline must process all six measurable components from the HP sample.');
    $hpPostedProperties = [];
    foreach ($hpCalls as $hpCall) {
        if ($hpCall['method'] === 'POST' && str_ends_with($hpCall['url'], '/Printer_CartridgeInfo/')) {
            $hpPayload = json_decode((string) $hpCall['body'], true);
            $hpPostedProperties[] = $hpPayload['input']['property'] ?? null;
        }
    }
    sync_check(in_array('transferkit', $hpPostedProperties, true), 'The HP Transfer Roller must be sent to GLPI transferkit.');
    sync_check(in_array('Pick-up Roller', $hpPostedProperties, true), 'The HP Pick-up Roller must be sent as a separate readable native inventory property.');
    sync_check(in_array('ADF Roller', $hpPostedProperties, true), 'The HP ADF Roller must be sent as a separate readable native inventory property.');
    sync_check(in_array('ADF Rubber Pad', $hpPostedProperties, true), 'The HP ADF Rubber Pad must be sent as a separate readable native inventory property.');

    // The CartridgeInfo API also accepts descriptive text values. Validate the
    // full sync/readback path for Brother status enums instead of numeric 1..3.
    $brotherTextCalls = [];
    $brotherTextSnmp = sync_snmp_result('SERIAL-001', 340, []);
    $brotherTextSnmp['device']['brother_private'] = ['sections' => [['rows' => [
        ['key' => 'toner_black', 'value' => '1'],
    ]]]];
    $brotherTextSync = app_sync_glpi_printer(sync_config(), $brotherTextSnmp, sync_transport($brotherTextCalls));
    $brotherTextResult = array_values(array_filter($brotherTextSync['consumables'] ?? [], static fn (array $row): bool => ($row['property'] ?? '') === 'tonerblack'))[0] ?? [];
    sync_check(($brotherTextResult['verified_value'] ?? null) === 'Low', 'A Brother toner status is written and read back as Low text in GLPI Printer_CartridgeInfo.');
    $brotherTextPayloads = array_values(array_filter($brotherTextCalls, static fn (array $call): bool => $call['method'] === 'PUT' && str_contains($call['url'], '/Printer_CartridgeInfo/')));
    $brotherTextBody = isset($brotherTextPayloads[0]['body']) ? json_decode((string) $brotherTextPayloads[0]['body'], true) : [];
    sync_check(($brotherTextBody['input']['value'] ?? null) === 'Low', 'The GLPI CartridgeInfo API receives the Brother textual status rather than a false 1% value.');

    $cmyk = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Toner cartridge', 'colorant' => 'Black', 'percentage' => 91],
        ['index' => '2', 'type' => 3, 'class' => 3, 'description' => 'Toner cartridge', 'colorant' => 'Cyan', 'percentage' => 82],
        ['index' => '3', 'type' => 3, 'class' => 3, 'description' => 'Toner cartridge', 'colorant' => 'Magenta', 'percentage' => 73],
        ['index' => '4', 'type' => 3, 'class' => 3, 'description' => 'Toner cartridge', 'colorant' => 'Yellow', 'percentage' => 64],
    ]);
    sync_check(array_column($cmyk, 'property') === ['tonerblack', 'tonercyan', 'tonermagenta', 'toneryellow'], 'All four standard color toners must map independently to GLPI native properties.');
    $ambiguousColor = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Toner cyan', 'colorant' => 'Cyan', 'percentage' => 71],
        ['index' => '2', 'type' => 3, 'class' => 3, 'description' => 'Toner supply', 'colorant' => null, 'percentage' => 62],
    ]);
    sync_check(array_column($ambiguousColor, 'property') === ['tonercyan', 'Toner supply'], 'An uncolored supply must remain a distinct descriptive GLPI property when another toner from the same family is present.');
    $matteSupplies = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 35, 'class' => 3, 'description' => 'Matte black toner', 'colorant' => 'Black', 'percentage' => 44],
        ['index' => '2', 'type' => 36, 'class' => 3, 'description' => 'Matte cyan ink', 'colorant' => 'Cyan', 'percentage' => 66],
        ['index' => '3', 'type' => 36, 'class' => 3, 'description' => 'Matte black ink', 'colorant' => 'Black', 'percentage' => 55],
    ]);
    sync_check(array_column($matteSupplies, 'property') === ['tonerblack', 'cartridgecyan', 'cartridgeblackmatte'], 'IANA matte toner and ink values must use supported GLPI toner/cartridge and black-matte tags.');

    $secondBlackToner = app_glpi_prepare_consumable_updates([
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner 1', 'colorant' => 'Black', 'percentage' => 80],
        ['index' => '2', 'type' => 3, 'class' => 3, 'description' => 'Black toner 2', 'colorant' => 'Black', 'percentage' => 60],
    ]);
    sync_check(array_column($secondBlackToner, 'property') === ['tonerblack', 'tonerblack2'], 'A second black toner must use GLPI native tonerblack2 alias.');

    // Successful path: exact serial, a non-decreasing counter, existing toner update,
    // and new cyan/fuser rows. Never send other Printer fields.
    $calls = [];
    $transport = sync_transport($calls);
    $v1Snmp = sync_snmp_result('SERIAL-001', 340, [
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'colorant' => 'Black', 'percentage' => 42],
        ['index' => '2', 'type' => 21, 'class' => 3, 'description' => 'Cyan toner', 'colorant' => 'Cyan', 'percentage' => 0],
        ['index' => '3', 'type' => 15, 'class' => 3, 'description' => 'Fuser kit', 'percentage' => 55],
        ['index' => '4', 'type' => 3, 'class' => 3, 'description' => 'Toner unknown', 'percentage' => null],
    ]);
    $v1Snmp['device']['page_counters'] = ['prints' => 456789];
    $result = app_sync_glpi_printer(sync_config(), $v1Snmp, $transport);
    sync_check($result['success'] === true, 'The exact-match synchronization should complete.');
    sync_check($result['glpi_printer_id'] === 55, 'The GLPI item ID must be taken from the exact serial match.');
    sync_check(count($result['writes']) === 5, 'The successful path should report the current counter, daily PrinterLog history, existing toner update, new cyan toner row and new fuser row.');
    sync_check(($result['printer_log']['status'] ?? null) === 'created_verified' && ($result['printer_log']['date'] ?? null) === '2026-12-03', 'A successful first daily history sync must create and REST-verify one PrinterLog row using the GLPI session date.');
    sync_check(($result['counter']['status'] ?? null) === 'updated_verified' && ($result['counter']['verified_value'] ?? null) === 340, 'V1 must GET the printer after PUT and report the current page counter only after the exact value and serial are verified.');
    sync_check(count(array_filter($result['consumables'], static fn (array $item): bool => str_ends_with((string) ($item['status'] ?? ''), '_verified') && (string) ($item['verified_value'] ?? '') === (string) ($item['percentage'] ?? ''))) === 3, 'V1 must GET the final consumable collection and verify every published percentage before reporting success.');
    $printerWrite = null;
    $createdProperties = [];
    foreach ($calls as $call) {
        if ($call['method'] === 'PUT' && str_ends_with($call['url'], '/Printer/55')) {
            $printerWrite = json_decode((string) $call['body'], true);
        }
        if ($call['method'] === 'POST' && str_ends_with($call['url'], '/Printer_CartridgeInfo/')) {
            $createdProperties[] = json_decode((string) $call['body'], true);
        }
    }
    sync_check($printerWrite === ['input' => ['last_pages_counter' => 340]], 'The Printer PUT payload must contain only last_pages_counter.');
    $printerLogCreate = null;
    foreach ($calls as $call) {
        if ($call['method'] === 'POST' && str_ends_with($call['url'], '/PrinterLog/')) {
            $printerLogCreate = json_decode((string) $call['body'], true)['input'] ?? null;
        }
    }
    sync_check($printerLogCreate === ['itemtype' => 'Printer', 'items_id' => 55, 'date' => '2026-12-03', 'total_pages' => 340, 'prints' => 456789], 'V1 PrinterLog creation must preserve the Zebra lifetime label count as prints without converting it to pages.');
    sync_check(($result['printer_log']['date_attempts'] ?? 0) === 1, 'A normal V1 end-to-end synchronization must retrieve the GLPI session date through the legacy getFullSession endpoint.');
    $v1SessionCalls = array_values(array_filter($calls, static fn (array $call): bool => str_ends_with($call['url'], '/getFullSession')));
    sync_check(count($v1SessionCalls) === 1 && in_array('Session-Token: session-test', $v1SessionCalls[0]['headers'], true), 'V1 getFullSession must use the authenticated Session-Token created by initSession.');

    // Exercise the full REST V1 pipeline when getFullSession has a transient
    // error. The first 503 must be retried and the same date then used for the
    // idempotent daily PrinterLog write.
    $v1RetryCalls = [];
    $v1RetryBaseTransport = sync_transport($v1RetryCalls);
    $v1SessionRetryCount = 0;
    $v1RetryTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use ($v1RetryBaseTransport, &$v1SessionRetryCount): array {
        if (str_ends_with($url, '/getFullSession')) {
            $v1SessionRetryCount++;
            if ($v1SessionRetryCount === 1) {
                return ['status' => 503, 'body' => '{"message":"temporary V1 session failure"}', 'json' => ['message' => 'temporary V1 session failure']];
            }
        }
        return $v1RetryBaseTransport($url, $method, $headers, $body);
    };
    $v1RetrySnmp = sync_snmp_result('SERIAL-001', 340, []);
    $v1RetrySnmp['device']['page_counters'] = ['total_pages' => 340, 'copies' => 91];
    $v1RetryResult = app_sync_glpi_printer(sync_config(), $v1RetrySnmp, $v1RetryTransport);
    sync_check(($v1RetryResult['success'] ?? false) === true, 'The complete legacy V1 sync must recover after a transient getFullSession HTTP 503.');
    sync_check(($v1RetryResult['printer_log']['status'] ?? '') === 'created_verified' && ($v1RetryResult['printer_log']['date_attempts'] ?? 0) === 2, 'V1 must retry its session-date request and create/verify the daily PrinterLog point after recovery.');
    sync_check($v1SessionRetryCount === 2 && count(array_filter($v1RetryCalls, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/PrinterLog/'))) === 1, 'V1 recovery must perform two getFullSession attempts and exactly one PrinterLog create.');

    // A non-transient V1 permission/routing failure must be reported and must
    // not fabricate a date from the local IIS clock or create a history row.
    $v1DeniedCalls = [];
    $v1DeniedBaseTransport = sync_transport($v1DeniedCalls);
    $v1DeniedSessionCount = 0;
    $v1DeniedTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use ($v1DeniedBaseTransport, &$v1DeniedSessionCount): array {
        if (str_ends_with($url, '/getFullSession')) {
            $v1DeniedSessionCount++;
            return ['status' => 403, 'body' => '{"message":"getFullSession forbidden"}', 'json' => ['message' => 'getFullSession forbidden']];
        }
        return $v1DeniedBaseTransport($url, $method, $headers, $body);
    };
    $v1DeniedResult = app_sync_glpi_printer(sync_config(), $v1RetrySnmp, $v1DeniedTransport);
    sync_check(($v1DeniedResult['success'] ?? true) === false && ($v1DeniedResult['printer_log']['status'] ?? '') === 'glpi_date_unavailable', 'A denied V1 getFullSession must fail the PrinterLog result instead of claiming that history was written.');
    sync_check($v1DeniedSessionCount === 1 && count(array_filter($v1DeniedCalls, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/PrinterLog/'))) === 0, 'V1 must not retry a permanent 403 or write PrinterLog without an authoritative GLPI date.');
    sync_check(count(array_filter($v1DeniedCalls, static function (array $call): bool {
        if ($call['method'] !== 'PUT' || preg_match('~/Printer/\\d+$~', $call['url']) !== 1) return false;
        $payload = json_decode((string) ($call['body'] ?? ''), true);
        return array_key_exists('last_pages_counter', is_array($payload['input'] ?? null) ? $payload['input'] : []);
    })) === 0, 'V1 must not update Printer.last_pages_counter when getFullSession cannot provide an authoritative GLPI date.');

    // A counter-only replacement is a protected no-op during the detection
    // day. It must still report success with a warning (not a failed sync).
    $deferredCounterDb = new PDO('sqlite::memory:');
    $deferredCounterDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $deferredCounterDb->exec('CREATE TABLE printers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
    $deferredCounterDb->exec("INSERT INTO printers (id, name) VALUES (1, 'Counter only')");
    $deferredCounterDb->exec(<<<'SQL'
        CREATE TABLE glpi_sync_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            printer_id INTEGER NULL,
            success INTEGER NOT NULL,
            result_json TEXT NOT NULL,
            created_at TEXT NOT NULL
        )
    SQL);
    (require dirname(__DIR__) . '/database/migrations/010_glpi_consumable_alerts.php')['up']($deferredCounterDb);
    (require dirname(__DIR__) . '/database/migrations/012_glpi_printer_identity_cycles.php')['up']($deferredCounterDb);
    (require dirname(__DIR__) . '/database/migrations/013_glpi_printer_identity_asset_binding.php')['up']($deferredCounterDb);
    $deferredCounterDb->prepare('INSERT INTO glpi_sync_runs (printer_id, success, result_json, created_at) VALUES (1, 1, :json, :created)')->execute([
        ':json' => json_encode([
            'identity_type' => 'serial',
            'identity_value' => 'OLD-COUNTER-SERIAL',
            'serial' => 'OLD-COUNTER-SERIAL',
            'glpi_printer_id' => 55,
            'printer_log' => ['date' => '2026-12-03', 'status' => 'created_verified'],
        ], JSON_THROW_ON_ERROR),
        ':created' => '2026-12-03 09:00:00',
    ]);
    app_glpi_store_printer_identity_state(
        $deferredCounterDb,
        1,
        ['type' => 'serial', 'value' => 'OLD-COUNTER-SERIAL'],
        null,
        null,
        null,
        55,
        ['identity' => ['type' => 'serial', 'value' => 'OLD-COUNTER-SERIAL'], 'serial' => 'OLD-COUNTER-SERIAL', 'mac' => '']
    );
    app_glpi_prepare_printer_identity_cycle($deferredCounterDb, 1, 'serial', 'NEW-COUNTER-SERIAL', '2026-12-03', 55, 'NEW-COUNTER-SERIAL');
    $deferredConfig = sync_config();
    $deferredConfig['local_printer'] = ['id' => 1, 'name' => 'Counter only', 'ip_address' => '10.10.1.50'];
    $deferredSnmp = sync_snmp_result('NEW-COUNTER-SERIAL', 10, []);
    $deferredSnmp['device']['page_counters'] = ['total_pages' => 10];
    $deferredCalls = [];
    $deferredTransport = sync_transport($deferredCalls, [
        'glpi_counter' => 320,
        'glpi_currenttime' => '2026-12-03 10:00:00',
        'detail_serial' => 'NEW-COUNTER-SERIAL',
        'search_rows' => ['55' => ['2' => '55', '5' => 'NEW-COUNTER-SERIAL']],
    ]);
    $deferredResult = app_sync_glpi_printer($deferredConfig, $deferredSnmp, $deferredTransport, $deferredCounterDb);
    sync_check(($deferredResult['success'] ?? false) === true && ($deferredResult['counter']['status'] ?? '') === 'replacement_deferred', 'A counter-only printer replacement deferred to the next GLPI day must be a successful protected no-op.');
    sync_check(count(array_filter($deferredCalls, static fn (array $call): bool => $call['method'] === 'PUT' && str_ends_with($call['url'], '/Printer/55'))) === 0, 'A deferred counter-only replacement must not overwrite the previous asset counter on its detection day.');
    $deferredNextDay = app_glpi_prepare_printer_identity_cycle($deferredCounterDb, 1, 'serial', 'NEW-COUNTER-SERIAL', '2026-12-04', 55, 'NEW-COUNTER-SERIAL');
    sync_check(($deferredNextDay['action'] ?? '') === 'reset', 'The verified replacement reset should become eligible on the next GLPI calendar day.');

    // Lexmark private-MIB counters must flow through the same V1 sync path.
    // Printer-MIB remains the total/current counter source; the private MIB
    // contributes the documented monochrome and color page counters to PrinterLog.
    $lexmarkV1Calls = [];
    $lexmarkV1Transport = sync_transport($lexmarkV1Calls);
    $lexmarkV1Snmp = sync_snmp_result('SERIAL-001', 102061, []);
    $lexmarkV1Snmp['device']['description'] = 'Lexmark MX522adhe';
    $lexmarkV1Snmp['device']['object_id'] = '.1.3.6.1.4.1.641.52.71107184';
    $lexmarkV1Snmp['device']['page_counters'] = [
        'total_pages' => 102061, 'bw_pages' => 98700, 'color_pages' => 3361,
    ];
    $lexmarkV1Result = app_sync_glpi_printer(sync_config(), $lexmarkV1Snmp, $lexmarkV1Transport);
    sync_check($lexmarkV1Result['success'] === true, 'V1 Lexmark MX522adhe sync must complete with serial verification.');
    sync_check(($lexmarkV1Result['counter']['verified_value'] ?? null) === 102061, 'V1 Lexmark Printer.last_pages_counter must retain the standard current counter.');
    sync_check(($lexmarkV1Result['printer_log']['fields']['total_pages'] ?? null) === 102061, 'V1 Lexmark PrinterLog must retain cumulative total_pages.');
    foreach (['bw_pages' => 98700, 'color_pages' => 3361] as $field => $expected) {
        sync_check(($lexmarkV1Result['printer_log']['fields'][$field] ?? null) === $expected, 'V1 Lexmark PrinterLog must preserve documented private-MIB ' . $field . ' counter.');
    }

    // Zebra with no Printer-MIB serial: resolve the MAC from SNMP and match it
    // against the native GLPI Printer.uuid field discovered dynamically in V1.
    $zebraMac = '00:07:4D:6B:C2:A8';
    $zebraMacCalls = [];
    $zebraMacTransport = sync_transport($zebraMacCalls, ['detail_serial' => '', 'detail_uuid' => $zebraMac]);
    $zebraMacSnmp = sync_snmp_result('', 345, []);
    $zebraMacSnmp['device']['ip_address'] = '10.10.90.158';
    $zebraMacSnmp['device']['counter_details'] = [];
    $zebraMacSnmp['device']['zebra'] = [
        'identity_mac' => $zebraMac,
        'identity_mac_status' => 'matched_configured_ip',
        'identity_interface' => ['type_label' => 'Ethernet interno', 'ip_address' => '10.10.90.158'],
    ];
    $zebraMacSnmp['device']['network'] = [
        'source' => 'Zebra enterprise MIB',
        'identity_mac' => $zebraMac,
        'identity_mac_status' => 'matched_configured_ip',
        'identity_interface' => ['type_label' => 'Ethernet interno', 'ip_address' => '10.10.90.158'],
    ];
    $zebraMacSnmp['device']['page_counters'] = ['prints' => 923098];
    $zebraMacResult = app_sync_glpi_printer(sync_config(), $zebraMacSnmp, $zebraMacTransport);
    sync_check($zebraMacResult['success'] === true && $zebraMacResult['glpi_printer_id'] === 55, 'V1 must synchronize a serial-less Zebra when the exact SNMP MAC matches the existing GLPI Printer.uuid.');
    sync_check(($zebraMacResult['identity_type'] ?? '') === 'uuid_mac' && ($zebraMacResult['identity_value'] ?? '') === $zebraMac, 'V1 sync results must identify the alternative identity as the normalized MAC/UUID pair.');
    sync_check(count(array_filter($zebraMacCalls, static fn (array $call): bool => str_contains($call['url'], '/listSearchOptions/Printer?raw=true'))) === 1, 'V1 must discover the native Printer.uuid search option dynamically rather than hard-code a search-option ID.');
    $uuidSearchCall = null;
    foreach ($zebraMacCalls as $call) {
        if (str_contains($call['url'], '/search/Printer/')) {
            $uuidSearchCall = $call;
            break;
        }
    }
    $uuidSearchQuery = [];
    parse_str((string) (parse_url((string) ($uuidSearchCall['url'] ?? ''), PHP_URL_QUERY) ?? ''), $uuidSearchQuery);
    sync_check((string) ($uuidSearchQuery['criteria'][0]['field'] ?? '') === '80' && ($uuidSearchQuery['criteria'][0]['value'] ?? '') === $zebraMac, 'V1 must query the discovered UUID field using the exact normalized SNMP MAC.');
    sync_check(($zebraMacResult['printer_log']['fields']['prints'] ?? null) === 923098, 'V1 MAC/UUID identity must preserve Zebra labels as PrinterLog.prints.');
    sync_check(($zebraMacResult['counter']['status'] ?? null) === 'updated_verified' && ($zebraMacResult['counter']['verified_value'] ?? null) === 923098, 'V1 must mirror the Zebra historical prints odometer into Printer.last_pages_counter when Printer-MIB has no current counter.');
    sync_check(($zebraMacResult['counter']['metric'] ?? null) === 'prints' && ($zebraMacResult['counter']['unit_label'] ?? null) === 'etiquetas', 'V1 counter results must preserve the Zebra label semantics and never rename the source metric to pages.');
    $zebraCurrentCounterPut = null;
    foreach ($zebraMacCalls as $call) {
        if ($call['method'] === 'PUT' && str_ends_with($call['url'], '/Printer/55')) {
            $zebraCurrentCounterPut = json_decode((string) $call['body'], true);
            break;
        }
    }
    sync_check($zebraCurrentCounterPut === ['input' => ['last_pages_counter' => 923098]], 'V1 must show the Zebra lifetime label count in the GLPI printer current-counter field while retaining PrinterLog.prints.');

    // Non-Zebra devices can use the common IF-MIB/IP-MIB MAC/IP discovery
    // path when their firmware exposes these standard tables.
    $genericMacCalls = [];
    $genericMacTransport = sync_transport($genericMacCalls, ['detail_serial' => '', 'detail_uuid' => $zebraMac]);
    $genericMacSnmp = sync_snmp_result('', 0, []);
    $genericMacSnmp['device']['counter_details'] = [];
    $genericMacSnmp['device']['description'] = 'HP LaserJet Enterprise network printer';
    $genericMacSnmp['device']['object_id'] = '.1.3.6.1.4.1.11.2.3.9.1';
    $genericMacSnmp['device']['network'] = [
        'source' => 'IF-MIB + MIB-II IP-MIB',
        'identity_mac' => $zebraMac,
        'identity_mac_status' => 'matched_configured_ip',
        'identity_interface' => ['index' => '2', 'description' => 'ethernet1', 'ip_address' => '10.10.90.158'],
    ];
    $genericMacSnmp['device']['page_counters'] = ['total_pages' => 765432];
    $genericMacResult = app_sync_glpi_printer(sync_config(), $genericMacSnmp, $genericMacTransport);
    sync_check($genericMacResult['success'] === true && ($genericMacResult['identity_type'] ?? '') === 'uuid_mac', 'V1 must allow a non-Zebra manufacturer to use an exact MAC from standard IF-MIB/IP-MIB when serial is unavailable.');
    sync_check(($genericMacResult['counter']['verified_value'] ?? null) === 765432, 'V1 must mirror a vendor historical total_pages metric into GLPI current counter when Printer-MIB current counter is absent.');

    // Brother QL-810W reports a standard Printer-MIB life counter but its
    // generic Thermal/-2 row is excluded by SNMP diagnostics. The sync path
    // must continue sending both the current counter and daily PrinterLog.
    $brotherQlCalls = [];
    $brotherQlTransport = sync_transport($brotherQlCalls, [
        'detail_serial' => 'E0Z457965',
        'search_rows' => ['55' => ['2' => '55', '5' => 'E0Z457965']],
    ]);
    $brotherQlSnmp = sync_snmp_result('E0Z457965', 12414, []);
    $brotherQlSnmp['device']['description'] = 'Brother NC-36002w, Firmware Ver.1.00, MID 8V7109';
    $brotherQlSnmp['device']['object_id'] = '.1.3.6.1.4.1.2435.2.3.9.1';
    $brotherQlSnmp['device']['page_counters'] = [];
    $brotherQlResult = app_sync_glpi_printer(sync_config(), $brotherQlSnmp, $brotherQlTransport);
    sync_check($brotherQlResult['success'] === true, 'V1 Brother QL sync must complete using its exact serial.');
    sync_check(($brotherQlResult['counter']['verified_value'] ?? null) === 12414, 'V1 Brother QL must update and read back Printer.last_pages_counter from its Printer-MIB life counter.');
    sync_check(($brotherQlResult['printer_log']['fields']['total_pages'] ?? null) === 12414, 'V1 Brother QL must retain the 12414 cumulative counter in the daily PrinterLog total_pages field.');
    sync_check(($brotherQlResult['printer_log']['status'] ?? null) === 'created_verified', 'V1 Brother QL daily PrinterLog write must be verified.');
    sync_check(($brotherQlResult['consumables'] ?? []) === [], 'V1 Brother QL with an unknown Thermal sentinel must not write a cartridge/toner percentage.');
    sync_check(count(array_filter($brotherQlCalls, static fn (array $call): bool => in_array($call['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true) && str_contains($call['url'], '/Printer_CartridgeInfo/'))) === 0, 'V1 Brother QL must not create or update a consumable for the generic Thermal row.');

    $duplicateMacCalls = [];
    $duplicateMacTransport = sync_transport($duplicateMacCalls, [
        'detail_serial' => '',
        'detail_uuid' => $zebraMac,
        'uuid_search_rows' => [
            '55' => ['2' => '55', '80' => $zebraMac],
            '56' => ['2' => '56', '80' => $zebraMac],
        ],
    ]);
    $duplicateMacResult = app_sync_glpi_printer(sync_config(), $zebraMacSnmp, $duplicateMacTransport);
    sync_check($duplicateMacResult['success'] === false && str_contains($duplicateMacResult['title'], 'duplicado'), 'V1 must reject multiple GLPI printers with the same UUID/MAC.');
    sync_check(count(array_filter($duplicateMacCalls, static fn (array $call): bool => in_array($call['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true))) === 0, 'V1 duplicate UUID/MAC matches must be rejected before every GLPI write.');

    $wrongUuidCalls = [];
    $wrongUuidTransport = sync_transport($wrongUuidCalls, ['detail_serial' => '', 'detail_uuid' => '00:07:4D:AA:BB:CC', 'uuid_search_rows' => ['55' => ['2' => '55', '80' => $zebraMac]]]);
    $wrongUuidResult = app_sync_glpi_printer(sync_config(), $zebraMacSnmp, $wrongUuidTransport);
    sync_check($wrongUuidResult['success'] === false && str_contains($wrongUuidResult['title'], 'no coincide'), 'V1 must reject a candidate whose individual Printer GET does not confirm the same UUID/MAC.');
    sync_check(count(array_filter($wrongUuidCalls, static fn (array $call): bool => in_array($call['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true))) === 0, 'V1 must not write when the final individual UUID identity check fails.');

    $uuidOptionCalls = [];
    $uuidOptionMissingTransport = sync_transport($uuidOptionCalls, [
        'detail_serial' => '', 'detail_uuid' => $zebraMac,
        'uuid_search_options' => [5 => ['table' => 'glpi_printers', 'field' => 'serial', 'name' => 'Serial number']],
    ]);
    $uuidOptionMissing = app_sync_glpi_printer(sync_config(), $zebraMacSnmp, $uuidOptionMissingTransport);
    sync_check($uuidOptionMissing['success'] === false && str_contains($uuidOptionMissing['title'], 'UUID'), 'V1 must fail clearly when GLPI does not expose a native Printer.uuid search option.');
    sync_check(count(array_filter($uuidOptionCalls, static fn (array $call): bool => str_contains($call['url'], '/search/Printer/'))) === 0, 'V1 must not guess a search-option ID when the native UUID option is absent.');

    // GLPI REST V1 child collections are bare JSON arrays; the total is in
    // Content-Range, not in a JSON totalcount field. An empty first collection
    // must therefore be accepted as empty and the first cumulative point created.
    $v1BareRows = [];
    $v1BareCalls = [];
    $v1BareTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$v1BareRows, &$v1BareCalls): array {
        $v1BareCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = array_values($v1BareRows);
            $count = count($json);
            $contentRange = $count === 0 ? '0-0/0' : '0-' . ($count - 1) . '/' . $count;
            return [
                'status' => 200,
                'body' => json_encode($json, JSON_THROW_ON_ERROR),
                'json' => $json,
                'headers' => ['content-range' => $contentRange],
            ];
        }
        if ($method === 'POST' && str_ends_with($url, '/PrinterLog/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $input['id'] = 14584;
            $v1BareRows[] = $input;
            $json = ['id' => 14584];
            return ['status' => 201, 'body' => json_encode($json), 'json' => $json];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected V1 bare PrinterLog request"}', 'json' => ['message' => 'unexpected V1 bare PrinterLog request']];
    };
    sync_check(app_glpi_response_collection_total(['json' => [], 'headers' => ['Content-Range' => '0-0/0']]) === 0, 'An empty legacy V1 child collection must obtain its zero total from the case-insensitive Content-Range header.');
    sync_check(app_glpi_response_collection_total(['json' => [['id' => 1]], 'headers' => ['content-range' => '0-0/1']]) === 1, 'A non-empty legacy V1 child collection must obtain its total from Content-Range.');
    sync_check(app_glpi_response_collection_total(['json' => [], 'headers' => []]) === null, 'The low-level total parser must not invent a total when collection headers are absent.');
    $wrappedV1NoRange = app_glpi_read_printer_log_rows(
        static fn (string $url, string $method, array $headers = [], ?string $body = null): array => [
            'status' => 200,
            'body' => '{"data":[{"id":14583,"itemtype":"Printer","items_id":55,"date":"2026-12-03","total_pages":45484}]}',
            'json' => ['data' => [['id' => 14583, 'itemtype' => 'Printer', 'items_id' => 55, 'date' => '2026-12-03', 'total_pages' => 45484]]],
        ],
        'https://glpi.example.test/api.php/v1',
        55,
        ['Session-Token: session-test']
    );
    sync_check(($wrappedV1NoRange['success'] ?? false) === true && ($wrappedV1NoRange['total'] ?? null) === 1, 'A short data-wrapped collection without Content-Range may be inferred complete when every row is valid.');
    $v1BareFirst = app_glpi_sync_printer_log($v1BareTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', ['total_pages' => 45484], 45484);
    sync_check(($v1BareFirst['status'] ?? null) === 'created_verified', 'The first V1 PrinterLog point must be created and verified when GLPI returns an empty bare array with Content-Range 0.');
    sync_check(count($v1BareRows) === 1 && ($v1BareRows[0]['total_pages'] ?? null) === 45484 && ($v1BareRows[0]['date'] ?? null) === '2026-12-03', 'The first V1 daily point must persist the real cumulative reading and GLPI-local date.');
    sync_check(count(array_filter($v1BareCalls, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/PrinterLog/'))) === 1, 'The empty V1 collection must trigger exactly one PrinterLog POST.');

    // Realistic GLPI V1 compatibility case: a bare child collection with no
    // Content-Range header. A short first page is complete; POST is followed
    // by a GET that returns the newly created row, also without that header.
    $v1NoRangeRows = [];
    $v1NoRangeCalls = [];
    $v1NoRangeTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$v1NoRangeRows, &$v1NoRangeCalls): array {
        $v1NoRangeCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = array_values($v1NoRangeRows);
            return ['status' => 200, 'body' => json_encode($json, JSON_THROW_ON_ERROR), 'json' => $json];
        }
        if ($method === 'POST' && str_ends_with($url, '/PrinterLog/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $input['id'] = 14585;
            $v1NoRangeRows[] = $input;
            return ['status' => 201, 'body' => '{"id":14585}', 'json' => ['id' => 14585]];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected V1 no-range PrinterLog request"}', 'json' => ['message' => 'unexpected V1 no-range PrinterLog request']];
    };
    $v1NoRangeFirst = app_glpi_sync_printer_log($v1NoRangeTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', ['total_pages' => 45484], 45484);
    sync_check(($v1NoRangeFirst['status'] ?? null) === 'created_verified', 'V1 must create and verify the first PrinterLog row when GLPI returns a valid short bare array without Content-Range.');
    sync_check(count($v1NoRangeRows) === 1 && ($v1NoRangeRows[0]['total_pages'] ?? null) === 45484, 'V1 no-Content-Range fallback must persist the real cumulative page counter.');
    sync_check(count(array_filter($v1NoRangeCalls, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/PrinterLog/'))) === 1, 'V1 no-Content-Range fallback must issue exactly one first-row POST.');
    sync_check(str_contains((string) ($v1NoRangeFirst['message'] ?? ''), 'GLPI omitió Content-Range'), 'The successful V1 result must disclose that a short page was used because GLPI omitted Content-Range.');

    $fullPageWithoutRange = [];
    for ($i = 1; $i <= 100; $i++) {
        $fullPageWithoutRange[] = ['id' => $i, 'itemtype' => 'Printer', 'items_id' => 55, 'date' => '2026-09-' . str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT), 'total_pages' => 1000 + $i];
    }
    $v1FullPageNoRangeTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use ($fullPageWithoutRange): array {
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            return ['status' => 200, 'body' => json_encode($fullPageWithoutRange, JSON_THROW_ON_ERROR), 'json' => $fullPageWithoutRange];
        }
        return ['status' => 404, 'body' => '{"message":"write should not be attempted"}', 'json' => ['message' => 'write should not be attempted']];
    };
    $v1FullPageNoRange = app_glpi_sync_printer_log($v1FullPageNoRangeTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', ['total_pages' => 45484], 45484);
    sync_check(($v1FullPageNoRange['status'] ?? null) === 'read_failed', 'V1 must keep failing closed when a full 100-row page has no total metadata.');

    // Native daily PrinterLog upsert: repeated syncs on the same GLPI-local
    // date update the same row; a later date creates a second cumulative point.
    $dailyLogRows = [];
    $dailyLogCalls = [];
    $dailyLogDate = '2026-12-03 23:58:00';
    $dailyLogTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$dailyLogRows, &$dailyLogCalls): array {
        $dailyLogCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => count($dailyLogRows), 'data' => array_values($dailyLogRows)];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'POST' && str_ends_with($url, '/PrinterLog/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            foreach ($dailyLogRows as $existing) {
                if (($existing['itemtype'] ?? '') === ($input['itemtype'] ?? '')
                    && (int) ($existing['items_id'] ?? 0) === (int) ($input['items_id'] ?? 0)
                    && ($existing['date'] ?? '') === ($input['date'] ?? '')) {
                    return ['status' => 409, 'body' => '{"message":"unique constraint"}', 'json' => ['message' => 'unique constraint']];
                }
            }
            $input['id'] = 1000 + count($dailyLogRows);
            $dailyLogRows[] = $input;
            $json = ['id' => $input['id']];
            return ['status' => 201, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'PUT' && preg_match('~/PrinterLog/(\d+)$~', $url, $matches) === 1) {
            $id = (int) $matches[1];
            $input = json_decode((string) $body, true)['input'] ?? [];
            foreach ($dailyLogRows as &$existing) {
                if ((int) ($existing['id'] ?? 0) === $id) {
                    $existing = array_merge($existing, $input);
                    unset($existing);
                    $json = [['id' => true, 'message' => '']];
                    return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
                }
            }
            unset($existing);
            return ['status' => 404, 'body' => '{"message":"not found"}', 'json' => ['message' => 'not found']];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected PrinterLog test request"}', 'json' => ['message' => 'unexpected PrinterLog test request']];
    };

    $dailyMetricsOne = ['total_pages' => 1564, 'bw_pages' => 1200, 'color_pages' => 364];
    $dailyFirst = app_glpi_sync_printer_log($dailyLogTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', $dailyMetricsOne, 1500);
    sync_check(($dailyFirst['status'] ?? null) === 'created_verified' && count($dailyLogRows) === 1, 'The first reading for a GLPI-local date must create and verify exactly one native PrinterLog record.');
    sync_check(($dailyLogRows[0]['total_pages'] ?? null) === 1564 && ($dailyLogRows[0]['bw_pages'] ?? null) === 1200 && ($dailyLogRows[0]['color_pages'] ?? null) === 364, 'PrinterLog must store cumulative total/BW/color readings as provided, without computing daily deltas.');
    sync_check(!array_key_exists('prints', $dailyLogRows[0]) && !array_key_exists('copies', $dailyLogRows[0]), 'Fields absent from SNMP must not be included in the REST creation payload.');

    $dailyMetricsTwo = ['total_pages' => 1570, 'bw_pages' => 1204, 'color_pages' => 366];
    $dailySecond = app_glpi_sync_printer_log($dailyLogTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', $dailyMetricsTwo, 1564);
    sync_check(($dailySecond['status'] ?? null) === 'updated_verified' && count($dailyLogRows) === 1, 'A second reading on the same date must PUT the existing daily row rather than create a duplicate.');
    sync_check(($dailyLogRows[0]['total_pages'] ?? null) === 1570 && ($dailyLogRows[0]['bw_pages'] ?? null) === 1204 && ($dailyLogRows[0]['color_pages'] ?? null) === 366, 'The same-day PrinterLog row must contain the latest accumulated values after the idempotent update.');
    sync_check(count(array_filter($dailyLogCalls, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/PrinterLog/'))) === 1, 'Two syncs on one date must result in one POST only; the second operation must be PUT.');

    $partialDaily = app_glpi_sync_printer_log($dailyLogTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', ['total_pages' => 1576], 1570);
    sync_check(($partialDaily['status'] ?? null) === 'updated_verified' && count($dailyLogRows) === 1, 'A same-day partial SNMP reading must update the existing row without creating another daily point.');
    sync_check(($dailyLogRows[0]['total_pages'] ?? null) === 1576 && ($dailyLogRows[0]['bw_pages'] ?? null) === 1204 && ($dailyLogRows[0]['color_pages'] ?? null) === 366, 'Same-day updates must preserve historical fields that the latest SNMP reading did not provide.');

    // Canon Counter Check: repair only the old, proven 101=>copies misclassification.
    // The user-reported imageFORCE 520/P readings were 101=560, 201=98, 301=462, 501=41.
    $canonCorrectionMetadata = ['canon_c55xx_reclassification' => [
        'rule' => 'canon_c55xx_101_to_201',
        'enterprise_oid' => '1.3.6.1.4.1.1602',
        'sys_object_id' => 'iso.3.6.1.4.1.1602.4.7',
        'total_1' => 560,
        'copy_total_1' => 98,
    ]];
    $canonCorrectionCandidate = app_glpi_canon_copy_counter_correction(
        ['total_pages' => 560, 'copies' => 560],
        ['total_pages' => 560, 'copies' => 98],
        $canonCorrectionMetadata
    );
    sync_check(is_array($canonCorrectionCandidate) && ($canonCorrectionCandidate['previous_copies'] ?? null) === 560, 'Canon semantic correction must validate the exact known 101/201 reclassification and accept iso.3.6.1.4.1.1602 sysObjectID notation.');
    sync_check(app_glpi_canon_copy_counter_correction(
        ['total_pages' => 550, 'copies' => 560],
        ['total_pages' => 560, 'copies' => 98],
        $canonCorrectionMetadata
    ) === null, 'Canon correction must not relax the regression guard unless the old copies field exactly duplicated total_pages.');
    $wrongCanonMetadata = $canonCorrectionMetadata;
    $wrongCanonMetadata['canon_c55xx_reclassification']['sys_object_id'] = 'iso.3.6.1.4.1.641.52.71107184';
    sync_check(app_glpi_canon_copy_counter_correction(
        ['total_pages' => 560, 'copies' => 560],
        ['total_pages' => 560, 'copies' => 98],
        $wrongCanonMetadata
    ) === null, 'Canon correction must reject metadata carrying a non-Canon enterprise OID.');

    $canonRepairRows = [[
        'id' => 1250, 'itemtype' => 'Printer', 'items_id' => 55, 'date' => '2026-12-03',
        'total_pages' => 560, 'copies' => 560, 'prints' => 462, 'scanned' => 41,
    ]];
    $canonRepairCalls = [];
    $canonRepairTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$canonRepairRows, &$canonRepairCalls): array {
        $canonRepairCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => count($canonRepairRows), 'data' => array_values($canonRepairRows)];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'PUT' && preg_match('~/PrinterLog/(\d+)$~', $url, $matches) === 1) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            foreach ($canonRepairRows as &$row) {
                if ((int) ($row['id'] ?? 0) === (int) $matches[1]) {
                    $row = array_merge($row, $input);
                }
            }
            unset($row);
            return ['status' => 200, 'body' => '[{"id":true,"message":""}]', 'json' => [['id' => true, 'message' => '']]];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected Canon correction request"}', 'json' => ['message' => 'unexpected Canon correction request']];
    };
    $canonRepair = app_glpi_sync_printer_log(
        $canonRepairTransport,
        'https://glpi.example.test/api.php/v1',
        55,
        ['Session-Token: session-test'],
        '2026-12-03',
        ['total_pages' => 560, 'copies' => 98, 'prints' => 462, 'scanned' => 41],
        560,
        $canonCorrectionMetadata
    );
    sync_check(($canonRepair['status'] ?? null) === 'updated_verified' && ($canonRepairRows[0]['copies'] ?? null) === 98, 'The next verified Canon sync must repair the same-day GLPI copies field from 560 to the documented Copy Total 1 value 98.');
    sync_check(($canonRepairRows[0]['total_pages'] ?? null) === 560 && ($canonRepairRows[0]['prints'] ?? null) === 462 && ($canonRepairRows[0]['scanned'] ?? null) === 41, 'Canon semantic correction must preserve independent total, print and scan counters.');
    sync_check(count($canonRepair['semantic_corrections'] ?? []) === 1 && str_contains((string) ($canonRepair['semantic_corrections'][0]['message'] ?? ''), 'OID 101'), 'The correction result must disclose why the copies field was reclassified.');
    sync_check(count(array_filter($canonRepairCalls, static fn (array $call): bool => str_ends_with($call['url'], '/PrinterLog/1250') && $call['method'] === 'PUT')) === 1, 'The corrected Canon copies counter is written directly to the native PrinterLog record through REST V1.');

    $canonUnprovenRows = [[
        'id' => 1251, 'itemtype' => 'Printer', 'items_id' => 55, 'date' => '2026-12-03',
        'total_pages' => 550, 'copies' => 560,
    ]];
    $canonUnprovenTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$canonUnprovenRows): array {
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => count($canonUnprovenRows), 'data' => array_values($canonUnprovenRows)];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'PUT' && preg_match('~/PrinterLog/(\d+)$~', $url, $matches) === 1) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            foreach ($canonUnprovenRows as &$row) {
                if ((int) ($row['id'] ?? 0) === (int) $matches[1]) {
                    $row = array_merge($row, $input);
                }
            }
            unset($row);
            return ['status' => 200, 'body' => '[{"id":true,"message":""}]', 'json' => [['id' => true, 'message' => '']]];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected unproven Canon correction request"}', 'json' => ['message' => 'unexpected unproven Canon correction request']];
    };
    $canonUnproven = app_glpi_sync_printer_log(
        $canonUnprovenTransport,
        'https://glpi.example.test/api.php/v1',
        55,
        ['Session-Token: session-test'],
        '2026-12-03',
        ['total_pages' => 560, 'copies' => 98],
        560,
        $canonCorrectionMetadata
    );
    sync_check(str_starts_with((string) ($canonUnproven['status'] ?? ''), 'updated_verified_with_reset_fields') && ($canonUnprovenRows[0]['copies'] ?? null) === 560, 'An unproven Canon baseline must keep the copies regression blocked and leave the prior value unchanged.');

    // A child response without the actual parent identity is not accepted as
    // a verified log row, even when the nested URL contains the printer ID.
    $identityCalls = [];
    $identityTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$identityCalls): array {
        $identityCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => 1, 'data' => [['id' => 88, 'date' => '2026-12-03', 'total_pages' => 1500]]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected PrinterLog identity test request"}', 'json' => ['message' => 'unexpected PrinterLog identity test request']];
    };
    $identityResult = app_glpi_sync_printer_log($identityTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', ['total_pages' => 1564], 1500);
    sync_check(($identityResult['status'] ?? null) === 'history_identity_missing', 'A history row must include explicit itemtype and items_id fields before it can be updated or used as a baseline.');
    sync_check(count(array_filter($identityCalls, static fn (array $call): bool => in_array($call['method'], ['POST', 'PUT'], true))) === 0, 'Missing PrinterLog identity must stop writes rather than guess association from the URL.');

    $idMissingTransport = static function (string $url, string $method, array $headers = [], ?string $body = null): array {
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => 1, 'data' => [['id' => 'invalid', 'itemtype' => 'Printer', 'items_id' => 55, 'date' => '2026-12-03', 'total_pages' => 1500]]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected PrinterLog ID test request"}', 'json' => ['message' => 'unexpected PrinterLog ID test request']];
    };
    $idMissingResult = app_glpi_sync_printer_log($idMissingTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', ['total_pages' => 1564], 1500);
    sync_check(($idMissingResult['status'] ?? null) === 'history_id_missing', 'A same-day history row without a valid GLPI ID must not cause a duplicate POST.');

    // A REST read permission error must be visible and must not fall back to
    // direct SQL or attempt a create without being able to check the unique key.
    $permissionCalls = [];
    $permissionTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$permissionCalls): array {
        $permissionCalls[] = compact('url', 'method', 'headers', 'body');
        return ['status' => 403, 'body' => '{"ERROR":"ERROR_RIGHT_MISSING"}', 'json' => ['ERROR' => 'ERROR_RIGHT_MISSING']];
    };
    $permissionResult = app_glpi_sync_printer_log($permissionTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', ['total_pages' => 1564], 1500);
    sync_check(($permissionResult['status'] ?? null) === 'read_failed', 'PrinterLog access denied by the GLPI profile must produce a clear read_failed status.');
    sync_check(count(array_filter($permissionCalls, static fn (array $call): bool => in_array($call['method'], ['POST', 'PUT'], true))) === 0, 'A PrinterLog permission error must never trigger an attempted write or SQL fallback.');

    $dailyThird = app_glpi_sync_printer_log($dailyLogTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-04', ['total_pages' => 1600, 'bw_pages' => 1220, 'color_pages' => 380], 1576);
    sync_check(($dailyThird['status'] ?? null) === 'created_verified' && count($dailyLogRows) === 2, 'A later GLPI-local date must create a new history point rather than overwrite the prior day.');
    sync_check(array_column($dailyLogRows, 'date') === ['2026-12-03', '2026-12-04'] && array_column($dailyLogRows, 'total_pages') === [1576, 1600], 'The history must retain one cumulative value per day in ascending date order.');

    // Simulate a second worker inserting the unique date row between our GET
    // and POST. A unique-key conflict must be resolved by re-reading and PUT.
    $raceRows = [];
    $raceCalls = [];
    $raceTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$raceRows, &$raceCalls): array {
        $raceCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => count($raceRows), 'data' => array_values($raceRows)];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'POST' && str_ends_with($url, '/PrinterLog/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $raceRows[] = $input + ['id' => 7001];
            return ['status' => 409, 'body' => '{"message":"unique key conflict"}', 'json' => ['message' => 'unique key conflict']];
        }
        if ($method === 'PUT' && preg_match('~/PrinterLog/(\d+)$~', $url, $matches) === 1) {
            foreach ($raceRows as &$row) {
                if ((int) ($row['id'] ?? 0) === (int) $matches[1]) {
                    $row = array_merge($row, json_decode((string) $body, true)['input'] ?? []);
                }
            }
            unset($row);
            return ['status' => 200, 'body' => '[{"id":true,"message":""}]', 'json' => [['id' => true, 'message' => '']]];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected race test request"}', 'json' => ['message' => 'unexpected race test request']];
    };
    $raceResult = app_glpi_sync_printer_log($raceTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', ['total_pages' => 1564], 1500);
    sync_check(($raceResult['status'] ?? null) === 'updated_verified' && count($raceRows) === 1 && ($raceRows[0]['total_pages'] ?? null) === 1564, 'A concurrent duplicate-key conflict must re-read the single daily row and update it through REST.');
    sync_check(count(array_filter($raceCalls, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/PrinterLog/'))) === 1 && count(array_filter($raceCalls, static fn (array $call): bool => $call['method'] === 'PUT' && str_contains($call['url'], '/PrinterLog/7001'))) === 1, 'Concurrent history creation must produce one failed POST race and exactly one idempotent PUT to the winning row.');

    $resetRows = [['id' => 1100, 'itemtype' => 'Printer', 'items_id' => 55, 'date' => '2026-12-02', 'total_pages' => 2000]];
    $resetCalls = [];
    $resetTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$resetRows, &$resetCalls): array {
        $resetCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => count($resetRows), 'data' => $resetRows];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected reset test request"}', 'json' => ['message' => 'unexpected reset test request']];
    };
    $resetResult = app_glpi_sync_printer_log($resetTransport, 'https://glpi.example.test/api.php/v1', 55, ['Session-Token: session-test'], '2026-12-03', ['total_pages' => 120], 2000);
    sync_check(($resetResult['status'] ?? null) === 'counter_reset_detected' && count($resetRows) === 1, 'A lower cumulative total must be flagged as a reset and must not create a downward historical point.');
    sync_check(count(array_filter($resetCalls, static fn (array $call): bool => in_array($call['method'], ['POST', 'PUT'], true))) === 0, 'A detected counter reset must not send a made-up delta or overwrite the last accumulated reading.');

    $replacementRows = [['id' => 1200, 'itemtype' => 'Printer', 'items_id' => 55, 'date' => '2026-12-02', 'total_pages' => 2000, 'bw_pages' => 1800, 'color_pages' => 200]];
    $replacementCalls = [];
    $replacementTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$replacementRows, &$replacementCalls): array {
        $replacementCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => count($replacementRows), 'data' => array_values($replacementRows)];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'POST' && str_ends_with($url, '/PrinterLog/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $input['id'] = 1201;
            $replacementRows[] = $input;
            return ['status' => 201, 'body' => json_encode(['id' => 1201]), 'json' => ['id' => 1201]];
        }
        if ($method === 'PUT' && preg_match('~/PrinterLog/(\\d+)$~', $url, $matches) === 1) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            foreach ($replacementRows as &$row) {
                if ((int) ($row['id'] ?? 0) === (int) $matches[1]) {
                    $row = array_merge($row, $input);
                }
            }
            unset($row);
            return ['status' => 200, 'body' => '[{"id":true,"message":""}]', 'json' => [['id' => true, 'message' => '']]];
        }
        return ['status' => 404, 'body' => '{"message":"unexpected replacement PrinterLog request"}', 'json' => ['message' => 'unexpected replacement PrinterLog request']];
    };
    $replacementLog = app_glpi_sync_printer_log(
        $replacementTransport,
        'https://glpi.example.test/api.php/v1',
        55,
        ['Session-Token: session-test'],
        '2026-12-03',
        ['total_pages' => 12, 'bw_pages' => 10, 'color_pages' => 2, 'scanned' => 10, 'prints' => 2, 'copies' => 10],
        2000,
        [],
        true
    );
    sync_check(($replacementLog['status'] ?? null) === 'created_verified' && ($replacementLog['counter_reset_authorized'] ?? false) === true, 'A confirmed next-day printer replacement must authorize a lower first PrinterLog point.');
    sync_check(($replacementRows[1]['total_pages'] ?? null) === 12 && ($replacementRows[1]['bw_pages'] ?? null) === 10 && ($replacementRows[1]['color_pages'] ?? null) === 2, 'A replacement cycle must write all lower counters, including B/W and color, without making deltas.');
    sync_check(($replacementRows[0]['total_pages'] ?? null) === 2000 && ($replacementRows[0]['bw_pages'] ?? null) === 1800, 'The prior calendar-day PrinterLog row must remain unchanged when a new device starts its counter cycle.');
    sync_check(count(array_filter($replacementCalls, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['url'], '/PrinterLog/'))) === 1, 'The new printer must create one separate daily PrinterLog point, not overwrite the prior day.');
    sync_check(in_array(['input' => ['printers_id' => 55, 'property' => 'tonercyan', 'value' => '0']], $createdProperties, true), 'The cyan toner POST must use the native GLPI field and preserve 0%.');
    sync_check(in_array(['input' => ['printers_id' => 55, 'property' => 'fuserkit', 'value' => '55']], $createdProperties, true), 'The fuser POST must use GLPI native fuserkit.');
    sync_check(count($result['consumables']) === 3, 'The synchronization result must expose all processed consumables with generic terminology.');
    sync_check(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'user-token-test'), 'The User Token must never appear in the synchronization result.');
    sync_check(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'app-token-test'), 'The App-Token must never appear in the synchronization result.');
    sync_check(count(array_filter($calls, static fn (array $c): bool => $c['method'] === 'GET' && !str_starts_with($c['url'], 'https://glpi.example.test/'))) === 0, 'Sync must use only the configured GLPI REST V1 host.');
    $searchCall = array_values(array_filter($calls, static fn (array $c): bool => str_contains($c['url'], '/search/Printer/')))[0] ?? null;
    $searchQuery = [];
    if (is_array($searchCall)) {
        parse_str((string) parse_url($searchCall['url'], PHP_URL_QUERY), $searchQuery);
    }
    sync_check(($searchQuery['criteria'][0]['searchtype'] ?? null) === 'equals' && ($searchQuery['criteria'][0]['value'] ?? null) === 'SERIAL-001', 'GLPI must receive an equals search for the exact serial, followed by strict response validation.');

    // When the first nested collection read is stale, the post-write API
    // verification pass must remove historical duplicates for active properties
    // while leaving unrelated properties untouched.
    $dedupeCalls = [];
    $dedupeReadCount = 0;
    $dedupeRows = [];
    $dedupeLogRows = [];
    foreach (['Pick-up Roller' => '94', 'ADF Roller' => '99', 'ADF Rubber Pad' => '99'] as $property => $desired) {
        $baseId = count($dedupeRows) + 100;
        $dedupeRows[] = ['id' => $baseId, 'printers_id' => 55, 'property' => $property, 'value' => '80'];
        $dedupeRows[] = ['id' => $baseId + 1, 'printers_id' => 55, 'property' => $property, 'value' => $desired];
        $dedupeRows[] = ['id' => $baseId + 2, 'printers_id' => 55, 'property' => $property, 'value' => '85'];
        $dedupeRows[] = ['id' => $baseId + 3, 'printers_id' => 55, 'property' => $property, 'value' => '90'];
    }
    $dedupeRows[] = ['id' => 190, 'printers_id' => 55, 'property' => 'tonerblack', 'value' => '36'];
    $dedupeRows[] = ['id' => 191, 'printers_id' => 55, 'property' => 'tonerblack', 'value' => '40'];
    $dedupeTransport = static function (string $url, string $method, array $headers = [], ?string $body = null) use (&$dedupeCalls, &$dedupeReadCount, &$dedupeRows, &$dedupeLogRows): array {
        $dedupeCalls[] = compact('url', 'method', 'headers', 'body');
        if (str_ends_with($url, '/initSession')) {
            $json = ['session_token' => 'session-test'];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_ends_with($url, '/getFullSession')) {
            $json = ['session' => ['glpi_currenttime' => '2026-12-03 10:00:00']];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/search/Printer/')) {
            $json = ['totalcount' => 1, 'data' => ['55' => ['2' => '55', '5' => 'SERIAL-001']]];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_ends_with($url, '/Printer/55')) {
            $json = ['id' => 55, 'serial' => 'SERIAL-001', 'last_pages_counter' => 340];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/Printer/55/PrinterLog/')) {
            $json = ['totalcount' => count($dedupeLogRows), 'data' => array_values($dedupeLogRows)];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'POST' && str_ends_with($url, '/PrinterLog/')) {
            $input = json_decode((string) $body, true)['input'] ?? [];
            $input['id'] = 901;
            $dedupeLogRows[] = $input;
            $json = ['id' => 901];
            return ['status' => 201, 'body' => json_encode($json), 'json' => $json];
        }
        if (str_contains($url, '/Printer/55/Printer_CartridgeInfo/')) {
            $dedupeReadCount++;
            $json = $dedupeReadCount === 1
                ? ['totalcount' => 0, 'data' => []]
                : ['totalcount' => count($dedupeRows), 'data' => $dedupeRows];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        if ($method === 'POST' && str_ends_with($url, '/Printer_CartridgeInfo/')) {
            return ['status' => 201, 'body' => '{"id":true}', 'json' => ['id' => true]];
        }
        if ($method === 'DELETE' && preg_match('~/Printer_CartridgeInfo/(\d+)$~', $url, $matches) === 1) {
            $deleteId = (int) $matches[1];
            $dedupeRows = array_values(array_filter($dedupeRows, static fn (array $row): bool => (int) ($row['id'] ?? 0) !== $deleteId));
            return ['status' => 200, 'body' => '{"message":"deleted"}', 'json' => ['message' => 'deleted']];
        }
        if (str_ends_with($url, '/killSession')) {
            $json = ['message' => 'session killed'];
            return ['status' => 200, 'body' => json_encode($json), 'json' => $json];
        }
        return ['status' => 404, 'body' => '{"message":"Unexpected request"}', 'json' => ['message' => 'Unexpected request']];
    };
    $deduped = app_sync_glpi_printer(sync_config(), sync_snmp_result('SERIAL-001', 340, [
        ['index' => '1', 'type' => 1, 'class' => 3, 'description' => 'Pick-up Roller', 'percentage' => 94],
        ['index' => '2', 'type' => 1, 'class' => 3, 'description' => 'ADF Roller', 'percentage' => 99],
        ['index' => '3', 'type' => 1, 'class' => 3, 'description' => 'ADF Rubber Pad', 'percentage' => 99],
    ]), $dedupeTransport);
    $deleteCalls = array_values(array_filter($dedupeCalls, static fn (array $call): bool => $call['method'] === 'DELETE' && str_contains($call['url'], '/Printer_CartridgeInfo/')));
    sync_check($deduped['success'] === true, 'The API duplicate cleanup path should complete when DELETE requests succeed.');
    sync_check($deduped['duplicate_rows_removed'] === 9 && count($deleteCalls) === 9, 'The GLPI API must delete nine duplicate rows, retaining one row for each active pickup/ADF property.');
    sync_check(count(array_filter($deleteCalls, static fn (array $call): bool => str_ends_with($call['url'], '/190') || str_ends_with($call['url'], '/191'))) === 0, 'Duplicate cleanup must not delete properties that were not reported by the current SNMP reading.');
    sync_check(str_contains($deduped['summary'], 'filas duplicadas consolidadas: 9'), 'The synchronization summary must disclose how many duplicate rows were deleted via the GLPI API.');

    // An incomplete list of native cartridge records must never lead to
    // duplicate creation or updates against a potentially truncated result.
    $calls = [];
    $truncatedChildren = ['totalcount' => 100, 'data' => [
        ['id' => 21, 'printers_id' => 55, 'property' => 'tonerblack', 'value' => '60'],
    ]];
    $truncatedTransport = sync_transport($calls, ['child_json' => $truncatedChildren]);
    $truncated = app_sync_glpi_printer(sync_config(), sync_snmp_result('SERIAL-001', 340, [
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'percentage' => 42],
        ['index' => '2', 'type' => 21, 'class' => 3, 'description' => 'Cyan toner', 'percentage' => 25],
        ['index' => '3', 'type' => 15, 'class' => 3, 'description' => 'Fuser kit', 'percentage' => 80],
    ]), $truncatedTransport);
    sync_check($truncated['success'] === false && str_contains($truncated['summary'], 'errores de telemetría: 1'), 'A truncated cartridge result must produce a partial/failure result.');
    sync_check(count(array_filter($calls, static fn (array $c): bool => str_contains($c['url'], '/Printer_CartridgeInfo/') && in_array($c['method'], ['PUT', 'POST'], true))) === 0, 'A truncated cartridge result must never update or create toner rows.');

    // No serial match: there must be no PUT/POST and no printer creation.
    $calls = [];
    $noMatchTransport = sync_transport($calls, ['search_rows' => []]);
    $noMatch = app_sync_glpi_printer(sync_config(), sync_snmp_result(), $noMatchTransport);
    sync_check($noMatch['success'] === false && $noMatch['glpi_printer_id'] === null, 'A missing exact serial must fail without a GLPI item ID.');
    sync_check(count(array_filter($calls, static fn (array $c): bool => in_array($c['method'], ['PUT', 'POST'], true))) === 0, 'No match must never issue write requests.');

    $calls = [];
    $prefixOnlyTransport = sync_transport($calls, ['search_rows' => [
        '55' => ['2' => '55', '5' => 'SERIAL-001-EXTRA'],
    ]]);
    $prefixOnly = app_sync_glpi_printer(sync_config(), sync_snmp_result(), $prefixOnlyTransport);
    sync_check($prefixOnly['success'] === false && $prefixOnly['glpi_printer_id'] === null, 'A longer serial containing the requested serial must not be accepted as an exact match.');
    sync_check(count(array_filter($calls, static fn (array $c): bool => in_array($c['method'], ['PUT', 'POST'], true))) === 0, 'A partial/prefix serial match must never issue writes.');

    // Duplicate exact serials are ambiguous and must be rejected.
    $calls = [];
    $duplicateRows = [
        '55' => ['2' => '55', '5' => 'SERIAL-001'],
        '56' => ['2' => '56', '5' => 'SERIAL-001'],
    ];
    $duplicateTransport = sync_transport($calls, ['search_rows' => $duplicateRows]);
    $duplicate = app_sync_glpi_printer(sync_config(), sync_snmp_result(), $duplicateTransport);
    sync_check($duplicate['success'] === false && str_contains($duplicate['title'], 'duplicado'), 'Duplicate exact serials must be rejected.');
    sync_check(count(array_filter($calls, static fn (array $c): bool => in_array($c['method'], ['PUT', 'POST'], true))) === 0, 'Duplicate exact serials must never issue write requests.');

    // Re-read and verify the item serial: a mismatch after search must stop writes.
    $calls = [];
    $mismatchTransport = sync_transport($calls, ['detail_serial' => 'SERIAL-OTHER']);
    $mismatch = app_sync_glpi_printer(sync_config(), sync_snmp_result(), $mismatchTransport);
    sync_check($mismatch['success'] === false && str_contains($mismatch['title'], 'no coincide'), 'The individual Printer record serial must be re-verified.');
    sync_check(count(array_filter($calls, static fn (array $c): bool => in_array($c['method'], ['PUT', 'POST'], true))) === 0, 'A detail serial mismatch must never issue writes.');

    // A counter lower than GLPI is never sent. Unknown toner is never mapped to 0%.
    $calls = [];
    $lowerTransport = sync_transport($calls, ['glpi_counter' => 500]);
    $lower = app_sync_glpi_printer(sync_config(), sync_snmp_result('SERIAL-001', 340, [
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'percentage' => null],
    ]), $lowerTransport);
    sync_check($lower['counter']['status'] === 'lower_than_glpi', 'A lower SNMP counter should preserve the value in GLPI.');
    sync_check($lower['consumables'] === [], 'A toner with unknown percentage must be skipped, never converted to 0%.');
    sync_check(count(array_filter($calls, static fn (array $c): bool => in_array($c['method'], ['PUT', 'POST'], true))) === 0, 'A lower counter plus unknown toner must issue no writes.');

    // An actual 0% reading is not confused with null/unknown.
    $calls = [];
    $zeroTransport = sync_transport($calls, ['glpi_counter' => 340]);
    $zero = app_sync_glpi_printer(sync_config(), sync_snmp_result('SERIAL-001', 340, [
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'percentage' => 0],
    ]), $zeroTransport);
    sync_check($zero['success'] === true, 'An unchanged page count and a valid 0% toner should be a successful sync.');
    $zeroPayloadSent = false;
    foreach ($calls as $call) {
        if ($call['method'] === 'PUT' && str_contains($call['url'], '/Printer_CartridgeInfo/21')) {
            $payload = json_decode((string) $call['body'], true);
            $zeroPayloadSent = ($payload['input']['value'] ?? null) === '0';
        }
    }
    sync_check($zeroPayloadSent, 'A valid 0% toner must be sent as the exact value 0, not treated as unknown.');

    // A 2xx Printer PUT is not sufficient when the later GET returns a stale counter.
    $counterReadbackCalls = [];
    $counterReadbackFailure = app_sync_glpi_printer(sync_config(), sync_snmp_result('SERIAL-001', 341, []), sync_transport($counterReadbackCalls, ['counter_readback_mismatch' => true]));
    sync_check(($counterReadbackFailure['counter']['status'] ?? '') === 'verification_failed' && $counterReadbackFailure['success'] === false, 'V1 must fail closed when a successful counter PUT is not confirmed by the subsequent GET.');
    sync_check(count(array_filter($counterReadbackCalls, static fn (array $call): bool => str_ends_with($call['url'], '/Printer/55') && $call['method'] === 'GET')) >= 2, 'Counter verification must re-read the individual printer after the initial identity check.');
    sync_check(count(array_filter($counterReadbackCalls, static fn (array $call): bool => str_contains($call['url'], '/PrinterLog/') && $call['method'] === 'POST')) === 0, 'A counter identity/value read-back failure must stop subsequent PrinterLog writes.');

    // A 2xx consumable PUT that is not reflected in the final GET is not success.
    $consumableReadbackCalls = [];
    $consumableReadbackFailure = app_sync_glpi_printer(sync_config(), sync_snmp_result('SERIAL-001', 340, [
        ['index' => '1', 'type' => 3, 'class' => 3, 'description' => 'Black toner', 'colorant' => 'Black', 'percentage' => 42],
    ]), sync_transport($consumableReadbackCalls, ['child_readback_mismatch' => true]));
    sync_check($consumableReadbackFailure['success'] === false && ($consumableReadbackFailure['consumables'][0]['status'] ?? '') === 'verification_failed', 'V1 must fail a consumable update when the final GET does not return the exact SNMP percentage.');
    sync_check(str_contains((string) ($consumableReadbackFailure['consumables'][0]['reason'] ?? ''), 'SNMP reportó 42%'), 'The consumable read-back failure must retain the actual expected/returned values for diagnosis.');

    // Missing SNMP serial must stop before any GLPI request.
    $calls = [];
    $missingSerial = sync_snmp_result('', 340, []);
    $missing = app_sync_glpi_printer(sync_config(), $missingSerial, sync_transport($calls));
    sync_check($missing['success'] === false && $calls === [], 'A missing SNMP serial must stop before connecting to GLPI.');

    echo 'GLPI printer sync tests passed (' . $assertions . " assertions).\n";
} finally {
    if ($createdTestKey && is_file($keyPath)) {
        unlink($keyPath);
    }
}
