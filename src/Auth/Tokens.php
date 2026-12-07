<?php

declare(strict_types=1);

namespace CCS\Auth;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Configuration\DocumentJson;
use CCS\Crypto\MlDsa65;
use SensitiveParameter;

final class Tokens
{
    private readonly \OpenSSLAsymmetricKey $signingKey;

    /** @param array<string,string> $verificationKeys */
    public function __construct(
        private readonly string $kid,
        #[SensitiveParameter] string $signingKey,
        private readonly array $verificationKeys,
        public readonly int $ttl = 900,
    ) {
        $this->signingKey = MlDsa65::privateKey($signingKey);
        if ($ttl < 1 || !hash_equals(MlDsa65::publicPem($this->signingKey), $verificationKeys[$kid] ?? '')) {
            throw new \RuntimeException('Invalid JWT configuration.');
        }
    }

    private static function encode(string $value): string
    {
        return sodium_bin2base64($value, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    private static function decode(string $value): string
    {
        return sodium_base642bin($value, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /** @param array<string,string> $identity */
    public function issue(array $identity, int $now): string
    {
        $header = self::encode(json_encode(['alg' => MlDsa65::ALGORITHM, 'typ' => 'JWT', 'kid' => $this->kid], JSON_THROW_ON_ERROR));
        $claims = ['iss' => 'ccs', 'aud' => 'ccs-api', 'iat' => $now, 'nbf' => $now, 'exp' => $now + $this->ttl, 'jti' => Input::uuid()] + $identity;
        $signed = $header . '.' . self::encode(json_encode($claims, JSON_THROW_ON_ERROR));
        return $signed . '.' . self::encode(MlDsa65::sign($signed, $this->signingKey));
    }

    /** @return array<array-key,mixed> */
    public function verify(#[SensitiveParameter] string $jwt, int $now): array
    {
        $invalid = new Problem(401, 'UNAUTHORIZED', 'Authentication required.');
        if (strlen($jwt) > 16384 || substr_count($jwt, '.') !== 2) {
            throw $invalid;
        }
        try {
            [$header, $payload, $signature] = explode('.', $jwt);
            $meta = DocumentJson::decode(self::decode($header), 8, uniqueMembers: true);
            if (!$meta instanceof \stdClass || count((array)$meta) !== 3 || ($meta->alg ?? null) !== MlDsa65::ALGORITHM
                || ($meta->typ ?? null) !== 'JWT' || !is_string($meta->kid ?? null)) {
                throw $invalid;
            }
            $key = $this->verificationKeys[$meta->kid] ?? null;
            $bytes = self::decode($signature);
            if (!is_string($key) || strlen($bytes) !== MlDsa65::SIGNATURE_BYTES || !MlDsa65::validPublicKey($key) ||
                openssl_verify("$header.$payload", $bytes, $key, 0) !== 1) {
                throw $invalid;
            }
            $object = DocumentJson::decode(self::decode($payload), 8, uniqueMembers: true);
            if (!$object instanceof \stdClass) {
                throw $invalid;
            }
            $claims = (array)$object;
            $issued = $claims['iat'] ?? null;
            $expires = $claims['exp'] ?? null;
            if (!is_int($issued) || !is_int($expires) || ($claims['nbf'] ?? null) !== $issued) {
                throw $invalid;
            }
            if (!is_string($claims['sub'] ?? null) || !is_string($claims['appId'] ?? null) ||
                !is_string($claims['credentialId'] ?? null) || !is_string($claims['type'] ?? null) ||
                !is_string($claims['jti'] ?? null)) {
                throw $invalid;
            }
            if (($claims['iss'] ?? null) !== 'ccs' || ($claims['aud'] ?? null) !== 'ccs-api' ||
                $expires <= $now || $issued < 0 || $issued > $now ||
                $expires - $issued > $this->ttl || !in_array($claims['type'], ['owner','client'], true)) {
                throw $invalid;
            }
            foreach (['appId','credentialId','jti'] as $field) {
                Input::identifier($claims[$field], $field);
            }
            if ($claims['type'] === 'owner') {
                Input::identifier($claims['sub'], 'ownerId');
            }
            if (array_key_exists('scope',$claims) || array_key_exists('resultId',$claims)) {
                if (($claims['scope'] ?? null) !== 'credential-result' || $claims['type'] !== 'client' || !is_string($claims['resultId'] ?? null)) {
                    throw $invalid;
                }
                Input::identifier($claims['resultId'],'resultId');
            }
            // Keep all verified extension claims, including their original order.
            return $claims;
        } catch (\Throwable) {
            throw $invalid;
        }
    }
}
