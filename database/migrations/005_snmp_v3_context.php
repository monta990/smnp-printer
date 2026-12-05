<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '005',
    'name' => 'Contexto y Engine ID para perfiles SNMPv3',
    'up' => static function (PDO $db): void {
        $columns = array_column(
            $db->query('PRAGMA table_info(snmp_profiles)')->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );

        if (!in_array('context_name', $columns, true)) {
            $db->exec('ALTER TABLE snmp_profiles ADD COLUMN context_name TEXT NULL');
        }
        if (!in_array('context_engine_id', $columns, true)) {
            $db->exec('ALTER TABLE snmp_profiles ADD COLUMN context_engine_id TEXT NULL');
        }
    },
];
