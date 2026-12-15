#!/usr/bin/env php
<?php

/** Standalone PHP 8.5 + ext-sodium verifier. No Laravel, credentials, database or network required. */
declare(strict_types=1);

function canonical(array $payload): string
{
    $sort = function ($value) use (&$sort) {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map($sort, $value);
        }
        if (is_object($value) || is_resource($value) || (is_float($value) && ! is_finite($value))) {
            throw new RuntimeException('Invalid canonical value.');
        }
        if (is_float($value) && $value >= PHP_INT_MIN && $value <= PHP_INT_MAX && $value === (float) (int) $value) {
            return (int) $value;
        }

        return $value;
    };

    return json_encode($sort($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function jsonFile(string $path): array
{
    if (! is_file($path) || is_link($path) || filesize($path) > 10 * 1024 * 1024) {
        throw new RuntimeException('Missing, linked or oversized metadata file.');
    }
    $data = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
    if (! is_array($data)) {
        throw new RuntimeException('Invalid JSON metadata.');
    }

    return $data;
}

function validSeal(array $payload, array $seal, array $pins): bool
{
    $public = base64_decode($seal['public_key'] ?? '', true);
    $signature = base64_decode($seal['seal'] ?? '', true);
    if (($seal['algorithm'] ?? 'Ed25519') !== 'Ed25519' || ($seal['canonicalization'] ?? 'base-canonical-json-v1') !== 'base-canonical-json-v1'
        || $public === false || $signature === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
        || ! in_array(hash('sha256', $public), $pins, true)) {
        return false;
    }
    if (isset($seal['fingerprint']) && ! hash_equals(hash('sha256', $public), $seal['fingerprint'])) {
        return false;
    }

    return sodium_crypto_sign_verify_detached($signature, "Base CRM Signatures integrity seal v1\n".canonical($payload), $public);
}

try {
    if (! extension_loaded('sodium') || count($argv) < 3) {
        throw new RuntimeException('Usage: php verify-export.php /unpacked/export TRUSTED_SHA256_FINGERPRINT [HISTORICAL_FINGERPRINT ...]');
    }
    $directory = realpath($argv[1]);
    $pins = array_slice($argv, 2);
    foreach ($pins as $pin) {
        if (! preg_match('/^[a-f0-9]{64}$/D', $pin)) {
            throw new RuntimeException('A trusted public-key fingerprint must be supplied independently, not copied from the export.');
        }
    }
    if (! $directory || ! is_dir($directory) || is_link($argv[1])) {
        throw new RuntimeException('Choose an unpacked, non-symlink export directory.');
    }
    $manifest = jsonFile($directory.'/manifest.json');
    $seal = jsonFile($directory.'/seal.json');
    if (($manifest['schema'] ?? '') !== 'base-signatures-manifest-1' || ! validSeal($manifest, $seal, $pins)) {
        throw new RuntimeException('Manifest seal is invalid or its key is not independently trusted.');
    }
    $files = $manifest['files'] ?? null;
    if (! is_array($files) || ! count($files) || count($files) > 500) {
        throw new RuntimeException('Invalid file inventory.');
    }
    $names = [];
    $finalFound = false;
    $receipts = 0;
    foreach ($files as $file) {
        $name = $file['name'] ?? '';
        if (! preg_match('/^[a-z][a-z0-9_-]{0,100}\.(pdf|json|html|bin)$/D', $name) || isset($names[$name]) || in_array($name, ['manifest.json', 'seal.json'], true)) {
            throw new RuntimeException('Invalid or duplicate inventory filename.');
        }
        $names[$name] = true;
        $path = $directory.'/'.$name;
        if (! is_file($path) || is_link($path) || ! is_int($file['size_bytes'] ?? null) || filesize($path) !== $file['size_bytes']
            || ! preg_match('/^[a-f0-9]{64}$/D', $file['sha256'] ?? '') || ! hash_equals($file['sha256'], hash_file('sha256', $path))) {
            throw new RuntimeException('A required artifact is missing or changed: '.$name);
        }
        if (($file['kind'] ?? '') === 'final' && hash_equals($manifest['final_sha256'] ?? '', $file['sha256'])) {
            $finalFound = true;
        }
        if (str_starts_with($file['kind'] ?? '', 'acceptance-')) {
            $receipt = jsonFile($path);
            $proof = is_array($receipt['seal'] ?? null) ? $receipt['seal'] : array_merge($seal, ['seal' => $receipt['seal'] ?? '', 'key_id' => $receipt['key_id'] ?? '']);
            if (! is_array($receipt['receipt'] ?? null) || ($receipt['receipt']['request_id'] ?? null) !== ($manifest['request_id'] ?? null)
                || ! validSeal($receipt['receipt'], $proof, $pins)) {
                throw new RuntimeException('An individual acceptance seal is invalid: '.$name);
            }
            if (isset($receipt['receipt']['verification_key'])) {
                $boundKey = $receipt['receipt']['verification_key'];
                if (! is_array($boundKey) || ($boundKey['public_key'] ?? null) !== ($proof['public_key'] ?? null)
                    || ($boundKey['key_id'] ?? null) !== ($proof['key_id'] ?? null) || ($boundKey['fingerprint'] ?? null) !== ($proof['fingerprint'] ?? null)) {
                    throw new RuntimeException('An acceptance verification identity differs from its signed receipt.');
                }
            }
            $referenced = $receipt['receipt']['document_sha256'] ?? '';
            if (! in_array($referenced, array_column($files, 'sha256'), true)) {
                throw new RuntimeException('An acceptance references a document missing from the package.');
            }
            $receipts++;
        }
    }
    if (! $finalFound || $receipts < 1) {
        throw new RuntimeException('The package lacks its final document or individual acceptance evidence.');
    }
    $laterEvents = 0;
    if (file_exists($directory.'/supplement.json') || file_exists($directory.'/supplement-seal.json')) {
        $supplement = jsonFile($directory.'/supplement.json');
        $supplementSeal = jsonFile($directory.'/supplement-seal.json');
        if (($supplement['schema'] ?? '') !== 'base-signatures-supplement-1'
            || ($supplement['request_id'] ?? null) !== ($manifest['request_id'] ?? null)
            || ! hash_equals(hash_file('sha256', $directory.'/manifest.json'), $supplement['completion_manifest_sha256'] ?? '')
            || ! validSeal($supplement, $supplementSeal, $pins) || ! is_array($supplement['events'] ?? null)
            || count($supplement['events']) > 100000 || ! is_int($manifest['evidence_through_sequence'] ?? null)) {
            throw new RuntimeException('The later-events supplement is invalid, changed or refers to another completion manifest.');
        }
        $lastSequence = $manifest['evidence_through_sequence'];
        foreach ($supplement['events'] as $event) {
            if (! is_int($event['sequence'] ?? null) || $event['sequence'] <= $lastSequence || ! is_string($event['event'] ?? null)
                || ! is_string($event['result'] ?? null) || ! is_array($event['details'] ?? null) || ! is_string($event['event_at'] ?? null)) {
                throw new RuntimeException('Later event sequence or structure is invalid.');
            }
            $lastSequence = $event['sequence'];
            $laterEvents++;
        }
    }
    fwrite(STDOUT, json_encode(['verified' => true, 'request_id' => $manifest['request_id'], 'files' => count($files), 'acceptances' => $receipts,
        'verified_later_events' => $laterEvents,
        'assurance' => 'Application integrity verified against independently supplied public fingerprints. This is not signer identity certification or an independent trusted timestamp.'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Verification failed: '.$error->getMessage().PHP_EOL);
    exit(1);
}
