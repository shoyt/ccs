<?php

declare(strict_types=1);

require '/app/bootstrap.php';

// Use the API's configured runtime identity, including its certificate on the supported profile.
$row = CCS\Runtime::db()->row(<<<'SQL'
    SELECT json_build_object(
        'time', clock_timestamp(),
        'connections', (SELECT count(*) FROM pg_stat_activity WHERE datname = current_database()),
        'bytes', pg_database_size(current_database()),
        'outbox', (SELECT count(*) FROM ccs.outbox_events),
        'oldestPendingSeconds', greatest(0, (SELECT extract(epoch FROM clock_timestamp() - min(o.accepted_at))
            FROM ccs.operations o JOIN ccs.outbox_events e ON e.operation_id = o.id)),
        'pendingCallbacks', (SELECT count(*) FROM ccs.notification_deliveries WHERE status = 'pending'),
        'operations', (SELECT count(*) FROM ccs.operations),
        'versions', (SELECT count(*) FROM ccs.configuration_versions)
    )::text AS sample
    SQL);
if (!is_string($row['sample'] ?? null)) {
    throw new RuntimeException('Database telemetry unavailable.');
}
echo $row['sample'], PHP_EOL;
