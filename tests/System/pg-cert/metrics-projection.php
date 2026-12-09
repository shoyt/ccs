<?php
declare(strict_types=1);

namespace CCS\Api;

use CCS\Persistence\Database;

// The metrics controller consumes only Service::$db. Keep its real, role-checked connection
// and change one result after libpq returns it. This fixture runs in a single request child.
final class Service
{
    public function __construct(public Database $db, mixed ...$dependencies)
    {
        [$worker,$field,$value] = match ($GLOBALS['argv'][1]) {
            'projection-aggregate'=>[false,'row',\MissingColumn::Row],
            'projection-count'=>[false,'ccs_pending_operations','unknown'],
            'projection-worker'=>[true,'row',\MissingColumn::Row],
            'projection-id'=>[true,'id',null],
            'projection-role'=>[true,'id','retired'],
            'projection-time'=>[true,'seen','invalid'],
        };
        $db->pdo->beginTransaction();
        if ($worker) {
            $db->query("INSERT INTO worker_health(id) VALUES ('notify') ON CONFLICT DO NOTHING");
        }
        $fault = (object)['prefix'=>$worker ? 'SELECT id,extract' : 'SELECT', 'field'=>$field,'value'=>$value];
        $db->pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS,[\FixtureStatement::class,[$fault]]);
        register_shutdown_function(static function () use ($db,$fault): void {
            $db->pdo->rollBack();
            if (isset($fault->prefix)) {throw new \LogicException('Controller missed the selected result.');}
        });
    }
}
