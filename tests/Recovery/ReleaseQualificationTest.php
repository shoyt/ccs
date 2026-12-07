<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\ReleaseQualification;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReleaseQualificationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ccs-evidence-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->dir,0700));
    }

    protected function tearDown(): void
    {
        foreach (ReleaseQualification::GATES as $gate) {
            if (is_dir("$this->dir/$gate")) {
                unlink("$this->dir/$gate/receipt.txt");
                rmdir("$this->dir/$gate");
            }
            if (is_file("$this->dir/$gate.json")) {
                unlink("$this->dir/$gate.json");
            }
        }
        if (file_exists("$this->dir/qualification.json")) {
            unlink("$this->dir/qualification.json");
        }
        rmdir($this->dir);
    }

    public function testGateBindsEvidenceAndEnforcesAcceptanceThresholds(): void
    {
        $subject = ['sourceCommit'=>str_repeat('a',40),'images'=>array_fill_keys(['application','postgres','rabbitmq'],'sha256:'.str_repeat('b',64))];
        $coverage = ['overallLines'=>90,'overallBranches'=>85,'criticalLines'=>95,'criticalBranches'=>90];
        $row = static fn (int $hits): array => ['covered'=>$hits,'applicable'=>100];
        $metrics = [
            'source'=>['cleanCheckout'=>true,'guideVerified'=>true],
            'regression'=>['failures'=>0,'errors'=>0,'skipped'=>0,'tests'=>1,'assertions'=>2,'exactImage'=>true],
            'staticAnalysis'=>['maxDiagnostics'=>0,'maximumLevel'=>true,'productionEntryPoints'=>true],
            'coverage'=>array_map($row,$coverage)+['allProductionFiles'=>true,'childProcesses'=>true],
            'mutation'=>['unreviewedSurvivors'=>0,'unresolvedTestDeficiencies'=>0,'criticalMutants'=>$row(90),'securityCriticalCatalogReviewed'=>true],
            'security'=>['authorization'=>true,'cryptography'=>true,'faultRecovery'=>true],
            'scans'=>['unacceptedHigh'=>0,'unacceptedCritical'=>0,'secretLeaks'=>0,'sourceSecrets'=>true,'imageSecrets'=>true,'dependencyScan'=>true,'allImageScans'=>true],
            'reproducibility'=>['independentCleanBuilds'=>true,'packageInventoriesMatch'=>true],
            'provenance'=>['protectedBuilder'=>true,'sourceVerified'=>true,'sbomVerified'=>true],
            'transport'=>['allEnabledBoundaries'=>true,'revocation'=>true,'downgradeRejection'=>true],
            'soak'=>['lostOperations'=>0,'integrityFailures'=>0,'continuousSeconds'=>86400,'completedReads'=>1,'completedWrites'=>1,
                'strictTransport'=>true,'predeclaredObjectivesMet'=>true,'resourcesBounded'=>true],
            'recovery'=>['verifiedRestoredWrites'=>1,'independentHost'=>true,'sourceFenced'=>true,'freshKeys'=>true,'restoredAccess'=>true,'recoveryObjectivesMet'=>true],
            'independentReview'=>['humanReview'=>true,'cryptographyReviewed'=>true,'findingsClosed'=>true],
        ];
        $manifest = $subject + ['format'=>1];
        foreach ($metrics as $gate=>$values) {
            mkdir("$this->dir/$gate",0700);
            $raw = "$gate synthetic fixture";
            file_put_contents("$this->dir/$gate/receipt.txt",$raw);
            $report = json_encode($subject+['gate'=>$gate,'metrics'=>$values,'status'=>'passed','evidence'=>['receipt.txt'=>hash('sha512',$raw)]],JSON_THROW_ON_ERROR);
            file_put_contents("$this->dir/$gate.json",$report);
            $manifest['gates'][$gate] = ['sha512'=>hash('sha512',$report),'status'=>'passed','metrics'=>$values];
        }
        $path = "$this->dir/qualification.json";
        file_put_contents($path,json_encode($manifest,JSON_THROW_ON_ERROR));
        ReleaseQualification::verify($path,$subject,$this->dir);
        foreach ($metrics as $gate=>$values) {
            foreach ($values as $field=>$value) {
                $invalid = is_array($value)
                    ? [null,['covered'=>'95','applicable'=>100],['covered'=>-1,'applicable'=>100],
                        ['covered'=>101,'applicable'=>100],['covered'=>95,'applicable'=>null]]
                    : [is_bool($value) ? false : ($value === 0 ? 1 : 0),null];
                foreach ($invalid as $replacement) {
                    $changed = $manifest;
                    $changed['gates'][$gate]['metrics'][$field] = $replacement;
                    file_put_contents($path,json_encode($changed,JSON_THROW_ON_ERROR));
                    try {
                        ReleaseQualification::verify($path,$subject);
                    } catch (RuntimeException $error) {
                        self::assertStringContainsString("$gate",$error->getMessage());
                        self::assertStringContainsString("$field",$error->getMessage());
                        continue;
                    }
                    self::fail("Accepted incorrect $gate measurement $field");
                }
            }
        }
        foreach (['gate'=>'other','sourceCommit'=>str_repeat('c',40),'images'=>[],'status'=>'pending','metrics'=>[],'evidence'=>[]] as $field=>$value) {
            $original = file_get_contents("$this->dir/source.json");
            $report = json_decode($original,true,flags:JSON_THROW_ON_ERROR);
            $report[$field] = $value;
            $raw = json_encode($report,JSON_THROW_ON_ERROR);
            file_put_contents("$this->dir/source.json",$raw);
            $changed = $manifest;
            $changed['gates']['source']['sha512'] = hash('sha512',$raw);
            file_put_contents($path,json_encode($changed,JSON_THROW_ON_ERROR));
            try {
                ReleaseQualification::verify($path,$subject,$this->dir);
                self::fail("Accepted inconsistent report $field");
            } catch (RuntimeException $error) {
                self::assertStringContainsString($field === 'evidence' ? 'Missing supporting artifacts' : 'Report subject or outcome mismatch',$error->getMessage());
            } finally {
                file_put_contents("$this->dir/source.json",$original);
            }
        }
        foreach ([
            ['coverage','overallLines',$row(89)], ['coverage','overallBranches',$row(84)],
            ['coverage','criticalLines',$row(94)], ['coverage','criticalBranches',$row(89)],
            ['mutation','criticalMutants',$row(89)], ['mutation','criticalMutants',['covered'=>0,'applicable'=>0]],
            ['regression','skipped',1], ['staticAnalysis','maxDiagnostics',1], ['soak','continuousSeconds',86399],
            ['soak','strictTransport',false], ['independentReview','humanReview',false],
        ] as [$gate,$metric,$value]) {
            $changed = $manifest;
            $changed['gates'][$gate]['metrics'][$metric] = $value;
            file_put_contents($path,json_encode($changed,JSON_THROW_ON_ERROR));
            try {
                ReleaseQualification::verify($path,$subject);
            } catch (RuntimeException $error) {
                self::assertStringContainsString($gate,$error->getMessage());
                continue;
            }
            self::fail("Accepted invalid $gate $metric.");
        }
        file_put_contents($path,json_encode($manifest,JSON_THROW_ON_ERROR));
        file_put_contents("$this->dir/soak/receipt.txt",'changed');
        $this->expectExceptionMessage('Supporting artifact digest mismatch for soak');
        ReleaseQualification::verify($path,$subject,$this->dir);
    }
}
