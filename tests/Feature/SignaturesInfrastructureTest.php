<?php

use App\Models\User;
use Awove\Signatures\Models\Artifact;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\Template;
use Awove\Signatures\Models\TemplateVersion;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\Integrity;
use Awove\Signatures\Services\Pdf;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->signatureKeyDirectory = sys_get_temp_dir().'/signature-infrastructure-'.bin2hex(random_bytes(8));
    mkdir($this->signatureKeyDirectory, 0700);
    $this->signatureKeyPath = $this->signatureKeyDirectory.'/seal.json';
    $pair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($pair);
    file_put_contents($this->signatureKeyPath, json_encode(['schema' => 1, 'key_id' => 'fictional-key-one', 'secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)), 'public_key' => base64_encode($public)]));
    chmod($this->signatureKeyPath, 0600);
    $this->signaturePublicFingerprint = hash('sha256', $public);
    config(['signatures.seal_key_path' => $this->signatureKeyPath, 'signatures.seal_public_fingerprint' => $this->signaturePublicFingerprint]);
    config(['filesystems.disks.signature-test' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/signature-test'), 'visibility' => 'private']]);
    Storage::fake('signature-test');
    config(['signatures.artifact_disk' => 'signature-test']);
});

afterEach(function () {
    foreach (glob($this->signatureKeyDirectory.'/*') as $path) {
        if (is_dir($path)) {
            foreach (glob($path.'/*') as $child) {
                unlink($child);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($this->signatureKeyDirectory);
});

function signatureInfrastructureRequest(): SignatureRequest
{
    $user = User::factory()->create(['name' => 'Noa Levi', 'email' => 'noa.signature-infrastructure@example.test']);
    $template = Template::create(['name' => 'Fictional Hebrew agreement', 'language' => 'he', 'created_by' => $user->id]);
    $source = app(Artifacts::class)->put('%PDF-FICTIONAL-ARTIFACT-BYTE-TEST', 'source', templateId: $template->id);
    $version = TemplateVersion::create(['template_id' => $template->id, 'version' => 1, 'artifact_id' => $source->id,
        'fields' => [], 'roles' => [], 'policy' => ['method' => 'email'], 'consent_text' => 'Fictional test only', 'consent_version' => 'test-1',
        'language' => 'he', 'readiness' => [], 'created_by' => $user->id]);

    return SignatureRequest::create(['template_version_id' => $version->id, 'created_by' => $user->id, 'title' => 'Fictional test only', 'frozen_values' => []]);
}

it('encrypts exact original bytes and restores the same artifact from independent ciphertext backup', function () {
    $service = app(Artifacts::class);
    $bytes = "%PDF-1.7\nFICTIONAL ONLY\0\xFF\nשלום נועה לוי\n";
    $artifact = $service->put($bytes, 'source');
    $cipher = Storage::disk('signature-test')->get($artifact->path);
    expect($cipher)->not->toContain('FICTIONAL ONLY')->not->toContain('נועה')
        ->and($artifact->sha256)->toBe(hash('sha256', $bytes))->and($artifact->size_bytes)->toBe(strlen($bytes))
        ->and($service->read($artifact->fresh()))->toBe($bytes);
    // Reconcile metadata + ciphertext after an isolated file restore; no private key enters the database.
    Storage::disk('signature-test')->delete($artifact->path);
    expect(fn () => $service->read($artifact))->toThrow(RuntimeException::class);
    Storage::disk('signature-test')->put($artifact->path, $cipher, ['visibility' => 'private']);
    expect($service->read($artifact->fresh()))->toBe($bytes)
        ->and($artifact->toArray())->not->toHaveKeys(['disk', 'path', 'metadata']);
});

it('detects changed bytes wrong application keys and swapped ciphertext contexts', function () {
    $service = app(Artifacts::class);
    $a = $service->put('FICTIONAL-A', 'source');
    $b = $service->put('FICTIONAL-B', 'source');
    $cipher = Storage::disk('signature-test')->get($a->path);
    Storage::disk('signature-test')->put($a->path, Storage::disk('signature-test')->get($b->path));
    expect(fn () => $service->read($a))->toThrow(RuntimeException::class);
    Storage::disk('signature-test')->put($a->path, $cipher);
    $encrypter = Crypt::getFacadeRoot();
    Crypt::swap(new Encrypter(random_bytes(32), 'AES-256-CBC'));
    try {
        expect(fn () => $service->read($a))->toThrow(DecryptException::class);
    } finally {
        Crypt::swap($encrypter);
    }
    expect($service->read($a))->toBe('FICTIONAL-A');
});

it('returns exact duplicate request artifacts but refuses conflicting bytes or metadata and immutable mutation', function () {
    $request = signatureInfrastructureRequest();
    $service = app(Artifacts::class);
    $first = $service->put('FICTIONAL-EXACT', 'presented', $request->id, revision: 1);
    expect($service->put('FICTIONAL-EXACT', 'presented', $request->id, revision: 1)->id)->toBe($first->id)
        ->and(Artifact::where('request_id', $request->id)->count())->toBe(1);
    expect(fn () => $service->put('FICTIONAL-CHANGED', 'presented', $request->id, revision: 1))->toThrow(RuntimeException::class)
        ->and(fn () => $service->put('FICTIONAL-EXACT', 'presented', $request->id, revision: 1, mime: 'text/plain'))->toThrow(RuntimeException::class)
        ->and(fn () => $first->update(['sha256' => str_repeat('0', 64)]))->toThrow(LogicException::class)
        ->and(fn () => $first->delete())->toThrow(LogicException::class);
});

it('seals deterministic receipts and rejects alteration wrong independent pins and unprotected or public key paths', function () {
    $integrity = app(Integrity::class);
    $receipt = ['name' => 'נועה לוי', 'fields' => ['signature' => [[-0.0, 1.0], [.35, .5]]], 'document_sha256' => str_repeat('a', 64)];
    $seal = $integrity->seal($receipt);
    // Laravel encrypted:array performs this JSON round trip in the Acceptance model.
    $stored = Crypt::encryptString(json_encode($receipt, JSON_THROW_ON_ERROR));
    $reloaded = json_decode(Crypt::decryptString($stored), true, flags: JSON_THROW_ON_ERROR);
    expect($integrity->verify($reloaded, $seal))->toBeTrue()
        ->and($integrity->seal(array_reverse($receipt, true))['seal'])->toBe($seal['seal'])
        ->and($integrity->verify(array_replace($receipt, ['name' => 'CHANGED']), $seal))->toBeFalse()
        ->and($integrity->verify($receipt, $seal, str_repeat('0', 64)))->toBeFalse();
    chmod($this->signatureKeyPath, 0644);
    clearstatcache(true, $this->signatureKeyPath);
    expect($integrity->ready())->toBeFalse();
    chmod($this->signatureKeyPath, 0600);
    $alias = public_path('signature-key-alias-'.bin2hex(random_bytes(6)));
    symlink($this->signatureKeyDirectory, $alias);
    try {
        config(['signatures.seal_key_path' => $alias.'/seal.json']);
        expect($integrity->ready())->toBeFalse()
            ->and(Integrity::externalPath(public_path('../public/'.basename($alias).'/seal.json')))->toBeFalse();
        $originalBase = base_path();
        $originalPublic = public_path();
        $projectAlias = $this->signatureKeyDirectory.'/project-alias';
        symlink($originalBase, $projectAlias);
        try {
            app()->setBasePath($projectAlias);
            app()->usePublicPath($projectAlias.'/public');
            // Both the project ancestor and public child are symlinks, with an external final target.
            expect(Integrity::externalPath(public_path(basename($alias).'/seal.json')))->toBeFalse();
        } finally {
            app()->setBasePath($originalBase);
            app()->usePublicPath($originalPublic);
            unlink($projectAlias);
        }
    } finally {
        unlink($alias);
    }
});

it('rejects private-labelled storage exposed through public paths or symlink aliases', function () {
    $alias = public_path('signature-storage-alias-'.bin2hex(random_bytes(6)));
    $external = $this->signatureKeyDirectory.'/empty-ciphertext-disk';
    mkdir($external, 0700);
    symlink($external, $alias);
    try {
        foreach ([public_path('signature-new-uncreated/private'), $alias, $alias.'/uncreated/nested', config('filesystems.disks.public.root').'/signature-uncreated'] as $root) {
            config(['filesystems.disks.signature-exposed' => ['driver' => 'local', 'root' => $root, 'visibility' => 'private'], 'signatures.artifact_disk' => 'signature-exposed']);
            expect(fn () => app(Artifacts::class)->put('FICTIONAL-ONLY', 'source'))->toThrow(RuntimeException::class);
            expect(fn () => Artifacts::assertPrivateLocalPath($root))->toThrow(RuntimeException::class);
        }
        Artifacts::assertPrivateLocalPath($this->signatureKeyDirectory.'/new-private-export');
        expect(Artifact::count())->toBe(0)->and(glob($external.'/*'))->toBe([]);
    } finally {
        unlink($alias);
    }
});

it('generates external owner-only keys without replacing files or printing secret material', function () {
    $new = $this->signatureKeyDirectory.'/generated.json';
    expect(Artisan::call('signatures:keygen', ['path' => $new, '--key-id' => 'fictional-rotation-two']))->toBe(0);
    $key = json_decode(file_get_contents($new), true);
    expect(fileperms($new) & 0077)->toBe(0)->and(Artisan::output())->not->toContain($key['secret_key']);
    $before = file_get_contents($new);
    expect(Artisan::call('signatures:keygen', ['path' => $new]))->toBe(1)
        ->and(file_get_contents($new))->toBe($before);
});

it('refuses key generation in canonical public disk targets and aliases before writing key material', function () {
    $target = $this->signatureKeyDirectory.'/external-public-disk';
    mkdir($target, 0700);
    $webAlias = public_path('signature-public-key-disk-'.bin2hex(random_bytes(6)));
    $privateAlias = $this->signatureKeyDirectory.'/public-disk-alias';
    symlink($target, $webAlias);
    symlink($target, $privateAlias);
    config(['filesystems.disks.public.root' => $webAlias]);
    try {
        foreach ([$target.'/new-key.json', $privateAlias.'/new-key.json', $webAlias.'/new-key.json'] as $path) {
            // These aliases point to an empty synthetic directory, never to an actual signing key.
            expect(Integrity::externalPath($path))->toBeFalse();
            expect(Artisan::call('signatures:keygen', ['path' => $path, '--key-id' => 'synthetic-public-refusal']))->toBe(1)
                ->and(Artisan::output())->not->toContain('Private sealing key created.')
                ->and(scandir($target))->toBe(['.', '..']);
        }
    } finally {
        unlink($webAlias);
        unlink($privateAlias);
    }
});

it('refuses sealing readiness when a valid external key is inside the configured public disk target', function () {
    $integrity = app(Integrity::class);
    expect($integrity->ready())->toBeTrue();
    $before = file_get_contents($this->signatureKeyPath);
    $alias = $this->signatureKeyDirectory.'/public-root-alias';
    symlink($this->signatureKeyDirectory, $alias);
    try {
        // Model an externally mounted public disk without linking any synthetic key into the web root.
        foreach ([$this->signatureKeyDirectory, $alias] as $publicRoot) {
            config(['filesystems.disks.public.root' => $publicRoot]);
            expect($integrity->ready())->toBeFalse()
                ->and(Integrity::externalPath($this->signatureKeyPath))->toBeFalse()
                ->and(file_get_contents($this->signatureKeyPath))->toBe($before);
        }
    } finally {
        unlink($alias);
    }
});

it('independently verifies a complete manifest individual consent and document revisions and detects tampering', function () {
    $directory = $this->signatureKeyDirectory.'/export';
    mkdir($directory, 0700);
    $bytes = '%PDF-FICTIONAL-ORIGINAL-ONLY';
    $receipt = ['request_id' => 'fictional-request', 'document_sha256' => hash('sha256', $bytes), 'fields' => ['signature' => [[0.0, 1.0], [.3, .7]]], 'consent_text' => 'Fictional test consent'];
    $integrity = app(Integrity::class);
    $items = ['presented-0.pdf' => [$bytes, 'presented'], 'final-1.pdf' => [$bytes.' FINAL', 'final'],
        'acceptance-1-1.json' => [json_encode(['receipt' => $receipt, 'seal' => $integrity->seal($receipt)]), 'acceptance-1']];
    $files = [];
    foreach ($items as $name => [$content, $kind]) {
        file_put_contents($directory.'/'.$name, $content);
        $files[] = ['name' => $name, 'sha256' => hash('sha256', $content), 'size_bytes' => strlen($content), 'kind' => $kind, 'revision' => $kind === 'presented' ? 0 : 1];
    }
    $manifest = ['schema' => 'base-signatures-manifest-1', 'request_id' => 'fictional-request', 'files' => $files, 'final_sha256' => hash('sha256', $bytes.' FINAL'), 'evidence_through_sequence' => 3, 'assurance' => 'Fictional application seal'];
    file_put_contents($directory.'/manifest.json', json_encode($manifest));
    file_put_contents($directory.'/seal.json', json_encode($integrity->seal($manifest)));
    $command = [PHP_BINARY, base_path('packages/awove/signatures/tools/verify-export.php'), $directory, $this->signaturePublicFingerprint];
    $process = new Process($command);
    $process->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    file_put_contents($directory.'/final-1.pdf', 'MODIFIED');
    $process->run();
    expect($process->isSuccessful())->toBeFalse()->and($process->getErrorOutput())->toContain('missing or changed');
});

it('blocks missing PDF runtimes and exercises the real worker when explicitly available', function () {
    config(['signatures.pdf_command' => [], 'signatures.pdf_python' => '/missing/fictional-python']);
    expect(app(Pdf::class)->ready())->toBeFalse()
        ->and(fn () => app(Pdf::class)->inspect('%PDF-FICTIONAL'))->toThrow(ValidationException::class);
    $python = getenv('SIGNATURES_PDF_TEST_PYTHON');
    if (! $python || ! is_executable($python)) {
        return;
    }
    config(['signatures.pdf_python' => $python]);
    expect(app(Pdf::class)->preflight()['ready'])->toBeTrue();
    $bytes = file_get_contents(base_path('tests/Fixtures/signatures/demo.pdf'));
    expect(app(Pdf::class)->inspect($bytes)['page_count'])->toBe(2)
        ->and(str_starts_with(app(Pdf::class)->preview($bytes), "\x89PNG"))->toBeTrue();
});
