<?php
declare(strict_types=1);

/** @return array{id:string,name:string,up:Closure(PDO):void} */
return [
    'id' => '014',
    'name' => 'Control individual de tickets automáticos por consumibles',
    'up' => static function (PDO $db): void {
        $db->exec(<<<'SQL'
            ALTER TABLE printers
            ADD COLUMN consumable_tickets_enabled INTEGER NOT NULL DEFAULT 1
            CHECK (consumable_tickets_enabled IN (0, 1))
        SQL);
    },
];
