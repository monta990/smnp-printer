<?php
declare(strict_types=1);

return [
    'id' => '007',
    'name' => 'Programación de sincronización automática GLPI',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS glpi_auto_sync_runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                started_at TEXT NOT NULL,
                finished_at TEXT NULL,
                success INTEGER NOT NULL DEFAULT 0 CHECK (success IN (0, 1)),
                printers_total INTEGER NOT NULL DEFAULT 0,
                printers_ok INTEGER NOT NULL DEFAULT 0,
                printers_failed INTEGER NOT NULL DEFAULT 0,
                summary TEXT NOT NULL DEFAULT ''
            )
        SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_auto_sync_runs_started ON glpi_auto_sync_runs(id DESC)');
    },
];
