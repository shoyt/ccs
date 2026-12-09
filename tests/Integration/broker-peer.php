<?php

declare(strict_types=1);

// Scripted loopback STOMP peer, used to verify ordering and contents on the wire.
$case = $argv[1];
$listener = stream_socket_server('tcp://127.0.0.1:0');
echo substr(strrchr(stream_socket_get_name($listener,false), ':'),1)."\n";
$socket = stream_socket_accept($listener,5);
if (!$socket) {exit(1);}
stream_set_timeout($socket,5);
$read = static fn() => stream_get_line($socket,8192,"\0");
if (!str_starts_with((string)$read(),"STOMP\n")) {exit(2);}
fwrite($socket,"CONNECTED\nversion:1.2\n\n\0");
$subscription = $read();
if (!str_starts_with($subscription,"SUBSCRIBE\n") || !str_contains($subscription,"ack:client-individual\n")) {exit(3);}
$interrupted = [
    'disconnect'=>'',
    'unexpected frame'=>"RECEIPT\n\n\0",
    'incomplete headers'=>"MESSAGE\nack:fixture-ack\n",
    'disconnect before body'=>"MESSAGE\nack:fixture-ack\n\n",
    'malformed header'=>"MESSAGE\nunfinished\n",
    'header limit'=>"MESSAGE\n".str_repeat("key:value\n",64),
    'body limit'=>"MESSAGE\nack:fixture-ack\n\n".str_repeat('x',4096)."\0",
];
if (array_key_exists($case,$interrupted)) {
    if ($interrupted[$case] !== '') {fwrite($socket,$interrupted[$case]);}
    stream_socket_shutdown($socket,STREAM_SHUT_WR);
    if ($read() !== false || !feof($socket)) {exit(7);}
    echo "verified\n";
    exit(0);
}
$deadLetter = in_array($case,['invalid reference','missing confirmation'],true);
$id = $deadLetter ? 'unrecognized-fixture-reference' : '00000000-0000-4000-8000-000000000001';
$ack = $case === 'missing ack id' ? '' : "ack:fixture-ack\n";
fwrite($socket,"MESSAGE\n".$ack."\n".$id."\0");
if ($deadLetter) {
    $frame = $read();
    if (!is_string($frame) || !str_starts_with($frame,"SEND\n") ||
        !str_contains($frame,"destination:/queue/ccs.deadletters.v1\n") ||
        !str_contains($frame,"persistent:true\n") ||
        !str_ends_with($frame,"\n\n".'{"reason":"INVALID_WORK_REFERENCE"}') ||
        !preg_match('/^receipt:([^\n]+)$/m',$frame,$match)) {exit(4);}
    $receipt = $case === 'missing confirmation' ? 'unrelated' : $match[1];
    fwrite($socket,"RECEIPT\nreceipt-id:$receipt\n\n\0");
}
$last = $read();
if (in_array($case,['valid','invalid reference'],true)) {
    if ($last !== "ACK\nid:fixture-ack\n\n") {exit(5);}
} elseif ($last !== false || !feof($socket)) {exit(6);}
echo "verified\n";
