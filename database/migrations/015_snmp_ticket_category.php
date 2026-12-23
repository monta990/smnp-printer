<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '015',
    'name' => 'Categoría ITIL por perfil SNMP para tickets automáticos',
    'up' => static function (PDO $db): void {
        $columns = array_column(
            $db->query('PRAGMA table_info(snmp_profiles)')->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );
        if (!in_array('itilcategories_id', $columns, true)) {
            $db->exec(
                'ALTER TABLE snmp_profiles ADD COLUMN itilcategories_id INTEGER NOT NULL DEFAULT 0 CHECK (itilcategories_id >= 0)'
            );
        }
    },
];
