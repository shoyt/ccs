<?php

declare(strict_types=1);

namespace CCS\Recovery;

use RuntimeException;

/** Validates the measured transcript from the staging observer before the offline signer accepts it. */
final class TierOneRecovery
{
    /** @param array<array-key,mixed> $drill
     *  @return array<string,int|bool>
     */
    public static function measure(array $drill): array
    {
        foreach (['sourceHost','targetHost','sourceHistorySha256','targetHistorySha256',
            'sourceOutstandingSha256','reconciledOutstandingSha256','sourceWrapKeySha256','targetWrapKeySha256'] as $field) {
            if (!is_string($drill[$field] ?? null) || !preg_match('/^[0-9a-f]{64}$/D',$drill[$field])) {
                throw new RuntimeException("Missing recovery identity $field.");
            }
        }
        if ($drill['sourceHost'] === $drill['targetHost'] || $drill['sourceWrapKeySha256'] === $drill['targetWrapKeySha256'] ||
            $drill['sourceHistorySha256'] !== $drill['targetHistorySha256'] ||
            $drill['sourceOutstandingSha256'] !== $drill['reconciledOutstandingSha256']) {
            throw new RuntimeException('Recovery host, key, history or outstanding operation reconciliation failed.');
        }
        // All samples are offsets on one external monotonic clock. Readback includes async commit.
        $previous = -1;
        $times = [];
        foreach (['backupVerifiedUs','credentialChangedUs','watermarkStartedUs','watermarkCommittedUs','outageUs',
            'sourceFencedUs','restoredUs','reconciledUs','promotedUs','writeReadBackUs'] as $field) {
            $instant = $drill[$field] ?? null;
            if (!is_int($instant) || $instant <= $previous) {
                throw new RuntimeException("Missing or misordered recovery measurement $field.");
            }
            $previous = $instant;
            $times[$field] = $instant;
        }
        $counts = [];
        foreach (['applications'=>2,'owners'=>2,'historicalVersions'=>2,'outstandingOperations'=>1,
            'postPromotionWriteReadbacks'=>1,'currentClientReads'=>1,'deferredOperations'=>1,'retainedBackups'=>2,
            'pendingRegistrations'=>1,'pendingCallbacks'=>1,'duplicateEffects'=>0] as $field=>$minimum) {
            $v = $drill[$field] ?? null;
            if (!is_int($v) || $v < $minimum || ($field === 'duplicateEffects' && $v !== 0)) {
                throw new RuntimeException("Incomplete recovery observation $field.");
            }
            $counts[$field] = $v;
        }
        foreach (['rotatedCredentialAccepted','oldCredentialDenied','oldBearerDenied','savedCodesRetired',
            'ownerHistoryRead','serviceGrantsVerified','watermarkReadBack','callbackReceiptsReconciled',
            'acceptedOperationsReconciled','fenceVerified','postPromotionCredentialVerified',
            'postRecoveryBackupVerified','targetHealthy'] as $field) {
            if (($drill[$field] ?? null) !== true) {
                throw new RuntimeException("Unverified recovery observation $field.");
            }
        }
        $rpo = $times['outageUs'] - $times['watermarkStartedUs'];
        $rto = $times['writeReadBackUs'] - $times['outageUs'];
        if ($rpo >= 900000000 || $rto >= 900000000) {
            throw new RuntimeException('Tier 1 recovery exceeded its strict 900 second objective.');
        }
        return [
            'verifiedRestoredWrites'=>$counts['postPromotionWriteReadbacks'],'historicalVersions'=>$counts['historicalVersions'],
            'outstandingOperations'=>$counts['outstandingOperations'],'rpoUpperBoundUs'=>$rpo,'rtoUs'=>$rto,
            'independentHost'=>true,'sourceFenced'=>true,'freshKeys'=>true,'restoredAccess'=>true,'recoveryObjectivesMet'=>true,
            'postBackupCredentialChange'=>true,'reconciledBeforePromotion'=>true,'outstandingWorkRecovered'=>true,
        ];
    }
}
