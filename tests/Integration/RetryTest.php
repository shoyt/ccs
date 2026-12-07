<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class RetryTest extends TestCase
{
    public function testCorruptPayloadNeverCommitsAndEndsInDeadLetter(): void
    {
        $service = Runtime::service();
        self::assertSame('ccs_test',$service->db->row('SELECT current_database() AS name')['name']);
        $op = $service->ops->accept((object)['configuration'=>(object)['fixture'=>1]],null);
        $service->db->query("UPDATE operation_payloads SET document='{}' WHERE operation_id=?",[$op['operationId']]);
        putenv('CCS_WORKER_ATTEMPTS=2');
        try {
            $service->ops->process($op['operationId']);
            $row = $service->db->row('SELECT status,processing_attempts FROM operations WHERE id=?',[$op['operationId']]);
            self::assertSame(['status'=>'queued','processing_attempts'=>1],$row);
            $service->db->query('UPDATE operations SET retry_after=now() WHERE id=?',[$op['operationId']]);
            $service->ops->process($op['operationId']);
            $service->ops->process($op['operationId']);
            self::assertSame('failed',$service->db->row('SELECT status FROM operations WHERE id=?',[$op['operationId']])['status']);
            self::assertSame(1,$service->db->row('SELECT count(*) AS n FROM dead_letters WHERE operation_id=?',[$op['operationId']])['n']);
            self::assertSame(0,$service->db->row('SELECT version FROM configurations WHERE app_id=?',[$op['appId']])['version']);
        } finally {
            putenv('CCS_WORKER_ATTEMPTS');
        }
    }
}
