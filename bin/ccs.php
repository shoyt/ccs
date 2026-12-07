<?php

declare(strict_types=1);

use CCS\Runtime;

require dirname(__DIR__) . '/bootstrap.php';
umask(0077);
try {
    switch ($argv[1] ?? '') {
        case 'keys:init':
            Runtime::keys()->initialize();
            break;
        case 'keys:rotate':
            Runtime::keys()->load(true);
            break;
        case 'keys:upgrade-usage':
        case 'keys:upgrade-signing':
            \CCS\Persistence\Migrations::apply(Runtime::db());
            Runtime::keys()->upgradeSigning();
            break;
        case 'migrate':
            \CCS\Persistence\Migrations::apply(Runtime::db());
            break;
        case 'keys:rewrap':
            [$crypto,,,$kid] = Runtime::keys()->load();
            $db = Runtime::db();
            while (\CCS\Workers\Maintenance::rewrap($db, $crypto, $kid) > 0) {
                // A batch commits independently and can be resumed after an interruption.
            }
            break;
        default:
            fwrite(STDERR, "Usage: php bin/ccs.php keys:init|keys:rotate|keys:upgrade-signing|keys:rewrap|migrate\n");
            exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Command failed (' . get_class($e) . ").\n");
    exit(1);
}
