<?php

declare(strict_types=1);

namespace CCS\Notifications;

use CCS\Api\Problem;

final class Destination
{
    /** @return array{string,int,string} */
    public static function resolve(mixed $uri): array
    {
        $invalid = new Problem(400, 'INVALID_CALLBACK', 'Callback must have a permitted HTTPS destination.');
        if (!is_string($uri) || strlen($uri) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $uri)) {
            throw $invalid;
        }
        $parts = parse_url($uri);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['fragment']) || isset($parts['query']) || !isset($parts['host'])) {
            throw $invalid;
        }
        $host = trim($parts['host'], '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')) {
                throw $invalid;
            }
            $answers = dns_get_record($host, DNS_A | DNS_AAAA);
            $ips = array_merge(array_column($answers ?: [], 'ip'), array_column($answers ?: [], 'ipv6'));
        }
        if (!$ips) {
            throw $invalid;
        }
        foreach ($ips as $ip) {
            if (!is_string($ip)) {throw $invalid;}
            $permitted = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
            if (!$permitted && self::privateAllowed($host, $parts['port'] ?? 443, $ip)) {
                $permitted = true;
            }
            if (!$permitted ||
                str_starts_with(strtolower($ip), '::ffff:') || str_starts_with(strtolower($ip), '64:ff9b:') ||
                str_starts_with(strtolower($ip), '2002:')) {
                throw $invalid;
            }
        }
        $pinned = $ips[0];
        if (!is_string($pinned)) {throw $invalid;}
        return [$host, $parts['port'] ?? 443, $pinned];
    }

    private static function privateAllowed(string $host, int $port, string $ip): bool
    {
        $packed = inet_pton($ip);
        if ($packed === false) {return false;}
        $private = strlen($packed) === 4
            ? (ord($packed[0]) === 10 || (ord($packed[0]) === 172 && (ord($packed[1]) & 240) === 16)
                || (ord($packed[0]) === 192 && ord($packed[1]) === 168))
            : ((ord($packed[0]) & 254) === 252);
        if (!$private) {
            return false;
        }
        $allow = json_decode(getenv('CCS_CALLBACK_PRIVATE_ALLOWLIST') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
        $addresses = is_array($allow) ? ($allow[strtolower($host).':'.$port] ?? null) : null;
        return is_array($addresses) && in_array($ip,$addresses,true);
    }
}
