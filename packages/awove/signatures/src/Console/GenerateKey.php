<?php

namespace Awove\Signatures\Console;

use Awove\Signatures\Services\Integrity;
use Illuminate\Console\Command;

class GenerateKey extends Command
{
    protected $signature = 'signatures:keygen {path : New absolute private key file outside the application tree} {--key-id= : Public rotation identifier}';

    protected $description = 'Create an external owner-only Ed25519 application sealing key without printing private material';

    public function handle(): int
    {
        $path = (string) $this->argument('path');
        $id = (string) ($this->option('key-id') ?: 'ed25519-'.now()->utc()->format('YmdHis'));
        if (! extension_loaded('sodium') || ! Integrity::externalPath($path) || file_exists($path)
            || ! is_writable(dirname($path)) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}$/D', $id)) {
            $this->error('Choose a new file in an existing owner-only directory outside the application, and a valid key ID.');

            return self::FAILURE;
        }
        $mask = umask(0077);
        $temporary = null;
        try {
            $pair = sodium_crypto_sign_keypair();
            $secret = sodium_crypto_sign_secretkey($pair);
            $public = sodium_crypto_sign_publickey($pair);
            $fingerprint = hash('sha256', $public);
            $temporary = tempnam(dirname($path), '.signature-key-');
            if (! $temporary || ! chmod($temporary, 0600) || file_put_contents($temporary, json_encode(['schema' => 1, 'key_id' => $id,
                'secret_key' => base64_encode($secret), 'public_key' => base64_encode($public)], JSON_THROW_ON_ERROR), LOCK_EX) === false
                || ! link($temporary, $path)) {
                throw new \RuntimeException;
            }
            sodium_memzero($pair);
            sodium_memzero($secret);
            $this->info('Private sealing key created. No private material was printed.');
            $this->line('Public key ID: '.$id);
            $this->line('Public key: '.base64_encode($public));
            $this->line('Trusted SHA-256 fingerprint: '.$fingerprint);
            $this->warn('Record the public fingerprint independently. Back up the private key separately. Rotation requires preserving historical public fingerprints.');

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('The key could not be created. Existing files were not replaced.');

            return self::FAILURE;
        } finally {
            if ($temporary && is_file($temporary)) {
                unlink($temporary);
            }
            umask($mask);
        }
    }
}
