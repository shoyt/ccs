<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Api\Admission;
use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class AdmissionTest extends TestCase
{
    public function testRecoveryAndOverlayRequestsUseTheirAssignedRateBudgets(): void
    {
        $db = Runtime::service()->db;
        foreach ([
            'write' => ['put', 'client-overlay'],
            'auth' => [
                'auth/token', 'auth/recovery/enroll', 'auth/recovery/redeem',
                'operations/id/lookup', 'operations/id/retry',
                'operations/id/recovery/status', 'operations/id/recovery/replace',
            ],
            'read' => ['get', 'operations/id'],
        ] as $budget => $routes) {
            foreach ($routes as $route) {
                $address = Input::uuid();
                Admission::check($db, $address, '/api/v1/' . $route);
                $row = $db->row('SELECT hits FROM request_limits WHERE id = ?', [
                    hash('sha256', $budget . "\0" . $address),
                ]);
                self::assertSame(1, (int) ($row['hits'] ?? 0), $route);
            }
        }
    }

    public function testBurstPreservesAcceptedOperationsAndAllowsIdempotentReplay(): void
    {
        $service = Runtime::service();
        self::assertSame('ccs_test',$service->db->row('SELECT current_database() AS name')['name']);
        $existing = $service->db->row('SELECT count(*) AS n FROM outbox_events')['n'];
        putenv('CCS_MAX_PENDING='.($existing+2));
        try {
            $accepted = [];
            $rejected = 0;
            for ($i=0;$i<20;++$i) {
                $body = (object)['idempotencyKey'=>Input::uuid(),'configuration'=>null];
                try {
                    $accepted[] = [$body,$service->ops->accept($body,null)];
                } catch (Problem $e) {
                    self::assertSame(503,$e->status);
                    ++$rejected;
                }
            }
            self::assertCount(2,$accepted);
            self::assertSame(18,$rejected);
            foreach ($accepted as [$body,$op]) {
                $replay = $service->ops->accept($body,null);
                self::assertSame($op['operationId'],$replay['operationId']);
                self::assertArrayNotHasKey('ownerCredential',$replay);
                $service->ops->process($op['operationId']);
                self::assertSame('completed',$service->db->row('SELECT status FROM operations WHERE id=?',[$op['operationId']])['status']);
            }
        } finally {
            putenv('CCS_MAX_PENDING');
        }
    }

    public function testAuthenticationRateLimit(): void
    {
        $service = Runtime::service();
        $address = Input::uuid();
        putenv('CCS_RATE_AUTH=1');
        try {
            Admission::check($service->db,$address,'/api/v1/auth/token');
            try {
                Admission::check($service->db,$address,'/api/v1/auth/token');
                self::fail('Excessive request accepted.');
            } catch (Problem $e) {
                self::assertSame(429,$e->status);
            }
        } finally {
            putenv('CCS_RATE_AUTH');
        }
    }
}
