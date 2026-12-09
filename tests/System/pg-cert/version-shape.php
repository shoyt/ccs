<?php
declare(strict_types=1);

use CCS\Runtime;

require '/app/bootstrap.php';
$db = Runtime::db();
if (!Runtime::certificateDatabaseLogin() || getenv('CCS_FAULT_FIXTURE') !== 'disposable' ||
    $db->row('SELECT current_database() AS db,current_user AS role') !== ['db'=>'ccs','role'=>'ccs']) {
    throw new LogicException('Expected the disposable primary database owner.');
}
[$script,$action,$field] = $argv;
if (!in_array($field,['id','version','document'],true) || !in_array($action,['stage','restore'],true)) {
    throw new LogicException('Unknown schema fixture.');
}
$db->atomic(static function () use ($db,$field,$action): void {
    // Preserve the original constrained column and its references while the backup is taken.
    // The verifier will encounter the incompatible column through the normal pg_restore path.
    if ($action === 'restore') {
        $db->query("ALTER TABLE configuration_versions DROP COLUMN $field");
        $db->query("ALTER TABLE configuration_versions RENAME COLUMN fixture_original TO $field");
        return;
    }
    if (!$db->row('SELECT id FROM configuration_versions LIMIT 1')) {throw new LogicException('Expected a stored snapshot.');}
    $db->query("ALTER TABLE configuration_versions RENAME COLUMN $field TO fixture_original");
    $default = $field === 'document' ? 'NULL' : "'1'";
    $db->query("ALTER TABLE configuration_versions ADD COLUMN $field text DEFAULT $default");
});
