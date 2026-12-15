<?php

/** Local synthetic recovery fixture inspection only. Never accepts production database names. */
use Awove\Signatures\Models\Acceptance;
use Awove\Signatures\Models\Artifact;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\Integrity;
use Awove\Signatures\Services\RestoredAccess;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../vendor/autoload.php';
$stage = 'BOOT';
try {
    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $name = (string) config('database.connections.pgsql.database');
    $connection = DB::selectOne('SELECT current_database() AS database, current_user AS role');
    if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.host') !== '127.0.0.1'
        || (string) config('database.connections.pgsql.port') !== '55438' || $connection->database !== $name
        || ! preg_match('/^base_signatures_(acceptance|rehearsal_[a-f0-9]{12})$/D', $name)
        || $connection->role !== 'base_signatures_acceptance' || config('mail.default') !== 'array') {
        throw new RuntimeException('Recovery checks require the dedicated local synthetic Signatures database and isolated mail.');
    }
    $stage = 'KEYS';
    if (! app(Integrity::class)->ready()) {
        throw new RuntimeException('The separately restored signing key and independent public fingerprint do not match.');
    }
    $stage = 'DISK';
    $mode = $argv[1] ?? 'snapshot';
    $override = getenv('SIGNATURES_RECOVERY_DISK_ROOT');
    if ($override !== false) {
        if (! str_starts_with($name, 'base_signatures_rehearsal_') || ! str_starts_with($override, '/private/tmp/basecrm-signatures-restored-') || is_link($override)) {
            throw new RuntimeException('Disk overrides are restricted to this invocation’s isolated restore destination.');
        }
        config(['filesystems.disks.local.root' => $override]);
        Storage::forgetDisk('local');
    }
    if ($mode === 'disk-info') {
        if (config('filesystems.disks.local.driver') !== 'local' || Artifact::where('disk', '<>', 'local')->exists()) {
            throw new RuntimeException('This local rehearsal supports only the fixture’s local private disk.');
        }
        echo json_encode(['private_disk_root' => config('filesystems.disks.local.root')], JSON_THROW_ON_ERROR).PHP_EOL;
        exit(0);
    }
    if ($mode === 'revoke-restored') {
        if (! str_starts_with($name, 'base_signatures_rehearsal_')) {
            throw new RuntimeException('Never revoke or mutate the source acceptance fixture.');
        }
        $resetCounts = app(RestoredAccess::class)->invalidate();
        if (array_sum(app(RestoredAccess::class)->invalidate()) !== 0) {
            throw new RuntimeException('Restored credential invalidation was not idempotent.');
        }
        if (DB::table('signature_evidence_events')->where('event', 'auth_reset_after_restore')->count() < $resetCounts['affected_requests']) {
            throw new RuntimeException('Restored credential invalidation did not retain its audit event.');
        }
        foreach (['signature_invitations', 'signature_sessions', 'signature_challenges'] as $table) {
            if (DB::table($table)->whereNull('revoked_at')->exists()) {
                throw new RuntimeException('A restored guest credential was not revoked.');
            }
        }
    }
    $stage = 'DATABASE';
    $tables = DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND (tablename LIKE 'signature_%' OR tablename IN ('users','crm_contacts','crm_companies','crm_leads')) ORDER BY tablename");
    $digests = [];
    $counts = [];
    foreach ($tables as $table) {
        if (! preg_match('/^[a-z_]+$/D', $table->tablename)) {
            throw new RuntimeException('Unexpected fixture table identifier.');
        }
        $rows = DB::select('SELECT to_jsonb(t)::text AS row FROM "'.$table->tablename.'" t ORDER BY id');
        $digests[$table->tablename] = hash('sha256', implode("\n", array_column($rows, 'row')));
        $counts[$table->tablename] = count($rows);
    }
    $stage = 'ARTIFACTS';
    $inventory = [];
    $plaintextBytes = 0;
    foreach (Artifact::orderBy('id')->cursor() as $artifact) {
        $bytes = app(Artifacts::class)->read($artifact);
        $plaintextBytes += strlen($bytes);
        $inventory[] = ['id' => $artifact->id, 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes), 'kind' => $artifact->kind, 'revision' => $artifact->revision];
    }
    $stage = 'COMPLETED_FIXTURE';
    if (SignatureRequest::where('status', 'completed')->count() < 1 || count($inventory) < 4) {
        throw new RuntimeException('Capture a fully completed synthetic signing journey before cleanup.');
    }
    // Every individual stored proof must remain valid after restoration and JSON/ciphertext round trips.
    $stage = 'ACCEPTANCE_PROOFS';
    $proofs = 0;
    foreach (Acceptance::cursor() as $acceptance) {
        $proof = ['seal' => $acceptance->seal, ...($acceptance->receipt['verification_key'] ?? [])];
        if (! app(Integrity::class)->verify($acceptance->receipt, $proof)) {
            throw new RuntimeException('A restored individual acceptance proof failed independent key verification.');
        }
        $proofs++;
    }
    echo json_encode(['table_sha256' => hash('sha256', Integrity::canonical($digests)), 'table_counts' => $counts,
        'artifact_sha256' => hash('sha256', Integrity::canonical($inventory)), 'artifacts' => count($inventory), 'plaintext_bytes' => $plaintextBytes,
        'acceptance_proofs' => $proofs, 'completed_requests' => SignatureRequest::where('status', 'completed')->count(),
        'restored_credentials_revoked' => $mode === 'revoke-restored',
        ...($mode === 'revoke-restored' ? ['restored_access_service_counts' => $resetCounts, 'restored_access_service_idempotent' => true] : []),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
} catch (Throwable) {
    // Explicit nonzero exit: the host console exception renderer may otherwise suppress output.
    fwrite(STDERR, 'SYNTHETIC_RECOVERY_'.$stage.PHP_EOL);
    exit(2);
}
