<?php

declare(strict_types=1);

namespace CCS\Recovery;

final class BackupSchedule
{
    public static function interval(): int
    {
        $setting = getenv('CCS_BACKUP_INTERVAL_SECONDS');
        if ($setting === false || $setting === '') {
            return 86400;
        }
        $seconds = filter_var($setting,FILTER_VALIDATE_INT,['options'=>['min_range'=>60,'max_range'=>86400]]);
        if ($seconds === false) {
            throw new \InvalidArgumentException('Backup interval must be between 60 and 86400 seconds.');
        }
        return $seconds;
    }
}
