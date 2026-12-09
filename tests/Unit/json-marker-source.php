<?php
declare(strict_types=1);

namespace CCS\Configuration;

// The first candidate collides with a decoded user string, the second is available.
function random_bytes(int $size): string
{
    static $candidate = 0;
    if ($size !== 16 || $candidate > 1) {throw new \LogicException('Unexpected marker request.');}
    return str_repeat(chr($candidate++),$size);
}

require dirname(__DIR__,2).'/bootstrap.php';
$marker = 'ccs-number-'.str_repeat('00',16).':0';
$values = DocumentJson::decode('["\u0063'.substr($marker,1).'",1e999]');
if (!$values[1] instanceof JsonNumber) {throw new \LogicException('Lost exact number.');}
echo DocumentJson::encode($values);
