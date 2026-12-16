<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '012',
    'name' => 'Ciclos de identidad física de impresoras GLPI',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS glpi_printer_identity_state (
                printer_id INTEGER PRIMARY KEY,
                active_identity_type TEXT NOT NULL,
                active_identity_value TEXT NOT NULL,
                pending_identity_type TEXT NULL,
                pending_identity_value TEXT NULL,
                replacement_detected_date TEXT NULL,
                reset_effective_date TEXT NULL,
                updated_at TEXT NOT NULL,
                CHECK (
                    (pending_identity_type IS NULL AND pending_identity_value IS NULL
                        AND replacement_detected_date IS NULL AND reset_effective_date IS NULL)
                    OR
                    (pending_identity_type IS NOT NULL AND pending_identity_value IS NOT NULL
                        AND replacement_detected_date IS NOT NULL AND reset_effective_date IS NOT NULL)
                ),
                FOREIGN KEY (printer_id) REFERENCES printers(id) ON DELETE CASCADE
            )
        SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_printer_identity_pending ON glpi_printer_identity_state(reset_effective_date) WHERE pending_identity_value IS NOT NULL');
    },
];
