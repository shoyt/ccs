<?php

declare(strict_types=1);

use CCS\Recovery\ObjectStore;
use CCS\Recovery\SignedBundle;

require dirname(__DIR__,2) . '/bootstrap.php';

// Executed in a disposable container with --network none. The only endpoint is loopback.
umask(0077);
$id = $argv[1];
ObjectStore::checkId($id);
mkdir('/tmp/tls',0700);
$config = <<<CONF
[ req ]
distinguished_name = dn
[ dn ]
[ cert ]
subjectAltName = IP:127.0.0.1
basicConstraints = critical,CA:TRUE
keyUsage = critical,digitalSignature,keyEncipherment,keyCertSign
CONF;
file_put_contents('/tmp/test.cnf', $config);
$key = openssl_pkey_new(['private_key_bits'=>2048]);
$options = ['config'=>'/tmp/test.cnf','digest_alg'=>'sha256'];
$csr = openssl_csr_new(['commonName'=>'127.0.0.1'], $key, $options);
$cert = openssl_csr_sign($csr, null, $key, 1, $options + ['x509_extensions'=>'cert']);
openssl_x509_export_to_file($cert, '/tmp/tls/public.crt');
openssl_pkey_export_to_file($key, '/tmp/tls/private.key');
$secret = bin2hex(random_bytes(32));
putenv("MINIO_ROOT_PASSWORD=$secret");
putenv('MINIO_ROOT_USER=localtest');
putenv("CCS_S3_SECRET_KEY=$secret");
putenv('CCS_S3_ACCESS_KEY=localtest');
putenv('CCS_S3_ENDPOINT=https://127.0.0.1:9000');
putenv('CCS_S3_BUCKET=ccs-test');
putenv('CCS_S3_CA_FILE=/tmp/tls/public.crt');
function signedRequest(string $method, string $path, string $secret, string $body = ''): int
{
    $handle = curl_init('https://127.0.0.1:9000/ccs-test'.$path);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_AWS_SIGV4=>'aws:amz:us-east-1:s3', CURLOPT_USERPWD=>'localtest:'.$secret,
        CURLOPT_CAINFO=>'/tmp/tls/public.crt', CURLOPT_TIMEOUT=>2, CURLOPT_HTTPHEADER=>['Content-Length: '.strlen($body)]]);
    if ($body !== '') {curl_setopt($handle,CURLOPT_POSTFIELDS,$body);}
    curl_exec($handle);
    return curl_getinfo($handle, CURLINFO_HTTP_CODE);
}

function scheduleOnce(): int
{
    $process = proc_open([PHP_BINARY,'bin/schedule-backup.php','backup','--once'],
        [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes);
    return proc_close($process);
}

// The writer checkpoint is the state left after a local backup finishes and its upload is due.
mkdir('/tmp/schedule',0700);
// Retention runs after upload. Give the writer its own signed archive so it
// cannot prune earlier recovery points from the read-only rehearsal input.
mkdir("/tmp/writer/$id",0700,true);
foreach ([...SignedBundle::BACKUP,SignedBundle::MANIFEST,SignedBundle::SIGNATURE] as $part) {
    if (!copy("/source/$id/$part","/tmp/writer/$id/$part")) {
        throw new RuntimeException('Could not stage the signed backup fixture.');
    }
}
putenv('CCS_BACKUP_DIR=/tmp/writer');
putenv('CCS_SCHEDULE_DIR=/tmp/schedule');
$state = '/tmp/schedule/backup';
file_put_contents($state, json_encode(['pendingId'=>$id], JSON_THROW_ON_ERROR));
if (scheduleOnce() === 0 || json_decode(file_get_contents($state))->pendingId !== $id) {
    throw new RuntimeException('The S3 outage must leave the same backup pending.');
}
$proc = proc_open(['/fixture/minio','server','--quiet','--certs-dir','/tmp/tls','--address','127.0.0.1:9000','/tmp/data'],
    [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes);
try {
    for ($i=0;$i<50;++$i) {
        if (signedRequest('PUT','',$secret) === 200) {
            break;
        }
        usleep(200000);
    }
    if ($i === 50) {
        throw new RuntimeException('Local HTTPS MinIO bucket setup failed.');
    }
    $store = new ObjectStore();
    if (scheduleOnce() !== 0 || json_decode(file_get_contents($state))->backupId !== $id) {
        throw new RuntimeException('Scheduler failed to upload the pending backup after S3 recovery.');
    }
    if (signedRequest('DELETE',"/ccs/$id/keys",$secret) !== 204) {
        throw new RuntimeException('Could not simulate an incomplete archive.');
    }
    try {
        $store->fetch('/download',$id);
        throw new LogicException('Incomplete S3 archive should fail.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(),'404') || is_dir("/download/$id") || glob('/download/.download-*')) {
            throw new RuntimeException('Incomplete S3 download was not cleaned up.', previous:$error);
        }
    }
    $store->upload('/source', $id);
    // The download parent is writable, but local policy denies writes inside the new staging directory.
    $previousMask = umask(0777);
    try {
        @$store->fetch('/download',$id);
        throw new LogicException('Published a download without writable component files.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Could not create restore component.' ||
            file_exists("/download/$id") || glob('/download/.download-*')) {
            throw new RuntimeException('Local component failure left an incomplete download.',previous:$error);
        }
    } finally {
        umask($previousMask);
    }
    foreach ([null,[],['backupId'=>'wrong','format'=>2],['backupId'=>$id],['backupId'=>$id,'format'=>'2']] as $invalid) {
        if (signedRequest('PUT',"/ccs/$id/complete.json",$secret,json_encode($invalid,JSON_THROW_ON_ERROR)) !== 200) {
            throw new RuntimeException('Could not prepare synthetic completion record.');
        }
        try {
            $store->fetch('/download',$id);
            throw new LogicException('Invalid completion record accepted.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'Invalid S3 manifest.' || glob('/download/.download-*') || is_dir("/download/$id")) {
                throw new RuntimeException('Invalid completion record changed local state.', previous:$error);
            }
        }
    }
    $store->upload('/source',$id);
    // Old completion records carry only the encrypted components. Downloading one
    // must not promote it into a signed archive accepted by normal recovery.
    if (signedRequest('PUT',"/ccs/$id/complete.json",$secret,json_encode(['backupId'=>$id,'format'=>1],JSON_THROW_ON_ERROR)) !== 200) {
        throw new RuntimeException('Could not prepare the historical S3 inventory.');
    }
    $legacy = '/tmp/legacy-download';
    try {
        @$store->fetch($legacy,$id);
        throw new LogicException('Published a restore into an unavailable directory.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Could not stage S3 restore.' || file_exists($legacy)) {throw $error;}
    }
    mkdir($legacy,0700);
    $store->fetch($legacy,$id);
    $historicalFiles = array_values(array_diff(scandir("$legacy/$id"),['.','..']));
    if ($historicalFiles !== ['database','keys','recipient']) {throw new RuntimeException('Unexpected historical backup components.');}
    foreach ($historicalFiles as $name) {
        if (hash_file('sha512',"$legacy/$id/$name") !== hash_file('sha512',"/source/$id/$name")) {
            throw new RuntimeException('Historical component differs from the archived bytes.');
        }
    }
    try {
        \CCS\Recovery\SignedBundle::copy("$legacy/$id","$legacy/verified",'backup',null);
        throw new LogicException('Normal recovery accepted a historical unsigned download.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Artifact copy failed.' || file_exists("$legacy/verified")) {
            throw new RuntimeException('Unexpected historical download verification result.',previous:$error);
        }
    }
    $store->upload('/source',$id);
    $store->fetch('/download',$id);
    try {
        @$store->fetch('/download',$id);
        throw new LogicException('A duplicate download replaced the completed local archive.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Could not publish downloaded backup.' || glob('/download/.download-*')) {
            throw new RuntimeException('Duplicate download left staged data.', previous:$error);
        }
    }
    foreach (['database','keys','recipient','manifest.json','manifest.cms'] as $file) {
        if (!hash_equals(hash_file('sha256',"/source/$id/$file"),hash_file('sha256',"/download/$id/$file"))) {
            throw new RuntimeException('S3 archive mismatch.');
        }
    }
    $store->remove($id);
    $store->remove($id);
    foreach (['complete.json','database','keys','recipient','manifest.json','manifest.cms'] as $file) {
        if (signedRequest('HEAD',"/ccs/$id/$file",$secret) !== 404) {
            throw new RuntimeException('Removed backup component still present.');
        }
    }
} finally {
    proc_terminate($proc);
    proc_close($proc);
}
