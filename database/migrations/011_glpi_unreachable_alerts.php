<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '011',
    'name' => 'Tickets GLPI por impresoras sin comunicación',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS glpi_unreachable_alert_state (
                printer_id INTEGER PRIMARY KEY,
                consecutive_failures INTEGER NOT NULL DEFAULT 0 CHECK (consecutive_failures >= 0),
                glpi_printer_id INTEGER NULL,
                glpi_ticket_id INTEGER NULL,
                glpi_ticket_linked INTEGER NOT NULL DEFAULT 0 CHECK (glpi_ticket_linked IN (0, 1)),
                status TEXT NOT NULL DEFAULT 'normal',
                first_failed_at TEXT NULL,
                last_failed_at TEXT NULL,
                recovered_at TEXT NULL,
                last_error TEXT NOT NULL DEFAULT '',
                updated_at TEXT NOT NULL,
                FOREIGN KEY (printer_id) REFERENCES printers(id) ON DELETE CASCADE
            )
        SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_unreachable_ticket ON glpi_unreachable_alert_state(glpi_ticket_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_unreachable_status ON glpi_unreachable_alert_state(status, last_failed_at)');
    },
];
