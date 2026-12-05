<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '002',
    'name' => 'Perfiles SNMP v1, v2c y v3',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS snmp_profiles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL COLLATE NOCASE UNIQUE,
                version TEXT NOT NULL CHECK (version IN ('1', '2c', '3')),
                port INTEGER NOT NULL DEFAULT 161 CHECK (port BETWEEN 1 AND 65535),
                timeout INTEGER NOT NULL DEFAULT 2 CHECK (timeout BETWEEN 1 AND 30),
                retries INTEGER NOT NULL DEFAULT 1 CHECK (retries BETWEEN 0 AND 5),
                community_enc TEXT NULL,
                security_name TEXT NULL,
                security_level TEXT NULL CHECK (security_level IS NULL OR security_level IN ('noAuthNoPriv', 'authNoPriv', 'authPriv')),
                auth_protocol TEXT NULL,
                auth_passphrase_enc TEXT NULL,
                privacy_protocol TEXT NULL,
                privacy_passphrase_enc TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )
        SQL);

        $printerColumns = array_column(
            $db->query('PRAGMA table_info(printers)')->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );
        if (!in_array('snmp_profile_id', $printerColumns, true)) {
            $db->exec('ALTER TABLE printers ADD COLUMN snmp_profile_id INTEGER NULL REFERENCES snmp_profiles(id) ON DELETE SET NULL');
        }
        $db->exec('CREATE INDEX IF NOT EXISTS idx_printers_snmp_profile ON printers(snmp_profile_id)');

        // Preserve the former global SNMP configuration. Ciphertext is copied verbatim;
        // the migration never decrypts or changes the existing encryption format.
        $legacySettings = [];
        $legacyQuery = $db->prepare('SELECT setting_value FROM app_settings WHERE setting_key = :key');
        foreach (['snmp_version', 'snmp_port', 'snmp_timeout', 'snmp_retries', 'snmp_community_enc'] as $legacyKey) {
            $legacyQuery->execute([':key' => $legacyKey]);
            $legacyValue = $legacyQuery->fetchColumn();
            $legacySettings[$legacyKey] = $legacyValue === false ? '' : (string) $legacyValue;
        }

        $hasLegacyConfig = $legacySettings['snmp_version'] !== ''
            || $legacySettings['snmp_community_enc'] !== '';
        $profileCount = (int) $db->query('SELECT COUNT(*) FROM snmp_profiles')->fetchColumn();
        if ($hasLegacyConfig && $profileCount === 0) {
            $now = gmdate('Y-m-d H:i:s');
            $insert = $db->prepare(<<<'SQL'
                INSERT INTO snmp_profiles (name, version, port, timeout, retries, community_enc, created_at, updated_at)
                VALUES ('Perfil SNMP migrado', :version, :port, :timeout, :retries, :community, :created_at, :updated_at)
            SQL);
            $insert->execute([
                ':version' => in_array($legacySettings['snmp_version'], ['1', '2c'], true) ? $legacySettings['snmp_version'] : '2c',
                ':port' => max(1, min(65535, (int) ($legacySettings['snmp_port'] ?: 161))),
                ':timeout' => max(1, min(30, (int) ($legacySettings['snmp_timeout'] ?: 2))),
                ':retries' => max(0, min(5, (int) ($legacySettings['snmp_retries'] ?: 1))),
                ':community' => $legacySettings['snmp_community_enc'] !== '' ? $legacySettings['snmp_community_enc'] : null,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $profileId = (int) $db->lastInsertId();
            $assign = $db->prepare('UPDATE printers SET snmp_profile_id = :profile_id WHERE snmp_profile_id IS NULL');
            $assign->execute([':profile_id' => $profileId]);
        }
    },
];
