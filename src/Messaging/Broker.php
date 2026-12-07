<?php

declare(strict_types=1);

namespace CCS\Messaging;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Runtime;
use RuntimeException;

final class Broker
{
    /** @var resource */
    private $socket;
    private const QUEUE = '/queue/ccs.operations.v1';
    public const REPLAY_SECONDS = 60;

    public function __construct()
    {
        $endpoint = getenv('CCS_BROKER') ?: 'tcp://rabbitmq:61613';
        $socket = stream_socket_client($endpoint, $errno, $message, 3);
        if ($socket === false) {
            throw new RuntimeException('Broker unavailable.');
        }
        $this->socket = $socket;
        stream_set_timeout($this->socket, 5);
        $this->send('STOMP', [
            'accept-version'=>'1.2', 'host'=>'/', 'login'=>getenv('CCS_BROKER_USER') ?: 'ccs',
            'passcode'=>Runtime::secret('CCS_BROKER_PASSWORD'), 'heart-beat'=>'0,0',
        ]);
        $this->receive('CONNECTED');
    }

    /** @param array<string,string> $headers */
    private function send(string $command, array $headers, string $body = ''): void
    {
        $frame = $command . "\n";
        foreach ($headers as $name => $value) {
            if (strpbrk($value, "\r\n") !== false || str_contains($value, "\0")) {
                throw new RuntimeException('Invalid broker header.');
            }
            $frame .= "$name:$value\n";
        }
        $frame .= "\n" . $body . "\0";
        while ($frame !== '') {
            $count = fwrite($this->socket, $frame);
            if (!$count) {
                throw new RuntimeException('Broker write failed.');
            }
            $frame = substr($frame, $count);
        }
    }

    /** @return array{array<string,string>,string} */
    private function receive(string $expected): array
    {
        do {
            $line = fgets($this->socket, 256);
            if ($line === false) {
                throw new RuntimeException('Broker connection interrupted.');
            }
            $type = rtrim($line, "\r\n");
        } while ($type === '');
        if ($type !== $expected) {
            throw new RuntimeException('Unexpected broker response.');
        }
        $headers = [];
        for ($n = 0; $n < 64; ++$n) {
            $line = fgets($this->socket, 4096);
            if ($line === false) {
                throw new RuntimeException('Incomplete broker header.');
            }
            if (rtrim($line, "\r\n") === '') {
                break;
            }
            $pair = explode(':', rtrim($line, "\r\n"), 2);
            if (count($pair) !== 2) {
                throw new RuntimeException('Malformed broker header.');
            }
            $headers[$pair[0]] = $pair[1];
        }
        if ($n === 64) {throw new RuntimeException('Too many broker headers.');}
        $body = stream_get_line($this->socket, 4096, "\0");
        if ($body === false || strlen($body) >= 4096) {
            throw new RuntimeException('Incomplete or oversized broker frame.');
        }
        return [$headers,$body];
    }

    public function publish(string $id): void
    {
        $this->publishConfirmed(self::QUEUE, $id, ['expiration'=>(string)(self::REPLAY_SECONDS * 1000)]);
    }

    /** @param array<string,string> $headers */
    private function publishConfirmed(string $destination, string $body, array $headers = []): void
    {
        $receipt = Input::uuid();
        $this->send('SEND', ['destination'=>$destination,'persistent'=>'true','receipt'=>$receipt,'content-length'=>(string) strlen($body)] + $headers, $body);
        [$headers] = $this->receive('RECEIPT');
        if (($headers['receipt-id'] ?? null) !== $receipt) {
            throw new RuntimeException('Missing broker confirmation.');
        }
    }

    public function subscribe(): void
    {
        $this->send('SUBSCRIBE', ['id'=>'ccs','destination'=>self::QUEUE,'ack'=>'client-individual','prefetch-count'=>'1']);
    }

    public function next(callable $process): void
    {
        [$headers,$id] = $this->receive('MESSAGE');
        if (!isset($headers['ack']) || $headers['ack'] === '') {throw new RuntimeException('Missing broker acknowledgement identifier.');}
        try {
            $id = Input::identifier($id, 'operationId');
        } catch (Problem) {
            $this->publishConfirmed('/queue/ccs.deadletters.v1', '{"reason":"INVALID_WORK_REFERENCE"}');
            $this->send('ACK', ['id'=>$headers['ack']]);
            return;
        }
        $process($id);
        $this->send('ACK', ['id'=>$headers['ack']]);
    }
}
