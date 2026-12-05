<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '010',
    'name' => 'Estado de alertas de consumibles GLPI',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS glpi_consumable_alert_state (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                printer_id INTEGER NOT NULL,
                consumable_key TEXT NOT NULL,
                consumable_name TEXT NOT NULL,
                percentage INTEGER NOT NULL CHECK (percentage BETWEEN 0 AND 100),
                threshold INTEGER NOT NULL CHECK (threshold BETWEEN 1 AND 100),
                is_low INTEGER NOT NULL DEFAULT 1 CHECK (is_low IN (0, 1)),
                glpi_ticket_id INTEGER NULL,
                glpi_ticket_linked INTEGER NOT NULL DEFAULT 0 CHECK (glpi_ticket_linked IN (0, 1)),
                status TEXT NOT NULL DEFAULT 'pending',
                last_error TEXT NOT NULL DEFAULT '',
                triggered_at TEXT NOT NULL,
                recovered_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (printer_id, consumable_key),
                FOREIGN KEY (printer_id) REFERENCES printers(id) ON DELETE CASCADE
            )
        SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_consumable_alert_printer ON glpi_consumable_alert_state(printer_id, is_low)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_consumable_alert_ticket ON glpi_consumable_alert_state(glpi_ticket_id)');
    },
];
