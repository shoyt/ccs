<?php

declare(strict_types=1);

// Exercise mutations only in a temporary copy using the pinned runner and the ccs_test database.
require dirname(__DIR__,2).'/bootstrap.php';
$db = CCS\Runtime::db();
if (($db->row('SELECT current_database() AS name')['name'] ?? null) !== 'ccs_test') {
    throw new RuntimeException('Mutation testing requires ccs_test.');
}
$phar = getenv('CCS_PHPUNIT') ?: '/tmp/phpunit-12.5.1.phar';
if (hash_file('sha256',$phar) !== '21f4c1d4cb06d9f5dd3e4bebe53d99ae78f6529581d763c11bb7011d1f1c5953') {
    throw new RuntimeException('Unexpected test runner.');
}
$out = $argv[1] ?? '';
if ($out === '' || !mkdir($out,0700)) {throw new RuntimeException('Expected new evidence directory.');}
$work = sys_get_temp_dir().'/ccs-mutants-'.bin2hex(random_bytes(12));
mkdir($work,0700);
$root = dirname(__DIR__,2);
$catalog = [
    'TX-01'=>['Persistence/Database.php','$this->pdo->rollBack();','$this->pdo->commit();','Integration/DatabaseBoundaryTest.php'],
    'DBTLS-01'=>['Runtime.php',"if (\$mode !== 'certificate')","if (\$mode !== 'fixture-mode')",'Unit/DatabaseProfileTest.php'],
    'AUTH-01'=>['Auth/Credentials.php','SET secret_hash=? WHERE id=? AND secret_hash=?',
        'SET secret_hash=? WHERE id=? AND false AND secret_hash=?','Integration/CredentialRotationTest.php'],
    'MQ-01'=>['Messaging/Broker.php','$process($id);', "\$process(\$id); \$headers['ack'] = 'unrelated';",
        'Integration/BrokerProtocolTest.php'],
    'JWT-01'=>['Auth/Tokens.php','$issued > $now','$issued >= $now','Security/CriticalBoundariesTest.php'],
    'JWT-02'=>['Auth/Tokens.php','$expires <= $now','$expires <= $now + 1','Security/CriticalBoundariesTest.php'],
    'JWT-03'=>['Crypto/KeyStore.php','$deadline <= time()','$deadline < 0','Recovery/KeyStoreIntegrityTest.php'],
    'KEK-01'=>['Crypto/Envelope.php','($this->reserveWrap)();','($this->reserveWrap)(); ($this->reserveWrap)();','Security/CriticalBoundariesTest.php'],
    'REC-01'=>['Auth/RegistrationRecovery.php','$generation = $expected + 1;','$generation = $expected + 2;','Integration/RegistrationRecoveryTest.php'],
    'OWNER-01'=>['Auth/OwnerRecovery.php',"'recoveryCodes'=>\$codes","'recoveryCodes'=>[\$codes[0]]",'Integration/OwnerRecoveryTest.php'],
    'OWNER-02'=>['Auth/OwnerRecovery.php',"'redeemed',\$correlation","'enrolled',\$correlation",'Integration/OwnerRecoveryTest.php'],
    'IDEM-01'=>['Operations/Operations.php',"'operationId'=>\$existing['id']","'operationId'=>\$key",'Integration/LifecycleTest.php'],
    'CAS-01'=>['Operations/Operations.php',"\$op['expected_version'] !== \$config['version']","\$op['expected_version'] !== \$config['version'] + 1",'Integration/LifecycleTest.php'],
    'WEB-01'=>['Notifications/Delivery.php','"$time\n$id\n$body"','"$id\n$time\n$body"','Security/CriticalBoundariesTest.php'],
    'WEB-02'=>['Notifications/Destination.php',"return [\$host, \$parts['port'] ?? 443, \$pinned];",
        'return [$host, 443, $pinned];','Security/CallbackTest.php'],
    'WEB-03'=>['Notifications/Delivery.php',"'callback-v1',\$appId,\$client,\$uri,\$generation",
        "'callback-v1',\$appId,\$client,\$uri,1",'Security/CallbackTest.php'],
    'RETRY-01'=>['Operations/Operations.php','$attempt >= max(1,','$attempt > max(1,','Integration/RetryTest.php'],
    'KEM-01'=>['Recovery/Recipient.php',"return hash_hkdf('sha256', \$shared, 32, 'ccs:backup:ml-kem-768:'","return hash_hkdf('sha256', \$shared, 32, 'ccs:backup:incompatible:'",'Recovery/RecipientTest.php'],
];
$run = static function (string $name, string $test) use ($root,$work,$out,$phar): array {
    $report = "$out/$name.xml";
    $cmd = [PHP_BINARY,$phar,'--no-configuration','--do-not-cache-result','--bootstrap',"$work/bootstrap.php",
        '--log-junit',$report,"$root/tests/$test"];
    $p = proc_open($cmd,[0=>STDIN,1=>['file','/dev/null','w'],2=>STDERR],$pipes,$work);
    if (!is_resource($p)) {throw new RuntimeException('Test runner unavailable.');}
    $exit = proc_close($p);
    $xml = is_file($report) ? simplexml_load_file($report,options:LIBXML_NONET) : false;
    $suite = $xml === false ? null : $xml->testsuite[0];
    $tests = (int)($suite['tests'] ?? 0);
    $errors = (int)($suite['errors'] ?? 0);
    $fail = (int)($suite['failures'] ?? 0);
    $skipped = (int)($suite['skipped'] ?? 0);
    $status = 'inconclusive';
    if ($tests > 0 && $errors === 0 && $skipped === 0 && (int)($suite['assertions'] ?? 0) > 0) {
        if ($exit === 1 && $fail > 0 && $xml->xpath('//testcase/failure')) {$status = 'detected';}
        if ($exit === 0 && $fail === 0) {$status = 'passed';}
    }
    return ['outcome'=>$status,'exit'=>$exit,'tests'=>$tests,'failures'=>$fail,'errors'=>$errors,'skipped'=>$skipped,
        'reportSha512'=>is_file($report) ? hash_file('sha512',$report) : null];
};
$results = [];
try {
    copy("$root/bootstrap.php","$work/bootstrap.php");
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/src",FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {continue;}
        $path = "$work/".substr($file->getPathname(),strlen($root)+1);
        if (!is_dir(dirname($path))) {mkdir(dirname($path),0700,true);}
        if (!copy($file->getPathname(),$path)) {throw new RuntimeException('Cannot stage runtime.');}
    }
    $baseline = [];
    foreach ($catalog as $id=>[$name,$old,$new,$test]) {
        $baseline[$test] ??= $run('base-'.basename($test,'.php'),$test);
        if ($baseline[$test]['outcome'] !== 'passed') {throw new RuntimeException("Control failed for $id.");}
        $path = "$work/src/$name";
        $before = file_get_contents($path);
        if ($before === false || substr_count($before,$old) !== 1) {
            $results[$id] = ['outcome'=>'inconclusive','reason'=>'source match count'];
            continue;
        }
        try {
            $mutant = str_replace($old,$new,$before);
            if (file_put_contents($path,$mutant) !== strlen($mutant)) {throw new RuntimeException('Cannot stage mutant.');}
            $receipt = $run($id,$test);
            if ($receipt['outcome'] === 'passed') {$receipt['outcome'] = 'survived';}
            $results[$id] = $receipt+['source'=>$name,'originalSha256'=>hash('sha256',$before),'mutantSha256'=>hash('sha256',$mutant),'test'=>$test];
        } finally {
            if (file_put_contents($path,$before) !== strlen($before)) {throw new RuntimeException('Cannot restore control source.');}
        }
    }
    $outcomes = array_count_values(array_column($results,'outcome'));
    $detected = $outcomes['detected'] ?? 0;
    $total = count($catalog);
    $report = ['catalog'=>'critical-boundaries-v3','applicable'=>$total,'detected'=>$detected,'outcomes'=>$outcomes,'controls'=>$baseline,'cases'=>$results];
    if (!file_put_contents("$out/summary.json",json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR))) {
        throw new RuntimeException('Cannot save mutation evidence.');
    }
    echo json_encode($outcomes,JSON_THROW_ON_ERROR)." across $total catalog entries.\n";
    $passed = $detected*100 >= 90*$total && empty($outcomes['inconclusive']) && empty($outcomes['survived']);
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir()) {rmdir($file->getPathname());} else {unlink($file->getPathname());}
    }
    rmdir($work);
}
exit($passed ? 0 : 1);
