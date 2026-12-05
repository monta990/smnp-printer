<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '003',
    'name' => 'Historial de diagnósticos',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS diagnostic_runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                diagnostic_type TEXT NOT NULL CHECK (diagnostic_type IN ('snmp', 'glpi')),
                printer_id INTEGER NULL,
                success INTEGER NOT NULL CHECK (success IN (0, 1)),
                result_json TEXT NOT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY (printer_id) REFERENCES printers(id) ON DELETE SET NULL
            )
        SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_diagnostic_runs_type_id ON diagnostic_runs(diagnostic_type, id DESC)');
    },
];
