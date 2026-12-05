<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '006',
    'name' => 'Historial de sincronización selectiva con GLPI',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS glpi_sync_runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                printer_id INTEGER NULL,
                success INTEGER NOT NULL CHECK (success IN (0, 1)),
                result_json TEXT NOT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY (printer_id) REFERENCES printers(id) ON DELETE SET NULL
            )
        SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_sync_runs_printer_id_id ON glpi_sync_runs(printer_id, id DESC)');
    },
];
