<?php
declare(strict_types=1);

/**
 * Integration settings and read-only connectivity diagnostics.
 * All credentials are encrypted at rest; no GLPI asset is modified by diagnostics.
 */

function app_setting_get(PDO $db, string $key, string $default = ''): string
{
    $statement = $db->prepare('SELECT setting_value FROM app_settings WHERE setting_key = :key');
    $statement->execute([':key' => $key]);
    $value = $statement->fetchColumn();
    return $value === false ? $default : (string) $value;
}

function app_setting_set(PDO $db, string $key, string $value): void
{
    $statement = $db->prepare(<<<'SQL'
        INSERT INTO app_settings (setting_key, setting_value, updated_at)
        VALUES (:key, :value, :updated_at)
        ON CONFLICT(setting_key) DO UPDATE SET
            setting_value = excluded.setting_value,
            updated_at = excluded.updated_at
    SQL);
    $statement->execute([
        ':key' => $key,
        ':value' => $value,
        ':updated_at' => gmdate('Y-m-d H:i:s'),
    ]);
}

function app_setting_delete(PDO $db, string $key): void
{
    $statement = $db->prepare('DELETE FROM app_settings WHERE setting_key = :key');
    $statement->execute([':key' => $key]);
}

function app_secret_key(bool $createIfMissing = true): string
{
    $storage = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    $path = $storage . DIRECTORY_SEPARATOR . '.application-key';

    if (is_file($path)) {
        $key = file_get_contents($path);
        if (!is_string($key) || strlen($key) !== 32) {
            throw new RuntimeException('La clave de cifrado local no es válida. Restaura la clave de storage/.application-key desde una copia segura.');
        }
        return $key;
    }

    if (!$createIfMissing) {
        throw new RuntimeException('Falta storage/.application-key. Restaura la clave desde una copia segura para recuperar las credenciales cifradas.');
    }

    $candidate = random_bytes(32);
    set_error_handler(static function (): bool {
        return true;
    });
    try {
        $handle = fopen($path, 'x+b');
    } finally {
        restore_error_handler();
    }
    if ($handle === false) {
        // Another request may have created it between the first check and fopen().
        if (is_file($path)) {
            $key = file_get_contents($path);
            if (is_string($key) && strlen($key) === 32) {
                return $key;
            }
        }
        throw new RuntimeException('No fue posible crear la clave de cifrado. Revisa los permisos de storage en IIS.');
    }

    try {
        if (fwrite($handle, $candidate) !== 32) {
            throw new RuntimeException('No fue posible guardar la clave de cifrado local.');
        }
        fflush($handle);
    } finally {
        fclose($handle);
    }

    if (DIRECTORY_SEPARATOR !== '\\' && !chmod($path, 0600)) {
        unlink($path);
        throw new RuntimeException('No fue posible restringir los permisos de la clave de cifrado.');
    }
    return $candidate;
}

function app_encrypt_secret(string $plaintext): string
{
    if ($plaintext === '') {
        return '';
    }

    $key = app_secret_key();
    if (function_exists('sodium_crypto_secretbox')) {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $key);
        return 'sodium:v1:' . base64_encode($nonce . $ciphertext);
    }

    if (function_exists('openssl_encrypt')) {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, APP_ENCRYPTION_CONTEXT, 16);
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('No fue posible cifrar una credencial. Verifica OpenSSL.');
        }
        return 'openssl:v1:' . base64_encode($nonce . $tag . $ciphertext);
    }

    throw new RuntimeException('Se necesita la extensión Sodium u OpenSSL para guardar credenciales de forma cifrada.');
}

function app_decrypt_secret(string $encrypted): string
{
    if ($encrypted === '') {
        return '';
    }

    $key = app_secret_key(false);
    $separator = strpos($encrypted, ':');
    if ($separator === false) {
        throw new RuntimeException('Formato de credencial cifrada no reconocido.');
    }
    $algorithm = substr($encrypted, 0, $separator);
    $payload = substr($encrypted, $separator + 1);
    if (!str_starts_with($payload, 'v1:')) {
        throw new RuntimeException('Versión de credencial cifrada no compatible.');
    }
    $encoded = substr($payload, 3);
    $raw = base64_decode($encoded, true);
    if (!is_string($raw)) {
        throw new RuntimeException('No fue posible leer una credencial cifrada.');
    }

    if ($algorithm === 'sodium' && function_exists('sodium_crypto_secretbox_open')) {
        $nonceLength = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (strlen($raw) <= $nonceLength) {
            throw new RuntimeException('Credencial cifrada incompleta.');
        }
        $plaintext = sodium_crypto_secretbox_open(substr($raw, $nonceLength), substr($raw, 0, $nonceLength), $key);
        if (!is_string($plaintext)) {
            throw new RuntimeException('No se pudo descifrar una credencial. La clave local puede haber cambiado.');
        }
        return $plaintext;
    }

    if ($algorithm === 'openssl' && function_exists('openssl_decrypt')) {
        if (strlen($raw) < 28) {
            throw new RuntimeException('Credencial cifrada incompleta.');
        }
        $ciphertext = substr($raw, 28);
        $nonce = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, APP_ENCRYPTION_CONTEXT);
        if (!is_string($plaintext)) {
            // Existing installations may still contain values encrypted with the former product-name AAD.
            // This legacy context is decrypt-only so the brand change never invalidates stored credentials.
            $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, APP_ENCRYPTION_CONTEXT_LEGACY);
        }
        if (!is_string($plaintext)) {
            throw new RuntimeException('No se pudo descifrar una credencial. La clave local puede haber cambiado.');
        }
        return $plaintext;
    }

    throw new RuntimeException('La extensión necesaria para descifrar las credenciales no está habilitada.');
}

function app_snmp_profiles(PDO $db): array
{
    $profileColumns = array_column($db->query('PRAGMA table_info(snmp_profiles)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $ticketCategoryField = in_array('itilcategories_id', $profileColumns, true)
        ? 'itilcategories_id'
        : '0 AS itilcategories_id';
    $rows = $db->query(
        'SELECT id, name, version, port, timeout, retries, '
        . 'community_enc, security_name, security_level, auth_protocol, '
        . 'auth_passphrase_enc, privacy_protocol, privacy_passphrase_enc, '
        . 'context_name, context_engine_id, ' . $ticketCategoryField
        . ' FROM snmp_profiles ORDER BY name COLLATE NOCASE'
    )->fetchAll();

    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['port'] = (int) $row['port'];
        $row['timeout'] = (int) $row['timeout'];
        $row['retries'] = (int) $row['retries'];
        $row['itilcategories_id'] = max(0, (int) ($row['itilcategories_id'] ?? 0));
        $row['community_configured'] = (string) ($row['community_enc'] ?? '') !== '';
        $row['auth_passphrase_configured'] = (string) ($row['auth_passphrase_enc'] ?? '') !== '';
        $row['privacy_passphrase_configured'] = (string) ($row['privacy_passphrase_enc'] ?? '') !== '';
        unset($row['community_enc'], $row['auth_passphrase_enc'], $row['privacy_passphrase_enc']);
    }
    unset($row);
    return $rows;
}

function app_snmp_profile(PDO $db, int $profileId): ?array
{
    $statement = $db->prepare('SELECT * FROM snmp_profiles WHERE id = :id');
    $statement->execute([':id' => $profileId]);
    $profile = $statement->fetch();
    return is_array($profile) ? $profile : null;
}

/**
 * Return the ITIL category configured by the SNMP profile assigned to a local printer.
 * Older in-memory/test schemas without migration 015 safely resolve to no category.
 */
function app_glpi_profile_ticket_category(PDO $db, int $localPrinterId): int
{
    if ($localPrinterId < 1) {
        return 0;
    }

    $printerColumns = array_column($db->query('PRAGMA table_info(printers)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $profileColumns = array_column($db->query('PRAGMA table_info(snmp_profiles)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('snmp_profile_id', $printerColumns, true)
        || !in_array('itilcategories_id', $profileColumns, true)) {
        return 0;
    }

    $statement = $db->prepare(<<<'SQL'
        SELECT COALESCE(profile.itilcategories_id, 0)
        FROM printers AS printer
        LEFT JOIN snmp_profiles AS profile ON profile.id = printer.snmp_profile_id
        WHERE printer.id = :printer_id
        LIMIT 1
    SQL);
    $statement->execute([':printer_id' => $localPrinterId]);
    $categoryId = $statement->fetchColumn();

    return $categoryId === false ? 0 : max(0, (int) $categoryId);
}

/**
 * Build native REST V1 Ticket fields from the already-verified GLPI Printer asset.
 * Printer.users_id is the responsible requester; users_id_tech is the assigned technician.
 */
function app_glpi_ticket_prefill_fields(array $printerAsset, int $itilCategoryId = 0): array
{
    $fields = [];
    $requesterId = filter_var($printerAsset['users_id'] ?? null, FILTER_VALIDATE_INT);
    $technicianId = filter_var($printerAsset['users_id_tech'] ?? null, FILTER_VALIDATE_INT);
    $locationId = filter_var($printerAsset['locations_id'] ?? null, FILTER_VALIDATE_INT);

    if ($requesterId !== false && $requesterId !== null && $requesterId > 0) {
        $fields['_users_id_requester'] = (int) $requesterId;
    }
    if ($technicianId !== false && $technicianId !== null && $technicianId > 0) {
        $fields['_users_id_assign'] = (int) $technicianId;
    }
    if ($locationId !== false && $locationId !== null && $locationId > 0) {
        $fields['locations_id'] = (int) $locationId;
    }
    if ($itilCategoryId > 0) {
        $fields['itilcategories_id'] = $itilCategoryId;
    }

    return $fields;
}

function app_snmp_profile_diagnostic_config(PDO $db, ?int $profileId): ?array
{
    if ($profileId === null || $profileId < 1) {
        return null;
    }
    return app_snmp_profile($db, $profileId);
}

function app_snmp_profile_communities_match(array $testedProfile, array $assignedProfile): ?bool
{
    $communityVersions = ['1', '2c'];
    if (!in_array((string) ($testedProfile['version'] ?? ''), $communityVersions, true)
        || !in_array((string) ($assignedProfile['version'] ?? ''), $communityVersions, true)) {
        return null;
    }

    $testedEncrypted = (string) ($testedProfile['community_enc'] ?? '');
    $assignedEncrypted = (string) ($assignedProfile['community_enc'] ?? '');
    if ($testedEncrypted === '' || $assignedEncrypted === '') {
        return null;
    }

    $testedCommunity = app_decrypt_secret($testedEncrypted);
    $assignedCommunity = app_decrypt_secret($assignedEncrypted);
    try {
        return hash_equals($assignedCommunity, $testedCommunity);
    } finally {
        unset($testedCommunity, $assignedCommunity);
    }
}

/**
 * Migrate older dual-mode settings to the single supported GLPI REST V1 mode.
 * Preserve the already configured V1 endpoint when present; otherwise derive
 * /api.php/v1 from the former shared or V3 endpoint without changing its host
 * or GLPI installation path. Obsolete OAuth/V3 settings are removed after the
 * V1 endpoint has been retained.
 */
function app_glpi_migrate_v1_settings(PDO $db): string
{
    $legacyBase = app_setting_get($db, 'glpi_legacy_api_base');
    $candidates = [
        $legacyBase,
        app_setting_get($db, 'glpi_api_base'),
        app_setting_get($db, 'glpi_hl_api_base'),
    ];

    $resolved = '';
    foreach ($candidates as $candidate) {
        if ($candidate === '') {
            continue;
        }
        $normalized = app_validate_glpi_legacy_base_url($candidate);
        if ($normalized !== null) {
            $resolved = $normalized;
            break;
        }
    }
    if ($resolved === '' && $legacyBase !== '') {
        // Keep invalid existing V1 input visible so the diagnostic can explain
        // what must be corrected instead of silently replacing it.
        $resolved = $legacyBase;
    }

    if ($resolved !== '') {
        app_setting_set($db, 'glpi_legacy_api_base', $resolved);
    }

    foreach ([
        'glpi_api_base',
        'glpi_hl_api_base',
        'glpi_api_mode',
        'glpi_client_id',
        'glpi_client_secret_enc',
        'glpi_username',
        'glpi_password_enc',
    ] as $obsoleteKey) {
        app_setting_delete($db, $obsoleteKey);
    }

    return $resolved;
}

function app_integration_config(PDO $db): array
{
    $legacyApiBase = app_glpi_migrate_v1_settings($db);
    $consumableAlertThreshold = max(1, min(99, (int) app_setting_get($db, 'glpi_consumable_alert_threshold', '15')));
    $defaultRecoveryThreshold = min(100, max($consumableAlertThreshold + 10, 25));
    $consumableAlertRecoveryThreshold = (int) app_setting_get(
        $db,
        'glpi_consumable_alert_recovery_threshold',
        (string) $defaultRecoveryThreshold
    );
    if ($consumableAlertRecoveryThreshold < 1 || $consumableAlertRecoveryThreshold > 100
        || $consumableAlertRecoveryThreshold <= $consumableAlertThreshold) {
        $consumableAlertRecoveryThreshold = $defaultRecoveryThreshold;
    }

    return [
        'snmp' => [
            'profiles' => app_snmp_profiles($db),
            'profiles_count' => (int) $db->query('SELECT COUNT(*) FROM snmp_profiles')->fetchColumn(),
        ],
        'glpi' => [
            'api_base' => $legacyApiBase,
            'legacy_api_base' => $legacyApiBase,
            'legacy_user_token_configured' => app_setting_get($db, 'glpi_legacy_user_token_enc') !== '',
            'legacy_app_token_configured' => app_setting_get($db, 'glpi_legacy_app_token_enc') !== '',
            'cartridge_catalog_enabled' => app_setting_get($db, 'glpi_cartridge_catalog_enabled', '1') === '1',
            'cartridge_catalog_auto_create' => app_setting_get($db, 'glpi_cartridge_catalog_auto_create', '0') === '1',
            'consumable_alerts_enabled' => app_setting_get($db, 'glpi_consumable_alerts_enabled', '0') === '1',
            'consumable_alert_threshold' => $consumableAlertThreshold,
            'consumable_alert_recovery_threshold' => $consumableAlertRecoveryThreshold,
            'consumable_alert_urgency' => max(1, min(5, (int) app_setting_get($db, 'glpi_consumable_alert_urgency', '3'))),
            'unreachable_alerts_enabled' => app_setting_get($db, 'glpi_unreachable_alerts_enabled', '0') === '1',
            'unreachable_alert_threshold' => max(1, min(20, (int) app_setting_get($db, 'glpi_unreachable_alert_threshold', '3'))),
        ],
    ];
}

/** Build the complete synchronization configuration using GLPI REST V1 only. */
function app_glpi_sync_config(PDO $db): array
{
    $glpi = app_integration_config($db)['glpi'];

    return [
        'api_base' => $glpi['api_base'],
        'legacy_api_base' => $glpi['legacy_api_base'],
        'legacy_user_token_enc' => app_setting_get($db, 'glpi_legacy_user_token_enc'),
        'legacy_app_token_enc' => app_setting_get($db, 'glpi_legacy_app_token_enc'),
        'cartridge_catalog_enabled' => $glpi['cartridge_catalog_enabled'],
        'cartridge_catalog_auto_create' => $glpi['cartridge_catalog_auto_create'],
        'consumable_alerts_enabled' => $glpi['consumable_alerts_enabled'],
        'consumable_alert_threshold' => $glpi['consumable_alert_threshold'],
        'consumable_alert_recovery_threshold' => $glpi['consumable_alert_recovery_threshold'],
        'consumable_alert_urgency' => $glpi['consumable_alert_urgency'],
        'unreachable_alerts_enabled' => $glpi['unreachable_alerts_enabled'],
        'unreachable_alert_threshold' => $glpi['unreachable_alert_threshold'],
    ];
}

function app_record_diagnostic(PDO $db, string $type, ?int $printerId, array $result): void
{
    $statement = $db->prepare(<<<'SQL'
        INSERT INTO diagnostic_runs (diagnostic_type, printer_id, success, result_json, created_at)
        VALUES (:type, :printer_id, :success, :result_json, :created_at)
    SQL);
    $statement->execute([
        ':type' => $type,
        ':printer_id' => $printerId,
        ':success' => !empty($result['success']) ? 1 : 0,
        ':result_json' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ':created_at' => gmdate('Y-m-d H:i:s'),
    ]);
}

function app_latest_diagnostic(PDO $db, string $type): ?array
{
    $statement = $db->prepare('SELECT id, success, result_json, created_at FROM diagnostic_runs WHERE diagnostic_type = :type ORDER BY id DESC LIMIT 1');
    $statement->execute([':type' => $type]);
    $row = $statement->fetch();
    if (!is_array($row)) {
        return null;
    }
    $result = json_decode((string) $row['result_json'], true);
    return [
        'id' => (int) $row['id'],
        'success' => (int) $row['success'] === 1,
        'created_at' => (string) $row['created_at'],
        'result' => is_array($result) ? $result : [],
    ];
}

function app_diag_check(string $label, string $status, string $message): array
{
    return ['label' => $label, 'status' => $status, 'message' => $message];
}

function app_snmp_version_constant(string $version): int
{
    return match ($version) {
        '1' => SNMP::VERSION_1,
        '2c' => SNMP::VERSION_2C,
        '3' => SNMP::VERSION_3,
        default => throw new InvalidArgumentException('Versión SNMP no admitida.'),
    };
}

/**
 * Build and validate the security arguments passed to SNMP::setSecurity().
 * Passphrases arrive here already decrypted and are never returned in diagnostics.
 *
 * @return array{
 *   security_level:string,
 *   auth_protocol:string,
 *   auth_passphrase:string,
 *   privacy_protocol:string,
 *   privacy_passphrase:string,
 *   context_name:string,
 *   context_engine_id:string
 * }
 */
function app_snmp_v3_security_options(array $config, string $authPassphrase, string $privacyPassphrase): array
{
    $securityName = trim((string) ($config['security_name'] ?? ''));
    if ($securityName === '' || strlen($securityName) > 32) {
        throw new InvalidArgumentException('El usuario SNMPv3 es obligatorio y no puede superar 32 bytes.');
    }
    if (preg_match('/[\\x00-\\x1F\\x7F]/', $securityName) === 1) {
        throw new InvalidArgumentException('El usuario SNMPv3 contiene caracteres de control no permitidos.');
    }

    $securityLevel = (string) ($config['security_level'] ?? 'noAuthNoPriv');
    if (!in_array($securityLevel, ['noAuthNoPriv', 'authNoPriv', 'authPriv'], true)) {
        throw new InvalidArgumentException('El nivel de seguridad SNMPv3 no es válido.');
    }

    $authProtocol = strtoupper(trim((string) ($config['auth_protocol'] ?? 'SHA')));
    $privacyProtocol = strtoupper(trim((string) ($config['privacy_protocol'] ?? 'AES')));
    $contextName = (string) ($config['context_name'] ?? '');
    $contextEngineId = strtoupper(trim((string) ($config['context_engine_id'] ?? '')));
    if (str_starts_with($contextEngineId, '0X')) {
        $contextEngineId = substr($contextEngineId, 2);
    }

    if (strlen($contextName) > 255 || strlen($contextEngineId) > 64) {
        throw new InvalidArgumentException('El contexto SNMPv3 o el Engine ID supera la longitud permitida.');
    }
    if (preg_match('/[\\x00-\\x1F\\x7F]/', $contextName . $contextEngineId) === 1) {
        throw new InvalidArgumentException('El contexto SNMPv3 contiene caracteres de control no permitidos.');
    }
    if ($contextEngineId !== '' && preg_match('/^(?:[A-F0-9]{2})+$/', $contextEngineId) !== 1) {
        throw new InvalidArgumentException('El Context Engine ID debe expresarse en hexadecimal, con pares de caracteres y sin separadores.');
    }

    if ($securityLevel !== 'noAuthNoPriv') {
        if (!in_array($authProtocol, ['MD5', 'SHA', 'SHA256', 'SHA512'], true)) {
            throw new InvalidArgumentException('El protocolo de autenticación SNMPv3 no es válido.');
        }
        if (strlen($authPassphrase) < 8 || strlen($authPassphrase) > 1024) {
            throw new InvalidArgumentException('La frase de autenticación SNMPv3 debe contener entre 8 y 1024 bytes.');
        }
    } else {
        $authProtocol = '';
        $authPassphrase = '';
    }

    if ($securityLevel === 'authPriv') {
        // AES192/AES256 and their Cisco-compatible C variants are available
        // when PHP is built against a Net-SNMP library with those algorithms.
        if (!in_array($privacyProtocol, ['DES', 'AES', 'AES128', 'AES192', 'AES192C', 'AES256', 'AES256C'], true)) {
            throw new InvalidArgumentException('El protocolo de privacidad SNMPv3 no es válido.');
        }
        if (strlen($privacyPassphrase) < 8 || strlen($privacyPassphrase) > 1024) {
            throw new InvalidArgumentException('La frase de privacidad SNMPv3 debe contener entre 8 y 1024 bytes.');
        }
    } else {
        $privacyProtocol = '';
        $privacyPassphrase = '';
    }

    return [
        'security_level' => $securityLevel,
        'auth_protocol' => $authProtocol,
        'auth_passphrase' => $authPassphrase,
        'privacy_protocol' => $privacyProtocol,
        'privacy_passphrase' => $privacyPassphrase,
        'context_name' => $contextName,
        'context_engine_id' => $contextEngineId,
    ];
}

/** Apply an already validated SNMPv3 profile to a PHP SNMP session. */
function app_snmp_v3_apply_security(object $session, array $options): void
{
    if (!method_exists($session, 'setSecurity')) {
        throw new InvalidArgumentException('El objeto de sesión no admite SNMP::setSecurity().');
    }

    try {
        $configured = $session->setSecurity(
            $options['security_level'],
            $options['auth_protocol'],
            $options['auth_passphrase'],
            $options['privacy_protocol'],
            $options['privacy_passphrase'],
            $options['context_name'],
            $options['context_engine_id']
        );
    } catch (Throwable $exception) {
        throw new RuntimeException('No se pudieron aplicar los parámetros de seguridad SNMPv3: ' . $exception->getMessage(), 0, $exception);
    }

    if ($configured !== true) {
        $error = method_exists($session, 'getError') ? trim((string) $session->getError()) : '';
        $errorCode = method_exists($session, 'getErrno') ? (int) $session->getErrno() : 0;
        $detail = $error !== '' ? $error : ($errorCode !== 0 ? 'código Net-SNMP ' . $errorCode : 'la biblioteca Net-SNMP rechazó la configuración');
        throw new RuntimeException('No se pudieron aplicar los parámetros de seguridad SNMPv3: ' . $detail);
    }
}

function app_snmp_hostname(string $ip, int $port): string
{
    // PHP's SNMP::__construct() accepts "host:port" or "[IPv6]:port".
    // Do not prepend transport schemes such as "udp:"; PHP resolves the
    // hostname itself and builds the Net-SNMP UDP peer name internally.
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        return '[' . $ip . ']:' . $port;
    }

    return $ip . ':' . $port;
}

function app_snmp_session_call(SNMP $session, string $method, string $oid, ?array &$error = null): mixed
{
    $error = null;

    try {
        if ($method === 'walk') {
            // Ask PHP for only the instance suffix (e.g. 1.1), not the full
            // textual OID (e.g. iso.3.6.1.2.1...). This is essential for
            // joining Printer-MIB columns and rebuilding valid instance OIDs.
            $value = $session->walk($oid, true);
            if (is_array($value) && $value !== []) {
                return $value;
            }

            $errorCode = $session->getErrno();
            $errorMessage = trim($session->getError());
            if ($errorCode !== SNMP::ERRNO_NOERROR || $errorMessage !== '') {
                $error = ['code' => $errorCode, 'message' => $errorMessage];
            }
            return [];
        }

        $value = $session->get($oid);
        if ($value === false || $value === null) {
            $error = [
                'code' => $session->getErrno(),
                'message' => trim($session->getError()),
            ];
            return null;
        }

        return $value;
    } catch (Throwable $exception) {
        $errorMessage = trim($session->getError());
        if ($errorMessage === '') {
            $errorMessage = trim($exception->getMessage());
        }
        $error = [
            'code' => $session->getErrno(),
            'message' => $errorMessage,
        ];
        return null;
    }
}

function app_snmp_error_summary(array $errors): string
{
    $details = [];
    foreach ($errors as $label => $error) {
        if (!is_array($error)) {
            continue;
        }
        $message = trim((string) ($error['message'] ?? ''));
        $code = (int) ($error['code'] ?? 0);
        if ($message === '') {
            $message = $code === SNMP::ERRNO_TIMEOUT
                ? 'Tiempo de espera agotado.'
                : ($code !== SNMP::ERRNO_NOERROR ? 'Error SNMP, código ' . $code . '.' : 'No se recibió un valor.');
        }
        $details[] = $label . ': ' . $message;
    }

    return implode(' · ', array_unique($details));
}

function app_snmp_clean_value(mixed $value): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $text = trim((string) $value);
    if ($text === '' || in_array(strtolower($text), ['no such object', 'no such instance', 'no such name'], true)) {
        return null;
    }
    return $text;
}

function app_snmp_integer(mixed $value): ?int
{
    $text = app_snmp_clean_value($value);
    if ($text === null) {
        return null;
    }
    if (preg_match('/-?\d+/', $text, $matches) !== 1) {
        return null;
    }
    return (int) $matches[0];
}

function app_snmp_normalize_oid(string $oid): string
{
    $normalized = ltrim(trim($oid), '.');

    // Net-SNMP's default full OID output may use symbolic names such as
    // "iso.3.6.1...". Normalize the root to its numeric ASN.1 OID so table
    // columns can be joined by their real instance suffixes.
    if (str_starts_with(strtolower($normalized), 'iso.')) {
        $normalized = '1.' . substr($normalized, 4);
    } elseif (strtolower($normalized) === 'iso') {
        $normalized = '1';
    }

    return $normalized;
}

function app_snmp_walk_indexed(array $values, string $baseOid): array
{
    $result = [];
    $base = app_snmp_normalize_oid($baseOid);
    foreach ($values as $oid => $value) {
        $key = app_snmp_normalize_oid((string) $oid);
        if (str_starts_with($key, $base . '.')) {
            $key = substr($key, strlen($base) + 1);
        } elseif (preg_match('/^[0-9]+(?:\.[0-9]+)*$/', $key) !== 1
            || str_starts_with($key, '1.3.6.1.')) {
            // Never treat an unrelated full OID as a table index. Short
            // numeric suffixes are accepted for walk(..., true) responses.
            continue;
        }

        if ($key !== '') {
            $result[$key] = $value;
        }
    }
    return $result;
}

/** Normalize a MAC address to uppercase colon-separated hexadecimal. */
function app_normalize_mac_address(mixed $value): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $text = (string) $value;
    // SNMP libraries may return a six-byte PhysAddress as a binary OCTET
    // STRING. Do this before trim(): PHP trim() removes leading/trailing NUL
    // bytes, which would destroy valid MACs beginning or ending with 00.
    if (strlen($text) === 6) {
        $text = strtoupper(bin2hex($text));
    } else {
        $text = trim($text);
        $text = preg_replace('/^(?:HEX-STRING|STRING|MAC)\s*[:=]\s*/i', '', $text) ?? $text;
    }
    $hex = preg_replace('/[^0-9a-f]/i', '', $text) ?? '';
    if (strlen($hex) !== 12 || preg_match('/^[0-9a-f]{12}$/i', $hex) !== 1) {
        return null;
    }
    $hex = strtoupper($hex);
    if ($hex === '000000000000' || $hex === 'FFFFFFFFFFFF') {
        return null;
    }
    // A printer network-interface MAC must be an individual (unicast) address.
    if ((hexdec(substr($hex, 0, 2)) & 1) !== 0) {
        return null;
    }
    return implode(':', str_split($hex, 2));
}

/** Compare an observed SNMP identity to the field that was verified in GLPI. */
function app_glpi_identity_matches(array $printerData, string $identityType, string $identityValue): bool
{
    if ($identityType === 'serial') {
        return trim((string) ($printerData['serial'] ?? '')) === $identityValue;
    }
    if ($identityType === 'uuid_mac') {
        $expectedMac = app_normalize_mac_address($identityValue);
        return $expectedMac !== null
            && app_normalize_mac_address($printerData['uuid'] ?? null) === $expectedMac;
    }
    return false;
}

/** Find the real GLPI V1 search-option ID for a native field without hard-coding IDs. */
function app_glpi_v1_search_option_id(array $options, string $field, string $table): ?int
{
    foreach ($options as $id => $option) {
        if (!is_array($option)
            || strtolower(trim((string) ($option['field'] ?? ''))) !== strtolower($field)
            || strtolower(trim((string) ($option['table'] ?? ''))) !== strtolower($table)) {
            continue;
        }
        $validated = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($validated !== false && $validated !== null) {
            return (int) $validated;
        }
    }
    return null;
}

/** A registered printer must be enabled before diagnostics or sync actions can run. */
function app_printer_is_enabled(array $printer): bool
{
    return (int) ($printer['enabled'] ?? 0) === 1;
}

/** Return true when the device identifies as a known SNMP manufacturer. */
function app_snmp_vendor_matches(array $device, string $enterprise, array $namePatterns): bool
{
    $objectId = app_snmp_normalize_oid((string) ($device['object_id'] ?? ''));
    $enterpriseRoot = '1.3.6.1.4.1.' . $enterprise;
    if ($objectId === $enterpriseRoot || str_starts_with($objectId, $enterpriseRoot . '.')) {
        return true;
    }

    // A recognized enterprise OID is authoritative. Do not let a model-name
    // substring (for example, "MX" in Lexmark MX522adhe) activate a different
    // manufacturer's private MIB. Name matching is a fallback only when the
    // sysObjectID is generic or belongs to an unrecognized enterprise.
    static $knownEnterprises = [
        '11', '1347', '1602', '236', '2364', '253', '2590', '367', '641', '10642',
        '1248', '18334', '2001', '2385', '2435', '40093',
    ];
    foreach ($knownEnterprises as $knownEnterprise) {
        $knownRoot = '1.3.6.1.4.1.' . $knownEnterprise;
        if ($objectId === $knownRoot || str_starts_with($objectId, $knownRoot . '.')) {
            return false;
        }
    }

    $identity = strtolower(implode(' ', array_filter([
        (string) ($device['description'] ?? ''),
        (string) ($device['snmp_printer_name'] ?? ''),
    ], static fn (string $value): bool => trim($value) !== '')));
    foreach ($namePatterns as $pattern) {
        if (preg_match($pattern, $identity) === 1) {
            return true;
        }
    }
    return false;
}

/** Resolve a manufacturer from a verified enterprise number or unambiguous sysDescr identity. */
function app_snmp_vendor_name(array $device): ?string
{
    $vendors = [
        '11' => ['HP', ['~\bhp\b~i', '~hewlett[ -]?packard~i', '~laserjet~i']],
        '1347' => ['Kyocera', ['~kyocera~i']],
        '1602' => ['Canon', ['~\bcanon\b~i', '~imageforce~i', '~image[ -]?runner~i']],
        '2364' => ['Konica', ['~konica~i']],
        '2590' => ['Minolta', ['~minolta~i']],
        '18334' => ['Konica Minolta', ['~konica[ -]?minolta~i', '~bizhub~i', '~sindoh~i']],
        '253' => ['Xerox', ['~xerox~i']],
        '367' => ['Ricoh', ['~\bricoh\b~i', '~nashuatec~i', '~gestetner~i']],
        '641' => ['Lexmark', ['~\blexmark\b~i']],
        '10642' => ['Zebra', ['~\bzebra\b~i']],
        '2435' => ['Brother', ['~brother~i']],
        '40093' => ['Pantum', ['~pantum~i']],
        '2385' => ['Sharp', ['~\bsharp\b~i']],
        '1248' => ['Epson', ['~epson~i', '~ecotank~i', '~workforce~i']],
        '2001' => ['OKI', ['~\boki\b~i', '~okidata~i']],
    ];
    foreach ($vendors as $enterprise => [$name, $patterns]) {
        if (app_snmp_vendor_matches($device, (string) $enterprise, $patterns)) {
            return $name;
        }
    }
    return null;
}

/** Konica Minolta, legacy Konica and Minolta enterprise identities. */
function app_snmp_is_konica_family(array $device): bool
{
    foreach (['18334', '2364', '2590'] as $enterprise) {
        if (app_snmp_vendor_matches($device, $enterprise, [])) {
            return true;
        }
    }
    return app_snmp_vendor_matches($device, '18334', ['~konica~i', '~minolta~i', '~bizhub~i', '~sindoh~i']);
}

/** The currently verified counter branch belongs to Konica Minolta's 18334 tree. */
function app_snmp_konica_uses_18334_counter_tree(array $device): bool
{
    return app_snmp_vendor_matches($device, '18334', ['~konica[ -]?minolta~i', '~bizhub~i', '~sindoh~i']);
}

/** Add an observed integer metric, summing only when the MIB defines multiple sub-counters. */
function app_snmp_page_metric_add(array &$metrics, string $field, mixed $raw, bool $sum = false): void
{
    $value = app_snmp_integer($raw);
    if ($value === null || $value < 0) {
        return;
    }
    if ($sum && isset($metrics[$field])) {
        $metrics[$field] += $value;
        return;
    }
    $metrics[$field] = $value;
}

/**
 * Map actual manufacturer OID values to GLPI PrinterLog fields.
 * The caller supplies only values returned by SNMP; absent/invalid values remain absent.
 *
 * @param array<string,mixed> $scalars Values returned by GET, keyed by logical OID name.
 * @param array<string,array<string,mixed>> $tables WALK results indexed by table suffix.
 * @return array<string,int>
 */
function app_snmp_map_page_counter_values(array $device, array $scalars, array $tables): array
{
    $metrics = [];
    $pageCounter = app_glpi_prepare_page_counter($device);
    if ($pageCounter['value'] !== null) {
        $metrics['total_pages'] = (int) $pageCounter['value'];
    }

    $addScalar = static function (string $source, string $field) use (&$metrics, $scalars): void {
        if (array_key_exists($source, $scalars)) {
            app_snmp_page_metric_add($metrics, $field, $scalars[$source]);
        }
    };

    // HP LaserJet / JetDirect counters, matching GLPI Agent's HPNetPeripheral MIB support.
    if (app_snmp_vendor_matches($device, '11', ['~\bhp\b~i', '~hewlett[ -]?packard~i', '~laserjet~i'])) {
        $addScalar('hp_total', 'total_pages');
        $addScalar('hp_color', 'color_pages');
        $addScalar('hp_duplex', 'rv_pages');
    }

    // Sharp private mono/color counters. The mixed-mode leaf is diagnostic-only:
    // it overlaps print modes on some model families and is not a safe grand total.
    if (app_snmp_vendor_matches($device, '2385', ['~\bsharp\b~i'])) {
        $addScalar('sharp_bw_pages', 'bw_pages');
        $addScalar('sharp_color_pages', 'color_pages');
    }

    // Kyocera-specific MFP counters. Dedicated OIDs take precedence over the generic total.
    if (app_snmp_vendor_matches($device, '1347', ['~kyocera~i'])) {
        $addScalar('kyocera_total', 'total_pages');
        foreach ([
            'kyocera_bw_pages' => 'bw_pages',
            'kyocera_color_pages' => 'color_pages',
            'kyocera_scanned' => 'scanned',
            'kyocera_prints' => 'prints',
            'kyocera_bw_prints' => 'bw_prints',
            'kyocera_color_prints' => 'color_prints',
            'kyocera_copies' => 'copies',
            'kyocera_bw_copies' => 'bw_copies',
            'kyocera_color_copies' => 'color_copies',
            'kyocera_faxed' => 'faxed',
        ] as $source => $field) {
            $addScalar($source, $field);
        }
    }

    // Lexmark Private MIB page counters actually defined in LEXMARK-PVT-MIB:
    // pgTotal, pgMono and pgColor. Printer-MIB remains primary for total_pages;
    // the private MIB fills only missing total/mono/color metrics. The published
    // lexmark1.mib does not define private copy/fax/scan counters, so none are
    // guessed or queried here.
    if (app_snmp_vendor_matches($device, '641', ['~\\blexmark\\b~i'])) {
        if (!isset($metrics['total_pages'])) {
            $addScalar('lexmark_total', 'total_pages');
        }
        $addScalar('lexmark_bw_pages', 'bw_pages');
        $addScalar('lexmark_color_pages', 'color_pages');
    }

    // Canon C55xx counter IDs follow Canon's documented Counter Check semantics.
    // 101 is Total 1 (all print jobs), 201 is Copy Total 1, 301 is Print Total 1,
    // and 501 is Scan Total 1. The older mapping incorrectly treated 101 as copies.
    // 112/113 are all-job B/W size buckets; 122/123 are all-job full/single-colour
    // size buckets. They are page categories, never copy sub-counters.
    // Printer-MIB remains primary for total_pages; C55xx fills it only when absent.
    // LPB is complementary and fills only fields not provided by Printer-MIB/C55xx.
    if (app_snmp_vendor_matches($device, '1602', ['~\bcanon\b~i', '~imageforce~i', '~image[ -]?runner~i'])) {
        $c55xx = $tables['canon_c55xx'] ?? [];
        if (!isset($metrics['total_pages']) && array_key_exists(101, $c55xx)) {
            app_snmp_page_metric_add($metrics, 'total_pages', $c55xx[101]);
        }
        if (array_key_exists(108, $c55xx)) {
            app_snmp_page_metric_add($metrics, 'bw_pages', $c55xx[108]);
        } elseif (array_key_exists(112, $c55xx) || array_key_exists(113, $c55xx)) {
            if (array_key_exists(112, $c55xx)) {
                app_snmp_page_metric_add($metrics, 'bw_pages', $c55xx[112]);
            }
            if (array_key_exists(113, $c55xx)) {
                app_snmp_page_metric_add($metrics, 'bw_pages', $c55xx[113], true);
            }
        }
        if (array_key_exists(122, $c55xx) || array_key_exists(123, $c55xx)) {
            if (array_key_exists(122, $c55xx)) {
                app_snmp_page_metric_add($metrics, 'color_pages', $c55xx[122]);
            }
            if (array_key_exists(123, $c55xx)) {
                app_snmp_page_metric_add($metrics, 'color_pages', $c55xx[123], true);
            }
        }
        foreach ([201 => 'copies', 301 => 'prints', 501 => 'scanned'] as $index => $field) {
            if (array_key_exists($index, $c55xx)) {
                app_snmp_page_metric_add($metrics, $field, $c55xx[$index]);
            }
        }

        $lpbTypes = $tables['canon_lpb_types'] ?? [];
        $lpbCounts = $tables['canon_lpb_counts'] ?? [];
        $lpbValues = [];
        foreach ($lpbTypes as $index => $typeRaw) {
            $type = trim((string) app_snmp_clean_value($typeRaw));
            if ($type === '' || !array_key_exists($index, $lpbCounts)) {
                continue;
            }
            $count = app_snmp_integer($lpbCounts[$index]);
            if ($count === null || $count < 0) {
                continue;
            }
            $lpbValues[$type] = $count;
        }

        $canonFallbacks = [];
        if (isset($lpbValues['Total 1'])) {
            $canonFallbacks['total_pages'] = $lpbValues['Total 1'];
        }
        if (isset($lpbValues['Total (Black 1)'])) {
            $canonFallbacks['bw_pages'] = $lpbValues['Total (Black 1)'];
        } else {
            $large = $lpbValues['Total (Black/Large)'] ?? null;
            $small = $lpbValues['Total (Black/Small)'] ?? null;
            if ($large !== null || $small !== null) {
                $canonFallbacks['bw_pages'] = (int) ($large ?? 0) + (int) ($small ?? 0);
            }
        }
        $colorLarge = $lpbValues['Total (Full Color + Single Color/Large)'] ?? null;
        $colorSmall = $lpbValues['Total (Full Color + Single Color/Small)'] ?? null;
        if ($colorLarge !== null || $colorSmall !== null) {
            $canonFallbacks['color_pages'] = (int) ($colorLarge ?? 0) + (int) ($colorSmall ?? 0);
        }
        foreach ([
            'Print (Total 1)' => 'prints',
            'Copy (Total 1)' => 'copies',
            'Scan (Total 1)' => 'scanned',
        ] as $source => $field) {
            if (isset($lpbValues[$source])) {
                $canonFallbacks[$field] = $lpbValues[$source];
            }
        }
        foreach ($canonFallbacks as $field => $value) {
            // Never overwrite a valid Printer-MIB or C55xx value with a second
            // representation of the same metric.
            if (!isset($metrics[$field])) {
                $metrics[$field] = $value;
            }
        }
    }

    // Ricoh EngineCounter table: type/value rows are cumulative. Variants explicitly
    // defined by the MIB/GLPI Agent are summed (e.g. large/small or scan destinations).
    if (app_snmp_vendor_matches($device, '367', ['~\bricoh\b~i', '~\bnashuatec\b~i', '~\bgestetner\b~i'])) {
        $typeRows = $tables['ricoh_types'] ?? [];
        $valueRows = $tables['ricoh_values'] ?? [];
        $map = [10 => ['total_pages', false], 200 => ['copies', false], 201 => ['bw_copies', false], 202 => ['color_copies', true], 203 => ['color_copies', true], 300 => ['faxed', false], 400 => ['prints', false], 401 => ['bw_prints', false], 402 => ['color_prints', true], 403 => ['color_prints', true], 870 => ['scanned', true], 871 => ['scanned', true]];
        foreach ($typeRows as $index => $typeRaw) {
            $type = app_snmp_integer($typeRaw);
            if ($type === null || !isset($map[$type]) || !array_key_exists($index, $valueRows)) {
                continue;
            }
            [$field, $sum] = $map[$type];
            app_snmp_page_metric_add($metrics, $field, $valueRows[$index], $sum);
        }
    }

    // Konica Minolta / Sindoh dedicated counters.
    if (app_snmp_is_konica_family($device)) {
        foreach ([
            'konica_total' => 'total_pages',
            'konica_duplex' => 'rv_pages',
            'konica_bw_copies' => 'bw_copies',
            'konica_bw_prints' => 'bw_prints',
            'konica_color_copies' => 'color_copies',
            'konica_color_prints' => 'color_prints',
        ] as $source => $field) {
            $addScalar($source, $field);
        }
    }

    // Brother's function table has explicit type enumerations and counters.
    // Total, B/W and colour functions remain separate; fax colour/BW stay in
    // diagnostics because GLPI exposes only one faxed field.
    if (app_snmp_vendor_matches($device, '2435', ['~brother~i'])) {
        $typeRows = $tables['brother_function_types'] ?? [];
        $countRows = $tables['brother_function_counts'] ?? [];
        $functionMap = [
            1 => 'prints', 2 => 'faxed', 3 => 'copies',
            4 => 'color_copies', 5 => 'color_prints',
            7 => 'bw_prints', 9 => 'bw_copies',
        ];
        foreach ($typeRows as $index => $typeRaw) {
            $type = app_snmp_integer($typeRaw);
            if ($type === null || !isset($functionMap[$type]) || !array_key_exists($index, $countRows)) {
                continue;
            }
            app_snmp_page_metric_add($metrics, $functionMap[$type], $countRows[$index]);
        }
    }

    // Xerox Common MIB.
    if (app_snmp_vendor_matches($device, '253', ['~xerox~i'])) {
        foreach ([
            'xerox_prints' => 'prints',
            'xerox_color_prints' => 'color_prints',
            'xerox_bw_prints' => 'bw_prints',
            'xerox_color_copies' => 'color_copies',
            'xerox_bw_copies' => 'bw_copies',
        ] as $source => $field) {
            $addScalar($source, $field);
        }
        $addScalar('xerox_scan_email', 'scanned');
        if (array_key_exists('xerox_scan_network', $scalars)) {
            app_snmp_page_metric_add($metrics, 'scanned', $scalars['xerox_scan_network'], true);
        }
    }

    if (app_snmp_vendor_matches($device, '2435', ['~brother~i'])) {
        $addScalar('brother_scanned', 'scanned');
    }

    if (app_snmp_vendor_matches($device, '40093', ['~pantum~i']) && !isset($metrics['total_pages'])) {
        // Pantum's global page counter is distinct from the pages printed with
        // the currently installed toner. Do not reinterpret unidentified table
        // indexes as duplex/copy/print metrics.
        $addScalar('pantum_total', 'total_pages');
    }

    // Zebra's lifetime odometer counts labels. Store it as the native
    // PrinterLog print metric, never as page/sheet count.
    if (app_snmp_vendor_matches($device, '10642', ['~\bzebra\b~i'])) {
        $addScalar('zebra_total_labels', 'prints');
    }

    // Keep only the exact native PrinterLog metric names and non-negative integer values.
    $allowed = ['total_pages', 'bw_pages', 'color_pages', 'rv_pages', 'scanned', 'prints', 'bw_prints', 'color_prints', 'copies', 'bw_copies', 'color_copies', 'faxed'];
    $normalized = [];
    foreach ($allowed as $field) {
        if (!array_key_exists($field, $metrics)) {
            continue;
        }
        $value = filter_var($metrics[$field], FILTER_VALIDATE_INT);
        if ($value !== false && $value >= 0) {
            $normalized[$field] = (int) $value;
        }
    }
    return $normalized;
}

/** Split a Lexmark private-MIB table WALK into index => column => raw value. */
function app_snmp_lexmark_table_rows(array $walk, string $baseOid): array
{
    $indexed = app_snmp_walk_indexed($walk, $baseOid);
    $rows = [];
    foreach ($indexed as $suffix => $value) {
        $parts = explode('.', (string) $suffix);
        if (count($parts) < 2 || !ctype_digit($parts[0])) {
            continue;
        }
        $column = (int) array_shift($parts);
        $index = implode('.', $parts);
        if ($column < 1 || $index === '') {
            continue;
        }
        $rows[$index][$column] = $value;
    }
    return $rows;
}

/**
 * Read-only Lexmark Private MIB diagnostics and counters.
 * LEXMARK-PVT-MIB exposes total/monochrome/color page counters plus printer info and status tables.
 * Job-history tables are intentionally not queried because they may contain
 * usernames, hostnames, job names and other personal/business information.
 * No SNMP SET is ever issued.
 *
 * @return array<string,mixed>|null
 */
function app_snmp_collect_lexmark_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '641', ['~\\blexmark\\b~i'])) {
        return null;
    }

    // These three scalar counters are defined by LEXMARK-PVT-MIB.
    $counterDefinitions = [
        'total_pages' => ['oid' => '.1.3.6.1.4.1.641.2.1.5.1.0', 'label' => 'Total de páginas impresas'],
        'monochrome_pages' => ['oid' => '.1.3.6.1.4.1.641.2.1.5.2.0', 'label' => 'Páginas monocromáticas'],
        'color_pages' => ['oid' => '.1.3.6.1.4.1.641.2.1.5.3.0', 'label' => 'Páginas a color'],
    ];
    $counters = [];
    $errors = [];
    foreach ($counterDefinitions as $key => $definition) {
        $error = null;
        $raw = app_snmp_session_call($session, 'get', $definition['oid'], $error);
        $value = app_snmp_integer($raw);
        if ($value !== null && $value < 0) {
            $value = null;
        }
        $counters[$key] = [
            'label' => $definition['label'],
            'oid' => $definition['oid'],
            'value' => $value,
        ];
        if ($error !== null && ($error['message'] ?? '') !== '') {
            $errors['counter_' . $key] = $error;
        }
    }

    // Optional adapter metadata. These values are informational only; the
    // generic IF-MIB/IP-MIB collector remains the trusted MAC/IP source.
    $adapterDefinitions = [
        'firmware_revision' => ['oid' => '.1.3.6.1.4.1.641.1.1.1.0', 'label' => 'Firmware del adaptador Lexmark'],
        'device_type' => ['oid' => '.1.3.6.1.4.1.641.1.1.13.0', 'label' => 'Tipo de dispositivo Lexmark'],
        'adapter_name' => ['oid' => '.1.3.6.1.4.1.641.1.1.14.0', 'label' => 'Nombre del adaptador Lexmark'],
        'adapter_capabilities' => ['oid' => '.1.3.6.1.4.1.641.1.1.15.0', 'label' => 'Capacidades del adaptador Lexmark'],
        'mac_type' => ['oid' => '.1.3.6.1.4.1.641.1.7.1.0', 'label' => 'Tipo de MAC (informativo)'],
        'mac_speed' => ['oid' => '.1.3.6.1.4.1.641.1.7.2.0', 'label' => 'Velocidad de interfaz (informativa)'],
        'mac_connection_type' => ['oid' => '.1.3.6.1.4.1.641.1.7.3.0', 'label' => 'Tipo de conexión (código SNMP)'],
        'mac_uaa' => ['oid' => '.1.3.6.1.4.1.641.1.7.4.0', 'label' => 'MAC UAA del adaptador (informativa)'],
        'mac_laa' => ['oid' => '.1.3.6.1.4.1.641.1.7.5.0', 'label' => 'MAC LAA del adaptador (informativa)'],
    ];
    $adapter = [];
    foreach ($adapterDefinitions as $key => $definition) {
        $error = null;
        $raw = app_snmp_session_call($session, 'get', $definition['oid'], $error);
        $adapter[$key] = [
            'label' => $definition['label'],
            'oid' => $definition['oid'],
            'value' => app_snmp_clean_value($raw),
        ];
        if ($error !== null && ($error['message'] ?? '') !== '') {
            $errors['adapter_' . $key] = $error;
        }
    }

    $tableDefinitions = [
        'printer_info' => '.1.3.6.1.4.1.641.2.1.2.1',
        'printer_status' => '.1.3.6.1.4.1.641.2.1.3.1',
    ];
    $tableRows = [];
    foreach ($tableDefinitions as $key => $oid) {
        $error = null;
        $rawRows = app_snmp_session_call($session, 'walk', $oid, $error);
        $tableRows[$key] = app_snmp_lexmark_table_rows(is_array($rawRows) ? $rawRows : [], $oid);
        if ($error !== null && ($error['message'] ?? '') !== '') {
            $errors['table_' . $key] = $error;
        }
    }

    $printerInfo = [];
    foreach ($tableRows['printer_info'] as $index => $columns) {
        $printerInfo[] = [
            'index' => (string) $index,
            'name' => app_snmp_clean_value($columns[2] ?? null),
            'peripheral_id' => app_snmp_clean_value($columns[3] ?? null),
            'firmware_revision' => app_snmp_clean_value($columns[4] ?? null),
            'serial' => app_snmp_clean_value($columns[6] ?? null),
            'serial_is_informational' => true,
        ];
    }

    $statusDefinitions = [
        2 => ['key' => 'intervention_required_code', 'label' => 'Código de intervención requerida', 'values' => []],
        3 => ['key' => 'output_hopper_full', 'label' => 'Bandeja de salida llena', 'values' => [1 => 'No', 2 => 'Sí', 3 => 'Desconocido']],
        4 => ['key' => 'input_tray_empty', 'label' => 'Bandeja de entrada vacía', 'values' => [1 => 'No', 2 => 'Sí', 3 => 'Desconocido']],
        5 => ['key' => 'paper_jam', 'label' => 'Atasco de papel', 'values' => [1 => 'Sin atasco', 2 => 'Atasco', 3 => 'Desconocido']],
        6 => ['key' => 'toner_error', 'label' => 'Error de tóner', 'values' => [1 => 'Sin error', 2 => 'Error', 3 => 'Desconocido']],
        7 => ['key' => 'service_required', 'label' => 'Servicio requerido', 'values' => [1 => 'No', 2 => 'Sí', 3 => 'Desconocido']],
        8 => ['key' => 'disk_error', 'label' => 'Error de disco', 'values' => [1 => 'Sin error', 2 => 'Error', 3 => 'Desconocido']],
        9 => ['key' => 'cover_open', 'label' => 'Cubierta abierta', 'values' => [1 => 'No', 2 => 'Sí', 3 => 'Desconocido']],
        10 => ['key' => 'page_complexity', 'label' => 'Página compleja', 'values' => [1 => 'No', 2 => 'Sí', 3 => 'Desconocido']],
        11 => ['key' => 'line_status', 'label' => 'Estado en línea', 'values' => [1 => 'En línea', 2 => 'Fuera de línea', 3 => 'Desconocido']],
        12 => ['key' => 'busy', 'label' => 'Ocupada', 'values' => [1 => 'No', 2 => 'Sí', 3 => 'Desconocido']],
        13 => ['key' => 'waiting', 'label' => 'Esperando', 'values' => [1 => 'No', 2 => 'Sí', 3 => 'Desconocido']],
        14 => ['key' => 'warming', 'label' => 'Calentando', 'values' => [1 => 'No', 2 => 'Sí', 3 => 'Desconocido']],
        15 => ['key' => 'printing', 'label' => 'Imprimiendo', 'values' => [1 => 'No', 2 => 'Sí', 3 => 'Desconocido']],
    ];
    $status = [];
    foreach ($tableRows['printer_status'] as $index => $columns) {
        $values = [];
        foreach ($statusDefinitions as $column => $definition) {
            if (!array_key_exists($column, $columns)) {
                continue;
            }
            $rawValue = app_snmp_integer($columns[$column]);
            $values[] = [
                'key' => $definition['key'],
                'label' => $definition['label'],
                'value' => $rawValue,
                'display' => $rawValue !== null && isset($definition['values'][$rawValue])
                    ? $definition['values'][$rawValue]
                    : ($rawValue !== null ? 'Código ' . $rawValue : 'No publicado'),
                'oid' => '.1.3.6.1.4.1.641.2.1.3.1.' . $column . '.' . $index,
            ];
        }
        $status[] = ['index' => (string) $index, 'values' => $values];
    }


    $availableCounterCount = count(array_filter($counters, static fn (array $counter): bool => $counter['value'] !== null));
    $availableTableRows = count($printerInfo) + count($status);

    return [
        'enterprise_oid' => '1.3.6.1.4.1.641',
        'mib_name' => 'LEXMARK-PVT-MIB',
        'read_only' => true,
        'counters' => $counters,
        'available_counter_count' => $availableCounterCount,
        'printer_info' => $printerInfo,
        'status' => $status,
        'adapter' => $adapter,
        'errors' => $errors,
        'available_table_rows' => $availableTableRows,
        'notes' => [
            'La MIB privada se consulta únicamente mediante GET/WALK de solo lectura. No se ejecutan SNMP SET.',
            'LEXMARK-PVT-MIB documenta los contadores pgTotal, pgMono y pgColor; no se consultan OID privados no definidos para copia, fax o escaneo.',
            'Printer-MIB estándar conserva la prioridad para contador y niveles de consumibles; Lexmark Private MIB añade métricas y estados específicos cuando están publicados.',
            'No se consultan tablas de historial de trabajos, usuarios, nombres de trabajos ni equipos origen.',
            'Los datos MAC privados del adaptador son informativos; la identificación de red sigue usando IF-MIB/IP-MIB con coincidencia exacta de IP.',
            'La serie de la tabla privada se muestra como dato informativo y no reemplaza la serie verificada de Printer-MIB.',
        ],
    ];
}

/**
 * Read one or more documented, read-only vendor MIB table columns and join
 * them by the original SNMP instance suffix. No write-capable columns are
 * requested by this helper; callers supply an explicit allowlist.
 *
 * @return array{rows:array<string,array<int|string,mixed>>,errors:array<string,array<string,mixed>>}
 */
function app_snmp_collect_readonly_table_columns(SNMP $session, array $columns): array
{
    $rows = [];
    $errors = [];
    foreach ($columns as $key => $definition) {
        $oid = (string) ($definition['oid'] ?? '');
        if ($oid === '') {
            continue;
        }
        $error = null;
        $raw = app_snmp_session_call($session, 'walk', $oid, $error);
        $indexed = app_snmp_walk_indexed(is_array($raw) ? $raw : [], $oid);
        foreach ($indexed as $index => $value) {
            $rows[(string) $index][(string) $key] = $value;
        }
        if ($error !== null && ($error['message'] ?? '') !== '') {
            $errors[(string) $key] = [
                'oid' => $oid,
                'message' => (string) $error['message'],
                'code' => (int) ($error['code'] ?? 0),
            ];
        }
    }
    ksort($rows, SORT_NATURAL);
    return ['rows' => $rows, 'errors' => $errors];
}

/** Read scalar fields through GET only and preserve each exact OID/value pair. */
function app_snmp_collect_vendor_scalar_rows(SNMP $session, array $definitions, array &$errors): array
{
    $rows = [];
    foreach ($definitions as $key => $definition) {
        $oid = (string) ($definition['oid'] ?? '');
        if ($oid === '') {
            continue;
        }
        $error = null;
        $raw = app_snmp_session_call($session, 'get', $oid, $error);
        $value = app_snmp_clean_value($raw);
        $rows[] = [
            'key' => (string) $key,
            'label' => (string) ($definition['label'] ?? $key),
            'value' => $value,
            'oid' => $oid,
        ];
        if ($error !== null && ($error['message'] ?? '') !== '') {
            $errors[(string) $key] = $error + ['oid' => $oid];
        }
    }
    return $rows;
}

/** Build the common JSON contract consumed by the generic vendor diagnostics renderer. */
function app_snmp_vendor_detail_result(string $enterprise, string $mib, array $sections, array $errors, array $notes): array
{
    $available = 0;
    foreach ($sections as $section) {
        foreach (($section['rows'] ?? []) as $row) {
            if (($row['value'] ?? null) !== null && ($row['value'] ?? '') !== '') {
                $available++;
            }
        }
    }
    return [
        'enterprise_oid' => '1.3.6.1.4.1.' . $enterprise,
        'mib_name' => $mib,
        'read_only' => true,
        'sections' => $sections,
        'errors' => $errors,
        'notes' => $notes,
        'available_object_count' => $available,
    ];
}

/** Canon/imageRUNNER private page-counter diagnostics; no writes or job metadata. */
function app_snmp_collect_canon_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '1602', ['~\\bcanon\\b~i', '~imageforce~i', '~image[ -]?runner~i'])) {
        return null;
    }
    $errors = [];
    $sections = [];
    $c55xxOid = '.1.3.6.1.4.1.1602.1.11.1.3.1.4';
    $error = null;
    $c55xxRaw = app_snmp_session_call($session, 'walk', $c55xxOid, $error);
    $c55xx = app_snmp_walk_indexed(is_array($c55xxRaw) ? $c55xxRaw : [], $c55xxOid);
    if ($error !== null && ($error['message'] ?? '') !== '') {
        $errors['c55xx_counters'] = $error + ['oid' => $c55xxOid];
    }
    $c55xxLabels = [
        101 => 'Total 1 · todos los trabajos de impresión',
        108 => 'Total B/N 1 · todos los trabajos',
        112 => 'Total B/N · tamaño grande',
        113 => 'Total B/N · tamaño pequeño',
        122 => 'Total color / monocromo de color · tamaño grande',
        123 => 'Total color / monocromo de color · tamaño pequeño',
        201 => 'Copias · Copy (Total 1)',
        301 => 'Impresiones · Print (Total 1), excluye copias y trabajos recibidos',
        501 => 'Escaneos · Scan (Total 1)',
    ];
    if ($c55xx !== []) {
        $rows = [];
        foreach ($c55xx as $index => $value) {
            $code = (int) $index;
            $rows[] = [
                'label' => $c55xxLabels[$code] ?? ('Contador Canon · índice ' . $index . ' · semántica no confirmada'),
                'value' => app_snmp_clean_value($value),
                'oid' => $c55xxOid . '.' . $index,
            ];
        }
        $sections[] = ['label' => 'Tabla de contadores Canon C55xx', 'rows' => $rows];
    }

    // Read LPB even when C55xx is available. The telemetry mapper uses LPB only
    // to fill missing fields, but showing both tables makes the selected source
    // and any model-specific overlap auditable from the diagnostic output.
    $lpb = app_snmp_collect_readonly_table_columns($session, [
        'counter_type' => ['oid' => '.1.3.6.1.4.1.1602.1.11.2.1.1.2'],
        'counter_value' => ['oid' => '.1.3.6.1.4.1.1602.1.11.2.1.1.3'],
    ]);
    foreach ($lpb['errors'] as $key => $tableError) {
        $errors['lpb_' . $key] = $tableError;
    }
    if ($lpb['rows'] !== []) {
        $rows = [];
        foreach ($lpb['rows'] as $index => $values) {
            $type = app_snmp_clean_value($values['counter_type'] ?? null);
            $count = app_snmp_clean_value($values['counter_value'] ?? null);
            $rows[] = [
                'label' => 'Contador LPB · índice ' . $index . ($type !== null ? ' · tipo ' . $type : ''),
                'value' => $count,
                'oid' => '.1.3.6.1.4.1.1602.1.11.2.1.1.3.' . $index,
            ];
        }
        $sections[] = ['label' => 'Tabla Canon LPB · fuente complementaria', 'rows' => $rows];
    }
    return app_snmp_vendor_detail_result('1602', 'CANON-PRINTER-MIB / Canon private counters', $sections, $errors, [
        'La tabla C55xx y la tabla LPB se consultan por separado y se muestran ambas cuando publican filas. LPB solo completa métricas que no aportaron Printer-MIB/C55xx.',
        'En los modelos que siguen la tabla de contadores Canon documentada: 101=Total 1, 201=Copy Total 1, 301=Print Total 1 y 501=Scan Total 1. Los índices 112/113 son páginas B/N por tamaño y 122/123 son páginas color/monocromo de color por tamaño; no son subcontadores de copias.',
        'La disponibilidad y presentación de contadores puede variar por modelo, firmware y configuración del distribuidor. Los índices no documentados se muestran sin asignarlos a PrinterLog.',
        'No se suman categorías de copia, impresión y escaneo para fabricar un total. Printer-MIB conserva prioridad para el contador total cuando publica una unidad de páginas válida.',
        'No se consultan tablas de trabajos, usuarios ni nombres de documentos. Solo SNMP GET/WALK de lectura.',
    ]);
}

/** Kyocera private general identity/capability fields; all objects are read-only. */
function app_snmp_collect_kyocera_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '1347', ['~kyocera~i'])) {
        return null;
    }
    $errors = [];
    $rows = app_snmp_collect_vendor_scalar_rows($session, [
        'model_name' => ['oid' => '.1.3.6.1.4.1.1347.43.5.1.1.1.1', 'label' => 'Modelo informado por KYOCERA-Private-MIB'],
        'option_description' => ['oid' => '.1.3.6.1.4.1.1347.43.5.1.1.2.1', 'label' => 'Descripción de interfaz/opción instalada'],
        'kpdl_level' => ['oid' => '.1.3.6.1.4.1.1347.43.5.1.1.3.1', 'label' => 'Nivel de compatibilidad KPDL'],
        'built_in_bin_count' => ['oid' => '.1.3.6.1.4.1.1347.43.5.1.1.5.1', 'label' => 'Número de bandejas integradas'],
        'simm_slots_used' => ['oid' => '.1.3.6.1.4.1.1347.43.5.1.1.9.1', 'label' => 'Ranuras SIMM utilizadas'],
    ], $errors);
    $tables = app_snmp_collect_readonly_table_columns($session, [
        'mfp_counter' => ['oid' => '.1.3.6.1.4.1.1347.42.3.1.1.1.1'],
        'color_mode_counter' => ['oid' => '.1.3.6.1.4.1.1347.42.3.1.2.1.1'],
        'scan_counter' => ['oid' => '.1.3.6.1.4.1.1347.42.3.1.3.1.1'],
        'account_counter_item' => ['oid' => '.1.3.6.1.4.1.1347.42.1.1.1.3'],
        'account_media_ref' => ['oid' => '.1.3.6.1.4.1.1347.42.1.1.1.4'],
        'account_color_mode_ref' => ['oid' => '.1.3.6.1.4.1.1347.42.1.1.1.5'],
    ]);
    foreach ($tables['errors'] as $key => $tableError) {
        $errors['table_' . $key] = $tableError;
    }
    $tableRows = [];
    foreach ($tables['rows'] as $index => $values) {
        foreach ($values as $column => $value) {
            $tableRows[] = [
                'label' => 'KMCOMMON-MIB · ' . $column . ' · índice ' . $index,
                'value' => app_snmp_clean_value($value),
                'oid' => 'Tabla indexada · ' . $index,
            ];
        }
    }
    return app_snmp_vendor_detail_result('1347', 'KYOCERA-Private-MIB / KMCOMMON-MIB', [
        ['label' => 'Identidad y capacidades del dispositivo', 'rows' => $rows],
        ['label' => 'Contadores de función, color y escaneo (sin agregación automática)', 'rows' => $tableRows],
    ], $errors, [
        'Los objetos de identidad/capacidad proceden de kcprtGeneralEntry y se consultan con GET sobre instancias documentadas como read-only.',
        'Las tablas KMCOMMON-MIB de contadores MFP, colorMode, escaneo y referencias de conjunto por cuenta se leen como datos diagnósticos. Los índices pueden representar función, color, dispositivo o cuenta; no se agregan a PrinterLog sin interpretación inequívoca por modelo.',
        'Solo se consultan las columnas de lectura identificadas como RO: kmCounterItem, kmCounterMediaRef y kmCounterColorModeRef. No se consultan columnas de estado de fila ni operaciones de administración de cuentas.',
        'La disponibilidad de cada objeto depende del modelo, firmware y opciones instaladas.',
    ]);
}

/** Ricoh Private MIB counters and scanner state, strictly read-only. */
function app_snmp_collect_ricoh_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '367', ['~\\bricoh\\b~i', '~nashuatec~i', '~gestetner~i'])) {
        return null;
    }
    $errors = [];
    $counterRows = app_snmp_collect_vendor_scalar_rows($session, [
        'engine_total' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.19.1.0', 'label' => 'Contador de motor total Ricoh'],
        'engine_printer' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.19.2.0', 'label' => 'Contador de aplicación de impresión'],
        'engine_fax' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.19.3.0', 'label' => 'Contador de aplicación de fax'],
        'engine_copier' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.19.4.0', 'label' => 'Contador de aplicación de copia'],
        'scan_share_status' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.2.11.0', 'label' => 'Estado de escaneo a recurso compartido'],
        'scan_glass_status' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.2.12.0', 'label' => 'Estado de escaneo desde cristal'],
        'scan_error_status' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.2.13.0', 'label' => 'Código de error de escáner'],
        'scan_current_function' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.2.14.0', 'label' => 'Función de escáner actual'],
    ], $errors);
    $table = app_snmp_collect_readonly_table_columns($session, [
        'counter_type' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.19.5.1.2'],
        'counter_value' => ['oid' => '.1.3.6.1.4.1.367.3.2.1.2.19.5.1.9'],
    ]);
    foreach ($table['errors'] as $key => $tableError) {
        $errors['counter_table_' . $key] = $tableError;
    }
    $tableRows = [];
    foreach ($table['rows'] as $index => $values) {
        $type = app_snmp_clean_value($values['counter_type'] ?? null);
        $value = app_snmp_clean_value($values['counter_value'] ?? null);
        $tableRows[] = [
            'label' => 'EngineCounterTable · índice ' . $index . ($type !== null ? ' · tipo ' . $type : ''),
            'value' => $value,
            'oid' => '.1.3.6.1.4.1.367.3.2.1.2.19.5.1.9.' . $index,
        ];
    }
    return app_snmp_vendor_detail_result('367', 'RicohPrivateMIB', [
        ['label' => 'Contadores y estado del escáner', 'rows' => $counterRows],
        ['label' => 'EngineCounterTable · valores asociados por índice', 'rows' => $tableRows],
    ], $errors, [
        'Los contadores de motor y de las aplicaciones printer/fax/copier se presentan como métricas independientes. No se suman porque las condiciones de conteo pueden variar por modelo.',
        'La tabla privada se muestra por tipo e índice. El mapeo de contadores a PrinterLog existente sigue siendo independiente y solo utiliza las categorías reconocidas.',
        'No se consultan contadores de trabajos, usuarios, nombres de documentos ni objetos modificables. Todas las operaciones son GET/WALK.',
    ]);
}

/** Konica Minolta / legacy Konica private counters. */
function app_snmp_collect_konica_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_is_konica_family($device)) {
        return null;
    }
    if (!app_snmp_konica_uses_18334_counter_tree($device)) {
        $objectId = app_snmp_normalize_oid((string) ($device['object_id'] ?? ''));
        $legacyEnterprise = str_starts_with($objectId, '1.3.6.1.4.1.2590') ? '2590' : '2364';
        return app_snmp_vendor_detail_result($legacyEnterprise, 'Konica/Minolta legacy identity', [
            ['label' => 'Contadores privados', 'rows' => []],
        ], [], [
            'El equipo se reconoce como una identidad histórica Konica/Minolta, pero no se consultan los OID de contadores 18334: no se confirmó que esa rama exista en este firmware legado.',
            'No se inventan equivalencias ni se intenta sustituir Printer-MIB. La lectura privada adicional queda pendiente de una MIB documentada para este modelo.',
        ]);
    }
    $errors = [];
    $rows = app_snmp_collect_vendor_scalar_rows($session, [
        'total' => ['oid' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.1.0', 'label' => 'Contador total Konica Minolta'],
        'duplex' => ['oid' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.3.0', 'label' => 'Contador total dúplex'],
        'originals' => ['oid' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.8.0', 'label' => 'Número de originales (no equivale necesariamente a archivos escaneados)'],
        'prints_total' => ['oid' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.9.0', 'label' => 'Contador de impresiones'],
        'copies_black' => ['oid' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.1.1', 'label' => 'Copias monocromáticas'],
        'copies_color' => ['oid' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.2.1', 'label' => 'Copias a color'],
        'prints_black' => ['oid' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.1.2', 'label' => 'Impresiones monocromáticas'],
        'prints_color' => ['oid' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.2.2', 'label' => 'Impresiones a color'],
    ], $errors);
    return app_snmp_vendor_detail_result('18334', 'KONICA-MINOLTA printer counter MIB', [
        ['label' => 'Contadores privados de copia e impresión', 'rows' => $rows],
    ], $errors, [
        'La rama 18334 cubre equipos Konica Minolta bizhub y algunos equipos Sindoh identificados con esa identidad. También se reconocen raíces históricas Konica 2364 y Minolta 2590, pero las hojas de contadores 18334 solo se consultan cuando el firmware publica esos OID.',
        'Las categorías total, dúplex, originales, copia e impresión se conservan separadas. Originales no se escribe como scanned y no se suman subtotales para inventar un total.',
        'Las referencias de contadores se han contrastado con implementaciones de monitorización; Konica Minolta no distribuye públicamente su MIB completa a todos los clientes, por lo que la respuesta real sigue dependiendo del modelo.',
    ]);
}

/** Brother network-printer MIB state, toner status, ROM and counters. */
function app_snmp_collect_brother_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '2435', ['~brother~i'])) {
        return null;
    }
    $errors = [];
    $scalarRows = app_snmp_collect_vendor_scalar_rows($session, [
        'jam_place' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.1.1.2.9.0', 'label' => 'Ubicación del atasco (0 sin atasco; 1 bandejas; 2 interior; 3 parte trasera; 4 dúplex)'],
        'toner_black' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.1.1.2.10.1.0', 'label' => 'Estado de tóner negro (0 normal; 1 bajo; 2 sin cartucho; 3 vacío)'],
        'toner_cyan' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.1.1.2.10.2.0', 'label' => 'Estado de tóner cian (0 normal; 1 bajo; 2 sin cartucho; 3 vacío)'],
        'toner_magenta' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.1.1.2.10.3.0', 'label' => 'Estado de tóner magenta (0 normal; 1 bajo; 2 sin cartucho; 3 vacío)'],
        'toner_yellow' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.1.1.2.10.4.0', 'label' => 'Estado de tóner amarillo (0 normal; 1 bajo; 2 sin cartucho; 3 vacío)'],
        'ieee1284_id' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.1.1.7.0', 'label' => 'Identificador IEEE 1284'],
        'serial_informational' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.1.0', 'label' => 'Serie Brother privada (solo informativa; no sustituye Printer-MIB)'],
        'counter_blob' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.10.0', 'label' => 'Cadena de contadores Brother (formato propietario sin decodificación genérica)'],
        'rom_version' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.17.0', 'label' => 'Versión ROM/firmware Brother'],
        'coverage' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.18.0', 'label' => 'Información de cobertura publicada'],
        'estimated_pages_remaining' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.19.0', 'label' => 'Páginas estimadas restantes (Counter32)'],
        'replace_count' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.20.0', 'label' => 'Información de reemplazos de consumible'],
        'jam_count' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.21.0', 'label' => 'Información acumulada de atascos'],
    ], $errors);
    $functionTables = app_snmp_collect_readonly_table_columns($session, [
        'function_type' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.52.21.1.2'],
        'function_counter' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.52.21.1.3'],
    ]);
    foreach ($functionTables['errors'] as $key => $tableError) {
        $errors['function_' . $key] = $tableError;
    }
    $functionLabels = [1 => 'Impresión total', 2 => 'Fax total', 3 => 'Copias total', 4 => 'Copias color', 5 => 'Impresiones color', 6 => 'Fax color', 7 => 'Impresiones monocromáticas', 8 => 'Fax monocromático', 9 => 'Copias monocromáticas'];
    $functionRows = [];
    foreach ($functionTables['rows'] as $index => $values) {
        $type = app_snmp_integer($values['function_type'] ?? null);
        $functionRows[] = [
            'label' => ($functionLabels[$type ?? 0] ?? 'Función Brother') . ' · índice ' . $index . ' · tipo ' . (string) ($type ?? 'no disponible'),
            'value' => app_snmp_clean_value($values['function_counter'] ?? null),
            'oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.52.21.1.3.' . $index,
        ];
    }
    $scanTables = app_snmp_collect_readonly_table_columns($session, [
        'scan_type' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.54.2.2.1.2'],
        'scan_counter' => ['oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.54.2.2.1.3'],
    ]);
    foreach ($scanTables['errors'] as $key => $tableError) {
        $errors['scan_' . $key] = $tableError;
    }
    $scanLabels = [1 => 'Escaneo ADF', 2 => 'Escaneo desde cristal', 3 => 'Escaneo ADF dúplex'];
    $scanRows = [];
    foreach ($scanTables['rows'] as $index => $values) {
        $type = app_snmp_integer($values['scan_type'] ?? null);
        $scanRows[] = [
            'label' => ($scanLabels[$type ?? 0] ?? 'Origen de escaneo') . ' · índice ' . $index . ' · tipo ' . (string) ($type ?? 'no disponible'),
            'value' => app_snmp_clean_value($values['scan_counter'] ?? null),
            'oid' => '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.54.2.2.1.3.' . $index,
        ];
    }
    return app_snmp_vendor_detail_result('2435', 'BROTHER-MIB', [
        ['label' => 'Estado, consumibles e identificación', 'rows' => $scalarRows],
        ['label' => 'Contadores por función (tipo y contador unidos por índice)', 'rows' => $functionRows],
        ['label' => 'Contadores de escaneo por origen', 'rows' => $scanRows],
    ], $errors, [
        'El estado de atasco y los estados de tóner son códigos de enumeración; no son porcentajes. Printer-MIB sigue siendo la fuente de niveles porcentuales cuando sus unidades/capacidades son válidas.',
        'La tabla brPrintPagesFuncType/brPrintPagesFuncCounter permite clasificar impresión, copia y fax por enumeración documentada. Fax color/monocromático permanece en diagnóstico porque GLPI solo dispone de un campo faxed.',
        'La tabla brScanCountType/brScanCountCounter distingue ADF, cristal y ADF dúplex. Sus índices se muestran por separado y no se suman ni se envían a scanned porque pueden representar solapamientos o unidades distintas entre firmware.',
        'brInfoCounter es un bloque OCTET STRING propietario: se conserva en bruto y no se divide en contadores ficticios sin conocer la variante de firmware/modelo.',
        'La serie Brother privada y el IEEE 1284 ID son informativos. No reemplazan el número de serie validado de Printer-MIB para localizar activos GLPI.',
        'No se consultan columnas marcadas read-write, objetos de borrado/reinicio, configuración inalámbrica, agendas, LDAP ni datos de trabajos/usuarios.',
    ]);
}

/** Pantum printer extension telemetry, preserving global vs current-toner counters. */
function app_snmp_collect_pantum_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '40093', ['~pantum~i'])) {
        return null;
    }
    $errors = [];
    $rows = app_snmp_collect_vendor_scalar_rows($session, [
        'global_pages' => ['oid' => '.1.3.6.1.4.1.40093.10.3.1.1', 'label' => 'Contador global acumulado de páginas'],
        'current_toner_pages' => ['oid' => '.1.3.6.1.4.1.40093.1.1.3.10', 'label' => 'Páginas impresas con el tóner actualmente instalado (se reinicia al reemplazarlo)'],
        'toner_remaining_percent' => ['oid' => '.1.3.6.1.4.1.40093.6.3.1', 'label' => 'Nivel restante de tóner (%)'],
        'toner_theoretical_yield' => ['oid' => '.1.3.6.1.4.1.40093.10.1.5.2.1.4.4', 'label' => 'Rendimiento teórico estimado del tóner (páginas)'],
        'toner_model' => ['oid' => '.1.3.6.1.4.1.40093.10.1.5.2.1.5.4', 'label' => 'Modelo/referencia de tóner instalado'],
        'drum_remaining_percent' => ['oid' => '.1.3.6.1.4.1.40093.8.1.4', 'label' => 'Nivel restante del tambor (%)'],
        'drum_model' => ['oid' => '.1.3.6.1.4.1.40093.8.1.3', 'label' => 'Modelo/referencia de tambor instalado'],
    ], $errors);
    return app_snmp_vendor_detail_result('40093', 'PANTUM-PRINTER-MIB', [
        ['label' => 'Contadores y consumibles Pantum', 'rows' => $rows],
    ], $errors, [
        'El contador global de páginas es distinto de las páginas del tóner actualmente instalado. Solo el contador global se considera alternativa al total cuando Printer-MIB no publica uno válido.',
        'Tóner/tambor se muestran en bruto; porcentajes y referencias no se traducen a propiedades GLPI si el firmware no confirma su semántica y unidad.',
        'Los OID disponibles varían entre familias y firmware. No se asignan los índices no verificados de la antigua tabla Pantum a dúplex, copias o impresiones.',
    ]);
}

/** Sharp private mono/color counter diagnostics. Mixed mode is display-only. */
function app_snmp_collect_sharp_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '2385', ['~\bsharp\b~i'])) {
        return null;
    }
    $errors = [];
    $rows = app_snmp_collect_vendor_scalar_rows($session, [
        'mono_pages' => ['oid' => '.1.3.6.1.4.1.2385.1.1.19.2.1.3.5.4.61', 'label' => 'Contador de páginas monocromáticas Sharp'],
        'color_pages' => ['oid' => '.1.3.6.1.4.1.2385.1.1.19.2.1.3.5.4.63', 'label' => 'Contador de páginas a color Sharp'],
        'mixed_leaf' => ['oid' => '.1.3.6.1.4.1.2385.1.1.19.2.1.3.5.4.75', 'label' => 'Contador de modo mixto (solo diagnóstico; no sumar)'],
    ], $errors);
    return app_snmp_vendor_detail_result('2385', 'SHARP-PRINTER-MIB / private counters', [
        ['label' => 'Contadores privados Sharp', 'rows' => $rows],
    ], $errors, [
        'Los contadores mono y color se mapean a los campos nativos bw_pages y color_pages cuando el equipo publica enteros válidos.',
        'El contador mixed leaf se conserva para diagnóstico y no se suma a mono/color ni se usa como total porque puede solaparse con ambos.',
        'La rama privada depende del modelo/firmware. Printer-MIB estándar conserva prioridad para el contador total y consumibles.',
        'Solo se consultan objetos SNMP GET de lectura; no se ejecutan SET ni acciones de mantenimiento.',
    ]);
}

/** Epson support is intentionally based on standard MIBs until a safe private OID set is confirmed per model. */
function app_snmp_collect_epson_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '1248', ['~epson~i', '~ecotank~i', '~workforce~i'])) {
        return null;
    }
    $description = trim((string) ($device['description'] ?? ''));
    $printerName = trim((string) ($device['snmp_printer_name'] ?? ''));
    return app_snmp_vendor_detail_result('1248', 'EPSON standard MIB profile', [
        ['label' => 'Identidad SNMP estándar', 'rows' => [
            ['label' => 'sysDescr', 'value' => $description !== '' ? $description : null, 'oid' => '.1.3.6.1.2.1.1.1.0'],
            ['label' => 'Printer name', 'value' => $printerName !== '' ? $printerName : null, 'oid' => '.1.3.6.1.2.1.1.5.0'],
        ]],
    ], [], [
        'No se ejecutan comandos privados de Epson ligados a EEPROM ni procedimientos de servicio/reset: su disponibilidad y comportamiento varían por modelo y pueden incluir operaciones no apropiadas para supervisión de solo lectura.',
        'La supervisión Epson utiliza Printer-MIB, MIB-II y Host Resources cuando el modelo/firmware los publica. El contador total y los consumibles estándar se procesan mediante los adaptadores comunes.',
        'No se inventan contadores mono/color, estado de tinta ni datos de mantenimiento cuando el agente SNMP no los expone con semántica documentada.',
    ]);
}

/** OKI DATA private MIB telemetry; only documented read-only usage/supply columns are queried. */
function app_snmp_collect_oki_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '2001', ['~\boki\b~i', '~okidata~i'])) {
        return null;
    }
    $errors = [];
    $usage = app_snmp_collect_readonly_table_columns($session, [
        'unit_counter' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.1.1.1.3'],
        'unit_lifetime_counter' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.1.1.1.4'],
    ]);
    $supplies = app_snmp_collect_readonly_table_columns($session, [
        'toner_description' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.3.1.2'],
        'toner_current' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.3.1.3'],
        'toner_maximum' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.3.1.4'],
        'toner_unit' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.3.1.5'],
        'drum_current' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.4.1.3'],
        'drum_maximum' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.4.1.4'],
        'belt_current' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.5.1.3'],
        'belt_maximum' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.5.1.4'],
        'fuser_current' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.6.1.3'],
        'fuser_maximum' => ['oid' => '.1.3.6.1.4.1.2001.1.1.1.1.100.6.1.4'],
    ]);
    foreach ($usage['errors'] as $key => $error) {
        $errors['usage_' . $key] = $error;
    }
    foreach ($supplies['errors'] as $key => $error) {
        $errors['supplies_' . $key] = $error;
    }
    $usageRows = [];
    foreach ($usage['rows'] as $index => $values) {
        foreach ($values as $key => $value) {
            $usageRows[] = ['label' => 'Unidad de impresora · ' . $key . ' · índice ' . $index, 'value' => app_snmp_clean_value($value), 'oid' => 'Tabla usagePrinterUnit · ' . $index];
        }
    }
    $supplyRows = [];
    foreach ($supplies['rows'] as $index => $values) {
        foreach ($values as $key => $value) {
            $supplyRows[] = [
                'key' => (string) $key,
                'index' => (string) $index,
                'label' => 'Suministro · ' . $key . ' · índice ' . $index,
                'value' => app_snmp_clean_value($value),
                'oid' => 'Tabla OKIDATA-MIB · ' . $index,
            ];
        }
    }
    return app_snmp_vendor_detail_result('2001', 'OKIDATA-MIB', [
        ['label' => 'Contadores de unidad (DisplayString; no sumar índices)', 'rows' => $usageRows],
        ['label' => 'Tóner, tambor, banda y fusor (valores nativos)', 'rows' => $supplyRows],
    ], $errors, [
        'usagePrinterUnitCounterLife es DisplayString: solo se sincroniza como total cuando existe exactamente una instancia y su contenido es un entero sin formato. Valores con unidades/texto permanecen en diagnóstico.',
        'Los campos current, maximum y unit de OKI se conservan en Printer_CartridgeInfo como valores descriptivos; solo se convierten a porcentaje cuando la unidad dice explícitamente percent/%. No se calcula porcentaje por simple división de DisplayString.',
        'Todas las columnas consultadas son de lectura. No se consultan acciones de reset, estado de fila ni opciones de configuración.',
    ]);
}

/** Read-only HP LaserJet Common MIB diagnostics. Never reads job names or RW objects. */
function app_snmp_collect_hp_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '11', ['~\\bhp\\b~i', '~hewlett[ -]?packard~i', '~laserjet~i'])) {
        return null;
    }

    $errors = [];
    $scalarDefinitions = [
        'status_display' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.3.0', 'label' => 'Mensaje de estado HP'],
        'status_source' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.5.0', 'label' => 'Origen del estado HP'],
        'paper_status' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.6.0', 'label' => 'Estado del papel HP'],
        'status_id' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.7.0', 'label' => 'Identificador de estado HP'],
        'line_state' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.1.0', 'label' => 'Estado en línea'],
        'paper_state' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.2.0', 'label' => 'Estado de papel'],
        'intervention_state' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.3.0', 'label' => 'Intervención requerida'],
        'peripheral_error' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.6.0', 'label' => 'Error del periférico'],
        'paper_out' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.8.0', 'label' => 'Papel agotado'],
        'paper_jam' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.9.0', 'label' => 'Atasco de papel'],
        'toner_low' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.10.0', 'label' => 'Tóner bajo'],
        'door_open' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.17.0', 'label' => 'Puerta abierta'],
        'printing' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.18.0', 'label' => 'Impresión activa'],
        'paper_output' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.1.1.2.19.0', 'label' => 'Estado de salida de papel'],
    ];
    $scalars = [];
    foreach ($scalarDefinitions as $key => $definition) {
        $error = null;
        $raw = app_snmp_session_call($session, 'get', $definition['oid'], $error);
        $scalars[$key] = [
            'label' => $definition['label'],
            'oid' => $definition['oid'],
            'value' => app_snmp_clean_value($raw),
        ];
        if ($error !== null && ($error['message'] ?? '') !== '') {
            $errors['scalar_' . $key] = $error + ['oid' => $definition['oid']];
        }
    }

    // HP LaserJet Common MIB page-mode counters. Read-only table columns;
    // retained as separate diagnostics and never summed into total_pages.
    $counterDefinitions = [
        'printed_media_simplex' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.1.1.1', 'label' => 'Medios impresos simplex'],
        'printed_media_duplex' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.1.1.3', 'label' => 'Medios impresos dúplex'],
        'color_simplex' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.3.1.1', 'label' => 'Páginas color simplex'],
        'color_duplex' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.3.1.3', 'label' => 'Páginas color dúplex'],
        'color_total' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.3.1.5', 'label' => 'Páginas color (total de categoría)'],
        'mode_mono' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.4.1.1', 'label' => 'Contador modo monocromo'],
        'mode_color' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.4.1.3', 'label' => 'Contador modo color'],
        'mode_total' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.4.1.5', 'label' => 'Contador modo total'],
    ];
    $counterColumns = [];
    foreach ($counterDefinitions as $key => $definition) {
        $counterColumns[$key] = ['oid' => $definition['oid']];
    }
    $counterTable = app_snmp_collect_readonly_table_columns($session, $counterColumns);
    $counterRows = [];
    foreach ($counterTable['rows'] as $index => $values) {
        $row = ['index' => $index, 'values' => []];
        foreach ($counterDefinitions as $key => $definition) {
            if (array_key_exists($key, $values)) {
                $row['values'][] = [
                    'key' => $key,
                    'label' => $definition['label'],
                    'value' => app_snmp_clean_value($values[$key]),
                    'oid' => $definition['oid'] . '.' . $index,
                ];
            }
        }
        $counterRows[] = $row;
    }
    $errors['counter_tables'] = $counterTable['errors'];
    if ($errors['counter_tables'] === []) {
        unset($errors['counter_tables']);
    }

    // Scanner totals and maintenance information are read-only. Query only
    // the documented count/identity columns, never configuration/charge objects.
    $scannerDefinitions = [
        'scanner_serial' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.18', 'label' => 'Serie del accesorio de escáner'],
        'scanner_model' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.19', 'label' => 'Modelo del accesorio de escáner'],
        'adf_sheet_count' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.20', 'label' => 'Hojas procesadas por ADF'],
        'flatbed_scan_count' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.21', 'label' => 'Escaneos desde cristal'],
        'scanner_cleaning_interval' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.22', 'label' => 'Intervalo de limpieza del escáner'],
        'scanner_cleaning_count' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.23', 'label' => 'Limpiezas de escáner registradas'],
        'scanner_maintenance_interval' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.24', 'label' => 'Intervalo de mantenimiento del escáner'],
        'scanner_maintenance_count' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.25', 'label' => 'Mantenimientos de escáner registrados'],
        'accessory_total_copy_pages' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.2.2.1.63', 'label' => 'Páginas de copia del accesorio'],
    ];
    $scanner = [];
    foreach ($scannerDefinitions as $key => $definition) {
        $error = null;
        $rawRows = app_snmp_session_call($session, 'walk', $definition['oid'], $error);
        $indexed = app_snmp_walk_indexed(is_array($rawRows) ? $rawRows : [], $definition['oid']);
        $scanner[$key] = [
            'label' => $definition['label'],
            'oid' => $definition['oid'],
            'rows' => array_map(static fn ($value, $index): array => ['index' => (string) $index, 'value' => app_snmp_clean_value($value)], $indexed, array_keys($indexed)),
        ];
        if ($error !== null && ($error['message'] ?? '') !== '') {
            $errors['scanner_' . $key] = $error + ['oid' => $definition['oid']];
        }
    }

    $scannerCounterColumns = [
        'scanned_media_simplex' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.2.1.1'],
        'scanned_media_duplex' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.1.16.2.1.3'],
    ];
    $scannerCounterTable = app_snmp_collect_readonly_table_columns($session, $scannerCounterColumns);
    $scanner['page_counter_rows'] = $scannerCounterTable['rows'];
    if ($scannerCounterTable['errors'] !== []) {
        $errors['scanner_counter_tables'] = $scannerCounterTable['errors'];
    }

    // Consumable usage information: these objects describe the installed
    // supply, its remaining life, estimated yield and pages on that supply.
    // Read only the explicitly documented columns.
    $supplyDefinitions = [
        'remaining_life' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.5.1.1', 'label' => 'Vida restante del consumible'],
        'remaining_life_unit' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.5.1.2', 'label' => 'Unidad de vida restante'],
        'estimated_page_yield' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.5.1.4', 'label' => 'Rendimiento estimado del consumible'],
        'estimated_page_yield_unit' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.5.1.5', 'label' => 'Unidad del rendimiento estimado'],
        'supply_state' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.7', 'label' => 'Estado del consumible'],
        'pages_on_supply' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.11', 'label' => 'Páginas impresas con el consumible'],
        'kilo_pixels_on_supply' => ['oid' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.10.15', 'label' => 'Kilo-píxeles acumulados del consumible'],
    ];
    $supply = [];
    foreach ($supplyDefinitions as $key => $definition) {
        $error = null;
        $rawRows = app_snmp_session_call($session, 'walk', $definition['oid'], $error);
        $indexed = app_snmp_walk_indexed(is_array($rawRows) ? $rawRows : [], $definition['oid']);
        $supply[$key] = [
            'label' => $definition['label'],
            'oid' => $definition['oid'],
            'rows' => array_map(static fn ($value, $index): array => ['index' => (string) $index, 'value' => app_snmp_clean_value($value)], $indexed, array_keys($indexed)),
        ];
        if ($error !== null && ($error['message'] ?? '') !== '') {
            $errors['supply_' . $key] = $error + ['oid' => $definition['oid']];
        }
    }

    $available = 0;
    foreach ($scalars as $value) {
        if (($value['value'] ?? null) !== null) $available++;
    }
    foreach ($counterRows as $row) {
        $available += count($row['values'] ?? []);
    }
    foreach ($scanner as $key => $item) {
        if ($key === 'page_counter_rows') {
            foreach ((array) $item as $row) $available += count((array) $row);
            continue;
        }
        $available += count($item['rows'] ?? []);
    }
    foreach ($supply as $item) {
        $available += count($item['rows'] ?? []);
    }
    return [
        'enterprise_oid' => '1.3.6.1.4.1.11',
        'mib_name' => 'HP-LASERJET-COMMON-MIB',
        'read_only' => true,
        'scalars' => $scalars,
        'page_counters' => $counterRows,
        'scanner' => $scanner,
        'supplies' => $supply,
        'errors' => $errors,
        'available_object_count' => $available,
        'notes' => [
            'Solo se consultan objetos GET/WALK documentados como de lectura. No se consultan gdStatusJobName, ajustes de escaneo, cargos, umbrales ni objetos de escritura.',
            'Los contadores simplex, dúplex, color, escáner y consumible se muestran de forma independiente; no se suman ni reemplazan el contador acumulado estándar.',
            'Las páginas ADF/cristal y las métricas de accesorios son diagnósticos; no se agregan a PrinterLog sin semántica confirmada para el modelo y firmware.',
            'Printer-MIB sigue siendo la fuente principal para el total y los niveles de consumibles ya publicados por el equipo.',
        ],
    ];
}

/** Read-only Samsung printer extension MIB diagnostics; never queries reset/RW columns. */
function app_snmp_collect_samsung_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '236', ['~\\bsamsung\\b~i'])) {
        return null;
    }
    $errors = [];
    $componentDefinitions = [
        'drum' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.1.1.0', 'label' => 'Contador del tambor'],
        'transfer' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.1.3.0', 'label' => 'Contador de transferencia'],
        'fuser' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.1.5.0', 'label' => 'Contador del fusor'],
        'roller' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.1.7.0', 'label' => 'Contador de rodillos'],
        'pickup_mp' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.1.9.0', 'label' => 'Contador de recogida bandeja multipropósito'],
        'pickup_tray1' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.1.11.0', 'label' => 'Contador de recogida bandeja 1'],
        'pickup_tray2' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.1.13.0', 'label' => 'Contador de recogida bandeja 2'],
    ];
    $components = [];
    foreach ($componentDefinitions as $key => $definition) {
        $error = null;
        $raw = app_snmp_session_call($session, 'get', $definition['oid'], $error);
        $value = app_snmp_integer($raw);
        $components[$key] = [
            'label' => $definition['label'],
            'oid' => $definition['oid'],
            'value' => $value !== null && $value >= 0 ? $value : null,
        ];
        if ($error !== null && ($error['message'] ?? '') !== '') {
            $errors['component_' . $key] = $error + ['oid' => $definition['oid']];
        }
    }

    // scmPrtCountTable columns are joined by row index. Column 7 (resolution)
    // is marked read-write in the published MIB and is deliberately excluded.
    $tableColumns = [
        'device_type' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.2'],
        'counter_type' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.3'],
        'media_size' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.4'],
        'colorant' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.5'],
        'duplex' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.6'],
        'unit' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.8'],
        'value' => ['oid' => '.1.3.6.1.4.1.236.11.5.11.55.20.2.1.9'],
    ];
    $table = app_snmp_collect_readonly_table_columns($session, $tableColumns);
    $errors['counter_table'] = $table['errors'];
    if ($errors['counter_table'] === []) unset($errors['counter_table']);
    $rows = [];
    foreach ($table['rows'] as $index => $values) {
        $rows[] = ['index' => (string) $index, 'values' => array_map(static fn ($key, $value): array => [
            'key' => (string) $key,
            'value' => app_snmp_clean_value($value),
        ], array_keys($values), array_values($values))];
    }
    $available = count(array_filter($components, static fn (array $item): bool => $item['value'] !== null)) + count($rows);
    return [
        'enterprise_oid' => '1.3.6.1.4.1.236',
        'mib_name' => 'SAMSUNG-PRINTER-EXT-MIB',
        'read_only' => true,
        'component_counters' => $components,
        'counter_rows' => $rows,
        'available_object_count' => $available,
        'errors' => $errors,
        'notes' => [
            'Se consultan contadores acumulados de componentes (tambor, transferencia, fusor y rodillos) como diagnóstico; no representan páginas impresas y no se envían a PrinterLog.',
            'scmPrtCountTable se muestra en bruto con su índice y metadatos. No se interpreta como total, copia o escaneo sin confirmar los enums del modelo.',
            'No se consultan columnas de resolución marcadas read-write ni objetos de restablecimiento de vida útil; no se ejecutan SNMP SET.',
        ],
    ];
}

/** Read-only Xerox Host Resources / Printer extension diagnostics. */
function app_snmp_collect_xerox_private_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '253', ['~\\bxerox\\b~i'])) {
        return null;
    }
    $errors = [];
    // This is column 6 of xcmPrtBaseTable, whose only conforming row has
    // index 1. WALK the column and select that row; it is not a scalar OID.
    $supportOid = '.1.3.6.1.4.1.253.8.55.1.2.1.6';
    $supportError = null;
    $supportRows = app_snmp_session_call($session, 'walk', $supportOid, $supportError);
    $supportIndexed = app_snmp_walk_indexed(is_array($supportRows) ? $supportRows : [], $supportOid);
    $supportValue = $supportIndexed['1'] ?? null;
    $support = ['oid' => $supportOid . '.1', 'value' => app_snmp_clean_value($supportValue)];
    if ($supportError !== null && ($supportError['message'] ?? '') !== '') {
        $errors['printer_mib_support'] = $supportError + ['oid' => $supportOid];
    }

    $tableDefinitions = [
        'device_status' => [
            'name' => 'Xerox device status',
            'columns' => [
                'x_status' => ['oid' => '.1.3.6.1.4.1.253.8.53.3.2.1.5'],
                'conditions' => ['oid' => '.1.3.6.1.4.1.253.8.53.3.2.1.6'],
                'extended_conditions' => ['oid' => '.1.3.6.1.4.1.253.8.53.3.2.1.7'],
            ],
        ],
        'supplies' => [
            'name' => 'Xerox supplies metadata',
            'columns' => [
                'reference_oid' => ['oid' => '.1.3.6.1.4.1.253.8.53.20.1.1.2'],
                'type' => ['oid' => '.1.3.6.1.4.1.253.8.53.20.1.1.3'],
                'class' => ['oid' => '.1.3.6.1.4.1.253.8.53.20.1.1.4'],
                'description' => ['oid' => '.1.3.6.1.4.1.253.8.53.20.1.1.5'],
                'part_number' => ['oid' => '.1.3.6.1.4.1.253.8.53.20.1.1.6'],
            ],
        ],
        'alerts' => [
            'name' => 'Xerox device alerts',
            'columns' => [
                'severity' => ['oid' => '.1.3.6.1.4.1.253.8.53.17.2.1.3'],
                'training' => ['oid' => '.1.3.6.1.4.1.253.8.53.17.2.1.4'],
                'code_integer' => ['oid' => '.1.3.6.1.4.1.253.8.53.17.2.1.5'],
                'code_string' => ['oid' => '.1.3.6.1.4.1.253.8.53.17.2.1.6'],
                'description' => ['oid' => '.1.3.6.1.4.1.253.8.53.17.2.1.7'],
                'reference_oid' => ['oid' => '.1.3.6.1.4.1.253.8.53.17.2.1.8'],
                'date_time' => ['oid' => '.1.3.6.1.4.1.253.8.53.17.2.1.9'],
                'title' => ['oid' => '.1.3.6.1.4.1.253.8.53.17.2.1.10'],
                'help_reference' => ['oid' => '.1.3.6.1.4.1.253.8.53.17.2.1.11'],
            ],
        ],
    ];
    $tables = [];
    foreach ($tableDefinitions as $key => $definition) {
        $table = app_snmp_collect_readonly_table_columns($session, $definition['columns']);
        $tables[$key] = [
            'label' => $definition['name'],
            'rows' => array_map(static function ($index, $values): array {
                $normalized = [];
                foreach ($values as $field => $value) {
                    $normalized[(string) $field] = app_snmp_clean_value($value);
                }
                return ['index' => (string) $index, 'values' => $normalized];
            }, array_keys($table['rows']), array_values($table['rows'])),
        ];
        if ($table['errors'] !== []) {
            $errors[$key] = $table['errors'];
        }
    }

    $available = ($support['value'] !== null ? 1 : 0);
    foreach ($tables as $table) $available += count($table['rows']);
    return [
        'enterprise_oid' => '1.3.6.1.4.1.253',
        'mib_names' => ['XEROX-HOST-RESOURCES-EXT-MIB', 'XEROX-PRINTER-EXT-MIB'],
        'read_only' => true,
        'printer_mib_group_support' => $support,
        'tables' => $tables,
        'available_object_count' => $available,
        'errors' => $errors,
        'notes' => [
            'Solo se consultan columnas descriptivas y de estado publicadas como lectura. Se excluyen RowStatus y columnas de detalle marcadas read-write.',
            'Alertas y metadatos de consumibles son complementarios; los porcentajes de Printer-MIB estándar siguen siendo la fuente para niveles cuando están disponibles.',
            'No se consultan colas de trabajos, usuarios, nombres de documentos, configuración ni objetos SNMP SET.',
        ],
    ];
}


/** Collect only the page-counter OIDs that match the identified printer manufacturer. */
function app_snmp_collect_page_counters(SNMP $session, array $device, ?array $zebraDetails = null, ?array $lexmarkDetails = null, ?array &$mappingMetadata = null): array
{
    $scalars = [];
    $tables = [];
    $scalarOids = [];
    $mappingMetadata = [];

    if (app_snmp_vendor_matches($device, '11', ['~\bhp\b~i', '~hewlett[ -]?packard~i', '~laserjet~i'])) {
        $scalarOids += [
            'hp_total' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.2.5.0',
            'hp_color' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.2.7.0',
            'hp_duplex' => '.1.3.6.1.4.1.11.2.3.9.4.2.1.4.1.2.22.0',
        ];
    }
    if (app_snmp_vendor_matches($device, '1347', ['~kyocera~i'])) {
        $scalarOids += [
            'kyocera_total' => '.1.3.6.1.4.1.1347.43.10.1.1.12.1.1',
            'kyocera_bw_pages' => '.1.3.6.1.4.1.1347.42.2.2.1.1.3.1.1',
            'kyocera_color_pages' => '.1.3.6.1.4.1.1347.42.2.1.1.1.8.1.1',
            'kyocera_scanned' => '.1.3.6.1.4.1.1347.46.10.1.1.5.3',
            'kyocera_prints' => '.1.3.6.1.4.1.1347.42.3.1.1.1.1.1',
            'kyocera_bw_prints' => '.1.3.6.1.4.1.1347.42.3.1.2.1.1.1.1',
            'kyocera_color_prints' => '.1.3.6.1.4.1.1347.42.3.1.2.1.1.1.3',
            'kyocera_copies' => '.1.3.6.1.4.1.1347.42.3.1.1.1.1.2',
            'kyocera_bw_copies' => '.1.3.6.1.4.1.1347.42.3.1.2.1.1.2.1',
            'kyocera_color_copies' => '.1.3.6.1.4.1.1347.42.3.1.2.1.1.2.3',
            'kyocera_faxed' => '.1.3.6.1.4.1.1347.42.3.1.1.1.1.4',
        ];
    }
    if (app_snmp_vendor_matches($device, '1602', ['~\bcanon\b~i', '~imageforce~i', '~image[ -]?runner~i'])) {
        $tables['canon_c55xx'] = '.1.3.6.1.4.1.1602.1.11.1.3.1.4';
        $tables['canon_lpb_types'] = '.1.3.6.1.4.1.1602.1.11.2.1.1.2';
        $tables['canon_lpb_counts'] = '.1.3.6.1.4.1.1602.1.11.2.1.1.3';
    }
    if (app_snmp_vendor_matches($device, '367', ['~\bricoh\b~i', '~\bnashuatec\b~i', '~\bgestetner\b~i'])) {
        $tables['ricoh_types'] = '.1.3.6.1.4.1.367.3.2.1.2.19.5.1.2';
        $tables['ricoh_values'] = '.1.3.6.1.4.1.367.3.2.1.2.19.5.1.9';
    }
    if (app_snmp_konica_uses_18334_counter_tree($device)) {
        $scalarOids += [
            'konica_total' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.1.0',
            'konica_duplex' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.3.0',
            'konica_bw_copies' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.1.1',
            'konica_bw_prints' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.1.2',
            'konica_color_copies' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.2.1',
            'konica_color_prints' => '.1.3.6.1.4.1.18334.1.1.1.5.7.2.1.5.2.2',
        ];
    }
    if (app_snmp_vendor_matches($device, '253', ['~xerox~i'])) {
        $scalarOids += [
            'xerox_prints' => '.1.3.6.1.4.1.253.8.53.13.2.1.6.1.20.1',
            'xerox_color_prints' => '.1.3.6.1.4.1.253.8.53.13.2.1.6.1.20.33',
            'xerox_bw_prints' => '.1.3.6.1.4.1.253.8.53.13.2.1.6.1.20.34',
            'xerox_color_copies' => '.1.3.6.1.4.1.253.8.53.13.2.1.6.11.20.25',
            'xerox_bw_copies' => '.1.3.6.1.4.1.253.8.53.13.2.1.6.11.20.3',
            'xerox_scan_email' => '.1.3.6.1.4.1.253.8.53.13.2.1.6.10.20.11',
            'xerox_scan_network' => '.1.3.6.1.4.1.253.8.53.13.2.1.6.10.20.12',
        ];
    }
    if (app_snmp_vendor_matches($device, '2385', ['~\bsharp\b~i'])) {
        $scalarOids += [
            'sharp_bw_pages' => '.1.3.6.1.4.1.2385.1.1.19.2.1.3.5.4.61',
            'sharp_color_pages' => '.1.3.6.1.4.1.2385.1.1.19.2.1.3.5.4.63',
            'sharp_mixed_pages' => '.1.3.6.1.4.1.2385.1.1.19.2.1.3.5.4.75',
        ];
    }
    if (app_snmp_vendor_matches($device, '2435', ['~brother~i'])) {
        $tables['brother_function_types'] = '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.52.21.1.2';
        $tables['brother_function_counts'] = '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.52.21.1.3';
    }
    if (app_snmp_vendor_matches($device, '2001', ['~\boki\b~i', '~okidata~i'])) {
        $tables['oki_total_life'] = '.1.3.6.1.4.1.2001.1.1.1.1.100.1.1.1.4';
    }
    if (app_snmp_vendor_matches($device, '40093', ['~pantum~i'])) {
        $scalarOids['pantum_total'] = '.1.3.6.1.4.1.40093.10.3.1.1';
    }


    // Reuse Lexmark private counters already queried for the diagnostic so
    // each OID is read only once per run.
    if (app_snmp_vendor_matches($device, '641', ['~\\blexmark\\b~i'])) {
        $lexmarkCounters = is_array($lexmarkDetails['counters'] ?? null) ? $lexmarkDetails['counters'] : [];
        foreach ([
            'total_pages' => 'lexmark_total',
            'monochrome_pages' => 'lexmark_bw_pages',
            'color_pages' => 'lexmark_color_pages',
        ] as $source => $target) {
            $value = $lexmarkCounters[$source]['value'] ?? null;
            if ($value !== null) {
                $scalars[$target] = $value;
            }
        }
    }

    foreach ($scalarOids as $name => $oid) {
        $error = null;
        $value = app_snmp_session_call($session, 'get', $oid, $error);
        if ($value !== null) {
            $scalars[$name] = $value;
        }
    }
    foreach ($tables as $name => $oid) {
        $error = null;
        $values = app_snmp_session_call($session, 'walk', $oid, $error);
        $tables[$name] = app_snmp_walk_indexed(is_array($values) ? $values : [], $oid);
    }

    // OKI's usagePrinterUnitCounterLife is a DisplayString in the MIB. Only
    // accept one unambiguous instance containing a plain non-negative integer;
    // do not parse formatted strings or combine multiple device-unit rows.
    if (app_snmp_vendor_matches($device, '2001', ['~\boki\b~i', '~okidata~i'])) {
        $okiRows = $tables['oki_total_life'] ?? [];
        if (!isset($scalars['pantum_total']) && count($okiRows) === 1) {
            $onlyValue = app_snmp_integer(reset($okiRows));
            if ($onlyValue !== null && $onlyValue >= 0) {
                $scalars['oki_total_life'] = $onlyValue;
                if (!isset($scalars['page_counter_total']) && !isset($device['page_counter']['value'])) {
                    // The mapper below preserves Printer-MIB as primary.
                }
            }
        }
    }

    // Preserve the raw Canon C55xx pair needed for one narrowly-scoped repair of
    // rows previously written by the old, incorrect 101=>copies mapping. The
    // sync layer may correct only a GLPI baseline where copies equalled total_pages
    // and the new Total 1 / Copy Total 1 readings match the current metrics.
    if (app_snmp_vendor_matches($device, '1602', ['~\bcanon\b~i', '~imageforce~i', '~image[ -]?runner~i'])) {
        $canonC55xx = $tables['canon_c55xx'] ?? [];
        $canonTotal1 = app_snmp_integer($canonC55xx[101] ?? null);
        $canonCopyTotal1 = app_snmp_integer($canonC55xx[201] ?? null);
        if ($canonTotal1 !== null && $canonCopyTotal1 !== null) {
            $mappingMetadata['canon_c55xx_reclassification'] = [
                'rule' => 'canon_c55xx_101_to_201',
                'enterprise_oid' => '1.3.6.1.4.1.1602',
                'sys_object_id' => trim((string) ($device['object_id'] ?? '')),
                'total_1' => $canonTotal1,
                'copy_total_1' => $canonCopyTotal1,
            ];
        }
    }

    // Reuse the Zebra odometer value already collected for the diagnostic panel.
    // This keeps one SNMP GET per Zebra scalar and preserves its original source.
    if (app_snmp_vendor_matches($device, '10642', ['~\bzebra\b~i'])) {
        $labelCount = $zebraDetails['objects']['total_labels']['value'] ?? null;
        if ($labelCount !== null && $labelCount !== '') {
            $scalars['zebra_total_labels'] = $labelCount;
        }
    }

    return app_snmp_map_page_counter_values($device, $scalars, $tables);
}

/**
 * Read-only Zebra enterprise-MIB diagnostics. Component serial numbers are
 * deliberately kept separate from the printer/chassis serial for GLPI matching.
 * Unsupported OIDs remain visible with their Net-SNMP error.
 *
 * @return array<string,mixed>|null
 */
function app_snmp_collect_zebra_details(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '10642', ['~\\bzebra\\b~i'])) {
        return null;
    }

    $definitions = [
        'model' => ['oid' => '.1.3.6.1.4.1.10642.1.1.0', 'label' => 'Modelo Zebra'],
        'firmware' => ['oid' => '.1.3.6.1.4.1.10642.1.2.0', 'label' => 'Firmware Zebra'],
        'plug_and_play' => ['oid' => '.1.3.6.1.4.1.10642.1.3.0', 'label' => 'Identificación Plug-and-Play Zebra'],
        'mib_version' => ['oid' => '.1.3.6.1.4.1.10642.1.6.0', 'label' => 'Versión de Zebra MIB'],
        'unique_id' => ['oid' => '.1.3.6.1.4.1.10642.1.9.0', 'label' => 'Identificador único Zebra (no validado como serie de impresora)'],
        'device_id_string' => ['oid' => '.1.3.6.1.4.1.10642.1.10.0', 'label' => 'Device ID Zebra'],
        'power_serial_candidate' => ['oid' => '.1.3.6.1.4.1.10642.2.3.27.0', 'label' => 'Serie candidata de impresora (zbrPowerSerialNumber; confirmar contra etiqueta física)'],
        'mlb_serial' => ['oid' => '.1.3.6.1.4.1.10642.21.1.0', 'label' => 'Serie de tarjeta lógica (MLB; no es la serie del equipo)'],
        'printhead_serial' => ['oid' => '.1.3.6.1.4.1.10642.21.13.0', 'label' => 'Serie del cabezal (componente; no es la serie del equipo)'],
        'total_labels' => ['oid' => '.1.3.6.1.4.1.10642.3.1.7.0', 'label' => 'Total histórico de etiquetas impresas'],
        'total_print_length' => ['oid' => '.1.3.6.1.4.1.10642.3.1.8.0', 'label' => 'Longitud histórica de medio impreso (unidad no normalizada)'],
        'ribbon_inserted' => ['oid' => '.1.3.6.1.4.1.10642.47.1.2.0', 'label' => 'Ribbon instalado'],
        'ribbon_part_number' => ['oid' => '.1.3.6.1.4.1.10642.47.1.3.0', 'label' => 'Número de parte del ribbon'],
        'ribbon_serial' => ['oid' => '.1.3.6.1.4.1.10642.47.1.4.0', 'label' => 'Serie del ribbon'],
        'ribbon_type' => ['oid' => '.1.3.6.1.4.1.10642.47.1.5.0', 'label' => 'Tipo de ribbon'],
        'ribbon_width_mm' => ['oid' => '.1.3.6.1.4.1.10642.47.1.6.0', 'label' => 'Ancho del ribbon (mm)'],
        'ribbon_capacity_m' => ['oid' => '.1.3.6.1.4.1.10642.47.1.7.0', 'label' => 'Capacidad original del ribbon (m)'],
        'ribbon_remaining_m' => ['oid' => '.1.3.6.1.4.1.10642.47.1.8.0', 'label' => 'Ribbon restante (m)'],
    ];

    $objects = [];
    foreach ($definitions as $key => $definition) {
        $error = null;
        $raw = app_snmp_session_call($session, 'get', $definition['oid'], $error);
        $objects[$key] = [
            'label' => $definition['label'],
            'oid' => $definition['oid'],
            'value' => app_snmp_clean_value($raw),
        ];
        if ($error !== null) {
            $objects[$key]['error'] = $error;
        }
    }

    // These tables describe label media, not toner; they are diagnostic-only.
    $mediaColumns = [
        'loaded' => '.1.3.6.1.4.1.10642.48.1.4.1.2',
        'part_number' => '.1.3.6.1.4.1.10642.48.1.4.1.3',
        'serial' => '.1.3.6.1.4.1.10642.48.1.4.1.4',
        'total_labels' => '.1.3.6.1.4.1.10642.48.1.4.1.9',
        'labels_remaining' => '.1.3.6.1.4.1.10642.48.1.4.1.10',
    ];
    $mediaRows = [];
    $mediaErrors = [];
    foreach ($mediaColumns as $field => $oid) {
        $error = null;
        $rows = app_snmp_session_call($session, 'walk', $oid, $error);
        $mediaRows[$field] = app_snmp_walk_indexed(is_array($rows) ? $rows : [], $oid);
        if ($error !== null) {
            $mediaErrors[$field] = $error;
        }
    }

    $loadedMedia = [];
    foreach ($mediaRows['loaded'] as $index => $loaded) {
        if (app_snmp_integer($loaded) !== 1) {
            continue;
        }
        $total = app_snmp_integer($mediaRows['total_labels'][$index] ?? null);
        $remaining = app_snmp_integer($mediaRows['labels_remaining'][$index] ?? null);
        $percent = null;
        if ($total !== null && $total > 0 && $remaining !== null && $remaining >= 0 && $remaining <= $total) {
            $percent = (int) round(($remaining / $total) * 100);
        }
        $loadedMedia[] = [
            'index' => (string) $index,
            'part_number' => app_snmp_clean_value($mediaRows['part_number'][$index] ?? null),
            'serial' => app_snmp_clean_value($mediaRows['serial'][$index] ?? null),
            'total_labels' => $total,
            'labels_remaining' => $remaining,
            'remaining_percentage' => $percent,
            'oids' => $mediaColumns,
        ];
    }

    $ribbonCapacity = app_snmp_integer($objects['ribbon_capacity_m']['value']);
    $ribbonRemaining = app_snmp_integer($objects['ribbon_remaining_m']['value']);
    $objects['ribbon_remaining_percentage'] = [
        'label' => 'Ribbon restante (%) calculado a partir de metros',
        'value' => ($ribbonCapacity !== null && $ribbonCapacity > 0 && $ribbonRemaining !== null
            && $ribbonRemaining >= 0 && $ribbonRemaining <= $ribbonCapacity)
            ? (int) round(($ribbonRemaining / $ribbonCapacity) * 100)
            : null,
        'oid' => $objects['ribbon_remaining_m']['oid'],
    ];

    // Zebra exposes MAC and IP addresses in parallel tables keyed by the
    // same interface index (1=external wired, 2=internal wired, 3=wireless).
    // Select an identity MAC only when one interface IP exactly matches the
    // address configured for this printer; never use an arbitrary first MAC.
    $networkColumns = [
        'interface_type' => '.1.3.6.1.4.1.10642.20.10.20.5.2.1.1',
        'mac_address' => '.1.3.6.1.4.1.10642.20.10.20.5.2.1.2',
        'ip_address' => '.1.3.6.1.4.1.10642.20.10.20.15.2.1.2',
    ];
    $networkRows = [];
    $networkErrors = [];
    foreach ($networkColumns as $field => $oid) {
        $error = null;
        $rows = app_snmp_session_call($session, 'walk', $oid, $error);
        $networkRows[$field] = app_snmp_walk_indexed(is_array($rows) ? $rows : [], $oid);
        if ($error !== null) {
            $networkErrors[$field] = $error;
        }
    }
    $interfaceLabels = [1 => 'Ethernet externo', 2 => 'Ethernet interno', 3 => 'Wi-Fi'];
    $interfaceIndexes = array_unique(array_merge(
        array_keys($networkRows['interface_type']),
        array_keys($networkRows['mac_address']),
        array_keys($networkRows['ip_address'])
    ));
    $networkInterfaces = [];
    $identityMatches = [];
    $targetIp = trim((string) ($device['ip_address'] ?? ''));
    foreach ($interfaceIndexes as $index) {
        $typeValue = app_snmp_integer($networkRows['interface_type'][$index] ?? null);
        $mac = app_normalize_mac_address($networkRows['mac_address'][$index] ?? null);
        $interfaceIp = app_snmp_clean_value($networkRows['ip_address'][$index] ?? null);
        $interface = [
            'index' => (string) $index,
            'type' => $typeValue,
            'type_label' => $interfaceLabels[$typeValue ?? 0] ?? 'Interfaz ' . (string) $index,
            'ip_address' => $interfaceIp,
            'mac_address' => $mac,
        ];
        $networkInterfaces[] = $interface;
        if ($targetIp !== '' && $interfaceIp === $targetIp && $mac !== null) {
            $identityMatches[] = $interface;
        }
    }
    $identityMac = count($identityMatches) === 1 ? $identityMatches[0]['mac_address'] : null;
    $identityInterface = count($identityMatches) === 1 ? $identityMatches[0] : null;

    $availableCount = 0;
    foreach ($objects as $object) {
        if (($object['value'] ?? null) !== null) {
            $availableCount++;
        }
    }

    return [
        'enterprise_oid' => '1.3.6.1.4.1.10642',
        'mib_root_oid' => '1.3.6.1.4.1.10642.100',
        'read_only' => true,
        'available_scalar_count' => $availableCount,
        'objects' => $objects,
        'loaded_media' => $loadedMedia,
        'media_errors' => $mediaErrors,
        'network_interfaces' => $networkInterfaces,
        'network_errors' => $networkErrors,
        'identity_mac' => $identityMac,
        'identity_interface' => $identityInterface,
        'identity_mac_status' => count($identityMatches) === 1
            ? 'matched_configured_ip'
            : (count($identityMatches) > 1 ? 'ambiguous_interface_ip' : 'no_exact_interface_ip_match'),
        'notes' => [
            'La MAC de identidad se selecciona únicamente de la interfaz cuya IP coincide exactamente con la IP configurada en SMNP Printer.',
            'La MAC se compara con el campo UUID del activo GLPI cuando falta número de serie; la aplicación nunca escribe ni modifica el UUID.',
            'El contador total de etiquetas se registra como prints; no se convierte a páginas.',
            'La serie candidata zbrPowerSerialNumber se muestra para cotejo físico; no se utiliza para validar ni actualizar GLPI automáticamente.',
            'Las series MLB y del cabezal identifican componentes, no el chasis de la impresora.',
            'Los datos de ribbon/medio se muestran como consumibles Zebra y no se escriben en los campos de porcentaje de tóner de GLPI.',
        ],
    ];
}

/** Decode the index used by RFC 4293 ipAddressTable (type, OCTET STRING length, address octets). */
function app_snmp_ip_address_from_ip_mib_index(string $suffix): ?string
{
    $parts = explode('.', trim($suffix, '.'));
    if (count($parts) < 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) {
        return null;
    }
    $type = (int) $parts[0];
    $length = (int) $parts[1];
    $octets = array_slice($parts, 2);
    $expectedLength = match ($type) {
        1 => 4,  // ipv4
        2 => 16, // ipv6
        default => 0, // zoned addresses are kept unavailable until scope handling is explicit
    };
    if ($expectedLength === 0 || $length !== $expectedLength || count($octets) !== $expectedLength) {
        return null;
    }
    $bytes = [];
    foreach ($octets as $octet) {
        if (!ctype_digit($octet) || (int) $octet < 0 || (int) $octet > 255) {
            return null;
        }
        $bytes[] = chr((int) $octet);
    }
    $address = inet_ntop(implode('', $bytes));
    return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false ? strtolower($address) : null;
}

/**
 * Collect interface IP/MAC details from standard MIB-II/IP-MIB and IF-MIB.
 *
 * ipAdEntIfIndex is indexed by the IPv4 address and points to ifIndex;
 * ifPhysAddress is indexed by that same ifIndex. The join is therefore
 * deterministic and does not guess that the first MAC belongs to the target.
 * Some printer agents hide one or both tables; those fields remain unavailable.
 *
 * @return array<string,mixed>
 */
function app_snmp_collect_standard_network_details(SNMP $session, array $device): array
{
    $columns = [
        'ip_if_index' => '.1.3.6.1.2.1.4.20.1.2', // legacy IPv4 ipAdEntIfIndex
        'ip_netmask' => '.1.3.6.1.2.1.4.20.1.3',
        'ip_address_if_index' => '.1.3.6.1.2.1.4.34.1.3', // RFC 4293 IP-version-neutral table
        'mac_address' => '.1.3.6.1.2.1.2.2.1.6',
        'description' => '.1.3.6.1.2.1.2.2.1.2',
        'interface_type' => '.1.3.6.1.2.1.2.2.1.3',
    ];
    $rows = [];
    $errors = [];
    foreach ($columns as $name => $oid) {
        $error = null;
        $response = app_snmp_session_call($session, 'walk', $oid, $error);
        $rows[$name] = app_snmp_walk_indexed(is_array($response) ? $response : [], $oid);
        if ($error !== null) {
            $errors[$name] = $error;
        }
    }

    /** @var array<string,list<array{ip:string,netmask:?string}>> $ipsByIfIndex */
    $ipsByIfIndex = [];
    foreach ($rows['ip_if_index'] as $ipSuffix => $rawIfIndex) {
        $ip = trim((string) $ipSuffix);
        $ifIndex = app_snmp_integer($rawIfIndex);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || $ifIndex === null || $ifIndex < 1) {
            continue;
        }
        $ipsByIfIndex[(string) $ifIndex][] = [
            'ip' => $ip,
            'netmask' => app_snmp_clean_value($rows['ip_netmask'][$ipSuffix] ?? null),
        ];
    }
    // RFC 4293's current ipAddressTable supports both IPv4 and IPv6. Merge
    // these entries with the legacy IPv4 table without duplicating an IP on
    // the same interface; its prefix/mask is intentionally left unavailable.
    foreach ($rows['ip_address_if_index'] as $addressSuffix => $rawIfIndex) {
        $ip = app_snmp_ip_address_from_ip_mib_index((string) $addressSuffix);
        $ifIndex = app_snmp_integer($rawIfIndex);
        if ($ip === null || $ifIndex === null || $ifIndex < 1) {
            continue;
        }
        $key = (string) $ifIndex;
        $alreadyPresent = false;
        foreach ($ipsByIfIndex[$key] ?? [] as $entryIndex => $entry) {
            if (($entry['ip'] ?? '') === $ip) {
                $alreadyPresent = true;
                break;
            }
        }
        if (!$alreadyPresent) {
            $ipsByIfIndex[$key][] = ['ip' => $ip, 'netmask' => null];
        }
    }

    $ifIndexes = array_unique(array_merge(
        array_keys($rows['mac_address']),
        array_keys($rows['description']),
        array_keys($rows['interface_type']),
        array_keys($ipsByIfIndex)
    ));
    $interfaces = [];
    $identityMatches = [];
    $targetIp = trim((string) ($device['ip_address'] ?? ''));
    foreach ($ifIndexes as $ifIndex) {
        $index = (string) $ifIndex;
        $mac = app_normalize_mac_address($rows['mac_address'][$index] ?? null);
        $description = app_snmp_clean_value($rows['description'][$index] ?? null);
        $type = app_snmp_integer($rows['interface_type'][$index] ?? null);
        $typeLabel = match ($type) {
            6 => 'Ethernet',
            71 => 'IEEE 802.11 Wi-Fi',
            24 => 'Software loopback',
            null => 'Tipo no publicado',
            default => 'Tipo de interfaz ' . $type,
        };
        $ipEntries = $ipsByIfIndex[$index] ?? [];
        if ($ipEntries === []) {
            $ipEntries = [['ip' => '', 'netmask' => null]];
        }
        foreach ($ipEntries as $ipEntry) {
            $interface = [
                'index' => $index,
                'type' => $type,
                'type_label' => $typeLabel,
                'description' => $description,
                'ip_address' => $ipEntry['ip'] !== '' ? $ipEntry['ip'] : null,
                'netmask' => $ipEntry['netmask'],
                'mac_address' => $mac,
            ];
            if ($mac !== null || $description !== null || $ipEntry['ip'] !== '') {
                $interfaces[] = $interface;
            }
            if ($targetIp !== '' && $ipEntry['ip'] === $targetIp && $mac !== null) {
                $identityMatches[] = $interface;
            }
        }
    }

    $identityMac = count($identityMatches) === 1 ? $identityMatches[0]['mac_address'] : null;
    $identityInterface = count($identityMatches) === 1 ? $identityMatches[0] : null;
    $hasTargetIp = false;
    foreach ($ipsByIfIndex as $ipEntries) {
        foreach ($ipEntries as $ipEntry) {
            if ($ipEntry['ip'] === $targetIp) {
                $hasTargetIp = true;
                break 2;
            }
        }
    }

    return [
        'source' => 'IF-MIB + MIB-II IP-MIB',
        'read_only' => true,
        'network_interfaces' => $interfaces,
        'network_errors' => $errors,
        'identity_mac' => $identityMac,
        'identity_interface' => $identityInterface,
        'identity_mac_status' => count($identityMatches) === 1
            ? 'matched_configured_ip'
            : (count($identityMatches) > 1
                ? 'ambiguous_interface_ip'
                : ($hasTargetIp ? 'matching_ip_without_mac' : 'no_exact_interface_ip_match')),
        'configured_ip' => $targetIp !== '' ? $targetIp : null,
    ];
}

/**
 * Select network information for the diagnostic and MAC/UUID identity.
 * Zebra's enterprise table is preferred when it gives an exact IP/MAC pair;
 * standard IF-MIB/IP-MIB is the general fallback for every other make/model.
 */
function app_snmp_collect_network_details(SNMP $session, array $device, ?array $zebraDetails = null): array
{
    $zebraInterfaces = is_array($zebraDetails['network_interfaces'] ?? null)
        ? $zebraDetails['network_interfaces']
        : [];
    $zebraMac = app_normalize_mac_address($zebraDetails['identity_mac'] ?? null);
    $zebraStatus = (string) ($zebraDetails['identity_mac_status'] ?? 'not_applicable');

    $standard = app_snmp_collect_standard_network_details($session, $device);
    $standardMac = app_normalize_mac_address($standard['identity_mac'] ?? null);
    if ($zebraMac !== null && $standardMac !== null && $zebraMac !== $standardMac) {
        return [
            'source' => 'Zebra enterprise MIB + IF-MIB/IP-MIB (conflict)',
            'read_only' => true,
            'network_interfaces' => array_merge($zebraInterfaces, $standard['network_interfaces'] ?? []),
            'network_errors' => array_merge($zebraDetails['network_errors'] ?? [], $standard['network_errors'] ?? []),
            'identity_mac' => null,
            'identity_interface' => null,
            'identity_mac_status' => 'conflicting_mac_sources',
            'configured_ip' => trim((string) ($device['ip_address'] ?? '')) ?: null,
        ];
    }

    if ($zebraMac !== null && $zebraStatus === 'matched_configured_ip') {
        $zebraNetwork = [
            'source' => 'Zebra enterprise MIB',
            'read_only' => true,
            'network_interfaces' => $zebraInterfaces,
            'network_errors' => is_array($zebraDetails['network_errors'] ?? null) ? $zebraDetails['network_errors'] : [],
            'identity_mac' => $zebraMac,
            'identity_interface' => $zebraDetails['identity_interface'] ?? null,
            'identity_mac_status' => $zebraStatus,
            'configured_ip' => trim((string) ($device['ip_address'] ?? '')) ?: null,
        ];
        if ($standardMac === $zebraMac) {
            $zebraNetwork['source'] = 'Zebra enterprise MIB + IF-MIB/IP-MIB (coinciden)';
        }
        return $zebraNetwork;
    }

    if ($standardMac !== null) {
        $standard['source'] = 'IF-MIB + MIB-II IP-MIB';
        return $standard;
    }

    // Keep Zebra's raw interface details visible if the standard tables are
    // unavailable, but do not use them for identity unless an exact match exists.
    if ($zebraInterfaces !== []) {
        return [
            'source' => 'Zebra enterprise MIB',
            'read_only' => true,
            'network_interfaces' => $zebraInterfaces,
            'network_errors' => array_merge($zebraDetails['network_errors'] ?? [], $standard['network_errors'] ?? []),
            'identity_mac' => $zebraMac,
            'identity_interface' => $zebraDetails['identity_interface'] ?? null,
            'identity_mac_status' => $zebraStatus,
            'configured_ip' => trim((string) ($device['ip_address'] ?? '')) ?: null,
        ];
    }

    return $standard;
}

/** Join a supply row to Printer-MIB's colorant table when the device publishes one. */
function app_snmp_supply_colorant_name(string $supplyIndex, ?int $colorantIndex, array $colorantValues): ?string
{
    if ($colorantIndex === null || $colorantIndex <= 0) {
        return null;
    }

    $parts = explode('.', $supplyIndex);
    if (count($parts) < 2 || !ctype_digit($parts[0])) {
        return null;
    }

    // Both tables are indexed by hrDeviceIndex first. The supply index's
    // final component is prtMarkerSuppliesIndex and must not be reused.
    $colorantRow = $parts[0] . '.' . $colorantIndex;
    return app_snmp_clean_value($colorantValues[$colorantRow] ?? null);
}

/** Return a human-readable interpretation of Printer-MIB supply level values. */
function app_snmp_supply_percentage(?int $level, ?int $maximum, ?int $unit = null): ?int
{
    if ($level === null || $level < 0) {
        return null;
    }

    // Printer-MIB unit 19 means that prtMarkerSuppliesLevel is already
    // expressed as a percentage. Preserve the agent's exact integer value;
    // do not derive a different number from the Remote UI's visual gauge.
    if ($unit === 19) {
        return max(0, min(100, $level));
    }

    if ($maximum === null || $maximum <= 0) {
        return null;
    }

    return max(0, min(100, (int) round(($level / $maximum) * 100)));
}

/** Explain whether the displayed percentage is reported or derived. */
function app_snmp_supply_percentage_method(?int $unit, ?int $maximum, ?int $level): ?string
{
    // Printer-MIB negative sentinel values (-1/-2/-3) are semantic states,
    // not quantities. Never label a percentage as reported/calculated when
    // the printer says the level is unknown or non-quantifiable.
    if ($level === null || $level < 0) {
        return null;
    }
    if ($unit === 19) {
        return 'reported';
    }

    return $maximum !== null && $maximum > 0 ? 'calculated' : null;
}

/**
 * Decode the Brother label-printer 32-byte status response.
 * The QL status OID returns the same byte layout as Brother's ESC/P status
 * request. Accept raw OCTET STRING bytes, Net-SNMP Hex-STRING text, or a
 * byte array supplied by a test/alternate SNMP transport.
 *
 * @return list<int>|null
 */
function app_snmp_brother_status_bytes(mixed $raw): ?array
{
    if (is_array($raw)) {
        if (count($raw) !== 32) {
            return null;
        }
        $bytes = array_values($raw);
        foreach ($bytes as $byte) {
            if (!is_int($byte) || $byte < 0 || $byte > 255) {
                return null;
            }
        }
        return $bytes;
    }
    if (!is_string($raw) || $raw === '') {
        return null;
    }

    // PHP SNMP can return an OCTET STRING as the original 32 binary bytes.
    // Check the exact length before trimming: leading/trailing NUL/space bytes
    // are part of this protocol payload and must never be discarded.
    if (strlen($raw) === 32) {
        return array_values(unpack('C*', $raw) ?: []);
    }

    $text = trim($raw);
    $text = preg_replace('/^(?:Hex-STRING|OCTET STRING|STRING)\s*:\s*/i', '', $text) ?? $text;
    $text = trim($text);
    if (str_starts_with(strtolower($text), '0x')) {
        $text = substr($text, 2);
    }

    if (preg_match('/^[0-9a-f]{64}$/i', $text) === 1) {
        $pairs = str_split($text, 2);
    } else {
        preg_match_all('/(?<![0-9a-f])([0-9a-f]{2})(?![0-9a-f])/i', $text, $matches);
        $pairs = $matches[1] ?? [];
    }
    if (count($pairs) !== 32) {
        return null;
    }

    return array_map(static fn (string $pair): int => hexdec($pair), $pairs);
}

/**
 * Interpret the Brother QL-family status response without inventing media
 * percentages or remaining-label counts.
 *
 * @return array<string,mixed>|null
 */
function app_snmp_parse_brother_label_status(mixed $raw): ?array
{
    $bytes = app_snmp_brother_status_bytes($raw);
    if ($bytes === null || array_slice($bytes, 0, 4) !== [0x80, 0x20, 0x42, 0x34]) {
        return null;
    }

    $modelCode = $bytes[4];
    $model = match ($modelCode) {
        0x39 => 'QL-810W',
        0x41 => 'QL-820NWB',
        default => null,
    };
    $mediaType = $bytes[11];
    [$mediaLabel, $mediaPresent] = match ($mediaType) {
        0x00 => ['Sin medio instalado', false],
        0x0A => ['Cinta continua', true],
        0x0B => ['Etiquetas troqueladas', true],
        default => ['Tipo de medio no reconocido (código ' . $mediaType . ')', null],
    };

    $errors = [];
    $errorInfo1 = $bytes[8];
    $errorInfo2 = $bytes[9];
    if (($errorInfo1 & 0x04) !== 0) {
        $errors[] = 'Atasco en el cortador';
    }
    foreach ([
        0x02 => 'Búfer de expansión lleno',
        0x04 => 'Error de comunicación',
        0x10 => 'Cubierta abierta',
        0x40 => 'Error de detección del borde inicial',
        0x80 => 'Error del sistema',
    ] as $mask => $label) {
        if (($errorInfo2 & $mask) !== 0) {
            $errors[] = $label;
        }
    }

    $statusType = $bytes[18];
    $statusLabel = match ($statusType) {
        0x00 => 'Respuesta de estado normal',
        0x02 => 'El equipo informa que ocurrió un error',
        default => 'Tipo de respuesta no reconocido (código ' . $statusType . ')',
    };
    $state = ($mediaPresent === true && $statusType === 0x00 && $errors === []) ? 'ok' : 'warning';

    return [
        'available' => true,
        'model' => $model,
        'model_code' => $modelCode,
        'media_type_code' => $mediaType,
        'media_label' => $mediaLabel,
        'media_present' => $mediaPresent,
        'media_width_code' => $bytes[10],
        'status_type_code' => $statusType,
        'status_label' => $statusLabel,
        'error_info_1' => $errorInfo1,
        'error_info_2' => $errorInfo2,
        'errors' => $errors,
        'state' => $state,
        'oid' => '.1.3.6.1.4.1.2435.3.3.9.1.6.1.0',
        'raw_hex' => strtoupper(implode(' ', array_map(static fn (int $byte): string => sprintf('%02X', $byte), $bytes))),
        'interpretation' => 'El estado confirma presencia/tipo de medio y errores; no informa el porcentaje ni la longitud restante del rollo.',
    ];
}

/** Read the documented Brother network label-printer status OID if supported. */
function app_snmp_collect_brother_label_status(SNMP $session, array $device): ?array
{
    if (!app_snmp_vendor_matches($device, '2435', ['~\bbrother\b~i'])) {
        return null;
    }

    $oid = '.1.3.6.1.4.1.2435.3.3.9.1.6.1.0';
    $error = null;
    $raw = app_snmp_session_call($session, 'get', $oid, $error);
    if ($raw === null) {
        return null;
    }

    $status = app_snmp_parse_brother_label_status($raw);
    if ($status !== null) {
        return $status;
    }

    // Only surface a diagnostic when an OID returned data but not the expected
    // Brother 32-byte status block. A noSuchName on ordinary Brother printers
    // is not an error worth adding to every diagnostic.
    return [
        'available' => false,
        'oid' => $oid,
        'reason' => 'El OID respondió, pero el valor no coincide con la estructura de estado Brother de 32 bytes.',
        'error' => $error,
    ];
}

/** Identify Brother QL's generic Printer-MIB Thermal placeholder, not a cartridge. */
function app_snmp_is_brother_ql_thermal_placeholder(
    ?array $brotherStatus,
    ?string $description,
    ?int $class,
    ?int $type,
    ?int $unit,
    ?int $level
): bool {
    if (($brotherStatus['available'] ?? false) !== true || $class !== 1 || $type !== 2 || $unit !== 2 || $level !== -2) {
        return false;
    }

    return preg_match('/^\s*thermal\s*$/i', (string) $description) === 1;
}

/** Manufacturer note documented for the Canon imageFORCE 1643P family. */
function app_snmp_supply_manufacturer_note(?string $deviceDescription): ?string
{
    $description = trim((string) $deviceDescription);
    if ($description === '' || preg_match('/\bCanon\s+imageFORCE\s+1643\b/i', $description) !== 1) {
        return null;
    }

    return 'Canon indica que el nivel de tóner mostrado por sus indicadores es orientativo y puede diferir del nivel real. Este porcentaje conserva el valor que publicó el agente SNMP mediante Printer-MIB; no se ajusta para igualar la barra visual de la IU remota.';
}

function app_snmp_supply_level_status(?int $level): string
{
    return match ($level) {
        null => 'El firmware no publicó una instancia para este nivel.',
        -1 => 'Otro: el equipo no proporciona una cantidad comparable.',
        -2 => 'Desconocido: el equipo no conoce el nivel exacto.',
        -3 => 'Hay consumible, pero el equipo no informa una cantidad exacta.',
        default => $level < -3
            ? 'El equipo devolvió un valor negativo no definido por Printer-MIB.'
            : 'El equipo publicó un nivel cuantitativo.',
    };
}

/** Translate Printer-MIB supply measurement units (prtMarkerSuppliesSupplyUnit). */
function app_snmp_supply_unit_label(?int $unit): string
{
    return match ($unit) {
        3 => 'diezmilésimas de pulgada',
        4 => 'micrómetros',
        7 => 'impresiones',
        8 => 'hojas',
        11 => 'horas',
        12 => 'milésimas de onza',
        13 => 'décimas de gramo',
        14 => 'centésimas de onza líquida',
        15 => 'décimas de mililitro',
        16 => 'pies',
        17 => 'metros',
        18 => 'elementos',
        19 => 'porcentaje',
        1 => 'otra unidad',
        2, null => 'unidad desconocida',
        default => 'unidad SNMP ' . $unit,
    };
}

/** Translate Printer-MIB marker counter units (prtMarkerCounterUnit). */
function app_snmp_counter_unit_label(?int $unit): string
{
    return match ($unit) {
        3 => 'diezmilésimas de pulgada',
        4 => 'micrómetros',
        5 => 'caracteres',
        6 => 'líneas',
        7 => 'impresiones',
        8 => 'hojas',
        9 => 'filas de puntos',
        11 => 'horas',
        12 => 'milésimas de onza',
        13 => 'décimas de gramo',
        14 => 'centésimas de onza líquida',
        15 => 'décimas de mililitro',
        16 => 'pies',
        17 => 'metros',
        18 => 'elementos',
        19 => 'porcentaje',
        20 => 'cambios',
        1 => 'otra unidad',
        2, null => 'unidad no indicada',
        default => 'unidad SNMP ' . $unit,
    };
}

function app_snmp_supply_class_label(?int $class): string
{
    return match ($class) {
        1 => 'Otro',
        3 => 'Consumible que se agota',
        4 => 'Receptáculo (espacio libre)',
        null => 'No publicado',
        default => 'Clase SNMP ' . $class,
    };
}

/**
 * Resolve the direction of a reported supply percentage.
 *
 * Most Printer-MIB class-4 receptacles report the amount filled. The Canon
 * imageCLASS X MF1538C II is a documented exception: its user interface and
 * product manual expose the free space remaining in the waste-toner box.
 *
 * @return array{direction:string,label:string,semantics:string}
 */
/**
 * Resolve Printer-MIB supply percentage semantics according to RFC 3805.
 *
 * Class 4 (receptacleThatIsFilled) identifies a receptacle. RFC 3805 defines
 * prtMarkerSuppliesLevel as the remaining space for a receptacle, regardless
 * of manufacturer, model, supply type or localized description.
 *
 * @return array{direction:string,label:string,semantics:string}
 */
function app_snmp_supply_percentage_semantics(?int $class): array
{
    if ($class === 4) {
        return [
            'direction' => 'remaining',
            'label' => 'Espacio libre restante',
            'semantics' => 'remaining_space',
        ];
    }

    return [
        'direction' => 'remaining',
        'label' => 'Vida restante',
        'semantics' => 'remaining_life',
    ];
}

function app_diagnose_snmp(array $printer, array $config): array
{
    $checks = [];
    $device = [];
    $supplies = [];

    if (!class_exists(SNMP::class)) {
        return [
            'success' => false,
            'title' => 'Extensión SNMP no disponible',
            'summary' => 'El PHP que ejecuta IIS no tiene cargada la extensión SNMP.',
            'checks' => [app_diag_check('Extensión PHP SNMP', 'error', 'Habilita php_snmp.dll en el php.ini utilizado por el Application Pool y reinicia IIS.')],
            'device' => [],
            'supplies' => [],
        ];
    }

    $version = (string) ($config['version'] ?? '2c');
    $ip = (string) $printer['ip_address'];
    $port = max(1, min(65535, (int) ($config['port'] ?? 161)));
    $timeout = max(1, min(30, (int) ($config['timeout'] ?? 2))) * 1_000_000;
    $retries = max(0, min(5, (int) ($config['retries'] ?? 1)));
    $securityName = trim((string) ($config['security_name'] ?? ''));
    $community = '';
    $authPassphrase = '';
    $privacyPassphrase = '';
    $securityOptions = null;

    try {
        if (in_array($version, ['1', '2c'], true)) {
            $community = app_decrypt_secret((string) ($config['community_enc'] ?? ''));
            if ($community === '') {
                return [
                    'success' => false,
                    'title' => 'Falta configurar la comunidad SNMP',
                    'summary' => 'El perfil seleccionado no tiene una comunidad de solo lectura guardada.',
                    'checks' => [app_diag_check('Comunidad SNMP', 'error', 'Edita el perfil y configura su comunidad.')],
                    'device' => [],
                    'supplies' => [],
                ];
            }
        } elseif ($version === '3') {
            if ($securityName === '') {
                return [
                    'success' => false,
                    'title' => 'Falta el usuario SNMPv3',
                    'summary' => 'El perfil seleccionado no tiene definido el nombre de seguridad (security name).',
                    'checks' => [app_diag_check('Usuario SNMPv3', 'error', 'Edita el perfil y configura el usuario de seguridad.')],
                    'device' => [],
                    'supplies' => [],
                ];
            }
            if (strlen($securityName) > 32) {
                throw new InvalidArgumentException('El usuario SNMPv3 no puede superar 32 bytes según el modelo USM.');
            }
            $securityLevel = (string) ($config['security_level'] ?? 'noAuthNoPriv');
            if (in_array($securityLevel, ['authNoPriv', 'authPriv'], true)) {
                $authPassphrase = app_decrypt_secret((string) ($config['auth_passphrase_enc'] ?? ''));
            }
            if ($securityLevel === 'authPriv') {
                $privacyPassphrase = app_decrypt_secret((string) ($config['privacy_passphrase_enc'] ?? ''));
            }
            $securityOptions = app_snmp_v3_security_options($config, $authPassphrase, $privacyPassphrase);
        } else {
            throw new InvalidArgumentException('Versión SNMP no admitida.');
        }
    } catch (Throwable $exception) {
        return [
            'success' => false,
            'title' => 'Configuración SNMP incompleta',
            'summary' => $exception->getMessage(),
            'checks' => [app_diag_check('Perfil SNMP', 'error', $exception->getMessage())],
            'device' => [],
            'supplies' => [],
        ];
    }

    $snmpVersion = app_snmp_version_constant($version);
    $host = app_snmp_hostname($ip, $port);
    $sessionIdentity = $version === '3' ? $securityName : $community;
    $versionConstantName = match ($version) {
        '1' => 'SNMP::VERSION_1',
        '2c' => 'SNMP::VERSION_2C',
        '3' => 'SNMP::VERSION_3',
        default => 'SNMP::VERSION_UNKNOWN',
    };
    $connection = [
        'protocol' => $version === '2c' ? 'SNMP v2 / v2c' : 'SNMP v' . $version,
        'protocol_constant_name' => $versionConstantName,
        'protocol_constant_value' => $snmpVersion,
        'target' => $host,
        'port' => $port,
        'transport' => 'UDP',
        'timeout_ms' => (int) round($timeout / 1000),
        'retries' => $retries,
        'credential_type' => $version === '3' ? 'SNMPv3 USM security name' : 'Community string',
        'credential_configured' => $version === '3' ? $securityName !== '' : $community !== '',
        'credential_length_bytes' => $version === '3' ? strlen($securityName) : strlen($community),
        'runtime' => [
            'php_version' => PHP_VERSION,
            'snmp_extension_version' => phpversion('snmp') ?: 'No disponible',
        ],
    ];
    if ($version === '3' && is_array($securityOptions)) {
        $connection['security'] = [
            'security_name' => $securityName,
            'security_level' => $securityOptions['security_level'],
            'auth_protocol' => $securityOptions['auth_protocol'] !== '' ? $securityOptions['auth_protocol'] : null,
            'privacy_protocol' => $securityOptions['privacy_protocol'] !== '' ? $securityOptions['privacy_protocol'] : null,
            'context_name' => $securityOptions['context_name'],
            'context_engine_id_configured' => $securityOptions['context_engine_id'] !== '',
        ];
    }

    $session = null;
    try {
        $session = new SNMP($snmpVersion, $host, $sessionIdentity, $timeout, $retries);
        $session->valueretrieval = SNMP_VALUE_PLAIN;
        $session->quick_print = true;
        $session->exceptions_enabled = SNMP::ERRNO_ANY;
        if ($version === '3' && is_array($securityOptions)) {
            app_snmp_v3_apply_security($session, $securityOptions);
        }
    } catch (Throwable $exception) {
        if ($session instanceof SNMP) {
            $session->close();
        }
        return [
            'success' => false,
            'title' => 'No se pudo iniciar la sesión SNMP',
            'summary' => 'No fue posible crear una sesión con el perfil seleccionado.',
            'connection' => $connection,
            'checks' => [app_diag_check('Sesión SNMP ' . $version, 'error', $exception->getMessage())],
            'device' => [],
            'supplies' => [],
        ];
    }

    try {
        $checks[] = app_diag_check(
            'Perfil utilizado',
            'ok',
            (string) ($config['name'] ?? 'Perfil #' . ($config['id'] ?? '')) . ' · SNMP v' . $version
                . ' · ' . $host . ' · UDP ' . $port
                . ' · espera ' . $connection['timeout_ms'] . ' ms · reintentos ' . $retries
        );
        if ($version === '3') {
            $checks[] = app_diag_check('Seguridad SNMPv3', 'ok', 'Usuario ' . $securityName . ' · ' . $securityOptions['security_level']
                . ($securityOptions['auth_protocol'] !== '' ? ' · Autenticación ' . $securityOptions['auth_protocol'] : '')
                . ($securityOptions['privacy_protocol'] !== '' ? ' · Privacidad ' . $securityOptions['privacy_protocol'] : '')
                . ($securityOptions['context_name'] !== '' ? ' · Contexto ' . $securityOptions['context_name'] : '')
                . ($securityOptions['context_engine_id'] !== '' ? ' · Context Engine ID configurado' : ''));
        }

        $probeErrors = [];
        $sysDescrError = null;
        $sysNameError = null;
        $sysObjectIdError = null;
        $serialError = null;
        $printerNameError = null;
        $sysDescr = app_snmp_session_call($session, 'get', '.1.3.6.1.2.1.1.1.0', $sysDescrError);
        $sysName = app_snmp_session_call($session, 'get', '.1.3.6.1.2.1.1.5.0', $sysNameError);
        $sysObjectId = app_snmp_session_call($session, 'get', '.1.3.6.1.2.1.1.2.0', $sysObjectIdError);

        // Some printer firmware restricts the SNMP view and does not expose
        // the MIB-II system group. Probe Printer-MIB using GETNEXT/WALK too.
        $serialBase = '.1.3.6.1.2.1.43.5.1.1.17';
        $printerNameBase = '.1.3.6.1.2.1.43.5.1.1.16';
        $serialRows = app_snmp_session_call($session, 'walk', $serialBase, $serialError);
        $printerNameRows = app_snmp_session_call($session, 'walk', $printerNameBase, $printerNameError);

        foreach ([
            'sysDescr' => $sysDescrError,
            'sysName' => $sysNameError,
            'sysObjectID' => $sysObjectIdError,
            'Printer-MIB serial' => $serialError,
            'Printer-MIB printer name' => $printerNameError,
        ] as $label => $error) {
            if ($error !== null) {
                $probeErrors[$label] = $error;
            }
        }

        $device['description'] = app_snmp_clean_value($sysDescr);
        $device['hostname'] = app_snmp_clean_value($sysName);
        $device['object_id'] = app_snmp_clean_value($sysObjectId);
        $manufacturerSupplyNote = app_snmp_supply_manufacturer_note($device['description']);
        $device['ip_address'] = $ip;
        $device['printer_name'] = (string) $printer['name'];
        $serial = is_array($serialRows) && $serialRows !== [] ? reset($serialRows) : null;
        $printerReportedName = is_array($printerNameRows) && $printerNameRows !== [] ? reset($printerNameRows) : null;
        $device['serial'] = app_snmp_clean_value($serial);
        $device['snmp_printer_name'] = app_snmp_clean_value($printerReportedName);

        $agentRespondedWithError = false;
        foreach ($probeErrors as $probeError) {
            if ((int) ($probeError['code'] ?? 0) === SNMP::ERRNO_ERROR_IN_REPLY) {
                // A protocol error reply still proves the agent received and
                // answered the request (for example, an OID outside its MIB view).
                $agentRespondedWithError = true;
                break;
            }
        }
        $hasDeviceData = $device['description'] !== null
            || $device['hostname'] !== null
            || $device['object_id'] !== null
            || $device['serial'] !== null
            || $device['snmp_printer_name'] !== null;
        $reachable = $hasDeviceData || $agentRespondedWithError;
        if ($hasDeviceData) {
            $responseMessage = 'La impresora respondió a consultas SNMP.';
        } elseif ($agentRespondedWithError) {
            $responseMessage = 'El agente respondió por SNMP, pero rechazó o no publica los OID consultados. La comunicación está activa; revisa la vista MIB permitida para la comunidad.';
        } else {
            $responseMessage = 'No se recibió respuesta SNMP. Destino consultado: ' . $host . '.';
        }
        if (!$hasDeviceData) {
            $errorSummary = app_snmp_error_summary($probeErrors);
            if ($errorSummary !== '') {
                $responseMessage .= ' Detalle Net-SNMP: ' . $errorSummary;
            }
        }
        $checks[] = app_diag_check(
            'Respuesta SNMP',
            $hasDeviceData ? 'ok' : ($agentRespondedWithError ? 'warning' : 'error'),
            $responseMessage
        );

        if (!$reachable && $version === '2c') {
            $checks[] = app_diag_check(
                'Interpretación de SNMPv2c',
                'warning',
                'PHP creó la sesión con ' . $versionConstantName . ' (valor ' . $snmpVersion . ') y envió consultas usando SNMPv2c, la variante de SNMP v2 que utiliza comunidades. La interfaz de la impresora que compartiste muestra SNMP V2 habilitado, por lo que no debemos descartar el soporte del equipo. Un timeout completo significa que no llegó respuesta al servidor: revisa que SNMP V2 esté realmente activado, que la comunidad de este perfil coincida exactamente con una comunidad habilitada para solo lectura y que UDP 161 esté permitido para la IP del servidor. La comparación de comunidades se realiza sin revelar su contenido.'
            );
        }

        if (!$reachable) {
            return [
                'success' => false,
                'title' => 'Sin respuesta SNMP',
                'summary' => 'La IP no respondió a las consultas MIB-II ni a las consultas iniciales de Printer-MIB con el perfil seleccionado.',
                'diagnosed_at' => date(DATE_ATOM),
                'connection' => $connection,
                'probe_errors' => $probeErrors,
                'checks' => $checks,
                'device' => $device,
                'supplies' => [],
            ];
        }

        $checks[] = app_diag_check('Número de serie', $device['serial'] !== null ? 'ok' : 'warning', $device['serial'] !== null ? $device['serial'] : 'El equipo no publicó el objeto Printer-MIB de número de serie.');
        if ($device['snmp_printer_name'] !== null) {
            $checks[] = app_diag_check('Nombre de impresora (Printer-MIB)', 'ok', $device['snmp_printer_name']);
        }

        // prtMarkerLifeCount is a cumulative marker counter, not necessarily a
        // page count. Read prtMarkerCounterUnit so the displayed unit is grounded
        // in what the device actually reports (sheets, impressions, etc.).
        $counterBase = '.1.3.6.1.2.1.43.10.2.1.4';
        $counterUnitBase = '.1.3.6.1.2.1.43.10.2.1.3';
        $counterRows = app_snmp_session_call($session, 'walk', $counterBase);
        $counterUnitRows = app_snmp_session_call($session, 'walk', $counterUnitBase);
        $counterValues = app_snmp_walk_indexed(is_array($counterRows) ? $counterRows : [], $counterBase);
        $counterUnits = app_snmp_walk_indexed(is_array($counterUnitRows) ? $counterUnitRows : [], $counterUnitBase);
        $device['life_counters'] = [];
        $device['counter_details'] = [];
        foreach ($counterValues as $index => $counter) {
            $number = app_snmp_integer($counter);
            if ($number === null || $number < 0) {
                continue;
            }
            $unit = app_snmp_integer($counterUnits[$index] ?? null);
            $unitLabel = app_snmp_counter_unit_label($unit);
            $display = (string) $number . ($unitLabel !== 'unidad no indicada' ? ' ' . $unitLabel : ' (unidad no indicada)');
            $device['life_counters'][] = $display;
            $device['counter_details'][] = [
                'index' => (string) $index,
                'value' => $number,
                'value_raw' => app_snmp_clean_value($counter),
                'unit' => $unit,
                'unit_label' => $unitLabel,
                'value_oid' => $counterBase . '.' . $index,
                'unit_oid' => $counterUnitBase . '.' . $index,
            ];
        }
        $checks[] = app_diag_check(
            'Contador acumulado',
            $device['life_counters'] !== [] ? 'ok' : 'warning',
            $device['life_counters'] !== []
                ? implode(', ', $device['life_counters']) . ' (unidad obtenida de Printer-MIB).'
                : 'El equipo no publicó prtMarkerLifeCount o su unidad de medida.'
        );

        // Zebra has additional enterprise MIB objects beyond Printer-MIB.
        // Collect them as read-only diagnostics; never infer page counters or
        // write component serial numbers into GLPI's printer serial field.
        $device['zebra'] = app_snmp_collect_zebra_details($session, $device);
        if (is_array($device['zebra'])) {
            $checks[] = app_diag_check(
                'MIB propietario Zebra',
                (int) ($device['zebra']['available_scalar_count'] ?? 0) > 0 ? 'ok' : 'warning',
                (int) ($device['zebra']['available_scalar_count'] ?? 0) > 0
                    ? 'Se detectaron ' . (int) $device['zebra']['available_scalar_count'] . ' objetos escalares Zebra. El contador de etiquetas se conserva como impresiones, no como páginas.'
                    : 'El agente se identifica como Zebra, pero no respondió a los OID propietarios consultados. Revisa la versión SNMP, firmware y vista MIB de solo lectura.'
            );
        }

        // Lexmark's private MIB exposes optional counters, printer information
        // and device status. It is strictly read-only and does not
        // replace standard Printer-MIB consumable measurements.
        $device['lexmark'] = app_snmp_collect_lexmark_details($session, $device);
        if (is_array($device['lexmark'])) {
            $lexmarkCounterCount = (int) ($device['lexmark']['available_counter_count'] ?? 0);
            $lexmarkTableRows = (int) ($device['lexmark']['available_table_rows'] ?? 0);
            $checks[] = app_diag_check(
                'MIB privado Lexmark',
                ($lexmarkCounterCount + $lexmarkTableRows) > 0 ? 'ok' : 'warning',
                ($lexmarkCounterCount + $lexmarkTableRows) > 0
                    ? $lexmarkCounterCount . ' contador(es) privado(s) y ' . $lexmarkTableRows . ' fila(s) de información/estado disponibles. Printer-MIB sigue siendo la fuente principal de consumibles.'
                    : 'El equipo se identifica como Lexmark, pero no publicó los objetos consultados de la MIB privada. Se conserva Printer-MIB sin cambios.'
            );
        }

        // HP LaserJet Common MIB: status, read-only page-mode/scanner counters,
        // and consumable-life details. These remain diagnostic unless their
        // units and semantics are explicitly mapped by the standard counter path.
        $device['hp_private'] = app_snmp_collect_hp_private_details($session, $device);
        if (is_array($device['hp_private'])) {
            $hpCount = (int) ($device['hp_private']['available_object_count'] ?? 0);
            $checks[] = app_diag_check(
                'MIB propietario HP',
                $hpCount > 0 ? 'ok' : 'warning',
                $hpCount > 0
                    ? $hpCount . ' grupo(s)/objeto(s) HP disponibles: estado, contadores por modo, escáner y vida de consumibles cuando el firmware los publica. Solo lectura.'
                    : 'El equipo se identifica como HP, pero no publicó los objetos privados consultados. Se conserva Printer-MIB sin cambios.'
            );
        }

        // Samsung Printer Extension MIB: cumulative life counters of printer
        // components and the documented scmPrtCountTable. These are diagnostic
        // values and are not treated as page counts or resettable life counters.
        $device['samsung_private'] = app_snmp_collect_samsung_private_details($session, $device);
        if (is_array($device['samsung_private'])) {
            $samsungCount = (int) ($device['samsung_private']['available_object_count'] ?? 0);
            $checks[] = app_diag_check(
                'MIB propietario Samsung',
                $samsungCount > 0 ? 'ok' : 'warning',
                $samsungCount > 0
                    ? $samsungCount . ' contador(es) de componentes/fila(s) de scmPrtCountTable disponibles. No se mezclan con páginas ni PrinterLog.'
                    : 'El equipo se identifica como Samsung, pero no publicó los objetos privados consultados. Se conserva Printer-MIB sin cambios.'
            );
        }

        // Xerox Host Resources / Printer extension MIB: read-only device state,
        // supply metadata and device alerts. Printer-MIB remains authoritative
        // for measurable supply percentages and page counters.
        $device['xerox_private'] = app_snmp_collect_xerox_private_details($session, $device);
        if (is_array($device['xerox_private'])) {
            $xeroxCount = (int) ($device['xerox_private']['available_object_count'] ?? 0);
            $checks[] = app_diag_check(
                'MIB propietario Xerox',
                $xeroxCount > 0 ? 'ok' : 'warning',
                $xeroxCount > 0
                    ? $xeroxCount . ' objeto(s)/fila(s) de estado, alertas o metadatos de suministros disponibles. Solo lectura.'
                    : 'El equipo se identifica como Xerox, pero no publicó los objetos privados consultados. Se conserva Printer-MIB sin cambios.'
            );
        }

        // The following manufacturer-specific collectors complement the
        // standard Printer-MIB and the existing page-counter adapters. All
        // private object reads are restricted to documented GET/WALK fields.
        $vendorPrivateCollectors = [
            'canon_private' => ['collector' => 'app_snmp_collect_canon_private_details', 'label' => 'MIB propietario Canon'],
            'kyocera_private' => ['collector' => 'app_snmp_collect_kyocera_private_details', 'label' => 'MIB propietario Kyocera'],
            'ricoh_private' => ['collector' => 'app_snmp_collect_ricoh_private_details', 'label' => 'MIB propietario Ricoh'],
            'konica_private' => ['collector' => 'app_snmp_collect_konica_private_details', 'label' => 'MIB propietario Konica Minolta'],
            'brother_private' => ['collector' => 'app_snmp_collect_brother_private_details', 'label' => 'MIB propietario Brother'],
            'pantum_private' => ['collector' => 'app_snmp_collect_pantum_private_details', 'label' => 'MIB propietario Pantum'],
            'sharp_private' => ['collector' => 'app_snmp_collect_sharp_private_details', 'label' => 'MIB propietario Sharp'],
            'epson_private' => ['collector' => 'app_snmp_collect_epson_private_details', 'label' => 'Perfil Epson · MIB estándar'],
            'oki_private' => ['collector' => 'app_snmp_collect_oki_private_details', 'label' => 'MIB propietario OKI'],
        ];
        foreach ($vendorPrivateCollectors as $deviceKey => $collector) {
            $collectorName = $collector['collector'];
            $device[$deviceKey] = $collectorName($session, $device);
            if (is_array($device[$deviceKey])) {
                $available = (int) ($device[$deviceKey]['available_object_count'] ?? 0);
                $checks[] = app_diag_check(
                    $collector['label'],
                    $available > 0 ? 'ok' : 'warning',
                    $available > 0
                        ? $available . ' objeto(s) privado(s) disponibles en ' . (string) ($device[$deviceKey]['mib_name'] ?? 'MIB del fabricante') . '. Solo lectura; no se mezclan contadores con semántica distinta.'
                        : 'El fabricante se identificó, pero no respondió a los objetos privados consultados. Printer-MIB estándar permanece como fuente de respaldo.'
                );
            }
        }

        // Brother documents a dedicated 32-byte status object for network
        // label printers such as QL-810W/QL-820NWB. This is diagnostic-only:
        // it reports media presence/type and printer errors, not roll percentage.
        $device['brother_label_status'] = app_snmp_collect_brother_label_status($session, $device);
        if (is_array($device['brother_label_status'])) {
            $brotherStatus = $device['brother_label_status'];
            if (($brotherStatus['available'] ?? false) === true) {
                $brotherSummary = (string) ($brotherStatus['model'] ?? 'Modelo Brother QL no identificado')
                    . ' · ' . (string) ($brotherStatus['media_label'] ?? 'Medio no identificado')
                    . ' · ' . (string) ($brotherStatus['status_label'] ?? 'Estado no identificado');
                if (($brotherStatus['errors'] ?? []) !== []) {
                    $brotherSummary .= ' · ' . implode('; ', $brotherStatus['errors']);
                }
                $checks[] = app_diag_check(
                    'Estado del medio Brother',
                    (string) ($brotherStatus['state'] ?? 'warning'),
                    $brotherSummary . '. Brother no publica aquí un porcentaje ni etiquetas restantes; no se calculará un nivel de consumible.'
                );
            } else {
                $checks[] = app_diag_check(
                    'Estado del medio Brother',
                    'warning',
                    (string) ($brotherStatus['reason'] ?? 'El estado propietario Brother no está disponible.')
                );
            }
        }

        // Collect network identity for every manufacturer from standard
        // IF-MIB/IP-MIB. Zebra's enterprise table remains preferred when it
        // returns an exact interface/IP match; otherwise use the standard MIBs.
        $device['network'] = app_snmp_collect_network_details($session, $device, $device['zebra'] ?? null);
        $networkMac = app_normalize_mac_address($device['network']['identity_mac'] ?? null);
        $networkInterface = $device['network']['identity_interface'] ?? null;
        $networkStatus = (string) ($device['network']['identity_mac_status'] ?? 'unavailable');
        $checks[] = app_diag_check(
            'Interfaces de red (MAC e IP)',
            ($device['network']['network_interfaces'] ?? []) !== [] ? 'ok' : 'warning',
            ($device['network']['network_interfaces'] ?? []) !== []
                ? count($device['network']['network_interfaces']) . ' interfaz(es) detectada(s) mediante ' . (string) ($device['network']['source'] ?? 'SNMP') . '. '
                    . ($networkMac !== null
                        ? 'MAC candidata para UUID (solo si falta número de serie): ' . $networkMac . ' · IP ' . (string) ($networkInterface['ip_address'] ?? $ip) . '; coincide exactamente con la IP configurada.'
                        : 'No se seleccionó una MAC de identidad. Estado: ' . $networkStatus . '.')
                : 'El firmware no publicó una combinación verificable de IP de interfaz e ifPhysAddress mediante las MIB estándar ni las tablas Zebra disponibles.'
        );

        // Build the native GLPI PrinterLog metrics from actual cumulative
        // standard/vendor counters. Missing MIB objects remain omitted.
        $counterMappingMetadata = [];
        $device['page_counters'] = app_snmp_collect_page_counters($session, $device, $device['zebra'] ?? null, $device['lexmark'] ?? null, $counterMappingMetadata);
        $device['page_counter_mapping_metadata'] = $counterMappingMetadata;
        $pageCounterLabels = [
            'total_pages' => 'Total de páginas',
            'bw_pages' => 'Páginas B/N',
            'color_pages' => 'Páginas a color',
            'rv_pages' => 'Páginas dúplex',
            'scanned' => 'Escaneos',
            'prints' => 'Impresiones',
            'bw_prints' => 'Impresiones B/N',
            'color_prints' => 'Impresiones a color',
            'copies' => 'Copias',
            'bw_copies' => 'Copias B/N',
            'color_copies' => 'Copias a color',
            'faxed' => 'Faxes',
        ];
        $pageCounterSummary = [];
        foreach ($pageCounterLabels as $field => $label) {
            if (array_key_exists($field, $device['page_counters'])) {
                $pageCounterSummary[] = $label . ': ' . $device['page_counters'][$field];
            }
        }
        $checks[] = app_diag_check(
            'Históricos de contadores (PrinterLog)',
            $pageCounterSummary !== [] ? 'ok' : 'warning',
            $pageCounterSummary !== []
                ? count($pageCounterSummary) . ' contador(es) acumulado(s) disponibles: ' . implode('; ', $pageCounterSummary) . '. Solo se incluyen valores publicados por SNMP; no se calculan deltas ni se deduce B/N/color desde el total.'
                : 'No se encontraron contadores acumulados adicionales con unidad/semántica confiable. No se generará un registro histórico vacío.'
        );

        // The current counter shown on GLPI's Printer asset page can use a
        // reliable cumulative vendor PrinterLog total if Printer-MIB does not
        // expose a unit-qualified marker. Keep the native PrinterLog metric
        // unchanged (for example Zebra labels remain `prints`).
        $standardCurrentCounter = app_glpi_prepare_page_counter($device);
        $printerLogMetrics = app_glpi_prepare_printer_log_metrics($device, $standardCurrentCounter);
        $device['current_counter'] = app_glpi_prepare_current_counter($device, $printerLogMetrics);
        $currentCounterForGlpi = $device['current_counter'];
        $checks[] = app_diag_check(
            'Contador actual para la ficha GLPI',
            ($currentCounterForGlpi['value'] ?? null) !== null ? 'ok' : 'warning',
            ($currentCounterForGlpi['value'] ?? null) !== null
                ? (string) $currentCounterForGlpi['display_label'] . ': ' . (int) $currentCounterForGlpi['value'] . ' ' . (string) ($currentCounterForGlpi['unit_label'] ?? '')
                    . '. Se escribirá en Printer.last_pages_counter; el histórico conserva su campo semántico ' . (string) ($currentCounterForGlpi['metric'] ?? 'total_pages') . '.'
                : 'No hay un contador acumulado principal (total_pages o prints) que pueda representarse en la ficha de GLPI sin deducir ni sumar otras métricas.'
        );

        // Printer-MIB supplies table: include every index exposed by any column.
        // This avoids dropping a consumable when the firmware omits its description
        // but still publishes level/capacity (or the other way around).
        $supplyColorantIndexBase = '.1.3.6.1.2.1.43.11.1.1.3';
        $supplyClassBase = '.1.3.6.1.2.1.43.11.1.1.4';
        $supplyTypeBase = '.1.3.6.1.2.1.43.11.1.1.5';
        $descriptionBase = '.1.3.6.1.2.1.43.11.1.1.6';
        $colorantValueBase = '.1.3.6.1.2.1.43.12.1.1.4';
        $supplyUnitBase = '.1.3.6.1.2.1.43.11.1.1.7';
        $maxBase = '.1.3.6.1.2.1.43.11.1.1.8';
        $levelBase = '.1.3.6.1.2.1.43.11.1.1.9';
        $colorantIndexRows = app_snmp_session_call($session, 'walk', $supplyColorantIndexBase, $supplyColorantIndexError);
        $classRows = app_snmp_session_call($session, 'walk', $supplyClassBase, $supplyClassError);
        $typeRows = app_snmp_session_call($session, 'walk', $supplyTypeBase, $supplyTypeError);
        $descriptionRows = app_snmp_session_call($session, 'walk', $descriptionBase, $descriptionError);
        // Colorant information is optional. Many printers expose only labels
        // in prtMarkerSuppliesDescription, which remain a supported fallback.
        $colorantValueRows = app_snmp_session_call($session, 'walk', $colorantValueBase, $colorantValueError);
        $unitRows = app_snmp_session_call($session, 'walk', $supplyUnitBase, $supplyUnitError);
        $maxRows = app_snmp_session_call($session, 'walk', $maxBase, $maxError);
        $levelRows = app_snmp_session_call($session, 'walk', $levelBase, $levelError);

        $colorantIndexes = app_snmp_walk_indexed(is_array($colorantIndexRows) ? $colorantIndexRows : [], $supplyColorantIndexBase);
        $classes = app_snmp_walk_indexed(is_array($classRows) ? $classRows : [], $supplyClassBase);
        $types = app_snmp_walk_indexed(is_array($typeRows) ? $typeRows : [], $supplyTypeBase);
        $descriptions = app_snmp_walk_indexed(is_array($descriptionRows) ? $descriptionRows : [], $descriptionBase);
        $colorantValues = app_snmp_walk_indexed(is_array($colorantValueRows) ? $colorantValueRows : [], $colorantValueBase);
        $units = app_snmp_walk_indexed(is_array($unitRows) ? $unitRows : [], $supplyUnitBase);
        $maxima = app_snmp_walk_indexed(is_array($maxRows) ? $maxRows : [], $maxBase);
        $levels = app_snmp_walk_indexed(is_array($levelRows) ? $levelRows : [], $levelBase);
        $supplyIndexes = array_values(array_unique(array_merge(
            array_keys($colorantIndexes), array_keys($classes), array_keys($types), array_keys($descriptions),
            array_keys($units), array_keys($maxima), array_keys($levels)
        )));
        sort($supplyIndexes, SORT_NATURAL);

        $ignoredPrinterMibSupplyRows = [];
        foreach ($supplyIndexes as $index) {
            $description = $descriptions[$index] ?? null;
            $label = app_snmp_clean_value($description) ?? 'Consumible ' . $index;
            $levelRaw = $levels[$index] ?? null;
            $maximumRaw = $maxima[$index] ?? null;
            $level = app_snmp_integer($levelRaw);
            $maximum = app_snmp_integer($maximumRaw);
            $unit = app_snmp_integer($units[$index] ?? null);
            $class = app_snmp_integer($classes[$index] ?? null);
            $type = app_snmp_integer($types[$index] ?? null);
            $colorantIndex = app_snmp_integer($colorantIndexes[$index] ?? null);
            $colorantName = app_snmp_supply_colorant_name((string) $index, $colorantIndex, $colorantValues);
            if (app_snmp_is_brother_ql_thermal_placeholder(
                is_array($device['brother_label_status'] ?? null) ? $device['brother_label_status'] : null,
                app_snmp_clean_value($description),
                $class,
                $type,
                $unit,
                $level
            )) {
                $ignoredPrinterMibSupplyRows[] = [
                    'index' => (string) $index,
                    'description' => app_snmp_clean_value($description) ?? 'Thermal',
                    'class' => $class,
                    'type' => $type,
                    'unit' => $unit,
                    'level' => $level,
                    'max_capacity' => $maximum,
                    'reason' => 'Brother QL publica esta fila genérica como Thermal con tipo/unidad desconocidos y nivel -2. No es un cartucho cuantificable; el estado del rollo se consulta mediante la MIB de estado Brother.',
                ];
                continue;
            }
            $percentage = app_snmp_supply_percentage($level, $maximum, $unit);
            $percentageMethod = app_snmp_supply_percentage_method($unit, $maximum, $level);
            $percentageSemantics = app_snmp_supply_percentage_semantics($class);
            $percentageMethodLabel = match ($percentageMethod) {
                'reported' => 'Valor informado directamente por SNMP (unidad porcentaje, código 19).',
                'calculated' => 'Calculado a partir del nivel y la capacidad máxima: nivel / capacidad × 100.',
                default => 'No se calcula porcentaje: el nivel es desconocido/no cuantificable o faltan unidad/capacidad válidas.',
            };

            $maxStatus = match ($maximum) {
                null => 'No publicado',
                -1 => 'Otro / no cuantificable',
                -2 => 'Desconocido',
                default => $maximum < -2 ? 'Valor negativo no estándar' : (string) $maximum,
            };
            $supplies[] = [
                'description' => mb_substr($label, 0, 160, 'UTF-8'),
                'index' => (string) $index,
                'level' => $level,
                'level_raw' => app_snmp_clean_value($levelRaw),
                'level_status' => app_snmp_supply_level_status($level),
                'max_capacity' => $maximum,
                'max_capacity_raw' => app_snmp_clean_value($maximumRaw),
                'max_capacity_status' => $maxStatus,
                'unit' => $unit,
                'unit_label' => app_snmp_supply_unit_label($unit),
                'class' => $class,
                'class_label' => app_snmp_supply_class_label($class),
                'type' => $type,
                'percentage_direction' => $percentageSemantics['direction'],
                'percentage_label' => $percentageSemantics['label'],
                'percentage_semantics' => $percentageSemantics['semantics'],
                'colorant_index' => $colorantIndex,
                'colorant' => $colorantName,
                'percentage' => $percentage,
                'percentage_method' => $percentageMethod,
                'percentage_method_label' => $percentageMethodLabel,
                'manufacturer_note' => ($manufacturerSupplyNote !== null && $class === 3 && $unit === 19)
                    ? $manufacturerSupplyNote
                    : null,
                'raw_values' => [
                    'colorant_index' => ['oid' => $supplyColorantIndexBase . '.' . $index, 'value' => app_snmp_clean_value($colorantIndexes[$index] ?? null)],
                    'class' => ['oid' => $supplyClassBase . '.' . $index, 'value' => app_snmp_clean_value($classes[$index] ?? null)],
                    'type' => ['oid' => $supplyTypeBase . '.' . $index, 'value' => app_snmp_clean_value($types[$index] ?? null)],
                    'description' => ['oid' => $descriptionBase . '.' . $index, 'value' => app_snmp_clean_value($description)],
                    'colorant' => ['oid' => $colorantIndex !== null && $colorantIndex > 0
                        ? $colorantValueBase . '.' . explode('.', (string) $index)[0] . '.' . $colorantIndex
                        : null, 'value' => $colorantName],
                    'unit' => ['oid' => $supplyUnitBase . '.' . $index, 'value' => app_snmp_clean_value($units[$index] ?? null)],
                    'max_capacity' => ['oid' => $maxBase . '.' . $index, 'value' => app_snmp_clean_value($maximumRaw)],
                    'level' => ['oid' => $levelBase . '.' . $index, 'value' => app_snmp_clean_value($levelRaw)],
                ],
                'oids' => [
                    'description' => $descriptionBase . '.' . $index,
                    'colorant_index' => $supplyColorantIndexBase . '.' . $index,
                    'colorant_value' => $colorantIndex !== null && $colorantIndex > 0
                        ? $colorantValueBase . '.' . explode('.', (string) $index)[0] . '.' . $colorantIndex
                        : null,
                    'class' => $supplyClassBase . '.' . $index,
                    'type' => $supplyTypeBase . '.' . $index,
                    'unit' => $supplyUnitBase . '.' . $index,
                    'max_capacity' => $maxBase . '.' . $index,
                    'level' => $levelBase . '.' . $index,
                ],
            ];
        }

        if ($ignoredPrinterMibSupplyRows !== []) {
            $device['ignored_printer_mib_supply_rows'] = $ignoredPrinterMibSupplyRows;
        }
        $measurableSupplyCount = count(array_filter($supplies, static fn (array $supply): bool => $supply['percentage'] !== null));
        $supplyWalkErrors = [];
        foreach ([
            'Clase' => $supplyClassError,
            'Tipo' => $supplyTypeError,
            'Descripción' => $descriptionError,
            'Unidad' => $supplyUnitError,
            'Capacidad máxima' => $maxError,
            'Nivel' => $levelError,
        ] as $columnLabel => $columnError) {
            if (is_array($columnError)) {
                $columnMessage = trim((string) ($columnError['message'] ?? ''));
                $columnCode = (int) ($columnError['code'] ?? 0);
                $supplyWalkErrors[] = $columnLabel . ': ' . ($columnMessage !== '' ? $columnMessage : 'código Net-SNMP ' . $columnCode);
            }
        }

        if ($supplies === [] && $ignoredPrinterMibSupplyRows !== []) {
            $supplyMessage = 'No se detectaron cartuchos ni porcentajes de consumible cuantificables. Se omitió la fila genérica Thermal de Printer-MIB porque sus valores son desconocidos/no cuantificables; el medio Brother se presenta por separado mediante su MIB de estado.';
            $supplyStatus = 'warning';
        } elseif ($supplies === []) {
            $supplyMessage = 'No se detectó ninguna fila de la tabla de consumibles Printer-MIB. El firmware puede no exponer esta tabla o limitar el acceso MIB de la comunidad.';
            if ($supplyWalkErrors !== []) {
                $supplyMessage .= ' Respuestas de las columnas consultadas: ' . implode(' · ', array_unique($supplyWalkErrors));
            }
            $supplyStatus = 'warning';
        } elseif ($measurableSupplyCount > 0) {
            $supplyMessage = count($supplies) . ' consumible(s) detectado(s); ' . $measurableSupplyCount . ' con nivel cuantificable.';
            $supplyStatus = 'ok';
        } else {
            $supplyDetails = [];
            foreach ($supplies as $supply) {
                $supplyDetails[] = $supply['description'] . ': nivel ' . ($supply['level_raw'] ?? 'no publicado')
                    . ' (' . $supply['level_status'] . '), capacidad ' . ($supply['max_capacity_raw'] ?? 'no publicada')
                    . ', unidad ' . $supply['unit_label'] . '.';
            }
            $supplyMessage = 'Se detectó el consumible, pero no hay un porcentaje calculable. ' . implode(' ', $supplyDetails);
            if ($supplyWalkErrors !== []) {
                $supplyMessage .= ' Errores al consultar columnas: ' . implode(' · ', array_unique($supplyWalkErrors));
            }
            $supplyStatus = 'warning';
        }
        $checks[] = app_diag_check('Nivel de consumibles (Printer-MIB)', $supplyStatus, $supplyMessage);

        return [
            'success' => true,
            'title' => $hasDeviceData ? 'SNMP responde correctamente' : 'SNMP responde, pero no expone los OID consultados',
            'summary' => $hasDeviceData
                ? 'La impresora es accesible. Los campos no publicados por su firmware aparecen como no disponibles.'
                : 'El agente SNMP contestó, pero no entregó valores para los objetos consultados. Revisa la vista MIB permitida o los OID específicos del fabricante.',
            'diagnosed_at' => date(DATE_ATOM),
            'connection' => $connection,
            'probe_errors' => $probeErrors,
            'checks' => $checks,
            'device' => $device,
            'supplies' => $supplies,
        ];
    } finally {
        $session->close();
        unset($community, $authPassphrase, $privacyPassphrase);
    }
}

/**
 * Resolve the shared CA bundle used by outbound HTTPS requests.
 *
 * The default location is deliberately outside PHP's versioned installation
 * directory so PHP upgrades do not require moving or duplicating certificates.
 * Set CYALIMENTOS_CA_BUNDLE to override the shared path when needed.
 *
 * @return array{path:string,exists:bool,readable:bool}
 */
function app_tls_ca_bundle_info(): array
{
    $override = getenv('CYALIMENTOS_CA_BUNDLE');
    $path = is_string($override) && trim($override) !== ''
        ? trim($override)
        : 'C:\\ProgramData\\CYAlimentos\\certs\\cacert.pem';

    return [
        'path' => $path,
        'exists' => is_file($path),
        'readable' => is_file($path) && is_readable($path),
    ];
}

function app_tls_ca_bundle_path(): ?string
{
    $info = app_tls_ca_bundle_info();
    return $info['readable'] ? $info['path'] : null;
}

function app_http_request(string $url, string $method, array $headers = [], ?string $body = null): array
{
    if (!extension_loaded('curl')) {
        throw new RuntimeException('La extensión cURL no está habilitada en el PHP de IIS.');
    }

    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('No fue posible inicializar cURL.');
    }

    $responseHeaders = [];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $headerLine) use (&$responseHeaders): int {
            $length = strlen($headerLine);
            $line = trim($headerLine);
            if ($line === '') {
                return $length;
            }
            // Reset between HTTP response blocks (for example, a proxy's interim 100 response).
            if (preg_match('/^HTTP\/\S+\s+\d{3}/i', $line) === 1) {
                $responseHeaders = [];
                return $length;
            }
            $separator = strpos($headerLine, ':');
            if ($separator !== false) {
                $name = strtolower(trim(substr($headerLine, 0, $separator)));
                $value = trim(substr($headerLine, $separator + 1));
                if ($name !== '') {
                    $responseHeaders[$name] = isset($responseHeaders[$name])
                        ? $responseHeaders[$name] . ', ' . $value
                        : $value;
                }
            }
            return $length;
        },
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if (defined('CURLOPT_PROTOCOLS_STR')) {
        $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
    } else {
        $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
    }
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = $body;
    }

    // Prefer the CY Alimentos shared CA bundle when it is present and readable.
    // TLS peer and hostname verification remain enabled in every case.
    $caBundle = app_tls_ca_bundle_path();
    if ($caBundle !== null) {
        $options[CURLOPT_CAINFO] = $caBundle;
    }

    curl_setopt_array($curl, $options);
    $bodyResult = curl_exec($curl);
    $curlError = curl_error($curl);
    $curlInfo = curl_getinfo($curl);
    $status = (int) ($curlInfo['http_code'] ?? 0);
    curl_close($curl);

    if ($bodyResult === false) {
        throw new RuntimeException('Error de transporte HTTP/TLS: ' . $curlError);
    }

    $responseBody = (string) $bodyResult;
    $responseJson = json_decode($responseBody, true);
    $responseJsonError = json_last_error_msg();

    return [
        'status' => $status,
        'body' => $responseBody,
        'json' => $responseJson,
        'json_error' => $responseJson === null ? $responseJsonError : null,
        'headers' => $responseHeaders,
        'transport' => [
            'primary_ip' => is_string($curlInfo['primary_ip'] ?? null) ? $curlInfo['primary_ip'] : '',
            'primary_port' => (int) ($curlInfo['primary_port'] ?? 0),
            'http_version' => (int) ($curlInfo['http_version'] ?? 0),
            'total_time_ms' => isset($curlInfo['total_time']) ? (int) round((float) $curlInfo['total_time'] * 1000) : null,
            'namelookup_time_ms' => isset($curlInfo['namelookup_time']) ? (int) round((float) $curlInfo['namelookup_time'] * 1000) : null,
            'connect_time_ms' => isset($curlInfo['connect_time']) ? (int) round((float) $curlInfo['connect_time'] * 1000) : null,
            'ssl_verify_result' => (int) ($curlInfo['ssl_verify_result'] ?? 0),
        ],
    ];
}

function app_glpi_response_body_preview(array $response): string
{
    $body = trim((string) ($response['body'] ?? ''));
    if ($body === '') {
        return 'vacío';
    }
    if (is_array($response['json'] ?? null)) {
        return 'JSON válido';
    }
    $preview = strip_tags($body);
    $preview = preg_replace('/\s+/u', ' ', $preview) ?? $preview;
    $preview = preg_replace('/(client[_ -]?secret|password|access[_ -]?token|refresh[_ -]?token|session[_ -]?token|authorization)\s*[:=]\s*[^\s,;]+/i', '$1=[REDACTADO]', $preview) ?? $preview;
    $preview = preg_replace('/(Bearer|Basic)\s+[A-Za-z0-9._~+\/=:-]+/i', '$1 [REDACTADO]', $preview) ?? $preview;
    return substr($preview, 0, 240);
}

function app_glpi_safe_message(array $response): string
{
    $json = $response['json'] ?? null;
    $message = '';
    if (is_array($json)) {
        foreach (['error_description', 'message', 'error', 'detail', 'title'] as $key) {
            if (isset($json[$key]) && is_scalar($json[$key])) {
                $message = (string) $json[$key];
                break;
            }
        }
        if ($message === '' && array_is_list($json)) {
            $parts = [];
            foreach ($json as $part) {
                if (is_scalar($part) && (string) $part !== '') {
                    $parts[] = (string) $part;
                }
            }
            $message = implode(' — ', $parts);
        }
    }
    if ($message === '') {
        $body = trim((string) ($response['body'] ?? ''));
        $message = $body !== '' ? $body : 'GLPI respondió HTTP ' . (int) ($response['status'] ?? 0) . '. Revisa la URL, autenticación y permisos del usuario técnico.';
    }

    // Error responses can echo request metadata. Redact common credential fields
    // before persisting or displaying the complete diagnostic message.
    $message = preg_replace(
        '/("(?:access_token|refresh_token|client_secret|password|user_token|session_token|authorization)"\s*:\s*)"[^"]*"/i',
        '$1"[REDACTADO]"',
        $message
    ) ?? $message;
    $message = preg_replace('/(Authorization\s*:\s*)(?:Basic|Bearer|user_token)\s+[^\s,;]+/i', '$1[REDACTADO]', $message) ?? $message;

    $requestDiagnostic = $response['request_diagnostic'] ?? null;
    if (is_array($requestDiagnostic)) {
        $message .= ' [Diagnóstico HTTP: '
            . (string) ($requestDiagnostic['method'] ?? '?') . ' '
            . (string) ($requestDiagnostic['path'] ?? '?')
            . '; Content-Type enviado=' . (string) ($requestDiagnostic['content_type_sent'] ?? 'no')
            . '; cuerpo enviado=' . (int) ($requestDiagnostic['body_bytes'] ?? 0) . ' bytes'
            . '; Authorization=' . (string) ($requestDiagnostic['authorization_scheme'] ?? 'none')
            . '; HTTP=' . (int) ($response['status'] ?? 0)
            . '; Content-Type respuesta=' . (string) ($requestDiagnostic['response_content_type'] ?? 'desconocido')
            . '; Server=' . (string) ($requestDiagnostic['server'] ?? 'desconocido')
            . '; respuesta=' . (int) ($requestDiagnostic['response_body_bytes'] ?? 0) . ' bytes'
            . '; JSON=' . (!empty($requestDiagnostic['json_decoded']) ? 'válido' : 'no decodificado')
            . '; error JSON=' . (string) ($requestDiagnostic['json_error'] ?? 'ninguno')
            . '; vista previa=' . (string) ($requestDiagnostic['response_body_preview'] ?? 'no disponible')
            . '; request-id=' . (string) ($requestDiagnostic['request_id'] ?? 'no informado')
            . '; claves=' . implode(',', array_map('strval', (array) ($requestDiagnostic['json_keys'] ?? [])))
            . ']';
    }
    if (is_array($json)) {
        foreach (['diagnostic_id', 'operation', 'stage', 'exception_class', 'exception_category', 'exception_message', 'required_permission'] as $diagnosticKey) {
            if (isset($json[$diagnosticKey]) && is_scalar($json[$diagnosticKey])) {
                $message .= ' [' . $diagnosticKey . '=' . (string) $json[$diagnosticKey] . ']';
            }
        }
    }
    return $message;
}

function app_glpi_parse_base_url(string $url): ?array
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 500) {
        return null;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
        || !in_array(strtolower((string) $parts['scheme']), ['https', 'http'], true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        return null;
    }

    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower((string) $parts['host']);
    if ($host === '' || preg_match('/[\\x00-\\x20\\x7f]/', $host) === 1) {
        return null;
    }
    // parse_url() omits brackets from IPv6 literals. Reconstruct only the
    // authority; keep the parsed path as a separate value for normalization.
    $authorityHost = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $path = rtrim((string) ($parts['path'] ?? ''), '/');

    return [
        'scheme' => $scheme,
        'host' => $host,
        'port' => $port,
        'origin' => $scheme . '://' . $authorityHost . $port,
        'path' => $path,
    ];
}

/** Canonical REST API V1 base. Supports /api.php/v1 and /apirest.php routes. */
function app_validate_glpi_legacy_base_url(string $url): ?string
{
    $parts = app_glpi_parse_base_url($url);
    if ($parts === null) {
        return null;
    }
    $path = $parts['path'];
    // The URL may already be a canonical REST V1 endpoint. Keep its entire
    // installation prefix; only strip a resource suffix after the V1 route.
    if (preg_match('~^(.*?/api\\.php/v1)(?:/.*)?$~i', $path, $canonicalMatch) === 1) {
        return $parts['scheme'] . '://' . $parts['host'] . $parts['port'] . $canonicalMatch[1];
    }
    if (preg_match('~^(.*?/apirest\\.php)(?:/.*)?$~i', $path, $legacyCanonicalMatch) === 1) {
        return $parts['scheme'] . '://' . $parts['host'] . $parts['port'] . $legacyCanonicalMatch[1];
    }
    if (preg_match('~(/api\.php/v1)(?:/.*)?$~i', $path, $legacyMatch) === 1) {
        $path = $legacyMatch[1];
    } elseif (preg_match('~(/apirest\.php)(?:/.*)?$~i', $path, $legacyMatch) === 1) {
        // Keep the legacy endpoint used by older GLPI installations.
    } else {
        // A shared legacy URL from earlier releases could be /api.php or even
        // /api.php/v3.0. Strip only the known route suffix, then select v1.
        $path = preg_replace('~/api\.php/v3(?:\.0)?(?:/.*)?$~i', '/api.php', $path) ?? $path;
        $path = preg_replace('~/api\.php/token$~i', '/api.php', $path) ?? $path;
        if ($path === '') {
            $path = '/api.php';
        } elseif (!str_ends_with(strtolower($path), '/api.php')) {
            $path .= '/api.php';
        }
        $path .= '/v1';
    }
    return $parts['scheme'] . '://' . $parts['host'] . $parts['port'] . $path;
}

/** Validate the single supported GLPI REST V1 endpoint. */
function app_glpi_validate_base(array $config): array
{
    $url = (string) ($config['legacy_api_base'] ?? $config['api_base'] ?? '');
    $normalized = app_validate_glpi_legacy_base_url($url);
    if ($normalized === null) {
        return [null, [app_diag_check('URL API REST V1', 'error', 'Configura una URL HTTP o HTTPS válida, por ejemplo http://glpi-servidor/glpi/api.php/v1 o https://glpi.midominio.com/api.php/v1.')]];
    }
    $isHttps = str_starts_with(strtolower($normalized), 'https://');
    $checks = [
        $isHttps
            ? app_diag_check('Transporte HTTPS', 'ok', 'La conexión utiliza HTTPS; cURL valida el certificado TLS y el nombre del servidor.')
            : app_diag_check('Transporte HTTP', 'warning', 'La conexión utiliza HTTP sin cifrado. Úsala únicamente en una red local o de confianza; los tokens GLPI viajan sin protección de transporte.'),
    ];
    $checks[] = app_diag_check('Endpoint GLPI seleccionado', 'ok', $normalized);
    return [$normalized, $checks];
}

/**
 * Diagnose the legacy REST API v1 using a GLPI user token and optional App-Token.
 * Authentication uses the native REST V1 User Token and optional App-Token.
 *
 * @param callable|null $httpRequest Test seam; accepts the same arguments as app_http_request().
 */
function app_diagnose_glpi_legacy_v1(array $config, callable $httpRequest): array
{
    $checks = [];
    [$base, $baseChecks] = app_glpi_validate_base($config);
    $checks = array_merge($checks, $baseChecks);
    if ($base === null) {
        return ['success' => false, 'title' => 'URL de GLPI no válida', 'summary' => 'Corrige la URL base de la API antes de probar.', 'checks' => $checks];
    }

    try {
        $userToken = app_decrypt_secret((string) ($config['legacy_user_token_enc'] ?? ''));
        $appToken = app_decrypt_secret((string) ($config['legacy_app_token_enc'] ?? ''));
    } catch (Throwable) {
        return ['success' => false, 'title' => 'No se pudieron descifrar las credenciales GLPI', 'summary' => 'No se inició sesión ni se modificó GLPI. Verifica que storage/.application-key sea la misma clave con la que se guardaron los tokens.', 'api_mode' => 'legacy_v1', 'api_version' => '1', 'checks' => array_merge($checks, [app_diag_check('Credenciales GLPI', 'error', 'No fue posible descifrar los tokens guardados; no se enviaron solicitudes de escritura.')])];
    }
    if ($userToken === '') {
        return ['success' => false, 'title' => 'Falta el User Token de GLPI', 'summary' => 'La API REST V1 utiliza el User Token personal de GLPI.', 'api_mode' => 'legacy_v1', 'api_version' => '1', 'checks' => array_merge($checks, [app_diag_check('User Token', 'error', 'Configura el token personal desde las preferencias del usuario en GLPI.')])];
    }

    $initHeaders = ['Accept: application/json', 'Content-Type: application/json', 'Authorization: user_token ' . $userToken];
    if ($appToken !== '') {
        $initHeaders[] = 'App-Token: ' . $appToken;
    }
    $sessionToken = '';
    try {
        $initResponse = $httpRequest($base . '/initSession', 'GET', $initHeaders);
        $initJson = $initResponse['json'] ?? null;
        if (is_array($initJson) && !empty($initJson['session_token'])) {
            // Keep even a token returned with an unusual HTTP status so finally can close it.
            $sessionToken = (string) $initJson['session_token'];
        }
        if ((int) ($initResponse['status'] ?? 0) < 200 || (int) ($initResponse['status'] ?? 0) >= 300 || $sessionToken === '') {
            $safeMessage = app_glpi_safe_message($initResponse);
            $responseText = (string) ($initResponse['body'] ?? '') . ' ' . json_encode($initJson, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (str_contains($responseText, 'ERROR_WRONG_APP_TOKEN_PARAMETER')) {
                $checks[] = app_diag_check(
                    'App-Token de GLPI',
                    'error',
                    'GLPI rechazó el App-Token enviado: no coincide con un cliente API configurado en ese servidor. El error no demuestra que el User Token sea incorrecto. Si GLPI no exige App-Token, elimina solamente el valor guardado y vuelve a probar. Si lo exige, copia el token exacto del cliente API creado en GLPI.'
                );
                return [
                    'success' => false,
                    'title' => 'GLPI rechazó el App-Token',
                    'summary' => 'El servidor respondió ERROR_WRONG_APP_TOKEN_PARAMETER. La API heredada acepta App-Token opcional; pero si se envía uno, GLPI debe reconocerlo. Elimina el token guardado si no es obligatorio o configura el valor exacto del cliente API correspondiente. El User Token todavía no puede darse por inválido ni por válido porque GLPI rechazó antes el App-Token.',
                    'api_mode' => 'legacy_v1',
                    'api_version' => '1',
                    'checks' => $checks,
                ];
            }
            if (str_contains($responseText, 'ERROR_APP_TOKEN_PARAMETERS_MISSING')) {
                $checks[] = app_diag_check(
                    'App-Token requerido por GLPI',
                    'error',
                    'GLPI exige un App-Token para esta API y la solicitud no envió uno. Registra o localiza un cliente API en GLPI, copia su App-Token y guárdalo en SMNP Printer.'
                );
                return [
                    'success' => false,
                    'title' => 'GLPI requiere un App-Token',
                    'summary' => 'El servidor respondió ERROR_APP_TOKEN_PARAMETERS_MISSING. Configura el App-Token exacto de un cliente API válido en GLPI. Este error es independiente del User Token.',
                    'api_mode' => 'legacy_v1',
                    'api_version' => '1',
                    'checks' => $checks,
                ];
            }
            $checks[] = app_diag_check('Autenticación por User Token', 'error', $safeMessage);
            return ['success' => false, 'title' => 'No se pudo iniciar sesión en GLPI', 'summary' => 'Verifica que esté habilitado el inicio de sesión con token externo y que el User Token pertenezca a un usuario activo.', 'api_mode' => 'legacy_v1', 'api_version' => '1', 'checks' => $checks];
        }
        $sessionToken = (string) $initJson['session_token'];
        $checks[] = app_diag_check('Autenticación por User Token', 'ok', 'GLPI emitió un Session-Token. ' . ($appToken !== '' ? 'Se envió también App-Token.' : 'No se configuró App-Token; se omitió porque es opcional salvo que el servidor lo exija.'));

        $printerHeaders = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
        if ($appToken !== '') {
            $printerHeaders[] = 'App-Token: ' . $appToken;
        }
        $printerResponse = $httpRequest($base . '/Printer/?range=0-0', 'GET', $printerHeaders);
        if ((int) ($printerResponse['status'] ?? 0) >= 200 && (int) ($printerResponse['status'] ?? 0) < 300) {
            $json = $printerResponse['json'] ?? null;
            $count = is_array($json) && array_is_list($json) ? count($json) : null;
            $message = 'GET /v1/Printer/?range=0-0 respondió HTTP ' . (int) $printerResponse['status'] . '. Consulta de solo lectura.';
            if ($count !== null) {
                $message .= ' Registros devueltos: ' . $count . '.';
            }
            $checks[] = app_diag_check('Lectura de impresoras API heredada v1', 'ok', $message);
            return ['success' => true, 'title' => 'GLPI API heredada v1 conectada', 'summary' => 'User Token y consulta GET de impresoras correctos. No se modificó ningún activo.', 'api_mode' => 'legacy_v1', 'api_version' => '1', 'checks' => $checks];
        }

        $checks[] = app_diag_check('Lectura de impresoras API heredada v1', 'error', app_glpi_safe_message($printerResponse));
        return ['success' => false, 'title' => 'GLPI autenticó, pero no permitió leer impresoras', 'summary' => 'El User Token inició sesión; revisa los permisos de lectura del tipo Printer y el App-Token requerido por la configuración de API.', 'api_mode' => 'legacy_v1', 'api_version' => '1', 'checks' => $checks];
    } catch (Throwable $exception) {
        $checks[] = app_diag_check('Conexión GLPI', 'error', app_glpi_safe_message(['body' => $exception->getMessage()]));
        return ['success' => false, 'title' => 'No fue posible conectar con GLPI', 'summary' => 'Revisa DNS, salida HTTPS, certificado TLS, URL y cURL.', 'api_mode' => 'legacy_v1', 'api_version' => '1', 'checks' => $checks];
    } finally {
        if ($sessionToken !== '') {
            $killHeaders = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
            if ($appToken !== '') {
                $killHeaders[] = 'App-Token: ' . $appToken;
            }
            try {
                $httpRequest($base . '/killSession', 'GET', $killHeaders);
            } catch (Throwable) {
                // Session expiry remains controlled by GLPI; cleanup errors do not hide diagnostic results.
            }
        }
        unset($userToken, $appToken, $sessionToken);
    }
}

/** Run the GLPI REST V1 connectivity diagnostic. */
function app_diagnose_glpi(array $config, ?callable $httpRequest = null): array
{
    if ($httpRequest === null && !extension_loaded('curl')) {
        return [
            'success' => false,
            'title' => 'cURL no está disponible',
            'summary' => 'Habilita la extensión cURL en el php.ini utilizado por IIS.',
            'api_mode' => 'legacy_v1',
            'api_version' => '1',
            'checks' => [app_diag_check('Extensión cURL', 'error', 'No se puede realizar una conexión HTTPS sin cURL.')],
        ];
    }
    $request = $httpRequest ?? static fn (string $url, string $method, array $headers = [], ?string $body = null): array => app_http_request($url, $method, $headers, $body);
    $result = app_diagnose_glpi_legacy_v1($config, $request);

    if ($httpRequest === null) {
        $caInfo = app_tls_ca_bundle_info();
        if ($caInfo['readable']) {
            $caMessage = 'Se utilizará CURLOPT_CAINFO con el archivo compartido: ' . $caInfo['path'] . '. La validación del certificado y del nombre del servidor permanece habilitada.';
            $caStatus = 'ok';
        } elseif ($caInfo['exists']) {
            $caMessage = 'El archivo existe, pero el proceso PHP de IIS no puede leerlo: ' . $caInfo['path'] . '. Revisa los permisos de lectura del Application Pool.';
            $caStatus = 'error';
        } else {
            $caMessage = 'No se encontró un paquete CA legible en ' . $caInfo['path'] . '. cURL utilizará la configuración predeterminada de PHP; coloca allí cacert.pem para usar el almacén compartido.';
            $caStatus = 'warning';
        }
        array_unshift($result['checks'], app_diag_check('Paquete de certificados CA', $caStatus, $caMessage));
    }

    return $result;
}

/** Select a page counter only when Printer-MIB provides an unambiguous page unit. */
function app_glpi_prepare_page_counter(array $device): array
{
    $candidates = [];
    foreach (($device['counter_details'] ?? []) as $detail) {
        if (!is_array($detail)) {
            continue;
        }
        $value = filter_var($detail['value'] ?? null, FILTER_VALIDATE_INT);
        $unit = filter_var($detail['unit'] ?? null, FILTER_VALIDATE_INT);
        if ($value === false || $value < 0 || $unit === false || !in_array($unit, [7, 8], true)) {
            continue;
        }
        $candidates[] = ['value' => (int) $value, 'unit' => (int) $unit, 'index' => (string) ($detail['index'] ?? '')];
    }

    if ($candidates === []) {
        return ['value' => null, 'status' => 'unavailable', 'reason' => 'SNMP no publicó un contador con unidad de impresiones u hojas.'];
    }

    $units = array_values(array_unique(array_column($candidates, 'unit')));
    if (count($units) !== 1) {
        return ['value' => null, 'status' => 'ambiguous', 'reason' => 'La impresora publicó contadores con unidades distintas; no se eligió uno para evitar alterar el acumulado.'];
    }

    // Some devices expose more than one marker row. Use the largest cumulative
    // value for that same page unit; never sum independent marker counters.
    usort($candidates, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
    return [
        'value' => $candidates[0]['value'],
        'unit' => $candidates[0]['unit'],
        'index' => $candidates[0]['index'],
        'status' => 'available',
        'reason' => $candidates[0]['unit'] === 8 ? 'Contador SNMP expresado en hojas.' : 'Contador SNMP expresado en impresiones.',
    ];
}

/**
 * Resolve the single cumulative value to mirror into GLPI Printer.last_pages_counter.
 * Prefer a unit-verified Printer-MIB marker. If none exists, use an explicit
 * cumulative PrinterLog total_pages metric, then an explicit prints metric.
 * Never add counters, reinterpret B/W or color values, or use copy/scan/fax rows.
 */
function app_glpi_prepare_current_counter(array $device, array $printerLogMetrics): array
{
    $standard = app_glpi_prepare_page_counter($device);
    if (($standard['value'] ?? null) !== null) {
        return $standard + [
            'metric' => 'total_pages',
            'source' => 'printer_mib',
            'display_label' => 'Contador acumulado',
            'unit_label' => (int) ($standard['unit'] ?? 0) === 8 ? 'hojas' : 'impresiones',
        ];
    }

    if (isset($printerLogMetrics['total_pages'])) {
        return [
            'value' => (int) $printerLogMetrics['total_pages'],
            'status' => 'available',
            'metric' => 'total_pages',
            'source' => 'manufacturer_total_pages',
            'display_label' => 'Contador acumulado de páginas',
            'unit_label' => 'páginas reportadas por el fabricante',
            'reason' => 'Printer-MIB no publicó un contador utilizable; se utilizará el total acumulado específico del fabricante, que también se conserva en PrinterLog.total_pages.',
        ];
    }

    if (isset($printerLogMetrics['prints'])) {
        $isZebra = is_array($device['zebra'] ?? null) || app_snmp_vendor_matches($device, '10642', ['~\\bzebra\\b~i']);
        return [
            'value' => (int) $printerLogMetrics['prints'],
            'status' => 'available',
            'metric' => 'prints',
            'source' => 'printerlog_prints',
            'display_label' => $isZebra ? 'Contador acumulado de etiquetas' : 'Contador acumulado de impresiones',
            'unit_label' => $isZebra ? 'etiquetas' : 'impresiones',
            'reason' => $isZebra
                ? 'Printer-MIB no publicó un contador de páginas. Se utilizará el odómetro Zebra de etiquetas impresas, conservándolo también como PrinterLog.prints; no se convierte a páginas.'
                : 'Printer-MIB no publicó un contador utilizable. Se utilizará el contador acumulado de impresiones publicado por el fabricante, conservándolo como PrinterLog.prints.',
        ];
    }

    return $standard;
}

/** Normalize standard printer colorant names and localized supply descriptions. */
function app_glpi_supply_color(?string $colorant, string $description = ''): ?string
{
    foreach ([$colorant, $description] as $candidate) {
        $text = trim((string) $candidate);
        if ($text === '') {
            continue;
        }
        $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
        $text = strtr($text, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
            'ã' => 'a', 'õ' => 'o',
        ]);
        $patterns = [
            'cyanlight' => '/\b(?:light\s*cyan|cyan\s*light|cian\s*claro)\b/u',
            'magentalight' => '/\b(?:light\s*magenta|magenta\s*light|magenta\s*claro)\b/u',
            'darkgrey' => '/\b(?:dark\s*gr[ae]y|gris\s*oscuro)\b/u',
            'black' => '/\b(?:black|negro|noir|preto|bk|k)\b/u',
            'cyan' => '/\b(?:cyan|cian|c)\b/u',
            'magenta' => '/\b(?:magenta|m)\b/u',
            'yellow' => '/\b(?:yellow|amarillo|jaune|gelb|amarelo|y)\b/u',
            'grey' => '/\b(?:gr[ae]y|gris)\b/u',
        ];
        foreach ($patterns as $color => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $color;
            }
        }
    }

    return null;
}

/**
 * Resolve generic Printer-MIB "other" supplies from an explicit, well-known description.
 * Some printer firmwares report rollers and ADF service parts as type 1 instead of using
 * the dedicated Printer-MIB supply type. Keep the original human-readable description as
 * the GLPI property for parts that have no dedicated GLPI tag.
 *
 * @return array{property:string,class:int,colored:bool}|null
 */
function app_glpi_generic_supply_mapping(int $type, int $class, string $description): ?array
{
    if (!in_array($type, [1, 2], true) || !in_array($class, [3, 4], true)) {
        return null;
    }

    $normalized = function_exists('mb_strtolower')
        ? mb_strtolower(trim($description), 'UTF-8')
        : strtolower(trim($description));
    $normalized = strtr($normalized, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
    ]);

    // Prefer specific ADF descriptions before generic roller matching.
    if (preg_match('/\badf\s+(?:rubber\s+)?pad\b/u', $normalized) === 1) {
        return ['property' => 'ADF Rubber Pad', 'class' => 3, 'colored' => false];
    }
    if (preg_match('/\badf\s+roller\b/u', $normalized) === 1) {
        return ['property' => 'ADF Roller', 'class' => 3, 'colored' => false];
    }
    if (preg_match('/\b(?:pick[\s-]?up|pickup)\s+roller\b/u', $normalized) === 1) {
        return ['property' => 'Pick-up Roller', 'class' => 3, 'colored' => false];
    }
    if (preg_match('/\btransfer\s+(?:roller|belt|unit)\b/u', $normalized) === 1) {
        return ['property' => 'transferkit', 'class' => 3, 'colored' => false];
    }
    if (preg_match('/\bfuser(?:\s+life|\s+unit|\s+kit)?\b/u', $normalized) === 1) {
        return ['property' => 'fuserkit', 'class' => 3, 'colored' => false];
    }
    if (preg_match('/\b(?:separation\s+pad|separation\s+roller)\b/u', $normalized) === 1) {
        return ['property' => 'Separation Pad', 'class' => 3, 'colored' => false];
    }
    if (preg_match('/\b(?:waste\s+toner|waste\s+toner\s+(?:box|container)|residuo\s+de\s+toner)\b/u', $normalized) === 1 && $class === 4) {
        return ['property' => 'wastetoner', 'class' => 4, 'colored' => false];
    }
    if (preg_match('/\b(?:developer|revelador)\b/u', $normalized) === 1 && $class === 3) {
        return ['property' => 'developer', 'class' => 3, 'colored' => false];
    }
    if (preg_match('/\b(?:cleaning\s+(?:unit|kit|blade)|cleaner\s+unit|unidad\s+de\s+limpieza)\b/u', $normalized) === 1 && $class === 3) {
        return ['property' => 'cleaningkit', 'class' => 3, 'colored' => false];
    }
    if (preg_match('/\b(?:maintenance\s+kit|kit\s+de\s+mantenimiento)\b/u', $normalized) === 1 && $class === 3) {
        return ['property' => 'maintenancekit', 'class' => 3, 'colored' => false];
    }
    if (preg_match('/\b(?:opc|photoconductor|fotoconductor)\b/u', $normalized) === 1 && $class === 3) {
        return ['property' => 'photoconductor', 'class' => 3, 'colored' => true];
    }
    if (preg_match('/\bdrum\b/u', $normalized) === 1 && $class === 3) {
        return ['property' => 'drum', 'class' => 3, 'colored' => true];
    }
    if (preg_match('/\b(?:toner|toner\s+cartridge)\b/u', $normalized) === 1 && $class === 3) {
        return ['property' => 'toner', 'class' => 3, 'colored' => true];
    }
    if (preg_match('/\b(?:ink|ink\s+cartridge|cartucho\s+de\s+tinta)\b/u', $normalized) === 1 && $class === 3) {
        return ['property' => 'cartridge', 'class' => 3, 'colored' => true];
    }
    // Some Canon imageFORCE firmware reports tray pickup/feeding assemblies
    // as type 1. Preserve the full SNMP label so trays remain independent.
    if (preg_match('/\bpaper\s*feed(?:ing)?\s+roller\b/u', $normalized) === 1 && $class === 3) {
        $property = trim(preg_replace('/\s+/u', ' ', $description) ?? $description);
        if ($property !== '' && strlen($property) <= 255) {
            return ['property' => $property, 'class' => 3, 'colored' => false];
        }
    }

    // Printer-MIB type 1/2 is intentionally generic. If firmware supplies a
    // useful description but no known GLPI tag can be selected safely, keep
    // the exact description as a text property instead of dropping the row.
    if ($description !== '' && strlen($description) <= 255
        && !in_array($normalized, ['other', 'unknown', 'n/a', 'none', 'not available', 'not applicable'], true)) {
        return ['property' => trim(preg_replace('/\s+/u', ' ', $description) ?? $description), 'class' => $class, 'colored' => false];
    }

    return null;
}

/** Return a bounded plain-text value suitable for GLPI Printer_CartridgeInfo.value. */
function app_glpi_cartridge_info_value(mixed $value): ?string
{
    if (!is_scalar($value) || is_bool($value)) {
        return null;
    }
    $text = trim((string) $value);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? '';
    if ($text === '') {
        return null;
    }
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, 255, 'UTF-8');
    }
    return substr($text, 0, 255);
}

/** Append one GLPI cartridge-information property without replacing a better reading. */
function app_glpi_append_cartridge_info_update(array &$updates, array &$used, string $property, mixed $value, array $metadata = []): void
{
    $property = trim($property);
    $normalizedValue = app_glpi_cartridge_info_value($value);
    if ($property === '' || strlen($property) > 255 || $normalizedValue === null) {
        return;
    }
    $key = app_glpi_sync_property_key($property);
    if ($key === '' || isset($used[$key])) {
        return;
    }
    $used[$key] = true;
    $updates[] = array_merge($metadata, [
        'property' => $property,
        'value' => $normalizedValue,
    ]);
}

/** Convert the HP supply usage units enum to a safe human-readable cartridge value. */
function app_glpi_hp_supply_usage_value(?int $value, ?int $unit): ?string
{
    if ($value === null || $value < 0) {
        return null;
    }

    // HP's consumable-life-usage-units enum is not Printer-MIB's unit enum:
    // 1=ePagesRemaining, 2=eEstimatedPagesRemaining, 3=eUnknownUnits.
    return match ($unit) {
        1 => $value . ' pages',
        2 => $value . ' estimated pages',
        default => null,
    };
}

/**
 * Add proprietary values which GLPI can render in the printer's Cartridge tab.
 * Standard Printer-MIB percentages always win for the same property. Manufacturer
 * values are added only when their unit/enum is explicit; unknown codes are omitted.
 *
 * @return list<array<string, mixed>>
 */
function app_glpi_prepare_private_cartridge_updates(array $device, array $standardUpdates): array
{
    $updates = [];
    $used = [];
    foreach ($standardUpdates as $standard) {
        $key = app_glpi_sync_property_key((string) ($standard['property'] ?? ''));
        if ($key !== '') {
            $used[$key] = true;
        }
    }

    // HP LaserJet Common MIB provides indexed usage values, units, yield and
    // pages printed with a supply. The consumable-string object is read-write
    // in some published variants, so it is deliberately not queried; records
    // are labelled by their original table index rather than guessed as toner/drum.
    $hp = is_array($device['hp_private'] ?? null) ? $device['hp_private'] : [];
    $hpSupplies = is_array($hp['supplies'] ?? null) ? $hp['supplies'] : [];
    $hpRows = static function (array $table): array {
        $rows = [];
        foreach (($table['rows'] ?? []) as $row) {
            if (!is_array($row) || !isset($row['index'])) {
                continue;
            }
            $rows[(string) $row['index']] = $row['value'] ?? null;
        }
        return $rows;
    };
    $hpRemaining = $hpRows($hpSupplies['remaining_life'] ?? []);
    $hpUnits = $hpRows($hpSupplies['remaining_life_unit'] ?? []);
    $hpYield = $hpRows($hpSupplies['estimated_page_yield'] ?? []);
    $hpYieldUnits = $hpRows($hpSupplies['estimated_page_yield_unit'] ?? []);
    $hpPages = $hpRows($hpSupplies['pages_on_supply'] ?? []);
    $hpPixels = $hpRows($hpSupplies['kilo_pixels_on_supply'] ?? []);
    $hpStates = $hpRows($hpSupplies['supply_state'] ?? []);
    $hpIndexes = array_values(array_unique(array_merge(
        array_keys($hpRemaining), array_keys($hpYield), array_keys($hpPages), array_keys($hpPixels), array_keys($hpStates)
    )));
    sort($hpIndexes, SORT_NATURAL);
    foreach ($hpIndexes as $index) {
        $suffix = ' #' . $index;
        $remaining = filter_var($hpRemaining[$index] ?? null, FILTER_VALIDATE_INT);
        $unit = filter_var($hpUnits[$index] ?? null, FILTER_VALIDATE_INT);
        if ($remaining !== false && $remaining !== null) {
            $usageValue = app_glpi_hp_supply_usage_value((int) $remaining, $unit === false ? null : (int) $unit);
            if ($usageValue !== null) {
                app_glpi_append_cartridge_info_update($updates, $used, 'HP supply remaining pages' . $suffix, $usageValue, [
                    'source' => 'hp_laserjet_common_mib', 'index' => (string) $index, 'metric' => 'remaining_life',
                    'hp_unit_enum' => (int) $unit,
                ]);
            }
        }
        $yield = filter_var($hpYield[$index] ?? null, FILTER_VALIDATE_INT);
        $yieldUnit = filter_var($hpYieldUnits[$index] ?? null, FILTER_VALIDATE_INT);
        if ($yield !== false && $yield !== null && $yield >= 0 && in_array($yieldUnit, [1, 2], true)) {
            app_glpi_append_cartridge_info_update($updates, $used, 'HP estimated supply yield' . $suffix, $yield . ' page estimated yield', [
                'source' => 'hp_laserjet_common_mib', 'index' => (string) $index, 'metric' => 'estimated_page_yield',
            ]);
        }
        $pages = filter_var($hpPages[$index] ?? null, FILTER_VALIDATE_INT);
        if ($pages !== false && $pages !== null && $pages >= 0) {
            app_glpi_append_cartridge_info_update($updates, $used, 'HP pages printed with supply' . $suffix, $pages . ' impressions printed', [
                'source' => 'hp_laserjet_common_mib', 'index' => (string) $index, 'metric' => 'pages_on_supply',
            ]);
        }
        $pixels = filter_var($hpPixels[$index] ?? null, FILTER_VALIDATE_INT);
        if ($pixels !== false && $pixels !== null && $pixels >= 0) {
            app_glpi_append_cartridge_info_update($updates, $used, 'HP kilo-pixels on supply' . $suffix, $pixels . ' kilo-pixels', [
                'source' => 'hp_laserjet_common_mib', 'index' => (string) $index, 'metric' => 'kilo_pixels_on_supply',
            ]);
        }
        $state = filter_var($hpStates[$index] ?? null, FILTER_VALIDATE_INT);
        if ($state !== false && $state !== null && $state >= 0) {
            app_glpi_append_cartridge_info_update($updates, $used, 'HP supply state code' . $suffix, 'State code ' . $state, [
                'source' => 'hp_laserjet_common_mib', 'index' => (string) $index, 'metric' => 'supply_state_code',
            ]);
        }
    }

    // Brother toner states are enumerations, never percentages. Use them only
    // when Printer-MIB has not already provided the corresponding numeric level.
    $brother = is_array($device['brother_private'] ?? null) ? $device['brother_private'] : [];
    foreach (($brother['sections'] ?? []) as $section) {
        foreach (($section['rows'] ?? []) as $row) {
            $key = (string) ($row['key'] ?? '');
            $property = match ($key) {
                'toner_black' => 'tonerblack',
                'toner_cyan' => 'tonercyan',
                'toner_magenta' => 'tonermagenta',
                'toner_yellow' => 'toneryellow',
                default => null,
            };
            if ($property !== null) {
                $state = filter_var($row['value'] ?? null, FILTER_VALIDATE_INT);
                $stateText = match ($state) {
                    0 => 'OK',
                    1 => 'Low',
                    2 => 'No cartridge',
                    3 => 'Empty',
                    default => null,
                };
                if ($stateText !== null) {
                    app_glpi_append_cartridge_info_update($updates, $used, $property, $stateText, [
                        'source' => 'brother_mib', 'metric' => 'toner_status', 'status_code' => (int) $state,
                    ]);
                }
            }
            if ($key === 'estimated_pages_remaining') {
                $pages = filter_var($row['value'] ?? null, FILTER_VALIDATE_INT);
                if ($pages !== false && $pages !== null && $pages >= 0) {
                    app_glpi_append_cartridge_info_update($updates, $used, 'Brother estimated pages remaining', $pages . ' pages', [
                        'source' => 'brother_mib', 'metric' => 'estimated_pages_remaining',
                    ]);
                }
            }
        }
    }

    // Pantum publishes explicit percentage fields and cartridge model strings.
    // Keep a generic named property unless the model text unambiguously identifies
    // a color; never assume a mono printer merely because only one value exists.
    $pantum = is_array($device['pantum_private'] ?? null) ? $device['pantum_private'] : [];
    foreach (($pantum['sections'] ?? []) as $section) {
        foreach (($section['rows'] ?? []) as $row) {
            $key = (string) ($row['key'] ?? '');
            $raw = $row['value'] ?? null;
            if (in_array($key, ['toner_remaining_percent', 'drum_remaining_percent'], true)) {
                $percent = filter_var($raw, FILTER_VALIDATE_INT);
                if ($percent === false || $percent === null || $percent < 0 || $percent > 100) {
                    continue;
                }
                $modelKey = $key === 'toner_remaining_percent' ? 'toner_model' : 'drum_model';
                $modelText = '';
                foreach (($pantum['sections'] ?? []) as $candidateSection) {
                    foreach (($candidateSection['rows'] ?? []) as $candidate) {
                        if (($candidate['key'] ?? '') === $modelKey) {
                            $modelText = (string) ($candidate['value'] ?? '');
                        }
                    }
                }
                $color = app_glpi_supply_color($modelText, $modelText);
                $property = $key === 'toner_remaining_percent' ? 'Pantum toner' : 'Pantum drum';
                if ($color !== null) {
                    $property = ($key === 'toner_remaining_percent' ? 'toner' : 'drum') . $color;
                }
                app_glpi_append_cartridge_info_update($updates, $used, $property, (string) $percent, [
                    'source' => 'pantum_printer_mib', 'percentage' => (int) $percent, 'metric' => $key,
                ]);
                continue;
            }
            if ($key === 'current_toner_pages') {
                $pages = filter_var($raw, FILTER_VALIDATE_INT);
                if ($pages !== false && $pages !== null && $pages >= 0) {
                    app_glpi_append_cartridge_info_update($updates, $used, 'Pantum pages printed with current toner', $pages . ' impressions printed', [
                        'source' => 'pantum_printer_mib', 'metric' => 'current_toner_pages',
                    ]);
                }
                continue;
            }
            if ($key === 'toner_theoretical_yield') {
                $pages = filter_var($raw, FILTER_VALIDATE_INT);
                if ($pages !== false && $pages !== null && $pages > 0) {
                    app_glpi_append_cartridge_info_update($updates, $used, 'Pantum toner theoretical yield', $pages . ' impression estimated yield', [
                        'source' => 'pantum_printer_mib', 'metric' => 'toner_theoretical_yield',
                    ]);
                }
                continue;
            }
            if (in_array($key, ['toner_model', 'drum_model'], true)) {
                $model = app_glpi_cartridge_info_value($raw);
                if ($model !== null && !in_array(strtolower($model), ['unknown', 'n/a', 'none', 'not available'], true)) {
                    app_glpi_append_cartridge_info_update($updates, $used, $key === 'toner_model' ? 'Pantum toner model' : 'Pantum drum model', $model, [
                        'source' => 'pantum_printer_mib', 'metric' => $key,
                    ]);
                }
            }
        }
    }

    // OKI publishes current/max supply levels as DisplayString values. Preserve
    // them in GLPI as labeled text. Only treat them as percentages when the MIB's
    // unit string explicitly says percent and the current value is 0..100.
    $oki = is_array($device['oki_private'] ?? null) ? $device['oki_private'] : [];
    $okiByIndex = [];
    foreach (($oki['sections'] ?? []) as $section) {
        foreach (($section['rows'] ?? []) as $row) {
            $key = (string) ($row['key'] ?? '');
            $index = (string) ($row['index'] ?? '');
            if ($key !== '' && $index !== '' && ($row['value'] ?? null) !== null) {
                $okiByIndex[$index][$key] = (string) $row['value'];
            }
        }
    }
    foreach ($okiByIndex as $index => $row) {
        $unit = trim((string) ($row['toner_unit'] ?? ''));
        $description = trim((string) ($row['toner_description'] ?? ''));
        $current = app_glpi_cartridge_info_value($row['toner_current'] ?? null);
        $maximum = app_glpi_cartridge_info_value($row['toner_maximum'] ?? null);
        if ($current !== null) {
            $currentNumber = filter_var($current, FILTER_VALIDATE_INT);
            if ($currentNumber !== false && $currentNumber !== null && $currentNumber >= 0
                && $currentNumber <= 100 && preg_match('/(?:%|percent|percentage|porcentaje)/iu', $unit) === 1) {
                $color = app_glpi_supply_color(null, $description);
                $property = $color !== null ? 'toner' . $color : ('OKI toner level #' . $index);
                app_glpi_append_cartridge_info_update($updates, $used, $property, (string) $currentNumber, [
                    'source' => 'okidata_mib', 'percentage' => (int) $currentNumber, 'index' => (string) $index, 'metric' => 'toner_current_percent',
                ]);
            } else {
                $label = $description !== '' ? $description : ('supply #' . $index);
                $currentText = $current . ($unit !== '' ? ' ' . $unit : ' (unit not published)');
                app_glpi_append_cartridge_info_update($updates, $used, 'OKI toner ' . $label . ' current level', $currentText, [
                    'source' => 'okidata_mib', 'index' => (string) $index, 'metric' => 'toner_current_level',
                ]);
            }
        }
        if ($maximum !== null) {
            $label = $description !== '' ? $description : ('supply #' . $index);
            $maximumText = $maximum . ($unit !== '' ? ' ' . $unit : ' (unit not published)');
            app_glpi_append_cartridge_info_update($updates, $used, 'OKI toner ' . $label . ' maximum level', $maximumText, [
                'source' => 'okidata_mib', 'index' => (string) $index, 'metric' => 'toner_maximum_level',
            ]);
        }
        foreach (['drum' => 'Drum', 'belt' => 'Transfer belt', 'fuser' => 'Fuser'] as $component => $label) {
            $componentCurrent = app_glpi_cartridge_info_value($row[$component . '_current'] ?? null);
            $componentMaximum = app_glpi_cartridge_info_value($row[$component . '_maximum'] ?? null);
            if ($componentCurrent !== null) {
                app_glpi_append_cartridge_info_update($updates, $used, 'OKI ' . $label . ' current level #' . $index, $componentCurrent . ' (native MIB units)', [
                    'source' => 'okidata_mib', 'index' => (string) $index, 'metric' => $component . '_current_level',
                ]);
            }
            if ($componentMaximum !== null) {
                app_glpi_append_cartridge_info_update($updates, $used, 'OKI ' . $label . ' maximum level #' . $index, $componentMaximum . ' (native MIB units)', [
                    'source' => 'okidata_mib', 'index' => (string) $index, 'metric' => $component . '_maximum_level',
                ]);
            }
        }
    }

    // Xerox private supply rows contain identity metadata rather than levels.
    // Preserve reference/part number/description as text, never as a percentage.
    $xerox = is_array($device['xerox_private'] ?? null) ? $device['xerox_private'] : [];
    foreach (($xerox['tables']['supplies']['rows'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $index = trim((string) ($row['index'] ?? ''));
        $values = is_array($row['values'] ?? null) ? $row['values'] : [];
        foreach ([
            'description' => 'description',
            'part_number' => 'part number',
            'reference_oid' => 'reference',
            'type' => 'type code',
            'class' => 'class code',
        ] as $key => $label) {
            $value = app_glpi_cartridge_info_value($values[$key] ?? null);
            if ($value !== null) {
                app_glpi_append_cartridge_info_update($updates, $used, 'Xerox supply ' . $label . ' #' . $index, $value, [
                    'source' => 'xerox_printer_extension_mib', 'index' => $index, 'metric' => $key,
                ]);
            }
        }
    }

    // Samsung's private figures are component-life counters, not remaining
    // percentages. Store labeled cumulative values for reference only.
    $samsung = is_array($device['samsung_private'] ?? null) ? $device['samsung_private'] : [];
    foreach (($samsung['component_counters'] ?? []) as $key => $item) {
        if (!is_array($item)) {
            continue;
        }
        $value = filter_var($item['value'] ?? null, FILTER_VALIDATE_INT);
        if ($value === false || $value === null || $value < 0) {
            continue;
        }
        $label = trim((string) ($item['label'] ?? ucfirst((string) $key)));
        app_glpi_append_cartridge_info_update($updates, $used, 'Samsung ' . $label . ' counter', $value . ' counts', [
            'source' => 'samsung_printer_ext_mib', 'metric' => (string) $key,
        ]);
    }

    return $updates;
}

/**
 * Convert standard Printer-MIB and safely identified vendor supply data into GLPI
 * Printer_CartridgeInfo rows. This is the information table shown in the printer's
 * Cartridge tab; it does not create stock Cartridge assets or alter inventory.
 *
 * @return array<int, array<string, mixed>>
 */
function app_glpi_prepare_consumable_updates(array $supplies): array
{
    $typeMap = [
        3 => ['property' => 'toner', 'class' => 3, 'colored' => true],
        4 => ['property' => 'wastetoner', 'class' => 4, 'colored' => false],
        5 => ['property' => 'cartridge', 'class' => 3, 'colored' => true],
        6 => ['property' => 'cartridge', 'class' => 3, 'colored' => true],
        7 => ['property' => 'Ink ribbon', 'class' => 3, 'colored' => false],
        8 => ['property' => 'Waste ink', 'class' => 4, 'colored' => false],
        9 => ['property' => 'photoconductor', 'class' => 3, 'colored' => true],
        10 => ['property' => 'developer', 'class' => 3, 'colored' => false],
        11 => ['property' => 'Fuser oil', 'class' => 3, 'colored' => false],
        12 => ['property' => 'Solid wax', 'class' => 3, 'colored' => false],
        13 => ['property' => 'Ribbon wax', 'class' => 3, 'colored' => false],
        14 => ['property' => 'Waste wax', 'class' => 4, 'colored' => false],
        15 => ['property' => 'fuserkit', 'class' => 3, 'colored' => false],
        16 => ['property' => 'Corona wire', 'class' => 3, 'colored' => false],
        17 => ['property' => 'Fuser oil wick', 'class' => 3, 'colored' => false],
        18 => ['property' => 'cleaningkit', 'class' => 3, 'colored' => false],
        19 => ['property' => 'cleaningkit', 'class' => 3, 'colored' => false],
        20 => ['property' => 'transferkit', 'class' => 3, 'colored' => false],
        21 => ['property' => 'toner', 'class' => 3, 'colored' => true],
        22 => ['property' => 'Fuser oiler', 'class' => 3, 'colored' => false],
        23 => ['property' => 'Water', 'class' => 3, 'colored' => false],
        24 => ['property' => 'Waste water', 'class' => 4, 'colored' => false],
        25 => ['property' => 'Glue/water additive', 'class' => 3, 'colored' => false],
        26 => ['property' => 'Waste paper', 'class' => 4, 'colored' => false],
        27 => ['property' => 'Binding supply', 'class' => 3, 'colored' => false],
        28 => ['property' => 'Banding supply', 'class' => 3, 'colored' => false],
        29 => ['property' => 'Stitching wire', 'class' => 3, 'colored' => false],
        30 => ['property' => 'Shrink wrap', 'class' => 3, 'colored' => false],
        31 => ['property' => 'Paper wrap', 'class' => 3, 'colored' => false],
        32 => ['property' => 'staples', 'class' => 3, 'colored' => false],
        33 => ['property' => 'Inserts', 'class' => 3, 'colored' => false],
        34 => ['property' => 'Covers', 'class' => 3, 'colored' => false],
        35 => ['property' => 'toner', 'class' => 3, 'colored' => true],
        36 => ['property' => 'cartridge', 'class' => 3, 'colored' => true],
    ];

    $eligible = [];
    foreach ($supplies as $supply) {
        if (!is_array($supply)) {
            continue;
        }
        $type = filter_var($supply['type'] ?? null, FILTER_VALIDATE_INT);
        $class = ($supply['class'] ?? null) === null || ($supply['class'] ?? '') === ''
            ? null
            : filter_var($supply['class'], FILTER_VALIDATE_INT);
        if ($type === false || $class === false) {
            continue;
        }

        $description = trim((string) ($supply['description'] ?? ''));
        $mapping = $typeMap[(int) $type] ?? null;
        if ($mapping === null && $class !== null) {
            $mapping = app_glpi_generic_supply_mapping((int) $type, (int) $class, $description);
        }
        if ($mapping === null || ($class !== null && (int) $class !== $mapping['class'])) {
            continue;
        }
        $percentage = filter_var($supply['percentage'] ?? null, FILTER_VALIDATE_INT);
        if ($percentage === false || $percentage < 0 || $percentage > 100) {
            $percentage = null;
        }
        $level = filter_var($supply['level'] ?? null, FILTER_VALIDATE_INT);
        $maximum = filter_var($supply['max_capacity'] ?? null, FILTER_VALIDATE_INT);
        $unit = filter_var($supply['unit'] ?? null, FILTER_VALIDATE_INT);
        $validLevel = $level !== false && $level !== null && $level >= 0;
        $validMaximum = $maximum !== false && $maximum !== null && $maximum >= 0;
        $knownQuantityUnits = [3, 4, 7, 8, 11, 12, 13, 14, 15, 16, 17, 18];
        if ($percentage === null && (!$validLevel || !in_array($unit, $knownQuantityUnits, true))) {
            continue;
        }

        $color = app_glpi_supply_color(
            isset($supply['colorant']) ? (string) $supply['colorant'] : null,
            $description
        );
        $property = $mapping['property'];
        if ((int) $type === 36 && $color === 'black') {
            // GLPI exposes a specific native tag for matte black ink cartridges.
            $property = 'cartridgeblackmatte';
        } elseif ($mapping['colored'] && $color !== null) {
            $property .= $color;
        } elseif ($mapping['colored'] && $color === null) {
            // An uncolored row cannot be assigned to a CMYK slot. Keep its
            // original label as a distinct GLPI information property instead
            // of dropping it or selecting a color from the table order.
            $property = app_glpi_cartridge_info_value($description) ?? ('Supply ' . (string) ($supply['index'] ?? ''));
        }

        $value = $percentage !== null
            ? (string) $percentage
            : ((int) $level . ' ' . app_snmp_supply_unit_label($unit === false || $unit === null ? null : (int) $unit));
        $eligible[] = [
            'property' => $property,
            'base_property' => $mapping['property'],
            'colored' => $mapping['colored'],
            'percentage' => $percentage,
            'value' => $value,
            'description' => $description,
            'index' => (string) ($supply['index'] ?? ''),
            'type' => (int) $type,
            'class' => $class === false || $class === null ? null : (int) $class,
            'color' => $color,
            'level' => $validLevel ? (int) $level : null,
            'maximum' => $validMaximum ? (int) $maximum : null,
            'unit' => $unit === false || $unit === null ? null : (int) $unit,
        ];
    }

    if ($eligible === []) {
        return [];
    }

    usort($eligible, static fn (array $a, array $b): int => strnatcmp($a['index'], $b['index']));
    $updates = [];
    $used = [];
    foreach ($eligible as $supply) {
        $property = $supply['property'];
        if (isset($used[app_glpi_sync_property_key($property)])) {
            if ($property === 'tonerblack' && !isset($used['tonerblack2'])) {
                $property = 'tonerblack2';
            } else {
                $indexSuffix = $supply['index'] !== '' ? ' · ' . $supply['index'] : '';
                $property = trim($supply['description'] . $indexSuffix);
            }
        }
        $nativeProperty = $property;
        app_glpi_append_cartridge_info_update($updates, $used, $property, $supply['value'], [
            'percentage' => $supply['percentage'],
            'description' => $supply['description'],
            'index' => $supply['index'],
            'type' => $supply['type'],
            'color' => $supply['color'],
            'source' => 'printer_mib',
        ]);

        // GLPI exposes additional native tags for max/used/remaining values.
        // Populate them only where Printer-MIB provides an explicit page/sheet
        // count and both current and maximum values use that same unit.
        if ($supply['class'] === 3 && in_array($supply['unit'], [7, 8], true) && $supply['level'] !== null) {
            $unitText = $supply['unit'] === 8 ? 'sheets' : 'impressions';
            app_glpi_append_cartridge_info_update($updates, $used, $nativeProperty . 'remaining', $supply['level'] . ' ' . $unitText, [
                'description' => $supply['description'], 'index' => $supply['index'], 'source' => 'printer_mib', 'metric' => 'remaining_units',
            ]);
            if ($supply['maximum'] !== null) {
                app_glpi_append_cartridge_info_update($updates, $used, $nativeProperty . 'max', $supply['maximum'] . ' ' . $unitText, [
                    'description' => $supply['description'], 'index' => $supply['index'], 'source' => 'printer_mib', 'metric' => 'maximum_capacity',
                ]);
                if ($supply['maximum'] >= $supply['level']) {
                    app_glpi_append_cartridge_info_update($updates, $used, $nativeProperty . 'used', ($supply['maximum'] - $supply['level']) . ' ' . $unitText, [
                        'description' => $supply['description'], 'index' => $supply['index'], 'source' => 'printer_mib', 'metric' => 'used_units_derived',
                    ]);
                }
            }
        }
    }

    return $updates;
}

/** Prepare standard plus manufacturer-specific data for the GLPI Cartridge tab. */
function app_glpi_prepare_all_cartridge_info_updates(array $supplies, array $device): array
{
    $standard = app_glpi_prepare_consumable_updates($supplies);
    return array_merge($standard, app_glpi_prepare_private_cartridge_updates($device, $standard));
}

/** Backwards-compatible function name retained for callers from 1.1.20. */
function app_glpi_prepare_toner_updates(array $supplies): array
{
    return app_glpi_prepare_consumable_updates($supplies);
}

/** Extract a single GLPI item returned by the legacy API. */
function app_glpi_sync_item_payload(mixed $json): ?array
{
    if (!is_array($json)) {
        return null;
    }
    if (isset($json['data']) && is_array($json['data'])) {
        $json = $json['data'];
    }
    if (array_is_list($json)) {
        return isset($json[0]) && is_array($json[0]) ? $json[0] : null;
    }
    return $json;
}

/** Normalize GLPI cartridge-info property names for case-insensitive lookup. */
function app_glpi_sync_property_key(string $property): string
{
    $property = trim($property);
    return function_exists('mb_strtolower') ? mb_strtolower($property, 'UTF-8') : strtolower($property);
}

/** Normalize child resources returned by the legacy API. */
function app_glpi_sync_child_rows(mixed $json): array
{
    if (!is_array($json)) {
        return [];
    }
    if (isset($json['data']) && is_array($json['data'])) {
        $json = $json['data'];
    }
    if (isset($json['id']) || isset($json['property']) || isset($json['printermodels_id'])) {
        return [$json];
    }
    $rows = [];
    foreach ($json as $key => $row) {
        if (is_array($row) && (isset($row['property']) || isset($row['id']) || isset($row['printermodels_id']))) {
            if (!isset($row['id']) && is_numeric($key)) {
                $row['id'] = (int) $key;
            }
            $rows[] = $row;
        }
    }
    return $rows;
}

/** Keep only native cumulative counters stored in glpi_printerlogs. */
function app_glpi_prepare_printer_log_metrics(array $device, array $currentCounter): array
{
    $allowed = ['total_pages', 'bw_pages', 'color_pages', 'rv_pages', 'scanned', 'prints', 'bw_prints', 'color_prints', 'copies', 'bw_copies', 'color_copies', 'faxed'];
    $source = is_array($device['page_counters'] ?? null) ? $device['page_counters'] : [];

    // The already-validated Printer-MIB life counter is the only safe fallback
    // for total_pages. It is never reclassified as B/W or color.
    if (!array_key_exists('total_pages', $source) && ($currentCounter['value'] ?? null) !== null) {
        $source['total_pages'] = $currentCounter['value'];
    }

    $metrics = [];
    foreach ($allowed as $field) {
        if (!array_key_exists($field, $source)) {
            continue;
        }
        $value = filter_var($source[$field], FILTER_VALIDATE_INT);
        if ($value !== false && $value >= 0) {
            $metrics[$field] = (int) $value;
        }
    }
    return $metrics;
}

/** Resolve the calendar date from the authenticated GLPI session, not PHP/IIS local time. */
function app_glpi_session_date(array $response): ?string
{
    $session = $response['json']['session'] ?? null;
    $currentTime = is_array($session) ? (string) ($session['glpi_currenttime'] ?? '') : '';
    if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s|T|$)/', $currentTime, $matches) !== 1) {
        return null;
    }
    $date = $matches[1];
    [$year, $month, $day] = array_map('intval', explode('-', $date));
    return checkdate($month, $day, $year) ? $date : null;
}

/**
 * Read GLPI's authoritative session date with bounded retries.
 * A transient 5xx/429/timeout or an incomplete session response must not
 * silently suppress the daily PrinterLog point during a bulk/scheduled run.
 * No local server clock fallback is used: the date always comes from GLPI.
 *
 * @return array{date:?string,attempts:int,http_status:int,message:string}
 */
function app_glpi_read_session_date(callable $request, string $base, array $headers, int $maxAttempts = 3): array
{
    $maxAttempts = max(1, min(3, $maxAttempts));
    $delays = [150000, 350000];
    $lastResponse = ['status' => 0, 'body' => '', 'json' => null, 'headers' => []];
    $date = null;
    $attempts = 0;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $attempts = $attempt;
        try {
            $lastResponse = $request(rtrim($base, '/') . '/getFullSession', 'GET', $headers);
        } catch (Throwable $exception) {
            $lastResponse = [
                'status' => 0,
                'body' => $exception->getMessage(),
                'json' => null,
                'headers' => [],
            ];
        }

        $status = (int) ($lastResponse['status'] ?? 0);
        if ($status >= 200 && $status < 300) {
            $date = app_glpi_session_date($lastResponse);
            if ($date !== null) {
                return [
                    'date' => $date,
                    'attempts' => $attempts,
                    'http_status' => $status,
                    'message' => '',
                ];
            }
        }

        $transientStatus = $status === 0 || in_array($status, [408, 425, 429, 500, 502, 503, 504], true);
        $incompleteSession = $status >= 200 && $status < 300 && $date === null;
        if ((!$transientStatus && !$incompleteSession) || $attempt >= $maxAttempts) {
            break;
        }
        usleep($delays[$attempt - 1] ?? 350000);
    }

    $status = (int) ($lastResponse['status'] ?? 0);
    $message = app_glpi_safe_message($lastResponse);
    if ($status >= 200 && $status < 300 && $date === null) {
        $message = 'GLPI respondió correctamente, pero no devolvió session.glpi_currenttime con una fecha válida. ' . $message;
    }
    return [
        'date' => null,
        'attempts' => $attempts,
        'http_status' => $status,
        'message' => $message,
    ];
}

/** Read GLPI's native totalcount JSON field or the V1 Content-Range header. */
function app_glpi_response_collection_total(array $response): ?int
{
    $json = $response['json'] ?? null;
    if (is_array($json) && array_key_exists('totalcount', $json)) {
        $total = filter_var($json['totalcount'], FILTER_VALIDATE_INT);
        return $total !== false && $total >= 0 ? (int) $total : null;
    }

    // GLPI REST V1 returns child collections as a bare JSON array. Its total
    // is communicated in the HTTP Content-Range header, not in the body.
    $headers = $response['headers'] ?? [];
    if (!is_array($headers)) {
        return null;
    }
    $contentRange = '';
    foreach ($headers as $name => $value) {
        if (strcasecmp((string) $name, 'content-range') === 0 && is_scalar($value)) {
            $contentRange = trim((string) $value);
            break;
        }
    }
    if (preg_match('~/([0-9]+)$~', $contentRange, $matches) !== 1) {
        return null;
    }
    $total = filter_var($matches[1], FILTER_VALIDATE_INT);
    return $total !== false && $total >= 0 ? (int) $total : null;
}

/** Fetch the latest PrinterLog child rows in date-descending order. */
function app_glpi_read_printer_log_rows(callable $request, string $base, int $printerId, array $headers): array
{
    // PrinterLog has exactly one row per printer/date. Sorting by date DESC
    // means today's row (if present) and the most recent prior point are in
    // this bounded window; reading the entire lifetime history is unnecessary.
    $url = $base . '/Printer/' . $printerId . '/PrinterLog/?range=0-99&sort=date&order=DESC&get_hateoas=false';
    $response = $request($url, 'GET', $headers);
    if ((int) ($response['status'] ?? 0) < 200 || (int) ($response['status'] ?? 0) >= 300 || !is_array($response['json'] ?? null)) {
        return ['success' => false, 'rows' => [], 'total' => null, 'message' => app_glpi_safe_message($response)];
    }

    $json = $response['json'];
    $rows = app_glpi_sync_child_rows($json);
    $total = app_glpi_response_collection_total($response);
    $totalInferredFromShortPage = false;

    // Some GLPI V1 deployments (notably when exposed through /api.php/v1 or
    // a reverse proxy) return the documented bare JSON child array but omit
    // Content-Range. The request is explicitly bounded to range=0-99. If the
    // server returns fewer than 100 valid rows, the first page is complete;
    // an empty [] is therefore a valid empty history and the first daily point
    // may be created. A full 100-row page without a total remains ambiguous
    // and is rejected to avoid silently missing a newer or same-day row.
    $rawCollection = null;
    if (array_is_list($json)) {
        $rawCollection = $json;
    } elseif (isset($json['data']) && is_array($json['data']) && array_is_list($json['data'])) {
        // Also tolerate gateways that wrap the legacy array in a data key.
        $rawCollection = $json['data'];
    }
    if (
        $total === null
        && is_array($rawCollection)
        && count($rawCollection) < 100
        && count($rows) === count($rawCollection)
    ) {
        $total = count($rows);
        $totalInferredFromShortPage = true;
    }

    if ($total === null) {
        return ['success' => false, 'rows' => [], 'total' => null, 'message' => 'GLPI devolvió 100 filas de PrinterLog sin totalcount ni Content-Range. La primera página podría estar truncada; no se escribirá hasta poder verificar la lectura.'];
    }
    if ($total > 0 && $rows === []) {
        return ['success' => false, 'rows' => [], 'total' => $total, 'message' => 'GLPI indicó que existen registros PrinterLog, pero no devolvió los puntos más recientes.'];
    }
    if (array_is_list($json) && count($rows) < min($total, 100)) {
        return ['success' => false, 'rows' => [], 'total' => $total, 'message' => 'GLPI informó más registros PrinterLog de los que devolvió en la colección; no se usará una lectura incompleta.'];
    }
    usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));
    return [
        'success' => true,
        'rows' => $rows,
        'total' => $total,
        'total_inferred_from_short_page' => $totalInferredFromShortPage,
        'message' => '',
    ];
}

/**
 * Validate the one known Canon C55xx field reclassification without weakening
 * generic cumulative-counter regression protection. It is allowed only when
 * the previous GLPI row copied total_pages into copies and current C55xx 101/201
 * readings exactly match the new total_pages/copies fields.
 */
function app_glpi_canon_copy_counter_correction(array $baseline, array $metrics, array $metadata): ?array
{
    $canon = $metadata['canon_c55xx_reclassification'] ?? null;
    if (!is_array($canon)) {
        return null;
    }
    $sysObjectId = app_snmp_normalize_oid((string) ($canon['sys_object_id'] ?? ''));
    if (($canon['rule'] ?? '') !== 'canon_c55xx_101_to_201'
        || ($canon['enterprise_oid'] ?? '') !== '1.3.6.1.4.1.1602'
        || ($sysObjectId !== '1.3.6.1.4.1.1602' && !str_starts_with($sysObjectId, '1.3.6.1.4.1.1602.'))) {
        return null;
    }
    $total1 = filter_var($canon['total_1'] ?? null, FILTER_VALIDATE_INT);
    $copyTotal1 = filter_var($canon['copy_total_1'] ?? null, FILTER_VALIDATE_INT);
    $oldTotal = filter_var($baseline['total_pages'] ?? null, FILTER_VALIDATE_INT);
    $oldCopies = filter_var($baseline['copies'] ?? null, FILTER_VALIDATE_INT);
    $newTotal = filter_var($metrics['total_pages'] ?? null, FILTER_VALIDATE_INT);
    $newCopies = filter_var($metrics['copies'] ?? null, FILTER_VALIDATE_INT);
    if (
        $total1 === false || $copyTotal1 === false || $oldTotal === false || $oldCopies === false
        || $newTotal === false || $newCopies === false
        || min($total1, $copyTotal1, $oldTotal, $oldCopies, $newTotal, $newCopies) < 0
        || $newTotal !== $total1 || $newCopies !== $copyTotal1
        || $oldCopies !== $oldTotal || $newTotal < $oldTotal
        || $newCopies >= $oldCopies
    ) {
        return null;
    }
    return [
        'rule' => 'canon_c55xx_101_to_201',
        'total_1' => $total1,
        'copy_total_1' => $copyTotal1,
        'previous_total_pages' => $oldTotal,
        'previous_copies' => $oldCopies,
    ];
}

/**
 * Read an identity from a previously persisted successful GLPI sync result.
 *
 * @return array{type:string,value:string}|null
 */
function app_glpi_sync_result_identity_evidence(array $result): ?array
{
    $type = trim((string) ($result['identity_type'] ?? ''));
    $value = trim((string) ($result['identity_value'] ?? ''));
    if ($value === '' && $type === 'serial') $value = trim((string) ($result['serial'] ?? ''));
    if ($value === '' && $type === 'uuid_mac') $value = trim((string) ($result['identity_mac'] ?? ''));
    if (!in_array($type, ['serial', 'uuid_mac'], true) || $value === '') return null;
    $serial = trim((string) ($result['serial'] ?? ''));
    if ($serial === '' && $type === 'serial') $serial = $value;
    $mac = app_normalize_mac_address($result['identity_mac'] ?? null);
    if ($mac === null && $type === 'uuid_mac') $mac = app_normalize_mac_address($value);
    return ['identity' => ['type' => $type, 'value' => $value], 'serial' => $serial, 'mac' => $mac ?? ''];
}

function app_glpi_printer_identity_equivalent(array $left, array $right): bool
{
    $a = $left['identity'] ?? $left;
    $b = $right['identity'] ?? $right;
    $as = trim((string) ($left['serial'] ?? ''));
    $bs = trim((string) ($right['serial'] ?? ''));

    // Two verified serials take precedence over every fallback identifier.
    // A shared/reused MAC must never conceal a physical printer replacement.
    if ($as !== '' && $bs !== '') return hash_equals($as, $bs);

    // The selected identity itself is authoritative when one side lacks
    // corroborating serial evidence.
    if (is_array($a) && is_array($b) && ($a['type'] ?? null) === ($b['type'] ?? null)
        && trim((string) ($a['value'] ?? '')) !== ''
        && trim((string) ($a['value'] ?? '')) === trim((string) ($b['value'] ?? ''))) return true;

    // MAC is only a bridge when at least one verified serial is unavailable.
    $am = app_normalize_mac_address($left['mac'] ?? $left['identity_mac'] ?? null);
    $bm = app_normalize_mac_address($right['mac'] ?? $right['identity_mac'] ?? null);
    return $am !== null && $bm !== null && hash_equals($am, $bm);
}

/** Read only a verified GLPI calendar date. Do not use PHP/IIS local time. */
function app_glpi_sync_result_date(array $result): ?string
{
    $date = trim((string) ($result['printer_log']['date'] ?? ''));
    if (preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/D', $date, $m) !== 1
        || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;
    return $date;
}

function app_glpi_identity_next_date(string $date): string
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('La fecha del ciclo de identidad de impresora no es válida.');
    }
    return $parsed->modify('+1 day')->format('Y-m-d');
}

function app_glpi_store_printer_identity_state(
    PDO $db, int $printerId, array $active, ?array $pending, ?string $detectedDate, ?string $effectiveDate,
    ?int $glpiPrinterId = null, array $activeEvidence = [], array $pendingEvidence = []
): void {
    $statement = $db->prepare(<<<'SQL'
        INSERT INTO glpi_printer_identity_state (
            printer_id, active_identity_type, active_identity_value, pending_identity_type, pending_identity_value,
            replacement_detected_date, reset_effective_date, updated_at, glpi_printer_id,
            active_serial, active_uuid_mac, pending_serial, pending_uuid_mac
        ) VALUES (
            :printer_id, :active_type, :active_value, :pending_type, :pending_value, :detected_date,
            :effective_date, :updated_at, :asset_id, :active_serial, :active_mac, :pending_serial, :pending_mac
        )
        ON CONFLICT(printer_id) DO UPDATE SET
            active_identity_type = excluded.active_identity_type,
            active_identity_value = excluded.active_identity_value,
            pending_identity_type = excluded.pending_identity_type,
            pending_identity_value = excluded.pending_identity_value,
            replacement_detected_date = excluded.replacement_detected_date,
            reset_effective_date = excluded.reset_effective_date,
            updated_at = excluded.updated_at,
            glpi_printer_id = COALESCE(excluded.glpi_printer_id, glpi_printer_identity_state.glpi_printer_id),
            active_serial = CASE
                WHEN excluded.glpi_printer_id IS NOT NULL
                    AND excluded.glpi_printer_id IS NOT glpi_printer_identity_state.glpi_printer_id
                THEN NULLIF(excluded.active_serial, '')
                ELSE COALESCE(NULLIF(excluded.active_serial, ''), glpi_printer_identity_state.active_serial)
            END,
            active_uuid_mac = CASE
                WHEN excluded.glpi_printer_id IS NOT NULL
                    AND excluded.glpi_printer_id IS NOT glpi_printer_identity_state.glpi_printer_id
                THEN NULLIF(excluded.active_uuid_mac, '')
                ELSE COALESCE(NULLIF(excluded.active_uuid_mac, ''), glpi_printer_identity_state.active_uuid_mac)
            END,
            reset_snapshot_json = CASE
                WHEN (excluded.glpi_printer_id IS NOT NULL
                        AND excluded.glpi_printer_id IS NOT glpi_printer_identity_state.glpi_printer_id)
                    OR excluded.pending_identity_type IS NOT glpi_printer_identity_state.pending_identity_type
                    OR excluded.pending_identity_value IS NOT glpi_printer_identity_state.pending_identity_value
                THEN NULL ELSE glpi_printer_identity_state.reset_snapshot_json
            END,
            reset_counter_attempted = CASE
                WHEN (excluded.glpi_printer_id IS NOT NULL
                        AND excluded.glpi_printer_id IS NOT glpi_printer_identity_state.glpi_printer_id)
                    OR excluded.pending_identity_type IS NOT glpi_printer_identity_state.pending_identity_type
                    OR excluded.pending_identity_value IS NOT glpi_printer_identity_state.pending_identity_value
                THEN 0 ELSE glpi_printer_identity_state.reset_counter_attempted
            END,
            reset_counter_verified = CASE
                WHEN (excluded.glpi_printer_id IS NOT NULL
                        AND excluded.glpi_printer_id IS NOT glpi_printer_identity_state.glpi_printer_id)
                    OR excluded.pending_identity_type IS NOT glpi_printer_identity_state.pending_identity_type
                    OR excluded.pending_identity_value IS NOT glpi_printer_identity_state.pending_identity_value
                THEN 0 ELSE glpi_printer_identity_state.reset_counter_verified
            END,
            reset_log_attempted = CASE
                WHEN (excluded.glpi_printer_id IS NOT NULL
                        AND excluded.glpi_printer_id IS NOT glpi_printer_identity_state.glpi_printer_id)
                    OR excluded.pending_identity_type IS NOT glpi_printer_identity_state.pending_identity_type
                    OR excluded.pending_identity_value IS NOT glpi_printer_identity_state.pending_identity_value
                THEN 0 ELSE glpi_printer_identity_state.reset_log_attempted
            END,
            reset_log_verified = CASE
                WHEN (excluded.glpi_printer_id IS NOT NULL
                        AND excluded.glpi_printer_id IS NOT glpi_printer_identity_state.glpi_printer_id)
                    OR excluded.pending_identity_type IS NOT glpi_printer_identity_state.pending_identity_type
                    OR excluded.pending_identity_value IS NOT glpi_printer_identity_state.pending_identity_value
                THEN 0 ELSE glpi_printer_identity_state.reset_log_verified
            END,
            pending_serial = excluded.pending_serial, pending_uuid_mac = excluded.pending_uuid_mac
    SQL);
    $statement->execute([
        ':printer_id' => $printerId, ':active_type' => $active['type'], ':active_value' => $active['value'],
        ':pending_type' => $pending['type'] ?? null, ':pending_value' => $pending['value'] ?? null,
        ':detected_date' => $detectedDate, ':effective_date' => $effectiveDate, ':updated_at' => gmdate('Y-m-d H:i:s'),
        ':asset_id' => $glpiPrinterId, ':active_serial' => trim((string) ($activeEvidence['serial'] ?? '')),
        ':active_mac' => app_normalize_mac_address($activeEvidence['mac'] ?? null) ?? '',
        ':pending_serial' => $pending === null ? null : trim((string) ($pendingEvidence['serial'] ?? '')),
        ':pending_mac' => $pending === null ? null : (app_normalize_mac_address($pendingEvidence['mac'] ?? null) ?? ''),
    ]);
}

function app_glpi_printer_identity_state(PDO $db, int $printerId): ?array
{
    $statement = $db->prepare('SELECT * FROM glpi_printer_identity_state WHERE printer_id = :id LIMIT 1');
    $statement->execute([':id' => $printerId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function app_glpi_store_printer_identity_reset_snapshot(PDO $db, int $printerId, int $assetId, array $snapshot): void
{
    $statement = $db->prepare(<<<'SQL'
        UPDATE glpi_printer_identity_state
        SET reset_snapshot_json = :snapshot, reset_counter_attempted = 0, reset_counter_verified = 0,
            reset_log_attempted = 0, reset_log_verified = 0, updated_at = :now
        WHERE printer_id = :printer_id AND glpi_printer_id = :asset_id
          AND pending_identity_type = :identity_type AND pending_identity_value = :identity_value
    SQL);
    $statement->execute([
        ':snapshot' => json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ':now' => gmdate('Y-m-d H:i:s'), ':printer_id' => $printerId, ':asset_id' => $assetId,
        ':identity_type' => (string) ($snapshot['identity_type'] ?? ''), ':identity_value' => (string) ($snapshot['identity_value'] ?? ''),
    ]);
    if ($statement->rowCount() !== 1) throw new RuntimeException('No se pudo guardar el punto de recuperación del cambio de impresora.');
}

function app_glpi_mark_printer_identity_reset_attempt(PDO $db, int $printerId, int $assetId, string $resource, bool $attempted): void
{
    $column = match ($resource) {
        'counter' => 'reset_counter_attempted',
        'log' => 'reset_log_attempted',
        default => throw new InvalidArgumentException('Recurso de reinicio no válido.'),
    };
    $statement = $db->prepare('UPDATE glpi_printer_identity_state SET ' . $column . ' = :attempted, updated_at = :now WHERE printer_id = :printer_id AND glpi_printer_id = :asset_id');
    $statement->execute([
        ':attempted' => $attempted ? 1 : 0,
        ':now' => gmdate('Y-m-d H:i:s'),
        ':printer_id' => $printerId,
        ':asset_id' => $assetId,
    ]);
    if ($statement->rowCount() !== 1) throw new RuntimeException('No se pudo guardar el estado del intento ' . $resource . '.');
}

function app_glpi_mark_printer_identity_reset(PDO $db, int $printerId, int $assetId, string $resource): void
{
    $column = match ($resource) { 'counter' => 'reset_counter_verified', 'log' => 'reset_log_verified', default => throw new InvalidArgumentException('Recurso de reinicio no válido.') };
    $attempted = $resource === 'counter' ? 'reset_counter_attempted' : 'reset_log_attempted';
    $statement = $db->prepare('UPDATE glpi_printer_identity_state SET ' . $column . ' = 1, ' . $attempted . ' = 1, updated_at = :now WHERE printer_id = :printer_id AND glpi_printer_id = :asset_id');
    $statement->execute([':now' => gmdate('Y-m-d H:i:s'), ':printer_id' => $printerId, ':asset_id' => $assetId]);
    if ($statement->rowCount() !== 1) throw new RuntimeException('No se pudo persistir la verificación del recurso ' . $resource . '.');
}

function app_glpi_reconcile_printer_identity_reset(
    PDO $db, callable $request, string $base, array $headers, int $localPrinterId, int $glpiPrinterId,
    string $identityType, string $identityValue, string $glpiDate, ?string $serial, ?string $mac,
    ?int $counterValue, array $printerLogMetrics, array $counterMappingMetadata, array $printerData,
    ?string $verifiedIdentityType = null, ?string $verifiedIdentityValue = null
): array {
    $verifiedIdentityType ??= $identityType;
    $verifiedIdentityValue ??= $identityValue;
    $state = app_glpi_printer_identity_state($db, $localPrinterId);
    if (!is_array($state) || (int) ($state['glpi_printer_id'] ?? 0) !== $glpiPrinterId
        || (string) ($state['pending_identity_type'] ?? '') !== $identityType
        || (string) ($state['pending_identity_value'] ?? '') !== $identityValue) {
        return ['success' => false, 'message' => 'El ciclo pendiente no corresponde al activo y a la identidad GLPI verificados.'];
    }
    $encoded = trim((string) ($state['reset_snapshot_json'] ?? ''));
    if ($encoded === '') {
        if ($counterValue === null || $counterValue < 0) return ['success' => false, 'message' => 'No hay contador SNMP válido para completar el reinicio.'];
        $effectiveDate = trim((string) ($state['reset_effective_date'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $effectiveDate) !== 1
            || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $glpiDate) !== 1) {
            return ['success' => false, 'message' => 'No hay una fecha efectiva y una fecha GLPI de muestreo válidas para guardar el reinicio.'];
        }
        $snapshot = [
            'glpi_printer_id' => $glpiPrinterId, 'identity_type' => $identityType, 'identity_value' => $identityValue,
            'verified_identity_type' => $verifiedIdentityType, 'verified_identity_value' => $verifiedIdentityValue,
            'serial' => trim((string) $serial), 'mac' => app_normalize_mac_address($mac) ?? '',
            'effective_date' => $effectiveDate, 'sample_date' => $glpiDate,
            'counter_value' => $counterValue, 'printer_log_metrics' => $printerLogMetrics,
            'counter_mapping_metadata' => $counterMappingMetadata,
        ];
        app_glpi_store_printer_identity_reset_snapshot($db, $localPrinterId, $glpiPrinterId, $snapshot);
        $state = app_glpi_printer_identity_state($db, $localPrinterId) ?? $state;
    } else {
        $snapshot = json_decode($encoded, true);
        if (!is_array($snapshot) || (int) ($snapshot['glpi_printer_id'] ?? 0) !== $glpiPrinterId
            || (string) ($snapshot['identity_type'] ?? '') !== $identityType || (string) ($snapshot['identity_value'] ?? '') !== $identityValue) {
            return ['success' => false, 'message' => 'El punto de recuperación no coincide con la impresora pendiente; se bloquearon nuevas escrituras.'];
        }
    }
    $sampleDate = trim((string) ($snapshot['sample_date'] ?? ''));
    $effectiveDate = trim((string) ($snapshot['effective_date'] ?? ''));
    $counter = filter_var($snapshot['counter_value'] ?? null, FILTER_VALIDATE_INT);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $sampleDate) !== 1
        || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $effectiveDate) !== 1
        || $counter === false || $counter === null || $counter < 0) {
        return ['success' => false, 'message' => 'El snapshot no contiene fecha de muestreo, fecha efectiva y contador válidos.'];
    }

    $resetWrites = [];
    $verifiedPrinterData = $printerData;
    if ((int) ($state['reset_counter_verified'] ?? 0) !== 1) {
        $current = filter_var($printerData['last_pages_counter'] ?? null, FILTER_VALIDATE_INT);
        if ($current === false || $current === null || $current < 0) return ['success' => false, 'message' => 'GLPI no devolvió last_pages_counter verificable.'];
        if ((int) $current !== (int) $counter) {
            app_glpi_mark_printer_identity_reset_attempt($db, $localPrinterId, $glpiPrinterId, 'counter', true);
            $put = $request($base . '/Printer/' . $glpiPrinterId, 'PUT', $headers,
                json_encode(['input' => ['last_pages_counter' => (int) $counter]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (!app_glpi_sync_response_ok($put)) {
                $httpStatus = (int) ($put['status'] ?? 0);
                if ($httpStatus >= 400 && $httpStatus < 500 && $httpStatus !== 408) {
                    app_glpi_mark_printer_identity_reset_attempt($db, $localPrinterId, $glpiPrinterId, 'counter', false);
                }
                return ['success' => false, 'message' => 'No se pudo actualizar last_pages_counter: ' . app_glpi_safe_message($put)];
            }
        }
        $verify = app_glpi_catalog_read_request($request, $base . '/Printer/' . $glpiPrinterId, $headers);
        $verified = app_glpi_sync_item_payload($verify['json'] ?? null);
        $actual = filter_var($verified['last_pages_counter'] ?? null, FILTER_VALIDATE_INT);
        if ((int) ($verify['status'] ?? 0) < 200 || (int) ($verify['status'] ?? 0) >= 300 || !is_array($verified)
            || !app_glpi_identity_matches($verified, $verifiedIdentityType, $verifiedIdentityValue)
            || $actual === false || $actual === null || (int) $actual !== (int) $counter) {
            return ['success' => false, 'message' => 'El GET posterior no confirmó el contador y la identidad verificada del nuevo activo GLPI.'];
        }
        $verifiedPrinterData = $verified;
        if ((int) $current !== (int) $counter) {
            $resetWrites[] = [
                'method' => 'PUT', 'resource' => 'Printer/' . $glpiPrinterId,
                'fields' => ['last_pages_counter' => (int) $counter], 'verified_by_readback' => true,
            ];
        }
        app_glpi_mark_printer_identity_reset($db, $localPrinterId, $glpiPrinterId, 'counter');
    } else {
        $verify = app_glpi_catalog_read_request($request, $base . '/Printer/' . $glpiPrinterId, $headers);
        $verified = app_glpi_sync_item_payload($verify['json'] ?? null);
        $actual = filter_var($verified['last_pages_counter'] ?? null, FILTER_VALIDATE_INT);
        if ((int) ($verify['status'] ?? 0) < 200 || (int) ($verify['status'] ?? 0) >= 300 || !is_array($verified)
            || !app_glpi_identity_matches($verified, $verifiedIdentityType, $verifiedIdentityValue)
            || $actual === false || $actual === null) {
            return ['success' => false, 'message' => 'No se pudo releer el contador GLPI ya verificado durante la recuperación.'];
        }
        $verifiedPrinterData = $verified;
    }

    $state = app_glpi_printer_identity_state($db, $localPrinterId) ?? $state;
    $logResult = ['status' => 'no_metrics', 'date' => $sampleDate, 'glpi_printer_id' => $glpiPrinterId,
        'fields' => [], 'writes' => [], 'message' => 'No había métricas PrinterLog para este muestreo.'];
    if ((int) ($state['reset_log_verified'] ?? 0) !== 1) {
        $metrics = is_array($snapshot['printer_log_metrics'] ?? null) ? $snapshot['printer_log_metrics'] : [];
        if ($metrics === []) {
            app_glpi_mark_printer_identity_reset($db, $localPrinterId, $glpiPrinterId, 'log');
        } else {
            app_glpi_mark_printer_identity_reset_attempt($db, $localPrinterId, $glpiPrinterId, 'log', true);
            $logResult = app_glpi_sync_printer_log(
                $request, $base, $glpiPrinterId, $headers, $sampleDate, $metrics, (int) $counter,
                is_array($snapshot['counter_mapping_metadata'] ?? null) ? $snapshot['counter_mapping_metadata'] : [], true
            );
            $status = (string) ($logResult['status'] ?? '');
            if (!in_array($status, ['created_verified', 'updated_verified'], true)
                && !str_starts_with($status, 'created_verified_with_reset_fields')
                && !str_starts_with($status, 'updated_verified_with_reset_fields')) {
                $httpStatus = (int) ($logResult['http_status'] ?? 0);
                if ($httpStatus >= 400 && $httpStatus < 500 && $httpStatus !== 408) {
                    app_glpi_mark_printer_identity_reset_attempt($db, $localPrinterId, $glpiPrinterId, 'log', false);
                }
                return ['success' => false, 'message' => 'El PrinterLog de ' . $sampleDate . ' no quedó verificado: ' . (string) ($logResult['message'] ?? $status),
                    'printer_log_result' => $logResult, 'writes' => $resetWrites, 'printer_data' => $verifiedPrinterData];
            }
            app_glpi_mark_printer_identity_reset($db, $localPrinterId, $glpiPrinterId, 'log');
            foreach (($logResult['writes'] ?? []) as $write) $resetWrites[] = $write;
        }
    } else {
        $logResult = ['status' => 'already_verified', 'date' => $sampleDate, 'glpi_printer_id' => $glpiPrinterId,
            'fields' => is_array($snapshot['printer_log_metrics'] ?? null) ? $snapshot['printer_log_metrics'] : [],
            'writes' => [], 'message' => 'El PrinterLog del primer muestreo elegible ya quedó verificado.'];
    }

    $state = app_glpi_printer_identity_state($db, $localPrinterId) ?? $state;
    if ((int) ($state['reset_counter_verified'] ?? 0) !== 1 || (int) ($state['reset_log_verified'] ?? 0) !== 1) {
        return ['success' => false, 'message' => 'El reinicio sigue pendiente hasta verificar el contador y el PrinterLog.'];
    }
    app_glpi_commit_printer_identity_cycle($db, $localPrinterId, $identityType, $identityValue, $glpiPrinterId);
    return [
        'success' => true, 'effective_date' => $effectiveDate, 'sample_date' => $sampleDate,
        'printer_data' => $verifiedPrinterData, 'counter_value' => (int) ($verifiedPrinterData['last_pages_counter'] ?? $counter),
        'printer_log_result' => $logResult, 'writes' => $resetWrites,
        'message' => 'El contador actual y el PrinterLog del muestreo ' . $sampleDate . ' se verificaron; el ciclo quedó confirmado para la fecha efectiva ' . $effectiveDate . '.',
    ];
}
function app_glpi_prepare_printer_identity_cycle(
    PDO $db, int $printerId, string $identityType, string $identityValue, string $glpiDate,
    ?int $glpiPrinterId = null, ?string $serial = null, ?string $mac = null
): array {
    if ($printerId < 1 || !in_array($identityType, ['serial', 'uuid_mac'], true) || trim($identityValue) === '') {
        throw new InvalidArgumentException('No se puede preparar el ciclo de identidad sin una identidad física verificada.');
    }
    if (preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/D', $glpiDate, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        throw new InvalidArgumentException('GLPI no proporcionó una fecha válida para el ciclo de identidad.');
    }
    if ($glpiPrinterId !== null && $glpiPrinterId < 1) throw new InvalidArgumentException('El activo GLPI no tiene un ID válido.');

    $current = ['type' => $identityType, 'value' => trim($identityValue)];
    $currentEvidence = ['identity' => $current, 'serial' => trim((string) $serial), 'mac' => app_normalize_mac_address($mac) ?? ''];
    if ($currentEvidence['serial'] === '' && $identityType === 'serial') $currentEvidence['serial'] = $identityValue;
    if ($currentEvidence['mac'] === '' && $identityType === 'uuid_mac') $currentEvidence['mac'] = app_normalize_mac_address($identityValue) ?? '';

    $state = app_glpi_printer_identity_state($db, $printerId);
    if (is_array($state)) {
        $stateAsset = (int) ($state['glpi_printer_id'] ?? 0);
        if ($stateAsset < 1 && $glpiPrinterId !== null) {
            $latest = $db->prepare('SELECT result_json FROM glpi_sync_runs WHERE printer_id = :id AND success = 1 ORDER BY id DESC LIMIT 1');
            $latest->execute([':id' => $printerId]);
            $latestResult = json_decode((string) ($latest->fetchColumn() ?: ''), true);
            $stateAsset = is_array($latestResult) ? (int) ($latestResult['glpi_printer_id'] ?? 0) : 0;
            if ($stateAsset === $glpiPrinterId) $db->prepare('UPDATE glpi_printer_identity_state SET glpi_printer_id = :asset WHERE printer_id = :id')->execute([':asset' => $glpiPrinterId, ':id' => $printerId]);
        }
        if ($glpiPrinterId !== null && $stateAsset !== $glpiPrinterId) {
            app_glpi_store_printer_identity_state($db, $printerId, $current, null, null, null, $glpiPrinterId, $currentEvidence);
            return ['action' => 'normal', 'active_identity' => $current, 'pending_identity' => null, 'detected_date' => null, 'effective_date' => null, 'asset_changed' => true];
        }
        $active = ['type' => (string) $state['active_identity_type'], 'value' => (string) $state['active_identity_value']];
        $activeEvidence = ['identity' => $active, 'serial' => trim((string) ($state['active_serial'] ?? '')), 'mac' => app_normalize_mac_address($state['active_uuid_mac'] ?? null) ?? ''];
        if ($activeEvidence['serial'] === '' && $active['type'] === 'serial') $activeEvidence['serial'] = $active['value'];
        if ($activeEvidence['mac'] === '' && $active['type'] === 'uuid_mac') $activeEvidence['mac'] = app_normalize_mac_address($active['value']) ?? '';
        $pending = trim((string) ($state['pending_identity_type'] ?? '')) !== '' && trim((string) ($state['pending_identity_value'] ?? '')) !== ''
            ? ['type' => (string) $state['pending_identity_type'], 'value' => (string) $state['pending_identity_value']] : null;
        $pendingEvidence = ['identity' => $pending ?? [], 'serial' => trim((string) ($state['pending_serial'] ?? '')), 'mac' => app_normalize_mac_address($state['pending_uuid_mac'] ?? null) ?? ''];
        if ($pending !== null && $pendingEvidence['serial'] === '' && $pending['type'] === 'serial') $pendingEvidence['serial'] = $pending['value'];
        if ($pending !== null && $pendingEvidence['mac'] === '' && $pending['type'] === 'uuid_mac') $pendingEvidence['mac'] = app_normalize_mac_address($pending['value']) ?? '';
        $partial = trim((string) ($state['reset_snapshot_json'] ?? '')) !== ''
            && (
                (int) ($state['reset_counter_attempted'] ?? 0) === 1
                || (int) ($state['reset_log_attempted'] ?? 0) === 1
                || (int) ($state['reset_counter_verified'] ?? 0) === 1
                || (int) ($state['reset_log_verified'] ?? 0) === 1
            );

        if ($pending !== null && app_glpi_printer_identity_equivalent($currentEvidence, $pendingEvidence)) {
            $effective = (string) ($state['reset_effective_date'] ?? '');
            if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $effective) !== 1) throw new RuntimeException('El cambio pendiente no tiene fecha efectiva válida.');
            return ['action' => strcmp($glpiDate, $effective) >= 0 ? 'reset' : 'defer', 'active_identity' => $active, 'pending_identity' => $pending,
                'detected_date' => (string) ($state['replacement_detected_date'] ?? ''), 'effective_date' => $effective];
        }
        if ($pending !== null) {
            if ($partial) return ['action' => 'blocked', 'active_identity' => $active, 'pending_identity' => $pending,
                'detected_date' => (string) ($state['replacement_detected_date'] ?? ''), 'effective_date' => (string) ($state['reset_effective_date'] ?? ''),
                'reason' => 'Hay un reinicio parcial aplicado a otra identidad. Se bloqueó el ciclo para no perder la reconciliación del primer intento.'];
            if (app_glpi_printer_identity_equivalent($currentEvidence, $activeEvidence)) {
                app_glpi_store_printer_identity_state($db, $printerId, $active, null, null, null, $glpiPrinterId, $activeEvidence);
                return ['action' => 'normal', 'active_identity' => $active, 'pending_identity' => null, 'detected_date' => null, 'effective_date' => null];
            }
        } elseif (app_glpi_printer_identity_equivalent($currentEvidence, $activeEvidence)) {
            $merged = ['identity' => $active, 'serial' => $currentEvidence['serial'] ?: $activeEvidence['serial'],
                'mac' => $currentEvidence['mac'] ?: $activeEvidence['mac']];
            app_glpi_store_printer_identity_state($db, $printerId, $active, null, null, null, $glpiPrinterId, $merged);
            return ['action' => 'normal', 'active_identity' => $active, 'pending_identity' => null, 'detected_date' => null, 'effective_date' => null];
        }
        $detected = $glpiDate;
        $effective = app_glpi_identity_next_date($detected);
        app_glpi_store_printer_identity_state($db, $printerId, $active, $current, $detected, $effective, $glpiPrinterId, $activeEvidence, $currentEvidence);
        return ['action' => 'defer', 'active_identity' => $active, 'pending_identity' => $current, 'detected_date' => $detected, 'effective_date' => $effective];
    }

    // Read the full history rather than a fixed 100-row tail; the preceding
    // physical printer may be farther back after many successful replacement polls.
    $query = $db->prepare('SELECT result_json FROM glpi_sync_runs WHERE printer_id = :id AND success = 1 ORDER BY id DESC');
    $query->execute([':id' => $printerId]);
    $history = [];
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $result = json_decode((string) $json, true);
        if (!is_array($result) || ($glpiPrinterId !== null && (int) ($result['glpi_printer_id'] ?? 0) !== $glpiPrinterId)) continue;
        $evidence = app_glpi_sync_result_identity_evidence($result);
        if ($evidence !== null) $history[] = ['evidence' => $evidence, 'date' => app_glpi_sync_result_date($result)];
    }
    $active = $current; $activeEvidence = $currentEvidence; $pending = null; $pendingEvidence = []; $detectedDate = null;
    if ($history !== []) {
        $latest = $history[0]['evidence'];
        if (!app_glpi_printer_identity_equivalent($latest, $currentEvidence)) {
            $active = $latest['identity']; $activeEvidence = $latest; $pending = $current; $pendingEvidence = $currentEvidence; $detectedDate = $glpiDate;
        } else {
            $firstCurrentDate = null; $previous = null;
            foreach ($history as $entry) {
                if (app_glpi_printer_identity_equivalent($entry['evidence'], $currentEvidence)) {
                    if ($entry['date'] !== null) $firstCurrentDate = $entry['date'];
                    continue;
                }
                $previous = $entry['evidence']; break;
            }
            if ($previous !== null) {
                $active = $previous['identity']; $activeEvidence = $previous; $pending = $current; $pendingEvidence = $currentEvidence;
                // Historical successful syncs can contain a local sync timestamp but no
                // authoritative GLPI PrinterLog date (for example, consumable-only
                // runs). Never derive GLPI calendar boundaries from PHP/IIS time.
                $detectedDate = $firstCurrentDate ?? $glpiDate;
            }
        }
    }
    if ($pending === null) {
        app_glpi_store_printer_identity_state($db, $printerId, $active, null, null, null, $glpiPrinterId, $activeEvidence);
        return ['action' => 'normal', 'active_identity' => $active, 'pending_identity' => null, 'detected_date' => null, 'effective_date' => null];
    }
    $effective = app_glpi_identity_next_date((string) $detectedDate);
    app_glpi_store_printer_identity_state($db, $printerId, $active, $pending, $detectedDate, $effective, $glpiPrinterId, $activeEvidence, $pendingEvidence);
    return ['action' => strcmp($glpiDate, $effective) >= 0 ? 'reset' : 'defer', 'active_identity' => $active, 'pending_identity' => $pending,
        'detected_date' => $detectedDate, 'effective_date' => $effective];
}

function app_glpi_commit_printer_identity_cycle(PDO $db, int $printerId, string $identityType, string $identityValue, ?int $glpiPrinterId = null): void
{
    $statement = $db->prepare(<<<'SQL'
        UPDATE glpi_printer_identity_state
        SET active_identity_type = pending_identity_type, active_identity_value = pending_identity_value,
            active_serial = pending_serial, active_uuid_mac = pending_uuid_mac,
            pending_identity_type = NULL, pending_identity_value = NULL, pending_serial = NULL, pending_uuid_mac = NULL,
            replacement_detected_date = NULL, reset_effective_date = NULL, reset_snapshot_json = NULL,
            reset_counter_attempted = 0, reset_counter_verified = 0, reset_log_attempted = 0, reset_log_verified = 0,
            updated_at = :now
        WHERE printer_id = :printer_id AND pending_identity_type = :identity_type AND pending_identity_value = :identity_value
          AND (:asset_id IS NULL OR glpi_printer_id = :asset_id)
    SQL);
    $statement->execute([':now' => gmdate('Y-m-d H:i:s'), ':printer_id' => $printerId, ':identity_type' => $identityType,
        ':identity_value' => $identityValue, ':asset_id' => $glpiPrinterId]);
    if ($statement->rowCount() !== 1) throw new RuntimeException('No se pudo finalizar de forma verificable el cambio de impresora pendiente.');
}

function app_glpi_sync_printer_log(
    callable $request,
    string $base,
    int $printerId,
    array $headers,
    string $date,
    array $metrics,
    ?int $knownCurrentCounter = null,
    array $counterMappingMetadata = [],
    bool $allowCounterReset = false
): array {
    $result = [
        'status' => 'no_metrics',
        'date' => $date,
        'glpi_printer_id' => $printerId,
        'fields' => $metrics,
        'writes' => [],
        'reset_fields' => [],
        'counter_reset_authorized' => $allowCounterReset,
        'semantic_corrections' => [],
        'message' => '',
        'log_id' => null,
    ];
    if ($metrics === []) {
        $result['message'] = 'SNMP no publicó contadores acumulados disponibles para PrinterLog; no se creó un registro vacío.';
        return $result;
    }

    $read = app_glpi_read_printer_log_rows($request, $base, $printerId, $headers);
    if (!$read['success']) {
        $result['status'] = 'read_failed';
        $result['message'] = $read['message'];
        return $result;
    }

    $rows = [];
    foreach ($read['rows'] as $row) {
        // Never assume identity from the URL alone: require the actual fields
        // returned by GLPI so a malformed/incorrect child response cannot be
        // mistaken for a verified Printer history row.
        if (!array_key_exists('itemtype', $row) || !array_key_exists('items_id', $row)) {
            $result['status'] = 'history_identity_missing';
            $result['message'] = 'GLPI devolvió una fila PrinterLog sin itemtype o items_id. No se creó ni actualizó ningún histórico porque no se pudo verificar su asociación.';
            return $result;
        }
        $rowItemtype = trim((string) $row['itemtype']);
        $rowItemsId = filter_var($row['items_id'], FILTER_VALIDATE_INT);
        if ($rowItemtype !== 'Printer' || $rowItemsId === false || (int) $rowItemsId !== $printerId) {
            continue;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($row['date'] ?? '')) !== 1) {
            continue;
        }
        $rows[] = $row;
    }

    $sameDayRows = array_values(array_filter($rows, static fn (array $row): bool => (string) $row['date'] === $date));
    if (count($sameDayRows) > 1) {
        $result['status'] = 'duplicate_history_rows';
        $result['message'] = 'GLPI devolvió más de un PrinterLog para la misma impresora y fecha, pese a la restricción única nativa. No se modificó ninguno.';
        return $result;
    }
    $sameDay = $sameDayRows[0] ?? null;
    if (is_array($sameDay)) {
        $sameDayId = filter_var($sameDay['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($sameDayId === false || $sameDayId === null) {
            $result['status'] = 'history_id_missing';
            $result['message'] = 'GLPI devolvió el registro del día actual sin un ID válido. No se intentó crear otro punto ni actualizar una fila no identificable.';
            return $result;
        }
    }

    $previousRows = array_values(array_filter($rows, static fn (array $row): bool => (string) $row['date'] <= $date));
    usort($previousRows, static fn (array $a, array $b): int => strcmp((string) $b['date'], (string) $a['date']));
    $latest = $previousRows[0] ?? null;
    $baseline = $sameDay ?? $latest;

    $regressed = [];
    if (!$allowCounterReset && is_array($baseline)) {
        foreach ($metrics as $field => $value) {
            $old = filter_var($baseline[$field] ?? null, FILTER_VALIDATE_INT);
            if ($old !== false && $old !== null && $old >= 0 && $value < $old) {
                $regressed[$field] = ['previous' => (int) $old, 'current' => $value];
            }
        }
    }
    $canonCopyCorrection = null;
    if (is_array($baseline)) {
        $canonCopyCorrection = app_glpi_canon_copy_counter_correction($baseline, $metrics, $counterMappingMetadata);
        if ($canonCopyCorrection !== null) {
            unset($regressed['copies']);
            $result['semantic_corrections'][] = [
                'field' => 'copies',
                'rule' => 'canon_c55xx_101_to_201',
                'previous' => (int) $canonCopyCorrection['previous_copies'],
                'current' => (int) $canonCopyCorrection['copy_total_1'],
                'message' => 'Se corrigió la interpretación histórica de Canon: el valor anterior de copies provenía del OID 101 (Total 1); ahora copies usa el OID 201 (Copy Total 1).',
            ];
        }
    }
    if (!$allowCounterReset && !is_array($sameDay) && $knownCurrentCounter !== null && isset($metrics['total_pages']) && $metrics['total_pages'] < $knownCurrentCounter) {
        $regressed['total_pages'] = ['previous' => $knownCurrentCounter, 'current' => $metrics['total_pages'], 'source' => 'Printer.last_pages_counter'];
    }
    if ($regressed !== [] && !is_array($sameDay)) {
        $result['status'] = 'counter_reset_detected';
        $result['reset_fields'] = $regressed;
        $result['message'] = 'Se detectó que uno o más contadores acumulados disminuyeron respecto al último valor conocido. No se escribió un punto inferior ni se calcularon diferencias; se requiere revisar reinicio o sustitución del contador.';
        return $result;
    }

    // When a row for today already exists, update only available fields that
    // did not regress. Omitted fields keep their existing values in GLPI.
    $writeMetrics = $metrics;
    foreach ($regressed as $field => $_details) {
        unset($writeMetrics[$field]);
    }
    $result['reset_fields'] = $regressed;
    if ($writeMetrics === []) {
        $result['status'] = 'counter_reset_detected';
        $result['message'] = 'Todos los valores nuevos fueron inferiores al histórico actual; se conservó el registro existente sin generar una caída artificial.';
        return $result;
    }

    $identity = ['itemtype' => 'Printer', 'items_id' => $printerId, 'date' => $date];
    // REST V1 writes the verified native PrinterLog fields directly. No
    // companion API extension or transport-specific correction header is used.
    $writeHeaders = $headers;
    $payload = json_encode(['input' => $identity + $writeMetrics], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $existingId = is_array($sameDay)
        ? filter_var($sameDay['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    $didUpdate = $existingId !== false && $existingId !== null;

    if ($existingId !== false && $existingId !== null) {
        $resource = 'PrinterLog/' . (int) $existingId;
        $response = $request($base . '/' . $resource, 'PUT', $writeHeaders, json_encode(['input' => $writeMetrics], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if (!app_glpi_sync_response_ok($response)) {
            $result['status'] = 'update_failed';
            $result['message'] = app_glpi_safe_message($response);
            return $result;
        }
        $result['writes'][] = ['method' => 'PUT', 'resource' => $resource, 'fields' => array_keys($writeMetrics)];
        $result['log_id'] = (int) $existingId;
    } else {
        $response = $request($base . '/PrinterLog/', 'POST', $writeHeaders, $payload);
        if (app_glpi_sync_response_ok($response)) {
            $result['writes'][] = ['method' => 'POST', 'resource' => 'PrinterLog/', 'fields' => array_keys($identity + $writeMetrics)];
            $created = app_glpi_sync_item_payload($response['json'] ?? null);
            $createdId = filter_var($created['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($createdId !== false && $createdId !== null) {
                $result['log_id'] = (int) $createdId;
            }
        } else {
            // A concurrent run may have inserted the unique daily row after our GET.
            // Re-read the collection and update that row instead of creating a duplicate.
            $retryRead = app_glpi_read_printer_log_rows($request, $base, $printerId, $headers);
            if ($retryRead['success'] && array_filter(
                $retryRead['rows'],
                static fn (array $row): bool => !isset($row['itemtype'], $row['items_id'])
            ) !== []) {
                $result['status'] = 'create_conflict_identity_missing';
                $result['message'] = 'La creación no fue confirmada y GLPI devolvió una fila sin itemtype/items_id al releer. No se intentó actualizar una fila cuya asociación no pudo verificarse.';
                return $result;
            }
            $retryRows = $retryRead['success'] ? array_values(array_filter(
                $retryRead['rows'],
                static fn (array $row): bool => (string) $row['itemtype'] === 'Printer'
                    && (int) $row['items_id'] === $printerId
                    && (string) ($row['date'] ?? '') === $date
            )) : [];
            $retryId = count($retryRows) === 1
                ? filter_var($retryRows[0]['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($retryId === false || $retryId === null) {
                $result['status'] = 'create_failed';
                $result['message'] = app_glpi_safe_message($response);
                return $result;
            }
            $resource = 'PrinterLog/' . (int) $retryId;
            $retryUpdate = $request($base . '/' . $resource, 'PUT', $writeHeaders, json_encode(['input' => $writeMetrics], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (!app_glpi_sync_response_ok($retryUpdate)) {
                $result['status'] = 'update_after_conflict_failed';
                $result['message'] = app_glpi_safe_message($retryUpdate);
                return $result;
            }
            $result['writes'][] = ['method' => 'PUT', 'resource' => $resource, 'fields' => array_keys($writeMetrics), 'reason' => 'concurrent_daily_upsert'];
            $result['log_id'] = (int) $retryId;
            $didUpdate = true;
        }
    }

    // Read back through REST and verify the unique daily row and every sent value.
    $verify = app_glpi_read_printer_log_rows($request, $base, $printerId, $headers);
    if (!$verify['success']) {
        $result['status'] = 'verification_failed';
        $result['message'] = 'GLPI aceptó la escritura, pero la lectura de verificación falló: ' . $verify['message'];
        return $result;
    }
    $verifiedRows = array_values(array_filter(
        $verify['rows'],
        static fn (array $row): bool => isset($row['itemtype'], $row['items_id'])
            && (string) $row['itemtype'] === 'Printer'
            && (int) $row['items_id'] === $printerId
            && (string) ($row['date'] ?? '') === $date
    ));
    if (count($verifiedRows) !== 1) {
        $result['status'] = 'verification_failed';
        $result['message'] = 'La verificación REST no encontró exactamente un registro PrinterLog para la impresora y fecha solicitadas.';
        return $result;
    }
    $verified = $verifiedRows[0];
    $verifiedId = filter_var($verified['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($verifiedId === false || $verifiedId === null) {
        $result['status'] = 'verification_failed';
        $result['message'] = 'GLPI devolvió la fila histórica sin un ID válido; no se consideró verificada para futuras actualizaciones idempotentes.';
        return $result;
    }
    foreach ($writeMetrics as $field => $expected) {
        $actual = filter_var($verified[$field] ?? null, FILTER_VALIDATE_INT);
        if ($actual === false || $actual === null || (int) $actual !== $expected) {
            $result['status'] = 'verification_failed';
            $result['message'] = 'GLPI no devolvió el valor esperado para ' . $field . ' al releer PrinterLog.';
            return $result;
        }
    }

    $result['log_id'] = (int) $verifiedId;
    $result['status'] = $didUpdate ? 'updated_verified' : 'created_verified';
    if ($regressed !== []) {
        $result['status'] .= '_with_reset_fields';
        $result['message'] = 'Registro diario verificado mediante API. Los campos que disminuyeron se conservaron sin sobrescribir: ' . implode(', ', array_keys($regressed)) . '.';
    } else {
        $result['message'] = 'Registro diario de PrinterLog verificado mediante GET; existe exactamente una fila para la impresora y fecha.';
    }
    if (($verify['total_inferred_from_short_page'] ?? false) === true) {
        $result['message'] .= ' GLPI omitió Content-Range; se verificó la primera página completa porque devolvió menos de 100 filas.';
    }
    $result['verified_fields'] = array_keys($writeMetrics);
    return $result;
}

/** Check an HTTP response from GLPI's write endpoints. */
/** Classify a per-printer native PrinterLog outcome for batch/worker summaries. */
function app_glpi_printer_log_run_bucket(array $syncResult): string
{
    $log = is_array($syncResult['printer_log'] ?? null) ? $syncResult['printer_log'] : [];
    $status = (string) ($log['status'] ?? 'not_attempted');
    if (str_starts_with($status, 'created_verified')) {
        return 'created';
    }
    if (str_starts_with($status, 'updated_verified')) {
        return 'updated';
    }
    if ($status === 'no_metrics') {
        return 'no_metrics';
    }
    if (in_array($status, ['counter_reset_detected', 'replacement_deferred'], true)) {
        return 'blocked';
    }
    if ($status === 'not_attempted' && $log === []) {
        return 'not_attempted';
    }
    return 'failed';
}

function app_glpi_sync_response_ok(array $response): bool
{
    $status = (int) ($response['status'] ?? 0);
    if ($status < 200 || $status >= 300) {
        return false;
    }
    $json = $response['json'] ?? null;
    if (is_array($json)) {
        if (isset($json['error']) || isset($json['ERROR']) || isset($json['ERROR_TYPE'])) {
            return false;
        }
        if (array_key_exists('id', $json) && ($json['id'] === false || $json['id'] === null)) {
            return false;
        }
        foreach ($json as $key => $value) {
            if (is_numeric((string) $key) && $value === false) {
                return false;
            }
            if (is_array($value)) {
                if (array_key_exists('id', $value) && ($value['id'] === false || $value['id'] === null)) {
                    return false;
                }
                if (isset($value['message']) && trim((string) $value['message']) !== '') {
                    return false;
                }
            }
        }
    } elseif ((is_string($json) && str_starts_with(strtoupper($json), 'ERROR'))
        || str_starts_with(strtoupper(trim((string) ($response['body'] ?? ''))), 'ERROR')) {
        return false;
    }
    return true;
}

/**
 * Synchronize the GLPI page counter and supported native consumable information using an exact serial match.
 * No printer is created, no initial counter is touched, and no missing consumable is deleted.
 *
 * @param callable|null $httpRequest Test seam; accepts the same arguments as app_http_request().
 */
/**
 * Identify a Canon toner SKU from the supply description. The toner family
 * (T03, T06, etc.) is deliberately kept separate from the color so a shared
 * reference can be represented accurately in GLPI's CartridgeItem catalog.
 *
 * @return array{manufacturer:string,reference:string,catalog_reference:string,color:string,name:string,description:string}|null
 */
function app_glpi_cartridge_catalog_candidate(array $supply, array $device): ?array
{
    $class = filter_var($supply['class'] ?? null, FILTER_VALIDATE_INT);
    $type = filter_var($supply['type'] ?? null, FILTER_VALIDATE_INT);
    if ($class !== 3 || $type === false || !in_array((int) $type, [3, 5, 6, 7, 12, 13, 21, 35, 36], true)) {
        return null;
    }

    $description = trim((string) ($supply['description'] ?? ''));
    $deviceDescription = trim((string) ($device['description'] ?? ''));
    $brandText = $description . ' ' . $deviceDescription;
    if (preg_match('/\\bcanon\\b/i', $brandText) !== 1) {
        return null;
    }

    // Canon toner references such as T03 and T06. Do not infer SKU from a
    // model number, serial number or arbitrary numeric substring.
    if (preg_match('/(?<![A-Z0-9])(T[0-9]{2})(?![A-Z0-9])/i', $description, $matches) !== 1) {
        return null;
    }

    $reference = strtoupper($matches[1]);
    $canonBlackSku = [
        'T03' => '2725C001',
        'T06' => '3526C001',
    ];
    if (!isset($canonBlackSku[$reference])) {
        return null;
    }
    $color = app_glpi_supply_color(
        isset($supply['colorant']) ? (string) $supply['colorant'] : null,
        $description
    );
    // Canon Mexico lists both of these SKUs as black toner. Do not create
    // false CMY variants if a firmware colorant table is inconsistent.
    if ($color !== null && $color !== 'black') {
        return null;
    }
    $color ??= 'black';
    $colorLabel = 'Black';

    $name = 'Canon Toner ' . $reference . ' ' . $colorLabel;
    return [
        'manufacturer' => 'Canon',
        'reference' => $reference,
        'catalog_reference' => $canonBlackSku[$reference],
        'color' => $color,
        'name' => $name,
        'description' => $description,
    ];
}

/** Parse a legacy search response into a predictable list of rows. */
function app_glpi_catalog_search_rows(array $json): array
{
    $data = $json['data'] ?? $json;
    if (!is_array($data)) {
        return [];
    }
    $rows = [];
    foreach ($data as $key => $row) {
        if (!is_array($row)) {
            continue;
        }
        if (!isset($row['2']) && !isset($row['id']) && is_numeric($key)) {
            $row['2'] = (string) $key;
        }
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Retry transient catalog reads without retrying writes that could create duplicates.
 * This helper uses the native GLPI REST API V1 transport.
 */
function app_glpi_catalog_read_request(
    callable $request,
    string $url,
    array $headers,
    int $maxAttempts = 3
): array {
    $maxAttempts = max(1, min(4, $maxAttempts));
    $delays = [200000, 500000, 1000000];
    $lastResponse = ['status' => 0, 'body' => '', 'json' => null, 'headers' => []];

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        try {
            $lastResponse = $request($url, 'GET', $headers);
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
            $lastResponse = [
                'status' => 0,
                'body' => $message,
                'json' => ['message' => $message],
                'headers' => [],
            ];
        }

        $status = (int) ($lastResponse['status'] ?? 0);
        $responseText = strtolower((string) ($lastResponse['body'] ?? ''));
        $transient = in_array($status, [0, 408, 425, 429, 500, 502, 503, 504], true)
            || preg_match('/database is locked|deadlock|temporarily unavailable|try again/', $responseText) === 1;
        if (!$transient || $attempt >= $maxAttempts) {
            return $lastResponse;
        }

        usleep($delays[$attempt - 1] ?? 1000000);
    }

    return $lastResponse;
}

/** Execute an exact, anchored legacy search without assuming a matching result is unique. */
function app_glpi_catalog_search(
    callable $request,
    string $base,
    array $headers,
    string $itemtype,
    int $field,
    string $value,
    array $forcedDisplay = [2, 1]
): array {
    $query = [
        'criteria' => [0 => [
            'link' => 'AND',
            'field' => $field,
            'searchtype' => 'contains',
            'value' => '^' . $value . '$',
        ]],
        'range' => '0-99',
        'forcedisplay' => $forcedDisplay,
        'get_hateoas' => 'false',
    ];
    $url = $base . '/search/' . rawurlencode($itemtype) . '/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $response = app_glpi_catalog_read_request($request, $url, $headers);
    $status = (int) ($response['status'] ?? 0);
    if ($status < 200 || $status >= 300 || !is_array($response['json'] ?? null)) {
        return ['success' => false, 'rows' => [], 'total' => null, 'message' => app_glpi_safe_message($response) . ' (HTTP ' . $status . ')'];
    }
    $json = $response['json'];
    $rows = app_glpi_catalog_search_rows($json);
    $total = filter_var($json['totalcount'] ?? null, FILTER_VALIDATE_INT);
    if ($total !== false && $total !== null && $total > count($rows)) {
        return ['success' => false, 'rows' => $rows, 'total' => (int) $total, 'message' => 'GLPI devolvió un catálogo incompleto; no se modificó el catálogo para evitar duplicados.'];
    }
    return ['success' => true, 'rows' => $rows, 'total' => $total === false ? count($rows) : (int) $total, 'message' => ''];
}

/** Extract a valid item ID from GLPI's single-item creation response. */
function app_glpi_catalog_created_id(array $response): ?int
{
    $json = $response['json'] ?? null;
    if (!is_array($json)) {
        return null;
    }
    if (isset($json['id'])) {
        $id = filter_var($json['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : (int) $id;
    }
    if (array_is_list($json) && isset($json[0]) && is_array($json[0])) {
        foreach (['id', 0] as $key) {
            if (isset($json[0][$key])) {
                $id = filter_var($json[0][$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                return $id === false ? null : (int) $id;
            }
        }
    }
    return null;
}

/** Find a manufacturer or cartridge type dropdown by exact name, preserving lookup failures. */
function app_glpi_catalog_dropdown_lookup(
    callable $request,
    string $base,
    array $headers,
    string $itemtype,
    string $name,
    int $nameSearchOption = 1
): array {
    $search = app_glpi_catalog_search($request, $base, $headers, $itemtype, $nameSearchOption, $name, [2, 1]);
    if (!$search['success']) {
        return ['success' => false, 'id' => null, 'message' => $search['message']];
    }
    $matches = [];
    foreach ($search['rows'] as $row) {
        $rowName = trim((string) ($row['1'] ?? $row['name'] ?? ''));
        $id = filter_var($row['2'] ?? $row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($rowName === $name && $id !== false && $id !== null) {
            $matches[] = (int) $id;
        }
    }
    if (count($matches) > 1) {
        return ['success' => false, 'id' => null, 'message' => 'GLPI devolvió varios valores de catálogo con el mismo nombre; no se seleccionó ni creó otro automáticamente.'];
    }
    return ['success' => true, 'id' => $matches[0] ?? null, 'message' => ''];
}

/** Backwards-compatible helper for optional dropdown lookups. */
function app_glpi_catalog_dropdown_id(
    callable $request,
    string $base,
    array $headers,
    string $itemtype,
    string $name,
    int $nameSearchOption = 1
): ?int {
    $lookup = app_glpi_catalog_dropdown_lookup($request, $base, $headers, $itemtype, $name, $nameSearchOption);
    return !empty($lookup['success']) ? ($lookup['id'] ?? null) : null;
}

/**
 * Verify whether a cartridge catalog row is linked to an exact printer model.
 * Returns null when the response is incomplete or malformed, so callers fail closed.
 */
function app_glpi_catalog_relation_contains_model(array $response, int $printerModelId): ?bool
{
    $status = (int) ($response['status'] ?? 0);
    $json = $response['json'] ?? null;
    if ($status < 200 || $status >= 300 || !is_array($json)) {
        return null;
    }

    $rows = app_glpi_sync_child_rows($json);
    $total = filter_var($json['totalcount'] ?? null, FILTER_VALIDATE_INT);
    if (($total !== false && $total !== null && $total > count($rows))
        || (($total === false || $total === null) && count($rows) >= 100)) {
        return null;
    }

    foreach ($rows as $row) {
        $linkedModelId = filter_var($row['printermodels_id'] ?? $row['1'] ?? null, FILTER_VALIDATE_INT);
        if ($linkedModelId !== false && $linkedModelId !== null && (int) $linkedModelId === $printerModelId) {
            return true;
        }
    }
    return false;
}

/**
 * Find or create a GLPI CartridgeItem and associate it with the exact GLPI
 * printer model. This never creates Cartridge stock units or marks cartridges
 * as installed; it only manages catalog models and their compatibility links.
 *
 * @return array{results:array,writes:array,failures:int}
 */
function app_glpi_sync_cartridge_catalog(
    callable $request,
    string $base,
    array $headers,
    array $snmpResult,
    array $printerData,
    bool $enabled,
    bool $autoCreate
): array {
    if (!$enabled) {
        return ['results' => [], 'writes' => [], 'failures' => 0];
    }

    $device = is_array($snmpResult['device'] ?? null) ? $snmpResult['device'] : [];
    $supplies = is_array($snmpResult['supplies'] ?? null) ? $snmpResult['supplies'] : [];
    $candidates = [];
    foreach ($supplies as $supply) {
        if (!is_array($supply)) {
            continue;
        }
        $candidate = app_glpi_cartridge_catalog_candidate($supply, $device);
        if ($candidate === null) {
            continue;
        }
        $key = strtoupper($candidate['manufacturer'] . '|' . $candidate['reference'] . '|' . ($candidate['color'] ?? ''));
        $candidates[$key] = $candidate;
    }
    if ($candidates === []) {
        return ['results' => [], 'writes' => [], 'failures' => 0];
    }

    $printerModelId = filter_var($printerData['printermodels_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $entityId = filter_var($printerData['entities_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $results = [];
    $writes = [];
    $failures = 0;
    $manufacturerIds = [];
    $manufacturerFailureReasons = [];
    $tonerTypeId = null;

    foreach ($candidates as $candidate) {
        $manufacturerName = $candidate['manufacturer'];
        if (!array_key_exists($manufacturerName, $manufacturerIds)) {
            $manufacturerLookup = app_glpi_catalog_dropdown_lookup(
                $request,
                $base,
                $headers,
                'Manufacturer',
                $manufacturerName
            );
            if (empty($manufacturerLookup['success'])) {
                $failures++;
                $results[] = $candidate + ['status' => 'manufacturer_lookup_failed', 'reason' => (string) ($manufacturerLookup['message'] ?? 'No se pudo verificar el fabricante en GLPI; no se creó otro valor.')];
                continue;
            }
            $manufacturerIds[$manufacturerName] = $manufacturerLookup['id'] ?? null;
            if ($manufacturerIds[$manufacturerName] === null && $autoCreate) {
                $manufacturerResponse = $request(
                    $base . '/Manufacturer/',
                    'POST',
                    $headers,
                    json_encode(['input' => ['name' => $manufacturerName]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                );
                $manufacturerCreateSucceeded = app_glpi_sync_response_ok($manufacturerResponse);
                $reportedManufacturerId = $manufacturerCreateSucceeded ? app_glpi_catalog_created_id($manufacturerResponse) : null;
                // Always re-read the exact manufacturer, even after HTTP 2xx + ID.
                // Do not trust a successful POST until the exact name and returned
                // identifier are visible through the native V1 read operation.
                $manufacturerRetry = app_glpi_catalog_dropdown_lookup(
                    $request,
                    $base,
                    $headers,
                    'Manufacturer',
                    $manufacturerName
                );
                if (!empty($manufacturerRetry['success']) && ($manufacturerRetry['id'] ?? null) !== null
                    && ($reportedManufacturerId === null || (int) $manufacturerRetry['id'] === $reportedManufacturerId)) {
                    $manufacturerIds[$manufacturerName] = (int) $manufacturerRetry['id'];
                    $writes[] = [
                        'method' => 'POST',
                        'resource' => 'Manufacturer',
                        'fields' => ['name' => $manufacturerName],
                        'verified_by_readback' => true,
                        'post_http_status' => (int) ($manufacturerResponse['status'] ?? 0),
                    ] + ($manufacturerCreateSucceeded ? [] : ['verified_after_response_error' => true]);
                } else {
                    $manufacturerIds[$manufacturerName] = null;
                    $manufacturerFailureReasons[$manufacturerName] = !empty($manufacturerRetry['success'])
                        ? (($manufacturerRetry['id'] ?? null) === null
                            ? 'El GET posterior no encontró el fabricante recién enviado.'
                            : 'El ID devuelto por POST no coincide con el fabricante exacto devuelto por GET.')
                        : (string) ($manufacturerRetry['message'] ?? 'No fue posible verificar el fabricante con GET.');
                }
            }
        }
        $manufacturerId = $manufacturerIds[$manufacturerName];

        // Prefer Canon's manufacturer SKU, while also checking the short
        // marketing family code for existing GLPI catalogs already entered
        // with T03/T06 as the Reference value.
        $candidateReferences = array_values(array_unique([
            strtoupper((string) ($candidate['catalog_reference'] ?? '')),
            strtoupper((string) $candidate['reference']),
        ]));
        $catalogRows = [];
        foreach ($candidateReferences as $referenceToSearch) {
            if ($referenceToSearch === '') {
                continue;
            }
            $search = app_glpi_catalog_search($request, $base, $headers, 'CartridgeItem', 34, $referenceToSearch, [2, 1, 34, 23]);
            if (!$search['success']) {
                $failures++;
                $results[] = $candidate + ['status' => 'catalog_read_failed', 'reason' => $search['message']];
                continue 2;
            }
            foreach ($search['rows'] as $row) {
                $catalogRows[] = $row;
            }
        }

        $matches = [];
        $seenCartridgeIds = [];
        foreach ($catalogRows as $row) {
            $rowReference = strtoupper(trim((string) ($row['34'] ?? $row['ref'] ?? '')));
            $rowManufacturerRaw = $row['23'] ?? $row['manufacturers_id'] ?? null;
            $rowManufacturerId = filter_var($rowManufacturerRaw, FILTER_VALIDATE_INT);
            $rowId = filter_var($row['2'] ?? $row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $rowName = trim((string) ($row['1'] ?? $row['name'] ?? ''));
            if (!in_array($rowReference, $candidateReferences, true) || $rowId === false || $rowId === null || isset($seenCartridgeIds[(int) $rowId])) {
                continue;
            }
            // Search option 23 returns the manufacturer display name in GLPI,
            // not its foreign-key ID. Accept either representation, but never
            // match a same-reference cartridge from a different manufacturer.
            if ($rowManufacturerId !== false && $rowManufacturerId !== null) {
                if ($manufacturerId !== null && (int) $rowManufacturerId !== $manufacturerId) {
                    continue;
                }
                if ($manufacturerId === null && preg_match('/\\b' . preg_quote($manufacturerName, '/') . '\\b/i', $rowName) !== 1) {
                    continue;
                }
            } elseif (is_string($rowManufacturerRaw) && trim($rowManufacturerRaw) !== '') {
                if (strcasecmp(trim($rowManufacturerRaw), $manufacturerName) !== 0) {
                    continue;
                }
            } elseif (preg_match('/\\b' . preg_quote($manufacturerName, '/') . '\\b/i', $rowName) !== 1) {
                continue;
            }
            $seenCartridgeIds[(int) $rowId] = true;
            $matches[] = ['id' => (int) $rowId, 'name' => $rowName, 'reference' => $rowReference];
        }

        // Prefer the official manufacturer SKU over a legacy short-code
        // reference if both entries exist in GLPI; only fall back to T03/T06
        // when the catalog has no model under the official SKU.
        $officialReference = strtoupper((string) ($candidate['catalog_reference'] ?? ''));
        $officialMatches = array_values(array_filter(
            $matches,
            static fn (array $item): bool => strtoupper((string) ($item['reference'] ?? '')) === $officialReference
        ));
        if ($officialMatches !== []) {
            $matches = $officialMatches;
        }

        // Prefer a model whose name reports the same normalized colorant. A
        // model with an explicit different color must never be reused for this
        // supply; a color-neutral catalog entry remains valid for family SKUs.
        if ($candidate['color'] !== null && $matches !== []) {
            $coloredMatches = [];
            $neutralMatches = [];
            foreach ($matches as $item) {
                $modelColor = app_glpi_supply_color(null, $item['name']);
                if ($modelColor === $candidate['color']) {
                    $coloredMatches[] = $item;
                } elseif ($modelColor === null) {
                    $neutralMatches[] = $item;
                }
            }
            $matches = $coloredMatches !== [] ? $coloredMatches : $neutralMatches;
        }

        $cartridgeItemId = null;
        $catalogStatus = 'existing';
        if (count($matches) === 1) {
            $cartridgeItemId = $matches[0]['id'];
        } elseif (count($matches) > 1) {
            $failures++;
            $results[] = $candidate + ['status' => 'ambiguous', 'reason' => 'GLPI tiene varios modelos con la misma referencia y fabricante; no se eligió uno automáticamente.'];
            continue;
        } elseif ($autoCreate) {
            if ($manufacturerId === null) {
                $failures++;
                $manufacturerReason = $manufacturerFailureReasons[$manufacturerName] ?? 'No se encontró el fabricante exacto en GLPI.';
                $results[] = $candidate + [
                    'status' => 'manufacturer_missing',
                    'reason' => 'No se verificó el fabricante ' . $manufacturerName . ': ' . $manufacturerReason . ' No se creó el modelo de cartucho.',
                ];
                continue;
            }
            if ($tonerTypeId === null) {
                $tonerTypeId = app_glpi_catalog_dropdown_id($request, $base, $headers, 'CartridgeItemType', 'Toner');
            }
            $modelInput = [
                'name' => $candidate['name'],
                'ref' => $candidate['catalog_reference'],
                'manufacturers_id' => $manufacturerId,
                'comment' => 'Modelo Canon ' . $candidate['reference'] . ' (identificado por Printer-MIB). Referencia de fabricante: ' . $candidate['catalog_reference'] . '. Descripción SNMP: ' . $candidate['description'],
            ];
            if ($tonerTypeId !== null) {
                $modelInput['cartridgeitemtypes_id'] = $tonerTypeId;
            }
            if ($entityId !== false && $entityId !== null) {
                $modelInput['entities_id'] = (int) $entityId;
            }
            $createResponse = $request(
                $base . '/CartridgeItem/',
                'POST',
                $headers,
                json_encode(['input' => $modelInput], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            );
            $createSucceeded = app_glpi_sync_response_ok($createResponse);
            $reportedCreatedId = $createSucceeded ? app_glpi_catalog_created_id($createResponse) : null;

            // Always read the exact SKU/manufacturer back, even when POST returns
            // HTTP 2xx and an ID. A successful transport response alone is not
            // proof that GLPI persisted the requested catalog fields.
            $recoveredRows = [];
            $recoveryFailures = [];
            foreach ($candidateReferences as $referenceToSearch) {
                if ($referenceToSearch === '') {
                    continue;
                }
                $recovery = app_glpi_catalog_search($request, $base, $headers, 'CartridgeItem', 34, $referenceToSearch, [2, 1, 34, 23]);
                if (!$recovery['success']) {
                    $recoveryFailures[] = $recovery['message'];
                    continue;
                }
                foreach ($recovery['rows'] as $row) {
                    $rowReference = strtoupper(trim((string) ($row['34'] ?? $row['ref'] ?? '')));
                    $rowManufacturer = trim((string) ($row['23'] ?? $row['manufacturers_id'] ?? ''));
                    $rowManufacturerId = filter_var($rowManufacturer, FILTER_VALIDATE_INT);
                    $rowName = trim((string) ($row['1'] ?? $row['name'] ?? ''));
                    $rowId = filter_var($row['2'] ?? $row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($rowManufacturerId !== false && $rowManufacturerId !== null) {
                        $manufacturerMatches = $manufacturerId !== null && (int) $rowManufacturerId === $manufacturerId;
                    } elseif ($rowManufacturer !== '') {
                        $manufacturerMatches = strcasecmp($rowManufacturer, $manufacturerName) === 0;
                    } else {
                        $manufacturerMatches = preg_match('/\\b' . preg_quote($manufacturerName, '/') . '\\b/i', $rowName) === 1;
                    }
                    if (in_array($rowReference, $candidateReferences, true) && $manufacturerMatches && $rowId !== false && $rowId !== null) {
                        $recoveredRows[(int) $rowId] = ['id' => (int) $rowId, 'name' => $rowName, 'reference' => $rowReference];
                    }
                }
            }

            if (count($recoveredRows) === 1) {
                $recovered = array_values($recoveredRows)[0];
                if ($reportedCreatedId !== null && $recovered['id'] !== $reportedCreatedId) {
                    $failures++;
                    $results[] = $candidate + [
                        'status' => 'create_verification_mismatch',
                        'reason' => 'GLPI devolvió el ID ' . $reportedCreatedId . ', pero la consulta posterior encontró el modelo exacto con ID ' . $recovered['id'] . '. No se aceptó la escritura porque la respuesta y el registro persistido no coinciden.',
                    ];
                    continue;
                }
                $cartridgeItemId = $recovered['id'];
                $catalogStatus = $createSucceeded ? 'created' : 'existing_after_ambiguous_create';
                $catalogFields = ['name' => $modelInput['name'], 'ref' => $modelInput['ref'], 'manufacturers_id' => $manufacturerId];
                if (isset($modelInput['cartridgeitemtypes_id'])) {
                    $catalogFields['cartridgeitemtypes_id'] = $modelInput['cartridgeitemtypes_id'];
                }
                $writes[] = [
                    'method' => 'POST',
                    'resource' => 'CartridgeItem',
                    'fields' => $catalogFields,
                    'verified_by_readback' => true,
                    'post_http_status' => (int) ($createResponse['status'] ?? 0),
                ] + ($createSucceeded ? [] : ['verified_after_response_error' => true]);
            } else {
                $failures++;
                $reason = app_glpi_safe_message($createResponse) . ' (HTTP ' . (int) ($createResponse['status'] ?? 0) . ').';
                if ($recoveryFailures !== []) {
                    $reason .= ' Falló la verificación GET: ' . implode(' | ', $recoveryFailures);
                } elseif (count($recoveredRows) > 1) {
                    $reason .= ' La consulta posterior encontró varios modelos candidatos; no se eligió ninguno para evitar asociar un consumible incorrecto.';
                } else {
                    $reason .= ' La consulta posterior no encontró un único modelo verificable por referencia y fabricante.';
                }
                $results[] = $candidate + ['status' => 'create_failed', 'reason' => $reason];
                continue;
            }
        } else {
            $results[] = $candidate + ['status' => 'not_found', 'reason' => 'No existe un modelo de cartucho con esa referencia en GLPI. El alta automática está deshabilitada.'];
            continue;
        }

        if ($printerModelId === false || $printerModelId === null) {
            $results[] = $candidate + ['status' => $catalogStatus . '_not_linked', 'cartridge_item_id' => $cartridgeItemId, 'reason' => 'El activo GLPI no tiene un modelo de impresora asignado; el modelo de cartucho se conservó sin inventar compatibilidad.'];
            continue;
        }

        $relationUrl = $base . '/CartridgeItem/' . $cartridgeItemId . '/CartridgeItem_PrinterModel/?range=0-99&get_hateoas=false';
        $relationResponse = app_glpi_catalog_read_request($request, $relationUrl, $headers);
        $relationStatus = (int) ($relationResponse['status'] ?? 0);
        if ($relationStatus < 200 || $relationStatus >= 300 || !is_array($relationResponse['json'] ?? null)) {
            $failures++;
            $results[] = $candidate + ['status' => 'compatibility_read_failed', 'cartridge_item_id' => $cartridgeItemId, 'reason' => app_glpi_safe_message($relationResponse)];
            continue;
        }
        $alreadyLinked = app_glpi_catalog_relation_contains_model($relationResponse, (int) $printerModelId);
        if ($alreadyLinked === null) {
            $failures++;
            $results[] = $candidate + ['status' => 'compatibility_read_incomplete', 'cartridge_item_id' => $cartridgeItemId, 'reason' => 'La lista de compatibilidades está incompleta o no pudo validarse; no se agregó una relación para evitar duplicados.'];
            continue;
        }
        if ($alreadyLinked) {
            $results[] = $candidate + ['status' => $catalogStatus === 'created' ? 'created_linked' : 'linked', 'cartridge_item_id' => $cartridgeItemId, 'printer_model_id' => (int) $printerModelId];
            continue;
        }
        $relationInput = ['cartridgeitems_id' => $cartridgeItemId, 'printermodels_id' => (int) $printerModelId];
        $linkResponse = $request(
            $base . '/CartridgeItem_PrinterModel/',
            'POST',
            $headers,
            json_encode(['input' => $relationInput], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
        $linkSucceeded = app_glpi_sync_response_ok($linkResponse);
        // A 2xx POST is not sufficient: read the exact relation back before
        // reporting compatibility as complete. Never replay a relation POST.
        $verifyResponse = app_glpi_catalog_read_request($request, $relationUrl, $headers);
        $verifiedLink = app_glpi_catalog_relation_contains_model($verifyResponse, (int) $printerModelId);
        if ($verifiedLink === true) {
            $writes[] = [
                'method' => 'POST',
                'resource' => 'CartridgeItem_PrinterModel',
                'fields' => $relationInput,
                'verified_by_readback' => true,
                'post_http_status' => (int) ($linkResponse['status'] ?? 0),
            ];
            $result = [
                'status' => $catalogStatus === 'created' ? 'created_linked' : 'linked',
                'cartridge_item_id' => $cartridgeItemId,
                'printer_model_id' => (int) $printerModelId,
                'verified_by_readback' => true,
            ];
            if (!$linkSucceeded) {
                $result['verified_after_response_error'] = true;
                $result['reason'] = 'GLPI devolvió un error al crear la compatibilidad, pero una consulta GET posterior confirmó que la relación quedó guardada.';
            }
            $results[] = $candidate + $result;
            continue;
        }

        $failures++;
        $verificationMessage = $verifiedLink === false
            ? ' La consulta GET posterior confirmó que la relación no aparece registrada.'
            : ' No fue posible verificar el estado final de la relación porque la lectura fue incompleta o falló.';
        $results[] = $candidate + [
            'status' => 'link_failed',
            'cartridge_item_id' => $cartridgeItemId,
            'reason' => app_glpi_safe_message($linkResponse) . ' (HTTP ' . (int) ($linkResponse['status'] ?? 0) . ').' . $verificationMessage,
        ];
    }

    return ['results' => $results, 'writes' => $writes, 'failures' => $failures];
}

/** Build a stable per-printer key for one measurable SNMP consumable row. */
function app_glpi_consumable_alert_key(array $supply): string
{
    $index = trim((string) ($supply['index'] ?? ''));
    $type = filter_var($supply['type'] ?? null, FILTER_VALIDATE_INT);
    if ($index !== '' && preg_match('/^[0-9.]{1,80}$/', $index) === 1) {
        return 'index:' . $index . ':type:' . ($type === false ? 'unknown' : (string) $type);
    }

    $identity = trim((string) ($supply['description'] ?? '')) . '|'
        . trim((string) ($supply['colorant'] ?? '')) . '|'
        . (string) ($type === false ? 'unknown' : $type);
    $identity = function_exists('mb_strtolower') ? mb_strtolower($identity, 'UTF-8') : strtolower($identity);
    return 'fallback:' . hash('sha256', $identity);
}

/** Read the alert episode currently stored for a local printer/consumable pair. */
function app_glpi_consumable_alert_state(PDO $db, int $printerId, string $consumableKey): ?array
{
    $statement = $db->prepare('SELECT * FROM glpi_consumable_alert_state WHERE printer_id = :printer_id AND consumable_key = :consumable_key LIMIT 1');
    $statement->execute([':printer_id' => $printerId, ':consumable_key' => $consumableKey]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

/** Persist one alert episode without replacing a known ticket ID with NULL. */
function app_glpi_store_consumable_alert_state(
    PDO $db,
    int $printerId,
    string $consumableKey,
    string $consumableName,
    int $percentage,
    int $threshold,
    bool $isLow,
    ?int $ticketId,
    bool $ticketLinked,
    string $status,
    string $lastError,
    string $triggeredAt,
    ?string $recoveredAt,
    bool $clearTicket = false,
    ?int $glpiPrinterId = null
): void {
    $now = gmdate('Y-m-d H:i:s');
    $statement = $db->prepare(<<<'SQL'
        INSERT INTO glpi_consumable_alert_state (
            printer_id, consumable_key, consumable_name, percentage, threshold,
            is_low, glpi_ticket_id, glpi_ticket_linked, glpi_printer_id, status, last_error,
            triggered_at, recovered_at, created_at, updated_at
        ) VALUES (
            :printer_id, :consumable_key, :consumable_name, :percentage, :threshold,
            :is_low, :ticket_id, :ticket_linked, :glpi_printer_id, :status, :last_error,
            :triggered_at, :recovered_at, :created_at, :updated_at
        )
        ON CONFLICT(printer_id, consumable_key) DO UPDATE SET
            consumable_name = excluded.consumable_name,
            percentage = excluded.percentage,
            threshold = excluded.threshold,
            is_low = excluded.is_low,
            glpi_ticket_id = CASE
                WHEN CAST(:clear_ticket_id AS INTEGER) = 1 THEN NULL
                WHEN excluded.glpi_ticket_id IS NOT NULL THEN excluded.glpi_ticket_id
                ELSE glpi_consumable_alert_state.glpi_ticket_id
            END,
            glpi_ticket_linked = CASE
                WHEN CAST(:clear_ticket_linked AS INTEGER) = 1 THEN 0
                WHEN excluded.glpi_ticket_id IS NOT NULL THEN excluded.glpi_ticket_linked
                ELSE glpi_consumable_alert_state.glpi_ticket_linked
            END,
            glpi_printer_id = COALESCE(excluded.glpi_printer_id, glpi_consumable_alert_state.glpi_printer_id),
            status = excluded.status,
            last_error = excluded.last_error,
            triggered_at = excluded.triggered_at,
            recovered_at = excluded.recovered_at,
            updated_at = excluded.updated_at
    SQL);
    $statement->execute([
        ':printer_id' => $printerId,
        ':consumable_key' => $consumableKey,
        ':consumable_name' => $consumableName,
        ':percentage' => $percentage,
        ':threshold' => $threshold,
        ':is_low' => $isLow ? 1 : 0,
        ':ticket_id' => $ticketId,
        ':ticket_linked' => $ticketLinked ? 1 : 0,
        ':glpi_printer_id' => $glpiPrinterId,
        ':status' => $status,
        ':last_error' => substr($lastError, 0, 1200),
        ':triggered_at' => $triggeredAt,
        ':recovered_at' => $recoveredAt,
        ':clear_ticket_id' => $clearTicket ? 1 : 0,
        ':clear_ticket_linked' => $clearTicket ? 1 : 0,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
}

/** Return true only when GLPI explicitly reports a solved or closed ticket. */
function app_glpi_consumable_ticket_is_terminal(callable $request, string $base, array $headers, int $ticketId): ?bool
{
    $response = $request($base . '/Ticket/' . $ticketId, 'GET', $headers);
    if ((int) ($response['status'] ?? 0) < 200 || (int) ($response['status'] ?? 0) >= 300) {
        return null;
    }
    $ticket = app_glpi_sync_item_payload($response['json'] ?? null);
    $status = filter_var($ticket['status'] ?? null, FILTER_VALIDATE_INT);
    if ($status === false || $status === null) {
        return null;
    }
    return in_array((int) $status, [5, 6], true);
}

/**
 * Verify the exact Printer relation below a native GLPI Ticket.
 *
 * @return array{success:bool,exists:bool,message:string}
 */
function app_glpi_read_consumable_ticket_printer_relation(
    callable $request, string $base, array $headers, int $ticketId, int $glpiPrinterId
): array {
    $url = $base . '/Ticket/' . $ticketId . '/Item_Ticket/?range=0-99&get_hateoas=false';
    try { $response = $request($url, 'GET', $headers); }
    catch (Throwable $exception) {
        return ['success' => false, 'exists' => false, 'printer_ids' => [], 'message' => 'No se pudo leer Item_Ticket del ticket #' . $ticketId . ': ' . $exception->getMessage()];
    }
    if ((int) ($response['status'] ?? 0) < 200 || (int) ($response['status'] ?? 0) >= 300 || !is_array($response['json'] ?? null)) {
        return ['success' => false, 'exists' => false, 'printer_ids' => [], 'message' => 'No se pudo leer Item_Ticket del ticket #' . $ticketId . ': ' . app_glpi_safe_message($response)];
    }

    $json = $response['json'];
    $rawCollection = is_array($json) && isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;
    $rawCount = is_array($rawCollection) ? count($rawCollection) : 0;
    $rows = app_glpi_sync_child_rows($json);
    $total = app_glpi_response_collection_total($response);

    // Do not infer "no link" from a full, potentially truncated first page.
    if ($total === null && $rawCount >= 100) {
        return ['success' => false, 'exists' => false, 'printer_ids' => [], 'message' => 'GLPI devolvió 100 relaciones Item_Ticket sin totalcount ni Content-Range. La lista podría estar truncada; no se creará ni modificará ningún vínculo.'];
    }
    if ($total !== null && ($total > $rawCount || $total > count($rows))) {
        return ['success' => false, 'exists' => false, 'printer_ids' => [], 'message' => 'GLPI devolvió una lista Item_Ticket incompleta.'];
    }

    $ids = [];
    foreach ($rows as $row) {
        if (($row['itemtype'] ?? null) !== 'Printer') continue;
        $rowTicket = filter_var($row['tickets_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $rowPrinter = filter_var($row['items_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        // A printer row with no valid ticket ID is inconclusive, not proof of
        // the requested relation and not proof that creating one is safe.
        if ($rowTicket === false || $rowTicket === null) {
            return ['success' => false, 'exists' => false, 'printer_ids' => $ids, 'message' => 'GLPI devolvió una relación Printer sin tickets_id válido; no se puede verificar el ticket solicitado.'];
        }
        if ((int) $rowTicket !== $ticketId) continue;
        if ($rowPrinter === false || $rowPrinter === null) {
            return ['success' => false, 'exists' => false, 'printer_ids' => $ids, 'message' => 'GLPI devolvió una relación del ticket sin items_id válido; no se puede verificar la impresora.'];
        }
        $ids[] = (int) $rowPrinter;
    }
    $ids = array_values(array_unique($ids));
    $exists = in_array($glpiPrinterId, $ids, true);
    return ['success' => true, 'exists' => $exists, 'printer_ids' => $ids, 'message' => $exists ? 'Relación exacta verificada.' : 'La relación exacta todavía no existe.'];
}
function app_glpi_attach_consumable_ticket(
    callable $request, string $base, array $headers, int $ticketId, int $glpiPrinterId
): array {
    $before = app_glpi_read_consumable_ticket_printer_relation($request, $base, $headers, $ticketId, $glpiPrinterId);
    if (!$before['success']) return ['success' => false, 'message' => $before['message']];
    if ($before['exists']) return ['success' => true, 'exists' => true, 'created' => false, 'verified_by_readback' => true, 'message' => $before['message']];
    $foreignIds = array_values(array_filter($before['printer_ids'], static fn (int $id): bool => $id !== $glpiPrinterId));
    if ($foreignIds !== []) return ['success' => false, 'message' => 'El ticket ya está asociado a otra impresora GLPI (#' . implode(', #', $foreignIds) . '); no se creó un vínculo cruzado.'];
    $body = json_encode(['input' => ['tickets_id' => $ticketId, 'itemtype' => 'Printer', 'items_id' => $glpiPrinterId]],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    try { $post = $request($base . '/Item_Ticket/', 'POST', $headers, $body); }
    catch (Throwable $exception) { return ['success' => false, 'message' => 'No se pudo confirmar el POST Item_Ticket: ' . $exception->getMessage()]; }
    if (!app_glpi_sync_response_ok($post)) return ['success' => false, 'message' => app_glpi_safe_message($post)];
    $after = app_glpi_read_consumable_ticket_printer_relation($request, $base, $headers, $ticketId, $glpiPrinterId);
    if (!$after['success']) return ['success' => false, 'message' => 'POST aceptado, pero el GET de verificación falló: ' . $after['message']];
    if (!$after['exists']) return ['success' => false, 'message' => 'El GET posterior no encontró la relación exacta con Printer #' . $glpiPrinterId . '.'];
    return ['success' => true, 'exists' => true, 'created' => true, 'verified_by_readback' => true, 'message' => 'Relación Item_Ticket verificada mediante GET.'];
}


function app_glpi_close_recovered_consumable_ticket(
    callable $request,
    string $base,
    array $headers,
    int $ticketId,
    ?array $ticketResponse = null
): array {
    if ($ticketId < 1) {
        return ['success' => false, 'status' => 'invalid_ticket', 'message' => 'ID de ticket inválido.'];
    }

    if ($ticketResponse === null) {
        try {
            $ticketResponse = $request($base . '/Ticket/' . $ticketId, 'GET', $headers);
        } catch (Throwable $exception) {
            return ['success' => false, 'status' => 'close_pending', 'message' => 'No se pudo consultar el ticket #' . $ticketId . ' antes de cerrarlo: ' . $exception->getMessage()];
        }
    }
    if ((int) ($ticketResponse['status'] ?? 0) < 200 || (int) ($ticketResponse['status'] ?? 0) >= 300) {
        return ['success' => false, 'status' => 'close_pending', 'message' => 'No se pudo consultar el ticket #' . $ticketId . ' antes de cerrarlo: ' . app_glpi_safe_message($ticketResponse)];
    }

    $before = app_glpi_sync_item_payload($ticketResponse['json'] ?? null);
    $beforeStatus = filter_var($before['status'] ?? null, FILTER_VALIDATE_INT);
    if ($beforeStatus === false || $beforeStatus === null) {
        return ['success' => false, 'status' => 'close_pending', 'message' => 'GLPI no devolvió un estado válido para el ticket #' . $ticketId . '.'];
    }
    if ((int) $beforeStatus === 5) {
        return ['success' => true, 'status' => 'already_solved', 'message' => 'El ticket #' . $ticketId . ' ya estaba resuelto (estado 5); no se modificó.'];
    }
    if ((int) $beforeStatus === 6) {
        return ['success' => true, 'status' => 'already_closed', 'message' => 'El ticket #' . $ticketId . ' ya estaba cerrado (estado 6); no se modificó.'];
    }

    // Only a transition to recovered or a persisted pending state reaches this
    // helper. The exact Item_Ticket association is verified by the caller first.
    $body = json_encode(['input' => ['id' => $ticketId, 'status' => 6]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $updateError = '';
    try {
        $update = $request($base . '/Ticket/' . $ticketId, 'PUT', $headers, $body);
        if (!app_glpi_sync_response_ok($update)) {
            $updateError = 'GLPI no aceptó el cierre del ticket #' . $ticketId . ': ' . app_glpi_safe_message($update);
        }
    } catch (Throwable $exception) {
        // GLPI may have committed the PUT before the transport failed.
        $updateError = 'La solicitud de cierre del ticket #' . $ticketId . ' terminó con un error de transporte: ' . $exception->getMessage();
    }

    // Always read after an attempted PUT, including rejected/ambiguous responses.
    try {
        $afterResponse = $request($base . '/Ticket/' . $ticketId, 'GET', $headers);
    } catch (Throwable $exception) {
        return [
            'success' => false,
            'status' => 'close_unverified',
            'message' => ($updateError !== '' ? $updateError . ' ' : 'GLPI recibió la solicitud de cierre. ')
                . 'No se pudo verificar el estado final del ticket #' . $ticketId . ': ' . $exception->getMessage(),
        ];
    }
    if ((int) ($afterResponse['status'] ?? 0) < 200 || (int) ($afterResponse['status'] ?? 0) >= 300) {
        return [
            'success' => false,
            'status' => 'close_unverified',
            'message' => ($updateError !== '' ? $updateError . ' ' : 'GLPI recibió la solicitud de cierre. ')
                . 'La lectura posterior del ticket #' . $ticketId . ' falló: ' . app_glpi_safe_message($afterResponse),
        ];
    }

    $after = app_glpi_sync_item_payload($afterResponse['json'] ?? null);
    $afterStatus = filter_var($after['status'] ?? null, FILTER_VALIDATE_INT);
    if ($afterStatus !== false && $afterStatus !== null && (int) $afterStatus === 6) {
        return [
            'success' => true,
            'status' => 'closed_verified',
            'message' => 'El ticket #' . $ticketId . ' quedó cerrado (estado 6) y se verificó mediante GET.'
                . ($updateError !== '' ? ' La lectura posterior confirmó el resultado pese al error de la solicitud inicial.' : ''),
            'write' => ['method' => 'PUT', 'resource' => 'Ticket/' . $ticketId, 'fields' => ['status' => 6], 'verified_by_readback' => true],
        ];
    }
    if ($afterStatus !== false && $afterStatus !== null && (int) $afterStatus === 5) {
        return [
            'success' => true,
            'status' => 'already_solved',
            'message' => 'El ticket #' . $ticketId . ' está resuelto (estado 5), pero GLPI no confirmó el cierre (estado 6).',
        ];
    }

    return [
        'success' => false,
        'status' => 'close_pending',
        'message' => ($updateError !== '' ? $updateError . ' ' : 'GLPI no confirmó el cierre. ')
            . 'La lectura posterior no confirmó el estado 6 del ticket #' . $ticketId . '; se reintentará en la siguiente sincronización.',
    ];
}

/**
 * Ensure a public recovery follow-up exists before closing a consumable ticket.
 *
 * The stable episode reference makes a retry safe if GLPI committed the POST
 * but the response or subsequent read-back was lost.
 */
function app_glpi_ensure_consumable_recovery_followup(
    callable $request,
    string $base,
    array $headers,
    int $ticketId,
    string $printerName,
    string $consumableName,
    int $percentage,
    string $percentageLabel,
    string $reference
): array {
    if ($ticketId < 1 || $percentage < 0 || $percentage > 100 || $reference === '') {
        return ['success' => false, 'message' => 'Los datos del seguimiento automático del consumible no son válidos.'];
    }

    $content = 'Consumible instalado: <strong>' . app_h($consumableName) . '</strong><br>'
        . 'Impresora: <strong>' . app_h($printerName) . '</strong><br>'
        . 'Porcentaje actual reportado por SNMP: <strong>' . $percentage . ' %</strong> ('
        . app_h($percentageLabel) . ').<br>'
        . 'Registro automático de SMNP Printer. Referencia: <code>' . app_h($reference) . '</code>.';

    $findReference = static function () use ($request, $base, $headers, $ticketId, $reference): array {
        $pageSize = 100;
        $offset = 0;
        for ($page = 0; $page < 100; $page++) {
            $end = $offset + $pageSize - 1;
            $url = $base . '/Ticket/' . $ticketId . '/ITILFollowup/?range=' . $offset . '-' . $end . '&get_hateoas=false';
            try {
                $response = $request($url, 'GET', $headers);
            } catch (Throwable $exception) {
                return ['success' => false, 'exists' => false, 'message' => 'No se pudo consultar los seguimientos del ticket #' . $ticketId . ': ' . $exception->getMessage()];
            }

            if ((int) ($response['status'] ?? 0) < 200
                || (int) ($response['status'] ?? 0) >= 300
                || !is_array($response['json'] ?? null)) {
                return ['success' => false, 'exists' => false, 'message' => 'No se pudo consultar los seguimientos del ticket #' . $ticketId . ': ' . app_glpi_safe_message($response)];
            }

            $json = $response['json'];
            $rawCollection = isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;
            $rawCount = is_array($rawCollection) ? count($rawCollection) : 0;
            $unknownVisibilityMatch = false;
            foreach (app_glpi_sync_child_rows($json) as $row) {
                $existingContent = $row['content'] ?? $row['content_html'] ?? '';
                if (!is_string($existingContent)) {
                    continue;
                }
                $plainContent = html_entity_decode(strip_tags($existingContent), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!str_contains($plainContent, $reference)) {
                    continue;
                }

                // Only an explicitly public follow-up satisfies the pre-close requirement.
                // Unknown visibility is inconclusive: do not risk posting a duplicate.
                $visibility = filter_var($row['is_private'] ?? null, FILTER_VALIDATE_INT);
                if ($visibility === 0) {
                    return ['success' => true, 'exists' => true, 'message' => 'El seguimiento público previo de esta recuperación ya existe en GLPI.'];
                }
                if ($visibility === false || $visibility === null || !in_array((int) $visibility, [0, 1], true)) {
                    $unknownVisibilityMatch = true;
                }
                // A private match does not count as present; continue paging for a public copy.
            }

            $total = app_glpi_response_collection_total($response);
            if ($total === null) {
                if ($rawCount >= $pageSize) {
                    return ['success' => false, 'exists' => false, 'message' => 'GLPI devolvió una página completa de seguimientos sin totalcount ni Content-Range; no se enviará un POST que pudiera duplicarse.'];
                }
                return $unknownVisibilityMatch
                    ? ['success' => false, 'exists' => false, 'message' => 'GLPI devolvió un seguimiento coincidente sin visibilidad verificable; se mantiene pendiente para evitar una nota duplicada.']
                    : ['success' => true, 'exists' => false, 'message' => 'No se encontró el seguimiento de esta recuperación.'];
            }
            if ($offset + $rawCount >= $total) {
                return $unknownVisibilityMatch
                    ? ['success' => false, 'exists' => false, 'message' => 'GLPI devolvió un seguimiento coincidente sin visibilidad verificable; se mantiene pendiente para evitar una nota duplicada.']
                    : ['success' => true, 'exists' => false, 'message' => 'No se encontró el seguimiento de esta recuperación.'];
            }
            if ($rawCount === 0) {
                return ['success' => false, 'exists' => false, 'message' => 'GLPI informó más seguimientos de los que devolvió; no se enviará un POST ambiguo.'];
            }
            $offset += $rawCount;
        }

        return ['success' => false, 'exists' => false, 'message' => 'El historial del ticket excede el límite seguro de páginas consultadas.'];
    };

    $before = $findReference();
    if (empty($before['success'])) {
        return ['success' => false, 'message' => (string) ($before['message'] ?? 'No se pudo verificar el historial del ticket.')];
    }
    if (!empty($before['exists'])) {
        return ['success' => true, 'already_exists' => true, 'message' => 'El seguimiento de recuperación ya estaba registrado.'];
    }

    $body = json_encode([
        'input' => [
            'itemtype' => 'Ticket',
            'items_id' => $ticketId,
            'content' => $content,
            'is_private' => 0,
            'requesttypes_id' => 1,
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $postError = '';
    try {
        $post = $request($base . '/ITILFollowup/', 'POST', $headers, $body);
        if (!app_glpi_sync_response_ok($post)) {
            $postError = 'GLPI no aceptó el seguimiento del ticket #' . $ticketId . ': ' . app_glpi_safe_message($post);
        }
    } catch (Throwable $exception) {
        $postError = 'La solicitud del seguimiento del ticket #' . $ticketId . ' terminó con un error de transporte: ' . $exception->getMessage();
    }

    // Verify the follow-up before allowing the caller to close the ticket.
    $after = $findReference();
    if (!empty($after['success']) && !empty($after['exists'])) {
        return [
            'success' => true,
            'already_exists' => $postError !== '',
            'message' => 'El seguimiento público del consumible quedó verificado en GLPI.',
            'write' => [
                'method' => 'POST',
                'resource' => 'ITILFollowup',
                'fields' => [
                    'itemtype' => 'Ticket',
                    'items_id' => $ticketId,
                    'is_private' => 0,
                    'reference' => $reference,
                ],
                'verified_by_readback' => true,
            ],
        ];
    }
    if (empty($after['success'])) {
        return [
            'success' => false,
            'message' => ($postError !== '' ? $postError . ' ' : 'GLPI recibió el seguimiento. ')
                . (string) ($after['message'] ?? 'No fue posible verificar el seguimiento después del POST.'),
        ];
    }

    return [
        'success' => false,
        'message' => $postError !== ''
            ? $postError
            : 'GLPI aceptó el seguimiento, pero la lectura posterior no encontró su referencia única.',
    ];
}


function app_glpi_process_consumable_alerts(
    PDO $db,
    array $config,
    array $supplies,
    array $printerData,
    array $sourcePrinter,
    int $localPrinterId,
    int $glpiPrinterId,
    string $base,
    array $headers,
    callable $request
): array {
    if (empty($config['consumable_alerts_enabled'])) {
        return ['enabled' => false, 'results' => [], 'failures' => 0, 'writes' => [], 'message' => 'Alertas automáticas de consumibles desactivadas.'];
    }

    // Missing values are treated as enabled for compatibility with older callers.
    // Disabled printers still update their local alert/recovery state and telemetry;
    // only a new Ticket POST is suppressed.
    $ticketsEnabled = (int) ($sourcePrinter['consumable_tickets_enabled'] ?? 1) === 1;

    if ($localPrinterId < 1 || $glpiPrinterId < 1) {
        return ['enabled' => true, 'results' => [], 'failures' => 1, 'writes' => [], 'message' => 'No se pudo identificar de forma segura la impresora local y su activo GLPI; no se creó ningún ticket.'];
    }

    $threshold = filter_var($config['consumable_alert_threshold'] ?? 15, FILTER_VALIDATE_INT);
    if ($threshold === false || $threshold < 1 || $threshold > 99) {
        $threshold = 15;
    }
    $urgency = filter_var($config['consumable_alert_urgency'] ?? 3, FILTER_VALIDATE_INT);
    if ($urgency === false || $urgency < 1 || $urgency > 5) {
        $urgency = 3;
    }
    // Keep the recovery level configurable while retaining the historical
    // default hysteresis for older callers and existing installations.
    $defaultRecoveryThreshold = min(100, max($threshold + 10, 25));
    $recoveryThreshold = filter_var(
        $config['consumable_alert_recovery_threshold'] ?? $defaultRecoveryThreshold,
        FILTER_VALIDATE_INT
    );
    if ($recoveryThreshold === false || $recoveryThreshold < 1 || $recoveryThreshold > 100
        || $recoveryThreshold <= $threshold) {
        $recoveryThreshold = $defaultRecoveryThreshold;
    }
    $results = [];
    $writes = [];
    $failures = 0;
    $measurableCount = 0;
    $receptacleCount = 0;
    $now = gmdate('Y-m-d H:i:s');
    $persistAlertState = static function (
        PDO $database,
        int $printerId,
        string $consumableKey,
        string $consumableName,
        int $percentage,
        int $threshold,
        bool $isLow,
        ?int $ticketId,
        bool $ticketLinked,
        string $status,
        string $lastError,
        string $triggeredAt,
        ?string $recoveredAt,
        bool $clearTicket = false,
        bool $preserveUnboundAssetBinding = false
    ) use ($glpiPrinterId): void {
        app_glpi_store_consumable_alert_state(
            $database,
            $printerId,
            $consumableKey,
            $consumableName,
            $percentage,
            $threshold,
            $isLow,
            $ticketId,
            $ticketLinked,
            $status,
            $lastError,
            $triggeredAt,
            $recoveredAt,
            $clearTicket,
            $preserveUnboundAssetBinding ? null : $glpiPrinterId
        );
    };

    foreach ($supplies as $supply) {
        if (!is_array($supply)) {
            continue;
        }
        $percentage = filter_var($supply['percentage'] ?? null, FILTER_VALIDATE_INT);
        if ($percentage === false || $percentage === null || $percentage < 0 || $percentage > 100) {
            continue;
        }
        $measurableCount++;
        $isReceptacle = (int) ($supply['class'] ?? 0) === 4;
        $percentageDirection = 'remaining';
        $percentageLabel = trim((string) ($supply['percentage_label'] ?? ''));
        if ($isReceptacle) {
            // Class 4 is a receptacle; RFC 3805 says this level is free space,
            // not the amount of waste already collected. Override legacy or
            // vendor-specific direction/labels to keep the alert unambiguous.
            $receptacleCount++;
            $percentageLabel = 'Espacio libre restante';
        } elseif ($percentageLabel === '') {
            $percentageLabel = 'Vida restante';
        }
        // The configured threshold always applies to the reported remaining
        // percentage: alert at/below the threshold and recover above hysteresis.
        $supplyThreshold = $threshold;
        $supplyRecoveryThreshold = $recoveryThreshold;
        $key = app_glpi_consumable_alert_key($supply);
        $description = trim((string) ($supply['description'] ?? ''));
        $colorant = trim((string) ($supply['colorant'] ?? ''));
        $name = $description !== '' ? $description : ($colorant !== '' ? 'Consumible ' . $colorant : 'Consumible ' . (string) ($supply['index'] ?? 'sin índice'));
        $existing = app_glpi_consumable_alert_state($db, $localPrinterId, $key);
        $legacyUnbound = false;
        $knownAssetMismatch = false;
        if (is_array($existing)) {
            $storedAsset = filter_var($existing['glpi_printer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $legacyUnbound = $storedAsset === false || $storedAsset === null;
            $knownAssetMismatch = !$legacyUnbound && (int) $storedAsset !== $glpiPrinterId;
            if ($knownAssetMismatch) $existing = null;
        }
        $wasLow = is_array($existing) && (int) ($existing['is_low'] ?? 0) === 1;
        $ticketId = is_array($existing) && (int) ($existing['glpi_ticket_id'] ?? 0) > 0 ? (int) $existing['glpi_ticket_id'] : null;
        // A persisted linked flag is not ownership evidence when the original
        // GLPI asset binding is unknown. Only a successful read-only
        // Item_Ticket check may promote this legacy row to a bound ticket.
        $ticketLinked = !$legacyUnbound && is_array($existing)
            && (int) ($existing['glpi_ticket_linked'] ?? 0) === 1;
        $triggeredAt = is_array($existing) ? (string) ($existing['triggered_at'] ?? $now) : $now;
        $recoveredAt = is_array($existing) ? (($existing['recovered_at'] ?? null) !== null ? (string) $existing['recovered_at'] : null) : null;
        $status = (string) ($existing['status'] ?? 'normal');
        $lastError = in_array($status, ['recovered_link_pending', 'recovered_ticket_close_pending', 'recovered_ticket_followup_pending'], true)
            ? (string) ($existing['last_error'] ?? '')
            : '';
        $ticketReadForRecovery = null;
        $ticketRelationForRecovery = null;
        $legacyTicketDiscarded = false;

        // Migration 013 leaves older rows unbound. Adopt them only after the
        // prior ticket itself and its exact Printer relation are verified.
        if ($legacyUnbound && is_array($existing) && (int) ($existing['is_low'] ?? 0) === 1) {
            if ($ticketId !== null) {
                try {
                    $ticketRead = $request($base . '/Ticket/' . $ticketId, 'GET', $headers);
                    $ticketReadForRecovery = $ticketRead;
                    $ticketHttp = (int) ($ticketRead['status'] ?? 0);
                    if ($ticketHttp >= 200 && $ticketHttp < 300) {
                        $legacyTicketPayload = app_glpi_sync_item_payload($ticketRead['json'] ?? null);
                        $legacyTicketStatus = filter_var($legacyTicketPayload['status'] ?? null, FILTER_VALIDATE_INT);
                        if ($legacyTicketStatus !== false && $legacyTicketStatus !== null
                            && in_array((int) $legacyTicketStatus, [5, 6], true)) {
                            // The ticket is terminal, but the consumable episode
                            // is not. Forget the old ticket and keep this episode
                            // active until the configured recovery threshold is met.
                            $terminalLegacyTicketId = $ticketId;
                            $ticketId = null;
                            $existing['glpi_ticket_id'] = null;
                            $existing['glpi_ticket_linked'] = 0;
                            $existing['glpi_printer_id'] = $glpiPrinterId;
                            $legacyTicketDiscarded = true;
                            $legacyUnbound = false;
                            $wasLow = true;
                            $recoveredAt = null;
                            $status = (int) $legacyTicketStatus === 5 ? 'legacy_ticket_solved' : 'legacy_ticket_closed';
                            $terminalWord = $status === 'legacy_ticket_solved' ? 'resuelto' : 'cerrado';
                            $lastError = 'El ticket heredado #' . $terminalLegacyTicketId . ' ya estaba ' . $terminalWord
                                . '. Se conserva el episodio actual y no se creará otro ticket hasta alcanzar el umbral de recuperación ('
                                . $supplyRecoveryThreshold . ' %).';
                            $existing['status'] = $status;
                            $existing['last_error'] = $lastError;
                            $ticketLinked = false;
                        } elseif ($legacyTicketStatus === false || $legacyTicketStatus === null) {
                            $lastError = 'GLPI no devolvió un estado válido para el ticket heredado #' . $ticketId . '.';
                            $existing['status'] = 'legacy_episode_unresolved';
                            $existing['last_error'] = $lastError;
                        } else {
                            // An unbound historical row cannot prove which asset
                            // originally owned its ticket. Adoption is read-only:
                            // never create Item_Ticket for the currently mapped asset.
                            $link = app_glpi_read_consumable_ticket_printer_relation(
                                $request,
                                $base,
                                $headers,
                                $ticketId,
                                $glpiPrinterId
                            );
                            $ticketRelationForRecovery = $link;
                            if (!empty($link['success']) && !empty($link['exists'])) {
                                $ticketLinked = true;
                                $legacyUnbound = false;
                                $existing['glpi_printer_id'] = $glpiPrinterId;
                                $status = 'legacy_episode_adopted';
                                $lastError = '';
                            } else {
                                $ticketLinked = false;
                                $lastError = !empty($link['success'])
                                    ? 'El ticket heredado #' . $ticketId . ' no tiene una relación Item_Ticket exacta con Printer #' . $glpiPrinterId . '; no se creará un vínculo retroactivo sin conocer el activo original.'
                                    : (string) ($link['message'] ?? 'No se pudo verificar la relación del ticket heredado.');
                                $existing['status'] = 'legacy_episode_unresolved';
                                $existing['last_error'] = $lastError;
                            }
                        }
                    } elseif ($ticketHttp === 404) {
                        $ticketId = null;
                        $ticketLinked = false;
                        $existing['glpi_ticket_id'] = null;
                        $existing['glpi_ticket_linked'] = 0;
                        $existing['status'] = 'legacy_ticket_missing';
                        $legacyTicketDiscarded = true;
                        $legacyUnbound = false;
                        $wasLow = false;
                        $triggeredAt = $now;
                        $recoveredAt = null;
                    } else {
                        $lastError = 'No se pudo verificar el ticket heredado #' . $ticketId . ': ' . app_glpi_safe_message($ticketRead);
                        $existing['status'] = 'legacy_episode_unresolved';
                        $existing['last_error'] = $lastError;
                    }
                } catch (Throwable $exception) {
                    $lastError = 'No se pudo verificar el ticket heredado #' . $ticketId . ': ' . $exception->getMessage();
                    $existing['status'] = 'legacy_episode_unresolved';
                    $existing['last_error'] = $lastError;
                }
            } elseif (in_array($status, ['creating', 'creation_uncertain', 'creation_id_missing', 'creation_not_verified', 'legacy_episode_unresolved'], true)) {
                // Preserve ambiguous creation markers; a new POST could create a duplicate.
                $existing['status'] = $status;
                $existing['last_error'] = (string) ($existing['last_error'] ?? 'El estado heredado no tiene un ID de ticket verificable; no se repetirá el POST.');
            } else {
                $existing['status'] = 'legacy_episode_unresolved';
                $existing['last_error'] = 'El episodio heredado no tiene un ticket verificable; se conserva sin crear un ticket duplicado.';
            }
        }
        if ($knownAssetMismatch) {
            // A confirmed different asset starts a separate alert episode and
            // must not inherit the previous asset's ticket.
            $legacyUnbound = false;
        }

        // Clear a previous ticket inherited from another GLPI asset. This flag
        // is also set later when GLPI confirms the previous ticket is terminal.
        $clearPreviousTicket = $knownAssetMismatch || $legacyTicketDiscarded;

        // Keep trigger and recovery disjoint even when the configured trigger is 100%.
        $hasRecovered = $percentage > $supplyThreshold && $percentage >= $supplyRecoveryThreshold;
        $hasNotReachedThreshold = $percentage > $supplyThreshold;

        // Reconcile historical rows already marked "recovered" by older
        // releases as well as an active recovery or an explicitly pending close.
        // Finalized states are excluded so a later manual reopen is respected.
        $closeAlreadyFinalized = in_array($status, ['recovered_ticket_closed', 'recovered_ticket_solved'], true);
        $isPendingClosure = in_array($status, [
            'recovered_link_pending',
            'recovered_ticket_close_pending',
            'recovered_ticket_followup_pending',
        ], true);
        $closeDue = !$closeAlreadyFinalized && (
            $wasLow || in_array($status, ['recovered', 'recovered_link_pending', 'recovered_ticket_close_pending', 'recovered_ticket_followup_pending'], true)
        );
        // A previous sync already crossed recovery and persisted a close/link/follow-up
        // failure. Retry while the level stays above the alert trigger.
        $shouldRetryPendingClosure = $isPendingClosure && $percentage > $supplyThreshold;

        if ($hasRecovered || $shouldRetryPendingClosure) {
            $ticketMissing = false;
            $ticketCloseStatus = 'not_due';

            if ($ticketId !== null && $closeDue) {
                try {
                    // Reuse the legacy-adoption read when present. Read Ticket
                    // before Item_Ticket so terminal tickets never fail because
                    // of an unrelated or historical asset association.
                    $ticketRead = $ticketReadForRecovery;
                    if ($ticketRead === null) {
                        $ticketRead = $request($base . '/Ticket/' . $ticketId, 'GET', $headers);
                    }
                    $ticketHttp = (int) ($ticketRead['status'] ?? 0);
                    if ($ticketHttp === 404) {
                        $ticketMissing = true;
                        $ticketId = null;
                        $ticketLinked = false;
                    } elseif ($ticketHttp >= 200 && $ticketHttp < 300) {
                        $ticketPayload = app_glpi_sync_item_payload($ticketRead['json'] ?? null);
                        $ticketState = filter_var($ticketPayload['status'] ?? null, FILTER_VALIDATE_INT);
                        if ($ticketState !== false && $ticketState !== null && (int) $ticketState === 5) {
                            $ticketCloseStatus = 'already_solved';
                        } elseif ($ticketState !== false && $ticketState !== null && (int) $ticketState === 6) {
                            $ticketCloseStatus = 'already_closed';
                        } elseif ($ticketState === false || $ticketState === null) {
                            $ticketCloseStatus = 'close_pending';
                            $lastError = 'GLPI no devolvió un estado válido para el ticket #' . $ticketId . '.';
                            $failures++;
                        } else {
                            if ($legacyUnbound) {
                                // An older row without an asset binding may only
                                // close when GLPI already proves the exact relation.
                                // Reuse the read-only adoption result when available.
                                $link = $ticketRelationForRecovery ?? app_glpi_read_consumable_ticket_printer_relation(
                                    $request,
                                    $base,
                                    $headers,
                                    $ticketId,
                                    $glpiPrinterId
                                );
                                $ticketLinked = !empty($link['success']) && !empty($link['exists']);
                                if ($ticketLinked) {
                                    $legacyUnbound = false;
                                } else {
                                    $lastError = (string) ($link['message'] ?? 'El ticket histórico no tiene una relación verificable con esta impresora.');
                                    if (!empty($link['success'])) {
                                        $lastError = 'El ticket histórico no está relacionado con esta impresora GLPI; no se creará un vínculo retroactivo sin conocer el activo original.';
                                    }
                                    $ticketCloseStatus = 'close_skipped_unlinked';
                                    if (!empty($link['success'])) {
                                        $lastError = 'El ticket histórico abierto #' . $ticketId
                                            . ' no tiene una relación Item_Ticket exacta con esta impresora. Por seguridad no se creó un vínculo retroactivo; revisa el activo original y vincula el ticket manualmente si corresponde, o resuélvelo/cierra si ya no requiere atención.';
                                    } else {
                                        $failures++;
                                    }
                                }
                            } else {
                                $link = app_glpi_attach_consumable_ticket($request, $base, $headers, $ticketId, $glpiPrinterId);
                                $ticketLinked = !empty($link['success']);
                                if (!$ticketLinked) {
                                    $lastError = (string) ($link['message'] ?? 'No se pudo verificar la relación del ticket con la impresora.');
                                    $ticketCloseStatus = 'close_skipped_unlinked';
                                    $failures++;
                                } elseif (!empty($link['created'])) {
                                    $writes[] = [
                                        'method' => 'POST',
                                        'resource' => 'Item_Ticket',
                                        'fields' => ['tickets_id' => $ticketId, 'itemtype' => 'Printer', 'items_id' => $glpiPrinterId],
                                        'verified_by_readback' => true,
                                    ];
                                }
                            }

                            if ($ticketLinked) {
                                $lastError = '';
                                $followupReference = 'SMNP-RECOVERY-' . strtoupper(substr(
                                    hash('sha256', $localPrinterId . '|' . $key . '|' . $triggeredAt . '|' . $ticketId),
                                    0,
                                    16
                                ));
                                $followup = app_glpi_ensure_consumable_recovery_followup(
                                    $request, $base, $headers, $ticketId,
                                    (string) ($sourcePrinter['name'] ?? $printerData['name'] ?? 'Impresora'),
                                    $name, (int) $percentage, $percentageLabel, $followupReference
                                );
                                if (empty($followup['success'])) {
                                    // Never close the ticket unless its public installation note
                                    // has been stored and verified in the GLPI timeline.
                                    $ticketCloseStatus = 'followup_pending';
                                    $lastError = (string) ($followup['message'] ?? 'No se pudo verificar el seguimiento del consumible.');
                                    $failures++;
                                } else {
                                    if (isset($followup['write']) && is_array($followup['write'])) {
                                        $writes[] = $followup['write'];
                                    }
                                    // Re-read immediately before PUT so an operator status change
                                    // already saved since the earlier Ticket GET is respected.
                                    // GET/PUT is still not atomic; a later update can race.
                                    $close = app_glpi_close_recovered_consumable_ticket($request, $base, $headers, $ticketId);
                                    $ticketCloseStatus = (string) ($close['status'] ?? 'close_pending');
                                    if (!empty($close['success'])) {
                                        if (isset($close['write'])) $writes[] = $close['write'];
                                        $lastError = '';
                                    } else {
                                        $lastError = (string) ($close['message'] ?? 'No se pudo cerrar el ticket recuperado.');
                                        $failures++;
                                    }
                                }
                            }
                        }
                    } else {
                        $ticketLinked = false;
                        $lastError = 'No se pudo consultar el ticket #' . $ticketId . ' antes de cerrarlo: ' . app_glpi_safe_message($ticketRead);
                        $ticketCloseStatus = 'close_pending';
                        $failures++;
                    }
                } catch (Throwable $exception) {
                    $lastError = 'No se pudo completar la verificación/cierre del ticket #' . $ticketId . ': ' . $exception->getMessage();
                    $ticketCloseStatus = 'close_pending';
                    $failures++;
                }
            }

            if ($ticketMissing) {
                $recoveryStatus = 'recovered_ticket_missing';
            } elseif ($ticketId === null) {
                $recoveryStatus = 'recovered';
            } elseif (!$closeDue) {
                // Preserve the previous event result, but never send another PUT
                // if a technician later reopens a ticket closed by this episode.
                $recoveryStatus = in_array($status, ['recovered_ticket_closed', 'recovered_ticket_solved'], true)
                    ? $status
                    : 'recovered';
            } elseif ($ticketCloseStatus === 'closed_verified' || $ticketCloseStatus === 'already_closed') {
                $recoveryStatus = 'recovered_ticket_closed';
            } elseif ($ticketCloseStatus === 'already_solved') {
                $recoveryStatus = 'recovered_ticket_solved';
            } elseif ($ticketCloseStatus === 'followup_pending') {
                $recoveryStatus = 'recovered_ticket_followup_pending';
            } elseif ($ticketCloseStatus === 'close_skipped_unlinked') {
                $recoveryStatus = 'recovered_link_pending';
            } else {
                $recoveryStatus = 'recovered_ticket_close_pending';
            }

            $recoveryMessage = $hasRecovered
                ? 'El nivel se recuperó a ' . $percentage . ' %; la alerta quedó rearmada.'
                : 'El nivel está en conciliación pendiente de una recuperación anterior; la lectura actual (' . $percentage . ' %) sigue por encima del umbral de alerta (' . $supplyThreshold . ' %). Se reintentó el vínculo/cierre pendiente.';
            if ($ticketMissing) {
                $recoveryMessage .= ' El ticket anterior ya no existe; se limpió su referencia local.';
            } elseif ($ticketId !== null && !$closeDue) {
                if ($status === 'recovered_ticket_closed') {
                    $recoveryMessage .= ' El cierre se había confirmado en la recuperación anterior; no se vuelve a cerrar si un técnico lo reabre.';
                } elseif ($status === 'recovered_ticket_solved') {
                    $recoveryMessage .= ' El ticket ya estaba resuelto; no se repite ninguna modificación.';
                } else {
                    $recoveryMessage .= ' El registro ya estaba recuperado antes de esta versión; no se inicia un cierre retroactivo.';
                }
            } elseif ($ticketId !== null && $ticketCloseStatus === 'followup_pending') {
                $recoveryMessage .= ' El ticket permanece abierto porque no se pudo verificar el seguimiento público de instalación: ' . $lastError;
            } elseif ($ticketId !== null && $ticketCloseStatus === 'already_solved') {
                $recoveryMessage .= ' El ticket ya estaba resuelto (estado 5); no se presenta como cerrado.';
            } elseif ($ticketId !== null && in_array($ticketCloseStatus, ['closed_verified', 'already_closed'], true)) {
                $recoveryMessage .= $ticketCloseStatus === 'closed_verified'
                    ? ' El ticket se cerró y su estado 6 quedó verificado mediante GET.'
                    : ' El ticket ya estaba cerrado (estado 6); no fue necesario modificarlo.';
            } elseif ($ticketId !== null && !$ticketLinked) {
                $recoveryMessage .= ' El cierre queda pendiente porque no se pudo verificar la relación exacta con esta impresora: ' . $lastError;
            } elseif ($ticketId !== null && $closeDue) {
                $recoveryMessage .= ' El cierre del ticket está pendiente de confirmación: ' . $lastError;
            }

            $persistAlertState(
                $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                false, $ticketId, $ticketLinked, $recoveryStatus, $lastError, $triggeredAt,
                $wasLow ? $now : $recoveredAt,
                $ticketMissing || $clearPreviousTicket,
                $legacyUnbound
            );
            $results[] = [
                'consumable' => $name,
                'percentage' => (int) $percentage,
                'threshold' => $supplyThreshold,
                'direction' => $percentageDirection,
                'percentage_label' => $percentageLabel,
                'status' => $recoveryStatus,
                'ticket_id' => $ticketId,
                'message' => $recoveryMessage,
            ];
            continue;
        }

        // A pending recovery that falls back to the low threshold must reach the
        // ordinary previous-ticket check: reuse an open ticket, or clear a terminal
        // ticket before creating a new low episode.

        if ($hasNotReachedThreshold) {
            // Between trigger and recovery levels: preserve an already active episode.
            if ($wasLow) {
                $legacyLinkPending = $legacyUnbound && $ticketId !== null && !$ticketLinked;
                $heldStatus = $legacyLinkPending ? 'existing_ticket_link_pending' : $status;
                $heldError = $legacyLinkPending
                    ? ($lastError !== '' ? $lastError : 'El ticket heredado no tiene una relación exacta verificable con esta impresora.')
                    : (string) ($existing['last_error'] ?? '');
                $persistAlertState(
                    $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                    true, $ticketId, $ticketLinked, $heldStatus, $heldError,
                    $triggeredAt, $recoveredAt, $clearPreviousTicket, $legacyUnbound
                );
                if ($legacyLinkPending) {
                    $results[] = [
                        'consumable' => $name,
                        'percentage' => (int) $percentage,
                        'threshold' => $supplyThreshold,
                        'direction' => $percentageDirection,
                        'percentage_label' => $percentageLabel,
                        'status' => 'existing_ticket_link_pending',
                        'ticket_id' => $ticketId,
                        'message' => $heldError . ' No se creó una relación retroactiva.',
                    ];
                }
            }
            continue;
        }

        // An unbound legacy ticket cannot be attached to the current asset just
        // because the supply is low again. Keep it pending until its exact
        // existing Item_Ticket relation can be verified or an operator reviews it.
        if ($legacyUnbound && $ticketId !== null) {
            // Do not trust a migrated Boolean link marker without a saved
            // printer binding and a successful exact relation read.
            $legacyPendingMessage = $lastError !== ''
                ? $lastError
                : 'El activo original del ticket heredado no está guardado y GLPI no confirma una relación exacta con esta impresora.';
            $persistAlertState(
                $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                true, $ticketId, false, 'existing_ticket_link_pending', $legacyPendingMessage,
                $triggeredAt, $recoveredAt, false, true
            );
            $results[] = [
                'consumable' => $name,
                'percentage' => (int) $percentage,
                'threshold' => $supplyThreshold,
                'direction' => $percentageDirection,
                'percentage_label' => $percentageLabel,
                'status' => 'existing_ticket_link_pending',
                'ticket_id' => $ticketId,
                'message' => $legacyPendingMessage . ' No se creó una relación retroactiva.',
            ];
            continue;
        }

        // Check any previous ticket before deciding whether this reading belongs
        // to an already-low episode. A terminal ticket must not be reused even if
        // an older alert row still says is_low=1 after a recovery/re-arm sequence.
        $terminalTicketStatus = null;
        $shouldVerifyPreviousTicket = $ticketId !== null && (
            !$wasLow || in_array($status, [
                'recovered', 'recovered_link_pending', 'recovered_ticket_close_pending',
                'recovered_ticket_followup_pending', 'recovered_ticket_closed', 'recovered_ticket_solved',
                'recovered_ticket_missing', 'ticket_creation_disabled',
            ], true)
        );
        if ($shouldVerifyPreviousTicket) {
            try {
                $terminalTicketStatus = app_glpi_consumable_ticket_is_terminal($request, $base, $headers, $ticketId);
            } catch (Throwable $exception) {
                $lastError = 'No se pudo consultar el estado del ticket anterior: ' . $exception->getMessage();
            }
            if ($terminalTicketStatus === true) {
                $ticketId = null;
                $ticketLinked = false;
                $clearPreviousTicket = true;
                $wasLow = false;
                $lastError = '';
                $triggeredAt = $now;
                $recoveredAt = null;
            }
        }

        // The supply is at/below threshold. Reuse the current episode when active.
        if ($wasLow) {
            if ($ticketId === null && in_array($status, ['legacy_ticket_solved', 'legacy_ticket_closed'], true)) {
                $terminalMessage = (string) ($existing['last_error'] ?? '');
                if ($terminalMessage === '') {
                    $terminalWord = $status === 'legacy_ticket_solved' ? 'resuelto' : 'cerrado';
                    $terminalMessage = 'El ticket heredado ya estaba ' . $terminalWord
                        . '. El episodio sigue activo y no se creará otro ticket hasta alcanzar el umbral de recuperación ('
                        . $supplyRecoveryThreshold . ' %).';
                }
                $persistAlertState(
                    $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                    true, null, false, $status, $terminalMessage, $triggeredAt, $recoveredAt,
                    $clearPreviousTicket
                );
                $results[] = [
                    'consumable' => $name,
                    'percentage' => (int) $percentage,
                    'threshold' => $supplyThreshold,
                    'direction' => $percentageDirection,
                    'percentage_label' => $percentageLabel,
                    'status' => $status,
                    'ticket_id' => null,
                    'message' => $terminalMessage,
                ];
                continue;
            }

            if ($ticketId === null && $status !== 'ticket_creation_disabled') {
                $lastError = (string) ($existing['last_error'] ?? 'El episodio quedó registrado sin un ID de ticket verificable.');
                $failures++;
                $results[] = [
                    'consumable' => $name,
                    'percentage' => (int) $percentage,
                    'threshold' => $supplyThreshold,
                    'direction' => $percentageDirection,
                    'percentage_label' => $percentageLabel,
                    'status' => 'creation_not_verified',
                    'ticket_id' => null,
                    'message' => $lastError !== '' ? $lastError : 'Se evitó repetir el POST para no generar tickets duplicados. Revisa GLPI manualmente.',
                ];
                $persistAlertState(
                    $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                    true, null, false, 'creation_not_verified', $lastError, $triggeredAt, $recoveredAt
                );
                continue;
            }

            if ($ticketId === null && !$ticketsEnabled) {
                $message = 'El consumible sigue por debajo del umbral, pero la creación de tickets está desactivada para esta impresora.';
                $persistAlertState(
                    $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                    true, null, false, 'ticket_creation_disabled', '', $triggeredAt, $recoveredAt
                );
                $results[] = [
                    'consumable' => $name,
                    'percentage' => (int) $percentage,
                    'threshold' => $supplyThreshold,
                    'direction' => $percentageDirection,
                    'percentage_label' => $percentageLabel,
                    'status' => 'ticket_creation_disabled',
                    'ticket_id' => null,
                    'message' => $message,
                ];
                continue;
            }

            if ($ticketId !== null) {
                // The ticket was created but its Item_Ticket relation may have
                // failed. Retry only the relation; never POST a second Ticket.
                if (!$ticketLinked) {
                    try {
                        $link = app_glpi_attach_consumable_ticket($request, $base, $headers, $ticketId, $glpiPrinterId);
                        if ($link['success']) {
                            $ticketLinked = true;
                            $lastError = '';
                            if (!empty($link['created'])) {
                                $writes[] = ['method' => 'POST', 'resource' => 'Item_Ticket', 'fields' => ['tickets_id' => $ticketId, 'itemtype' => 'Printer', 'items_id' => $glpiPrinterId], 'verified_by_readback' => true];
                            }
                        } else {
                            $lastError = $link['message'];
                            $failures++;
                        }
                    } catch (Throwable $exception) {
                        $lastError = $exception->getMessage();
                        $failures++;
                    }
                }
                $persistAlertState(
                    $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                    true, $ticketId, $ticketLinked, $ticketLinked ? 'created_linked' : 'link_failed', $lastError, $triggeredAt, null
                );
                $results[] = [
                    'consumable' => $name,
                    'percentage' => (int) $percentage,
                    'threshold' => $supplyThreshold,
                    'direction' => $percentageDirection,
                    'percentage_label' => $percentageLabel,
                    'status' => $ticketLinked ? 'already_created_linked' : 'created_link_pending',
                    'ticket_id' => $ticketId,
                    'message' => 'Se conserva el ticket #' . $ticketId . ' del episodio actual; no se creó otro.' . ($ticketLinked ? ' La impresora está relacionada.' : ' La relación con la impresora sigue pendiente: ' . $lastError),
                ];
                continue;
            }
            // A previously disabled episode may create a ticket when the operator
            // re-enables the option and the consumable is still below threshold.
        } elseif ($ticketId !== null) {
            // The consumable was replaced and dropped again. Do not create a new
            // ticket while the previous ticket remains open; reuse it conservatively.
            if ($terminalTicketStatus === null && $lastError === '') {
                $lastError = 'GLPI no confirmó si el ticket anterior está resuelto/cerrado; se reutilizó para evitar duplicados.';
            }
            $persistAlertState(
                $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                true, $ticketId, $ticketLinked, 'reused_existing_ticket', $lastError, $triggeredAt, null
            );
            if (!$ticketLinked) {
                try {
                    $link = app_glpi_attach_consumable_ticket($request, $base, $headers, $ticketId, $glpiPrinterId);
                    if ($link['success']) {
                        $ticketLinked = true;
                        if (!empty($link['created'])) {
                            $writes[] = ['method' => 'POST', 'resource' => 'Item_Ticket', 'fields' => ['tickets_id' => $ticketId, 'itemtype' => 'Printer', 'items_id' => $glpiPrinterId], 'verified_by_readback' => true];
                        }
                    } else {
                        $lastError = $link['message'];
                        $failures++;
                    }
                } catch (Throwable $exception) {
                    $lastError = $exception->getMessage();
                    $failures++;
                }
                $persistAlertState(
                    $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                    true, $ticketId, $ticketLinked, $ticketLinked ? 'linked_existing_ticket' : 'link_failed', $lastError, $triggeredAt, null
                );
            }
            $results[] = [
                'consumable' => $name,
                'percentage' => (int) $percentage,
                'threshold' => $supplyThreshold,
                'direction' => $percentageDirection,
                'percentage_label' => $percentageLabel,
                'status' => $ticketLinked ? 'reused_existing_ticket' : 'existing_ticket_link_pending',
                'ticket_id' => $ticketId,
                'message' => 'Se reutilizó el ticket existente #' . $ticketId . ' para evitar duplicar solicitudes del mismo consumible.' . ($lastError !== '' ? ' ' . $lastError : ''),
            ];
            continue;
        } else {
            $triggeredAt = $now;
        }

        // Calculate this only after the previous-ticket branch has had a chance
        // to invalidate a terminal ticket. This clears its ID from both the
        // disabled-episode state and the enabled creating marker for the new episode.
        $clearPreviousTicket = $clearPreviousTicket || ($knownAssetMismatch ?? false) || (is_array($existing)
            && (int) ($existing['glpi_ticket_id'] ?? 0) > 0
            && $ticketId === null);

        if (!$ticketsEnabled) {
            $message = 'Consumible por debajo del umbral (' . $percentage . ' %), pero la creación automática de tickets está desactivada para esta impresora.';
            $persistAlertState(
                $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                true, null, false, 'ticket_creation_disabled', '', $triggeredAt, null,
                $clearPreviousTicket
            );
            $results[] = [
                'consumable' => $name,
                'percentage' => (int) $percentage,
                'threshold' => $supplyThreshold,
                'direction' => $percentageDirection,
                'percentage_label' => $percentageLabel,
                'status' => 'ticket_creation_disabled',
                'ticket_id' => null,
                'message' => $message,
            ];
            continue;
        }

        $printerName = trim((string) ($printerData['name'] ?? $sourcePrinter['name'] ?? ''));
        if ($printerName === '') {
            $printerName = 'Impresora GLPI #' . $glpiPrinterId;
        }
        $serial = trim((string) ($printerData['serial'] ?? ''));
        $ipAddress = trim((string) ($sourcePrinter['ip_address'] ?? ''));
        $location = trim((string) ($sourcePrinter['location'] ?? ''));
        $ticketName = 'Consumible bajo: ' . $printerName . ' - ' . $name;
        if (function_exists('mb_substr')) {
            $ticketName = mb_substr($ticketName, 0, 250, 'UTF-8');
        } else {
            $ticketName = substr($ticketName, 0, 250);
        }
        $contentLines = [
            'SMNP Printer detectó un consumible en el umbral de reposición.',
            '',
            'Impresora GLPI: ' . $printerName . ' (#' . $glpiPrinterId . ')',
            'Consumible: ' . $name,
            $percentageLabel . ' reportado por SNMP: ' . $percentage . ' %',
            'Umbral de alerta: ' . $supplyThreshold . ' %' . ($isReceptacle ? ' de espacio libre restante' : ' de vida restante'),
            'Fecha de detección (UTC): ' . $now,
        ];
        if ($serial !== '') {
            $contentLines[] = 'Número de serie: ' . $serial;
        }
        if ($ipAddress !== '') {
            $contentLines[] = 'Dirección IP: ' . $ipAddress;
        }
        if ($location !== '') {
            $contentLines[] = 'Ubicación registrada en SMNP Printer: ' . $location;
        }
        $entityId = filter_var($printerData['entities_id'] ?? null, FILTER_VALIDATE_INT);
        $ticketInput = [
            'name' => $ticketName,
            'content' => implode("\n", $contentLines),
            'type' => 2, // Native GLPI demand/request, not an incident.
            'urgency' => (int) $urgency,
        ];
        if ($entityId !== false && $entityId !== null && $entityId >= 0) {
            $ticketInput['entities_id'] = (int) $entityId;
        }
        $ticketInput += app_glpi_ticket_prefill_fields(
            $printerData,
            app_glpi_profile_ticket_category($db, $localPrinterId)
        );
        $ticketPayload = json_encode(['input' => $ticketInput], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // All local ticket fields and the JSON payload are ready before persisting
        // the marker. A local preparation error therefore leaves the episode retryable.
        // The marker still precedes the external POST to prevent duplicate tickets
        // if GLPI commits the request but the worker loses the response.
        $persistAlertState(
            $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
            true, null, false, 'creating', '', $triggeredAt, null, $clearPreviousTicket
        );

        try {
            $ticketResponse = $request($base . '/Ticket/', 'POST', $headers, $ticketPayload);
        } catch (Throwable $exception) {
            $lastError = 'No se pudo confirmar la respuesta del POST Ticket. Se bloqueó el reintento automático para evitar tickets duplicados: ' . $exception->getMessage();
            $persistAlertState(
                $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                true, null, false, 'creation_uncertain', $lastError, $triggeredAt, null
            );
            $failures++;
            $results[] = ['consumable' => $name, 'percentage' => (int) $percentage, 'threshold' => $supplyThreshold, 'direction' => $percentageDirection, 'percentage_label' => $percentageLabel, 'status' => 'creation_uncertain', 'ticket_id' => null, 'message' => $lastError];
            continue;
        }

        if (!app_glpi_sync_response_ok($ticketResponse)) {
            $httpStatus = (int) ($ticketResponse['status'] ?? 0);
            // A definitive 4xx response (except request timeout) means GLPI
            // rejected the operation before creating the item; retry on the
            // next normal sync after credentials/rights/input are corrected.
            // A network/5xx/408 outcome may have committed remotely, so retain
            // the episode marker and do not blindly repeat Ticket creation.
            $definitivelyRejected = $httpStatus >= 400 && $httpStatus < 500 && $httpStatus !== 408;
            $lastError = 'GLPI rechazó la creación del ticket: ' . app_glpi_safe_message($ticketResponse);
            $persistAlertState(
                $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                !$definitivelyRejected, null, false,
                $definitivelyRejected ? 'creation_rejected_retryable' : 'creation_uncertain',
                $lastError, $triggeredAt, null
            );
            $failures++;
            $results[] = [
                'consumable' => $name,
                'percentage' => (int) $percentage,
                'threshold' => $supplyThreshold,
                'direction' => $percentageDirection,
                'percentage_label' => $percentageLabel,
                'status' => $definitivelyRejected ? 'creation_rejected_retryable' : 'creation_uncertain',
                'ticket_id' => null,
                'message' => $lastError . ($definitivelyRejected ? ' Se volverá a intentar en la siguiente sincronización.' : ' No se repetirá automáticamente para evitar duplicados ante un resultado ambiguo.'),
            ];
            continue;
        }

        $ticketId = app_glpi_catalog_created_id($ticketResponse);
        if ($ticketId === null) {
            $lastError = 'GLPI aceptó el POST Ticket, pero no devolvió un ID verificable. No se repetirá automáticamente la creación para evitar duplicados; revisa la lista de tickets en GLPI.';
            $persistAlertState(
                $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
                true, null, false, 'creation_id_missing', $lastError, $triggeredAt, null
            );
            $failures++;
            $results[] = ['consumable' => $name, 'percentage' => (int) $percentage, 'threshold' => $supplyThreshold, 'direction' => $percentageDirection, 'percentage_label' => $percentageLabel, 'status' => 'creation_id_missing', 'ticket_id' => null, 'message' => $lastError];
            continue;
        }

        $writes[] = ['method' => 'POST', 'resource' => 'Ticket', 'fields' => ['name' => $ticketName, 'type' => 2, 'urgency' => (int) $urgency], 'ticket_id' => $ticketId, 'verified_by_readback' => false];
        $linkMessage = '';
        try {
            $link = app_glpi_attach_consumable_ticket($request, $base, $headers, $ticketId, $glpiPrinterId);
            $ticketLinked = $link['success'];
            if (!$ticketLinked) {
                $linkMessage = $link['message'];
                $failures++;
            }
        } catch (Throwable $exception) {
            $ticketLinked = false;
            $linkMessage = $exception->getMessage();
            $failures++;
        }
        if ($ticketLinked && !empty($link['created'])) {
            $writes[] = ['method' => 'POST', 'resource' => 'Item_Ticket', 'fields' => ['tickets_id' => $ticketId, 'itemtype' => 'Printer', 'items_id' => $glpiPrinterId], 'verified_by_readback' => true];
        }
        $persistAlertState(
            $db, $localPrinterId, $key, $name, (int) $percentage, $supplyThreshold,
            true, $ticketId, $ticketLinked, $ticketLinked ? 'created_linked' : 'link_failed', $linkMessage, $triggeredAt, null
        );
        $results[] = [
            'consumable' => $name,
            'percentage' => (int) $percentage,
            'threshold' => $supplyThreshold,
            'status' => $ticketLinked ? 'created_linked' : 'created_link_pending',
            'ticket_id' => $ticketId,
            'direction' => $percentageDirection,
            'percentage_label' => $percentageLabel,
            'message' => 'Ticket de solicitud #' . $ticketId . ' creado' . ($ticketLinked ? ' y relacionado con la impresora.' : ', pero no se pudo confirmar la relación con la impresora: ' . $linkMessage),
        ];
    }

    $message = $measurableCount === 0
        ? 'No se recibieron niveles porcentuales de consumibles; no se generaron tickets.'
        : count($results) . ' resultado(s) de alerta procesado(s) a partir de ' . $measurableCount
            . ' consumible(s) medible(s). Vida restante: alerta en ' . $threshold . ' % o menos.'
            . ($receptacleCount > 0 ? ' Receptáculos clase SNMP 4 (RFC 3805): el porcentaje indica espacio libre restante; alerta en ' . $threshold . ' % o menos.' : '')
            . ' Rearme con histéresis.';

    return ['enabled' => true, 'results' => $results, 'failures' => $failures, 'writes' => $writes, 'message' => $message];
}

function app_sync_glpi_printer(array $config, array $snmpResult, ?callable $httpRequest = null, ?PDO $database = null): array
{
    $device = is_array($snmpResult['device'] ?? null) ? $snmpResult['device'] : [];
    $serial = trim((string) ($device['serial'] ?? ''));
    $networkDetailsPresent = is_array($device['network'] ?? null);
    $rawIdentityMac = $networkDetailsPresent
        ? ($device['network']['identity_mac'] ?? null)
        : ($device['zebra']['identity_mac'] ?? null);
    $identityMac = app_normalize_mac_address($rawIdentityMac);
    $identityType = $serial !== '' ? 'serial' : ($identityMac !== null ? 'uuid_mac' : '');
    $identityValue = $identityType === 'serial' ? $serial : ($identityMac ?? '');
    $standardCounter = app_glpi_prepare_page_counter($device);
    $printerLogMetrics = app_glpi_prepare_printer_log_metrics($device, $standardCounter);
    $counter = app_glpi_prepare_current_counter($device, $printerLogMetrics);
    $counterDisplayLabel = (string) ($counter['display_label'] ?? 'Contador actual');
    $counterCheckLabel = 'Contador actual GLPI · ' . $counterDisplayLabel;
    $consumableUpdates = app_glpi_prepare_all_cartridge_info_updates(
        is_array($snmpResult['supplies'] ?? null) ? $snmpResult['supplies'] : [],
        $device
    );
    $checks = [];
    $writes = [];
    $consumableResults = [];
    $catalogResults = [];
    $consumableAlertResults = [];
    $counterResult = $counter;
    $updatedCount = 0;
    $unchangedCount = 0;
    $duplicateRowsRemoved = 0;
    $deletedCartridgeInfoIds = [];
    $failureCount = 0;
    $catalogFailureCount = 0;
    $printerId = null;
    $printerLogResult = [
        'status' => $printerLogMetrics === [] ? 'no_metrics' : 'not_attempted',
        'date' => null,
        'fields' => $printerLogMetrics,
        'writes' => [],
        'message' => $printerLogMetrics === []
            ? 'La impresora no publicó contadores acumulados compatibles con PrinterLog; no se generó un punto vacío.'
            : '',
    ];

    $fail = static function (string $title, string $summary, array $checks = []) use ($serial, $identityType, $identityValue, $identityMac, &$counterResult, &$consumableResults, &$catalogResults, &$consumableAlertResults, &$printerLogResult, &$writes, &$printerId, &$duplicateRowsRemoved): array {
        return [
            'success' => false,
            'title' => $title,
            'summary' => $summary,
            'serial' => $serial !== '' ? $serial : null,
            'identity_type' => $identityType !== '' ? $identityType : null,
            'identity_value' => $identityValue !== '' ? $identityValue : null,
            'identity_mac' => $identityMac,
            'glpi_printer_id' => $printerId,
            'counter' => $counterResult,
            'consumables' => $consumableResults,
            'catalog' => $catalogResults,
            'consumable_alerts' => $consumableAlertResults,
            'printer_log' => $printerLogResult,
            'duplicate_rows_removed' => $duplicateRowsRemoved,
            'writes' => $writes,
            'checks' => $checks,
        ];
    };

    if ($identityType === '') {
        return $fail(
            'Falta una identidad SNMP verificable',
            'No se consultó ni modificó GLPI. La impresora no publicó número de serie y tampoco se obtuvo una MAC válida de IF-MIB/IP-MIB o de la MIB específica del fabricante cuya IP coincida exactamente con la IP configurada. Revisa las interfaces de red publicadas y la vista SNMP de solo lectura.'
        );
    }
    if (($identityType === 'serial' && strlen($identityValue) > 255)
        || ($identityType === 'uuid_mac' && app_normalize_mac_address($identityValue) === null)) {
        return $fail('Identidad SNMP no válida', 'No se consultó ni modificó GLPI porque el identificador SNMP no tiene un formato válido.');
    }
    if ($counter['value'] === null && $consumableUpdates === [] && $printerLogMetrics === []) {
        return $fail('No hay datos SNMP publicables', 'No se modificó GLPI: no se obtuvo un contador actual verificable, contadores históricos ni niveles porcentuales publicables de consumibles compatibles con GLPI.');
    }
    if ($httpRequest === null && !extension_loaded('curl')) {
        return $fail('cURL no está disponible', 'Habilita la extensión cURL en el PHP utilizado por IIS antes de sincronizar con GLPI.');
    }

    // This release intentionally supports only GLPI REST API V1.
    $apiMode = 'legacy_v1';
    [$base, $baseChecks] = app_glpi_validate_base($config);
    $checks = array_merge($checks, $baseChecks);
    if ($base === null) {
        return $fail('URL de API heredada V1 no válida', 'Configura una URL válida para GLPI REST API V1.', $checks);
    }

    $request = $httpRequest ?? static fn (string $url, string $method, array $headers = [], ?string $body = null): array => app_http_request($url, $method, $headers, $body);
    $sessionToken = '';
    $userToken = '';
    $appToken = '';
    $headers = [];
    $glpiDate = null;
    $sessionDateResult = null;

    try {
        try {
            $userToken = app_decrypt_secret((string) ($config['legacy_user_token_enc'] ?? ''));
            $appToken = app_decrypt_secret((string) ($config['legacy_app_token_enc'] ?? ''));
        } catch (Throwable) {
            return $fail('No se pudieron leer las credenciales GLPI', 'No fue posible descifrar las credenciales guardadas. Verifica que storage/.application-key sea el mismo que se utilizó al guardarlas; no se enviaron cambios.', array_merge($checks, [app_diag_check('Credenciales API heredada V1', 'error', 'La clave local no permitió descifrar el User Token o App-Token guardado.') ]));
        }
        if ($userToken === '') {
            return $fail('Falta el User Token de GLPI', 'Configura el User Token de API heredada V1 para utilizar este modo.', array_merge($checks, [app_diag_check('User Token', 'error', 'No se inició sesión y no se enviaron cambios.') ]));
        }

        $initHeaders = ['Accept: application/json', 'Content-Type: application/json', 'Authorization: user_token ' . $userToken];
        if ($appToken !== '') {
            $initHeaders[] = 'App-Token: ' . $appToken;
        }
        $initResponse = $request($base . '/initSession', 'GET', $initHeaders);
        $initJson = $initResponse['json'] ?? null;
        if (is_array($initJson) && !empty($initJson['session_token'])) {
            // Capture immediately so the finally block can clean up an issued token on an error response.
            $sessionToken = (string) $initJson['session_token'];
        }
        if ((int) ($initResponse['status'] ?? 0) < 200 || (int) ($initResponse['status'] ?? 0) >= 300 || $sessionToken === '') {
            $safe = app_glpi_safe_message($initResponse);
            return $fail('No se pudo iniciar sesión en GLPI', $safe, array_merge($checks, [app_diag_check('Autenticación GLPI V1', 'error', $safe)]));
        }
        $headers = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
        if ($appToken !== '') {
            $headers[] = 'App-Token: ' . $appToken;
        }
        $checks[] = app_diag_check('Autenticación GLPI', 'ok', 'Se inició una sesión REST V1.');

        if ($printerLogMetrics !== [] || $counter['value'] !== null) {
            // GLPI's session clock is already initialized in its configured
            // timezone (including the API user's timezone when enabled). Retry
            // short-lived API/session failures, especially in multi-printer runs.
            $sessionDateResult = app_glpi_read_session_date($request, $base, $headers, 3);
            $glpiDate = $sessionDateResult['date'];
            $printerLogResult['date_attempts'] = $sessionDateResult['attempts'];
            $printerLogResult['session_http_status'] = $sessionDateResult['http_status'];
            if ($glpiDate === null) {
                $printerLogResult['status'] = 'glpi_date_unavailable';
                $printerLogResult['message'] = 'No fue posible obtener una fecha GLPI válida después de ' . $sessionDateResult['attempts'] . ' intento(s). HTTP ' . $sessionDateResult['http_status'] . '. ' . $sessionDateResult['message'] . ' No se usó la hora local de IIS para evitar registrar el día equivocado.';
                $failureCount++;
                $checks[] = app_diag_check('Fecha del histórico GLPI', 'error', $printerLogResult['message'] . ' Endpoint consultado: getFullSession.');
            } else {
                $printerLogResult['date_attempts'] = $sessionDateResult['attempts'];
                $checks[] = app_diag_check('Fecha del histórico GLPI', 'ok', 'Fecha de GLPI obtenida: ' . $glpiDate . ' · HTTP ' . $sessionDateResult['http_status'] . ' · intentos: ' . $sessionDateResult['attempts'] . '.');
            }
        }

        // Resolve identity without using model, hostname or IP as an asset key.
        // Serial remains primary. When absent, use a MAC obtained from the
        // interface whose SNMP-published IP exactly matches the registered IP;
        // standard IF-MIB/IP-MIB supports multiple makes, with Zebra MIB as an
        // additional vendor-specific source where available.
        $searchField = $identityType === 'serial' ? 5 : 'uuid';
        $displayFields = $identityType === 'serial' ? [5, 2] : [2];
        if ($identityType === 'uuid_mac') {
            $optionsResponse = $request($base . '/listSearchOptions/Printer?raw=true', 'GET', $headers);
            if ((int) ($optionsResponse['status'] ?? 0) < 200
                || (int) ($optionsResponse['status'] ?? 0) >= 300
                || !is_array($optionsResponse['json'] ?? null)) {
                $safe = app_glpi_safe_message($optionsResponse);
                return $fail(
                    'No se pudo consultar el campo UUID de GLPI',
                    'La API V1 no devolvió las opciones de búsqueda de Printer. No se intentó buscar por otro campo ni se enviaron escrituras. ' . $safe,
                    array_merge($checks, [app_diag_check('Campo UUID de GLPI', 'error', $safe)])
                );
            }
            $uuidFieldId = app_glpi_v1_search_option_id($optionsResponse['json'], 'uuid', 'glpi_printers');
            if ($uuidFieldId === null) {
                return $fail(
                    'GLPI no expone el campo UUID para búsqueda',
                    'La API V1 no publicó una opción de búsqueda nativa para glpi_printers.uuid. No se intentó asociar por modelo, nombre, IP ni otro identificador.',
                    array_merge($checks, [app_diag_check('Campo UUID de GLPI', 'error', 'No se encontró una opción de búsqueda cuyo table=glpi_printers y field=uuid.')])
                );
            }
            $searchField = $uuidFieldId;
            $displayFields = [$uuidFieldId, 2];
        }
        if ($identityType === 'uuid_mac') {
            $criteriaField = $searchField;
            $searchLabel = 'UUID (MAC de red)';
        } else {
            $criteriaField = 5;
            $searchLabel = 'número de serie';
        }
        $query = http_build_query([
            'criteria' => [0 => ['field' => $criteriaField, 'searchtype' => 'equals', 'value' => $identityValue]],
            'range' => '0-99',
            'forcedisplay' => $displayFields,
            'get_hateoas' => 'false',
        ], '', '&', PHP_QUERY_RFC3986);
        $searchResponse = $request($base . '/search/Printer/?' . $query, 'GET', $headers);
        if ((int) ($searchResponse['status'] ?? 0) < 200 || (int) ($searchResponse['status'] ?? 0) >= 300 || !is_array($searchResponse['json'] ?? null)) {
            $safe = app_glpi_safe_message($searchResponse);
            $httpStatus = (int) ($searchResponse['status'] ?? 0);
            if ($httpStatus === 500) {
                $message = 'GLPI devolvió HTTP 500 durante la búsqueda exacta. Esto indica una excepción interna de GLPI, PHP o un fallo de consulta. Revisa el registro de errores de GLPI y la respuesta HTTP recibida. ' . $safe;
                return $fail('Error interno al buscar la impresora en GLPI', $message, array_merge($checks, [app_diag_check('Búsqueda por ' . $searchLabel, 'error', $message)]));
            }
            if ($httpStatus === 403) {
                $message = 'GLPI rechazó la búsqueda por permisos. Asigna el permiso Leer sobre Impresoras al perfil del usuario técnico V1. ' . $safe;
                return $fail('Falta permiso para consultar impresoras en GLPI', $message, array_merge($checks, [app_diag_check('Búsqueda por ' . $searchLabel, 'error', $message)]));
            }
            return $fail('No fue posible buscar la impresora en GLPI', $safe, array_merge($checks, [app_diag_check('Búsqueda por ' . $searchLabel, 'error', $safe)]));
        }
        $searchJson = $searchResponse['json'];
        $rows = is_array($searchJson['data'] ?? null) ? $searchJson['data'] : [];
        if ($rows === [] && array_is_list($searchJson)) {
            $rows = $searchJson;
        }
        $matches = [];
        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowId = filter_var($row['2'] ?? $row['id'] ?? (is_numeric($key) ? $key : null), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($rowId === false || $rowId === null) {
                continue;
            }
            if ($identityType === 'serial') {
                $rowIdentity = trim((string) ($row['5'] ?? $row['serial'] ?? ''));
                $matchesIdentity = $rowIdentity === $identityValue;
            } else {
                $rowIdentity = $row[(string) $searchField] ?? $row['uuid'] ?? null;
                $matchesIdentity = app_normalize_mac_address($rowIdentity) === $identityMac;
            }
            if ($matchesIdentity) {
                $matches[] = ['id' => (int) $rowId, 'identity' => $rowIdentity];
            }
        }
        $totalCount = filter_var($searchJson['totalcount'] ?? null, FILTER_VALIDATE_INT);
        if ($totalCount !== false && $totalCount !== null && $totalCount > count($rows)) {
            return $fail('Búsqueda de GLPI incompleta', 'GLPI devolvió más coincidencias de las que se pudieron revisar. No se envió ningún cambio por seguridad.', array_merge($checks, [app_diag_check('Búsqueda por ' . $searchLabel, 'error', 'Resultados incompletos; se requiere una consulta sin truncamiento.') ]));
        }
        if (count($matches) !== 1) {
            $message = count($matches) === 0
                ? 'No existe una impresora con coincidencia exacta de ' . $searchLabel . ' en GLPI. No se creó ninguna impresora ni se envió ningún cambio.'
                : 'GLPI contiene más de una impresora con el mismo ' . $searchLabel . '. No se modificó ninguna para evitar actualizar un activo ambiguo.';
            return $fail(count($matches) === 0 ? 'No se encontró la impresora en GLPI' : 'Identificador duplicado en GLPI', $message, array_merge($checks, [app_diag_check('Coincidencia exacta de ' . $searchLabel, 'error', $message)]));
        }

        $printerId = $matches[0]['id'];
        $detailResponse = $request($base . '/Printer/' . $printerId, 'GET', $headers);
        if ((int) ($detailResponse['status'] ?? 0) < 200 || (int) ($detailResponse['status'] ?? 0) >= 300) {
            $safe = app_glpi_safe_message($detailResponse);
            return $fail('No se pudo verificar la impresora encontrada', $safe, array_merge($checks, [app_diag_check('Verificación final de identidad', 'error', $safe)]));
        }
        $printerData = app_glpi_sync_item_payload($detailResponse['json'] ?? null);
        if (!is_array($printerData) || !app_glpi_identity_matches($printerData, $identityType, $identityValue)) {
            $fieldLabel = $identityType === 'serial' ? 'serial' : 'uuid';
            return $fail(
                'La identidad no coincide en el registro de GLPI',
                'La búsqueda encontró un candidato, pero la lectura individual del activo no confirmó exactamente ' . $fieldLabel . '. No se envió ningún cambio.',
                array_merge($checks, [app_diag_check('Verificación final de identidad', 'error', 'El campo ' . $fieldLabel . ' del activo consultado no coincide con la identidad SNMP.')])
            );
        }
        $checks[] = app_diag_check(
            $identityType === 'serial' ? 'Coincidencia exacta de serie' : 'Coincidencia exacta MAC ↔ UUID',
            'ok',
            $identityType === 'serial'
                ? 'La serie SNMP coincide exactamente con la impresora GLPI #' . $printerId . '.'
                : 'La MAC SNMP ' . $identityMac . ' coincide exactamente con el campo UUID de la impresora GLPI #' . $printerId . '. El UUID no fue modificado.'
        );

        $identityCycle = ['action' => 'normal'];
        $localPrinterId = (int) (($config['local_printer']['id'] ?? 0));
        $hasCounterWork = $counter['value'] !== null || $printerLogMetrics !== [];
        if ($hasCounterWork && $glpiDate === null) {
            $identityCycle = ['action' => 'date_unavailable'];
        } elseif ($hasCounterWork && $database instanceof PDO && $localPrinterId > 0) {
            try {
                $identityCycle = app_glpi_prepare_printer_identity_cycle($database, $localPrinterId, $identityType, $identityValue,
                    (string) $glpiDate, $printerId, $serial, $identityMac);
            } catch (Throwable $identityException) {
                return $fail('No se pudo validar el cambio de impresora',
                    'Se detuvo la escritura de contadores porque no fue posible confirmar el ciclo de identidad física: ' . $identityException->getMessage(),
                    array_merge($checks, [app_diag_check('Ciclo de identidad de impresora', 'error', $identityException->getMessage())]));
            }
        }
        if (($identityCycle['action'] ?? '') === 'blocked') {
            $reason = (string) ($identityCycle['reason'] ?? 'El ciclo requiere reconciliación.');
            return $fail('Reinicio de impresora pendiente de reconciliación', $reason,
                array_merge($checks, [app_diag_check('Ciclo de identidad de impresora', 'error', $reason)]));
        }
        if (($identityCycle['action'] ?? '') === 'reset' && $database instanceof PDO && $localPrinterId > 0) {
            try {
                $pendingIdentity = is_array($identityCycle['pending_identity'] ?? null) ? $identityCycle['pending_identity'] : [];
                $cycleIdentityType = (string) ($pendingIdentity['type'] ?? $identityType);
                $cycleIdentityValue = (string) ($pendingIdentity['value'] ?? $identityValue);
                $reconciled = app_glpi_reconcile_printer_identity_reset(
                    $database, $request, $base, $headers, $localPrinterId, $printerId, $cycleIdentityType, $cycleIdentityValue,
                    (string) $glpiDate, $serial, $identityMac, $counter['value'] !== null ? (int) $counter['value'] : null,
                    $printerLogMetrics, is_array($device['page_counter_mapping_metadata'] ?? null) ? $device['page_counter_mapping_metadata'] : [], $printerData,
                    $identityType, $identityValue
                );
                if (empty($reconciled['success'])) {
                    $reason = (string) ($reconciled['message'] ?? 'No se pudo reconciliar el reinicio.');
                    return $fail('Reinicio de impresora pendiente de reconciliación', $reason,
                        array_merge($checks, [app_diag_check('Ciclo de identidad de impresora', 'error', $reason)]));
                }
                $identityCycle['committed'] = true;
                if (is_array($reconciled['printer_data'] ?? null)) $printerData = $reconciled['printer_data'];
                foreach (($reconciled['writes'] ?? []) as $resetWrite) $writes[] = $resetWrite;
                $printerLogResult = is_array($reconciled['printer_log_result'] ?? null) ? $reconciled['printer_log_result'] : $printerLogResult;
                $identityCycle['reset_log_handled'] = true;
                $checks[] = app_diag_check('Ciclo de contadores de la nueva impresora', 'ok', (string) ($reconciled['message'] ?? 'El reinicio quedó verificado.'));
            } catch (Throwable $identityException) {
                return $fail('No se pudo completar el reinicio de la nueva impresora',
                    'El estado se conservó para reintentar sin perder el primer punto diario: ' . $identityException->getMessage(),
                    array_merge($checks, [app_diag_check('Ciclo de identidad de impresora', 'error', $identityException->getMessage())]));
            }
            $identityCycle['action'] = 'normal';
        }
        $deferReplacementCounters = ($identityCycle['action'] ?? 'normal') === 'defer';
        $dateUnavailable = ($identityCycle['action'] ?? 'normal') === 'date_unavailable';
        $allowCounterReset = false;
        if ($deferReplacementCounters) {
            $effectiveDate = (string) ($identityCycle['effective_date'] ?? '');
            $checks[] = app_diag_check(
                'Cambio de impresora',
                'warning',
                'Se detectó una nueva identidad física. El día ' . (string) ($identityCycle['detected_date'] ?? $glpiDate)
                    . ' se conserva el histórico final del equipo anterior; los contadores de la nueva impresora se aplicarán desde '
                    . ($effectiveDate !== '' ? $effectiveDate : 'la siguiente fecha válida de GLPI') . '.'
            );
        } elseif ($dateUnavailable) {
            // Preserve the original getFullSession diagnostic; do not derive
            // an effective date or replace it with an InvalidArgumentException.
            $checks[] = app_diag_check('Cambio de impresora', 'warning',
                'No se pudo preparar un ciclo de reemplazo porque GLPI no proporcionó una fecha válida. No se escribirán contadores hasta obtenerla.');
        } elseif ($allowCounterReset) {
            $checks[] = app_diag_check(
                'Cambio de impresora',
                'ok',
                'Se confirmó el nuevo ciclo de contadores para la identidad física actual. Se permite registrar los valores acumulados del nuevo equipo, aunque sean menores que los históricos del equipo sustituido.'
            );
        }

        if ($deferReplacementCounters) {
            $counterResult['status'] = 'replacement_deferred';
            $counterResult['glpi_current'] = filter_var($printerData['last_pages_counter'] ?? null, FILTER_VALIDATE_INT);
            $counterResult['reason'] = 'Se detectó un cambio de impresora. Se conserva el contador de GLPI del equipo anterior hasta el siguiente día calendario.';
            // Deferring the replacement is the intended successful outcome for
            // this detection day, not a failed synchronization.
            $unchangedCount++;
            $checks[] = app_diag_check($counterCheckLabel, 'warning', $counterResult['reason']);
        } elseif ($counter['value'] !== null && $glpiDate === null) {
            $counterResult['status'] = 'date_unavailable';
            $counterResult['reason'] = 'No se actualizó last_pages_counter porque GLPI no proporcionó una fecha autoritativa de sesión.';
            $checks[] = app_diag_check($counterCheckLabel, 'warning', $counterResult['reason']);
        } elseif ($counter['value'] !== null) {
            $currentCounter = filter_var($printerData['last_pages_counter'] ?? null, FILTER_VALIDATE_INT);
            if ($currentCounter === false || $currentCounter === null || $currentCounter < 0) {
                $counterResult['status'] = 'glpi_unavailable';
                $counterResult['reason'] = 'GLPI no devolvió last_pages_counter; se conservó el dato existente sin intentar actualizarlo.';
                $failureCount++;
                $checks[] = app_diag_check($counterCheckLabel, 'warning', $counterResult['reason']);
            } elseif ($counter['value'] < $currentCounter && !$allowCounterReset) {
                $counterResult['status'] = 'lower_than_glpi';
                $counterResult['glpi_current'] = (int) $currentCounter;
                $counterResult['reason'] = 'El contador SNMP es menor que el de GLPI; se conservó el valor de GLPI para evitar regresiones.';
                $unchangedCount++;
                $checks[] = app_diag_check($counterCheckLabel, 'warning', $counterResult['reason']);
            } elseif ($counter['value'] === $currentCounter) {
                $counterResult['status'] = 'unchanged';
                $counterResult['glpi_current'] = (int) $currentCounter;
                $counterResult['reason'] = 'El contador SNMP coincide con el valor actual de GLPI; no fue necesario actualizarlo.';
                $unchangedCount++;
                $checks[] = app_diag_check($counterCheckLabel, 'ok', $counterResult['reason']);
            } else {
                $payload = json_encode(['input' => ['last_pages_counter' => $counter['value']]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $writeResponse = $request($base . '/Printer/' . $printerId, 'PUT', $headers, $payload);
                if (app_glpi_sync_response_ok($writeResponse)) {
                    $counterVerifyResponse = app_glpi_catalog_read_request(
                        $request,
                        $base . '/Printer/' . $printerId,
                        $headers
                    );
                    $counterVerifyData = app_glpi_sync_item_payload($counterVerifyResponse['json'] ?? null);
                    $counterVerifyIdentityMatches = is_array($counterVerifyData)
                        && app_glpi_identity_matches($counterVerifyData, $identityType, $identityValue);
                    $counterVerifyValue = filter_var($counterVerifyData['last_pages_counter'] ?? null, FILTER_VALIDATE_INT);
                    if ((int) ($counterVerifyResponse['status'] ?? 0) >= 200
                        && (int) ($counterVerifyResponse['status'] ?? 0) < 300
                        && is_array($counterVerifyData)
                        && $counterVerifyIdentityMatches
                        && $counterVerifyValue !== false
                        && $counterVerifyValue !== null
                        && (int) $counterVerifyValue === $counter['value']) {
                        $counterResult['status'] = 'updated_verified';
                        $counterResult['glpi_previous'] = (int) $currentCounter;
                        $counterResult['sent_value'] = $counter['value'];
                        $counterResult['verified_value'] = (int) $counterVerifyValue;
                        $updatedCount++;
                        $writes[] = [
                            'method' => 'PUT',
                            'resource' => 'Printer/' . $printerId,
                            'fields' => ['last_pages_counter' => $counter['value']],
                            'verified_by_readback' => true,
                        ];
                        $checks[] = app_diag_check(
                            $counterCheckLabel,
                            'ok',
                            'GLPI guardó y verificó mediante GET last_pages_counter de ' . $currentCounter . ' a ' . $counter['value'] . '. Fuente SNMP: '
                                . (string) ($counter['metric'] ?? 'total_pages') . ' (' . (string) ($counter['unit_label'] ?? 'unidad no indicada') . ').'
                                . ($allowCounterReset ? ' La disminución se autorizó por el cambio de número de serie/identidad física.' : '')
                                . ' init_pages_counter no fue enviado ni modificado.'
                        );
                    } else {
                        $counterResult['status'] = 'verification_failed';
                        $counterResult['sent_value'] = $counter['value'];
                        $counterResult['reason'] = is_array($counterVerifyData) && !$counterVerifyIdentityMatches
                            ? 'La lectura posterior devolvió una identidad distinta; se detuvo la sincronización para no seguir escribiendo sobre un activo cuya identidad cambió.'
                            : ((int) ($counterVerifyResponse['status'] ?? 0) < 200 || (int) ($counterVerifyResponse['status'] ?? 0) >= 300
                                ? 'GLPI aceptó el PUT, pero falló la lectura posterior: ' . app_glpi_safe_message($counterVerifyResponse)
                                : 'GLPI aceptó el PUT, pero el GET posterior no confirmó last_pages_counter=' . $counter['value'] . '. Valor leído: ' . ($counterVerifyValue === false || $counterVerifyValue === null ? 'no disponible' : (string) $counterVerifyValue) . '.');
                        $failureCount++;
                        $writes[] = [
                            'method' => 'PUT',
                            'resource' => 'Printer/' . $printerId,
                            'fields' => ['last_pages_counter' => $counter['value']],
                            'verified_by_readback' => false,
                            'verification_message' => $counterResult['reason'],
                        ];
                        $checks[] = app_diag_check($counterCheckLabel, 'error', $counterResult['reason']);
                        return $fail('No se pudo verificar el contador actual', $counterResult['reason'], $checks);
                    }
                } else {
                    $counterResult['status'] = 'write_failed';
                    $counterResult['reason'] = app_glpi_safe_message($writeResponse);
                    $failureCount++;
                    $checks[] = app_diag_check($counterCheckLabel, 'error', $counterResult['reason']);
                }
            }
        } else {
            $counterResult['status'] = $counter['status'];
            $checks[] = app_diag_check($counterCheckLabel, 'warning', $counter['reason'] . ' Se conservó el último valor de GLPI.');
        }

        if ($deferReplacementCounters) {
            $printerLogResult = [
                'status' => 'replacement_deferred',
                'date' => $glpiDate,
                'glpi_printer_id' => $printerId,
                'fields' => $printerLogMetrics,
                'writes' => [],
                'reset_fields' => [],
                'message' => 'Se conserva íntegro el PrinterLog del día de detección para cerrar el ciclo con los contadores de la impresora anterior. Los contadores nuevos comenzarán en la siguiente fecha GLPI.',
            ];
            $checks[] = app_diag_check('Histórico de contadores GLPI', 'warning', $printerLogResult['message']);
        } elseif (!empty($identityCycle['reset_log_handled'])) {
            $resetLogStatus = (string) ($printerLogResult['status'] ?? 'unknown');
            if (in_array($resetLogStatus, ['created_verified', 'updated_verified'], true)
                || str_starts_with($resetLogStatus, 'created_verified_with_reset_fields')
                || str_starts_with($resetLogStatus, 'updated_verified_with_reset_fields')) {
                $updatedCount++;
                $checks[] = app_diag_check('Histórico de contadores GLPI', 'ok',
                    'PrinterLog del primer muestreo elegible verificado para ' . (string) ($printerLogResult['date'] ?? $glpiDate) . '.');
            } else {
                $checks[] = app_diag_check('Histórico de contadores GLPI', 'warning', (string) ($printerLogResult['message'] ?? 'PrinterLog ya verificado.'));
            }
        } elseif ($printerLogMetrics !== [] && $glpiDate !== null) {
            $knownCurrentCounter = filter_var($printerData['last_pages_counter'] ?? null, FILTER_VALIDATE_INT);
            $knownCurrentCounter = $knownCurrentCounter !== false && $knownCurrentCounter !== null && $knownCurrentCounter >= 0
                ? (int) $knownCurrentCounter
                : null;
            $printerLogResult = app_glpi_sync_printer_log(
                $request,
                $base,
                $printerId,
                $headers,
                $glpiDate,
                $printerLogMetrics,
                $knownCurrentCounter,
                is_array($device['page_counter_mapping_metadata'] ?? null)
                    ? $device['page_counter_mapping_metadata']
                    : [],
                $allowCounterReset
            );
            // Preserve the session-date diagnostics across the PrinterLog
            // upsert result assignment. Without this merge, successful V1 and
            // The earlier compatibility adapter silently discarded the attempt count and session HTTP
            // status captured immediately before the upsert.
            if (is_array($sessionDateResult)) {
                $printerLogResult['date_attempts'] = (int) ($sessionDateResult['attempts'] ?? 0);
                $printerLogResult['session_http_status'] = (int) ($sessionDateResult['http_status'] ?? 0);
                $printerLogResult['session_endpoint'] = 'getFullSession';
            }
            foreach ($printerLogResult['writes'] ?? [] as $logWrite) {
                $writes[] = $logWrite;
            }

            $logStatus = (string) ($printerLogResult['status'] ?? 'unknown');
            $logMessage = (string) ($printerLogResult['message'] ?? '');
            foreach (($printerLogResult['semantic_corrections'] ?? []) as $semanticCorrection) {
                if (!is_array($semanticCorrection)) {
                    continue;
                }
                $logMessage .= ' ' . (string) ($semanticCorrection['message'] ?? 'Se aplicó una corrección semántica verificada a un contador Canon.');
            }
            if (in_array($logStatus, ['created_verified', 'updated_verified'], true)) {
                $updatedCount++;
                $checks[] = app_diag_check(
                    'Histórico de contadores GLPI',
                    'ok',
                    'PrinterLog #' . (int) ($printerLogResult['log_id'] ?? 0) . ' · ' . $glpiDate
                        . ' · ' . count($printerLogResult['verified_fields'] ?? []) . ' campo(s) verificado(s) mediante GET: '
                        . implode(', ', $printerLogResult['verified_fields'] ?? []) . '. ' . $logMessage
                );
            } elseif (str_starts_with($logStatus, 'created_verified_with_reset_fields') || str_starts_with($logStatus, 'updated_verified_with_reset_fields')) {
                $updatedCount++;
                $checks[] = app_diag_check('Histórico de contadores GLPI', 'warning', $logMessage);
            } elseif ($logStatus === 'counter_reset_detected') {
                $unchangedCount++;
                $checks[] = app_diag_check('Histórico de contadores GLPI', 'warning', $logMessage);
            } elseif ($logStatus === 'replacement_deferred') {
                $checks[] = app_diag_check('Histórico de contadores GLPI', 'warning', $logMessage);
            } elseif ($logStatus === 'no_metrics') {
                $checks[] = app_diag_check('Histórico de contadores GLPI', 'warning', $logMessage);
            } else {
                $failureCount++;
                $checks[] = app_diag_check('Histórico de contadores GLPI', 'error', $logMessage !== '' ? $logMessage : 'No se pudo crear, actualizar y verificar el registro histórico de GLPI.');
            }
        }

        if ($printerLogMetrics === []) {
            $checks[] = app_diag_check('Histórico de contadores GLPI', 'warning', $printerLogResult['message']);
        }

        if ($allowCounterReset && $database instanceof PDO && $localPrinterId > 0) {
            $counterVerified = in_array((string) ($counterResult['status'] ?? ''), ['updated_verified', 'unchanged'], true);
            $logVerified = in_array((string) ($printerLogResult['status'] ?? ''), ['created_verified', 'updated_verified'], true);
            if ($counterVerified && $logVerified) {
                try {
                    app_glpi_commit_printer_identity_cycle($database, $localPrinterId, $identityType, $identityValue);
                    $identityCycle['committed'] = true;
                    $checks[] = app_diag_check('Ciclo de contadores de la nueva impresora', 'ok', 'El contador actual y el PrinterLog nuevo se verificaron mediante GET. El nuevo número de serie quedó como identidad activa y las protecciones normales vuelven a aplicarse.');
                } catch (Throwable $identityCommitException) {
                    $failureCount++;
                    $checks[] = app_diag_check('Ciclo de contadores de la nueva impresora', 'error', $identityCommitException->getMessage());
                }
            } else {
                $checks[] = app_diag_check('Ciclo de contadores de la nueva impresora', 'warning', 'El cambio sigue pendiente porque no se verificaron tanto el contador actual como el PrinterLog. Se reintentará el reinicio controlado en la siguiente sincronización.');
            }
        }

        if ($deferReplacementCounters && $failureCount === 0 && ($updatedCount + $unchangedCount) === 0) $unchangedCount++;

        if ($consumableUpdates !== []) {
            $childResponse = $request($base . '/Printer/' . $printerId . '/Printer_CartridgeInfo/?range=0-99', 'GET', $headers);
            if ((int) ($childResponse['status'] ?? 0) < 200 || (int) ($childResponse['status'] ?? 0) >= 300 || !is_array($childResponse['json'] ?? null)) {
                $safe = app_glpi_safe_message($childResponse);
                $failureCount++;
                $checks[] = app_diag_check('Lectura de consumibles GLPI', 'error', $safe . ' No se reemplazaron ni eliminaron los registros de consumibles existentes.');
                foreach ($consumableUpdates as $consumable) {
                    $consumableResults[] = $consumable + ['status' => 'read_failed', 'reason' => $safe];
                }
            } else {
                $existingRows = app_glpi_sync_child_rows($childResponse['json']);
                $childTotalCount = filter_var($childResponse['json']['totalcount'] ?? null, FILTER_VALIDATE_INT);
                if ($childTotalCount !== false && $childTotalCount !== null && $childTotalCount > count($existingRows)) {
                    $failureCount++;
                    $safe = 'GLPI devolvió una lista incompleta de consumibles; no se modificaron ni agregaron propiedades para evitar duplicados.';
                    $checks[] = app_diag_check('Lectura de consumibles GLPI', 'error', $safe);
                    foreach ($consumableUpdates as $consumable) {
                        $consumableResults[] = $consumable + ['status' => 'read_incomplete', 'reason' => $safe];
                    }
                } else {
                    $byProperty = [];
                    foreach ($existingRows as $row) {
                        $propertyKey = app_glpi_sync_property_key((string) ($row['property'] ?? ''));
                        if ($propertyKey !== '' && isset($row['id'])) {
                            $byProperty[$propertyKey][] = $row;
                        }
                    }
                    foreach ($consumableUpdates as $consumable) {
                        $property = (string) $consumable['property'];
                        $propertyKey = app_glpi_sync_property_key($property);
                        $desired = (string) ($consumable['value'] ?? $consumable['percentage'] ?? '');
                        $existing = $byProperty[$propertyKey] ?? [];
                        if ($existing !== []) {
                            // GLPI's native CartridgeInfo table identifies a reading by
                            // property text, not by Printer-MIB index. Keep one canonical
                            // row per active property and remove only duplicate rows for
                            // that same property after the canonical row is current.
                            usort($existing, static function (array $a, array $b): int {
                                $aId = filter_var($a['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                $bId = filter_var($b['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                if ($aId === false || $aId === null) {
                                    return 1;
                                }
                                if ($bId === false || $bId === null) {
                                    return -1;
                                }
                                return $aId <=> $bId;
                            });

                            $validRows = [];
                            $invalidRowId = false;
                            foreach ($existing as $row) {
                                $rowId = filter_var($row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                if ($rowId === false || $rowId === null) {
                                    $invalidRowId = true;
                                    break;
                                }
                                $validRows[] = ['id' => (int) $rowId, 'value' => trim((string) ($row['value'] ?? ''))];
                            }

                            $allRowsOk = !$invalidRowId && $validRows !== [];
                            $changedAny = false;
                            $removedForProperty = 0;
                            $canonicalId = $validRows[0]['id'] ?? 0;
                            if ($allRowsOk && $validRows[0]['value'] !== $desired) {
                                $updateBody = json_encode(['input' => ['value' => $desired]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                                $updateResponse = $request($base . '/Printer_CartridgeInfo/' . $canonicalId, 'PUT', $headers, $updateBody);
                                if (app_glpi_sync_response_ok($updateResponse)) {
                                    $changedAny = true;
                                    $writes[] = ['method' => 'PUT', 'resource' => 'Printer_CartridgeInfo/' . $canonicalId, 'fields' => ['property' => $property, 'value' => $desired]];
                                } else {
                                    $allRowsOk = false;
                                }
                            }

                            // Never delete duplicates if the canonical row could not be
                            // validated or updated. A failed DELETE is reported and left
                            // for a later retry; unrelated/stale properties are untouched.
                            if ($allRowsOk && count($validRows) > 1) {
                                foreach (array_slice($validRows, 1) as $duplicate) {
                                    $duplicateId = $duplicate['id'];
                                    $deleteResponse = $request($base . '/Printer_CartridgeInfo/' . $duplicateId, 'DELETE', $headers);
                                    if (app_glpi_sync_response_ok($deleteResponse)) {
                                        $removedForProperty++;
                                        $duplicateRowsRemoved++;
                                        $deletedCartridgeInfoIds[(int) $duplicateId] = true;
                                        $writes[] = [
                                            'method' => 'DELETE',
                                            'resource' => 'Printer_CartridgeInfo/' . $duplicateId,
                                            'fields' => ['duplicate_property' => $property, 'kept_id' => $canonicalId],
                                        ];
                                    } else {
                                        $allRowsOk = false;
                                    }
                                }
                            }

                            if ($allRowsOk) {
                                $status = $removedForProperty > 0 ? 'deduplicated' : ($changedAny ? 'updated' : 'unchanged');
                                ($changedAny || $removedForProperty > 0) ? $updatedCount++ : $unchangedCount++;
                                $consumableResults[] = $consumable + [
                                    'status' => $status,
                                    'sent_value' => $desired,
                                    'removed_duplicates' => $removedForProperty,
                                    'kept_glpi_row_id' => $canonicalId,
                                ];
                            } else {
                                $failureCount++;
                                $consumableResults[] = $consumable + [
                                    'status' => 'write_failed',
                                    'reason' => 'GLPI rechazó la actualización o eliminación controlada de filas duplicadas de esta propiedad. La fila canónica se conserva.',
                                    'removed_duplicates' => $removedForProperty,
                                    'kept_glpi_row_id' => $canonicalId > 0 ? $canonicalId : null,
                                ];
                            }
                        } else {
                            $createBody = json_encode(['input' => [
                                'printers_id' => $printerId,
                                'property' => $property,
                                'value' => $desired,
                            ]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                            $createResponse = $request($base . '/Printer_CartridgeInfo/', 'POST', $headers, $createBody);
                            if (app_glpi_sync_response_ok($createResponse)) {
                                $updatedCount++;
                                $consumableResults[] = $consumable + ['status' => 'created', 'sent_value' => $desired];
                                $writes[] = ['method' => 'POST', 'resource' => 'Printer_CartridgeInfo', 'fields' => ['printers_id' => $printerId, 'property' => $property, 'value' => $desired]];
                            } else {
                                $failureCount++;
                                $consumableResults[] = $consumable + ['status' => 'write_failed', 'reason' => app_glpi_safe_message($createResponse)];
                            }
                        }
                    }
                    // Read the collection once more after writes. Some GLPI API deployments
                    // return a stale/partial child collection immediately after POST/PUT;
                    // this verification pass also repairs historical duplicates from earlier
                    // releases. Only properties present in the current trusted SNMP snapshot
                    // are eligible for deletion, and one canonical row is always retained.
                    $activePropertyValues = [];
                    $activePropertyExpectedLabels = [];
                    foreach ($consumableUpdates as $activeConsumable) {
                        $activeKey = app_glpi_sync_property_key((string) $activeConsumable['property']);
                        $activeValue = (string) ($activeConsumable['value'] ?? $activeConsumable['percentage'] ?? '');
                        $activePropertyValues[$activeKey] = $activeValue;
                        $activePercent = filter_var($activeConsumable['percentage'] ?? null, FILTER_VALIDATE_INT);
                        $activePropertyExpectedLabels[$activeKey] = $activePercent !== false && $activePercent !== null && $activePercent >= 0 && $activePercent <= 100
                            ? $activePercent . '%'
                            : $activeValue;
                    }
                    $verifyResponse = app_glpi_catalog_read_request($request, $base . '/Printer/' . $printerId . '/Printer_CartridgeInfo/?range=0-99', $headers);
                    $verifyStatus = (int) ($verifyResponse['status'] ?? 0);
                    if ($verifyStatus < 200 || $verifyStatus >= 300 || !is_array($verifyResponse['json'] ?? null)) {
                        $verificationMessage = 'No se pudo verificar la lista final de consumibles en GLPI: ' . app_glpi_safe_message($verifyResponse) . '. Los cambios enviados no se consideran confirmados; vuelve a ejecutar la sincronización para verificar el estado persistido.';
                        $failureCount += count($consumableUpdates);
                        foreach ($consumableResults as &$failedConsumable) {
                            $failedConsumable['status'] = 'verification_failed';
                            $failedConsumable['reason'] = $verificationMessage;
                            unset($failedConsumable['verified_value'], $failedConsumable['verified_glpi_row_id']);
                        }
                        unset($failedConsumable);
                        foreach ($writes as &$unverifiedWrite) {
                            if (str_starts_with((string) ($unverifiedWrite['resource'] ?? ''), 'Printer_CartridgeInfo')) {
                                $unverifiedWrite['verified_by_readback'] = false;
                                $unverifiedWrite['verification_message'] = $verificationMessage;
                            }
                        }
                        unset($unverifiedWrite);
                        $checks[] = app_diag_check('Verificación de consumibles GLPI', 'error', $verificationMessage);
                    } else {
                        $verifiedRows = app_glpi_sync_child_rows($verifyResponse['json']);
                        $verifiedTotal = filter_var($verifyResponse['json']['totalcount'] ?? null, FILTER_VALIDATE_INT);
                        if ($verifiedTotal !== false && $verifiedTotal !== null && $verifiedTotal > count($verifiedRows)) {
                            $verificationMessage = 'GLPI devolvió una lista final incompleta (' . count($verifiedRows) . ' de ' . $verifiedTotal . ' registros). Los valores de consumibles no se consideran verificados y no se eliminarán filas con esta lectura.';
                            $failureCount += count($consumableUpdates);
                            foreach ($consumableResults as &$failedConsumable) {
                                $failedConsumable['status'] = 'verification_failed';
                                $failedConsumable['reason'] = $verificationMessage;
                            }
                            unset($failedConsumable);
                            foreach ($writes as &$unverifiedWrite) {
                                if (str_starts_with((string) ($unverifiedWrite['resource'] ?? ''), 'Printer_CartridgeInfo')) {
                                    $unverifiedWrite['verified_by_readback'] = false;
                                    $unverifiedWrite['verification_message'] = $verificationMessage;
                                }
                            }
                            unset($unverifiedWrite);
                            $checks[] = app_diag_check('Verificación de consumibles GLPI', 'error', $verificationMessage);
                        } else {
                            $verifiedByProperty = [];
                            foreach ($verifiedRows as $row) {
                                $key = app_glpi_sync_property_key((string) ($row['property'] ?? ''));
                                if ($key === '' || !array_key_exists($key, $activePropertyValues)) {
                                    continue;
                                }
                                $rowPrinterId = filter_var($row['printers_id'] ?? null, FILTER_VALIDATE_INT);
                                if ($rowPrinterId !== false && $rowPrinterId !== null && (int) $rowPrinterId > 0 && (int) $rowPrinterId !== (int) $printerId) {
                                    continue;
                                }
                                $verifiedByProperty[$key][] = $row;
                            }

                            $verifiedDuplicatesRemoved = 0;
                            $verifiedDuplicateFailures = 0;
                            foreach ($verifiedByProperty as $propertyKey => $rows) {
                                // Ignore rows that this same synchronization already
                                // deleted; a briefly stale API collection must not turn
                                // a successful DELETE into a false 404/failure on retry.
                                $rows = array_values(array_filter($rows, static function (array $row) use ($deletedCartridgeInfoIds): bool {
                                    $rowId = filter_var($row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                    return $rowId === false || $rowId === null || !isset($deletedCartridgeInfoIds[(int) $rowId]);
                                }));
                                if (count($rows) < 2) {
                                    continue;
                                }
                                $desiredValue = $activePropertyValues[$propertyKey];
                                usort($rows, static function (array $a, array $b) use ($desiredValue): int {
                                    $aCurrent = trim((string) ($a['value'] ?? '')) === $desiredValue;
                                    $bCurrent = trim((string) ($b['value'] ?? '')) === $desiredValue;
                                    if ($aCurrent !== $bCurrent) {
                                        return $aCurrent ? -1 : 1;
                                    }
                                    $aId = filter_var($a['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                    $bId = filter_var($b['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                    if ($aId === false || $aId === null) {
                                        return 1;
                                    }
                                    if ($bId === false || $bId === null) {
                                        return -1;
                                    }
                                    return $aId <=> $bId;
                                });

                                $canonicalId = filter_var($rows[0]['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                if ($canonicalId === false || $canonicalId === null) {
                                    $failureCount++;
                                    $verifiedDuplicateFailures++;
                                    continue;
                                }
                                $canonicalId = (int) $canonicalId;
                                $canonicalValue = trim((string) ($rows[0]['value'] ?? ''));
                                if ($canonicalValue !== $desiredValue) {
                                    $canonicalBody = json_encode(['input' => ['value' => $desiredValue]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                                    $canonicalResponse = $request($base . '/Printer_CartridgeInfo/' . $canonicalId, 'PUT', $headers, $canonicalBody);
                                    if (!app_glpi_sync_response_ok($canonicalResponse)) {
                                        $failureCount++;
                                        $verifiedDuplicateFailures++;
                                        // Do not delete any sibling unless the row we keep has
                                        // first been brought to the current SNMP value.
                                        continue;
                                    }
                                    $writes[] = ['method' => 'PUT', 'resource' => 'Printer_CartridgeInfo/' . $canonicalId, 'fields' => ['property' => (string) ($rows[0]['property'] ?? ''), 'value' => $desiredValue, 'reason' => 'duplicate_cleanup_canonical']];
                                }

                                $propertyDeletes = 0;
                                foreach (array_slice($rows, 1) as $duplicateRow) {
                                    $duplicateId = filter_var($duplicateRow['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                    if ($duplicateId === false || $duplicateId === null || (int) $duplicateId === $canonicalId) {
                                        $failureCount++;
                                        $verifiedDuplicateFailures++;
                                        continue;
                                    }
                                    $deleteResponse = $request($base . '/Printer_CartridgeInfo/' . (int) $duplicateId, 'DELETE', $headers);
                                    if (app_glpi_sync_response_ok($deleteResponse)) {
                                        $propertyDeletes++;
                                        $verifiedDuplicatesRemoved++;
                                        $deletedCartridgeInfoIds[(int) $duplicateId] = true;
                                        $writes[] = [
                                            'method' => 'DELETE',
                                            'resource' => 'Printer_CartridgeInfo/' . (int) $duplicateId,
                                            'fields' => ['kept_id' => $canonicalId, 'reason' => 'duplicate_property_cleanup'],
                                        ];
                                    } else {
                                        $failureCount++;
                                        $verifiedDuplicateFailures++;
                                    }
                                }
                                if ($propertyDeletes > 0) {
                                    $updatedCount++;
                                    foreach ($consumableResults as &$consumableResult) {
                                        if (app_glpi_sync_property_key((string) ($consumableResult['property'] ?? '')) === $propertyKey) {
                                            $consumableResult['status'] = 'deduplicated';
                                            $consumableResult['removed_duplicates'] = (int) ($consumableResult['removed_duplicates'] ?? 0) + $propertyDeletes;
                                            $consumableResult['kept_glpi_row_id'] = $canonicalId;
                                            break;
                                        }
                                    }
                                    unset($consumableResult);
                                }
                            }
                            $duplicateRowsRemoved += $verifiedDuplicatesRemoved;

                            // De-duplication can issue additional DELETE/PUT operations after
                            // the preceding collection read. Perform one more GET so the
                            // final values and duplicate count are verified after all writes.
                            $finalVerifyResponse = app_glpi_catalog_read_request(
                                $request,
                                $base . '/Printer/' . $printerId . '/Printer_CartridgeInfo/?range=0-99',
                                $headers
                            );
                            $finalVerifyStatus = (int) ($finalVerifyResponse['status'] ?? 0);
                            $finalVerifyRows = is_array($finalVerifyResponse['json'] ?? null)
                                ? app_glpi_sync_child_rows($finalVerifyResponse['json'])
                                : [];
                            $finalVerifyTotal = is_array($finalVerifyResponse['json'] ?? null)
                                ? filter_var($finalVerifyResponse['json']['totalcount'] ?? null, FILTER_VALIDATE_INT)
                                : null;
                            if ($finalVerifyStatus < 200 || $finalVerifyStatus >= 300 || !is_array($finalVerifyResponse['json'] ?? null)
                                || ($finalVerifyTotal !== false && $finalVerifyTotal !== null && $finalVerifyTotal > count($finalVerifyRows))) {
                                $verificationMessage = 'No fue posible verificar el estado final de los consumibles después de los cambios: '
                                    . (($finalVerifyStatus < 200 || $finalVerifyStatus >= 300)
                                        ? app_glpi_safe_message($finalVerifyResponse)
                                        : 'GLPI devolvió una colección incompleta (' . count($finalVerifyRows) . ' de ' . (string) $finalVerifyTotal . ' registros.')
                                    . ' Los cambios enviados no se consideran confirmados.';
                                $failureCount += count($activePropertyValues);
                                foreach ($consumableResults as &$failedConsumable) {
                                    $failedConsumable['status'] = 'verification_failed';
                                    $failedConsumable['reason'] = $verificationMessage;
                                    unset($failedConsumable['verified_value'], $failedConsumable['verified_glpi_row_id']);
                                }
                                unset($failedConsumable);
                                foreach ($writes as &$unverifiedWrite) {
                                    if (str_starts_with((string) ($unverifiedWrite['resource'] ?? ''), 'Printer_CartridgeInfo')) {
                                        $unverifiedWrite['verified_by_readback'] = false;
                                        $unverifiedWrite['verification_message'] = $verificationMessage;
                                    }
                                }
                                unset($unverifiedWrite);
                                $checks[] = app_diag_check('Verificación de consumibles GLPI', 'error', $verificationMessage);
                            } else {
                                $finalRowsByProperty = [];
                                foreach ($finalVerifyRows as $row) {
                                    $key = app_glpi_sync_property_key((string) ($row['property'] ?? ''));
                                    if ($key === '' || !array_key_exists($key, $activePropertyValues)) {
                                        continue;
                                    }
                                    $rowPrinterId = filter_var($row['printers_id'] ?? null, FILTER_VALIDATE_INT);
                                    if ($rowPrinterId !== false && $rowPrinterId !== null && (int) $rowPrinterId > 0 && (int) $rowPrinterId !== (int) $printerId) {
                                        continue;
                                    }
                                    $finalRowsByProperty[$key][] = $row;
                                }

                                $verifiedConsumableCount = 0;
                                foreach ($activePropertyValues as $propertyKey => $desiredValue) {
                                    $propertyRows = array_values($finalRowsByProperty[$propertyKey] ?? []);
                                    $matchedResultIndex = null;
                                    foreach ($consumableResults as $resultIndex => $consumableResult) {
                                        if (app_glpi_sync_property_key((string) ($consumableResult['property'] ?? '')) === $propertyKey) {
                                            $matchedResultIndex = $resultIndex;
                                            break;
                                        }
                                    }
                                    if (count($propertyRows) !== 1 || trim((string) ($propertyRows[0]['value'] ?? '')) !== $desiredValue) {
                                        $failureCount++;
                                        $actualValues = array_map(static fn (array $row): string => trim((string) ($row['value'] ?? 'no disponible')), $propertyRows);
                                        $verificationReason = count($propertyRows) === 0
                                            ? 'GLPI no devolvió una fila para la propiedad SNMP ' . $propertyKey . '.'
                                            : (count($propertyRows) > 1
                                                ? 'GLPI todavía devuelve ' . count($propertyRows) . ' filas para la propiedad ' . $propertyKey . '; se esperaba exactamente una.'
                                                : 'GLPI devolvió ' . ($actualValues[0] ?? 'un valor no disponible') . ' para ' . $propertyKey . '; SNMP reportó ' . ($activePropertyExpectedLabels[$propertyKey] ?? $desiredValue) . '.');
                                        if ($matchedResultIndex !== null) {
                                            $consumableResults[$matchedResultIndex]['status'] = 'verification_failed';
                                            $consumableResults[$matchedResultIndex]['reason'] = $verificationReason;
                                            unset($consumableResults[$matchedResultIndex]['verified_value'], $consumableResults[$matchedResultIndex]['verified_glpi_row_id']);
                                        }
                                        foreach ($writes as &$unverifiedWrite) {
                                            $writeProperty = (string) ($unverifiedWrite['fields']['property'] ?? $unverifiedWrite['fields']['duplicate_property'] ?? '');
                                            if ($writeProperty !== '' && app_glpi_sync_property_key($writeProperty) === $propertyKey) {
                                                $unverifiedWrite['verified_by_readback'] = false;
                                                $unverifiedWrite['verification_message'] = $verificationReason;
                                            }
                                        }
                                        unset($unverifiedWrite);
                                        continue;
                                    }

                                    $verifiedConsumableCount++;
                                    $verifiedRowId = filter_var($propertyRows[0]['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                                    if ($matchedResultIndex !== null && ($consumableResults[$matchedResultIndex]['status'] ?? '') !== 'write_failed') {
                                        $currentStatus = (string) ($consumableResults[$matchedResultIndex]['status'] ?? 'verified');
                                        if (!str_ends_with($currentStatus, '_verified')) {
                                            $consumableResults[$matchedResultIndex]['status'] = $currentStatus . '_verified';
                                        }
                                        $consumableResults[$matchedResultIndex]['verified_value'] = $desiredValue;
                                        if ($verifiedRowId !== false && $verifiedRowId !== null) {
                                            $consumableResults[$matchedResultIndex]['verified_glpi_row_id'] = (int) $verifiedRowId;
                                        }
                                    }
                                    foreach ($writes as &$verifiedWrite) {
                                        $writeProperty = (string) ($verifiedWrite['fields']['property'] ?? $verifiedWrite['fields']['duplicate_property'] ?? '');
                                        if ($writeProperty !== '' && app_glpi_sync_property_key($writeProperty) === $propertyKey) {
                                            $verifiedWrite['verified_by_readback'] = true;
                                        }
                                    }
                                    unset($verifiedWrite);
                                }
                                if ($verifiedConsumableCount > 0) {
                                    $checks[] = app_diag_check('Verificación de consumibles GLPI', 'ok', 'Se verificaron mediante GET final ' . $verifiedConsumableCount . ' propiedad(es) SNMP: cada una conserva exactamente una fila con el valor esperado (porcentaje, estado o cantidad/unidad) después de las operaciones POST, PUT y DELETE.');
                                }
                            }

                            if ($verifiedDuplicatesRemoved > 0 || $verifiedDuplicateFailures > 0) {
                                $checks[] = app_diag_check(
                                    'Depuración de consumibles duplicados',
                                    $verifiedDuplicateFailures === 0 ? 'ok' : 'warning',
                                    'Filas duplicadas eliminadas mediante DELETE de la API GLPI: ' . $verifiedDuplicatesRemoved . '; errores: ' . $verifiedDuplicateFailures . '. Se conservó una fila por cada propiedad reportada y se dejaron intactas las propiedades que SNMP no reportó en esta lectura.'
                                );
                            }
                        }
                    }
                    $checks[] = app_diag_check('Estado de consumibles GLPI', $failureCount === 0 ? 'ok' : 'warning', 'Se procesaron ' . count($consumableUpdates) . ' datos de consumibles y componentes que GLPI muestra en la pestaña Cartuchos. Se actualizaron o agregaron propiedades nativas y descripciones personalizadas; se consolidaron ' . $duplicateRowsRemoved . ' filas duplicadas únicamente en propiedades reportadas en esta lectura. Los demás consumibles se conservaron.');
                }
            }
        } else {
            $checks[] = app_diag_check('Estado de consumibles GLPI', 'warning', 'SNMP no publicó porcentajes, estados o cantidades confiables de consumibles compatibles con GLPI. Se conservaron todos los valores existentes.');
        }

        $catalogEnabled = (bool) ($config['cartridge_catalog_enabled'] ?? false);
        $catalogAutoCreate = (bool) ($config['cartridge_catalog_auto_create'] ?? false);
        if ($catalogEnabled) {
            $catalogSync = app_glpi_sync_cartridge_catalog(
                $request,
                $base,
                $headers,
                $snmpResult,
                is_array($printerData) ? $printerData : [],
                true,
                $catalogAutoCreate
            );
            $catalogResults = $catalogSync['results'];
            $catalogFailureCount = (int) $catalogSync['failures'];
            foreach ($catalogSync['writes'] as $catalogWrite) {
                $writes[] = $catalogWrite;
            }
            if ($catalogResults === []) {
                $checks[] = app_diag_check('Catálogo de tóner GLPI', 'ok', 'No se detectó una referencia Canon T03/T06 identificable en SNMP; el catálogo no se modificó.');
            } else {
                $linked = count(array_filter($catalogResults, static fn (array $item): bool => in_array($item['status'] ?? '', ['linked', 'created_linked'], true)));
                $created = count(array_filter($catalogResults, static fn (array $item): bool => in_array($item['status'] ?? '', ['created', 'created_linked'], true)));
                $notFound = count(array_filter($catalogResults, static fn (array $item): bool => ($item['status'] ?? '') === 'not_found'));
                $catalogMessage = 'Modelos identificados: ' . count($catalogResults) . '; compatibilidades vinculadas: ' . $linked . '; modelos creados: ' . $created . '; referencias aún no registradas: ' . $notFound . '. No se crearon unidades físicas ni se alteró el stock.';
                $checks[] = app_diag_check('Catálogo de tóner GLPI', $catalogFailureCount > 0 ? 'warning' : 'ok', $catalogMessage);
            }
        }

        $consumableAlertFailureCount = 0;
        if ($database instanceof PDO) {
            $sourcePrinter = is_array($config['local_printer'] ?? null) ? $config['local_printer'] : [];
            try {
                $alertSummary = app_glpi_process_consumable_alerts(
                    $database,
                    $config,
                    is_array($snmpResult['supplies'] ?? null) ? $snmpResult['supplies'] : [],
                    is_array($printerData) ? $printerData : [],
                    $sourcePrinter,
                    (int) ($sourcePrinter['id'] ?? 0),
                    $printerId,
                    $base,
                    $headers,
                    $request
                );
                $consumableAlertResults = $alertSummary['results'];
                $consumableAlertFailureCount = (int) $alertSummary['failures'];
                foreach ($alertSummary['writes'] as $alertWrite) {
                    $writes[] = $alertWrite;
                }
                if (!empty($alertSummary['enabled'])) {
                    $alertHasNoLevels = str_contains((string) $alertSummary['message'], 'No se recibieron niveles porcentuales');
                    $checks[] = app_diag_check(
                        'Tickets automáticos por consumibles',
                        ($alertHasNoLevels || $consumableAlertFailureCount > 0) ? 'warning' : 'ok',
                        $alertSummary['message']
                    );
                    foreach ($consumableAlertResults as $alertResult) {
                        $alertStatus = (string) ($alertResult['status'] ?? 'unknown');
                        $alertWarning = in_array($alertStatus, [
                            'creation_failed', 'creation_rejected_retryable', 'creation_uncertain',
                            'creation_id_missing', 'creation_not_verified', 'created_link_pending',
                            'existing_ticket_link_pending', 'recovered_link_pending',
                            'recovered_ticket_close_pending', 'recovered_ticket_followup_pending', 'legacy_ticket_solved',
                            'legacy_ticket_closed',
                        ], true);
                        $ticketLabel = (int) ($alertResult['ticket_id'] ?? 0) > 0
                            ? 'Ticket #' . (int) $alertResult['ticket_id'] . ' · '
                            : '';
                        $checks[] = app_diag_check(
                            'Alerta de consumible: ' . (string) ($alertResult['consumable'] ?? 'Consumible'),
                            $alertWarning ? 'warning' : 'ok',
                            $ticketLabel . $alertStatus . ' · ' . (string) ($alertResult['message'] ?? '')
                        );
                    }
                }
            } catch (Throwable $alertException) {
                $consumableAlertFailureCount++;
                $checks[] = app_diag_check(
                    'Tickets automáticos por consumibles',
                    'error',
                    'Falló el módulo de alertas sin detener ni revertir los datos de telemetría ya sincronizados: ' . $alertException->getMessage()
                );
            }
        }

        $failureCount += $consumableAlertFailureCount;
        $hasProtectedDeferral = in_array((string) ($counterResult['status'] ?? ''), ['replacement_deferred'], true)
            || in_array((string) ($printerLogResult['status'] ?? ''), ['replacement_deferred'], true);
        $success = $failureCount === 0 && $catalogFailureCount === 0
            && (($updatedCount + $unchangedCount) > 0 || $hasProtectedDeferral);
        $title = $success
            ? ($updatedCount > 0 ? 'Sincronización con GLPI completada' : 'GLPI ya tiene los valores actuales')
            : ($updatedCount > 0 ? 'Sincronización parcial con GLPI' : 'No se completó la sincronización');
        if ($catalogFailureCount > 0 && $failureCount === 0) {
            $title = 'Sincronización parcial con GLPI';
        }
        $identityDescription = $identityType === 'serial' ? 'serie exacta' : 'MAC ↔ UUID exactos';
        $alertTicketCount = count(array_filter($consumableAlertResults, static fn (array $item): bool => in_array((string) ($item['status'] ?? ''), ['created_linked', 'created_link_pending'], true)));
        $summary = 'Impresora GLPI #' . $printerId . ' verificada por ' . $identityDescription . '. Cambios enviados: ' . $updatedCount . '; valores conservados: ' . $unchangedCount . '; filas duplicadas consolidadas: ' . $duplicateRowsRemoved . '; errores de telemetría: ' . $failureCount . '; errores de catálogo: ' . $catalogFailureCount . '; tickets de consumibles creados: ' . $alertTicketCount . '. Se sincronizaron el contador actual, el histórico nativo PrinterLog, propiedades nativas de consumibles y, cuando está habilitado, modelos/compatibilidades de tóner; nunca se crearon impresoras ni unidades físicas ni se alteró el stock.';
        return [
            'success' => $success,
            'title' => $title,
            'summary' => $summary,
            'serial' => $serial !== '' ? $serial : null,
            'identity_type' => $identityType,
            'identity_value' => $identityValue,
            'identity_mac' => $identityMac,
            'identity_cycle' => $identityCycle,
            'glpi_printer_id' => $printerId,
            'counter' => $counterResult,
            'printer_log' => $printerLogResult,
            'consumables' => $consumableResults,
            'catalog' => $catalogResults,
            'consumable_alerts' => $consumableAlertResults,
            'duplicate_rows_removed' => $duplicateRowsRemoved,
            'writes' => $writes,
            'checks' => $checks,
        ];
    } catch (Throwable $exception) {
        return $fail('Error durante la sincronización con GLPI', $exception->getMessage(), array_merge($checks, [app_diag_check('Sincronización GLPI', 'error', $exception->getMessage())]));
    } finally {
        if ($sessionToken !== '') {
            $killHeaders = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
            if ($appToken !== '') {
                $killHeaders[] = 'App-Token: ' . $appToken;
            }
            try {
                $request($base . '/killSession', 'GET', $killHeaders);
            } catch (Throwable) {
                // GLPI session expiry is independent of the synchronization result.
            }
        }
        unset($userToken, $appToken, $sessionToken);
    }
}

/** Persist the complete, credential-free result of an explicit GLPI synchronization. */
function app_record_glpi_sync(PDO $db, int $printerId, array $result): void
{
    $statement = $db->prepare(<<<'SQL'
        INSERT INTO glpi_sync_runs (printer_id, success, result_json, created_at)
        VALUES (:printer_id, :success, :result_json, :created_at)
    SQL);
    $statement->execute([
        ':printer_id' => $printerId,
        ':success' => !empty($result['success']) ? 1 : 0,
        ':result_json' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ':created_at' => gmdate('Y-m-d H:i:s'),
    ]);
}

/** Acquire a process-wide lock shared by manual, bulk and scheduled sync runs. */
function app_glpi_sync_lock_acquire(int $timeoutSeconds = 180)
{
    $storage = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    if (!is_dir($storage) && !mkdir($storage, 0770, true) && !is_dir($storage)) {
        throw new RuntimeException('No fue posible preparar el almacenamiento para bloquear la sincronización GLPI.');
    }
    $path = $storage . DIRECTORY_SEPARATOR . 'glpi-sync.lock';
    $handle = fopen($path, 'c+b');
    if ($handle === false) {
        throw new RuntimeException('No fue posible abrir el bloqueo de sincronización GLPI. Revisa los permisos de storage.');
    }

    $deadline = microtime(true) + max(1, min(600, $timeoutSeconds));
    do {
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            return $handle;
        }
        usleep(200000);
    } while (microtime(true) < $deadline);

    fclose($handle);
    throw new RuntimeException('Otra sincronización GLPI continúa en ejecución. No se inició esta operación para evitar escrituras concurrentes; vuelve a intentarlo cuando termine.');
}

/** Release a lock returned by app_glpi_sync_lock_acquire(). */
function app_glpi_sync_lock_release($lock): void
{
    if (is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Read committed global-sync progress for an authenticated polling request.
 * The client token is never stored in SQLite; only its SHA-256 digest is indexed.
 *
 * @return array<string,mixed>
 */
function app_glpi_bulk_sync_progress(PDO $db, string $pollToken, int $after = 0): array
{
    if (preg_match('/^[a-f0-9]{64}$/D', $pollToken) !== 1) {
        throw new InvalidArgumentException('El identificador de seguimiento de la sincronización global no es válido.');
    }

    $statement = $db->prepare(<<<'SQL'
        SELECT id, api_mode, status, success, printers_total, printers_processed,
               printers_ok, printers_failed, result_json, summary, started_at, finished_at
        FROM glpi_bulk_sync_runs
        WHERE poll_token_hash = :token_hash
        LIMIT 1
    SQL);
    $statement->execute([':token_hash' => hash('sha256', $pollToken)]);
    $run = $statement->fetch();
    if (!is_array($run)) {
        return ['found' => false];
    }

    $decoded = json_decode((string) ($run['result_json'] ?? '[]'), true);
    $results = is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    $offset = max(0, min($after, count($results)));
    $status = (string) ($run['status'] ?? 'running');

    return [
        'found' => true,
        'run_id' => (int) $run['id'],
        'api_mode' => (string) $run['api_mode'],
        'status' => $status,
        'success' => (int) ($run['success'] ?? 0) === 1,
        'total' => (int) ($run['printers_total'] ?? 0),
        'processed' => (int) ($run['printers_processed'] ?? count($results)),
        'succeeded' => (int) ($run['printers_ok'] ?? 0),
        'failed' => (int) ($run['printers_failed'] ?? 0),
        'summary' => (string) ($run['summary'] ?? ''),
        'started_at' => (string) ($run['started_at'] ?? ''),
        'finished_at' => isset($run['finished_at']) ? (string) $run['finished_at'] : null,
        'from' => $offset,
        'printers' => array_slice($results, $offset),
        'complete' => in_array($status, ['completed', 'failed'], true),
    ];
}

/**
 * Execute one global synchronization while holding the shared GLPI lock for the
 * complete batch. The API configuration is snapshotted after acquiring the lock
 * and passed unchanged to every registered-printer run.
 *
 * @param callable(array<string,mixed>):void|null $onEvent Receives progress events.
 * @param callable(PDO,array,array):array|null $printerSync Optional test seam; production uses the shared sync service.
 * @return array<string,mixed>
 */
function app_run_glpi_bulk_sync(
    PDO $db,
    ?callable $onEvent = null,
    ?callable $printerSync = null,
    ?string $pollToken = null
): array {
    $notify = static function (array $event) use ($onEvent): void {
        if ($onEvent === null) {
            return;
        }
        try {
            $onEvent($event);
        } catch (Throwable $exception) {
            error_log('[SMNP Printer bulk-sync progress] ' . $exception->getMessage());
        }
    };

    $notify(['type' => 'waiting_for_lock']);
    $lock = app_glpi_sync_lock_acquire(600);
    $runId = null;
    $results = [];
    $ok = 0;
    $failed = 0;
    $printerLogStats = ['created' => 0, 'updated' => 0, 'no_metrics' => 0, 'blocked' => 0, 'failed' => 0, 'not_attempted' => 0];
    $startedAt = gmdate('Y-m-d H:i:s');

    try {
        $syncConfig = app_glpi_sync_config($db);
        // The api_mode database column is retained for historical schema
        // compatibility; every new run is recorded as legacy_v1.
        $apiMode = 'legacy_v1';

        $printers = $db->query('SELECT * FROM printers WHERE enabled = 1 ORDER BY id')->fetchAll();
        $total = count($printers);
        if ($pollToken !== null && preg_match('/^[a-f0-9]{64}$/D', $pollToken) !== 1) {
            throw new InvalidArgumentException('El identificador de seguimiento de la sincronización global no es válido.');
        }
        $insert = $db->prepare(<<<'SQL'
            INSERT INTO glpi_bulk_sync_runs (api_mode, status, printers_total, started_at, summary, poll_token_hash)
            VALUES (:api_mode, 'running', :total, :started_at, :summary, :poll_token_hash)
        SQL);
        $insert->execute([
            ':api_mode' => $apiMode,
            ':total' => $total,
            ':started_at' => $startedAt,
            ':summary' => 'Sincronización global en ejecución.',
            ':poll_token_hash' => $pollToken !== null ? hash('sha256', $pollToken) : null,
        ]);
        $runId = (int) $db->lastInsertId();

        $notify([
            'type' => 'started',
            'run_id' => $runId,
            'api_mode' => $apiMode,
            'total' => $total,
            'printers' => array_map(static fn (array $printer): array => [
                'id' => (int) ($printer['id'] ?? 0),
                'name' => (string) ($printer['name'] ?? ''),
                'ip_address' => (string) ($printer['ip_address'] ?? ''),
            ], $printers),
        ]);

        $updateProgress = $db->prepare(<<<'SQL'
            UPDATE glpi_bulk_sync_runs
            SET printers_processed = :processed,
                printers_ok = :ok,
                printers_failed = :failed,
                result_json = :result_json,
                summary = :summary
            WHERE id = :id
        SQL);

        foreach ($printers as $index => $printer) {
            $printerId = (int) ($printer['id'] ?? 0);
            try {
                $result = $printerSync !== null
                    ? $printerSync($db, $printer, $syncConfig)
                    : app_sync_registered_printer($db, $printer, 'bulk', true, $syncConfig);
                if (!is_array($result)) {
                    throw new RuntimeException('El servicio de sincronización devolvió un resultado no válido.');
                }
            } catch (Throwable $exception) {
                $result = [
                    'success' => false,
                    'title' => 'Error durante la sincronización',
                    'summary' => $exception->getMessage(),
                    'serial' => null,
                    'writes' => [],
                    'checks' => [app_diag_check('Sincronización GLPI', 'error', $exception->getMessage())],
                    'counter' => ['status' => 'not_verified', 'reason' => $exception->getMessage()],
                    'printer_log' => ['status' => 'not_verified', 'message' => $exception->getMessage()],
                    'consumables' => [],
                    'catalog' => [],
                    'trigger' => 'bulk',
                ];
                try {
                    app_record_glpi_sync($db, $printerId, $result);
                } catch (Throwable $recordException) {
                    error_log('[SMNP Printer bulk-sync] No se pudo guardar el resultado de impresora #' . $printerId . ': ' . $recordException->getMessage());
                }
                error_log('[SMNP Printer bulk-sync] Impresora #' . $printerId . ': ' . $exception->getMessage());
            }

            $printerSnapshot = [
                'id' => $printerId,
                'name' => (string) ($printer['name'] ?? ('Impresora #' . $printerId)),
                'ip_address' => (string) ($printer['ip_address'] ?? ''),
                'location' => (string) ($printer['location'] ?? ''),
            ];
            !empty($result['success']) ? $ok++ : $failed++;
            $logBucket = app_glpi_printer_log_run_bucket($result);
            $printerLogStats[$logBucket]++;
            $results[] = ['printer' => $printerSnapshot, 'result' => $result];

            $processed = $index + 1;
            $partialSummary = sprintf('Procesadas %d de %d; correctas: %d; con error: %d.', $processed, $total, $ok, $failed);
            $updateProgress->execute([
                ':processed' => $processed,
                ':ok' => $ok,
                ':failed' => $failed,
                ':result_json' => json_encode($results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                ':summary' => $partialSummary,
                ':id' => $runId,
            ]);

            $notify([
                'type' => 'printer_result',
                'index' => $processed,
                'total' => $total,
                'succeeded' => $ok,
                'failed' => $failed,
                'printer' => $printerSnapshot,
                'result' => $result,
            ]);
        }

        $success = $failed === 0;
        $summary = sprintf(
            'Impresoras activas: %d; correctas: %d; con error: %d. PrinterLog: %d nuevos, %d actualizados, %d sin métricas, %d bloqueados y %d con error/no verificados. API: %s.',
            $total,
            $ok,
            $failed,
            $printerLogStats['created'],
            $printerLogStats['updated'],
            $printerLogStats['no_metrics'],
            $printerLogStats['blocked'],
            $printerLogStats['failed'] + $printerLogStats['not_attempted'],
            'REST API V1'
        );
        $finish = $db->prepare(<<<'SQL'
            UPDATE glpi_bulk_sync_runs
            SET status = 'completed', success = :success, printers_processed = :processed,
                printers_ok = :ok, printers_failed = :failed, result_json = :result_json,
                summary = :summary, finished_at = :finished_at
            WHERE id = :id
        SQL);
        $finish->execute([
            ':success' => $success ? 1 : 0,
            ':processed' => count($results),
            ':ok' => $ok,
            ':failed' => $failed,
            ':result_json' => json_encode($results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            ':summary' => $summary,
            ':finished_at' => gmdate('Y-m-d H:i:s'),
            ':id' => $runId,
        ]);

        $complete = [
            'type' => 'complete',
            'run_id' => $runId,
            'success' => $success,
            'total' => $total,
            'processed' => count($results),
            'succeeded' => $ok,
            'failed' => $failed,
            'summary' => $summary,
            'api_mode' => $apiMode,
            'printer_log' => $printerLogStats,
        ];
        $notify($complete);
        return $complete + ['printers' => $results];
    } catch (Throwable $exception) {
        if ($runId !== null) {
            try {
                $finishFailed = $db->prepare(<<<'SQL'
                    UPDATE glpi_bulk_sync_runs
                    SET status = 'failed', success = 0, printers_processed = :processed,
                        printers_ok = :ok, printers_failed = :failed, result_json = :result_json,
                        summary = :summary, finished_at = :finished_at
                    WHERE id = :id
                SQL);
                $finishFailed->execute([
                    ':processed' => count($results),
                    ':ok' => $ok,
                    ':failed' => $failed,
                    ':result_json' => json_encode($results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                    ':summary' => 'La sincronización global terminó con un error de ejecución: ' . $exception->getMessage(),
                    ':finished_at' => gmdate('Y-m-d H:i:s'),
                    ':id' => $runId,
                ]);
            } catch (Throwable $recordException) {
                error_log('[SMNP Printer bulk-sync] No se pudo cerrar el historial #' . $runId . ': ' . $recordException->getMessage());
            }
        }
        $notify(['type' => 'error', 'message' => $exception->getMessage(), 'run_id' => $runId]);
        throw $exception;
    } finally {
        app_glpi_sync_lock_release($lock);
    }
}

/**
 * Run one complete assigned-profile SNMP poll and sync it to the currently
 * selected GLPI API. This is deliberately shared by manual and scheduled runs.
 *
 * @param array<string,mixed> $printer Registered printer row from SQLite.
 * @return array<string,mixed>
 */

/** Load the last successful local-to-GLPI Printer identity mapping. */
function app_glpi_last_verified_printer_mapping(PDO $db, int $localPrinterId): ?array
{
    $statement = $db->prepare('SELECT result_json FROM glpi_sync_runs WHERE printer_id = :printer_id AND success = 1 ORDER BY id DESC LIMIT 25');
    $statement->execute([':printer_id' => $localPrinterId]);
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $result = json_decode((string) $json, true);
        if (!is_array($result)) {
            continue;
        }
        $glpiId = filter_var($result['glpi_printer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($glpiId !== false && $glpiId !== null) {
            return [
                'glpi_printer_id' => (int) $glpiId,
                'serial' => trim((string) ($result['serial'] ?? '')),
                'identity_type' => trim((string) ($result['identity_type'] ?? '')),
                'identity_value' => trim((string) ($result['identity_value'] ?? '')),
            ];
        }
    }
    return null;
}

function app_glpi_unreachable_alert_state(PDO $db, int $localPrinterId): ?array
{
    $statement = $db->prepare('SELECT * FROM glpi_unreachable_alert_state WHERE printer_id = :printer_id');
    $statement->execute([':printer_id' => $localPrinterId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

function app_glpi_store_unreachable_alert_state(PDO $db, int $localPrinterId, array $state): void
{
    $now = gmdate('Y-m-d H:i:s');
    $statement = $db->prepare(<<<'SQL'
        INSERT INTO glpi_unreachable_alert_state (
            printer_id, consecutive_failures, glpi_printer_id, glpi_ticket_id,
            glpi_ticket_linked, status, first_failed_at, last_failed_at,
            recovered_at, last_error, updated_at
        ) VALUES (
            :printer_id, :failures, :glpi_printer_id, :ticket_id,
            :ticket_linked, :status, :first_failed_at, :last_failed_at,
            :recovered_at, :last_error, :updated_at
        )
        ON CONFLICT(printer_id) DO UPDATE SET
            consecutive_failures = excluded.consecutive_failures,
            glpi_printer_id = excluded.glpi_printer_id,
            glpi_ticket_id = excluded.glpi_ticket_id,
            glpi_ticket_linked = excluded.glpi_ticket_linked,
            status = excluded.status,
            first_failed_at = excluded.first_failed_at,
            last_failed_at = excluded.last_failed_at,
            recovered_at = excluded.recovered_at,
            last_error = excluded.last_error,
            updated_at = excluded.updated_at
    SQL);
    $statement->execute([
        ':printer_id' => $localPrinterId,
        ':failures' => max(0, (int) ($state['consecutive_failures'] ?? 0)),
        ':glpi_printer_id' => isset($state['glpi_printer_id']) && (int) $state['glpi_printer_id'] > 0 ? (int) $state['glpi_printer_id'] : null,
        ':ticket_id' => isset($state['glpi_ticket_id']) && (int) $state['glpi_ticket_id'] > 0 ? (int) $state['glpi_ticket_id'] : null,
        ':ticket_linked' => !empty($state['glpi_ticket_linked']) ? 1 : 0,
        ':status' => substr((string) ($state['status'] ?? 'normal'), 0, 50),
        ':first_failed_at' => $state['first_failed_at'] ?? null,
        ':last_failed_at' => $state['last_failed_at'] ?? null,
        ':recovered_at' => $state['recovered_at'] ?? null,
        ':last_error' => substr((string) ($state['last_error'] ?? ''), 0, 1200),
        ':updated_at' => $now,
    ]);
}

/** Reset the consecutive-failure counter when the device answers again; GLPI tickets remain open. */
function app_glpi_mark_printer_reachable(PDO $db, int $localPrinterId): void
{
    $state = app_glpi_unreachable_alert_state($db, $localPrinterId);
    if ($state === null || (int) ($state['consecutive_failures'] ?? 0) === 0) {
        return;
    }
    $state['consecutive_failures'] = 0;
    $state['status'] = 'recovered';
    $state['recovered_at'] = gmdate('Y-m-d H:i:s');
    $state['last_error'] = '';
    app_glpi_store_unreachable_alert_state($db, $localPrinterId, $state);
}

/** Retry only the Item_Ticket relationship for an existing outage incident. */
function app_glpi_link_existing_unreachable_ticket(array $config, int $ticketId, int $glpiPrinterId, ?callable $httpRequest = null): array
{
    $request = $httpRequest ?? static fn (string $url, string $method, array $headers = [], ?string $body = null): array => app_http_request($url, $method, $headers, $body);
    $base = trim((string) ($config['legacy_api_base'] ?? $config['api_base'] ?? ''));
    $userCipher = (string) ($config['legacy_user_token_enc'] ?? '');
    $appCipher = (string) ($config['legacy_app_token_enc'] ?? '');
    $base = app_validate_glpi_legacy_base_url($base) ?? '';
    if ($base === '' || $userCipher === '' || $ticketId < 1 || $glpiPrinterId < 1) {
        return ['success' => false, 'message' => 'Falta una URL REST V1 válida, credenciales o identificadores para recuperar la relación Item_Ticket.'];
    }
    $sessionToken = '';
    $appToken = '';
    try {
        $userToken = app_decrypt_secret($userCipher);
        if ($appCipher !== '') $appToken = app_decrypt_secret($appCipher);
        $initHeaders = ['Accept: application/json', 'Content-Type: application/json', 'Authorization: user_token ' . $userToken];
        if ($appToken !== '') $initHeaders[] = 'App-Token: ' . $appToken;
        $init = $request($base . '/initSession', 'GET', $initHeaders);
        $json = $init['json'] ?? null;
        if (is_array($json) && !empty($json['session_token'])) {
            $sessionToken = (string) $json['session_token'];
        }
        if (!app_glpi_sync_response_ok($init) || $sessionToken === '') {
            return ['success' => false, 'message' => 'No se pudo iniciar sesión para completar la relación: ' . app_glpi_safe_message($init)];
        }
        $headers = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
        if ($appToken !== '') $headers[] = 'App-Token: ' . $appToken;
        $link = app_glpi_attach_consumable_ticket($request, $base, $headers, $ticketId, $glpiPrinterId);
        return $link;
    } catch (Throwable $exception) {
        return ['success' => false, 'message' => 'No fue posible completar la relación Item_Ticket: ' . $exception->getMessage()];
    } finally {
        if ($sessionToken !== '') {
            $headers = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
            if ($appToken !== '') $headers[] = 'App-Token: ' . $appToken;
            try { $request($base . '/killSession', 'GET', $headers); } catch (Throwable) {}
        }
    }
}

/** Create or reuse a native GLPI incident and link it to a previously verified Printer asset. */
function app_glpi_create_unreachable_incident(
    array $config,
    array $localPrinter,
    array $mapping,
    int $failureCount,
    string $firstFailedAt,
    array $snmpResult,
    ?callable $httpRequest = null
): array {
    $request = $httpRequest ?? static fn (string $url, string $method, array $headers = [], ?string $body = null): array => app_http_request($url, $method, $headers, $body);
    $base = trim((string) ($config['legacy_api_base'] ?? $config['api_base'] ?? ''));
    $userTokenCipher = (string) ($config['legacy_user_token_enc'] ?? '');
    $appTokenCipher = (string) ($config['legacy_app_token_enc'] ?? '');
    $glpiPrinterId = (int) ($mapping['glpi_printer_id'] ?? 0);
    $base = app_validate_glpi_legacy_base_url($base) ?? '';
    if ($base === '' || $userTokenCipher === '' || $glpiPrinterId < 1) {
        return ['success' => false, 'retryable' => true, 'message' => 'Falta una URL REST V1 válida, User Token o una asociación verificada con el activo Printer de GLPI.'];
    }

    $sessionToken = '';
    $appToken = '';
    $ticketId = null;
    try {
        $userToken = app_decrypt_secret($userTokenCipher);
        if ($appTokenCipher !== '') {
            $appToken = app_decrypt_secret($appTokenCipher);
        }
        $initHeaders = ['Accept: application/json', 'Content-Type: application/json', 'Authorization: user_token ' . $userToken];
        if ($appToken !== '') {
            $initHeaders[] = 'App-Token: ' . $appToken;
        }
        $init = $request($base . '/initSession', 'GET', $initHeaders);
        $initJson = $init['json'] ?? null;
        if (is_array($initJson) && !empty($initJson['session_token'])) {
            $sessionToken = (string) $initJson['session_token'];
        }
        if (!app_glpi_sync_response_ok($init) || $sessionToken === '') {
            return ['success' => false, 'retryable' => true, 'message' => 'No se pudo iniciar sesión para registrar la incidencia: ' . app_glpi_safe_message($init)];
        }
        $headers = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
        if ($appToken !== '') {
            $headers[] = 'App-Token: ' . $appToken;
        }

        // Verify the target asset still exists before creating an incident. This prevents orphan tickets.
        $printerResponse = $request($base . '/Printer/' . $glpiPrinterId, 'GET', $headers);
        if (!app_glpi_sync_response_ok($printerResponse)) {
            return ['success' => false, 'retryable' => true, 'message' => 'El activo Printer #' . $glpiPrinterId . ' ya no se pudo verificar en GLPI: ' . app_glpi_safe_message($printerResponse)];
        }
        $printerAsset = app_glpi_sync_item_payload($printerResponse['json'] ?? null) ?? [];
        $assetName = trim((string) ($printerAsset['name'] ?? $localPrinter['name'] ?? 'Impresora'));
        $serial = trim((string) ($printerAsset['serial'] ?? $mapping['serial'] ?? ''));
        $entityId = filter_var($printerAsset['entities_id'] ?? null, FILTER_VALIDATE_INT);
        $localName = trim((string) ($localPrinter['name'] ?? 'Impresora'));
        $ipAddress = trim((string) ($localPrinter['ip_address'] ?? ''));
        $location = trim((string) ($localPrinter['location'] ?? ''));
        $now = gmdate('Y-m-d H:i:s');
        $ticketName = 'Impresora sin comunicación: ' . ($localName !== '' ? $localName : $assetName);
        $ticketName = function_exists('mb_substr') ? mb_substr($ticketName, 0, 250, 'UTF-8') : substr($ticketName, 0, 250);
        $lines = [
            'SMNP Printer detectó que la impresora no responde a las consultas SNMP.',
            '',
            'Activo GLPI: ' . $assetName . ' (#' . $glpiPrinterId . ')',
            'Impresora registrada en SMNP Printer: ' . $localName,
            'Dirección IP configurada: ' . $ipAddress,
            'Intentos consecutivos sin respuesta: ' . $failureCount,
            'Primera detección de esta incidencia (UTC): ' . $firstFailedAt,
            'Última detección (UTC): ' . $now,
            'Detalle: ' . (string) ($snmpResult['summary'] ?? 'No se recibió respuesta SNMP.'),
        ];
        if ($serial !== '') {
            $lines[] = 'Número de serie conocido: ' . $serial;
        }
        if ($location !== '') {
            $lines[] = 'Ubicación registrada: ' . $location;
        }
        $connection = is_array($snmpResult['connection'] ?? null) ? $snmpResult['connection'] : [];
        if (!empty($connection['protocol'])) {
            $lines[] = 'Protocolo: ' . (string) $connection['protocol'];
        }
        if (!empty($connection['timeout_ms'])) {
            $lines[] = 'Timeout: ' . (int) $connection['timeout_ms'] . ' ms; reintentos SNMP: ' . (int) ($connection['retries'] ?? 0);
        }
        $input = [
            'name' => $ticketName,
            'content' => implode("\n", $lines),
            'type' => 1, // Printer unreachable is an incident, not a service request.
            'urgency' => 3,
        ];
        $input += app_glpi_ticket_prefill_fields(
            $printerAsset,
            max(0, (int) ($mapping['itilcategories_id'] ?? 0))
        );
        if ($entityId !== false && $entityId !== null && $entityId >= 0) {
            $input['entities_id'] = (int) $entityId;
        }
        $ticketResponse = $request($base . '/Ticket/', 'POST', $headers, json_encode(['input' => $input], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if (!app_glpi_sync_response_ok($ticketResponse)) {
            $status = (int) ($ticketResponse['status'] ?? 0);
            return [
                'success' => false,
                'retryable' => $status >= 400 && $status < 500 && $status !== 408,
                'uncertain' => !($status >= 400 && $status < 500 && $status !== 408),
                'message' => 'GLPI rechazó la creación del ticket: ' . app_glpi_safe_message($ticketResponse),
            ];
        }
        $ticketId = app_glpi_catalog_created_id($ticketResponse);
        if ($ticketId === null) {
            return ['success' => false, 'retryable' => false, 'uncertain' => true, 'message' => 'GLPI aceptó la incidencia, pero no devolvió un ID verificable. Revisa GLPI antes de reintentar.'];
        }
        $link = app_glpi_attach_consumable_ticket($request, $base, $headers, $ticketId, $glpiPrinterId);
        return [
            'success' => (bool) $link['success'],
            'retryable' => true,
            'ticket_id' => $ticketId,
            'linked' => (bool) $link['success'],
            'message' => (string) $link['message'],
        ];
    } catch (Throwable $exception) {
        return ['success' => false, 'retryable' => $ticketId !== null, 'uncertain' => $ticketId === null,
            'ticket_id' => $ticketId, 'linked' => false,
            'message' => 'No se pudo completar la relación de la incidencia: ' . $exception->getMessage()];
    } finally {
        if ($sessionToken !== '') {
            $headers = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
            if ($appToken !== '') {
                $headers[] = 'App-Token: ' . $appToken;
            }
            try { $request($base . '/killSession', 'GET', $headers); } catch (Throwable) { /* Session expires server-side. */ }
        }
    }
}

/** Process one confirmed no-response event. A ticket is raised only after N consecutive SNMP timeouts. */
function app_glpi_process_unreachable_alert(PDO $db, array $config, array $localPrinter, array $snmpResult, ?callable $httpRequest = null): array
{
    $localPrinterId = (int) ($localPrinter['id'] ?? 0);
    if ($localPrinterId < 1) {
        return ['enabled' => false, 'status' => 'invalid_printer', 'message' => 'No se identificó la impresora local.'];
    }
    $enabled = !empty($config['unreachable_alerts_enabled']);
    if (!$enabled) {
        return ['enabled' => false, 'status' => 'disabled', 'message' => 'Los tickets por falta de comunicación están desactivados.'];
    }
    $threshold = max(1, min(20, (int) ($config['unreachable_alert_threshold'] ?? 3)));
    $state = app_glpi_unreachable_alert_state($db, $localPrinterId) ?? [];
    $previousStatus = (string) ($state['status'] ?? 'normal');
    $now = gmdate('Y-m-d H:i:s');
    $failures = (int) ($state['consecutive_failures'] ?? 0) + 1;
    $firstFailedAt = (int) ($state['consecutive_failures'] ?? 0) > 0 && !empty($state['first_failed_at'])
        ? (string) $state['first_failed_at']
        : $now;
    $mapping = app_glpi_last_verified_printer_mapping($db, $localPrinterId);
    $knownGlpiId = $mapping['glpi_printer_id'] ?? ($state['glpi_printer_id'] ?? null);
    if ($mapping === null && filter_var($knownGlpiId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
        $mapping = ['glpi_printer_id' => (int) $knownGlpiId, 'serial' => '', 'identity_type' => '', 'identity_value' => ''];
    }
    if (is_array($mapping)) {
        $mapping['itilcategories_id'] = app_glpi_profile_ticket_category($db, $localPrinterId);
    }
    $ticketId = isset($state['glpi_ticket_id']) && (int) $state['glpi_ticket_id'] > 0 ? (int) $state['glpi_ticket_id'] : null;
    $ticketLinked = !empty($state['glpi_ticket_linked']);
    $lastError = '';
    $status = 'pending_threshold';

    $state = array_merge($state, [
        'consecutive_failures' => $failures,
        'glpi_printer_id' => $knownGlpiId,
        'glpi_ticket_id' => $ticketId,
        'glpi_ticket_linked' => $ticketLinked,
        'status' => $status,
        'first_failed_at' => $firstFailedAt,
        'last_failed_at' => $now,
        'recovered_at' => null,
        'last_error' => '',
    ]);

    if ($failures < $threshold) {
        app_glpi_store_unreachable_alert_state($db, $localPrinterId, $state);
        return ['enabled' => true, 'status' => 'pending_threshold', 'consecutive_failures' => $failures, 'threshold' => $threshold, 'message' => 'Sin respuesta SNMP (' . $failures . '/' . $threshold . '). Se esperarán más intentos antes de abrir un ticket.'];
    }

    if ($mapping === null || (int) ($mapping['glpi_printer_id'] ?? 0) < 1) {
        $lastError = 'No se creó el ticket porque esta impresora todavía no tiene una asociación verificada con un activo Printer de GLPI. Primero debe completarse al menos una sincronización correcta.';
        $state['status'] = 'glpi_mapping_missing';
        $state['last_error'] = $lastError;
        app_glpi_store_unreachable_alert_state($db, $localPrinterId, $state);
        return ['enabled' => true, 'status' => 'glpi_mapping_missing', 'consecutive_failures' => $failures, 'threshold' => $threshold, 'message' => $lastError];
    }
    $state['glpi_printer_id'] = (int) $mapping['glpi_printer_id'];

    if (in_array($previousStatus, ['creation_uncertain', 'creation_id_missing', 'creating'], true) && $ticketId === null) {
        $state['status'] = 'creation_uncertain';
        $state['last_error'] = 'La creación previa tuvo un resultado ambiguo. No se repetirá el POST automáticamente para evitar tickets duplicados; verifica GLPI.';
        app_glpi_store_unreachable_alert_state($db, $localPrinterId, $state);
        return ['enabled' => true, 'status' => 'creation_uncertain', 'consecutive_failures' => $failures, 'threshold' => $threshold, 'message' => $state['last_error']];
    }

    // If a ticket from a previous outage is still open, reuse it instead of creating duplicates.
    if ($ticketId !== null) {
        $terminal = null;
        $sessionBase = trim((string) ($config['legacy_api_base'] ?? $config['api_base'] ?? ''));
        $sessionToken = '';
        $sessionAppToken = '';
        $sessionRequest = $httpRequest ?? static fn (string $url, string $method, array $headers = [], ?string $body = null): array => app_http_request($url, $method, $headers, $body);
        try {
            $userCipher = (string) ($config['legacy_user_token_enc'] ?? '');
            if ($sessionBase !== '' && $userCipher !== '') {
                $user = app_decrypt_secret($userCipher);
                $sessionAppToken = (string) ($config['legacy_app_token_enc'] ?? '') !== ''
                    ? app_decrypt_secret((string) $config['legacy_app_token_enc'])
                    : '';
                $headersInit = ['Accept: application/json', 'Content-Type: application/json', 'Authorization: user_token ' . $user];
                if ($sessionAppToken !== '') $headersInit[] = 'App-Token: ' . $sessionAppToken;
                $init = $sessionRequest($sessionBase . '/initSession', 'GET', $headersInit);
                $json = $init['json'] ?? null;
                // Retain any issued token before checking the full response so finally
                // can close the server session even if a later validation step fails.
                if (is_array($json) && !empty($json['session_token'])) {
                    $sessionToken = (string) $json['session_token'];
                }
                if (app_glpi_sync_response_ok($init) && $sessionToken !== '') {
                    $headers = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
                    if ($sessionAppToken !== '') $headers[] = 'App-Token: ' . $sessionAppToken;
                    $terminal = app_glpi_consumable_ticket_is_terminal($sessionRequest, $sessionBase, $headers, $ticketId);
                }
            }
        } catch (Throwable) {
            // An uncertain status check never justifies duplicating an existing ticket.
        } finally {
            if ($sessionToken !== '' && $sessionBase !== '') {
                $killHeaders = ['Accept: application/json', 'Content-Type: application/json', 'Session-Token: ' . $sessionToken];
                if ($sessionAppToken !== '') $killHeaders[] = 'App-Token: ' . $sessionAppToken;
                try {
                    $sessionRequest($sessionBase . '/killSession', 'GET', $killHeaders);
                } catch (Throwable) {
                    // GLPI expires abandoned sessions server-side if cleanup cannot reach it.
                }
            }
            unset($user, $sessionToken, $sessionAppToken);
        }
        if ($terminal === true) {
            $ticketId = null;
            $ticketLinked = false;
            $state['glpi_ticket_id'] = null;
            $state['glpi_ticket_linked'] = false;
        } else {
            if (!$ticketLinked) {
                $link = app_glpi_link_existing_unreachable_ticket($config, $ticketId, (int) $state['glpi_printer_id'], $httpRequest);
                $ticketLinked = !empty($link['success']);
                if (!$ticketLinked) $lastError = (string) ($link['message'] ?? 'No se pudo completar Item_Ticket.');
            }
            $state['glpi_ticket_id'] = $ticketId;
            $state['glpi_ticket_linked'] = $ticketLinked;
            $state['status'] = $ticketLinked ? 'reused_open_ticket' : 'link_pending';
            $state['last_error'] = $lastError;
            app_glpi_store_unreachable_alert_state($db, $localPrinterId, $state);
            return ['enabled' => true, 'status' => $state['status'], 'ticket_id' => $ticketId, 'consecutive_failures' => $failures, 'threshold' => $threshold, 'message' => $ticketLinked ? 'La impresora sigue sin responder. Se conserva el ticket #' . $ticketId . ' para evitar duplicados.' : 'El ticket #' . $ticketId . ' existe, pero su asociación sigue pendiente: ' . $lastError];
        }
    }

    // Persist a marker before POST so a worker crash cannot silently create duplicates on the next poll.
    $state['status'] = 'creating';
    $state['last_error'] = '';
    app_glpi_store_unreachable_alert_state($db, $localPrinterId, $state);
    $created = app_glpi_create_unreachable_incident($config, $localPrinter, $mapping, $failures, $firstFailedAt, $snmpResult, $httpRequest);
    $ticketId = isset($created['ticket_id']) ? (int) $created['ticket_id'] : null;
    $ticketLinked = !empty($created['linked']);
    $state['glpi_ticket_id'] = $ticketId;
    $state['glpi_ticket_linked'] = $ticketLinked;
    $state['status'] = $ticketId !== null ? ($ticketLinked ? 'created_linked' : 'link_pending') : (!empty($created['uncertain']) ? 'creation_uncertain' : 'creation_rejected_retryable');
    $state['last_error'] = (string) ($created['message'] ?? '');
    app_glpi_store_unreachable_alert_state($db, $localPrinterId, $state);
    return [
        'enabled' => true,
        'status' => $state['status'],
        'ticket_id' => $ticketId,
        'consecutive_failures' => $failures,
        'threshold' => $threshold,
        'message' => $ticketId !== null && $ticketLinked
            ? 'Se creó el ticket de incidencia #' . $ticketId . ' y quedó asociado a la impresora GLPI #' . $state['glpi_printer_id'] . '.'
            : (string) ($created['message'] ?? 'No se pudo confirmar la creación del ticket.'),
    ];
}

/**
 * Read the current per-printer ticket preference, not the batch-start snapshot.
 * The fallback keeps older callers/tests compatible with schemas predating migration 014.
 */
function app_printer_consumable_ticket_preference(PDO $db, int $printerId, array $fallbackPrinter = []): int
{
    $columns = $db->query('PRAGMA table_info(printers)')->fetchAll(PDO::FETCH_ASSOC);
    $hasPreferenceColumn = false;
    foreach ($columns as $column) {
        if ((string) ($column['name'] ?? '') === 'consumable_tickets_enabled') {
            $hasPreferenceColumn = true;
            break;
        }
    }

    if (!$hasPreferenceColumn) {
        return (int) ($fallbackPrinter['consumable_tickets_enabled'] ?? 1) === 1 ? 1 : 0;
    }

    $statement = $db->prepare('SELECT consumable_tickets_enabled FROM printers WHERE id = :id LIMIT 1');
    $statement->execute([':id' => $printerId]);
    $preference = $statement->fetchColumn();

    // A printer removed after the batch snapshot must never create a new ticket.
    if ($preference === false) {
        return 0;
    }

    return (int) $preference === 1 ? 1 : 0;
}

function app_sync_registered_printer(PDO $db, array $printer, string $trigger = 'manual', bool $syncLockAlreadyHeld = false, ?array $syncConfigOverride = null): array
{
    $printerId = (int) ($printer['id'] ?? 0);
    if ($printerId < 1) {
        throw new InvalidArgumentException('El registro de impresora no tiene un identificador válido.');
    }

    $lock = null;
    if (!$syncLockAlreadyHeld) {
        $lock = app_glpi_sync_lock_acquire(180);
    }

    try {
        // Bulk and scheduled jobs keep a stable list of targets, but refresh the
        // ticket preference after acquiring the per-printer lock and immediately
        // before diagnostics. Changes made while a batch is running apply to
        // printers that have not started yet, including runners that waited for the lock.
        $printer['consumable_tickets_enabled'] = app_printer_consumable_ticket_preference($db, $printerId, $printer);

        $profileId = isset($printer['snmp_profile_id']) && (int) $printer['snmp_profile_id'] > 0
            ? (int) $printer['snmp_profile_id']
            : null;
        $snmpConfig = app_snmp_profile_diagnostic_config($db, $profileId);

        if ($snmpConfig === null) {
            $result = [
                'success' => false,
                'title' => 'Impresora sin perfil SNMP',
                'summary' => 'Asigna un perfil SNMP antes de sincronizar.',
                'serial' => null,
                'writes' => [],
                'checks' => [app_diag_check('Perfil SNMP', 'error', 'No existe un perfil asignado válido.')],
                'device' => [],
                'supplies' => [],
            ];
        } else {
            $snmp = app_diagnose_snmp($printer, $snmpConfig);
            if (!empty($snmp['success'])) {
                app_glpi_mark_printer_reachable($db, $printerId);
                $syncConfig = $syncConfigOverride ?? app_glpi_sync_config($db);
                $syncConfig['local_printer'] = [
                    'id' => $printerId,
                    'name' => (string) ($printer['name'] ?? ''),
                    'ip_address' => (string) ($printer['ip_address'] ?? ''),
                    'location' => (string) ($printer['location'] ?? ''),
                    'consumable_tickets_enabled' => (int) ($printer['consumable_tickets_enabled'] ?? 1),
                ];
                $result = app_sync_glpi_printer($syncConfig, $snmp, null, $db);
                $result['checks'] = array_merge($snmp['checks'] ?? [], $result['checks'] ?? []);
                $result['device'] = $snmp['device'] ?? [];
                $result['supplies'] = $snmp['supplies'] ?? [];
                $result['snmp_title'] = (string) ($snmp['title'] ?? 'Consulta SNMP');
                $result['snmp_summary'] = (string) ($snmp['summary'] ?? '');
            } else {
                $result = [
                    'success' => false,
                    'title' => (string) ($snmp['title'] ?? 'No se pudo leer la impresora por SNMP'),
                    'summary' => (string) ($snmp['summary'] ?? 'No se enviaron cambios a GLPI.'),
                    'serial' => $snmp['device']['serial'] ?? null,
                    'glpi_printer_id' => null,
                    'counter' => ['status' => 'not_attempted', 'reason' => 'SNMP no terminó correctamente; GLPI no fue consultado.'],
                    'consumables' => [],
                    'catalog' => [],
                    'writes' => [],
                    'checks' => $snmp['checks'] ?? [],
                    'device' => $snmp['device'] ?? [],
                    'supplies' => $snmp['supplies'] ?? [],
                ];
                if ((string) ($snmp['title'] ?? '') === 'Sin respuesta SNMP') {
                    $unreachableConfig = $syncConfigOverride ?? app_glpi_sync_config($db);
                    $unreachableAlert = app_glpi_process_unreachable_alert($db, $unreachableConfig, $printer, $snmp);
                    $result['unreachable_alert'] = $unreachableAlert;
                    $result['summary'] .= ' ' . (string) ($unreachableAlert['message'] ?? '');
                }
            }
        }

        $result['sync_at'] = date(DATE_ATOM);
        $result['trigger'] = in_array($trigger, ['manual', 'bulk', 'scheduled'], true) ? $trigger : 'manual';
        app_record_glpi_sync($db, $printerId, $result);
        return $result;
    } finally {
        app_glpi_sync_lock_release($lock);
    }
}

function app_validate_glpi_base_url(string $url): ?string
{
    // Backward-compatible public helper; this application uses REST V1 only.
    return app_validate_glpi_legacy_base_url($url);
}
