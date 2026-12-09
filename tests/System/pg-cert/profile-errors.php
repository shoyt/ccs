<?php

declare(strict_types=1);

use CCS\Runtime;

require '/app/bootstrap.php';

$unreadable = tempnam(sys_get_temp_dir(),'ccs-unreadable-');
if ($unreadable === false || !chmod($unreadable,0000) || is_readable($unreadable)) {
    throw new LogicException('Expected an unreadable file for the unprivileged certificate client.');
}
register_shutdown_function(static fn() => unlink($unreadable));
// The real certificate profile must work again after each rejected configuration.
foreach ([
    ['PGSSLMODE', 'prefer', 'Incomplete certificate database profile.'],
    ['PGREQUIREAUTH', 'password', 'Incomplete certificate database profile.'],
    ['PGSSLCERTMODE', 'allow', 'Incomplete certificate database profile.'],
    ['PGGSSENCMODE', 'prefer', 'Incomplete certificate database profile.'],
    ['PGSSLMINPROTOCOLVERSION', 'TLSv1.2', 'Incomplete certificate database profile.'],
    ['PGSSLMAXPROTOCOLVERSION', '', 'Incomplete certificate database profile.'],
    ['OPENSSL_CONF', '', 'Incomplete certificate database profile.'],
    ['PGSSLROOTCERT', '/missing', 'Database TLS material unavailable.'],
    ['PGSSLKEY', '', 'Database TLS material unavailable.'],
    ['PGSSLKEY', $unreadable, 'Database TLS material unavailable.'],
    ['PGSSLCERT', '/tmp', 'Database TLS material unavailable.'],
    ['PGSERVICE', 'unexpected', 'Invalid database transport configuration.'],
    ['PGSSLCRLDIR', '', 'Database revocation information unavailable.'],
    ['PGSSLCRLDIR', '/run/ccs-tls/leaf.crt', 'Database revocation information unavailable.'],
    ['PGSSLCRLDIR', '/tmp', 'Database revocation information unavailable.'],
    ['CCS_DSN', 'pgsql:host=postgres;dbname=ccs;port=5432', 'Expected a certificate-profile host and database.'],
] as [$name, $value, $expected]) {
    $previous = getenv($name);
    putenv("$name=$value");
    try {
        Runtime::db();
        throw new LogicException("Unexpected connection after invalid $name.");
    } catch (RuntimeException $failure) {
        if ($failure->getMessage() !== $expected) {
            throw new LogicException("Unexpected failure for $name.");
        }
    } finally {
        putenv($previous === false ? $name : "$name=$previous");
    }
}
if ((Runtime::db()->row('SELECT current_user AS identity')['identity'] ?? null) !== 'ccs_runtime') {
    throw new LogicException('Restored certificate configuration failed to authenticate.');
}
echo "PASS certificate configuration rejection and recovery\n";
