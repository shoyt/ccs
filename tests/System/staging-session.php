<?php

declare(strict_types=1);

require '/app/bootstrap.php';

$service = $argv[1] ?? '';
if (!in_array($service,['api','worker','dispatcher','notifier','maintenance'],true) ||
    getenv('CCS_DB_AUTH') !== 'certificate') {
    throw new RuntimeException('Expected a certificate-configured staging service.');
}
$session = CCS\Runtime::db()->row(<<<'SQL'
    SELECT current_user AS role, current_database() AS db, current_setting('server_version_num') AS server,
           system_user LIKE 'cert:%' AS certificate_login, ssl, version, client_dn
    FROM pg_stat_ssl WHERE pid = pg_backend_pid()
    SQL);
if ($session !== ['role'=>'ccs_runtime','db'=>'ccs','server'=>'180007','certificate_login'=>true,
    'ssl'=>true,'version'=>'TLSv1.3','client_dn'=>'/CN='.$service]) {
    throw new RuntimeException("Unexpected PostgreSQL version, role, TLS session or certificate identity for $service.");
}
echo "$service authenticated to PostgreSQL 18.7 as ccs_runtime over TLS 1.3 using its service certificate.", PHP_EOL;
