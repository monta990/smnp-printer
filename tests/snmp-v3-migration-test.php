<?php
declare(strict_types=1);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP: PDO_SQLite is not available in this runtime; migration SQL is checked separately.\n";
    exit(0);
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec(<<<'SQL'
    CREATE TABLE snmp_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        version TEXT NOT NULL,
        port INTEGER NOT NULL,
        timeout INTEGER NOT NULL,
        retries INTEGER NOT NULL,
        community_enc TEXT NULL,
        security_name TEXT NULL,
        security_level TEXT NULL,
        auth_protocol TEXT NULL,
        auth_passphrase_enc TEXT NULL,
        privacy_protocol TEXT NULL,
        privacy_passphrase_enc TEXT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )
SQL);
$db->exec("INSERT INTO snmp_profiles (name, version, port, timeout, retries, security_name, security_level, auth_protocol, auth_passphrase_enc, privacy_protocol, privacy_passphrase_enc, created_at, updated_at) VALUES ('Existing v3', '3', 161, 3, 1, 'printerUser', 'authPriv', 'SHA', 'cipher-auth', 'AES', 'cipher-priv', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");

$migration = require dirname(__DIR__) . '/database/migrations/005_snmp_v3_context.php';
($migration['up'])($db);
($migration['up'])($db); // idempotent if called after a partial/manual deployment

$columns = array_column($db->query('PRAGMA table_info(snmp_profiles)')->fetchAll(PDO::FETCH_ASSOC), 'name');
foreach (['context_name', 'context_engine_id'] as $column) {
    if (!in_array($column, $columns, true)) {
        fwrite(STDERR, "FAIL: missing column {$column}\n");
        exit(1);
    }
}

$row = $db->query("SELECT name, security_name, auth_passphrase_enc, privacy_passphrase_enc, context_name, context_engine_id FROM snmp_profiles WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
if (!is_array($row)
    || $row['name'] !== 'Existing v3'
    || $row['security_name'] !== 'printerUser'
    || $row['auth_passphrase_enc'] !== 'cipher-auth'
    || $row['privacy_passphrase_enc'] !== 'cipher-priv'
    || $row['context_name'] !== null
    || $row['context_engine_id'] !== null) {
    fwrite(STDERR, "FAIL: existing SNMPv3 profile data was changed by migration\n");
    exit(1);
}

echo "PASS: migration adds both SNMPv3 context columns\n";
echo "PASS: migration is safe to rerun\n";
echo "PASS: existing SNMPv3 user and encrypted credentials are preserved\n";
