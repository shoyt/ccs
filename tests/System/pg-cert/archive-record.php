<?php

declare(strict_types=1);

use CCS\Runtime;

require '/app/bootstrap.php';

if (!Runtime::certificateDatabaseLogin() || getenv('CCS_FAULT_FIXTURE') !== 'disposable' ||
    getenv('PGHOST') !== 'postgres' || Runtime::db()->row('SELECT current_database() AS db, current_user AS role') !==
        ['db'=>'ccs','role'=>'ccs']) {
    throw new RuntimeException('Use the disposable certificate-only primary.');
}
$service = Runtime::service();
$mode = $argv[1] ?? '';
if ($mode === 'seed') {
    $registration = $service->ops->accept((object)['configuration'=>(object)['restoreFixture'=>true]],null);
    echo $registration['operationId'],PHP_EOL;
    exit;
}
$id = $argv[2] ?? '';
$row = $service->db->row('SELECT a.app_id, a.id FROM configurations a JOIN operations o ON o.configuration_id=a.id
    JOIN outbox_events e ON e.operation_id=o.id WHERE o.id=?',[$id]);
if ($row === null) {throw new RuntimeException('Expected the fixture pending registration.');}
[$crypto] = Runtime::keys()->load();
switch ($mode) {
    case 'invalid-operation-envelope':
        $changed = $service->db->query("UPDATE operation_payloads SET document='null'::jsonb WHERE operation_id=?",[$id]);
        break;
    case 'unfinished-replay':
        $envelope = $crypto->seal(null,"operation:{$row['app_id']}:$id");
        $changed = $service->db->query('UPDATE operation_payloads SET document=? WHERE operation_id=?',
            [json_encode($envelope,JSON_THROW_ON_ERROR),$id]);
        break;
    case 'missing-operation-payload':
        $changed = $service->db->query('DELETE FROM operation_payloads WHERE operation_id=?',[$id]);
        break;
    case 'invalid-version-envelope':
        $envelope = $crypto->seal((object)['configuration'=>(object)['restoreFixture'=>true]],"operation:{$row['app_id']}:$id");
        $service->db->query('INSERT INTO operation_payloads(operation_id,document) VALUES (?,?)',
            [$id,json_encode($envelope,JSON_THROW_ON_ERROR)]);
        $changed = $service->db->query("INSERT INTO configuration_versions(configuration_id,version,document)
            VALUES (?,1,'null'::jsonb)",[$row['id']]);
        break;
    default:
        throw new RuntimeException('Unknown fixture record.');
}
if ($changed->rowCount() !== 1) {throw new RuntimeException('Expected exactly one fixture record.');}
