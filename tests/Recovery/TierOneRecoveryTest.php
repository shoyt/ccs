<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\TierOneRecovery;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TierOneRecoveryTest extends TestCase
{
    /** Synthetic inputs used exclusively to exercise the evidence validator. */
    public static function transcript(): array
    {
        return [
            'sourceHost'=>hash('sha256','source'),'targetHost'=>hash('sha256','restore'),
            'sourceWrapKeySha256'=>hash('sha256','old'),'targetWrapKeySha256'=>hash('sha256','new'),
            'sourceHistorySha256'=>hash('sha256','history'),'targetHistorySha256'=>hash('sha256','history'),
            'sourceOutstandingSha256'=>hash('sha256','outbox'),'reconciledOutstandingSha256'=>hash('sha256','outbox'),
            'backupVerifiedUs'=>1,'credentialChangedUs'=>2,'watermarkStartedUs'=>3,'watermarkCommittedUs'=>4,
            'outageUs'=>900000002,'sourceFencedUs'=>900000003,'restoredUs'=>900000004,'reconciledUs'=>900000005,
            'promotedUs'=>900000006,'writeReadBackUs'=>1800000001,
            'applications'=>2,'owners'=>2,'historicalVersions'=>8,'outstandingOperations'=>3,'postPromotionWriteReadbacks'=>1,
            'currentClientReads'=>2,'deferredOperations'=>1,'retainedBackups'=>2,'pendingRegistrations'=>1,'pendingCallbacks'=>1,
            'duplicateEffects'=>0,'rotatedCredentialAccepted'=>true,'oldCredentialDenied'=>true,'oldBearerDenied'=>true,
            'savedCodesRetired'=>true,'ownerHistoryRead'=>true,'serviceGrantsVerified'=>true,'watermarkReadBack'=>true,
            'callbackReceiptsReconciled'=>true,'acceptedOperationsReconciled'=>true,'fenceVerified'=>true,
            'postPromotionCredentialVerified'=>true,'postRecoveryBackupVerified'=>true,'targetHealthy'=>true,
        ];
    }

    public function testBothClocksAndEveryRequiredObservation(): void
    {
        $sample = self::transcript();
        $result = TierOneRecovery::measure($sample);
        self::assertSame(899999999,$result['rpoUpperBoundUs']);
        self::assertSame(899999999,$result['rtoUs']);
        foreach ($sample as $field=>$_) {
            $incomplete = $sample;
            unset($incomplete[$field]);
            try {
                TierOneRecovery::measure($incomplete);
                self::fail("Missing $field accepted");
            } catch (RuntimeException $error) {
                self::assertStringContainsString($field,$error->getMessage());
            }
        }
        foreach ([
            ['outageUs'=>900000003,'sourceFencedUs'=>900000004,'restoredUs'=>900000005,'reconciledUs'=>900000006,'promotedUs'=>900000007],
            ['writeReadBackUs'=>1800000002],['sourceHost'=>$sample['targetHost']],
            ['targetHost'=>'invalid fingerprint'],['historicalVersions'=>1],
            ['sourceWrapKeySha256'=>$sample['targetWrapKeySha256']],['reconciledUs'=>$sample['promotedUs']],
            ['sourceHistorySha256'=>hash('sha256','gap')],['sourceOutstandingSha256'=>hash('sha256','missing')],
            ['duplicateEffects'=>1],['oldCredentialDenied'=>false],['rotatedCredentialAccepted'=>false],
        ] as $change) {
            try {
                TierOneRecovery::measure($change+$sample);
                self::fail('Unsafe recovery evidence accepted');
            } catch (RuntimeException $error) {
                self::assertNotSame('',$error->getMessage());
            }
        }
    }
}
