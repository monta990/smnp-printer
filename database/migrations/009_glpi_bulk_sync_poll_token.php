<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '009',
    'name' => 'Seguimiento incremental de sincronización global',
    'up' => static function (PDO $db): void {
        $columns = $db->query('PRAGMA table_info(glpi_bulk_sync_runs)')->fetchAll();
        $hasPollToken = false;
        foreach ($columns as $column) {
            if ((string) ($column['name'] ?? '') === 'poll_token_hash') {
                $hasPollToken = true;
                break;
            }
        }
        if (!$hasPollToken) {
            $db->exec('ALTER TABLE glpi_bulk_sync_runs ADD COLUMN poll_token_hash TEXT NULL');
        }
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_glpi_bulk_sync_runs_poll_token ON glpi_bulk_sync_runs(poll_token_hash) WHERE poll_token_hash IS NOT NULL');
    },
];
