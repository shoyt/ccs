<?php

declare(strict_types=1);

// Repository-specific security and formatting checks. PHPUnit covers behavior and PHPStan covers types.
$root = dirname(__DIR__);
$files = [$root.'/bootstrap.php'];
foreach (['src','public','bin','examples','tests','scripts'] as $directory) {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$directory",FilesystemIterator::SKIP_DOTS));
    foreach ($entries as $entry) {
        if ($entry->isFile() && $entry->getExtension() === 'php') {
            $files[] = $entry->getPathname();
        }
    }
}
sort($files);
$lint = proc_open([PHP_BINARY,'-l',...$files],[0=>STDIN,1=>['pipe','w'],2=>STDERR],$pipes);
stream_get_contents($pipes[1]);
fclose($pipes[1]);
if (proc_close($lint) !== 0) {
    throw new RuntimeException('PHP lint failed.');
}
$prohibited = ['exec','system','passthru','popen','shell_exec','unserialize','extract','phpinfo'];
$findings = [];
foreach ($files as $file) {
    $relative = str_replace('\\','/',substr($file,strlen($root)+1));
    $code = file_get_contents($file);
    if (preg_match('/[ \t]+$/m',str_replace("\r\n","\n",$code)) || str_starts_with($code,"\xef\xbb\xbf")) {
        $findings[] = "$relative whitespace or byte-order mark";
    }
    if (!preg_match('!^(?:src|bin|public)/!',$relative)) {
        continue;
    }
    $tokens = PhpToken::tokenize($code,TOKEN_PARSE);
    $previous = '';
    foreach ($tokens as $token) {
        if ($token->isIgnorable()) {
            continue;
        }
        $reason = $token->id === T_EVAL || $token->text === chr(96);
        if (in_array($token->id,[T_STRING,T_NAME_FULLY_QUALIFIED],true) && in_array(strtolower(ltrim($token->text,'\\')),$prohibited,true) &&
            !in_array($previous,['->','?->','::','function'],true)) {
            $reason = true;
        }
        if ($reason) {
            $findings[] = "$relative line {$token->line} uses a restricted PHP execution or deserialization primitive";
        }
        $previous = $token->text;
    }
}
echo json_encode(['php'=>PHP_VERSION,'filesChecked'=>count($files),'findings'=>$findings],JSON_THROW_ON_ERROR).PHP_EOL;
exit($findings ? 1 : 0);
