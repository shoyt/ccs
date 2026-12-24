<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\ReleaseQualification;
use CCS\Recovery\SignedBundle;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReleaseQualificationTest extends TestCase
{
    private string $dir;

    public function testMissingOversizedAndScalarQualificationDocumentsAreRejected(): void
    {
        $path = "$this->dir/qualification.json";
        foreach ([
            [null,'Qualification evidence missing or oversized.'],
            [str_repeat(' ',1048576).'0','Qualification evidence missing or oversized.'],
            ['true','Invalid qualification document.'],
            ['{}','Qualification subject or mandatory gate set mismatch.'],
        ] as [$content,$reason]) {
            if ($content !== null) {file_put_contents($path,$content);}
            try {
                ReleaseQualification::verify($path,[]);
                self::fail('Incomplete qualification evidence accepted.');
            } catch (RuntimeException $error) {
                self::assertSame($reason,$error->getMessage());
            }
        }
    }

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
                if (is_file("$this->dir/$gate/tier1-drill.json")) {unlink("$this->dir/$gate/tier1-drill.json");}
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

    private function writeQualificationFixture(): array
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
            'transport'=>['allEnabledBoundaries'=>true,'revocation'=>true,'downgradeRejection'=>true,'postgres187CertificateOnly'=>true],
            'soak'=>['lostOperations'=>0,'integrityFailures'=>0,'continuousSeconds'=>86400,'completedReads'=>1,'completedWrites'=>1,
                'strictTransport'=>true,'predeclaredObjectivesMet'=>true,'resourcesBounded'=>true],
            'recovery'=>\CCS\Recovery\TierOneRecovery::measure(TierOneRecoveryTest::transcript()),
            'independentReview'=>['humanReview'=>true,'cryptographyReviewed'=>true,'findingsClosed'=>true],
        ];
        $manifest = $subject + ['format'=>1];
        foreach ($metrics as $gate=>$values) {
            mkdir("$this->dir/$gate",0700);
            $raw = "$gate synthetic fixture";
            file_put_contents("$this->dir/$gate/receipt.txt",$raw);
            $evidence = ['receipt.txt'=>hash('sha512',$raw)];
            if ($gate === 'recovery') {
                $drill = json_encode($subject + TierOneRecoveryTest::transcript(),JSON_THROW_ON_ERROR);
                file_put_contents("$this->dir/$gate/tier1-drill.json",$drill);
                $evidence['tier1-drill.json'] = hash('sha512',$drill);
            }
            $report = json_encode($subject+['gate'=>$gate,'metrics'=>$values,'status'=>'passed','evidence'=>$evidence],JSON_THROW_ON_ERROR);
            file_put_contents("$this->dir/$gate.json",$report);
            $manifest['gates'][$gate] = ['sha512'=>hash('sha512',$report),'status'=>'passed','metrics'=>$values];
        }
        $path = "$this->dir/qualification.json";
        file_put_contents($path,json_encode($manifest,JSON_THROW_ON_ERROR));
        return $manifest;
    }

    public function testQualificationRefusesMissingReceiptAndAcceptsItsReturn(): void
    {
        $manifest = $this->writeQualificationFixture();
        $subject = ['sourceCommit'=>$manifest['sourceCommit'],'images'=>$manifest['images']];
        $path = "$this->dir/qualification.json";
        $receipt = "$this->dir/transport/receipt.txt";
        rename($receipt,$receipt.'.saved');
        try {
            try {
                ReleaseQualification::verify($path,$subject,$this->dir);
                self::fail('Accepted missing transport evidence.');
            } catch (RuntimeException $error) {
                self::assertSame('Supporting artifact digest mismatch for transport.',$error->getMessage());
            }
        } finally {
            rename($receipt.'.saved',$receipt);
        }
        ReleaseQualification::verify($path,$subject,$this->dir);
    }

    public function testRecoveryReportMustBindItsDrillToTheReleaseAndMeasuredTimings(): void
    {
        $manifest = $this->writeQualificationFixture();
        $subject = ['sourceCommit'=>$manifest['sourceCommit'], 'images'=>$manifest['images']];
        $reportPath = "$this->dir/recovery.json";
        $drillPath = "$this->dir/recovery/tier1-drill.json";
        $original = json_decode(file_get_contents($reportPath), true, flags: JSON_THROW_ON_ERROR);
        $transcript = $subject + TierOneRecoveryTest::transcript();
        foreach ([null, ['sourceCommit'=>str_repeat('d',40)], ['images'=>[]], ['writeReadBackUs'=>1800000000]] as $change) {
            $report = $original;
            if ($change === null) {
                unset($report['evidence']['tier1-drill.json']);
            } else {
                file_put_contents($drillPath, json_encode(array_replace($transcript,$change), JSON_THROW_ON_ERROR));
                $report['evidence']['tier1-drill.json'] = hash_file('sha512',$drillPath);
            }
            file_put_contents($reportPath, json_encode($report, JSON_THROW_ON_ERROR));
            $manifest['gates']['recovery']['sha512'] = hash_file('sha512',$reportPath);
            $path = "$this->dir/qualification.json";
            file_put_contents($path,json_encode($manifest, JSON_THROW_ON_ERROR));
            try {
                ReleaseQualification::verify($path, $subject, $this->dir);
                self::fail('Qualified a recovery report without matching measurements for this release.');
            } catch (RuntimeException $error) {
                self::assertSame($change === null ? 'Missing two-host recovery drill.'
                    : 'Recovery drill subject or measurements differ from the recovery report.', $error->getMessage());
            }
        }
    }

    public function testStableReleaseRequiresCertificateOnlyTransport(): void
    {
        $manifest = $this->writeQualificationFixture();
        $subject = ['sourceCommit'=>$manifest['sourceCommit'],'images'=>$manifest['images']];
        $path = "$this->dir/qualification.json";
        unset($manifest['gates']['transport']['metrics']['postgres187CertificateOnly']);
        foreach ([[],['postgres187CertificateOnly'=>false],['postgres187CertificateOnly'=>'true']] as $invalid) {
            $changed = $manifest;
            $changed['gates']['transport']['metrics'] += $invalid;
            file_put_contents($path,json_encode($changed,JSON_THROW_ON_ERROR));
            try {
                ReleaseQualification::verify($path,$subject);
                self::fail('Accepted release without a passing PostgreSQL certificate-only check.');
            } catch (RuntimeException $error) {
                self::assertSame('Unverified transport requirement postgres187CertificateOnly.',$error->getMessage());
            }
        }
        $manifest['gates']['transport']['metrics']['postgres187CertificateOnly'] = true;
        file_put_contents($path,json_encode($manifest,JSON_THROW_ON_ERROR));
        ReleaseQualification::verify($path,$subject,$this->dir);
    }

    public function testReleaseReviewRequiresEveryGateAndNamedEvidence(): void
    {
        $manifest = $this->writeQualificationFixture();
        $subject = ['sourceCommit'=>$manifest['sourceCommit'], 'images'=>$manifest['images']];
        $path = "$this->dir/qualification.json";
        foreach ([['format'=>2],['sourceCommit'=>null],['sourceCommit'=>'invalid'],
            ['sourceCommit'=>str_repeat('d',40)],['images'=>[]],['gates'=>null],['gates'=>[]]] as $change) {
            file_put_contents($path,json_encode(array_replace($manifest,$change),JSON_THROW_ON_ERROR));
            try {
                ReleaseQualification::verify($path,$subject,$this->dir);
                self::fail('Qualified mismatched build or gate inventory.');
            } catch (RuntimeException $error) {
                self::assertSame('Qualification subject or mandatory gate set mismatch.',$error->getMessage());
            }
        }
        $transport = $manifest['gates']['transport'];
        foreach ([null, [], array_replace($transport,['status'=>'failed']),
            array_replace($transport,['sha512'=>null]),array_replace($transport,['sha512'=>str_repeat('z',128)])] as $invalid) {
            $changed = $manifest;
            $changed['gates']['transport'] = $invalid;
            file_put_contents($path,json_encode($changed,JSON_THROW_ON_ERROR));
            try {
                ReleaseQualification::verify($path,$subject,$this->dir);
                self::fail('Accepted missing or failed transport evidence.');
            } catch (RuntimeException $error) {
                self::assertSame('Missing passing evidence for transport.',$error->getMessage());
            }
        }
        $reportFile = "$this->dir/transport.json";
        $original = json_decode(file_get_contents($reportFile),true,flags:JSON_THROW_ON_ERROR);
        $digest = $original['evidence']['receipt.txt'];
        foreach ([null,'receipt.txt'] as $evidence) {
            $report = json_encode(array_replace($original,['evidence'=>$evidence]),JSON_THROW_ON_ERROR);
            file_put_contents($reportFile,$report);
            $manifest['gates']['transport']['sha512'] = hash('sha512',$report);
            file_put_contents($path,json_encode($manifest,JSON_THROW_ON_ERROR));
            try {
                ReleaseQualification::verify($path,$subject,$this->dir);
                self::fail('Accepted a report without its evidence map.');
            } catch (RuntimeException $error) {
                self::assertSame('Missing supporting artifacts for transport.',$error->getMessage());
            }
        }
        foreach ([[0=>$digest],['../receipt.txt'=>$digest],['receipt.txt'=>null],['receipt.txt'=>'abc']] as $invalid) {
            $report = json_encode(array_replace($original,['evidence'=>$invalid]),JSON_THROW_ON_ERROR);
            file_put_contents($reportFile,$report);
            $manifest['gates']['transport']['sha512'] = hash('sha512',$report);
            file_put_contents($path,json_encode($manifest,JSON_THROW_ON_ERROR));
            try {
                ReleaseQualification::verify($path,$subject,$this->dir);
                self::fail('Accepted invalid supporting evidence.');
            } catch (RuntimeException $error) {
                self::assertSame('Invalid supporting artifact for transport.',$error->getMessage());
            }
        }
        unset($manifest['gates']['transport']['metrics']);
        file_put_contents($path,json_encode($manifest,JSON_THROW_ON_ERROR));
        $this->expectExceptionMessage('Missing metrics for transport.');
        ReleaseQualification::verify($path,$subject);
    }

    public function testStableSignerRequiresReviewedReportsAndBindsThemToTheRelease(): void
    {
        $manifest = $this->writeQualificationFixture();
        $metadata = ['version'=>'1.0.0','sourceCommit'=>$manifest['sourceCommit'],'platform'=>'linux/amd64','images'=>$manifest['images']];
        $bundle = "$this->dir/bundle";
        $cert = "$this->dir/cert";
        $key = "$this->dir/key";
        $previous = getenv('CCS_QUALIFICATION_REPORTS');
        mkdir($bundle,0700);
        try {
            foreach (SignedBundle::RELEASE as $name) {
                if ($name === 'qualification.json') {
                    copy("$this->dir/$name","$bundle/$name");
                } else {
                    file_put_contents("$bundle/$name","synthetic $name");
                }
            }
            $sign = static fn() => SignedBundle::sign($bundle,'release','test',1,$metadata,$cert,$key);
            putenv('CCS_QUALIFICATION_REPORTS');
            try {
                $sign();
                self::fail('Signed stable release without its reports.');
            } catch (RuntimeException $error) {
                self::assertSame('Stable signing requires the reviewed qualification reports.',$error->getMessage());
                self::assertFileDoesNotExist("$bundle/manifest.json");
            }
            putenv('CCS_QUALIFICATION_REPORTS='.$this->dir);
            $process = proc_open(['openssl','req','-x509','-newkey','ML-DSA-65','-noenc','-days','1',
                '-subj','/CN=Disposable-Release','-addext','keyUsage=critical,digitalSignature','-keyout',$key,'-out',$cert],
                [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
            self::assertSame(0,proc_close($process));
            $sign();
            $identity = SignedBundle::inspect($bundle,'release','test',$cert);
            self::assertSame('1.0.0',$identity['artifact']);
            self::assertSame(hash_file('sha512',"$bundle/manifest.json"),$identity['manifestSha512']);
            file_put_contents("$bundle/qualification.json","\n",FILE_APPEND);
            $this->expectExceptionMessage('Signed payload size or hash mismatch.');
            SignedBundle::inspect($bundle,'release','test',$cert);
        } finally {
            putenv($previous === false ? 'CCS_QUALIFICATION_REPORTS' : 'CCS_QUALIFICATION_REPORTS='.$previous);
            SignedBundle::discard($bundle);
            foreach ([$cert,$key] as $file) {
                if (is_file($file)) {unlink($file);}
            }
        }
    }

    public function testEvidenceMustRemainAtItsReviewedRegularFilePath(): void
    {
        $manifest = $this->writeQualificationFixture();
        $subject = ['sourceCommit'=>$manifest['sourceCommit'],'images'=>$manifest['images']];
        $qualification = "$this->dir/qualification.json";
        foreach ([
            ["$this->dir/transport",'Missing supporting artifacts for transport.'],
            ["$this->dir/transport/receipt.txt",'Supporting artifact digest mismatch for transport.'],
            ["$this->dir/transport.json",'Qualification evidence missing or oversized.'],
        ] as [$path,$reason]) {
            rename($path,$path.'.saved');
            symlink($path.'.saved',$path);
            try {
                ReleaseQualification::verify($qualification,$subject,$this->dir);
                self::fail('Qualified an indirect evidence path.');
            } catch (RuntimeException $error) {
                self::assertSame($reason,$error->getMessage());
            } finally {
                unlink($path);
                rename($path.'.saved',$path);
            }
        }
        ReleaseQualification::verify($qualification,$subject,$this->dir);
        self::assertSame($manifest,json_decode(file_get_contents($qualification),true,flags:JSON_THROW_ON_ERROR));
    }

    public function testGateBindsEvidenceAndEnforcesAcceptanceThresholds(): void
    {
        $manifest = $this->writeQualificationFixture();
        $subject = ['sourceCommit'=>$manifest['sourceCommit'],'images'=>$manifest['images']];
        $metrics = array_map(static fn(array $entry): array => $entry['metrics'],$manifest['gates']);
        $row = static fn(int $hits): array => ['covered'=>$hits,'applicable'=>100];
        $path = "$this->dir/qualification.json";
        ReleaseQualification::verify($path,$subject,$this->dir);
        $original = file_get_contents("$this->dir/source.json");
        file_put_contents("$this->dir/source.json",$original."\n");
        try {
            ReleaseQualification::verify($path,$subject,$this->dir);
            self::fail('Changed report accepted with its old digest.');
        } catch (RuntimeException $error) {
            self::assertSame('Qualification report digest mismatch.',$error->getMessage());
        } finally {
            file_put_contents("$this->dir/source.json",$original);
        }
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
