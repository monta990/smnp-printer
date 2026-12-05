<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/integrations.php';

final class FakeSnmpV3Session
{
    /** @var list<mixed>|null */
    public ?array $arguments = null;
    public bool $result = true;
    public string $error = '';
    public int $errorCode = 0;

    public function setSecurity(
        string $securityLevel,
        string $authProtocol = '',
        string $authPassphrase = '',
        string $privacyProtocol = '',
        string $privacyPassphrase = '',
        string $contextName = '',
        string $contextEngineId = ''
    ): bool {
        $this->arguments = func_get_args();
        return $this->result;
    }

    public function getError(): string
    {
        return $this->error;
    }

    public function getErrno(): int
    {
        return $this->errorCode;
    }
}

$cases = [
    'noAuthNoPriv leaves authentication and privacy empty' => [
        ['security_name' => 'printerUser', 'security_level' => 'noAuthNoPriv', 'context_name' => 'public-context'],
        '',
        '',
        ['noAuthNoPriv', '', '', '', '', 'public-context', ''],
    ],
    'authNoPriv supports SHA256' => [
        ['security_name' => 'printerUser', 'security_level' => 'authNoPriv', 'auth_protocol' => 'SHA256'],
        'auth-pass-123',
        '',
        ['authNoPriv', 'SHA256', 'auth-pass-123', '', '', '', ''],
    ],
    'authPriv supports SHA512 and AES256C with context Engine ID' => [
        [
            'security_name' => 'printerUser',
            'security_level' => 'authPriv',
            'auth_protocol' => 'SHA512',
            'privacy_protocol' => 'AES256C',
            'context_name' => 'printer-context',
            'context_engine_id' => '80001f88801234567890',
        ],
        'auth-pass-123',
        'priv-pass-123',
        ['authPriv', 'SHA512', 'auth-pass-123', 'AES256C', 'priv-pass-123', 'printer-context', '80001F88801234567890'],
    ],
    'context Engine ID accepts a 0x prefix and normalizes hexadecimal case' => [
        ['security_name' => 'printerUser', 'security_level' => 'noAuthNoPriv', 'context_engine_id' => '0x80001f88'],
        '',
        '',
        ['noAuthNoPriv', '', '', '', '', '', '80001F88'],
    ],
];

foreach ($cases as $label => [$config, $auth, $privacy, $expected]) {
    $options = app_snmp_v3_security_options($config, $auth, $privacy);
    $session = new FakeSnmpV3Session();
    app_snmp_v3_apply_security($session, $options);
    if ($session->arguments !== $expected) {
        fwrite(STDERR, "FAIL: {$label}\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($session->arguments, true) . "\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

foreach (['MD5', 'SHA', 'SHA256', 'SHA512'] as $protocol) {
    app_snmp_v3_security_options(
        ['security_name' => 'printerUser', 'security_level' => 'authNoPriv', 'auth_protocol' => $protocol],
        'auth-pass-123',
        ''
    );
    echo "PASS: authentication protocol {$protocol} is accepted\n";
}
foreach (['DES', 'AES', 'AES128', 'AES192', 'AES192C', 'AES256', 'AES256C'] as $protocol) {
    app_snmp_v3_security_options(
        ['security_name' => 'printerUser', 'security_level' => 'authPriv', 'auth_protocol' => 'SHA', 'privacy_protocol' => $protocol],
        'auth-pass-123',
        'priv-pass-123'
    );
    echo "PASS: privacy protocol {$protocol} is accepted by profile validation\n";
}

$invalid = [
    'invalid security level' => [ ['security_name' => 'printerUser', 'security_level' => 'auth'], '', '' ],
    'missing authentication phrase' => [ ['security_name' => 'printerUser', 'security_level' => 'authNoPriv', 'auth_protocol' => 'SHA'], '', '' ],
    'missing privacy phrase' => [ ['security_name' => 'printerUser', 'security_level' => 'authPriv', 'auth_protocol' => 'SHA', 'privacy_protocol' => 'AES'], 'auth-pass-123', '' ],
    'unsupported auth protocol' => [ ['security_name' => 'printerUser', 'security_level' => 'authNoPriv', 'auth_protocol' => 'SHA3'], 'auth-pass-123', '' ],
    'unsupported privacy protocol' => [ ['security_name' => 'printerUser', 'security_level' => 'authPriv', 'auth_protocol' => 'SHA', 'privacy_protocol' => 'RC4'], 'auth-pass-123', 'priv-pass-123' ],
    'invalid context Engine ID' => [ ['security_name' => 'printerUser', 'security_level' => 'noAuthNoPriv', 'context_engine_id' => 'invalid-engine-id'], '', '' ],
    'missing security name' => [ ['security_level' => 'noAuthNoPriv'], '', '' ],
    'security name longer than 32 bytes' => [ ['security_name' => str_repeat('u', 33), 'security_level' => 'noAuthNoPriv'], '', '' ],
];
foreach ($invalid as $label => [$config, $auth, $privacy]) {
    try {
        app_snmp_v3_security_options($config, $auth, $privacy);
        fwrite(STDERR, "FAIL: {$label} was accepted\n");
        exit(1);
    } catch (InvalidArgumentException) {
        echo "PASS: {$label} is rejected\n";
    }
}

$session = new FakeSnmpV3Session();
$session->result = false;
$session->error = 'Unsupported privacy protocol';
$session->errorCode = 7;
try {
    app_snmp_v3_apply_security($session, app_snmp_v3_security_options(
        ['security_name' => 'printerUser', 'security_level' => 'authPriv', 'auth_protocol' => 'SHA', 'privacy_protocol' => 'AES'],
        'auth-pass-123',
        'priv-pass-123'
    ));
    fwrite(STDERR, "FAIL: failed setSecurity() result was accepted\n");
    exit(1);
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Unsupported privacy protocol')) {
        fwrite(STDERR, "FAIL: setSecurity() error detail was lost\n");
        exit(1);
    }
    echo "PASS: setSecurity() failures preserve Net-SNMP error details\n";
}

echo "PASS: SNMPv3 security helper supports the seven-argument PHP setSecurity contract\n";
