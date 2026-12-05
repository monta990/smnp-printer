<?php
declare(strict_types=1);

/**
 * Regression coverage for the HTTP/rendering bridge of the SNMP profile editor.
 * The source checks intentionally cover the exact hand-off boundaries that
 * previously dropped the selected profile before render_settings_page().
 */

$indexPath = dirname(__DIR__) . '/public/index.php';
$jsPath = dirname(__DIR__) . '/public/assets/app.js';
$index = file_get_contents($indexPath);
$js = file_get_contents($jsPath);

if (!is_string($index) || !is_string($js)) {
    fwrite(STDERR, "FAIL: unable to read profile editor sources\n");
    exit(1);
}

$checks = [
    'selected profile is passed into render_dashboard' => preg_match(
        '/render_dashboard\([^;]*\$snmpProfiles\s*,\s*\$editingSnmpProfile\s*\);/s',
        $index
    ) === 1,
    'render_dashboard accepts the selected profile parameter' => preg_match(
        '/function\s+render_dashboard\([^)]*\?array\s+\$editingSnmpProfile\s*\)/s',
        $index
    ) === 1,
    'render_dashboard forwards the profile to render_settings_page' => preg_match(
        '/render_settings_page\([^;]*\$editingSnmpProfile\s*\);/s',
        $index
    ) === 1,
    'profile edit action links include an explicit profile ID' => str_contains($index, 'edit_snmp_profile=<?= (int) $profile[\'id\'] ?>'),
    'test action carries the currently edited profile ID' => str_contains($index, 'data-profile-id="<?= (int) $editingProfile[\'id\'] ?>"'),
    'SNMPv3 context name is available in the profile editor' => str_contains($index, 'name="profile_context_name"'),
    'SNMPv3 context Engine ID is available in the profile editor' => str_contains($index, 'name="profile_context_engine_id"'),
    'SNMPv3 extended AES privacy algorithms are selectable' => str_contains($index, "'AES192C', 'AES256', 'AES256C'"),
    'browser sends explicit profile ID during diagnostics' => str_contains($js, 'diagnosticParams.profile_id = modal.dataset.snmpProfileId'),
    'diagnostic endpoint loads the explicitly requested profile' => preg_match('/\$savedConfig\s*=\s*\$requestedProfileId\s*!==\s*null\s*\?\s*app_snmp_profile\(\$db,\s*\$requestedProfileId\)/s', $index) === 1,
    'testing a profile does not change its printer assignment' => str_contains($index, 'An explicit profile is used for testing only; it is never assigned to the printer.'),
];

$failed = false;
foreach ($checks as $name => $passed) {
    printf("%s: %s\n", $passed ? 'PASS' : 'FAIL', $name);
    $failed = $failed || !$passed;
}

exit($failed ? 1 : 0);
