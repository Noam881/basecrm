<?php

namespace Awove\Signatures\Services;

/** Application integrity evidence only: neither a signer certificate nor an independent trusted timestamp. */
class Integrity
{
    public function ready(): bool
    {
        try {
            $this->key();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function seal(#[\SensitiveParameter] array $payload): array
    {
        $key = $this->key();
        $secret = $key['secret'];
        unset($key['secret']);
        try {
            return ['seal' => base64_encode(sodium_crypto_sign_detached(self::message($payload), $secret)),
                'key_id' => $key['key_id'], 'public_key' => base64_encode($key['public']), 'fingerprint' => $key['fingerprint'],
                'algorithm' => 'Ed25519', 'canonicalization' => 'base-canonical-json-v1'];
        } finally {
            sodium_memzero($secret);
        }
    }

    /** Verification requires a separately pinned fingerprint, never trust an export's self-asserted public key. */
    public function verify(#[\SensitiveParameter] array $payload, array $seal, ?string $trustedFingerprint = null): bool
    {
        if (! extension_loaded('sodium')) {
            return false;
        }
        $public = base64_decode($seal['public_key'] ?? '', true);
        $signature = base64_decode($seal['seal'] ?? '', true);
        $trustedFingerprint ??= (string) config('signatures.seal_public_fingerprint', '');
        if ($public === false || $signature === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ($seal['algorithm'] ?? 'Ed25519') !== 'Ed25519' || ($seal['canonicalization'] ?? 'base-canonical-json-v1') !== 'base-canonical-json-v1'
            || ! preg_match('/^[a-f0-9]{64}$/D', $trustedFingerprint) || ! hash_equals($trustedFingerprint, hash('sha256', $public))
            || (isset($seal['fingerprint']) && ! hash_equals($trustedFingerprint, $seal['fingerprint']))) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($signature, self::message($payload), $public);
        } catch (\Throwable) {
            return false;
        }
    }

    public function publicIdentity(): array
    {
        $key = $this->key();
        sodium_memzero($key['secret']);

        return ['key_id' => $key['key_id'], 'public_key' => base64_encode($key['public']), 'fingerprint' => $key['fingerprint'], 'algorithm' => 'Ed25519'];
    }

    public static function message(#[\SensitiveParameter] array $payload): string
    {
        return "Base CRM Signatures integrity seal v1\n".self::canonical($payload);
    }

    /** Versioned deterministic JSON, not an assertion of RFC 8785 support. Object keys sort, array order stays. */
    public static function canonical(#[\SensitiveParameter] array $payload): string
    {
        $sort = function ($value) use (&$sort) {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value, SORT_STRING);
                }

                return array_map($sort, $value);
            }
            if (is_object($value) || is_resource($value) || (is_float($value) && ! is_finite($value))) {
                throw new \InvalidArgumentException('Seal payload must contain finite JSON values only.');
            }
            if (is_float($value) && $value >= PHP_INT_MIN && $value <= PHP_INT_MAX && $value === (float) (int) $value) {
                return (int) $value;
            }

            return $value;
        };

        return json_encode($sort($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function externalPath(string $path): bool
    {
        if (! str_starts_with($path, '/') || str_contains($path, "\0")) {
            return false;
        }
        try {
            // Persistent public disks can live outside the release tree and be reached through aliases.
            Artifacts::assertPrivateLocalPath($path);
        } catch (\RuntimeException) {
            return false;
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }
        $lexical = '/'.implode('/', $parts);
        // Deny the logical application/public path before following an ancestor symlink outside it.
        foreach ([base_path(), public_path()] as $protected) {
            if ($lexical === $protected || str_starts_with($lexical, rtrim($protected, '/').'/')) {
                return false;
            }
        }
        $directory = realpath(dirname($path));
        if ($directory === false || is_link($path)) {
            return false;
        }
        $resolved = realpath($path) ?: $directory.'/'.basename($path);
        foreach (array_filter([realpath(base_path()), realpath(public_path())]) as $protected) {
            if ($resolved === $protected || str_starts_with($resolved, $protected.'/') || $lexical === $protected || str_starts_with($lexical, $protected.'/')) {
                return false;
            }
        }

        return (fileperms($directory) & 0077) === 0;
    }

    private function key(): array
    {
        $path = (string) config('signatures.seal_key_path', '');
        $pinned = (string) config('signatures.seal_public_fingerprint', '');
        if (! extension_loaded('sodium') || ! self::externalPath($path) || ! is_file($path) || ! is_readable($path)
            || (fileperms($path) & 0077) !== 0 || filesize($path) > 16384 || ! preg_match('/^[a-f0-9]{64}$/D', $pinned)) {
            throw new \RuntimeException('A protected external sealing key and pinned fingerprint are required.');
        }
        $json = json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        $secret = base64_decode($json['secret_key'] ?? '', true);
        $public = base64_decode($json['public_key'] ?? '', true);
        if (($json['schema'] ?? null) !== 1 || $secret === false || $public === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
            || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || ! hash_equals($public, sodium_crypto_sign_publickey_from_secretkey($secret))
            || ! hash_equals($pinned, hash('sha256', $public)) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}$/D', $json['key_id'] ?? '')) {
            throw new \RuntimeException('Sealing key validation failed.');
        }

        return ['secret' => $secret, 'public' => $public, 'fingerprint' => $pinned, 'key_id' => $json['key_id']];
    }
}
