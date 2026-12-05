<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/integrations.php';

$attemptPath = (string) ($argv[1] ?? '');
$acquiredPath = (string) ($argv[2] ?? '');
if ($attemptPath === '' || $acquiredPath === '') {
    exit(2);
}

file_put_contents($attemptPath, 'waiting', LOCK_EX);
$lock = app_glpi_sync_lock_acquire(5);
try {
    file_put_contents($acquiredPath, 'acquired', LOCK_EX);
    usleep(100000);
} finally {
    app_glpi_sync_lock_release($lock);
}
