<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '013',
    'name' => 'Vinculación de ciclos de identidad con activos GLPI y recuperación idempotente',
    'up' => static function (PDO $db): void {
        foreach ([
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN glpi_printer_id INTEGER NULL',
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN active_serial TEXT NULL',
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN active_uuid_mac TEXT NULL',
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN pending_serial TEXT NULL',
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN pending_uuid_mac TEXT NULL',
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN reset_snapshot_json TEXT NULL',
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN reset_counter_attempted INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN reset_counter_verified INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN reset_log_attempted INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE glpi_printer_identity_state ADD COLUMN reset_log_verified INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE glpi_consumable_alert_state ADD COLUMN glpi_printer_id INTEGER NULL',
        ] as $sql) {
            $db->exec($sql);
        }

        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_printer_identity_asset ON glpi_printer_identity_state(glpi_printer_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_glpi_consumable_alert_asset ON glpi_consumable_alert_state(glpi_printer_id)');
    },
];
