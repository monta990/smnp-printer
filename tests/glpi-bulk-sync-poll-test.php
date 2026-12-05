<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/integrations.php';

final class BulkPollTestStatement extends PDOStatement
{
    private ?array $parameters = null;

    public function __construct(private array $row)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->parameters = $params;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->row;
    }

    public function parameters(): ?array
    {
        return $this->parameters;
    }
}

final class BulkPollTestPDO extends PDO
{
    public ?BulkPollTestStatement $statement = null;

    public function __construct(private array $row)
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statement = new BulkPollTestStatement($this->row);
        return $this->statement;
    }
}

$token = str_repeat('a1', 32);
$records = [
    ['printer' => ['id' => 1, 'name' => 'CH', 'ip_address' => '10.10.90.232'], 'result' => ['success' => true, 'summary' => 'CH completa']],
    ['printer' => ['id' => 2, 'name' => 'Comercial', 'ip_address' => '172.16.0.205'], 'result' => ['success' => false, 'summary' => 'GLPI rechazó el catálogo']],
];
$row = [
    'id' => 42,
    'api_mode' => 'legacy_v1',
    'status' => 'running',
    'success' => 0,
    'printers_total' => 8,
    'printers_processed' => 2,
    'printers_ok' => 1,
    'printers_failed' => 1,
    'result_json' => json_encode($records, JSON_THROW_ON_ERROR),
    'summary' => 'Procesadas 2 de 8',
    'started_at' => '2026-12-03 16:00:00',
    'finished_at' => null,
];
$db = new BulkPollTestPDO($row);
$first = app_glpi_bulk_sync_progress($db, $token, 0);
$checks = [
    'poll token query executes with SHA-256 digest, not raw token' => ($db->statement?->parameters()[':token_hash'] ?? '') === hash('sha256', $token),
    'progress response identifies the persisted run' => ($first['found'] ?? false) === true && ($first['run_id'] ?? 0) === 42,
    'progress response identifies the V1 run mode' => (app_glpi_bulk_sync_progress(new BulkPollTestPDO(array_merge($row, ['api_mode' => 'legacy_v1'])), $token, 0)['api_mode'] ?? '') === 'legacy_v1',
    'progress response returns live processed/success/failure counts' => ($first['processed'] ?? 0) === 2 && ($first['succeeded'] ?? 0) === 1 && ($first['failed'] ?? 0) === 1,
    'first poll returns all already committed per-printer results' => count($first['printers'] ?? []) === 2 && ($first['printers'][0]['printer']['name'] ?? '') === 'CH',
    'second poll returns only records after the supplied offset' => count(app_glpi_bulk_sync_progress(new BulkPollTestPDO($row), $token, 1)['printers'] ?? []) === 1,
    'poll marks a running execution as incomplete' => ($first['complete'] ?? true) === false,
    'poll marks a completed execution as complete' => (app_glpi_bulk_sync_progress(new BulkPollTestPDO(array_merge($row, ['status' => 'completed'])), $token, 2)['complete'] ?? false) === true,
    'poll clamps an offset beyond the current result count' => (app_glpi_bulk_sync_progress(new BulkPollTestPDO($row), $token, 99)['printers'] ?? []) === [],
];
try {
    app_glpi_bulk_sync_progress(new BulkPollTestPDO($row), 'invalid-token', 0);
    $checks['invalid poll token is rejected'] = false;
} catch (InvalidArgumentException) {
    $checks['invalid poll token is rejected'] = true;
}
foreach ($checks as $label => $passed) {
    echo ($passed ? 'PASS: ' : 'FAIL: ') . $label . PHP_EOL;
}
if (in_array(false, $checks, true)) {
    exit(1);
}
echo 'PASS: ' . count($checks) . " global progress polling assertions.\n";
