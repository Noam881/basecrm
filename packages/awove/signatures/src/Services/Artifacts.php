<?php

namespace Awove\Signatures\Services;

use Awove\Signatures\Models\Artifact;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Immutable ciphertext with authenticated encryption and independent plaintext digest verification. */
class Artifacts
{
    public function put(#[\SensitiveParameter] string $bytes, string $kind, ?string $requestId = null, ?string $templateVersionId = null, int $revision = 0, string $mime = 'application/pdf', ?string $recipientId = null, ?int $templateId = null): Artifact
    {
        if ($bytes === '' || strlen($bytes) > 64 * 1024 * 1024 || ! preg_match('/^[a-z][a-z0-9_-]{0,39}$/D', $kind) || $revision < 0) {
            throw new \InvalidArgumentException('Invalid signature artifact.');
        }
        $digest = hash('sha256', $bytes);

        return DB::transaction(function () use ($bytes, $kind, $requestId, $templateVersionId, $revision, $mime, $recipientId, $templateId, $digest) {
            if ($requestId !== null) {
                // Callers already lock the request; this also serializes direct/retried artifact writes.
                DB::table('signature_requests')->where('id', $requestId)->lockForUpdate()->first();
                $existing = Artifact::where('request_id', $requestId)->where('kind', $kind)->where('revision', $revision)->first();
                if ($existing) {
                    if (! hash_equals($existing->sha256, $digest) || $existing->size_bytes !== strlen($bytes) || $existing->mime_type !== $mime) {
                        throw new \RuntimeException('An immutable artifact already exists with different bytes.');
                    }
                    $this->read($existing);

                    return $existing;
                }
            }
            $id = (string) Str::uuid();
            $disk = (string) config('signatures.artifact_disk', 'local');
            $storage = $this->privateDisk($disk);
            $path = 'signatures/artifacts/'.$id.'.enc';
            // Bind the ciphertext to immutable identity/digest metadata to detect file substitution too.
            $ciphertext = Crypt::encryptString(json_encode(['schema' => 1, 'id' => $id, 'sha256' => $digest, 'bytes' => base64_encode($bytes)], JSON_THROW_ON_ERROR));
            if (! $storage->put($path, $ciphertext, ['visibility' => 'private']) || ! hash_equals(hash('sha256', $ciphertext), hash('sha256', $storage->get($path)))) {
                $storage->delete($path);
                throw new \RuntimeException('The encrypted artifact could not be durably verified.');
            }
            try {
                return Artifact::create(['id' => $id, 'request_id' => $requestId, 'template_id' => $templateId, 'template_version_id' => $templateVersionId,
                    'recipient_id' => $recipientId, 'kind' => $kind, 'revision' => $revision, 'disk' => $disk, 'path' => $path,
                    'sha256' => $digest, 'size_bytes' => strlen($bytes), 'mime_type' => $mime,
                    'metadata' => ['encryption' => 'laravel-crypt-v1', 'ciphertext_sha256' => hash('sha256', $ciphertext)]]);
            } catch (\Throwable $error) {
                $storage->delete($path);
                throw $error;
            }
        });
    }

    public function read(Artifact $artifact): string
    {
        if (! preg_match('#^signatures/artifacts/[a-f0-9-]{36}\.enc$#D', $artifact->path)) {
            throw new \RuntimeException('Invalid signature artifact path.');
        }
        $ciphertext = $this->privateDisk($artifact->disk)->get($artifact->path);
        if (! hash_equals((string) ($artifact->metadata['ciphertext_sha256'] ?? ''), hash('sha256', $ciphertext))) {
            throw new \RuntimeException('Signature artifact ciphertext integrity check failed.');
        }
        $envelope = json_decode(Crypt::decryptString($ciphertext), true, 8, JSON_THROW_ON_ERROR);
        $bytes = base64_decode($envelope['bytes'] ?? '', true);
        if (($envelope['schema'] ?? null) !== 1 || ($envelope['id'] ?? null) !== $artifact->id || $bytes === false
            || strlen($bytes) !== $artifact->size_bytes || ! hash_equals($artifact->sha256, hash('sha256', $bytes))
            || ! hash_equals($artifact->sha256, (string) ($envelope['sha256'] ?? ''))) {
            throw new \RuntimeException('Signature artifact plaintext integrity check failed.');
        }

        return $bytes;
    }

    private function privateDisk(string $disk): Filesystem
    {
        $configuration = config('filesystems.disks.'.$disk, []);
        if ($disk === 'public' || ($configuration['visibility'] ?? 'private') === 'public' || ($configuration['driver'] ?? null) === null) {
            throw new \RuntimeException('Signature artifacts require a configured private disk.');
        }
        if ($configuration['driver'] === 'local') {
            self::assertPrivateLocalPath((string) ($configuration['root'] ?? ''));
        }

        return Storage::disk($disk);
    }

    /** Shared boundary for encrypted storage and deliberate plaintext CLI exports. */
    public static function assertPrivateLocalPath(string $root): void
    {
        if (! str_starts_with($root, '/') || str_contains($root, "\0")) {
            throw new \RuntimeException('Signature storage requires an absolute private root.');
        }
        $ancestor = $root;
        $suffix = '';
        while (($resolved = realpath($ancestor)) === false) {
            $parent = dirname($ancestor);
            if ($parent === $ancestor) {
                throw new \RuntimeException('Signature storage root could not be resolved.');
            }
            $suffix = '/'.basename($ancestor).$suffix;
            $ancestor = $parent;
        }
        // Check both the lexical URL-exposed alias and its canonical target, including new subfolders.
        $publicDisk = (string) config('filesystems.disks.public.root', '');
        foreach (array_filter([public_path(), realpath(public_path()), $publicDisk, $publicDisk !== '' ? realpath($publicDisk) : null]) as $public) {
            foreach ([$root, rtrim($resolved, '/').$suffix] as $candidate) {
                if ($candidate === $public || str_starts_with($candidate, rtrim($public, '/').'/')) {
                    throw new \RuntimeException('Signature storage cannot be served from the public directory.');
                }
            }
        }
    }
}
