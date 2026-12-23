<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/integrations.php';

app_start_session();

try {
    $db = app_db();
} catch (Throwable $exception) {
    error_log('[SMNP Printer] ' . $exception->getMessage());
    http_response_code(500);
    echo '<!doctype html><html lang="es"><meta charset="utf-8"><title>Error de configuración</title>';
    echo '<body><h1>No se pudo iniciar SMNP Printer</h1><p>' . app_h($exception->getMessage()) . '</p>';
    echo '<p>La aplicación valida y aplica migraciones SQLite antes de mostrar cualquier pantalla. Revisa PDO_SQLITE, los permisos de storage y el error log de PHP/IIS. No elimines ni reemplaces printers.sqlite o storage/.application-key para intentar resolver un error de migración.</p></body></html>';
    exit;
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; img-src 'self' data:; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
header('Cache-Control: no-store, private');

$userCount = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
$setupRequired = $userCount === 0;
$action = (string) ($_POST['action'] ?? '');

// First-run setup: create the initial administrator account.
if ($setupRequired) {
    $errors = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create_admin') {
        app_verify_csrf();
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');

        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
            $errors[] = 'El usuario debe tener entre 3 y 64 caracteres: letras, números, punto, guion o guion bajo.';
        }
        if (strlen($password) < 12) {
            $errors[] = 'La contraseña debe tener al menos 12 caracteres.';
        }
        if (strlen($password) > 1024) {
            $errors[] = 'La contraseña es demasiado larga.';
        }
        if (!hash_equals($password, $confirm)) {
            $errors[] = 'Las contraseñas no coinciden.';
        }
        if (!app_password_algorithm_available()) {
            $errors[] = 'Esta instalación de PHP no tiene Argon2id habilitado. Activa soporte Argon2id en la compilación de PHP antes de crear la cuenta.';
        }

        if ($errors === []) {
            $now = gmdate('Y-m-d H:i:s');
            $statement = $db->prepare('INSERT INTO users (username, password_hash, created_at, updated_at) VALUES (:username, :password_hash, :created_at, :updated_at)');
            try {
                $statement->execute([
                    ':username' => $username,
                    ':password_hash' => password_hash($password, PASSWORD_ARGON2ID),
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int) $db->lastInsertId();
                $_SESSION['username'] = $username;
                $_SESSION['last_activity'] = time();
                app_flash('success', 'Cuenta administradora creada. Ya puedes registrar impresoras.');
                app_redirect('index.php');
            } catch (PDOException $exception) {
                error_log('[SMNP Printer] No se pudo crear el administrador: ' . $exception->getMessage());
                $errors[] = 'No fue posible crear la cuenta administradora.';
            }
        }
    }

    render_setup($errors);
    exit;
}

// Login and logout.
if (empty($_SESSION['user_id'])) {
    $errors = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'login') {
        app_verify_csrf();
        $lockedUntil = (int) ($_SESSION['login_locked_until'] ?? 0);
        if ($lockedUntil > time()) {
            $errors[] = 'Demasiados intentos. Espera unos minutos antes de volver a intentarlo.';
        } else {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $statement = $db->prepare('SELECT id, username, password_hash FROM users WHERE username = :username COLLATE NOCASE LIMIT 1');
            $statement->execute([':username' => $username]);
            $account = $statement->fetch();

            if (is_array($account) && password_verify($password, (string) $account['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int) $account['id'];
                $_SESSION['username'] = (string) $account['username'];
                $_SESSION['last_activity'] = time();
                unset($_SESSION['login_attempts'], $_SESSION['login_locked_until']);
                if (password_needs_rehash((string) $account['password_hash'], PASSWORD_ARGON2ID)) {
                    $update = $db->prepare('UPDATE users SET password_hash = :hash, updated_at = :updated_at WHERE id = :id');
                    $update->execute([
                        ':hash' => password_hash($password, PASSWORD_ARGON2ID),
                        ':updated_at' => gmdate('Y-m-d H:i:s'),
                        ':id' => (int) $account['id'],
                    ]);
                }
                app_redirect('index.php');
            }

            $attempts = (int) ($_SESSION['login_attempts'] ?? 0) + 1;
            $_SESSION['login_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['login_locked_until'] = time() + 300;
                $_SESSION['login_attempts'] = 0;
            }
            $errors[] = 'Usuario o contraseña incorrectos.';
        }
    }
    render_login($errors);
    exit;
}

app_require_login();

// All state-changing actions and diagnostics require POST and a valid CSRF token.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();

    if ($action === 'poll_glpi_bulk') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        try {
            $pollToken = strtolower(trim((string) ($_POST['poll_token'] ?? '')));
            $after = filter_var($_POST['after'] ?? 0, FILTER_VALIDATE_INT);
            if ($after === false || $after < 0) {
                throw new InvalidArgumentException('La posición de seguimiento solicitada no es válida.');
            }
            echo json_encode(
                app_glpi_bulk_sync_progress($db, $pollToken, $after),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
        } catch (Throwable $exception) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        exit;
    }

    if ($action === 'sync_glpi_bulk') {
        if (function_exists('set_time_limit')) {
            set_time_limit(1800);
        }
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            // Do not hold the PHP session mutex for the full network operation.
            // The browser polls committed progress through short independent requests.
            session_write_close();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        try {
            $pollToken = strtolower(trim((string) ($_POST['poll_token'] ?? '')));
            $result = app_run_glpi_bulk_sync($db, null, null, $pollToken);
            echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            http_response_code(500);
            echo json_encode(['success' => false, 'type' => 'error', 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        exit;
    }

    if ($action === 'diagnose_snmp' || $action === 'diagnose_glpi' || $action === 'sync_glpi') {
        header('Content-Type: application/json; charset=utf-8');
        if (function_exists('set_time_limit')) {
            set_time_limit($action === 'sync_glpi' ? 420 : 60);
        }
        try {
            if ($action === 'sync_glpi') {
                $printerId = filter_var($_POST['printer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($printerId === false || $printerId === null) {
                    throw new InvalidArgumentException('Selecciona una impresora válida para sincronizar.');
                }
                $statement = $db->prepare('SELECT * FROM printers WHERE id = :id AND enabled = 1');
                $statement->execute([':id' => $printerId]);
                $printer = $statement->fetch();
                if (!is_array($printer)) {
                    throw new InvalidArgumentException('La impresora no existe o está deshabilitada. Solo se sincronizan impresoras activas.');
                }

                // Manual, global and scheduled runs share the same V1 sync service.
                $syncTrigger = ($_POST['trigger'] ?? '') === 'bulk' ? 'bulk' : 'manual';
                $result = app_sync_registered_printer($db, $printer, $syncTrigger);
            } elseif ($action === 'diagnose_snmp') {
                $printerId = filter_var($_POST['printer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($printerId === false || $printerId === null) {
                    throw new InvalidArgumentException('Selecciona una impresora válida.');
                }
                $statement = $db->prepare('SELECT * FROM printers WHERE id = :id AND enabled = 1');
                $statement->execute([':id' => $printerId]);
                $printer = $statement->fetch();
                if (!is_array($printer) || !app_printer_is_enabled($printer)) {
                    throw new InvalidArgumentException('La impresora no existe o está deshabilitada. Actívala para ejecutar una prueba SNMP.');
                }
                $requestedProfileId = null;
                if (isset($_POST['profile_id']) && $_POST['profile_id'] !== '') {
                    $parsedProfileId = filter_var($_POST['profile_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($parsedProfileId === false) {
                        throw new InvalidArgumentException('El perfil SNMP seleccionado para la prueba no es válido.');
                    }
                    $requestedProfileId = (int) $parsedProfileId;
                }

                // An explicit profile is used for testing only; it is never assigned to the printer.
                $assignedProfileId = isset($printer['snmp_profile_id']) && (int) $printer['snmp_profile_id'] > 0
                    ? (int) $printer['snmp_profile_id']
                    : null;
                $savedConfig = $requestedProfileId !== null
                    ? app_snmp_profile($db, $requestedProfileId)
                    : app_snmp_profile_diagnostic_config($db, $assignedProfileId);
                if ($savedConfig === null) {
                    $result = [
                        'success' => false,
                        'title' => $requestedProfileId !== null ? 'Perfil SNMP no encontrado' : 'Impresora sin perfil SNMP',
                        'summary' => $requestedProfileId !== null
                            ? 'El perfil seleccionado para la prueba ya no existe.'
                            : 'Asigna un perfil SNMP a esta impresora desde su formulario de edición.',
                        'checks' => [app_diag_check('Perfil SNMP', 'error', 'No se ha seleccionado un perfil de conexión válido.')],
                        'device' => [],
                        'supplies' => [],
                    ];
                } else {
                    $result = app_diagnose_snmp($printer, $savedConfig);
                    if ($requestedProfileId !== null) {
                        $result['profile_test_override'] = true;
                        $result['profile_id'] = $requestedProfileId;
                        $result['profile_name'] = (string) ($savedConfig['name'] ?? '');

                        // When testing an alternate v1/v2c profile, compare its
                        // encrypted community with the printer's assigned profile.
                        // Only the match result is returned; neither plaintext nor
                        // ciphertext is ever added to the diagnostic payload.
                        if ($assignedProfileId !== null && $assignedProfileId !== $requestedProfileId) {
                            $assignedConfig = app_snmp_profile($db, $assignedProfileId);
                            if ($assignedConfig !== null) {
                                try {
                                    $communityMatch = app_snmp_profile_communities_match($savedConfig, $assignedConfig);
                                    if ($communityMatch !== null) {
                                        $result['profile_comparison'] = [
                                            'assigned_profile_id' => $assignedProfileId,
                                            'assigned_profile_name' => (string) ($assignedConfig['name'] ?? ''),
                                            'assigned_profile_version' => (string) ($assignedConfig['version'] ?? ''),
                                            'communities_match' => $communityMatch,
                                        ];
                                        $result['checks'][] = app_diag_check(
                                            'Comunidad comparada con el perfil asignado',
                                            $communityMatch ? 'ok' : 'warning',
                                            $communityMatch
                                                ? 'La comunidad del perfil probado coincide con la del perfil asignado a esta impresora. El valor no se muestra.'
                                                : 'La comunidad del perfil probado es diferente a la del perfil asignado. Revisa que ambas estén habilitadas y tengan permiso de solo lectura. Los valores no se muestran.'
                                        );
                                    }
                                } catch (Throwable) {
                                    $result['checks'][] = app_diag_check(
                                        'Comparación de comunidades',
                                        'warning',
                                        'No fue posible comparar las credenciales almacenadas de ambos perfiles. La prueba SNMP se completó sin revelar las credenciales.'
                                    );
                                }
                            }
                        }
                    }
                }
                app_record_diagnostic($db, 'snmp', (int) $printerId, $result);
            } else {
                $glpiSettings = app_integration_config($db)['glpi'];
                $savedConfig = [
                    'api_base' => $glpiSettings['api_base'],
                    'legacy_api_base' => $glpiSettings['legacy_api_base'],
                    'legacy_user_token_enc' => app_setting_get($db, 'glpi_legacy_user_token_enc'),
                    'legacy_app_token_enc' => app_setting_get($db, 'glpi_legacy_app_token_enc'),
                ];
                $result = app_diagnose_glpi($savedConfig);
                app_record_diagnostic($db, 'glpi', null, $result);
            }
            echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        } catch (Throwable $exception) {
            http_response_code($exception instanceof InvalidArgumentException ? 422 : 500);
            echo json_encode([
                'success' => false,
                'title' => $action === 'sync_glpi' ? 'No se pudo ejecutar la sincronización' : 'No se pudo ejecutar el diagnóstico',
                'summary' => $exception->getMessage(),
                'checks' => [],
                'device' => [],
                'supplies' => [],
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
    }

    if ($action === 'save_settings') {
        // Upgrade old dual-mode installations before validating the V1 values.
        $currentGlpi = app_integration_config($db)['glpi'];
        $legacyBaseInput = trim((string) ($_POST['glpi_legacy_api_base'] ?? ''));
        $storedLegacyBase = (string) $currentGlpi['legacy_api_base'];
        $legacyBase = $legacyBaseInput === ''
            ? $storedLegacyBase
            : app_validate_glpi_legacy_base_url($legacyBaseInput);
        $legacyUserToken = trim((string) ($_POST['glpi_legacy_user_token'] ?? ''));
        $legacyAppToken = trim((string) ($_POST['glpi_legacy_app_token'] ?? ''));
        $clearLegacyAppToken = isset($_POST['clear_glpi_legacy_app_token']) && !isset($_POST['clear_glpi_credentials']);
        $consumableAlertsEnabled = isset($_POST['glpi_consumable_alerts_enabled']) ? '1' : '0';
        $unreachableAlertsEnabled = isset($_POST['glpi_unreachable_alerts_enabled']) ? '1' : '0';
        $unreachableAlertThreshold = filter_var($_POST['glpi_unreachable_alert_threshold'] ?? '3', FILTER_VALIDATE_INT);
        $consumableAlertThreshold = filter_var($_POST['glpi_consumable_alert_threshold'] ?? '15', FILTER_VALIDATE_INT);
        $thresholdForRecoveryDefault = $consumableAlertThreshold !== false ? (int) $consumableAlertThreshold : 15;
        $defaultRecoveryThreshold = min(100, max($thresholdForRecoveryDefault + 10, 25));
        $consumableAlertRecoveryThreshold = filter_var(
            $_POST['glpi_consumable_alert_recovery_threshold'] ?? (string) $defaultRecoveryThreshold,
            FILTER_VALIDATE_INT
        );
        $errors = [];

        if ($consumableAlertThreshold === false || $consumableAlertThreshold < 1 || $consumableAlertThreshold > 99) {
            $errors[] = 'El umbral de alerta de consumibles debe ser un porcentaje entre 1 y 99.';
        }
        if ($consumableAlertRecoveryThreshold === false || $consumableAlertRecoveryThreshold < 1 || $consumableAlertRecoveryThreshold > 100) {
            $errors[] = 'El umbral de recuperación debe ser un porcentaje entre 1 y 100.';
        } elseif ($consumableAlertThreshold !== false
            && $consumableAlertRecoveryThreshold <= $consumableAlertThreshold) {
            $errors[] = 'El umbral de recuperación debe ser mayor que el umbral de alerta.';
        }
        if ($unreachableAlertThreshold === false || $unreachableAlertThreshold < 1 || $unreachableAlertThreshold > 20) {
            $errors[] = 'El número de intentos sin respuesta debe estar entre 1 y 20.';
        }
        if ($clearLegacyAppToken && $legacyAppToken !== '') {
            $errors[] = 'Para eliminar el App-Token, deja vacío el campo y marca la casilla correspondiente.';
        }
        if (strlen($legacyUserToken) > 2048 || strlen($legacyAppToken) > 2048) {
            $errors[] = 'Una de las credenciales GLPI supera la longitud permitida.';
        }
        if ($legacyBaseInput !== '' && $legacyBase === null) {
            $errors[] = 'La URL de API REST V1 no es válida. Usa /api.php/v1 o /apirest.php, según la ruta habilitada en tu servidor.';
        }
        if (($legacyUserToken !== '' || $legacyAppToken !== '') && ($legacyBase === null || $legacyBase === '')) {
            $errors[] = 'Configura la URL de API REST V1 antes de guardar sus tokens.';
        }

        if ($errors === []) {
            try {
                $hasStoredSecrets = app_setting_get($db, 'glpi_legacy_user_token_enc') !== ''
                    || app_setting_get($db, 'glpi_legacy_app_token_enc') !== ''
                    || (int) $db->query(<<<'SQL'
                        SELECT COUNT(*) FROM snmp_profiles
                        WHERE COALESCE(community_enc, '') <> ''
                           OR COALESCE(auth_passphrase_enc, '') <> ''
                           OR COALESCE(privacy_passphrase_enc, '') <> ''
                    SQL)->fetchColumn() > 0;
                $newSecretProvided = ($legacyUserToken !== '' || $legacyAppToken !== '') && !isset($_POST['clear_glpi_credentials']);
                $keyPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . '.application-key';
                if ($hasStoredSecrets && $newSecretProvided && !is_file($keyPath)) {
                    throw new RuntimeException('Falta storage/.application-key. Restaura la clave anterior antes de reemplazar credenciales.');
                }

                $encryptedLegacyUserToken = $legacyUserToken !== '' && !isset($_POST['clear_glpi_credentials']) ? app_encrypt_secret($legacyUserToken) : null;
                $encryptedLegacyAppToken = $legacyAppToken !== '' && !isset($_POST['clear_glpi_credentials']) ? app_encrypt_secret($legacyAppToken) : null;

                $db->beginTransaction();
                app_setting_set($db, 'glpi_legacy_api_base', (string) ($legacyBase ?? $storedLegacyBase));
                $autoEnabled = isset($_POST['glpi_auto_sync_enabled']) ? '1' : '0';
                $autoInterval = filter_var($_POST['glpi_auto_sync_interval'] ?? '60', FILTER_VALIDATE_INT);
                if ($autoInterval === false || !in_array($autoInterval, [15, 30, 60, 120, 240, 480, 1440], true)) {
                    throw new InvalidArgumentException('Selecciona un intervalo válido para la sincronización automática.');
                }
                app_setting_set($db, 'glpi_auto_sync_enabled', $autoEnabled);
                app_setting_set($db, 'glpi_auto_sync_interval', (string) $autoInterval);
                app_setting_set($db, 'glpi_cartridge_catalog_enabled', isset($_POST['glpi_cartridge_catalog_enabled']) ? '1' : '0');
                app_setting_set($db, 'glpi_cartridge_catalog_auto_create', isset($_POST['glpi_cartridge_catalog_auto_create']) ? '1' : '0');
                app_setting_set($db, 'glpi_consumable_alerts_enabled', $consumableAlertsEnabled);
                app_setting_set($db, 'glpi_consumable_alert_threshold', (string) $consumableAlertThreshold);
                app_setting_set($db, 'glpi_consumable_alert_recovery_threshold', (string) $consumableAlertRecoveryThreshold);
                app_setting_set($db, 'glpi_consumable_alert_urgency', '3');
                app_setting_set($db, 'glpi_unreachable_alerts_enabled', $unreachableAlertsEnabled);
                app_setting_set($db, 'glpi_unreachable_alert_threshold', (string) $unreachableAlertThreshold);
                $diagnosticBaselineId = (int) $db->query("SELECT COALESCE(MAX(id), 0) FROM diagnostic_runs WHERE diagnostic_type = 'glpi'")->fetchColumn();
                app_setting_set($db, 'glpi_config_diagnostic_baseline_id', (string) $diagnosticBaselineId);
                if ($encryptedLegacyUserToken !== null) {
                    app_setting_set($db, 'glpi_legacy_user_token_enc', $encryptedLegacyUserToken);
                }
                if ($encryptedLegacyAppToken !== null) {
                    app_setting_set($db, 'glpi_legacy_app_token_enc', $encryptedLegacyAppToken);
                }
                if ($clearLegacyAppToken) {
                    app_setting_delete($db, 'glpi_legacy_app_token_enc');
                }
                if (isset($_POST['clear_glpi_credentials'])) {
                    app_setting_delete($db, 'glpi_legacy_user_token_enc');
                    app_setting_delete($db, 'glpi_legacy_app_token_enc');
                }
                $db->commit();
                unset($legacyUserToken, $legacyAppToken, $encryptedLegacyUserToken, $encryptedLegacyAppToken);
                app_flash('success', 'Configuración de GLPI REST API V1 guardada. Las credenciales se almacenan cifradas.');
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log('[SMNP Printer] Error guardando GLPI: ' . $exception->getMessage());
                app_flash('error', 'No se pudo guardar la configuración de GLPI. Verifica OpenSSL/Sodium y los permisos de storage.');
            }
        } else {
            app_flash('error', implode(' ', $errors));
        }
        app_redirect('index.php?view=settings');
    }

    if ($action === 'save_snmp_profile') {
        $profileId = filter_var($_POST['profile_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $name = trim((string) ($_POST['profile_name'] ?? ''));
        $version = (string) ($_POST['profile_version'] ?? '2c');
        $port = filter_var($_POST['profile_port'] ?? '161', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $timeout = filter_var($_POST['profile_timeout'] ?? '2', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 30]]);
        $retries = filter_var($_POST['profile_retries'] ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 5]]);
        $itilCategoryId = filter_var(
            $_POST['profile_itilcategories_id'] ?? '0',
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 2147483647]]
        );
        $community = trim((string) ($_POST['profile_community'] ?? ''));
        $securityName = trim((string) ($_POST['profile_security_name'] ?? ''));
        $securityLevel = (string) ($_POST['profile_security_level'] ?? 'noAuthNoPriv');
        $authProtocol = (string) ($_POST['profile_auth_protocol'] ?? 'SHA');
        $authPassphrase = (string) ($_POST['profile_auth_passphrase'] ?? '');
        $privacyProtocol = (string) ($_POST['profile_privacy_protocol'] ?? 'AES');
        $privacyPassphrase = (string) ($_POST['profile_privacy_passphrase'] ?? '');
        $contextName = (string) ($_POST['profile_context_name'] ?? '');
        $contextEngineId = strtoupper(trim((string) ($_POST['profile_context_engine_id'] ?? '')));
        if (str_starts_with($contextEngineId, '0X')) {
            $contextEngineId = substr($contextEngineId, 2);
        }
        $errors = [];
        $existing = ($profileId !== false && $profileId !== null) ? app_snmp_profile($db, (int) $profileId) : null;

        if (array_key_exists('profile_id', $_POST) && ($profileId === false || $profileId === null)) {
            $errors[] = 'El identificador del perfil SNMP que intentas editar no es válido.';
        } elseif ($profileId !== false && $profileId !== null && $existing === null) {
            $errors[] = 'El perfil SNMP que intentas editar ya no existe.';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > 80) {
            $errors[] = 'El nombre del perfil es obligatorio y debe tener como máximo 80 caracteres.';
        }
        if (!in_array($version, ['1', '2c', '3'], true)) {
            $errors[] = 'Selecciona SNMP v1, v2c o v3.';
        }
        if ($port === false || $timeout === false || $retries === false) {
            $errors[] = 'Puerto, timeout o reintentos fuera del rango permitido.';
        }
        if ($itilCategoryId === false) {
            $errors[] = 'El ID de categoría ITIL debe ser un número entero entre 0 y 2147483647.';
        }
        if (strlen($community) > 255) {
            $errors[] = 'La comunidad SNMP no puede superar 255 bytes.';
        }
        if (strlen($securityName) > 32) {
            $errors[] = 'El usuario SNMPv3 no puede superar 32 bytes.';
        }
        if (strlen($authPassphrase) > 1024 || strlen($privacyPassphrase) > 1024) {
            $errors[] = 'Las frases SNMPv3 no pueden superar 1024 bytes.';
        }
        if (strlen($contextName) > 255 || strlen($contextEngineId) > 64) {
            $errors[] = 'El contexto SNMPv3 no puede superar 255 bytes y el Engine ID no puede superar 64 caracteres.';
        }
        if ($version === '1' || $version === '2c') {
            if ($community === '' && (!$existing || empty($existing['community_enc']))) {
                $errors[] = 'Configura la comunidad de solo lectura para este perfil.';
            }
        } else {
            if ($securityName === '') {
                $errors[] = 'SNMPv3 requiere un nombre de seguridad (usuario).';
            }
            if (preg_match('/[\\x00-\\x1F\\x7F]/', $securityName) === 1) {
                $errors[] = 'El usuario SNMPv3 contiene caracteres de control no permitidos.';
            }
            if (preg_match('/[\\x00-\\x1F\\x7F]/', $contextName . $contextEngineId) === 1) {
                $errors[] = 'El contexto SNMPv3 contiene caracteres de control no permitidos.';
            }
            if ($contextEngineId !== '' && preg_match('/^(?:[A-F0-9]{2})+$/', $contextEngineId) !== 1) {
                $errors[] = 'El Context Engine ID debe expresarse en hexadecimal, con pares de caracteres y sin separadores.';
            }
            if (!in_array($securityLevel, ['noAuthNoPriv', 'authNoPriv', 'authPriv'], true)) {
                $errors[] = 'Selecciona un nivel de seguridad SNMPv3 válido.';
            }
            if (in_array($securityLevel, ['authNoPriv', 'authPriv'], true)) {
                if (!in_array($authProtocol, ['MD5', 'SHA', 'SHA256', 'SHA512'], true)) {
                    $errors[] = 'Selecciona un protocolo de autenticación compatible.';
                }
                if ($authPassphrase === '' && (!$existing || empty($existing['auth_passphrase_enc']))) {
                    $errors[] = 'Este nivel de seguridad requiere una contraseña de autenticación.';
                } elseif ($authPassphrase !== '' && strlen($authPassphrase) < 8) {
                    $errors[] = 'La contraseña de autenticación SNMPv3 debe tener al menos 8 caracteres.';
                }
            }
            if ($securityLevel === 'authPriv') {
                if (!in_array($privacyProtocol, ['DES', 'AES', 'AES128', 'AES192', 'AES192C', 'AES256', 'AES256C'], true)) {
                    $errors[] = 'Selecciona un protocolo de privacidad válido.';
                }
                if ($privacyPassphrase === '' && (!$existing || empty($existing['privacy_passphrase_enc']))) {
                    $errors[] = 'El nivel authPriv requiere una contraseña de privacidad.';
                } elseif ($privacyPassphrase !== '' && strlen($privacyPassphrase) < 8) {
                    $errors[] = 'La contraseña de privacidad SNMPv3 debe tener al menos 8 caracteres.';
                }
            }
        }

        if ($errors === []) {
            try {
                $storedSecretsExist = (int) $db->query(<<<'SQL'
                        SELECT COUNT(*) FROM snmp_profiles
                        WHERE COALESCE(community_enc, '') <> ''
                           OR COALESCE(auth_passphrase_enc, '') <> ''
                           OR COALESCE(privacy_passphrase_enc, '') <> ''
                    SQL)->fetchColumn() > 0;
                $newSecretProvided = $community !== '' || $authPassphrase !== '' || $privacyPassphrase !== '';
                $keyPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . '.application-key';
                if ($storedSecretsExist && $newSecretProvided && !is_file($keyPath)) {
                    throw new RuntimeException('Falta storage/.application-key. Restaura la clave original antes de reemplazar secretos.');
                }

                $communityEnc = $community !== '' ? app_encrypt_secret($community) : ($existing['community_enc'] ?? null);
                $authPassphraseEnc = $authPassphrase !== '' ? app_encrypt_secret($authPassphrase) : ($existing['auth_passphrase_enc'] ?? null);
                $privacyPassphraseEnc = $privacyPassphrase !== '' ? app_encrypt_secret($privacyPassphrase) : ($existing['privacy_passphrase_enc'] ?? null);
                $now = gmdate('Y-m-d H:i:s');
                if ($existing) {
                    $statement = $db->prepare(<<<'SQL'
                        UPDATE snmp_profiles SET
                            name = :name, version = :version, port = :port, timeout = :timeout, retries = :retries,
                            community_enc = :community_enc, security_name = :security_name, security_level = :security_level,
                            auth_protocol = :auth_protocol, auth_passphrase_enc = :auth_passphrase_enc,
                            privacy_protocol = :privacy_protocol, privacy_passphrase_enc = :privacy_passphrase_enc,
                            context_name = :context_name, context_engine_id = :context_engine_id,
                            itilcategories_id = :itilcategories_id, updated_at = :updated_at
                        WHERE id = :id
                    SQL);
                    $statement->execute([
                        ':name' => $name, ':version' => $version, ':port' => $port, ':timeout' => $timeout, ':retries' => $retries,
                        ':community_enc' => $version === '3' ? null : $communityEnc,
                        ':security_name' => $version === '3' ? $securityName : null,
                        ':security_level' => $version === '3' ? $securityLevel : null,
                        ':auth_protocol' => $version === '3' && $securityLevel !== 'noAuthNoPriv' ? $authProtocol : null,
                        ':auth_passphrase_enc' => $version === '3' && $securityLevel !== 'noAuthNoPriv' ? $authPassphraseEnc : null,
                        ':privacy_protocol' => $version === '3' && $securityLevel === 'authPriv' ? $privacyProtocol : null,
                        ':privacy_passphrase_enc' => $version === '3' && $securityLevel === 'authPriv' ? $privacyPassphraseEnc : null,
                        ':context_name' => $version === '3' ? $contextName : null,
                        ':context_engine_id' => $version === '3' && $contextEngineId !== '' ? $contextEngineId : null,
                        ':itilcategories_id' => (int) $itilCategoryId,
                        ':updated_at' => $now, ':id' => (int) $profileId,
                    ]);
                    app_flash('success', 'Perfil SNMP actualizado. Las impresoras asignadas utilizarán la configuración nueva.');
                } else {
                    $statement = $db->prepare(<<<'SQL'
                        INSERT INTO snmp_profiles (
                            name, version, port, timeout, retries, community_enc, security_name, security_level,
                            auth_protocol, auth_passphrase_enc, privacy_protocol, privacy_passphrase_enc,
                            context_name, context_engine_id, itilcategories_id, created_at, updated_at
                        ) VALUES (
                            :name, :version, :port, :timeout, :retries, :community_enc, :security_name, :security_level,
                            :auth_protocol, :auth_passphrase_enc, :privacy_protocol, :privacy_passphrase_enc,
                            :context_name, :context_engine_id, :itilcategories_id, :created_at, :updated_at
                        )
                    SQL);
                    $statement->execute([
                        ':name' => $name, ':version' => $version, ':port' => $port, ':timeout' => $timeout, ':retries' => $retries,
                        ':community_enc' => $version === '3' ? null : $communityEnc,
                        ':security_name' => $version === '3' ? $securityName : null,
                        ':security_level' => $version === '3' ? $securityLevel : null,
                        ':auth_protocol' => $version === '3' && $securityLevel !== 'noAuthNoPriv' ? $authProtocol : null,
                        ':auth_passphrase_enc' => $version === '3' && $securityLevel !== 'noAuthNoPriv' ? $authPassphraseEnc : null,
                        ':privacy_protocol' => $version === '3' && $securityLevel === 'authPriv' ? $privacyProtocol : null,
                        ':privacy_passphrase_enc' => $version === '3' && $securityLevel === 'authPriv' ? $privacyPassphraseEnc : null,
                        ':context_name' => $version === '3' ? $contextName : null,
                        ':context_engine_id' => $version === '3' && $contextEngineId !== '' ? $contextEngineId : null,
                        ':itilcategories_id' => (int) $itilCategoryId,
                        ':created_at' => $now, ':updated_at' => $now,
                    ]);
                    app_flash('success', 'Perfil SNMP creado. Ahora puedes asignarlo a una o varias impresoras.');
                }
                unset($community, $authPassphrase, $privacyPassphrase, $communityEnc, $authPassphraseEnc, $privacyPassphraseEnc);
            } catch (Throwable $exception) {
                error_log('[SMNP Printer] Error guardando perfil SNMP: ' . $exception->getMessage());
                $message = str_contains(strtolower($exception->getMessage()), 'unique')
                    ? 'Ya existe un perfil con ese nombre.'
                    : 'No se pudo guardar el perfil SNMP. Verifica los datos y los permisos de storage.';
                app_flash('error', $message);
            }
        } else {
            app_flash('error', implode(' ', $errors));
        }
        $editQuery = ($profileId !== false && $profileId !== null) ? '&edit_snmp_profile=' . (int) $profileId : '';
        app_redirect('index.php?view=settings' . $editQuery . '#snmp-profile-form');
    }

    if ($action === 'delete_snmp_profile') {
        $profileId = filter_var($_POST['profile_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($profileId === false || $profileId === null) {
            app_flash('error', 'Identificador de perfil no válido.');
        } else {
            $used = $db->prepare('SELECT COUNT(*) FROM printers WHERE snmp_profile_id = :id');
            $used->execute([':id' => $profileId]);
            if ((int) $used->fetchColumn() > 0) {
                app_flash('error', 'No puedes eliminar este perfil porque está asignado a una o más impresoras. Asigna otro perfil primero.');
            } else {
                $delete = $db->prepare('DELETE FROM snmp_profiles WHERE id = :id');
                $delete->execute([':id' => $profileId]);
                app_flash($delete->rowCount() > 0 ? 'success' : 'warning', $delete->rowCount() > 0 ? 'Perfil SNMP eliminado.' : 'El perfil ya no existía.');
            }
        }
        app_redirect('index.php?view=settings#snmp-profiles');
    }

    if ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        app_flash('success', 'Sesión cerrada.');
        app_redirect('index.php');
    }

    if ($action === 'save_printer') {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $name = trim((string) ($_POST['name'] ?? ''));
        $ipAddress = app_normalize_ip((string) ($_POST['ip_address'] ?? ''));
        $location = trim((string) ($_POST['location'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $profileId = filter_var($_POST['snmp_profile_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $enabled = isset($_POST['enabled']) ? 1 : 0;
        $errors = [];

        if ($name === '' || mb_strlen($name, 'UTF-8') > 120) {
            $errors[] = 'El nombre es obligatorio y no debe superar 120 caracteres.';
        }
        if ($ipAddress === null) {
            $errors[] = 'La dirección debe ser una IP IPv4 o IPv6 válida.';
        }
        if (mb_strlen($location, 'UTF-8') > 120) {
            $errors[] = 'La ubicación no debe superar 120 caracteres.';
        }
        if (mb_strlen($notes, 'UTF-8') > 1000) {
            $errors[] = 'Las observaciones no deben superar 1,000 caracteres.';
        }
        if ($profileId !== false && $profileId !== null && app_snmp_profile($db, (int) $profileId) === null) {
            $errors[] = 'El perfil SNMP seleccionado no existe.';
        }
        if ($profileId === false) {
            $errors[] = 'Selecciona un perfil SNMP válido.';
        }

        if ($errors !== []) {
            app_flash('error', implode(' ', $errors));
            app_redirect($id ? 'index.php?edit=' . $id : 'index.php');
        }

        $now = gmdate('Y-m-d H:i:s');
        try {
            if ($id !== false && $id !== null) {
                $exists = $db->prepare('SELECT id FROM printers WHERE id = :id');
                $exists->execute([':id' => $id]);
                if (!$exists->fetch()) {
                    app_flash('error', 'La impresora que intentas editar ya no existe.');
                    app_redirect('index.php');
                }
                $statement = $db->prepare(<<<'SQL'
                    UPDATE printers
                    SET name = :name, ip_address = :ip_address, location = :location,
                        notes = :notes, enabled = :enabled, snmp_profile_id = :snmp_profile_id, updated_at = :updated_at
                    WHERE id = :id
                SQL);
                $statement->execute([
                    ':name' => $name,
                    ':ip_address' => $ipAddress,
                    ':location' => $location !== '' ? $location : null,
                    ':notes' => $notes !== '' ? $notes : null,
                    ':enabled' => $enabled,
                    ':snmp_profile_id' => $profileId !== null ? (int) $profileId : null,
                    ':updated_at' => $now,
                    ':id' => $id,
                ]);
                app_flash('success', 'Impresora actualizada correctamente.');
            } else {
                $statement = $db->prepare(<<<'SQL'
                    INSERT INTO printers (name, ip_address, location, notes, enabled, snmp_profile_id, created_at, updated_at)
                    VALUES (:name, :ip_address, :location, :notes, :enabled, :snmp_profile_id, :created_at, :updated_at)
                SQL);
                $statement->execute([
                    ':name' => $name,
                    ':ip_address' => $ipAddress,
                    ':location' => $location !== '' ? $location : null,
                    ':notes' => $notes !== '' ? $notes : null,
                    ':enabled' => $enabled,
                    ':snmp_profile_id' => $profileId !== null ? (int) $profileId : null,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
                app_flash('success', 'Impresora registrada correctamente.');
            }
            app_redirect('index.php');
        } catch (PDOException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                app_flash('error', 'Esa dirección IP ya está registrada en otra impresora.');
            } else {
                error_log('[SMNP Printer] Error al guardar impresora: ' . $exception->getMessage());
                app_flash('error', 'No fue posible guardar la impresora. Revisa el registro de errores del servidor.');
            }
            app_redirect($id ? 'index.php?edit=' . $id : 'index.php');
        }
    }

    if ($action === 'delete_printer') {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || $id === null) {
            app_flash('error', 'Identificador de impresora no válido.');
        } else {
            $statement = $db->prepare('DELETE FROM printers WHERE id = :id');
            $statement->execute([':id' => $id]);
            app_flash($statement->rowCount() > 0 ? 'success' : 'warning', $statement->rowCount() > 0 ? 'Impresora eliminada.' : 'La impresora ya no existía.');
        }
        app_redirect('index.php');
    }

    if ($action === 'set_consumable_tickets') {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $enabledValue = (string) ($_POST['enabled'] ?? '0');
        if ($id === false || $id === null || !in_array($enabledValue, ['0', '1'], true)) {
            app_flash('error', 'La preferencia de tickets por consumibles no es válida.');
        } else {
            $statement = $db->prepare(<<<'SQL'
                UPDATE printers
                SET consumable_tickets_enabled = :enabled, updated_at = :updated_at
                WHERE id = :id
            SQL);
            $statement->execute([
                ':enabled' => (int) $enabledValue,
                ':updated_at' => gmdate('Y-m-d H:i:s'),
                ':id' => $id,
            ]);
            app_flash($statement->rowCount() > 0 ? 'success' : 'warning',
                $enabledValue === '1'
                    ? 'Tickets automáticos por consumibles activados para la impresora.'
                    : 'Tickets automáticos por consumibles desactivados para la impresora.');
        }
        app_redirect('index.php');
    }

    if ($action === 'toggle_printer') {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false && $id !== null) {
            $statement = $db->prepare('UPDATE printers SET enabled = CASE enabled WHEN 1 THEN 0 ELSE 1 END, updated_at = :updated_at WHERE id = :id');
            $statement->execute([':updated_at' => gmdate('Y-m-d H:i:s'), ':id' => $id]);
            app_flash('success', 'Estado de la impresora actualizado.');
        } else {
            app_flash('error', 'Identificador de impresora no válido.');
        }
        app_redirect('index.php');
    }

    if ($action === 'change_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['new_password_confirm'] ?? '');
        $statement = $db->prepare('SELECT password_hash FROM users WHERE id = :id');
        $statement->execute([':id' => (int) $_SESSION['user_id']]);
        $account = $statement->fetch();
        if (!is_array($account) || !password_verify($current, (string) $account['password_hash'])) {
            app_flash('error', 'La contraseña actual es incorrecta.');
        } elseif (strlen($new) < 12 || strlen($new) > 1024) {
            app_flash('error', 'La nueva contraseña debe tener entre 12 y 1,024 caracteres.');
        } elseif (!hash_equals($new, $confirm)) {
            app_flash('error', 'La confirmación de la nueva contraseña no coincide.');
        } else {
            $update = $db->prepare('UPDATE users SET password_hash = :hash, updated_at = :updated_at WHERE id = :id');
            $update->execute([
                ':hash' => password_hash($new, PASSWORD_ARGON2ID),
                ':updated_at' => gmdate('Y-m-d H:i:s'),
                ':id' => (int) $_SESSION['user_id'],
            ]);
            app_flash('success', 'Contraseña actualizada.');
        }
        app_redirect('index.php?view=password');
    }
}

// Read-only views.
$view = (string) ($_GET['view'] ?? 'printers');
$editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$editing = null;
if ($editId !== false && $editId !== null) {
    $statement = $db->prepare('SELECT * FROM printers WHERE id = :id');
    $statement->execute([':id' => $editId]);
    $editing = $statement->fetch() ?: null;
}
$editSnmpProfileId = filter_var($_GET['edit_snmp_profile'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$editingSnmpProfile = ($editSnmpProfileId !== false && $editSnmpProfileId !== null)
    ? app_snmp_profile($db, (int) $editSnmpProfileId)
    : null;

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? 'all');
$sql = 'SELECT p.*, sp.name AS snmp_profile_name, sp.version AS snmp_profile_version FROM printers p LEFT JOIN snmp_profiles sp ON sp.id = p.snmp_profile_id WHERE 1 = 1';
$params = [];
if ($search !== '') {
    $sql .= " AND (p.name LIKE :search_name ESCAPE '\\' OR p.ip_address LIKE :search_ip ESCAPE '\\' OR p.location LIKE :search_location ESCAPE '\\')";
    $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
    $params[':search_name'] = '%' . $escapedSearch . '%';
    $params[':search_ip'] = '%' . $escapedSearch . '%';
    $params[':search_location'] = '%' . $escapedSearch . '%';
}
if ($statusFilter === 'enabled') {
    $sql .= ' AND p.enabled = 1';
} elseif ($statusFilter === 'disabled') {
    $sql .= ' AND p.enabled = 0';
}
$sql .= ' ORDER BY p.enabled DESC, p.name COLLATE NOCASE ASC';
$listStatement = $db->prepare($sql);
$listStatement->execute($params);
$printers = $listStatement->fetchAll();
$totalPrinters = (int) $db->query('SELECT COUNT(*) FROM printers')->fetchColumn();
$enabledPrinters = (int) $db->query('SELECT COUNT(*) FROM printers WHERE enabled = 1')->fetchColumn();
$disabledPrinters = $totalPrinters - $enabledPrinters;
$diagnosticPrinters = $db->query('SELECT p.id, p.name, p.ip_address, p.enabled, p.snmp_profile_id, sp.name AS snmp_profile_name, sp.version AS snmp_profile_version FROM printers p LEFT JOIN snmp_profiles sp ON sp.id = p.snmp_profile_id ORDER BY p.enabled DESC, p.name COLLATE NOCASE')->fetchAll();
$snmpProfiles = app_snmp_profiles($db);

render_dashboard($db, $printers, $editing, $search, $statusFilter, $totalPrinters, $enabledPrinters, $disabledPrinters, $view, $diagnosticPrinters, $snmpProfiles, $editingSnmpProfile);

function render_setup(array $errors): void
{
    $token = app_csrf_token();
    page_start('Configuración inicial');
    ?>
    <main class="auth-wrap">
      <div class="auth-tools"><?php render_theme_picker(); ?></div>
      <section class="auth-card">
        <div class="brand-mark">SM</div>
        <p class="eyebrow">Configuración inicial</p>
        <h1>Crear administrador</h1>
        <p class="muted">Crea la cuenta que protegerá el catálogo de impresoras y sus direcciones IP.</p>
        <?php render_errors($errors); ?>
        <form method="post" action="index.php" autocomplete="off">
          <input type="hidden" name="_csrf" value="<?= app_h($token) ?>">
          <input type="hidden" name="action" value="create_admin">
          <label>Usuario
            <input name="username" required minlength="3" maxlength="64" pattern="[A-Za-z0-9._-]{3,64}" autocomplete="username" autofocus>
          </label>
          <label>Contraseña
            <input type="password" name="password" required minlength="12" maxlength="1024" autocomplete="new-password">
            <small>Mínimo 12 caracteres. Se almacena con Argon2id.</small>
          </label>
          <label>Confirmar contraseña
            <input type="password" name="password_confirm" required minlength="12" maxlength="1024" autocomplete="new-password">
          </label>
          <button class="button primary full" type="submit"><?= ui_icon('user-plus') ?>Crear cuenta</button>
        </form>
      </section>
    </main>
    <?php
    page_end();
}

function render_login(array $errors): void
{
    $token = app_csrf_token();
    page_start('Iniciar sesión');
    ?>
    <main class="auth-wrap">
      <div class="auth-tools"><?php render_theme_picker(); ?></div>
      <section class="auth-card">
        <div class="brand-mark">SM</div>
        <p class="eyebrow">Administración local</p>
        <h1>SMNP Printer</h1>
        <p class="muted">Inicia sesión para administrar las impresoras que consultará el recolector.</p>
        <?php render_errors($errors); ?>
        <?php $flash = app_take_flash(); if ($flash): ?><div class="alert <?= app_h($flash['type']) ?>"><?= app_h($flash['message']) ?></div><?php endif; ?>
        <form method="post" action="index.php" autocomplete="on">
          <input type="hidden" name="_csrf" value="<?= app_h($token) ?>">
          <input type="hidden" name="action" value="login">
          <label>Usuario
            <input name="username" required maxlength="64" autocomplete="username" autofocus>
          </label>
          <label>Contraseña
            <input type="password" name="password" required maxlength="1024" autocomplete="current-password">
          </label>
          <button class="button primary full" type="submit"><?= ui_icon('log-in') ?>Iniciar sesión</button>
        </form>
      </section>
    </main>
    <?php
    page_end();
}

function render_dashboard(PDO $db, array $printers, ?array $editing, string $search, string $statusFilter, int $total, int $enabled, int $disabled, string $view, array $diagnosticPrinters, array $snmpProfiles, ?array $editingSnmpProfile): void
{
    $token = app_csrf_token();
    $integrationConfig = app_integration_config($db);
    $glpi = $integrationConfig['glpi'];
    $lastSnmpDiagnostic = app_latest_diagnostic($db, 'snmp');
    $lastGlpiDiagnostic = app_latest_diagnostic($db, 'glpi');
    $glpiDiagnosticBaselineId = (int) app_setting_get($db, 'glpi_config_diagnostic_baseline_id', '0');
    if ($lastGlpiDiagnostic !== null && (
        (string) ($lastGlpiDiagnostic['result']['api_mode'] ?? '') !== 'legacy_v1'
        || (int) ($lastGlpiDiagnostic['id'] ?? 0) <= $glpiDiagnosticBaselineId
    )) {
        // Old V3 diagnostics or diagnostics predating a config change are not valid for V1.
        $lastGlpiDiagnostic = null;
    }
    $glpiHasUrl = trim((string) $integrationConfig['glpi']['api_base']) !== '';
    $glpiHasUserToken = !empty($integrationConfig['glpi']['legacy_user_token_configured']);
    $glpiConfigured = $glpiHasUrl && $glpiHasUserToken;
    if (!$glpiHasUrl) {
        $glpiConnectionLabel = 'Falta URL';
        $glpiConnectionClass = 'inactive';
    } elseif (!$glpiHasUserToken) {
        $glpiConnectionLabel = 'Falta User Token';
        $glpiConnectionClass = 'inactive';
    } elseif ($lastGlpiDiagnostic === null) {
        $glpiConnectionLabel = 'Sin probar';
        $glpiConnectionClass = 'neutral';
    } elseif (!empty($lastGlpiDiagnostic['success'])) {
        $glpiConnectionLabel = 'Conectado';
        $glpiConnectionClass = 'active';
    } else {
        $glpiConnectionLabel = 'Revisar conexión';
        $glpiConnectionClass = 'inactive';
    }
    $bulkSyncTargets = [];
    foreach ($diagnosticPrinters as $syncPrinter) {
        if ((int) ($syncPrinter['enabled'] ?? 0) === 1) {
            $bulkSyncTargets[] = [
                'id' => (int) $syncPrinter['id'],
                'name' => (string) $syncPrinter['name'],
                'ip' => (string) $syncPrinter['ip_address'],
            ];
        }
    }
    $bulkSyncTargetsJson = json_encode($bulkSyncTargets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    if (!is_string($bulkSyncTargetsJson)) {
        $bulkSyncTargetsJson = '[]';
    }
    $flash = app_take_flash();
    page_start('Impresoras');
    ?>
    <div class="shell">
      <header class="topbar">
        <div class="brand" aria-label="SMNP Printer"><span class="brand-mark small">SM</span><span><strong>SMNP Printer</strong><small>Catálogo de impresoras</small></span></div>
        <div class="top-actions">
          <?php render_theme_picker(); ?>
          <a class="button ghost" href="index.php" title="Ir al catálogo principal"><?= ui_icon('home') ?>Inicio</a>
          <a class="button ghost" href="index.php?view=settings"><?= ui_icon('settings') ?>Configuración</a>
          <button class="button secondary" type="button" data-open-diagnostics><?= ui_icon('activity') ?>Diagnósticos</button>
          <span class="user-chip"><?= ui_icon('user', 'user-chip-icon') ?><span><?= app_h((string) ($_SESSION['username'] ?? '')) ?></span></span>
          <a class="button ghost" href="index.php?view=password"><?= ui_icon('key') ?>Contraseña</a>
          <form method="post" action="index.php" class="inline-form">
            <input type="hidden" name="_csrf" value="<?= app_h($token) ?>">
            <input type="hidden" name="action" value="logout">
            <button class="button ghost" type="submit"><?= ui_icon('log-out') ?>Cerrar sesión</button>
          </form>
        </div>
      </header>

      <?php if ($flash): ?><div class="alert <?= app_h($flash['type']) ?>"><?= app_h($flash['message']) ?></div><?php endif; ?>

      <?php if ($view === 'settings'): ?>
        <?php render_settings_page($db, $token, $integrationConfig, $lastSnmpDiagnostic, $lastGlpiDiagnostic, $snmpProfiles, $editingSnmpProfile); ?>
      <?php elseif ($view === 'password'): ?>
        <section class="panel narrow-panel">
          <div class="panel-heading"><div><p class="eyebrow">Seguridad</p><h1>Cambiar contraseña</h1></div><a class="button ghost" href="index.php"><?= ui_icon('arrow-left') ?>Volver</a></div>
          <form method="post" action="index.php" class="stack-form">
            <input type="hidden" name="_csrf" value="<?= app_h($token) ?>">
            <input type="hidden" name="action" value="change_password">
            <label>Contraseña actual<input type="password" name="current_password" required autocomplete="current-password"></label>
            <label>Nueva contraseña<input type="password" name="new_password" required minlength="12" maxlength="1024" autocomplete="new-password"><small>Mínimo 12 caracteres.</small></label>
            <label>Confirmar nueva contraseña<input type="password" name="new_password_confirm" required minlength="12" maxlength="1024" autocomplete="new-password"></label>
            <button class="button primary" type="submit"><?= ui_icon('save') ?>Actualizar contraseña</button>
          </form>
        </section>
      <?php else: ?>
        <section class="page-heading">
          <div><p class="eyebrow">Red local · Inventario</p><h1>Impresoras registradas</h1><p class="muted">Administra las direcciones IP que consultará el recolector SNMP.</p></div>
          <a class="button primary" href="index.php#printer-form"><?= ui_icon('printer-plus') ?>Agregar impresora</a>
        </section>

        <section class="stats-grid">
          <article class="stat-card"><span>Total registradas</span><strong><?= $total ?></strong></article>
          <article class="stat-card"><span>Activas para consulta</span><strong class="green-text"><?= $enabled ?></strong></article>
          <article class="stat-card"><span>Deshabilitadas</span><strong class="muted-text"><?= $disabled ?></strong></article>
        </section>

        <div class="content-grid">
          <section class="panel form-panel" id="printer-form">
            <div class="panel-heading"><div><p class="eyebrow">Configuración</p><h2><?= $editing ? 'Editar impresora' : 'Nueva impresora' ?></h2></div><?php if ($editing): ?><a class="text-link" href="index.php"><?= ui_icon('arrow-left') ?>Cancelar edición</a><?php endif; ?></div>
            <form method="post" action="index.php" class="stack-form">
              <input type="hidden" name="_csrf" value="<?= app_h($token) ?>">
              <input type="hidden" name="action" value="save_printer">
              <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
              <label>Nombre de la impresora
                <input name="name" required maxlength="120" placeholder="Ej. HP LaserJet - CEDIS Norte" value="<?= app_h($editing['name'] ?? '') ?>">
              </label>
              <label>Dirección IP
                <input name="ip_address" required maxlength="45" inputmode="decimal" placeholder="192.168.10.45" value="<?= app_h($editing['ip_address'] ?? '') ?>">
                <small>Se aceptan direcciones IPv4 e IPv6. Cada IP solo puede registrarse una vez.</small>
              </label>
              <label>Perfil SNMP para esta impresora
                <select name="snmp_profile_id" required <?= $snmpProfiles === [] ? 'disabled' : '' ?>>
                  <option value="">Selecciona un perfil SNMP</option>
                  <?php foreach ($snmpProfiles as $profile): ?>
                    <option value="<?= (int) $profile['id'] ?>" <?= (int) ($editing['snmp_profile_id'] ?? 0) === (int) $profile['id'] ? 'selected' : '' ?>><?= app_h($profile['name']) ?> · v<?= app_h($profile['version']) ?></option>
                  <?php endforeach; ?>
                </select>
                <?php if ($snmpProfiles === []): ?><small>No hay perfiles. <a href="index.php?view=settings#snmp-profiles">Crea primero un perfil SNMP</a>.</small><?php else: ?><small>El perfil determina versión, comunidad o credenciales SNMPv3 para esta IP.</small><?php endif; ?>
              </label>
              <label>Ubicación / sucursal
                <input name="location" maxlength="120" placeholder="Ej. CEDIS Hermosillo" value="<?= app_h($editing['location'] ?? '') ?>">
              </label>
              <label>Observaciones
                <textarea name="notes" rows="3" maxlength="1000" placeholder="Marca, modelo, responsable u otra referencia..."><?= app_h($editing['notes'] ?? '') ?></textarea>
              </label>
              <label class="check-row"><input type="checkbox" name="enabled" value="1" <?= !isset($editing['enabled']) || (int) $editing['enabled'] === 1 ? 'checked' : '' ?>> Incluir en las consultas del recolector</label>
              <button class="button primary full" type="submit" <?= $snmpProfiles === [] ? 'disabled' : '' ?>><?= $editing ? ui_icon('save') : ui_icon('printer') ?><?= $editing ? 'Guardar cambios' : 'Registrar impresora' ?></button>
            </form>
          </section>

          <section class="panel list-panel">
            <div class="panel-heading">
              <div><p class="eyebrow">Dispositivos</p><h2>Listado de IPs</h2></div>
              <div class="panel-heading-actions">
                <span class="count-pill"><?= count($printers) ?> resultados</span>
                <span class="count-pill"><?= count($bulkSyncTargets) ?> activas</span>
                <button class="button primary" id="sync-all-glpi" type="button"
                  data-printer-targets="<?= app_h($bulkSyncTargetsJson) ?>"
                  <?= $bulkSyncTargets === [] || !$glpiConfigured ? 'disabled title="Activa impresoras y configura la API GLPI seleccionada antes de sincronizar."' : '' ?>><?= ui_icon('refresh') ?>Sincronizar todo a GLPI</button>
              </div>
            </div>
            <div class="bulk-sync-status" id="sync-all-glpi-status" role="status" aria-live="polite" hidden></div>
            <form method="get" action="index.php" class="filter-form">
              <input type="search" name="q" value="<?= app_h($search) ?>" placeholder="Buscar nombre, IP o ubicación">
              <select name="status" aria-label="Filtrar por estado">
                <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Todos</option>
                <option value="enabled" <?= $statusFilter === 'enabled' ? 'selected' : '' ?>>Activos</option>
                <option value="disabled" <?= $statusFilter === 'disabled' ? 'selected' : '' ?>>Deshabilitados</option>
              </select>
              <button class="button secondary" type="submit"><?= ui_icon('search') ?>Buscar</button>
              <?php if ($search !== '' || $statusFilter !== 'all'): ?><a class="button ghost" href="index.php"><?= ui_icon('circle-x') ?>Limpiar</a><?php endif; ?>
            </form>

            <?php if ($printers === []): ?>
              <div class="empty-state"><span class="empty-icon">⌁</span><strong>No hay impresoras para mostrar</strong><p>Registra una impresora o ajusta los filtros de búsqueda.</p></div>
            <?php else: ?>
              <div class="table-wrap">
                <table>
                  <thead><tr><th>Impresora</th><th>Dirección IP</th><th>Estado</th><th>Tickets por consumibles</th><th class="actions-heading">Acciones</th></tr></thead>
                  <tbody>
                    <?php foreach ($printers as $printer): ?>
                      <tr>
                        <td><strong><?= app_h($printer['name']) ?></strong><?php if (!empty($printer['location'])): ?><small class="cell-subtitle"><?= app_h($printer['location']) ?></small><?php endif; ?></td>
                        <td><code><?= app_h($printer['ip_address']) ?></code><?php if (!empty($printer['snmp_profile_name'])): ?><small class="cell-subtitle">Perfil: <?= app_h($printer['snmp_profile_name']) ?> · v<?= app_h($printer['snmp_profile_version']) ?></small><?php else: ?><small class="cell-subtitle warning-text">Sin perfil SNMP</small><?php endif; ?></td>
                        <td><span class="status <?= (int) $printer['enabled'] === 1 ? 'active' : 'inactive' ?>"><?= (int) $printer['enabled'] === 1 ? 'Activa' : 'Deshabilitada' ?></span></td>
                        <td>
                          <form method="post" action="index.php" class="inline-form printer-ticket-toggle-form" data-printer-ticket-toggle>
                            <input type="hidden" name="_csrf" value="<?= app_h($token) ?>">
                            <input type="hidden" name="action" value="set_consumable_tickets">
                            <input type="hidden" name="id" value="<?= (int) $printer['id'] ?>">
                            <input type="hidden" name="enabled" value="0">
                            <label class="check-row printer-ticket-toggle">
                              <input type="checkbox" name="enabled" value="1" <?= !isset($printer['consumable_tickets_enabled']) || (int) $printer['consumable_tickets_enabled'] === 1 ? 'checked' : '' ?> aria-label="Crear tickets automáticos por consumibles bajos para <?= app_h($printer['name']) ?>">
                              <span><?= !isset($printer['consumable_tickets_enabled']) || (int) $printer['consumable_tickets_enabled'] === 1 ? 'Activado' : 'Desactivado' ?></span>
                            </label>
                          </form>
                        </td>
                        <td class="row-actions">
                          <a class="button small ghost" href="index.php?edit=<?= (int) $printer['id'] ?>#printer-form"><?= ui_icon('pencil') ?>Editar</a>
                          <button class="button small secondary" type="button" data-open-diagnostics="snmp" data-printer-id="<?= (int) $printer['id'] ?>" <?= app_printer_is_enabled($printer) ? '' : 'disabled title="Activa la impresora para ejecutar una prueba SNMP."' ?>><?= ui_icon('activity') ?>Probar SNMP</button>
                          <button class="button small primary" type="button" data-sync-glpi-printer-id="<?= (int) $printer['id'] ?>" <?= (int) $printer['enabled'] !== 1 ? 'disabled title="Activa la impresora para sincronizarla."' : '' ?>><?= ui_icon('refresh') ?>Sincronizar GLPI</button>
                          <form method="post" action="index.php" class="inline-form">
                            <input type="hidden" name="_csrf" value="<?= app_h($token) ?>"><input type="hidden" name="action" value="toggle_printer"><input type="hidden" name="id" value="<?= (int) $printer['id'] ?>">
                            <button class="button small ghost" type="submit"><?= (int) $printer['enabled'] === 1 ? ui_icon('pause') : ui_icon('play') ?><?= (int) $printer['enabled'] === 1 ? 'Desactivar' : 'Activar' ?></button>
                          </form>
                          <form method="post" action="index.php" class="inline-form">
                            <input type="hidden" name="_csrf" value="<?= app_h($token) ?>"><input type="hidden" name="action" value="delete_printer"><input type="hidden" name="id" value="<?= (int) $printer['id'] ?>">
                            <button class="button small danger-ghost" type="submit"><?= ui_icon('trash') ?>Eliminar</button>
                          </form>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </section>
        </div>
        <p class="footnote">El diagnóstico SNMP y la prueba de conexión GLPI son de solo lectura. La acción manual «Sincronizar GLPI» busca una coincidencia exacta por número de serie y actualiza el contador actual, el histórico diario nativo PrinterLog y los niveles de consumibles publicados; nunca crea impresoras ni modifica el contador inicial u otros datos del activo.</p>
      <?php endif; ?>
      <footer class="footer">SMNP Printer · <?= app_h(APP_VERSION) ?> · SQLite · PHP <?= app_h(PHP_VERSION) ?></footer>
    </div>
    <?php render_diagnostics_modal($token, $diagnosticPrinters, $integrationConfig); ?>
    <dialog class="app-dialog bulk-sync-confirm-dialog" id="bulk-sync-confirm-modal" aria-labelledby="bulk-sync-confirm-title">
      <div class="dialog-header">
        <div><p class="eyebrow">Sincronización masiva</p><h2 id="bulk-sync-confirm-title">Confirmar sincronización global</h2><p class="muted" id="bulk-sync-confirm-description">Se procesarán todas las impresoras activas, una por una.</p></div>
        <button class="icon-button" type="button" data-close-bulk-confirm aria-label="Cerrar"><?= ui_icon('x') ?></button>
      </div>
      <div class="diagnostic-pane">
        <div class="bulk-confirm-summary">
          <strong id="bulk-sync-confirm-count">0 impresoras activas</strong>
          <span id="bulk-sync-confirm-mode">API GLPI seleccionada</span>
        </div>
        <p class="muted">Se consultará cada impresora con su perfil SNMP asignado y se verificarán sus datos antes de actualizar GLPI. Si alguna falla, las demás continuarán. Los resultados completos quedarán disponibles en esta página y en el historial de sincronizaciones.</p>
      </div>
      <div class="dialog-footer">
        <span class="muted">No se crearán impresoras ni unidades físicas de cartucho.</span>
        <div class="settings-actions">
          <button class="button ghost" type="button" data-close-bulk-confirm><?= ui_icon('x') ?>Cancelar</button>
          <button class="button primary" type="button" id="confirm-bulk-sync"><?= ui_icon('check-circle') ?>Confirmar y sincronizar</button>
        </div>
      </div>
    </dialog>
    <?php
    page_end();
}

function render_settings_page(PDO $db, string $token, array $config, ?array $lastSnmp, ?array $lastGlpi, array $snmpProfiles, ?array $editingProfile): void
{
    $snmp = $config['snmp'];
    $glpi = $config['glpi'];
    $glpiDiagnostic = app_latest_diagnostic($db, 'glpi');
    $glpiDiagnosticBaselineId = (int) app_setting_get($db, 'glpi_config_diagnostic_baseline_id', '0');
    if ($glpiDiagnostic !== null && (
        (string) ($glpiDiagnostic['result']['api_mode'] ?? '') !== 'legacy_v1'
        || (int) ($glpiDiagnostic['id'] ?? 0) <= $glpiDiagnosticBaselineId
    )) {
        // Never present an old V3 result or a stale test as a current V1 connection.
        $glpiDiagnostic = null;
    }
    $glpiConnectionLabel = $glpi['api_base'] === '' ? 'Falta URL' : (empty($glpi['legacy_user_token_configured']) ? 'Falta User Token' : ($glpiDiagnostic === null ? 'Sin probar' : (!empty($glpiDiagnostic['success']) ? 'Conectado' : 'Revisar conexión')));
    $glpiConnectionClass = $glpiConnectionLabel === 'Conectado' ? 'active' : ($glpiConnectionLabel === 'Sin probar' ? 'neutral' : 'inactive');
    $schema = app_schema_status($db);
    $syncHistory = $db->query('SELECT r.created_at, r.success, r.result_json, p.name AS printer_name FROM glpi_sync_runs r LEFT JOIN printers p ON p.id = r.printer_id ORDER BY r.id DESC LIMIT 20')->fetchAll();
    $autoSyncEnabled = app_setting_get($db, 'glpi_auto_sync_enabled', '1') === '1';
    $autoSyncInterval = app_setting_get($db, 'glpi_auto_sync_interval', '60');
    $cartridgeCatalogEnabled = app_setting_get($db, 'glpi_cartridge_catalog_enabled', '1') === '1';
    $cartridgeCatalogAutoCreate = app_setting_get($db, 'glpi_cartridge_catalog_auto_create', '0') === '1';
    $consumableAlertsEnabled = app_setting_get($db, 'glpi_consumable_alerts_enabled', '0') === '1';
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
    $unreachableAlertsEnabled = app_setting_get($db, 'glpi_unreachable_alerts_enabled', '0') === '1';
    $unreachableAlertThreshold = max(1, min(20, (int) app_setting_get($db, 'glpi_unreachable_alert_threshold', '3')));
    $autoSyncHistory = $db->query('SELECT * FROM glpi_auto_sync_runs ORDER BY id DESC LIMIT 10')->fetchAll();
    $profileAssignedCounts = [];
    foreach ($db->query('SELECT snmp_profile_id, COUNT(*) AS total FROM printers WHERE snmp_profile_id IS NOT NULL GROUP BY snmp_profile_id')->fetchAll() as $countRow) {
        $profileAssignedCounts[(int) $countRow['snmp_profile_id']] = (int) $countRow['total'];
    }
    ?>
    <section class="page-heading settings-heading">
      <div><p class="eyebrow">Conectividad · Integraciones</p><h1>Configuración de conexiones</h1><p class="muted">Crea perfiles SNMP independientes y asigna a cada impresora la versión y credenciales que utiliza.</p></div>
      <a class="button ghost" href="index.php"><?= ui_icon('arrow-left') ?>Volver al catálogo</a>
    </section>

    <section class="panel settings-panel application-info-panel" id="application-version">
      <div class="panel-heading">
        <div><p class="eyebrow">Sistema · Control de versiones</p><h2>Información de la aplicación</h2></div>
        <span class="status <?= $schema['is_current'] ? 'active' : 'inactive' ?>"><?= $schema['is_current'] ? 'Esquema actualizado' : 'Requiere revisión' ?></span>
      </div>
      <div class="application-info-grid">
        <article class="application-info-item version-highlight"><span>Versión de aplicación</span><strong><?= app_h(APP_VERSION) ?></strong><small><?= $schema['current_release'] ? 'Registrada desde ' . app_h(app_local_datetime($schema['current_release']['first_seen_at'])) . ' (hora PHP)' : 'Versión actual' ?></small></article>
        <article class="application-info-item"><span>Esquema SQLite</span><strong><?= app_h($schema['schema_version']) ?></strong><small>Objetivo <?= app_h($schema['target_schema_version']) ?></small></article>
        <article class="application-info-item"><span>Migraciones aplicadas</span><strong><?= (int) $schema['applied_count'] ?> / <?= (int) $schema['migration_count'] ?></strong><small><?= count($schema['pending']) ?> pendiente(s)</small></article>
        <article class="application-info-item"><span>Entorno</span><strong>PHP <?= app_h(PHP_VERSION) ?></strong><small>SQLite <?= app_h($schema['sqlite_version']) ?> · Zona horaria PHP: <?= app_h(app_php_timezone_name()) ?></small></article>
      </div>
      <?php if ($schema['latest_applied']): ?>
        <div class="application-last-migration"><span>Última migración aplicada</span><strong><?= app_h($schema['latest_applied']['migration_id']) ?> · <?= app_h($schema['latest_applied']['migration_name']) ?></strong><small><?= app_h(app_local_datetime($schema['latest_applied']['applied_at'])) ?> (hora PHP) · <?= (int) $schema['latest_applied']['execution_ms'] ?> ms</small></div>
      <?php else: ?>
        <div class="application-last-migration"><span>Última migración aplicada</span><strong>Sin migraciones registradas</strong><small>Se ejecutarán automáticamente al iniciar la aplicación.</small></div>
      <?php endif; ?>
      <?php if ($schema['changed'] !== []): ?><div class="alert warning">Se detectaron archivos de migración modificados después de aplicarse: <?= app_h(implode(', ', $schema['changed'])) ?>. No se volverán a ejecutar automáticamente.</div><?php endif; ?>
      <details class="migration-history">
        <summary>Ver historial de migraciones SQL</summary>
        <?php if ($schema['history'] === []): ?>
          <p class="muted">Todavía no hay migraciones registradas.</p>
        <?php else: ?>
          <div class="migration-table-wrap"><table class="migration-table"><thead><tr><th>Esquema</th><th>Migración</th><th>Aplicada (hora PHP)</th><th>Duración</th><th>Estado</th></tr></thead><tbody>
          <?php foreach ($schema['history'] as $migration): ?>
            <tr><td><code><?= app_h($migration['migration_id']) ?></code></td><td><?= app_h($migration['migration_name']) ?></td><td><?= app_h(app_local_datetime($migration['applied_at'])) ?></td><td><?= (int) $migration['execution_ms'] ?> ms</td><td><span class="status active">Aplicada</span></td></tr>
          <?php endforeach; ?>
          </tbody></table></div>
        <?php endif; ?>
      </details>
      <details class="migration-history release-history">
        <summary>Ver historial de versiones instaladas</summary>
        <?php if ($schema['release_history'] === []): ?>
          <p class="muted">Todavía no hay versiones registradas.</p>
        <?php else: ?>
          <div class="migration-table-wrap"><table class="migration-table"><thead><tr><th>Versión</th><th>Primera detección</th><th>Estado</th></tr></thead><tbody>
          <?php foreach ($schema['release_history'] as $release): ?>
            <tr><td><strong><?= app_h($release['version']) ?></strong></td><td><?= app_h(app_local_datetime($release['first_seen_at'])) ?></td><td><span class="status <?= (string) $release['version'] === APP_VERSION ? 'active' : 'neutral' ?>"><?= (string) $release['version'] === APP_VERSION ? 'Actual' : 'Anterior' ?></span></td></tr>
          <?php endforeach; ?>
          </tbody></table></div>
        <?php endif; ?>
      </details>
      <p class="migration-auto-note">La aplicación comprueba el esquema SQLite automáticamente en cada acceso. Si detecta una migración nueva, la ejecuta en una transacción antes de mostrar el panel y registra el resultado. No elimina ni recrea los datos existentes.</p>
    </section>

    <section class="connection-status-grid">
      <article class="connection-card">
        <div class="connection-card-top"><span class="connection-icon">SN</span><span class="status <?= $snmpProfiles !== [] ? 'active' : 'inactive' ?>"><?= count($snmpProfiles) ?> perfil(es)</span></div>
        <strong>Perfiles SNMP</strong>
        <p>Versiones v1, v2c y v3</p>
        <small><?= $lastSnmp ? 'Última prueba: ' . app_h(app_local_datetime($lastSnmp['created_at'])) : 'Sin pruebas ejecutadas' ?></small>
      </article>
      <article class="connection-card">
        <div class="connection-card-top"><span class="connection-icon glpi-icon">GL</span><span class="status <?= app_h($glpiConnectionClass) ?>"><?= app_h($glpiConnectionLabel) ?></span></div>
        <strong>GLPI REST API V1</strong>
        <p><?= $glpi['api_base'] !== '' ? app_h($glpi['api_base']) : 'URL de API no configurada' ?></p>
        <small><?= $lastGlpi ? 'Última prueba: ' . app_h(app_local_datetime($lastGlpi['created_at'])) : 'Sin pruebas ejecutadas' ?></small>
      </article>
    </section>

    <section class="panel settings-panel profile-manager" id="snmp-profiles">
      <div class="panel-heading">
        <div><p class="eyebrow">Red local · Perfiles por protocolo</p><h2>Perfiles SNMP</h2></div>
        <span class="status <?= $snmpProfiles !== [] ? 'active' : 'inactive' ?>"><?= count($snmpProfiles) ?> configurado(s)</span>
      </div>
      <p class="section-description">Guarda varios perfiles a la vez. Por ejemplo, SNMP v1 con <code>public</code>, otro con <code>public2</code>, un perfil v2c y perfiles SNMPv3. Cada impresora selecciona exactamente cuál utilizar.</p>

      <?php if ($snmpProfiles === []): ?>
        <div class="alert warning">Todavía no hay perfiles SNMP. Crea uno abajo y después asígnalo a cada impresora.</div>
      <?php else: ?>
        <div class="profile-list">
          <?php foreach ($snmpProfiles as $profile): ?>
            <article class="profile-card">
              <div class="profile-card-main">
                <div class="profile-card-title"><strong><?= app_h($profile['name']) ?></strong><span class="status active">SNMP v<?= app_h($profile['version']) ?></span></div>
                <p>UDP <?= (int) $profile['port'] ?> · Timeout <?= (int) $profile['timeout'] ?> s · Reintentos <?= (int) $profile['retries'] ?></p>
                <?php if ($profile['version'] === '3'): ?>
                  <small>Usuario <?= app_h($profile['security_name'] ?? '') ?> · <?= app_h($profile['security_level'] ?? 'noAuthNoPriv') ?><?= !empty($profile['auth_protocol']) ? ' · ' . app_h($profile['auth_protocol']) : '' ?><?= !empty($profile['privacy_protocol']) ? ' / ' . app_h($profile['privacy_protocol']) : '' ?><?= !empty($profile['context_name']) ? ' · Contexto ' . app_h($profile['context_name']) : '' ?><?= !empty($profile['context_engine_id']) ? ' · Engine ID configurado' : '' ?></small>
                <?php else: ?>
                  <small>Comunidad SNMP: <span class="<?= $profile['community_configured'] ? 'text-success' : 'text-warning' ?>"><?= $profile['community_configured'] ? 'Guardada y cifrada' : 'Falta configurar' ?></span></small>
                <?php endif; ?>
                <small>Asignado a <?= $profileAssignedCounts[(int) $profile['id']] ?? 0 ?> impresora(s)</small>
              </div>
              <div class="profile-card-actions">
                <a class="button small ghost" href="index.php?view=settings&amp;edit_snmp_profile=<?= (int) $profile['id'] ?>#snmp-profile-form"><?= ui_icon('pencil') ?>Editar</a>
                <form method="post" action="index.php" class="inline-form">
                  <input type="hidden" name="_csrf" value="<?= app_h($token) ?>">
                  <input type="hidden" name="action" value="delete_snmp_profile">
                  <input type="hidden" name="profile_id" value="<?= (int) $profile['id'] ?>">
                  <button class="button small danger-ghost" type="submit" <?= ($profileAssignedCounts[(int) $profile['id']] ?? 0) > 0 ? 'disabled title="Está asignado a impresoras"' : '' ?>><?= ui_icon('trash') ?>Eliminar</button>
                </form>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php
        $profileVersion = (string) ($editingProfile['version'] ?? '1');
        $securityLevelValue = (string) ($editingProfile['security_level'] ?? 'authPriv');
      ?>
      <div class="profile-editor" id="snmp-profile-form">
        <div class="panel-heading"><div><p class="eyebrow"><?= $editingProfile ? 'Editar perfil existente' : 'Nuevo perfil' ?></p><h3><?= $editingProfile ? app_h($editingProfile['name']) : 'Agregar perfil SNMP' ?></h3></div><?php if ($editingProfile): ?><a class="text-link" href="index.php?view=settings#snmp-profile-form"><?= ui_icon('arrow-left') ?>Cancelar edición</a><?php endif; ?></div>
        <form method="post" action="index.php" class="stack-form" autocomplete="off">
          <input type="hidden" name="_csrf" value="<?= app_h($token) ?>">
          <input type="hidden" name="action" value="save_snmp_profile">
          <?php if ($editingProfile): ?><input type="hidden" name="profile_id" value="<?= (int) $editingProfile['id'] ?>"><?php endif; ?>
          <div class="form-grid two-columns">
            <label>Nombre del perfil
              <input name="profile_name" required maxlength="80" value="<?= app_h($editingProfile['name'] ?? '') ?>" placeholder="Ej. Nubeprint - SNMP v1 public">
            </label>
            <label>Versión SNMP
              <select name="profile_version" id="profile-version" data-profile-version>
                <option value="1" <?= $profileVersion === '1' ? 'selected' : '' ?>>SNMP v1</option>
                <option value="2c" <?= $profileVersion === '2c' ? 'selected' : '' ?>>SNMP v2 / v2c (comunidad)</option>
                <option value="3" <?= $profileVersion === '3' ? 'selected' : '' ?>>SNMP v3</option>
              </select>
            </label>
            <label>Puerto UDP
              <input type="number" name="profile_port" min="1" max="65535" value="<?= (int) ($editingProfile['port'] ?? 161) ?>" required>
            </label>
            <label>Timeout (segundos)
              <input type="number" name="profile_timeout" min="1" max="30" value="<?= (int) ($editingProfile['timeout'] ?? 3) ?>" required>
            </label>
            <label>Reintentos
              <input type="number" name="profile_retries" min="0" max="5" value="<?= (int) ($editingProfile['retries'] ?? 1) ?>" required>
            </label>
          </div>

          <label>Categoría ITIL para tickets automáticos (ID)
            <input type="number" name="profile_itilcategories_id" min="0" max="2147483647" step="1" value="<?= (int) ($editingProfile['itilcategories_id'] ?? 0) ?>">
            <small>Introduce el ID de una categoría existente en GLPI. Se aplica a los tickets de las impresoras que usan este perfil. Usa 0 para dejar la categoría predeterminada de GLPI.</small>
          </label>

          <div class="profile-protocol-fields" data-profile-community <?= $profileVersion === '3' ? 'hidden' : '' ?>>
            <div class="inline-note"><strong>SNMP v1 / v2:</strong> utiliza la comunidad configurada en la impresora. Puedes crear perfiles separados para <code>public</code> y <code>public2</code>.</div>
            <label>Comunidad de solo lectura
              <input type="password" name="profile_community" maxlength="255" autocomplete="new-password" placeholder="<?= !empty($editingProfile['community_enc']) ? 'Guardada; vacío conserva la actual' : 'Ej. public o public2' ?>">
              <small><?= !empty($editingProfile['community_enc']) ? 'Hay una comunidad guardada y cifrada. Deja vacío para conservarla o escribe otra para reemplazarla.' : 'Se cifra en el servidor y nunca se vuelve a mostrar.' ?></small>
            </label>
          </div>

          <div class="profile-protocol-fields" data-profile-v3 <?= $profileVersion === '3' ? '' : 'hidden' ?>>
            <div class="form-grid two-columns">
              <label>Usuario / Security Name
                <input name="profile_security_name" maxlength="32" value="<?= app_h($editingProfile['security_name'] ?? '') ?>" placeholder="Usuario SNMPv3">
              </label>
              <label>Nivel de seguridad
                <select name="profile_security_level" data-security-level>
                  <option value="noAuthNoPriv" <?= $securityLevelValue === 'noAuthNoPriv' ? 'selected' : '' ?>>noAuthNoPriv · Sin autenticación ni cifrado</option>
                  <option value="authNoPriv" <?= $securityLevelValue === 'authNoPriv' ? 'selected' : '' ?>>authNoPriv · Autenticación sin cifrado</option>
                  <option value="authPriv" <?= $securityLevelValue === 'authPriv' ? 'selected' : '' ?>>authPriv · Autenticación y cifrado</option>
                </select>
              </label>
            </div>
            <div class="form-grid two-columns" data-v3-auth <?= $securityLevelValue === 'noAuthNoPriv' ? 'hidden' : '' ?>>
              <label>Protocolo de autenticación
                <select name="profile_auth_protocol">
                  <?php foreach (['MD5', 'SHA', 'SHA256', 'SHA512'] as $protocol): ?>
                    <option value="<?= $protocol ?>" <?= ($editingProfile['auth_protocol'] ?? 'SHA') === $protocol ? 'selected' : '' ?>><?= $protocol ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label>Contraseña de autenticación
                <input type="password" name="profile_auth_passphrase" maxlength="1024" autocomplete="new-password" placeholder="<?= !empty($editingProfile['auth_passphrase_enc']) ? 'Guardada; vacío conserva la actual' : 'Frase de autenticación' ?>">
                <?php if (!empty($editingProfile['auth_passphrase_enc'])): ?><small>Hay una frase de autenticación guardada y cifrada. Déjala vacía para conservarla.</small><?php endif; ?>
              </label>
            </div>
            <div class="form-grid two-columns" data-v3-privacy <?= $securityLevelValue === 'authPriv' ? '' : 'hidden' ?>>
              <label>Protocolo de privacidad
                <select name="profile_privacy_protocol">
                  <?php foreach (['DES', 'AES', 'AES128', 'AES192', 'AES192C', 'AES256', 'AES256C'] as $protocol): ?>
                    <option value="<?= $protocol ?>" <?= ($editingProfile['privacy_protocol'] ?? 'AES') === $protocol ? 'selected' : '' ?>><?= $protocol ?></option>
                  <?php endforeach; ?>
                </select>
                <small>AES192/AES256 y variantes C dependen de la compilación Net-SNMP. PHP 8.6 admite estos nombres cuando la biblioteca los soporta.</small>
              </label>
              <label>Contraseña de privacidad
                <input type="password" name="profile_privacy_passphrase" maxlength="1024" autocomplete="new-password" placeholder="<?= !empty($editingProfile['privacy_passphrase_enc']) ? 'Guardada; vacío conserva la actual' : 'Frase de privacidad' ?>">
                <?php if (!empty($editingProfile['privacy_passphrase_enc'])): ?><small>Hay una frase de privacidad guardada y cifrada. Déjala vacía para conservarla.</small><?php endif; ?>
              </label>
            </div>
            <div class="form-grid two-columns">
              <label>Context Name (opcional)
                <input name="profile_context_name" maxlength="255" value="<?= app_h($editingProfile['context_name'] ?? '') ?>" placeholder="Déjalo vacío si no se utiliza">
                <small>Contexto SNMPv3 indicado por algunos agentes o equipos de red.</small>
              </label>
              <label>Context Engine ID (opcional)
                <input name="profile_context_engine_id" maxlength="64" value="<?= app_h($editingProfile['context_engine_id'] ?? '') ?>" placeholder="Déjalo vacío para autodetección">
                <small>Solo cuando sea necesario. Escríbelo en hexadecimal, en pares y sin separadores; también se acepta el prefijo 0x.</small>
              </label>
            </div>
            <div class="inline-note">SNMPv3 requiere que el firmware de la impresora tenga creado el mismo usuario, nivel de seguridad y protocolos.</div>
          </div>

          <div class="settings-actions">
            <button class="button primary" type="submit"><?= $editingProfile ? 'Guardar perfil' : 'Crear perfil SNMP' ?></button>
            <?php if ($editingProfile): ?>
              <button class="button secondary" type="button" data-open-diagnostics="snmp" data-profile-id="<?= (int) $editingProfile['id'] ?>" data-profile-name="<?= app_h($editingProfile['name']) ?>">Probar este perfil con una impresora</button>
            <?php else: ?>
              <button class="button secondary" type="button" disabled title="Guarda primero el perfil para poder probarlo"> <?= ui_icon('activity') ?>Guarda el perfil para probarlo</button>
            <?php endif; ?>
          </div>
        </form>
      </div>
    </section>

    <form method="post" action="index.php" class="settings-layout" autocomplete="off">
      <input type="hidden" name="_csrf" value="<?= app_h($token) ?>">
      <input type="hidden" name="action" value="save_settings">
      <section class="panel settings-panel">
        <div class="panel-heading"><div><p class="eyebrow">Servidor remoto</p><h2>Integración GLPI</h2></div><span class="status <?= app_h($glpiConnectionClass) ?>"><?= app_h($glpiConnectionLabel) ?></span></div>
        <p class="section-description">SMNP Printer utiliza exclusivamente GLPI REST API V1 para sincronizar contadores, históricos PrinterLog, consumibles, catálogo de cartuchos y tickets automáticos. No requiere plugins adicionales en GLPI.</p>
        <div class="form-grid two-columns glpi-api-endpoints">
          <label>URL base de GLPI REST API V1
            <input type="url" name="glpi_legacy_api_base" maxlength="500" value="<?= app_h($glpi['legacy_api_base']) ?>" placeholder="https://glpi.midominio.com/api.php/v1 o /apirest.php" autocomplete="url">
            <small>Rutas admitidas: <code>/api.php/v1</code> o <code>/apirest.php</code>, según la configuración del servidor.</small>
          </label>
          <div class="inline-note"><strong>Autenticación:</strong> utiliza el User Token personal generado en las preferencias del usuario GLPI (Remote access keys). App-Token es opcional, salvo que la configuración de API del servidor lo exija.</div>
        </div>
        <div class="form-grid two-columns">
          <label>User Token de GLPI
            <input type="password" name="glpi_legacy_user_token" maxlength="2048" autocomplete="new-password" placeholder="<?= $glpi['legacy_user_token_configured'] ? 'Guardado; vacío conserva el actual' : 'Token personal del usuario GLPI' ?>">
            <small>Se cifra en SQLite; nunca se muestra ni se copia al diagnóstico.</small>
          </label>
          <label>App-Token (opcional)
            <input type="password" name="glpi_legacy_app_token" maxlength="2048" autocomplete="new-password" placeholder="<?= $glpi['legacy_app_token_configured'] ? 'Guardado; vacío conserva el actual' : 'Token de aplicación de GLPI' ?>">
            <small>Solo es necesario cuando el cliente o la API de GLPI lo requiere.</small>
          </label>
          <div class="inline-note full-width"><strong>Credenciales actuales:</strong> User Token <?= $glpi['legacy_user_token_configured'] ? 'guardado' : 'no configurado' ?> · App-Token <?= $glpi['legacy_app_token_configured'] ? 'guardado' : 'no configurado' ?>.</div>
          <?php if ($glpi['legacy_app_token_configured']): ?><label class="check-row remove-secret full-width"><input type="checkbox" name="clear_glpi_legacy_app_token" value="1"> Eliminar solamente el App-Token guardado (conservar User Token)</label><?php endif; ?>
        </div>
        <?php if ($glpi['legacy_user_token_configured'] || $glpi['legacy_app_token_configured']): ?><label class="check-row remove-secret"><input type="checkbox" name="clear_glpi_credentials" value="1"> Eliminar las credenciales GLPI V1 guardadas</label><?php endif; ?>
        <div class="inline-note"><strong>Seguridad:</strong> se valida el certificado TLS y no se deshabilita la verificación SSL. Usa HTTPS con certificado confiable.</div>
        <div class="inline-note full-width"><strong>Catálogo nativo de modelos de tóner:</strong> SMNP Printer identifica referencias Canon publicadas por SNMP (incluidas T03 y T06), busca el modelo en <code>CartridgeItem</code> y puede asociarlo al modelo de impresora ya asignado en GLPI. Esta función no crea unidades físicas, no instala cartuchos y no cambia existencias.</div>
        <label class="check-row"><input type="checkbox" name="glpi_cartridge_catalog_enabled" value="1" <?= $cartridgeCatalogEnabled ? 'checked' : '' ?>> Buscar modelos de tóner existentes y vincular compatibilidad con el modelo de impresora GLPI</label>
        <label class="check-row"><input type="checkbox" name="glpi_cartridge_catalog_auto_create" value="1" <?= $cartridgeCatalogAutoCreate ? 'checked' : '' ?>> Crear automáticamente modelos de tóner faltantes (requiere permisos de creación de fabricantes/modelos)</label>
        <div class="inline-note">El alta automática está desactivada inicialmente. Con ella activada, las referencias Canon T03/T06 detectadas se registran en el catálogo de modelos, con fabricante y color cuando se puedan identificar. La compatibilidad se agrega solo si la impresora GLPI ya tiene un modelo asignado.</div>
        <div class="section-divider"></div>
        <div class="panel-heading"><div><p class="eyebrow">Mesa de ayuda · Automatización</p><h3>Tickets automáticos por consumibles</h3></div><span class="status <?= $consumableAlertsEnabled ? 'active' : 'inactive' ?>"><?= $consumableAlertsEnabled ? 'Habilitado · V1' : 'Deshabilitado' ?></span></div>
        <p class="section-description">Cuando una lectura SNMP confiable indique que un consumible llegó al umbral, SMNP Printer crea una solicitud nativa en GLPI y la asocia con la impresora. Se evalúa en cada sincronización manual, global o programada; no agrega un sondeo SNMP independiente. Se genera una sola solicitud por episodio y consumible; no se envía correo desde la impresora.</p>
        <div class="form-grid two-columns alert-settings-grid">
          <label>Umbral de alerta · vida restante (%)
            <input type="number" name="glpi_consumable_alert_threshold" min="1" max="99" step="1" value="<?= $consumableAlertThreshold ?>">
            <small>Valor inicial: 15 %. Tóner y consumibles que se agotan: alerta en este porcentaje o menos. En receptáculos de residuos, 15 % de espacio libre o menos también genera la alerta.</small>
          </label>
          <label>Umbral de recuperación · vida restante (%)
            <input type="number" name="glpi_consumable_alert_recovery_threshold" min="1" max="100" step="1" value="<?= $consumableAlertRecoveryThreshold ?>">
            <small>Valor inicial: 25 %. Debe ser mayor que el umbral de alerta; puede llegar al 100 % para una alerta configurada al 99 %.</small>
          </label>
          <label class="check-row"><input type="checkbox" name="glpi_consumable_alerts_enabled" value="1" <?= $consumableAlertsEnabled ? 'checked' : '' ?>> Activar tickets automáticos</label>
        </div>
        <div class="inline-note warning"><strong>Permisos requeridos:</strong> los tickets automáticos utilizan GLPI REST API V1. El usuario técnico necesita permisos para crear, leer y actualizar tickets (<code>Ticket</code>), crear relaciones mediante <code>Item_Ticket</code>, leer y crear seguimientos (<code>ITILFollowup</code>) y leer el activo <code>Printer</code>. Antes de cerrar un ticket recuperado, la aplicación registra y verifica un seguimiento público con el consumible instalado y su porcentaje SNMP actual. La aplicación vuelve a leer el ticket inmediatamente antes de cerrarlo; aun así, una modificación concurrente posterior a esa lectura puede competir con el cierre.</div>
        <div class="section-divider"></div>
        <div class="panel-heading"><div><p class="eyebrow">Mesa de ayuda · Disponibilidad</p><h3>Tickets automáticos por impresoras inaccesibles</h3></div><span class="status <?= $unreachableAlertsEnabled ? 'active' : 'neutral' ?>"><?= $unreachableAlertsEnabled ? 'Habilitado' : 'Deshabilitado' ?></span></div>
        <p class="section-description">Cuando una impresora no responda a SNMP en varios intentos consecutivos, se crea una incidencia nativa y se vincula al activo Printer que ya existe en GLPI. No se genera un ticket por un fallo aislado ni cuando la impresora no tiene un perfil SNMP asignado.</p>
        <div class="form-grid two-columns alert-settings-grid">
          <label>Sincronizaciones consecutivas sin respuesta
            <input type="number" name="glpi_unreachable_alert_threshold" min="1" max="20" step="1" value="<?= $unreachableAlertThreshold ?>">
            <small>Valor inicial: 3 sincronizaciones. Se cuentan las ejecuciones manuales, globales y programadas que confirmen ausencia total de respuesta SNMP.</small>
          </label>
          <label class="check-row"><input type="checkbox" name="glpi_unreachable_alerts_enabled" value="1" <?= $unreachableAlertsEnabled ? 'checked' : '' ?>> Crear ticket si la impresora no responde</label>
        </div>
        <div class="inline-note">Identificación segura: solo se crea el ticket si existe una sincronización anterior correcta que haya guardado el ID del activo GLPI. Se incluye nombre, IP, ubicación, serie conocida e ID del activo; la relación se crea mediante <code>Item_Ticket</code>. Si no existe esa asociación, no se crea un ticket huérfano. Al recuperarse la comunicación, el contador se rearma; el ticket no se cierra automáticamente.</div>
        <div class="inline-note warning"><strong>Importante:</strong> un timeout SNMP no demuestra por sí solo que la impresora esté apagada. También puede deberse a una comunidad/usuario incorrecto, UDP 161 bloqueado o una pérdida temporal de red. Verifica primero el perfil SNMP; la opción está desactivada por defecto y solo se activa cuando marques la casilla.</div>
        <details class="migration-history">
          <summary>Historial de sincronizaciones con GLPI (últimas 20)</summary>
          <?php if ($syncHistory === []): ?>
            <p class="muted">Todavía no se ha ejecutado una sincronización.</p>
          <?php else: ?>
            <div class="migration-table-wrap"><table class="migration-table"><thead><tr><th>Fecha (hora PHP)</th><th>Impresora</th><th>Resultado</th><th>Valores enviados</th></tr></thead><tbody>
            <?php foreach ($syncHistory as $syncRow): ?>
              <?php $syncData = json_decode((string) $syncRow['result_json'], true); $syncWrites = is_array($syncData) && is_array($syncData['writes'] ?? null) ? $syncData['writes'] : []; $syncValues = []; foreach ($syncWrites as $syncWrite) { if (!is_array($syncWrite)) { continue; } foreach (($syncWrite['fields'] ?? []) as $fieldName => $fieldValue) { $syncValues[] = (string) $fieldName . '=' . (string) $fieldValue; } } ?>
              <tr>
                <td><?= app_h(app_local_datetime((string) $syncRow['created_at'])) ?></td>
                <td><?= app_h((string) ($syncRow['printer_name'] ?? 'Impresora eliminada')) ?><?php if (is_array($syncData) && !empty($syncData['serial'])): ?><small class="cell-subtitle">Serie: <?= app_h((string) $syncData['serial']) ?></small><?php endif; ?></td>
                <td><span class="status <?= (int) $syncRow['success'] === 1 ? 'active' : 'inactive' ?>"><?= (int) $syncRow['success'] === 1 ? 'Correcta' : 'Revisar' ?></span><?php if (is_array($syncData) && !empty($syncData['title'])): ?><small class="cell-subtitle"><?= app_h((string) $syncData['title']) ?></small><?php endif; ?></td>
                <td><?= $syncValues !== [] ? app_h(implode(' · ', $syncValues)) : 'Sin cambios enviados' ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody></table></div>
          <?php endif; ?>
          <p class="muted">Se registra la fecha, la coincidencia de serie, el resultado y cada campo/valor enviado. No se guardan credenciales GLPI.</p>
        </details>
        <div class="settings-actions">
          <button class="button primary" type="submit"><?= ui_icon('save') ?>Guardar configuración GLPI</button>
          <button class="button secondary" type="button" data-open-diagnostics="glpi"><?= ui_icon('plug') ?>Probar conexión GLPI</button>
        </div>
      </section>
      <section class="panel settings-panel" id="automatic-glpi-sync">
        <div class="panel-heading"><div><p class="eyebrow">Automatización · Windows Server</p><h2>Sincronización automática con GLPI</h2></div><span class="status <?= $autoSyncEnabled ? 'active' : 'inactive' ?>"><?= $autoSyncEnabled ? 'Habilitada' : 'Deshabilitada' ?></span></div>
        <p class="section-description">El ejecutor PHP CLI consulta todas las impresoras activas y utiliza el perfil SNMP asignado a cada una. La tarea de Windows se dispara cada minuto y el intervalo efectivo se controla aquí.</p>
        <label class="check-row"><input type="checkbox" name="glpi_auto_sync_enabled" value="1" <?= $autoSyncEnabled ? 'checked' : '' ?>> Activar sincronización automática de todas las impresoras activas</label>
        <label>Frecuencia de sincronización
          <select name="glpi_auto_sync_interval">
            <?php foreach ([15 => 'Cada 15 minutos', 30 => 'Cada 30 minutos', 60 => 'Cada 60 minutos (recomendado)', 120 => 'Cada 2 horas', 240 => 'Cada 4 horas', 480 => 'Cada 8 horas', 1440 => 'Cada 24 horas'] as $minutes => $label): ?>
              <option value="<?= $minutes ?>" <?= (int) $autoSyncInterval === $minutes ? 'selected' : '' ?>><?= app_h($label) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <div class="inline-note"><strong>Instalación de la tarea:</strong> en el servidor abre PowerShell como administrador y ejecuta <code>scripts\install-glpi-auto-sync-task.ps1</code>. Requiere que <code>php.exe</code> esté disponible en PATH y que la cuenta SYSTEM tenga permisos Modify en <code>storage</code> y acceso de red a impresoras/GLPI. La tarea no se instala desde IIS para evitar conceder privilegios administrativos al Application Pool.</div>
        <div class="inline-note">La ejecución se bloquea con un archivo exclusivo para evitar solapamientos. Cada impresora genera su propio resultado en el historial existente y cada ciclo queda registrado aquí. Si la aplicación se deshabilita, el disparador de Windows permanece inofensivo y el worker sale sin consultar dispositivos.</div>
        <div class="settings-actions"><button class="button primary" type="submit"><?= ui_icon('calendar-check') ?>Guardar programación</button></div>
        <details class="migration-history"><summary>Historial de ejecuciones automáticas (últimas 10)</summary>
          <?php if ($autoSyncHistory === []): ?><p class="muted">Todavía no se ha ejecutado el programador automático.</p><?php else: ?>
            <div class="migration-table-wrap"><table class="migration-table"><thead><tr><th>Inicio</th><th>Fin</th><th>Resultado</th><th>Impresoras</th></tr></thead><tbody>
            <?php foreach ($autoSyncHistory as $autoRun): ?><tr><td><?= app_h(app_local_datetime((string) $autoRun['started_at'])) ?></td><td><?= app_h((string) ($autoRun['finished_at'] ?? 'En curso')) ?></td><td><span class="status <?= (int) $autoRun['success'] === 1 ? 'active' : 'inactive' ?>"><?= (int) $autoRun['success'] === 1 ? 'Correcta' : 'Revisar' ?></span><small class="cell-subtitle"><?= app_h((string) $autoRun['summary']) ?></small></td><td><?= (int) $autoRun['printers_ok'] ?> correctas · <?= (int) $autoRun['printers_failed'] ?> errores / <?= (int) $autoRun['printers_total'] ?> total</td></tr><?php endforeach; ?>
            </tbody></table></div>
          <?php endif; ?>
        </details>
      </section>
    </form>
    <?php
}

function render_diagnostics_modal(string $token, array $printers, array $config): void
{
    $selectedApiBase = (string) ($config['glpi']['legacy_api_base'] ?? '');
    $hasActivePrinters = false;
    foreach ($printers as $printer) {
        if ((int) $printer['enabled'] === 1) {
            $hasActivePrinters = true;
            break;
        }
    }
    ?>
    <dialog class="app-dialog" id="diagnostics-modal" aria-labelledby="diagnostics-title">
      <div class="dialog-header">
        <div><p class="eyebrow">Herramientas de conectividad</p><h2 id="diagnostics-title">Diagnósticos</h2><p class="muted">La prueba SNMP es de solo lectura. La sincronización requiere una coincidencia exacta por serie y solo envía contador actual y consumibles compatibles con GLPI.</p></div>
        <button class="icon-button" type="button" data-close-diagnostics aria-label="Cerrar diagnóstico"><?= ui_icon('x') ?></button>
      </div>
      <div class="diagnostic-tabs" role="tablist" aria-label="Tipo de diagnóstico">
        <button type="button" class="diagnostic-tab active" role="tab" aria-selected="true" data-diagnostic-tab="snmp"><?= ui_icon('network') ?>SNMP local</button>
        <button type="button" class="diagnostic-tab" role="tab" aria-selected="false" data-diagnostic-tab="glpi"><?= ui_icon('plug') ?>GLPI API</button>
      </div>
      <section class="diagnostic-pane" data-diagnostic-pane="snmp">
        <label class="dialog-field">Impresora a consultar
          <select id="diagnostic-printer-id" <?= !$hasActivePrinters ? 'disabled' : '' ?>>
            <?php foreach ($printers as $printer): if ((int) $printer['enabled'] !== 1) { continue; } ?>
              <option value="<?= (int) $printer['id'] ?>"><?= app_h($printer['name']) ?> — <?= app_h($printer['ip_address']) ?> · <?= app_h($printer['snmp_profile_name'] ?? 'Sin perfil') ?><?= !empty($printer['snmp_profile_version']) ? ' (v' . app_h($printer['snmp_profile_version']) . ')' : '' ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <div class="diagnostic-actions"><button class="button primary" id="run-snmp-diagnostic" type="button" <?= !$hasActivePrinters ? 'disabled' : '' ?>> <?= ui_icon('activity') ?>Ejecutar prueba SNMP</button><button class="button secondary" id="run-glpi-sync" type="button" <?= !$hasActivePrinters ? 'disabled' : '' ?>> <?= ui_icon('refresh') ?>Sincronizar contador, histórico y consumibles en GLPI</button><span class="muted small-copy"><span id="diagnostic-snmp-profile-note">Se utiliza el perfil asignado a la impresora seleccionada. La sincronización no admite perfiles de prueba alternativos.</span></span></div>
        <?php if (($config['snmp']['profiles_count'] ?? 0) === 0): ?><div class="alert warning">Primero crea un perfil SNMP y asígnalo a la impresora.</div><?php endif; ?>
        <div class="diagnostic-result" id="snmp-diagnostic-result" aria-live="polite"><div class="empty-diagnostic">Aún no se ha ejecutado una prueba SNMP ni una sincronización.</div></div>
      </section>
      <section class="diagnostic-pane" data-diagnostic-pane="glpi" hidden>
        <div class="glpi-diagnostic-summary"><strong><?= $selectedApiBase !== '' ? app_h($selectedApiBase) : 'API REST V1 todavía no está configurada' ?></strong><span>Modo fijo: GLPI REST API V1 · User Token. Esta misma interfaz se utilizará para sincronizar el contador actual, históricos PrinterLog, consumibles, duplicados y catálogo de cartuchos.</span></div>
        <?php if (empty($config['glpi']['legacy_user_token_configured']) || empty($config['glpi']['legacy_api_base'])): ?><div class="alert warning">Para sincronizar mediante V1, configura la URL REST API V1 y guarda el User Token en Configuración.</div><?php endif; ?>
        <div class="diagnostic-actions"><button class="button primary" id="run-glpi-diagnostic" type="button"><?= ui_icon('plug') ?>Probar conexión GLPI</button><span class="muted small-copy">La prueba utiliza GLPI REST API V1. Es de solo lectura y comprueba la autenticación y la lectura de impresoras.</span></div>
        <div class="diagnostic-result" id="glpi-diagnostic-result" aria-live="polite"><div class="empty-diagnostic">Aún no se ha probado la conexión con GLPI.</div></div>
      </section>
      <div class="dialog-footer"><span class="muted">Los diagnósticos y cada intento de sincronización se guardan en SQLite. El historial de sincronizaciones está en Configuración.</span><button class="button ghost" type="button" data-close-diagnostics><?= ui_icon('x') ?>Cerrar</button></div>
    </dialog>
    <input type="hidden" id="diagnostic-csrf" value="<?= app_h($token) ?>">
    <?php
}

function ui_icon(string $name, string $class = 'ui-icon button-icon'): string
{
    $icons = [
        'home' => '<path d="m3 10 9-7 9 7"/><path d="M5 9v12h14V9"/><path d="M9 21v-7h6v7"/>',
        'settings' => '<path d="M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.6a8 8 0 0 1-1.7 1l-.3 1.8h-2.8l-.3-1.8a8 8 0 0 1-1.7-1l-1.7.6-1.4-2.4 1.4-1.1a7 7 0 0 1 0-2l-1.4-1.1 1.4-2.4 1.7.6a8 8 0 0 1 1.7-1l.3-1.8h2.8l.3 1.8a8 8 0 0 1 1.7 1l1.7-.6 1.4 2.4-1.4 1.1a7 7 0 0 1 0 2Z"/>',
        'activity' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/>',
        'key' => '<circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 9.2-9.2 2 2-2 2 1.5 1.5-2 2L18 9l-4.4 4.4"/>',
        'log-out' => '<path d="M10 17l5-5-5-5"/><path d="M15 12H3"/><path d="M12 3h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/>',
        'arrow-left' => '<path d="m12 19-7-7 7-7"/><path d="M5 12h14"/>',
        'user-plus' => '<circle cx="9" cy="8" r="4"/><path d="M3 21v-2a6 6 0 0 1 12 0v2"/><path d="M19 8v6M16.5 11h6"/>',
        'log-in' => '<path d="M10 17l5-5-5-5"/><path d="M15 12H3"/><path d="M12 3h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/>',
        'save' => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"/><path d="M17 21v-8H7v8M7 3v5h8"/>',
        'printer-plus' => '<path d="M6 9V3h12v6"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v3"/><path d="M6 14h12v7H6z"/><path d="M19 16v5M16.5 18.5h5"/>',
        'printer' => '<path d="M6 9V3h12v6"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/><path d="M17 12h.01"/>',
        'refresh' => '<path d="M20 7v5h-5"/><path d="M4 17v-5h5"/><path d="M5.6 9a7 7 0 0 1 11.8-2L20 12M4 12l2.6 5a7 7 0 0 0 11.8-2"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        'circle-x' => '<circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/>',
        'pencil' => '<path d="m16 4 4 4L8 20l-5 1 1-5Z"/><path d="m13 7 4 4"/>',
        'pause' => '<circle cx="12" cy="12" r="9"/><path d="M9 9v6m6-6v6"/>',
        'play' => '<circle cx="12" cy="12" r="9"/><path d="m10 8 6 4-6 4z"/>',
        'trash' => '<path d="M3 6h18M8 6V4h8v2m3 0-1 15H6L5 6m4 4v7m6-7v7"/>',
        'x' => '<path d="m18 6-12 12M6 6l12 12"/>',
        'check-circle' => '<circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'palette' => '<path d="M12 3a9 9 0 1 0 0 18h1.2a2 2 0 0 0 1.4-3.4 1.8 1.8 0 0 1 1.3-3.1H18a3 3 0 0 0 3-3c0-4.7-4-8.5-9-8.5Z"/><path d="M7.5 10h.01M10 7.5h.01M14 7.5h.01M16.5 10h.01"/>',
        'network' => '<rect x="9" y="3" width="6" height="5" rx="1"/><rect x="2" y="16" width="7" height="5" rx="1"/><rect x="15" y="16" width="7" height="5" rx="1"/><path d="M12 8v4M5.5 16v-4h13v4"/>',
        'plug' => '<path d="M9 7V3m6 4V3M7 7h10v5a5 5 0 0 1-10 0Z"/><path d="M12 17v4"/>',
        'calendar-check' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18m-13 5 2 2 4-4"/>',
    ];
    if (!isset($icons[$name])) {
        return '';
    }
    return '<svg class="' . app_h($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $icons[$name] . '</svg>';
}

function render_theme_picker(): void
{
    ?>
    <label class="theme-control">
      <?= ui_icon('palette', 'ui-icon theme-icon') ?>
      <span class="visually-hidden">Tema de la aplicación</span>
      <select data-theme-picker aria-label="Tema de la aplicación" title="Tema de la aplicación">
        <option value="system">Sistema</option>
        <option value="light">Claro</option>
        <option value="dark">Oscuro</option>
      </select>
    </label>
    <?php
}

function render_errors(array $errors): void
{
    if ($errors === []) {
        return;
    }
    echo '<div class="alert error"><ul>';
    foreach ($errors as $error) {
        echo '<li>' . app_h((string) $error) . '</li>';
    }
    echo '</ul></div>';
}

function page_start(string $title): void
{
    ?>
    <!doctype html>
    <html lang="es">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <meta name="color-scheme" content="light dark">
      <meta name="theme-color" content="#f3f6fb">
      <title><?= app_h($title) ?> · SMNP Printer</title>
      <link rel="stylesheet" href="assets/app.css?v=<?= app_h(APP_VERSION) ?>">
      <script src="assets/app.js?v=<?= app_h(APP_VERSION) ?>"></script>
    </head>
    <body>
    <?php
}

function page_end(): void
{
    echo '</body></html>';
}
