#!/usr/bin/env php
<?php

/** Synthetic independent-verifier regression checks; no Laravel/database/network or retained private key. */
declare(strict_types=1);

require __DIR__.'/../src/Services/Integrity.php';

use Awove\Signatures\Services\Integrity;

$directory = sys_get_temp_dir().'/signature-verifier-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$pair = sodium_crypto_sign_keypair();
$public = sodium_crypto_sign_publickey($pair);
$secret = sodium_crypto_sign_secretkey($pair);
$fingerprint = hash('sha256', $public);
$seal = fn (array $payload) => ['seal' => base64_encode(sodium_crypto_sign_detached(Integrity::message($payload), $secret)),
    'key_id' => 'fictional-key-one', 'public_key' => base64_encode($public), 'fingerprint' => $fingerprint,
    'algorithm' => 'Ed25519', 'canonicalization' => 'base-canonical-json-v1'];
$run = function (bool $expected, string $label, ?string $pin = null) use ($directory, $fingerprint): void {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __DIR__.'/verify-export.php', $directory, $pin ?? $fingerprint], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start standalone verifier.');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $success = proc_close($process) === 0;
    if ($success !== $expected) {
        throw new RuntimeException($label.': '.$stdout.$stderr);
    }
};
try {
    $document = '%PDF-FICTIONAL-ONLY';
    $identity = ['key_id' => 'fictional-key-one', 'public_key' => base64_encode($public), 'fingerprint' => $fingerprint, 'algorithm' => 'Ed25519'];
    $receipt = ['request_id' => 'fictional-request', 'recipient_id' => 'fictional-signer', 'fields' => ['signature' => [[0.0, 1.0], [.35, .5]]],
        'verification_key' => $identity, 'document_sha256' => hash('sha256', $document), 'consent_text' => 'Fictional test only'];
    $contents = ['original-0.pdf' => $document, 'presented-0.pdf' => $document, 'final-1.pdf' => $document.' FINAL',
        'acceptance-1-1.json' => json_encode(['receipt' => $receipt, 'seal' => $seal($receipt)], JSON_THROW_ON_ERROR)];
    $files = [];
    foreach ($contents as $name => $bytes) {
        file_put_contents($directory.'/'.$name, $bytes);
        $files[] = ['name' => $name, 'sha256' => hash('sha256', $bytes), 'size_bytes' => strlen($bytes),
            'kind' => str_starts_with($name, 'final') ? 'final' : (str_starts_with($name, 'acceptance') ? 'acceptance-1' : 'presented'), 'revision' => 1];
    }
    $manifest = ['schema' => 'base-signatures-manifest-1', 'request_id' => 'fictional-request', 'files' => $files,
        'final_sha256' => hash('sha256', $document.' FINAL'), 'evidence_through_sequence' => 4, 'assurance' => 'Fictional application evidence'];
    $manifestBytes = json_encode($manifest, JSON_THROW_ON_ERROR);
    file_put_contents($directory.'/manifest.json', $manifestBytes);
    file_put_contents($directory.'/seal.json', json_encode($seal($manifest), JSON_THROW_ON_ERROR));
    $run(true, 'complete package');
    $run(false, 'wrong independent pin', str_repeat('0', 64));
    file_put_contents($directory.'/final-1.pdf', 'ALTERED');
    $run(false, 'changed final');
    file_put_contents($directory.'/final-1.pdf', $contents['final-1.pdf']);
    unlink($directory.'/original-0.pdf');
    $run(false, 'missing original');
    file_put_contents($directory.'/original-0.pdf', $contents['original-0.pdf']);
    $supplement = ['schema' => 'base-signatures-supplement-1', 'request_id' => 'fictional-request', 'completion_manifest_sha256' => hash('sha256', $manifestBytes),
        'events' => [['sequence' => 5, 'event' => 'completed', 'result' => 'success', 'details' => [], 'event_at' => '2026-12-08T00:00:00Z']]];
    $writeSupplement = function (array $data) use ($directory, $seal): void {
        file_put_contents($directory.'/supplement.json', json_encode($data, JSON_THROW_ON_ERROR));
        file_put_contents($directory.'/supplement-seal.json', json_encode($seal($data), JSON_THROW_ON_ERROR));
    };
    $writeSupplement($supplement);
    $run(true, 'sealed later events');
    $changed = $supplement;
    $changed['events'][0]['event'] = 'ALTERED';
    file_put_contents($directory.'/supplement.json', json_encode($changed));
    $run(false, 'changed supplement');
    $changed['completion_manifest_sha256'] = str_repeat('0', 64);
    $writeSupplement($changed);
    $run(false, 'signed supplement for another completion manifest');
    $changed = $supplement;
    $changed['events'][0]['sequence'] = 4;
    $writeSupplement($changed);
    $run(false, 'signed supplement with duplicate historical sequence');
    $writeSupplement($supplement);
    unlink($directory.'/supplement-seal.json');
    $run(false, 'missing supplement seal');
    fwrite(STDOUT, json_encode(['standalone_verifier_checks' => 9, 'passed' => 9, 'synthetic_only' => true], JSON_THROW_ON_ERROR).PHP_EOL);
} finally {
    sodium_memzero($secret);
    sodium_memzero($pair);
    foreach (glob($directory.'/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
}
