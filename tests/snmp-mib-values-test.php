<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/integrations.php';

$checks = [
    'supply level -1' => [app_snmp_supply_level_status(-1), 'Otro: el equipo no proporciona una cantidad comparable.'],
    'supply level -2' => [app_snmp_supply_level_status(-2), 'Desconocido: el equipo no conoce el nivel exacto.'],
    'supply level -3' => [app_snmp_supply_level_status(-3), 'Hay consumible, pero el equipo no informa una cantidad exacta.'],
    'supply level missing' => [app_snmp_supply_level_status(null), 'El firmware no publicó una instancia para este nivel.'],
    'quantifiable supply percentage' => [app_snmp_supply_percentage(25, 100), 25],
    'supply percentage capped at 100' => [app_snmp_supply_percentage(120, 100), 100],
    'unknown supply level has no percentage' => [app_snmp_supply_percentage(-2, 100), null],
    'unknown max capacity has no percentage' => [app_snmp_supply_percentage(25, -2), null],
    'supply unit unknown' => [app_snmp_supply_unit_label(2), 'unidad desconocida'],
    'supply unit percent' => [app_snmp_supply_unit_label(19), 'porcentaje'],
    'supply unit sheets' => [app_snmp_supply_unit_label(8), 'hojas'],
    'supply unit impressions' => [app_snmp_supply_unit_label(7), 'impresiones'],
    'percent supply level' => [app_snmp_supply_percentage(99, 100, 19), 99],
    'Canon 1643P exact SNMP percentage is preserved' => [app_snmp_supply_percentage(96, 100, 19), 96],
    'percentage unit is identified as directly reported' => [app_snmp_supply_percentage_method(19, 100, 99), 'reported'],
    'non-percent units use capacity calculation' => [app_snmp_supply_percentage_method(8, 100, 50), 'calculated'],
    'percentage without unit or capacity is not assigned a source' => [app_snmp_supply_percentage_method(8, null, 25), null],
    'unknown negative level never gets a percentage source even with capacity' => [app_snmp_supply_percentage_method(2, 10, -2), null],
    'unknown negative level never claims a directly reported percentage' => [app_snmp_supply_percentage_method(19, 100, -2), null],
    'missing level never gets a percentage source' => [app_snmp_supply_percentage_method(19, 100, null), null],
    'Canon imageFORCE 1643 note is model-specific' => [app_snmp_supply_manufacturer_note('Canon imageFORCE 1643 /P') !== null, true],
    'other Canon models do not receive the 1643-specific note' => [app_snmp_supply_manufacturer_note('Canon imageFORCE 520 /P'), null],
    'percent supply level without maximum capacity' => [app_snmp_supply_percentage(99, null, 19), 99],
    'percent supply level is capped' => [app_snmp_supply_percentage(140, null, 19), 100],
    'counter unit sheets' => [app_snmp_counter_unit_label(8), 'hojas'],
    'counter unit impressions' => [app_snmp_counter_unit_label(7), 'impresiones'],
    'supply class consumed' => [app_snmp_supply_class_label(3), 'Consumible que se agota'],
    'negative integer parsing' => [app_snmp_integer('-2'), -2],
];

$descriptionBase = '.1.3.6.1.2.1.43.11.1.1.6';
$indexedNumeric = app_snmp_walk_indexed([
    '.1.3.6.1.2.1.43.11.1.1.6.1.1' => 'Canon Toner T06 Black',
], $descriptionBase);
$checks['numeric full OID index extraction'] = [$indexedNumeric['1.1'] ?? null, 'Canon Toner T06 Black'];

$indexedTextual = app_snmp_walk_indexed([
    'iso.3.6.1.2.1.43.11.1.1.6.1.1' => 'Canon Toner T06 Black',
], $descriptionBase);
$checks['textual iso OID normalization'] = [$indexedTextual['1.1'] ?? null, 'Canon Toner T06 Black'];

$indexedSuffix = app_snmp_walk_indexed([
    '1.1' => 'Canon Toner T03 Black',
    '1.2' => 'Transfer Roller Unit',
    '1.3' => 'Tray 1 PaperFeeding Roller Unit',
], $descriptionBase);
$checks['walk suffix key extraction'] = [$indexedSuffix['1.2'] ?? null, 'Transfer Roller Unit'];
$colorantRows = app_snmp_walk_indexed([
    '1.3' => 'Cyan',
    '1.4' => 'Magenta',
], '.1.3.6.1.2.1.43.12.1.1.4');
$checks['supply joins Printer-MIB colorant using hrDeviceIndex and colorantIndex'] = [
    app_snmp_supply_colorant_name('1.12', 3, $colorantRows),
    'Cyan',
];
$checks['zero colorant index means uncolored supply'] = [
    app_snmp_supply_colorant_name('1.12', 0, $colorantRows),
    null,
];
$checks['missing colorant table falls back to description'] = [
    app_glpi_supply_color(null, 'Cartucho de tóner amarillo'),
    'yellow',
];
$checks['light cyan colorant maps to GLPI supported canonical name'] = [
    app_glpi_supply_color('Light Cyan', ''),
    'cyanlight',
];
$checks['light magenta colorant maps to GLPI supported canonical name'] = [
    app_glpi_supply_color('Light Magenta', ''),
    'magentalight',
];
$checks['reject unrelated full OID as table index'] = [isset(app_snmp_walk_indexed([
    'iso.3.6.1.2.1.43.11.1.1.9.1.1' => '99',
], $descriptionBase)['iso.3.6.1.2.1.43.11.1.1.9.1.1']), false];

// Reproduce the Canon values from the attached diagnostics. PHP walk() now
// returns suffix keys (1.1), so every Printer-MIB column joins the same row.
$classRows = app_snmp_walk_indexed(['1.1' => '3'], '.1.3.6.1.2.1.43.11.1.1.4');
$typeRows = app_snmp_walk_indexed(['1.1' => '3'], '.1.3.6.1.2.1.43.11.1.1.5');
$descriptionRows = app_snmp_walk_indexed(['1.1' => 'Canon Toner T03 Black'], '.1.3.6.1.2.1.43.11.1.1.6');
$unitRows = app_snmp_walk_indexed(['1.1' => '19'], '.1.3.6.1.2.1.43.11.1.1.7');
$maxRows = app_snmp_walk_indexed(['1.1' => '100'], '.1.3.6.1.2.1.43.11.1.1.8');
$levelRows = app_snmp_walk_indexed(['1.1' => '99'], '.1.3.6.1.2.1.43.11.1.1.9');
$checks['Canon supplies columns join by real row index'] = [
    [
        $descriptionRows['1.1'] ?? null,
        app_snmp_integer($unitRows['1.1'] ?? null),
        app_snmp_integer($maxRows['1.1'] ?? null),
        app_snmp_integer($levelRows['1.1'] ?? null),
        app_snmp_supply_percentage(app_snmp_integer($levelRows['1.1'] ?? null), app_snmp_integer($maxRows['1.1'] ?? null), app_snmp_integer($unitRows['1.1'] ?? null)),
    ],
    ['Canon Toner T03 Black', 19, 100, 99, 99],
];

$failed = 0;
foreach ($checks as $name => [$actual, $expected]) {
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$name}; expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        $failed++;
    } else {
        echo "PASS: {$name}\n";
    }
}

exit($failed === 0 ? 0 : 1);
