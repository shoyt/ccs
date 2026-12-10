<?php
declare(strict_types=1);

// The parent starts this dedicated process with the native sleep function disabled.
// Advance one scheduler interval without waiting a minute or interrupting the worker.
if (function_exists('sleep')) {
    throw new LogicException('Run the scheduler fixture with native sleep disabled.');
} else {
    function sleep(int $seconds): int
    {
        static $iterations = 0;
        if ($seconds !== 60 || ++$iterations > 2) {throw new LogicException('Unexpected retry interval.');}
        $state = getenv('CCS_SCHEDULE_DIR').'/backup';
        if ($iterations === 1) {
            if (!is_file($state.'.failed') || is_file($state)) {throw new LogicException('Missing failed backup state.');}
            putenv('PATH='.getenv('CCS_HEALTHY_PATH'));
            return 0;
        }
        $saved = json_decode(file_get_contents($state),true,flags:JSON_THROW_ON_ERROR);
        if ($saved['status'] !== 'completed') {throw new LogicException('Scheduler did not recover.');}
        exit(0);
    }
}

$argv = [__FILE__,'backup'];
require '/app/bin/schedule-backup.php';
