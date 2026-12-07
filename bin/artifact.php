<?php

declare(strict_types=1);

use CCS\Recovery\SignedBundle;

require dirname(__DIR__).'/bootstrap.php';
umask(0077);
$argv ??= [];
try {
    [$program,$action,$role,$scope,$dir,$cert] = $argv + array_fill(0,6,'');
    if ($action === 'sign-release' && $role === 'release' && count($argv) === 9) {
        $sequence = filter_var($argv[6],FILTER_VALIDATE_INT);
        if ($sequence === false || $sequence < 1) {
            throw new RuntimeException('Expected positive release sequence.');
        }
        $bytes = file_get_contents($argv[7]);
        $metadata = $bytes === false ? null : json_decode($bytes,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($metadata)) {
            throw new RuntimeException('Release metadata file unavailable.');
        }
        SignedBundle::sign($dir,$role,$scope,$sequence,$metadata,$cert,$argv[8]);
    } elseif (in_array($action,['enroll','advance','verify'],true) && count($argv) === ($action === 'verify' ? 8 : 7)) {
        $parent = $action === 'verify' ? dirname($argv[7]) : sys_get_temp_dir();
        $stage = $parent.'/.ccs-artifact-'.bin2hex(random_bytes(16));
        SignedBundle::copy($dir,$stage,$role,$cert);
        try {
            $id = SignedBundle::inspect($stage,$role,$scope,$cert);
            if ($action === 'verify' && file_exists($argv[7])) {
                throw new RuntimeException('Verified destination must be new.');
            }
            SignedBundle::checkpoint($argv[6],$id,$action);
            if ($action === 'verify' && !rename($stage,$argv[7])) {
                throw new RuntimeException('Could not publish verified artifacts.');
            }
        } finally {
            if (is_dir($stage)) {
                SignedBundle::discard($stage);
            }
        }
    } else {
        throw new RuntimeException('Invalid artifact command.');
    }
    echo "Artifact command completed.\n";
} catch (Throwable $failure) {
    fwrite(STDERR,'Artifact command failed ('.get_class($failure).").\n");
    exit(1);
}
