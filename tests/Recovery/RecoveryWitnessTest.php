<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\RecoveryStateMismatch;
use CCS\Recovery\RecoveryWitness;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecoveryWitnessTest extends TestCase
{
    public function testOperatorCommandProducesTheSameWitnessAndRejectsAmbiguousArguments(): void
    {
        $expected = RecoveryWitness::capture(Runtime::db());
        foreach ([[], ['verify'], ['capture','extra'], ['capture']] as $arguments) {
            $process = proc_open([PHP_BINARY, dirname(__DIR__,2).'/bin/recovery-witness.php', ...$arguments],
                [1=>['pipe','w'], 2=>['pipe','w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $diagnostic = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
            if ($arguments === ['capture']) {
                self::assertSame(0, $status, $diagnostic);
                self::assertSame($expected, json_decode($output, true, flags: JSON_THROW_ON_ERROR));
            } else {
                self::assertSame(2, $status);
                self::assertSame('', $output);
                self::assertStringContainsString('Usage:', $diagnostic);
            }
        }
    }

    public function testCaptureAndVerificationIncludeEveryPageOfAuditHistory(): void
    {
        $db = Runtime::db();
        self::assertSame('ccs_test', $db->row('SELECT current_database() AS name')['name']);
        $before = RecoveryWitness::capture($db);
        $db->query("INSERT INTO audit_events(action,outcome)
            SELECT 'witness-fixture','completed' FROM generate_series(1,513)");
        $proof = RecoveryWitness::capture($db);
        self::assertSame($before['audit_events']['rows'] + 513, $proof['audit_events']['rows']);
        self::assertNotSame($before['audit_events']['sha256'], $proof['audit_events']['sha256']);
        $path = tempnam(sys_get_temp_dir(), 'ccs-witness-');
        try {
            file_put_contents($path, json_encode($proof, JSON_THROW_ON_ERROR));
            self::assertSame($proof, RecoveryWitness::verify($db, $path));
            foreach ([
                [null, 'owners'],
                [[], 'owners'],
                [['owners' => 'missing'], 'owners'],
                [['owners' => ['rows' => '0']], 'owners'],
                [['owners' => ['rows' => $proof['owners']['rows']]], 'owners'],
                [$before, 'audit_events'],
                [array_replace($proof, ['audit_events' => [
                    'rows' => $proof['audit_events']['rows'],
                    'sha256' => $before['audit_events']['sha256'],
                ]]), 'audit_events'],
            ] as [$invalid, $table]) {
                file_put_contents($path, json_encode($invalid, JSON_THROW_ON_ERROR));
                try {
                    RecoveryWitness::verify($db, $path);
                    self::fail('Accepted an incomplete or stale witness.');
                } catch (RecoveryStateMismatch $error) {
                    self::assertSame("Recovery state differs in $table. Keep the target fenced.", $error->getMessage());
                }
            }
        } finally {
            unlink($path);
        }
    }

    public function testMissingOrOversizedWitnessCannotAuthorizeRecovery(): void
    {
        $db = Runtime::db();
        $path = tempnam(sys_get_temp_dir(), 'ccs-witness-');
        try {
            file_put_contents($path, str_repeat(' ', 16385));
            foreach ([$path, $path . '.missing'] as $file) {
                try {
                    RecoveryWitness::verify($db, $file);
                    self::fail('Accepted an unavailable recovery witness.');
                } catch (RuntimeException $error) {
                    self::assertSame('Missing independent recovery witness.', $error->getMessage());
                }
            }
        } finally {
            unlink($path);
        }
    }
}
