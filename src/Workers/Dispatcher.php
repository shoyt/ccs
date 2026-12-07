<?php

declare(strict_types=1);

namespace CCS\Workers;

use CCS\Messaging\Broker;
use CCS\Persistence\Database;

final class Dispatcher
{
    public static function once(Database $db, Broker $broker): bool
    {
        // The claim commits before network I/O. Even death between claim and SEND leaves a due date.
        $event = $db->row("WITH due AS (
                SELECT id FROM outbox_events WHERE next_attempt_at<=clock_timestamp()
                ORDER BY next_attempt_at,id LIMIT 1 FOR UPDATE SKIP LOCKED
            ) UPDATE outbox_events e SET attempts=attempts+1,
                next_attempt_at=clock_timestamp()+?::int*interval '1 second'
            FROM due WHERE e.id=due.id RETURNING e.operation_id", [Broker::REPLAY_SECONDS]);
        if (!$event) {
            return false;
        }
        if (!is_string($event['operation_id'] ?? null)) {
            throw new \RuntimeException('Invalid outbox operation identity.');
        }
        $broker->publish($event['operation_id']);
        return true;
    }
}
