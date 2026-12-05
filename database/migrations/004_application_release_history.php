<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '004',
    'name' => 'Historial de versiones de la aplicación',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS app_release_history (
                version TEXT PRIMARY KEY,
                first_seen_at TEXT NOT NULL
            )
        SQL);
    },
];
