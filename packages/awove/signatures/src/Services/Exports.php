<?php

namespace Awove\Signatures\Services;

use Awove\Signatures\Access;
use Awove\Signatures\Models\Artifact;
use Awove\Signatures\Models\EvidenceEvent;
use Awove\Signatures\Models\SignatureRequest;
use ZipStream\ZipStream;

final class Exports
{
    /** One immutable completion inventory plus a separately sealed later-events supplement. */
    public function files($user, SignatureRequest $r, bool $retained = false): array
    {
        return iterator_to_array($this->entries($user, $r, $retained));
    }

    /** Decrypt one bounded artifact at a time; ordinary ZIP exports never hold the whole agreement history in RAM. */
    public function entries($user, SignatureRequest $r, bool $retained = false): \Generator
    {
        $retained ? Access::retainedExport($user, $r) : Access::authorize($user, 'evidence.export', $r);
        abort_unless($r->status === 'completed', 409, __('The evidence package is available after finalization.'));
        $manifestArtifact = Artifact::where('request_id', $r->id)->where('kind', 'manifest')->firstOrFail();
        $sealArtifact = Artifact::where('request_id', $r->id)->where('kind', 'seal')->firstOrFail();
        $manifestBytes = app(Artifacts::class)->read($manifestArtifact);
        $manifest = json_decode($manifestBytes, true, 64, JSON_THROW_ON_ERROR);
        yield 'manifest.json' => $manifestBytes;
        yield 'seal.json' => app(Artifacts::class)->read($sealArtifact);
        $map = Artifact::where('request_id', $r->id)->get()->keyBy(fn ($a) => app(Finalization::class)->filename($a));
        foreach ($manifest['files'] as $entry) {
            $artifact = $map->get($entry['name']);
            abort_unless($artifact && hash_equals($entry['sha256'], $artifact->sha256), 409);
            yield $entry['name'] => app(Artifacts::class)->read($artifact);
        }
        $later = EvidenceEvent::where('request_id', $r->id)->where('sequence', '>', $manifest['evidence_through_sequence'])->orderBy('sequence')->get()->map(fn ($e) => ['sequence' => $e->sequence,
            'event' => $e->event, 'result' => $e->result, 'recipient_id' => $e->recipient_id, 'actor_id' => $e->actor_id,
            'details' => $e->details, 'technical_context' => $e->technical_context, 'event_at' => $e->event_at->utc()->toIso8601String()])->all();
        if ($later && app(Integrity::class)->ready()) {
            $supplement = ['schema' => 'base-signatures-supplement-1', 'request_id' => $r->id, 'completion_manifest_sha256' => hash('sha256', $manifestBytes), 'events' => $later];
            yield 'supplement.json' => json_encode($supplement, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            yield 'supplement-seal.json' => json_encode(app(Integrity::class)->seal($supplement), JSON_THROW_ON_ERROR);
        } elseif ($later) {
            // Losing the current private signing key must not prevent recovery of already sealed files.
            // Do not export later events without the separately sealed coverage promised by this format.
            yield 'export-notice.txt' => "Original sealed completion package only. Later operational events were omitted because the current application sealing key is unavailable. Those records remain retained in the CRM. Restore authorized key access to export their sealed supplement.\n";
        }
        // The verifier runs independently from Laravel/the database; the fingerprint must be obtained separately.
        yield 'verify-export.php' => file_get_contents(__DIR__.'/../../tools/verify-export.php');
    }

    public function download($user, SignatureRequest $r)
    {
        // Check the full encrypted inventory before sending response headers, without accumulating bytes.
        foreach ($this->entries($user, $r) as $bytes) {
            unset($bytes);
        }

        return response()->streamDownload(function () use ($user, $r) {
            Access::authorize($user->fresh(), 'evidence.export', $r->fresh());
            // Stream directly: plaintext agreements must never be written to a temporary ZIP.
            $zip = new ZipStream(sendHttpHeaders: false);
            foreach ($this->entries($user, $r) as $name => $bytes) {
                Access::authorize($user->fresh(), 'evidence.export', $r->fresh());
                $zip->addFile(fileName: $name, data: $bytes);
            }
            $zip->finish();
        }, 'signing-evidence-'.$r->id.'.zip', ['Content-Type' => 'application/zip', 'Cache-Control' => 'no-store, private']);
    }
}
