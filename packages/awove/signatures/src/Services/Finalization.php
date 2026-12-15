<?php

namespace Awove\Signatures\Services;

use Awove\Core\Modules;
use Awove\Signatures\Events\RequestChanged;
use Awove\Signatures\Models\Acceptance;
use Awove\Signatures\Models\Artifact;
use Awove\Signatures\Models\EvidenceEvent;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Illuminate\Support\Facades\DB;

final class Finalization
{
    public function advance(string $id): void
    {
        if (! app(Modules::class)->enabled('signatures')) {
            return;
        }
        try {
            DB::transaction(function () use ($id) {
                $r = SignatureRequest::whereKey($id)->lockForUpdate()->firstOrFail();
                if (! in_array($r->status, ['in_progress', 'finalizing'])) {
                    return;
                }
                $people = Recipient::where('request_id', $id)->orderBy('signing_order')->lockForUpdate()->get();
                $acceptances = Acceptance::where('request_id', $id)->get()->keyBy('recipient_id');
                $n = $acceptances->count();
                if ($n < 1) {
                    return;
                }
                app(Workflow::class)->checkRenderer($r);
                $values = [];
                foreach ($people as $person) {
                    if ($a = $acceptances->get($person->id)) {
                        $proof = ['seal' => $a->seal, ...($a->receipt['verification_key'] ?? [])];
                        $pins = array_unique(array_filter([(string) config('signatures.seal_public_fingerprint'), ...config('signatures.seal_historical_fingerprints', [])]));
                        $verified = false;
                        foreach ($pins as $pin) {
                            if (app(Integrity::class)->verify($a->receipt, $proof, $pin)) {
                                $verified = true;
                                break;
                            }
                        }
                        $acceptedArtifact = Artifact::whereKey($a->artifact_id)->where('request_id', $id)->firstOrFail();
                        abort_unless($verified && ($a->receipt['request_id'] ?? null) === $id && ($a->receipt['recipient_id'] ?? null) === $person->id
                            && ($a->receipt['document_sha256'] ?? null) === $acceptedArtifact->sha256 && $a->document_sha256 === $acceptedArtifact->sha256
                            && Integrity::canonical($a->receipt['fields'] ?? []) === Integrity::canonical($a->fields), 409, 'Stored acceptance evidence could not be verified.');
                        app(Artifacts::class)->read($acceptedArtifact);
                        $values = array_replace($values, $a->fields);
                    }
                }
                $revision = Artifact::where('request_id', $id)->where('kind', 'presented')->where('revision', $n)->first();
                if (! $revision) {
                    $bytes = app(Pdf::class)->render(app(Artifacts::class)->read(Artifact::findOrFail($r->initial_artifact_id)), $r->frozen_config['fields'], $values);
                    $revision = app(Artifacts::class)->put($bytes, 'presented', $id, null, $n);
                }
                app(Artifacts::class)->read($revision);
                $r->update(['revision' => $n, 'current_artifact_id' => $revision->id, 'last_error_code' => null, 'last_error_at' => null]);
                if ($n < $people->count()) {
                    $next = $people->first(fn ($p) => $p->status !== 'signed');
                    if ($next && $next->status === 'waiting') {
                        $next->update(['status' => 'invited']);
                        app(Evidence::class)->append($r, 'revision_prepared', ['artifact_id' => $revision->id, 'revision' => $n, 'sha256' => $revision->sha256], $next->id);
                        app(Deliveries::class)->queue($r, $next, 'invitation', 'turn-'.$n);
                    }

                    return;
                }
                // Reuse stored stages on retries; never obtain data from mutable CRM/template records here.
                $final = Artifact::where('request_id', $id)->where('kind', 'final')->first()
                    ?? app(Artifacts::class)->put(app(Artifacts::class)->read($revision), 'final', $id, null, $n);
                foreach ($acceptances as $a) {
                    $receipt = ['receipt' => $a->receipt, 'seal' => ['seal' => $a->seal, ...$a->receipt['verification_key']]];
                    $person = $people->firstWhere('id', $a->recipient_id);
                    app(Artifacts::class)->put(json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'acceptance-'.$person->signing_order, $id, null, $n, 'application/json');
                }
                $events = EvidenceEvent::where('request_id', $id)->orderBy('sequence')->get()->map(fn ($e) => ['sequence' => $e->sequence, 'event' => $e->event, 'result' => $e->result, 'recipient_id' => $e->recipient_id, 'actor_id' => $e->actor_id,
                    'details' => $e->details, 'technical_context' => $e->technical_context, 'event_at' => $e->event_at->utc()->toIso8601String()])->all();
                $summary = ['schema' => 'base-signatures-evidence-1', 'request_id' => $id, 'title' => $r->title,
                    'assurance' => 'Application integrity seal; no signer certificate or independent trusted timestamp.',
                    'verification_policy' => $r->frozen_config['policy'], 'display_timezone' => $r->frozen_config['timezone'],
                    'asserted_explanation' => $r->frozen_config['explanation'] ?? null,
                    'recipients' => $people->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'email' => $p->email, 'phone' => $p->phone, 'role' => $p->role,
                        'asserted_capacity' => $p->asserted_capacity, 'signed_at' => $p->signed_at?->utc()->toIso8601String()])->all(), 'events' => $events];
                app(Artifacts::class)->put(json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), 'evidence', $id, null, $n, 'application/json');
                $html = '<!doctype html><meta charset="utf-8"><title>Signing evidence</title><h1>'.e($r->title).'</h1><p>'.e($summary['assurance']).'</p><pre>'.e(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)).'</pre>';
                app(Artifacts::class)->put($html, 'evidence-summary', $id, null, $n, 'text/html');
                $inventory = Artifact::where('request_id', $id)->whereNotIn('kind', ['manifest', 'seal', 'public-key'])->orderBy('kind')->orderBy('revision')->get();
                $files = $inventory->map(fn ($a) => ['name' => $this->filename($a), 'sha256' => $a->sha256, 'size_bytes' => $a->size_bytes, 'kind' => $a->kind, 'revision' => $a->revision])->all();
                $manifest = ['schema' => 'base-signatures-manifest-1', 'request_id' => $id, 'files' => $files, 'final_sha256' => $final->sha256,
                    'evidence_through_sequence' => $events ? end($events)['sequence'] : 0,
                    'assurance' => $summary['assurance']];
                $seal = app(Integrity::class)->seal($manifest);
                app(Artifacts::class)->put(json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'manifest', $id, null, $n, 'application/json');
                app(Artifacts::class)->put(json_encode($seal, JSON_THROW_ON_ERROR), 'seal', $id, null, $n, 'application/json');
                // Final readback is a condition of completion, not a deferred hope.
                foreach (Artifact::where('request_id', $id)->cursor() as $a) {
                    app(Artifacts::class)->read($a);
                }
                $r->update(['status' => 'completed', 'completed_at' => now(), 'retention_until' => now()->addYears((int) $r->frozen_config['retention_years']), 'version' => $r->version + 1]);
                app(Workflow::class)->revoke($id);
                app(Evidence::class)->append($r, 'completed', ['final_artifact_id' => $final->id, 'sha256' => $final->sha256, 'key_id' => $seal['key_id']]);
                foreach ($people as $person) {
                    app(Deliveries::class)->queue($r, $person, 'copy', 'completed');
                }
                event(new RequestChanged($id, 'completed'));
            });
        } catch (\Throwable) {
            DB::transaction(function () use ($id) {
                $r = SignatureRequest::whereKey($id)->lockForUpdate()->firstOrFail();
                if (in_array($r->status, ['in_progress', 'finalizing'])) {
                    $newIncident = $r->last_error_code !== 'FINALIZATION_RETRY_REQUIRED';
                    $r->update(['last_error_code' => 'FINALIZATION_RETRY_REQUIRED', 'last_error_at' => now()]);
                    if ($newIncident) {
                        app(Evidence::class)->append($r, 'finalization_failed', ['code' => 'FINALIZATION_RETRY_REQUIRED'], result: 'failed');
                    }
                    event(new RequestChanged($id, $r->status));
                }
            });
        }
    }

    public function filename(Artifact $a): string
    {
        return $a->kind.'-'.$a->revision.'.'.match ($a->mime_type) {
            'application/pdf' => 'pdf', 'application/json' => 'json', 'text/html' => 'html', default => 'bin'
        };
    }
}
