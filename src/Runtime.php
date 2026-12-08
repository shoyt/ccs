<?php

declare(strict_types=1);

namespace CCS;

use CCS\Api\Service;
use CCS\Auth\Credentials;
use CCS\Crypto\KeyStore;
use CCS\Operations\Operations;
use CCS\Persistence\Database;
use PDO;
use RuntimeException;

final class Runtime
{
    public static function validateSettings(): void
    {
        foreach (['CCS_MAX_BODY','CCS_MAX_DOCUMENT','CCS_MAX_CLIENTS','CCS_MAX_PENDING','CCS_RATE_WRITE',
            'CCS_RATE_AUTH','CCS_RATE_READ','CCS_ROTATE_SECONDS','CCS_TOKEN_TTL','CCS_WORKER_ATTEMPTS',
            'CCS_CALLBACK_WINDOW','CCS_MAX_DEPTH','CCS_CREDENTIAL_OVERLAP_SECONDS'] as $name) {
            $raw = getenv($name);
            if ($raw === false || $raw === '') {
                continue;
            }
            $minimum = match ($name) {'CCS_CREDENTIAL_OVERLAP_SECONDS'=>0,'CCS_MAX_DEPTH'=>4,default=>1};
            $maximum = $name === 'CCS_MAX_DEPTH' ? 256 : 2147483647;
            if (filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>$minimum,'max_range'=>$maximum]]) === false) {
                throw new RuntimeException("Invalid setting $name.");
            }
        }
    }

    public static function db(): Database
    {
        $dsn = getenv('CCS_DSN');
        if (!$dsn || !str_starts_with($dsn, 'pgsql:')) {
            throw new RuntimeException('PostgreSQL connection is required.');
        }
        $certificate = self::certificateDatabaseLogin();
        if ($certificate && !preg_match('/^pgsql:host=[a-z0-9.-]+;dbname=[a-z0-9_]+$/D',$dsn)) {
            throw new RuntimeException('Expected a certificate-profile host and database.');
        }
        $password = $certificate ? null : self::secret('CCS_DB_PASSWORD');
        $db = new Database(new PDO($dsn, getenv('CCS_DB_USER') ?: null, $password));
        if (getenv('CCS_RUNTIME_ROLE_REQUIRED') === '1') {
            \CCS\Persistence\DatabaseRoles::check($db,'ccs_runtime');
        }
        return $db;
    }

    public static function certificateDatabaseLogin(): bool
    {
        $mode = getenv('CCS_DB_AUTH');
        if ($mode === false || $mode === 'password') {
            return false;
        }
        if ($mode !== 'certificate') {
            throw new RuntimeException('Unknown database authentication mode.');
        }
        foreach (['PGSSLMODE'=>'verify-full','PGREQUIREAUTH'=>'none','PGSSLCERTMODE'=>'require',
                  'PGGSSENCMODE'=>'disable','PGSSLMINPROTOCOLVERSION'=>'TLSv1.3','PGSSLMAXPROTOCOLVERSION'=>'TLSv1.3',
                  'OPENSSL_CONF'=>'/etc/ccs-transport/openssl.cnf'] as $name=>$required) {
            if (getenv($name) !== $required) {
                throw new RuntimeException('Incomplete certificate database profile.');
            }
        }
        foreach (['PGSSLROOTCERT','PGSSLCERT','PGSSLKEY'] as $name) {
            $path = getenv($name);
            if (!$path || !is_file($path) || !is_readable($path)) {
                throw new RuntimeException('Database TLS material unavailable.');
            }
        }
        if (!is_readable('/etc/ccs-transport/openssl.cnf') || getenv('PGSERVICE')) {
            throw new RuntimeException('Invalid database transport configuration.');
        }
        $crls = getenv('PGSSLCRLDIR');
        if (!$crls || !is_dir($crls) || !glob($crls.'/*.r0')) {
            throw new RuntimeException('Database revocation information unavailable.');
        }
        return true;
    }

    public static function secret(string $name): string
    {
        $file = getenv($name . '_FILE');
        if ($file) {
            $value = is_readable($file) ? file_get_contents($file) : false;
            if ($value === false || rtrim($value, "\r\n") === '') {
                throw new RuntimeException('Missing mounted service credential.');
            }
            return rtrim($value, "\r\n");
        }
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException('Missing service credential.');
        }
        return $value;
    }

    public static function keys(): KeyStore
    {
        return new KeyStore(getenv('CCS_KEY_DIR') ?: '/run/ccs/keys');
    }

    public static function service(): Service
    {
        $db = self::db();
        [$crypto,$tokens,$callbackRoot] = self::keys()->load(budgetReader: $db);
        $auth = new Credentials($db, $tokens, $crypto);
        $digestKey = hash_hkdf('sha256', $callbackRoot, 32, 'ccs:request-digest:v1');
        return new Service($db, $auth, new Operations($db, $crypto, $auth, $digestKey), $callbackRoot);
    }
}
