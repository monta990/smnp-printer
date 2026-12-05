<?php
declare(strict_types=1);

/**
 * Bootstrap for SMNP Printer.
 * The SQLite database is intentionally stored outside the IIS web root.
 */

const APP_NAME = 'SMNP Printer';
const APP_VERSION = '1.1.58';
const APP_SCHEMA_TARGET = 11;
const APP_ENCRYPTION_CONTEXT = 'SMNP Printer settings';
const APP_ENCRYPTION_CONTEXT_LEGACY = 'Printer IP Manager settings';
const SESSION_IDLE_TIMEOUT = 1800;

function app_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('La extensión PDO_SQLITE no está habilitada en PHP.');
    }

    $storageDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    if (!is_dir($storageDir) && !mkdir($storageDir, 0770, true) && !is_dir($storageDir)) {
        throw new RuntimeException('No fue posible crear el directorio storage.');
    }
    if (!is_writable($storageDir)) {
        throw new RuntimeException('El directorio storage no tiene permisos de escritura para el Application Pool de IIS.');
    }

    $databasePath = $storageDir . DIRECTORY_SEPARATOR . 'printers.sqlite';
    $pdo = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // Apply the busy handler before any pragma that may need a database lock.
    // Setting journal_mode=WAL on every IIS request creates unnecessary writer
    // contention; inspect the current mode and change it only during first setup.
    $pdo->exec('PRAGMA busy_timeout = 60000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $journalMode = strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn());
    if ($journalMode !== 'wal') {
        $pdo->query('PRAGMA journal_mode = WAL')->fetchColumn();
    }
    $pdo->exec('PRAGMA synchronous = NORMAL');

    // Migrations are detected and applied before any page (including login/setup) reads data.
    app_run_migrations($pdo);
    app_track_application_release($pdo);

    return $pdo;
}


/** Return migration files with stable, numeric three-digit ordering on Windows and Unix. */
function app_migration_files(): array
{
    $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
    $files = glob($directory . DIRECTORY_SEPARATOR . '*.php') ?: [];
    $files = array_values(array_filter($files, static function (string $file): bool {
        return preg_match('/^[0-9]{3}_[A-Za-z0-9_-]+\.php$/', basename($file)) === 1;
    }));
    sort($files, SORT_STRING);
    return $files;
}

/**
 * Apply all unapplied database migrations in ascending order.
 * Each migration runs in its own IMMEDIATE transaction to serialize concurrent IIS requests.
 */
function app_run_migrations(PDO $db): void
{
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS app_migrations (
            migration_id TEXT PRIMARY KEY,
            migration_name TEXT NOT NULL,
            checksum TEXT NOT NULL,
            applied_at TEXT NOT NULL,
            execution_ms INTEGER NOT NULL DEFAULT 0
        )
    SQL);

    $files = app_migration_files();

    $migrations = [];
    foreach ($files as $file) {
        $migration = require $file;
        if (!is_array($migration)
            || !isset($migration['id'], $migration['name'], $migration['up'])
            || !is_string($migration['id'])
            || !preg_match('/^[0-9]{3}$/', $migration['id'])
            || !is_string($migration['name'])
            || !is_callable($migration['up'])) {
            throw new RuntimeException('La migración ' . basename($file) . ' tiene una definición inválida.');
        }
        $migration['file'] = $file;
        $migration['checksum'] = hash_file('sha256', $file) ?: '';
        $migrations[] = $migration;
    }

    $latestAvailable = $migrations === [] ? 0 : (int) $migrations[count($migrations) - 1]['id'];
    if ($latestAvailable !== APP_SCHEMA_TARGET) {
        throw new RuntimeException('La versión del esquema declarada por la aplicación (' . sprintf('%03d', APP_SCHEMA_TARGET) . ') no coincide con las migraciones disponibles (' . sprintf('%03d', $latestAvailable) . ').');
    }
    $currentDatabaseVersion = (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($currentDatabaseVersion > $latestAvailable) {
        throw new RuntimeException(
            'La base de datos utiliza el esquema ' . sprintf('%03d', $currentDatabaseVersion)
            . ', pero esta versión de SMNP Printer solo conoce hasta el esquema '
            . sprintf('%03d', $latestAvailable) . '. No es seguro iniciar con una versión anterior de la aplicación.'
        );
    }

    $findApplied = $db->prepare('SELECT checksum FROM app_migrations WHERE migration_id = :id');
    $insertApplied = $db->prepare(<<<'SQL'
        INSERT INTO app_migrations (migration_id, migration_name, checksum, applied_at, execution_ms)
        VALUES (:id, :name, :checksum, :applied_at, :execution_ms)
    SQL);

    foreach ($migrations as $migration) {
        $findApplied->execute([':id' => $migration['id']]);
        if ($findApplied->fetchColumn() !== false) {
            continue;
        }

        $startedAt = microtime(true);
        $transactionOpen = false;
        try {
            // BEGIN IMMEDIATE obtains the SQLite write reservation before checking again.
            $db->exec('BEGIN IMMEDIATE');
            $transactionOpen = true;

            $findApplied->execute([':id' => $migration['id']]);
            if ($findApplied->fetchColumn() !== false) {
                $db->exec('COMMIT');
                $transactionOpen = false;
                continue;
            }

            ($migration['up'])($db);

            $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);
            $insertApplied->execute([
                ':id' => $migration['id'],
                ':name' => $migration['name'],
                ':checksum' => $migration['checksum'],
                ':applied_at' => gmdate('Y-m-d H:i:s'),
                ':execution_ms' => max(0, $elapsedMs),
            ]);
            $db->exec('PRAGMA user_version = ' . (int) $migration['id']);
            $db->exec('COMMIT');
            $transactionOpen = false;
        } catch (Throwable $exception) {
            if ($transactionOpen) {
                try {
                    $db->exec('ROLLBACK');
                } catch (Throwable) {
                    // Preserve the original migration exception.
                }
            }
            throw new RuntimeException(
                'No se pudo aplicar la migración ' . $migration['id'] . ' (' . $migration['name'] . '): '
                . $exception->getMessage(),
                0,
                $exception
            );
        }
    }

    // Keep PRAGMA user_version aligned with the migration ledger if a restored database
    // has a previously applied migration record but an older PRAGMA value.
    $recordedVersion = (int) $db->query('SELECT COALESCE(MAX(CAST(migration_id AS INTEGER)), 0) FROM app_migrations')->fetchColumn();
    $pragmaVersion = (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($recordedVersion > $pragmaVersion) {
        $db->exec('PRAGMA user_version = ' . $recordedVersion);
    }
}

/** Return release and database-schema information for the configuration panel. */
function app_schema_status(PDO $db): array
{
    $files = app_migration_files();

    $available = [];
    foreach ($files as $file) {
        $migration = require $file;
        if (!is_array($migration) || !isset($migration['id'], $migration['name'])) {
            continue;
        }
        $available[(string) $migration['id']] = [
            'id' => (string) $migration['id'],
            'name' => (string) $migration['name'],
            'checksum' => hash_file('sha256', $file) ?: '',
        ];
    }

    $history = $db->query(<<<'SQL'
        SELECT migration_id, migration_name, checksum, applied_at, execution_ms
        FROM app_migrations
        ORDER BY migration_id DESC
    SQL)->fetchAll();

    $applied = [];
    $changed = [];
    foreach ($history as $row) {
        $id = (string) $row['migration_id'];
        $applied[$id] = true;
        if (isset($available[$id]) && !hash_equals($available[$id]['checksum'], (string) $row['checksum'])) {
            $changed[] = $id;
        }
    }

    $pending = [];
    foreach ($available as $id => $migration) {
        if (!isset($applied[$id])) {
            $pending[] = $migration;
        }
    }

    $userVersion = (int) $db->query('PRAGMA user_version')->fetchColumn();
    $latestAvailable = $available === [] ? '000' : (string) array_key_last($available);
    $latestApplied = $history[0] ?? null;
    $releaseHistory = $db->query('SELECT version, first_seen_at FROM app_release_history ORDER BY first_seen_at DESC, version DESC')->fetchAll();
    $currentRelease = null;
    foreach ($releaseHistory as $release) {
        if ((string) $release['version'] === APP_VERSION) {
            $currentRelease = $release;
            break;
        }
    }

    return [
        'application_version' => APP_VERSION,
        'php_version' => PHP_VERSION,
        'sqlite_version' => (string) $db->query('SELECT sqlite_version()')->fetchColumn(),
        'schema_version' => sprintf('%03d', $userVersion),
        'target_schema_version' => sprintf('%03d', APP_SCHEMA_TARGET),
        'migration_count' => count($available),
        'applied_count' => count($history),
        'pending' => $pending,
        'changed' => $changed,
        'history' => $history,
        'latest_applied' => $latestApplied,
        'current_release' => $currentRelease,
        'release_history' => $releaseHistory,
        'is_current' => $pending === [] && $changed === [] && $userVersion === (int) $latestAvailable,
    ];
}


/** Record the first time this application release is observed by the database. */
function app_track_application_release(PDO $db): void
{
    $check = $db->prepare('SELECT 1 FROM app_release_history WHERE version = :version LIMIT 1');
    $check->execute([':version' => APP_VERSION]);
    if ($check->fetchColumn() !== false) {
        return;
    }

    $statement = $db->prepare(<<<'SQL'
        INSERT OR IGNORE INTO app_release_history (version, first_seen_at)
        VALUES (:version, :first_seen_at)
    SQL);
    $statement->execute([
        ':version' => APP_VERSION,
        ':first_seen_at' => gmdate('Y-m-d H:i:s'),
    ]);
}

function app_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');

    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

function app_h(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Format database timestamps in the timezone configured by PHP (date.timezone).
 * Historical timestamps are stored in UTC and converted only for presentation.
 */
function app_local_datetime(string|int|null $value): string
{
    $timestamp = trim((string) $value);
    if ($timestamp === '') {
        return '';
    }

    try {
        $storedTimezone = new DateTimeZone('UTC');
        $phpTimezone = new DateTimeZone(date_default_timezone_get());
        $date = new DateTimeImmutable($timestamp, $storedTimezone);

        return $date->setTimezone($phpTimezone)->format('Y-m-d H:i:s');
    } catch (Throwable) {
        // Keep an unexpected legacy value visible rather than hiding it.
        return $timestamp;
    }
}

function app_php_timezone_name(): string
{
    return date_default_timezone_get();
}

function app_csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function app_verify_csrf(): void
{
    $submitted = $_POST['_csrf'] ?? '';
    $known = $_SESSION['csrf_token'] ?? '';
    if (!is_string($submitted) || !is_string($known) || $known === '' || !hash_equals($known, $submitted)) {
        http_response_code(419);
        exit('La sesión del formulario expiró. Regresa e inténtalo nuevamente.');
    }
}

function app_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function app_take_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

function app_redirect(string $location = 'index.php'): never
{
    header('Location: ' . $location, true, 303);
    exit;
}

function app_normalize_ip(string $ip): ?string
{
    $ip = trim($ip);
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return null;
    }

    // Store IPv6 addresses in their canonical compressed representation.
    $packed = @inet_pton($ip);
    if ($packed === false) {
        return null;
    }
    $normalized = inet_ntop($packed);
    return $normalized === false ? null : strtolower($normalized);
}

function app_current_user(): ?array
{
    if (empty($_SESSION['user_id']) || empty($_SESSION['username'])) {
        return null;
    }
    return [
        'id' => (int) $_SESSION['user_id'],
        'username' => (string) $_SESSION['username'],
    ];
}

function app_require_login(): void
{
    if (empty($_SESSION['user_id'])) {
        app_redirect('index.php');
    }

    $lastActivity = (int) ($_SESSION['last_activity'] ?? 0);
    if ($lastActivity > 0 && (time() - $lastActivity) > SESSION_IDLE_TIMEOUT) {
        $_SESSION = [];
        session_regenerate_id(true);
        app_flash('warning', 'Tu sesión expiró por inactividad. Inicia sesión nuevamente.');
        app_redirect('index.php');
    }
    $_SESSION['last_activity'] = time();
}

function app_password_algorithm_available(): bool
{
    return in_array('argon2id', password_algos(), true);
}
