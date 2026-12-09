<?php
declare(strict_types=1);

namespace CCS\Notifications;

function dns_get_record(string $host,int $type): array
{
    if ($host !== 'callback.fixture.test') {throw new \LogicException('Unexpected fixture host.');}
    return $GLOBALS['callbackAnswers'];
}

// Loaded only by the disposable worker fixture. Record which option failed before any I/O.
function curl_setopt_array(\CurlHandle $handle, array $options): bool
{
    $GLOBALS['callbackSetup'][] = 'options';
    if ($options[CURLOPT_RESOLVE] !== [$GLOBALS['callbackPin']]) {throw new \LogicException('Unexpected callback address.');}
    return $GLOBALS['callbackFault'] !== 'options' && \curl_setopt_array($handle,$options);
}

function curl_setopt(\CurlHandle $handle, int $option, mixed $value): bool
{
    if ($option !== CURLOPT_CAINFO) {throw new \LogicException('Expected callback CA option.');}
    $GLOBALS['callbackSetup'][] = 'ca';
    return $GLOBALS['callbackFault'] !== 'ca' && \curl_setopt($handle,$option,$value);
}

function curl_exec(\CurlHandle $handle): never
{
    throw new \LogicException('Attempted to send a callback with incomplete TLS options.');
}
