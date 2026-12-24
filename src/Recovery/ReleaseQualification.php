<?php

declare(strict_types=1);

namespace CCS\Recovery;

use CCS\Configuration\DocumentJson;
use RuntimeException;

/** Release evidence is collected by the protected builder and reviewed by the offline signer. */
final class ReleaseQualification
{
    public const GATES = [
        'source', 'regression', 'staticAnalysis', 'coverage', 'mutation', 'security',
        'scans', 'reproducibility', 'provenance', 'transport', 'soak', 'recovery', 'independentReview',
    ];

    /** @return array<array-key,mixed> */
    private static function document(string $path, ?string $digest = null): array
    {
        $input = is_link($path) || !is_file($path) ? false : file_get_contents($path, length:1048577);
        if ($input === false || strlen($input) > 1048576) {
            throw new RuntimeException('Qualification evidence missing or oversized.');
        }
        if ($digest !== null && !hash_equals($digest,hash('sha512',$input))) {
            throw new RuntimeException('Qualification report digest mismatch.');
        }
        DocumentJson::decode($input,32,uniqueMembers:true);
        $data = json_decode($input,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid qualification document.');
        }
        return $data;
    }

    /** @param array<array-key,mixed> $metadata */
    public static function verify(string $file, array $metadata, ?string $reports = null): void
    {
        $manifest = self::document($file);
        $gates = $manifest['gates'] ?? null;
        if (($manifest['format'] ?? null) !== 1 || !is_string($manifest['sourceCommit'] ?? null) ||
            !preg_match('/^[0-9a-f]{40}$/D',$manifest['sourceCommit']) ||
            $manifest['sourceCommit'] !== ($metadata['sourceCommit'] ?? null) ||
            !is_array($metadata['images'] ?? null) || ($manifest['images'] ?? null) !== $metadata['images'] ||
            !is_array($gates) || count($gates) !== count(self::GATES)) {
            throw new RuntimeException('Qualification subject or mandatory gate set mismatch.');
        }
        foreach (self::GATES as $gate) {
            $entry = $gates[$gate] ?? null;
            if (!is_array($entry) || ($entry['status'] ?? null) !== 'passed' ||
                !is_string($entry['sha512'] ?? null) || !preg_match('/^[0-9a-f]{128}$/D',$entry['sha512'])) {
                throw new RuntimeException("Missing passing evidence for $gate.");
            }
            if ($reports !== null) {
                $path = "$reports/$gate.json";
                $report = self::document($path,$entry['sha512']);
                $evidence = $report['evidence'] ?? null;
                if (!is_array($evidence) || !$evidence || is_link("$reports/$gate")) {
                    throw new RuntimeException("Missing supporting artifacts for $gate.");
                }
                foreach ($evidence as $name=>$digest) {
                    if (!is_string($name) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D',$name) ||
                        !is_string($digest) || !preg_match('/^[a-f0-9]{128}$/D',$digest)) {
                        throw new RuntimeException("Invalid supporting artifact for $gate.");
                    }
                    $artifact = "$reports/$gate/$name";
                    if (!is_file($artifact) || is_link($artifact) || hash_file('sha512',$artifact) !== $digest) {
                        throw new RuntimeException("Supporting artifact digest mismatch for $gate.");
                    }
                }
                if ($gate === 'recovery') {
                    $name = 'tier1-drill.json';
                    if (!is_string($evidence[$name] ?? null)) {
                        throw new RuntimeException('Missing two-host recovery drill.');
                    }
                    $drill = self::document("$reports/$gate/$name",$evidence[$name]);
                    if (($drill['sourceCommit'] ?? null) !== $manifest['sourceCommit'] ||
                        ($drill['images'] ?? null) !== $metadata['images'] ||
                        TierOneRecovery::measure($drill) !== ($report['metrics'] ?? null)) {
                        throw new RuntimeException('Recovery drill subject or measurements differ from the recovery report.');
                    }
                }
                if (($report['gate'] ?? null) !== $gate || ($report['status'] ?? null) !== 'passed' ||
                    ($report['sourceCommit'] ?? null) !== $manifest['sourceCommit'] ||
                    ($report['images'] ?? null) !== $metadata['images'] ||
                    ($report['metrics'] ?? null) !== ($entry['metrics'] ?? null)) {
                    throw new RuntimeException("Report subject or outcome mismatch for $gate.");
                }
            }
            $metrics = $entry['metrics'] ?? null;
            if (!is_array($metrics)) {
                throw new RuntimeException("Missing metrics for $gate.");
            }
            self::metrics($gate,$metrics);
        }
    }

    /** @param array<array-key,mixed> $metrics */
    private static function metrics(string $gate, array $metrics): void
    {
        $zero = match ($gate) {
            'regression'=>['failures','errors','skipped'],
            'staticAnalysis'=>['maxDiagnostics'],
            'mutation'=>['unreviewedSurvivors','unresolvedTestDeficiencies'],
            'scans'=>['unacceptedHigh','unacceptedCritical','secretLeaks'],
            'soak'=>['lostOperations','integrityFailures'],
            default=>[],
        };
        foreach ($zero as $field) {
            if (($metrics[$field] ?? null) !== 0) {
                throw new RuntimeException("Unmet $gate criterion $field.");
            }
        }
        $minimum = match ($gate) {
            'regression'=>['tests'=>1,'assertions'=>1],
            'soak'=>['continuousSeconds'=>86400,'completedReads'=>1,'completedWrites'=>1],
            'recovery'=>['verifiedRestoredWrites'=>1,'historicalVersions'=>2,'outstandingOperations'=>1],
            default=>[],
        };
        foreach ($minimum as $field=>$limit) {
            if (!is_int($metrics[$field] ?? null) || $metrics[$field] < $limit) {
                throw new RuntimeException("Insufficient $gate measurement $field.");
            }
        }
        if ($gate === 'recovery') {
            foreach (['rpoUpperBoundUs','rtoUs'] as $field) {
                $value = $metrics[$field] ?? null;
                if (!is_int($value) || $value <= 0 || $value >= 900000000) {
                    throw new RuntimeException("Unmet recovery criterion $field.");
                }
            }
        }
        $ratios = match ($gate) {
            'coverage'=>['overallLines'=>90,'overallBranches'=>85,'criticalLines'=>95,'criticalBranches'=>90],
            'mutation'=>['criticalMutants'=>90],
            default=>[],
        };
        foreach ($ratios as $field=>$threshold) {
            $value = $metrics[$field] ?? null;
            if (!is_array($value) || !is_int($hit = $value['covered'] ?? null) ||
                !is_int($total = $value['applicable'] ?? null) || $total < 1 || $hit < 0 || $hit > $total ||
                $hit / $total < $threshold / 100) {
                throw new RuntimeException("Insufficient $gate ratio $field.");
            }
        }
        $required = match ($gate) {
            'source'=>['cleanCheckout','guideVerified'],
            'regression'=>['exactImage'],
            'staticAnalysis'=>['maximumLevel','productionEntryPoints'],
            'coverage'=>['allProductionFiles','childProcesses'],
            'mutation'=>['securityCriticalCatalogReviewed'],
            'security'=>['authorization','cryptography','faultRecovery'],
            'scans'=>['sourceSecrets','imageSecrets','dependencyScan','allImageScans'],
            'reproducibility'=>['independentCleanBuilds','packageInventoriesMatch'],
            'provenance'=>['protectedBuilder','sourceVerified','sbomVerified'],
            'transport'=>['allEnabledBoundaries','revocation','downgradeRejection','postgres187CertificateOnly'],
            'soak'=>['strictTransport','predeclaredObjectivesMet','resourcesBounded'],
            'recovery'=>['independentHost','sourceFenced','freshKeys','restoredAccess','recoveryObjectivesMet',
                'postBackupCredentialChange','reconciledBeforePromotion','outstandingWorkRecovered'],
            'independentReview'=>['humanReview','cryptographyReviewed','findingsClosed'],
            default=>throw new RuntimeException('Unknown qualification gate.'),
        };
        foreach ($required as $field) {
            if (($metrics[$field] ?? null) !== true) {
                throw new RuntimeException("Unverified $gate requirement $field.");
            }
        }
    }
}
