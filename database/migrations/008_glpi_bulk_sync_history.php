<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '008',
    'name' => 'Historial de sincronización global GLPI',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS glpi_bulk_sync_runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                api_mode TEXT NOT NULL CHECK (api_mode IN ('legacy_v1', 'hl_v3')),
                status TEXT NOT NULL DEFAULT 'running' CHECK (status IN ('running', 'completed', 'failed')),
                success INTEGER NOT NULL DEFAULT 0 CHECK (success IN (0, 1)),
                printers_total INTEGER NOT NULL DEFAULT 0,
                printers_processed INTEGER NOT NULL DEFAULT 0,
                printers_ok INTEGER NOT NULL DEFAULT 0,
                printers_failed INTEGER NOT NULL DEFAULT 0,
                result_json TEXT NOT NULL DEFAULT '[]',
                summary TEXT NOT NULL DEFAULT '',
                started_at TEXT NOT NULL,
                finished_at TEXT NULL
            )
        SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_bulk_sync_runs_started ON glpi_bulk_sync_runs(id DESC)');
    },
];
