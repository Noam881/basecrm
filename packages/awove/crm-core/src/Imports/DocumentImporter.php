<?php

namespace Awove\Core\Imports;

use Awove\Core\Models\Activity;
use Awove\Core\Models\Company;
use Awove\Core\Models\Contact;
use Awove\Core\Models\Document;
use Awove\Core\Models\Lead;
use Awove\Core\Modules;
use Awove\Core\Services\Documents;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Ordinary documents only. The first committed transaction is the durable filesystem ownership journal. */
class DocumentImporter
{
    private const MAPPING_FIELDS = ['boundary', 'provider', 'source_account', 'board_id', 'entity_type', 'entity_id', 'target_role', 'relation_key', 'target_type', 'target_id'];

    public function __construct(private Ledger $ledger, private Documents $documents, private DocumentSources $sources, private DocumentTransferStorage $storage) {}

    /** Future owning adapters must call this before fetching bytes, with no SQL transaction held. */
    public function authorizeSource($actor, string $boundary, string $batchId, int $identityMappingId, #[\SensitiveParameter] array $source): void
    {
        $this->outsideTransaction();
        $source = DocumentSource::from($source);
        DB::transaction(fn () => $this->context($actor, $boundary, $batchId, $identityMappingId, $source));
    }

    /** No target ID, path, checksum, fingerprint or successful outcome is accepted from a caller. */
    public function import($actor, string $boundary, string $batchId, int $identityMappingId, string $requestKey, #[\SensitiveParameter] array $source, UploadedFile $file): array
    {
        abort_if(in_array($source['kind'] ?? null, ['generated-reference', 'generated-history', 'generated-document', 'generated-board-discussion', 'generated-source-activity', 'external-document'], true), 422, 'Use the generated reference writer.');

        return $this->importFile($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source, $file);
    }

    /** Resolves a registered retained original, never a caller URL or invented Asset ID. */
    public function importExternal($actor, string $boundary, string $batchId, int $identityMappingId, string $requestKey, #[\SensitiveParameter] array $input): array
    {
        $this->outsideTransaction();
        abort_unless(($input['kind'] ?? null) === 'external-document', 422, 'An external document occurrence is required.');
        $source = DocumentSource::from($input);
        abort_unless($source->isExternal(), 422, 'An external document occurrence is required.');
        $requestKey = Metadata::uuid($requestKey);
        $context = DB::transaction(fn () => $this->externalContext($actor, $boundary, $batchId, $identityMappingId, $source, true, true));
        $external = ExternalDocumentSource::from($source->data)->withDigest($context['original']->digest());
        $source = DocumentSource::from($external->data);
        $replay = DB::transaction(function () use ($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source, $external): ?array {
            $context = $this->externalContext($actor, $boundary, $batchId, $identityMappingId, $source, true, true);
            $mapping = $external->assertCustody($context['batch'], 'core.document', true);
            if ($mapping === null) {
                return null;
            }
            abort_unless($mapping->state === 'verified' && $mapping->target_id !== null, 409, 'External document requires reconciliation before fetching.');
            $retained = $this->retained($actor, $mapping);
            $fingerprint = $this->sourceFingerprint($context, $source, $this->transferInfo($retained));
            $prior = Operation::where('batch_id', $batchId)->where('request_key', $requestKey)->first();
            if ($prior?->state === 'verified') {
                abort_unless($prior->mapping_id === $mapping->id && hash_equals($prior->source_fingerprint, $fingerprint), 409, 'External document replay changed.');
                $receipt = $this->ledger->finish($actor, $boundary, $prior->id, $requestKey, $this->verifiedResult($retained));
            } else {
                $receipt = $external->claim($actor, $boundary, $batchId, 'core.document', ['request_key' => $requestKey, 'revision' => 1,
                    'source_fingerprint' => $fingerprint, 'target_fingerprint' => $this->fingerprint($retained->document_id, $retained), 'previous_receipt_id' => null]);
            }
            $this->verifyCommitted($actor, $retained);
            $this->externalContext($actor, $boundary, $batchId, $identityMappingId, $source, true, false);
            $external->assertCustody($context['batch'], 'core.document', true);

            return $this->result($receipt, $retained, false);
        });
        if ($replay !== null) {
            return $replay;
        }
        app(ExternalDocumentProviders::class)->authorize($context['batch']->provider, $external);
        $download = app(ExternalDocumentProviders::class)->download($context['batch']->provider, $external, $context['original']);
        try {
            abort_unless(hash_equals($external->data['link_digest'], $download->digest()), 409, 'External document original changed.');
            $info = $this->documents->inspectFile($download->file());
            abort_unless($info['extension'] === 'pdf' && $info['mime'] === 'application/pdf', 422, 'Only verified external PDF documents are supported.');
            DB::transaction(fn () => $this->externalContext($actor, $boundary, $batchId, $identityMappingId, $source, true, true));

            $result = $this->importFile($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source->data, $download->file());
            DB::transaction(fn () => $this->externalContext($actor, $boundary, $batchId, $identityMappingId, $source, true, false));

            return $result;
        } finally {
            abort_unless($download->close(), 503, 'External document scratch cleanup requires review.');
        }
    }

    public function importReference($actor, string $boundary, string $batchId, int $identityMappingId, string $requestKey, #[\SensitiveParameter] array $source, #[\SensitiveParameter] array $payload): array
    {
        $this->outsideTransaction();
        $source = DocumentSource::from($source);
        abort_unless($source->data['kind'] === 'generated-reference', 422, 'A generated reference is required.');
        $payload = OriginalFields::validate($payload);
        abort_unless($source->data['reference_columns'] === array_column($payload['cells'], 'id'), 422, 'Original column selection changed.');
        $data = $source->data;
        $data['reference_digest'] = $this->digest('reference-content', [array_diff_key($data, ['reference_revision' => true, 'reference_digest' => true]), $payload]);
        $source = DocumentSource::from($data);
        $context = DB::transaction(function () use ($actor, $boundary, $batchId, $identityMappingId, $source, $payload): array {
            $context = $this->context($actor, $boundary, $batchId, $identityMappingId, $source);
            $this->sources->authorizeFields($context['actor'], $context['batch'], $context['identity_mapping'], $context['source_item'], $source, array_column($payload['cells'], 'id'));

            return $context;
        });
        $bytes = "Generated source reference — created by Base CRM, not an original uploaded file.\n\n".json_encode([
            'provider' => $context['batch']->provider, 'account_id' => $context['batch']->source_account,
            'board_id' => $context['source_item']->board_id, 'item_id' => $source->data['source_id'],
            ...array_intersect_key($source->data, array_flip(['parent_item_id', 'reference_revision', 'review_flags', 'author', 'source_created_at', 'source_updated_at'])), ...$payload,
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";

        return $this->importGenerated($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source,
            'Source reference'.($source->data['review_flags'] !== [] ? ' - review notes' : '').' - r'.$source->data['reference_revision'].'.txt', $bytes);
    }

    /** Genuine update/reply content on a policy-approved internal Company, without inventing a Lead or source column. */
    public function importGeneratedHistory($actor, string $boundary, string $batchId, int $identityMappingId, string $requestKey, #[\SensitiveParameter] array $source, #[\SensitiveParameter] array $payload): array
    {
        $this->outsideTransaction();
        $source = DocumentSource::from($source);
        abort_unless($source->data['kind'] === 'generated-history', 422, 'A generated history reference is required.');
        $payload = LegacyPayload::validate($source->data['entity_type'], $payload);
        foreach (['author', 'source_created_at', 'source_updated_at'] as $key) {
            abort_unless($payload[$key] === $source->data[$key], 422, 'Generated history attribution changed.');
        }
        $context = DB::transaction(fn () => $this->context($actor, $boundary, $batchId, $identityMappingId, $source));
        $bytes = "Generated source history reference — created by Base CRM, not an original uploaded file.\n\n".json_encode([
            'provider' => $context['batch']->provider, 'account_id' => $context['batch']->source_account, 'board_id' => $context['source_item']->board_id,
            'item_id' => $source->data['source_parent_id'], 'source_kind' => $source->data['entity_type'], 'source_id' => $source->data['source_id'],
            'update_id' => $source->data['update_id'], 'reply_id' => $source->data['reply_id'], 'source_revision' => 1, ...$payload,
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";

        return $this->importGenerated($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source,
            'Source '.$source->data['entity_type'].' history.txt', $bytes);
    }

    private function importGenerated($actor, string $boundary, string $batchId, int $identityMappingId, string $requestKey, DocumentSource $source, string $filename, #[\SensitiveParameter] string $bytes): array
    {
        $intake = EncryptedIntake::fromBytes($bytes, $filename);
        try {
            return $this->importFile($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source->data,
                $intake->file());
        } finally {
            abort_unless($intake->close(), 503, 'Encrypted import intake cleanup requires review.');
        }
    }

    /** One exact activity-event original under approved internal review custody, never a CRM action. */
    public function importSourceActivity($actor, string $boundary, string $batchId, int $identityMappingId, string $requestKey, #[\SensitiveParameter] array $source, #[\SensitiveParameter] array $payload): array
    {
        $this->outsideTransaction();
        $source = DocumentSource::from($source);
        abort_unless($source->isSourceActivity(), 422, 'A source activity original is required.');
        $originals = SourceActivityOriginals::from($payload);
        abort_unless($originals->metadata() === $source->data['metadata'], 422, 'Original source activity metadata changed.');
        $data = $source->data;
        $data['activity_digest'] = $this->digest('source-activity-content', [array_diff_key($data, ['activity_digest' => true]), $originals->original()]);
        $source = DocumentSource::from($data);
        $context = DB::transaction(function () use ($actor, $boundary, $batchId, $identityMappingId, $source, $originals): array {
            $context = $this->context($actor, $boundary, $batchId, $identityMappingId, $source);
            $this->sources->authorizeSourceActivity($context['actor'], $context['batch'], $context['identity_mapping'], $context['source_item'], $source, $originals);
            $this->context($actor, $boundary, $batchId, $identityMappingId, $source);

            return $context;
        });
        $bytes = SourceActivityOriginals::EXPORT_HEADER.json_encode($this->activityExport($context['batch'], $source, $originals),
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        abort_unless(strlen($bytes) <= 3145728, 422, 'Generated source activity is too large.');

        return $this->importGenerated($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source, 'Source activity - import review.txt', $bytes);
    }

    /** Genuine board threads remain restricted review Documents, never customer/Item activity. */
    public function importBoardDiscussion($actor, string $boundary, string $batchId, int $identityMappingId, string $requestKey, #[\SensitiveParameter] array $source, #[\SensitiveParameter] array $payload): array
    {
        $this->outsideTransaction();
        $source = DocumentSource::from($source);
        $payload = BoardDiscussionOriginals::validate($source, $payload);
        foreach (BoardDiscussionOriginals::attribution($payload['post']) as $key => $value) {
            abort_unless($source->data[$key] === $value, 422, 'Original board discussion attribution changed.');
        }
        $data = $source->data;
        $data['discussion_digest'] = $this->digest('board-discussion-content', [array_diff_key($data, ['discussion_digest' => true]), $payload]);
        $source = DocumentSource::from($data);
        $context = DB::transaction(function () use ($actor, $boundary, $batchId, $identityMappingId, $source, $payload): array {
            $context = $this->context($actor, $boundary, $batchId, $identityMappingId, $source);
            $this->sources->authorizeBoardDiscussion($context['actor'], $context['batch'], $context['identity_mapping'], $context['source_item'], $source, $payload);

            return $context;
        });
        $bytes = BoardDiscussionOriginals::HEADER.json_encode($this->discussionExport($context['batch'], $source, $payload),
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n";
        abort_unless(strlen($bytes) <= 3145728, 422, 'Generated board discussion is too large.');

        return $this->importGenerated($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source,
            'Board discussion - import review.txt', $bytes);
    }

    /** Actual workdoc/description originals, including restricted unclassified import-review snapshots. */
    public function importGeneratedDocument($actor, string $boundary, string $batchId, int $identityMappingId, string $requestKey, #[\SensitiveParameter] array $source, #[\SensitiveParameter] array $payload): array
    {
        $this->outsideTransaction();
        $source = DocumentSource::from($source);
        abort_unless($source->data['kind'] === 'generated-document', 422, 'A generated document source is required.');
        $payload = DocumentOriginals::validate($source, $payload);
        foreach (DocumentOriginals::attribution($payload) as $key => $value) {
            abort_unless($source->data[$key] === $value, 422, 'Original document attribution changed.');
        }
        $data = $source->data;
        $data['document_digest'] = $this->digest('document-content', [array_diff_key($data, ['document_digest' => true]), $payload]);
        $source = DocumentSource::from($data);
        $context = DB::transaction(function () use ($actor, $boundary, $batchId, $identityMappingId, $source, $payload): array {
            $context = $this->context($actor, $boundary, $batchId, $identityMappingId, $source);
            $this->sources->authorizeGeneratedDocument($context['actor'], $context['batch'], $context['identity_mapping'], $context['source_item'], $source, $payload);

            return $context;
        });
        $bytes = "Generated original source document export — created by Base CRM, not an uploaded asset.\n\n".json_encode([
            'provider' => $context['batch']->provider, 'account_id' => $context['batch']->source_account,
            'board_id' => $context['source_item']->board_id, 'source' => array_diff_key($source->data, array_flip(['source_item_mapping_id', 'parent_item_mapping_id', 'document_digest'])),
            'originals' => $payload,
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n";
        abort_unless(strlen($bytes) <= 3145728, 422, 'Generated document export is too large.');

        return $this->importGenerated($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source,
            $source->data['access_scope'] === 'import-review' ? 'Unclassified source document - review required.txt' : 'Original source document export.txt', $bytes);
    }

    private function importFile($actor, string $boundary, string $batchId, int $identityMappingId, string $requestKey, #[\SensitiveParameter] array $source, UploadedFile $file): array
    {
        $this->outsideTransaction();
        $source = DocumentSource::from($source);
        $requestKey = Metadata::uuid($requestKey);
        $this->authorizeSource($actor, $boundary, $batchId, $identityMappingId, $source->data);
        $info = $this->documents->inspectFile($file);
        if ($source->data['kind'] === 'board-discussion-attachment') {
            abort_unless(in_array($info['extension'], ['jpg', 'jpeg', 'png', 'gif', 'webp'], true), 422, 'Only verified board discussion images are supported.');
        }
        try {
            $reservation = DB::transaction(function () use ($actor, $boundary, $batchId, $identityMappingId, $requestKey, $source, $info): array {
                $context = $this->context($actor, $boundary, $batchId, $identityMappingId, $source);
                $user = $context['actor'];
                $sourceIdentity = $this->sourceIdentity($context, $source);
                $fingerprint = $this->sourceFingerprint($context, $source, $info);
                $prior = Operation::where('batch_id', $batchId)->where('request_key', $requestKey)->first();
                $mapping = Mapping::where(['boundary' => $boundary, 'provider' => $context['batch']->provider, 'source_account' => $context['batch']->source_account, ...$sourceIdentity])->first();
                $retained = $mapping?->target_id === null ? null : $this->retained($user, $mapping);
                if ($prior?->state === 'verified') {
                    abort_unless($retained && $prior->mapping_id === $mapping->id && hash_equals($prior->source_fingerprint, $fingerprint), 409, 'Document replay conflicts with retained evidence.');
                    $receipt = $this->ledger->finish($user, $boundary, $prior->id, $requestKey, $this->verifiedResult($retained));
                    $this->verifyCommitted($user, $retained);
                    $this->context($user, $boundary, $batchId, $identityMappingId, $source);

                    return $this->result($receipt, $retained, false);
                }
                $claim = ['request_key' => $requestKey, 'revision' => 1,
                    'source_fingerprint' => $fingerprint, 'target_fingerprint' => $retained ? $this->fingerprint($retained->document_id, $retained) : null,
                    'previous_receipt_id' => null];
                $receipt = $source->isSourceActivity()
                    ? app(SourceActivityLedger::class)->claim($user, $boundary, $batchId, $this->activityIdentity($context['batch'], $source), 'core.document', $claim)
                    : ($source->isExternal() ? ExternalDocumentSource::from($source->data)->claim($user, $boundary, $batchId, 'core.document', $claim)
                        : $this->ledger->claim($user, $boundary, $batchId, $sourceIdentity, $claim));
                if ($receipt['state'] !== 'claimed' || $prior !== null) {
                    $transfer = $retained ?? (isset($receipt['id']) ? DocumentTransfer::where('operation_id', $receipt['id'])->first() : null);
                    if ($receipt['state'] === 'verified' && $transfer !== null) {
                        $this->verifyCommitted($user, $transfer);
                    }
                    $this->context($user, $boundary, $batchId, $identityMappingId, $source);

                    return $this->result($receipt, $transfer, false);
                }
                $id = (string) Str::uuid();
                $identity = $context['identity'];
                $transfer = DocumentTransfer::create(['id' => $id, 'operation_id' => $receipt['id'], 'boundary' => $boundary,
                    'storage_boundary' => $this->storage->boundary(), 'identity_mapping_id' => $identityMappingId,
                    'source_item_mapping_id' => $source->contextMappingId(), 'history_mapping_id' => ($source->data['history_mapping_id'] ?? null),
                    'contact_id' => $identity instanceof Contact ? $identity->id : null, 'company_id' => $identity instanceof Company ? $identity->id : null,
                    'private_path' => $this->storage->path($id, $info['extension']), 'original_name' => $info['name'], 'mime_type' => $info['mime'],
                    'size_bytes' => $info['size'], 'sha256' => $info['sha256'], 'source_metadata' => $source->data, 'state' => 'reserved']);
                $this->context($user, $boundary, $batchId, $identityMappingId, $source);

                return $this->result($receipt, $transfer, true);
            });
            if (! $reservation['new_transfer']) {
                return $reservation;
            }

            // No automatic transaction retries: filesystem writes cannot be replayed as SQL closures.
            return DB::transaction(function () use ($actor, $reservation, $file): array {
                $transfer = $this->locked($actor, $reservation['transfer_id'], true);
                $document = $this->documents->uploadReserved($actor, $transfer, $file);
                $transfer->update(['state' => 'committed', 'document_id' => $document->id]);
                $transfer->refresh();
                $operation = Operation::findOrFail($transfer->operation_id);
                $receipt = $this->ledger->finish($actor, $transfer->boundary, $operation->id, $operation->request_key, $this->verifiedResult($transfer));
                abort_unless($receipt['state'] === 'verified', 409, 'Document import requires reconciliation.');
                $document->refresh();
                $this->verifyReceipt($transfer, $document);
                $this->documents->verifyStored($document);
                $this->locked($actor, $transfer->id, false);
                if ($transfer->sourceContext()->isSourceActivity()) {
                    $this->authorizeRead($actor, $document);
                }
                abort_unless($operation->reservation_expires_at->greaterThan(now()), 409, 'Document import reservation expired.');

                return $this->result($receipt, $transfer, false);
            });
        } catch (AuthorizationException|HttpExceptionInterface $error) {
            throw $error;
        } catch (\Throwable) {
            // The durable journal owns this path even when COMMIT status is unknown. Never delete here.
            throw new \RuntimeException('The document import could not be completed safely. Inspect its retained transfer before retrying.');
        }
    }

    /** @internal Documents' reserved hook reloads its journal and current authority, never cached row attributes. */
    public function writable($actor, DocumentTransfer $transfer): DocumentTransfer
    {
        abort_unless(DB::transactionLevel() > 0, 409, 'A document import transaction is required.');

        return $this->locked($actor, $transfer->id, true);
    }

    /** Inspection is the default; explicit cleanup only retires this actor's own unreferenced attempt. */
    public function reconcile($actor, string $boundary, string $transferId, bool $cleanup = false): array
    {
        $this->outsideTransaction();

        return DB::transaction(function () use ($actor, $boundary, $transferId, $cleanup): array {
            $transfer = $this->locked($actor, Metadata::uuid($transferId), false);
            abort_unless(hash_equals($transfer->boundary, Metadata::digest($boundary)), 409, 'Import runtime boundary changed.');
            $operation = Operation::lockForUpdate()->findOrFail($transfer->operation_id);
            if ($transfer->state === 'committed') {
                $this->verifyCommitted($actor, $transfer);

                return ['transfer_id' => $transfer->id, 'state' => 'committed', 'operation_state' => $operation->state, 'document_id' => $transfer->document_id, 'can_cleanup' => false];
            }
            $referenced = Document::where('private_path', $transfer->private_path)->exists();
            abort_unless(! $referenced && $operation->state !== 'verified', 409, 'Document transfer requires reconciliation.');
            $bytes = $this->storage->inspect($transfer);
            $owner = $operation->actor_id === $this->actor($actor)->id;
            if (! $cleanup || $transfer->state === 'cleaned') {
                return ['transfer_id' => $transfer->id, 'state' => $transfer->state, 'operation_state' => $operation->state,
                    'reservation_expired' => $operation->reservation_expires_at->lessThanOrEqualTo(now()), ...$bytes,
                    'can_cleanup' => $owner && $transfer->state === 'reserved'];
            }
            abort_unless($owner && $transfer->state === 'reserved', 403);
            if ($operation->state === 'claimed') {
                $receipt = $this->ledger->finish($actor, $boundary, $operation->id, $operation->request_key, ['state' => 'failed', 'error_code' => 'operation_failed']);
                abort_unless($receipt['state'] !== 'verified', 409, 'A committed document cannot be cleaned.');
            }
            $this->locked($actor, $transfer->id, false);
            $this->storage->cleanup($transfer);
            $transfer->update(['state' => 'cleaned', 'reconciled_by' => $this->actor($actor)->id, 'reconciled_at' => now()]);
            $this->locked($actor, $transfer->id, false);

            return ['transfer_id' => $transfer->id, 'state' => 'cleaned', 'operation_state' => $operation->fresh()->state, 'can_cleanup' => false];
        });
    }

    /** Existing profile Gate remains authoritative; hidden journal metadata is never returned wholesale. */
    public function canRead($actor, Document $document): bool
    {
        try {
            $this->authorizeRead($actor, $document);

            return true;
        } catch (AuthorizationException $error) {
            return false;
        } catch (HttpExceptionInterface $error) {
            if (in_array($error->getStatusCode(), [403, 404], true)) {
                return false;
            } throw $error;
        }
    }

    public function authorizeRead($actor, Document $document): void
    {
        $transfer = $document->importTransfer()->first();
        if (! $transfer) {
            abort_if(str_starts_with($document->private_path, 'documents/imports/'), 409, 'Document source evidence requires reconciliation.');

            return;
        }
        if ($transfer->sourceContext()->isExternal()) {
            $this->verifyReceipt($transfer, $document);
            $source = $transfer->sourceContext();
            $operation = Operation::findOrFail($transfer->operation_id);
            $context = $this->externalContext($actor, $transfer->boundary, $operation->batch_id, $transfer->identity_mapping_id, $source, false, false);
            $canonical = ExternalDocumentSource::from($source->data)->assertCustody($context['batch'], 'core.document');
            abort_unless($canonical && $canonical->state === 'verified' && $canonical->id === $operation->mapping_id
                && $canonical->target_id === (string) $document->id
                && ($context['identity'] instanceof Contact ? $document->contact_id === $context['identity']->id && $document->company_id === null
                    : $document->company_id === $context['identity']->id && $document->contact_id === null)
                && hash_equals($operation->source_fingerprint, $this->sourceFingerprint($context, $source, $this->transferInfo($transfer))),
                409, 'External document retained context changed.');
            $this->verifyReceipt($transfer->fresh(), $document->fresh());

            return;
        }
        if ($transfer->sourceContext()->isSourceActivity()) {
            $this->activityActor($actor);
        }
        $this->verifyReceipt($transfer, $document);
        if ($transfer->sourceContext()->isSourceActivity()) {
            $this->authorizeActivityRead($actor, $document, $transfer);

            return;
        }
        if ($transfer->sourceContext()->isBoardDiscussion()) {
            $this->authorizeBoardRead($actor, $document, $transfer);

            return;
        }
        if (! in_array($transfer->sourceContext()->data['kind'], ['generated-reference', 'generated-history', 'generated-document'], true)) {
            return;
        }
        $identity = $document->contact_id !== null ? Contact::findOrFail($document->contact_id) : Company::findOrFail($document->company_id);
        Gate::forUser($this->actor($actor, false))->authorize('view', $identity);
        $mapping = Mapping::findOrFail($transfer->source_item_mapping_id);
        $operation = Operation::findOrFail($transfer->operation_id);
        $this->mapping($mapping, Batch::findOrFail($operation->batch_id));
        $source = $transfer->sourceContext()->data;
        if ($source['kind'] === 'generated-document') {
            $identityMapping = Mapping::findOrFail($transfer->identity_mapping_id);
            $batch = Batch::findOrFail($operation->batch_id);
            $this->mapping($identityMapping, $batch);
            abort_unless($identityMapping->target_type === ($identity instanceof Contact ? 'core.contact' : 'core.company')
                && $identityMapping->target_id === (string) $identity->id, 409, 'Document identity mapping changed.');
            abort_unless(hash_equals($operation->source_fingerprint, $this->sourceFingerprint([
                'identity_mapping' => $identityMapping, 'source_item' => $mapping, 'history_fingerprint' => null,
            ], $transfer->sourceContext(), $this->transferInfo($transfer))), 409, 'Original document source mapping changed.');
            $this->documentContext($this->actor($actor, $source['access_scope'] === 'import-review'), $batch, $identityMapping, $mapping,
                $source['parent_item_mapping_id'] === null ? null : Mapping::findOrFail($source['parent_item_mapping_id']), $transfer->sourceContext());
        }
        $documentMapping = Mapping::findOrFail($operation->mapping_id);
        abort_unless($mapping->entity_type === 'item' && $mapping->entity_id === $source['source_parent_id']
            && $documentMapping->board_id === $mapping->board_id && $documentMapping->entity_type === $source['entity_type']
            && $documentMapping->entity_id === $source['source_id'], 409, 'Document source context changed.');
        if ($mapping->target_type === 'core.lead') {
            $lead = Lead::findOrFail($this->targetId($mapping));
            Gate::forUser($this->actor($actor, false))->authorize('view', $lead);
            abort_unless($document->contact_id !== null ? $lead->contact_id === $document->contact_id : $lead->company_id === $document->company_id, 409, 'Document identity association changed.');
        } else {
            abort_unless($mapping->target_type === 'core.company' && (string) $document->company_id === $mapping->target_id
                || $mapping->target_type === 'core.contact' && (string) $document->contact_id === $mapping->target_id, 409, 'Document source context changed.');
        }
        if ($source['kind'] === 'generated-document' && $source['access_scope'] === 'import-review') {
            $this->actor($actor);
        }
    }

    public function sourceMetadata($actor, Document $document): ?array
    {
        $this->authorizeRead($actor, $document);
        $transfer = $document->relationLoaded('importTransfer') ? $document->getRelation('importTransfer') : $document->importTransfer()->first();
        if (! $transfer) {
            return null;
        }
        $user = $this->actor($actor, false);
        $identity = $document->contact_id !== null ? Contact::findOrFail($document->contact_id) : Company::findOrFail($document->company_id);
        Gate::forUser($user)->authorize('view', $identity);
        $this->verifyReceipt($transfer, $document);
        $source = $transfer->sourceContext()->data;
        if ($transfer->sourceContext()->isExternal()) {
            $this->authorizeRead($actor, $document->fresh());

            return ['kind' => 'external-document', 'author' => ['name' => null], 'source_created_at' => null, 'source_updated_at' => null, 'context' => null, 'remote_provider' => $source['remote_provider']];
        }
        if ($transfer->sourceContext()->isSourceActivity()) {
            $this->authorizeRead($actor, $document->fresh());

            return ['author' => ['name' => null, 'source_id' => $source['metadata']['user_id']], 'source_created_at' => null, 'source_updated_at' => null,
                'kind' => $source['kind'], 'context' => null, 'board_id' => $source['source_parent_id'], 'source_id' => $source['source_id'],
                'event_code' => $source['metadata']['event'], 'entity_code' => $source['metadata']['entity'], 'source_timestamp_ticks' => $source['metadata']['created_at'],
                'access_scope' => 'import-review', 'review_flags' => $source['review_flags'],
                'provider_match_count' => count($source['evidence']['provider_matches']),
                'unresolved_reference_count' => count(array_filter([...$source['evidence']['provider_matches'], ...$source['evidence']['interpreted_references']], fn ($entry) => $entry['mapping_id'] === null))];
        }
        if ($transfer->sourceContext()->isBoardDiscussion()) {
            $this->authorizeRead($actor, $document->fresh());

            return ['author' => ['name' => $source['author']['name']], 'source_created_at' => $source['source_created_at'],
                'source_updated_at' => $source['source_updated_at'], 'kind' => $source['kind'], 'context' => null,
                'board_id' => $source['source_parent_id'], 'post_id' => $source['post_id'], 'reply_id' => $source['reply_id'],
                'access_scope' => 'import-review', 'review_flags' => $source['review_flags']];
        }
        $context = null;
        if ($source['history_mapping_id'] !== null) {
            $mapping = Mapping::find($source['history_mapping_id']);
            $validMapping = $mapping && $mapping->state === 'verified' && $mapping->target_type === 'core.activity'
                && $mapping->target_role === 'legacy-history' && $mapping->boundary === $transfer->boundary
                && $mapping->entity_type === $source['kind'] && $mapping->entity_id === ($source['kind'] === 'reply' ? $source['reply_id'] : $source['update_id'])
                && is_string($mapping->target_id) && ctype_digit($mapping->target_id);
            $activity = $validMapping ? Activity::find($mapping->target_id) : null;
            $lead = $activity ? Lead::find($activity->lead_id) : null;
            if ($lead && Gate::forUser($user)->allows('view', $lead)
                && $activity->event === Activity::LEGACY_EVENT && ($activity->details['source_mapping_id'] ?? null) === $mapping->id
                && ($activity->details['parent_mapping_id'] ?? null) === $transfer->source_item_mapping_id
                && ($identity instanceof Contact ? $lead->contact_id === $identity->id : $lead->company_id === $identity->id)) {
                try {
                    app(LegacyHistory::class)->entry($user, $lead, $activity->id);
                    $context = ['kind' => $source['kind'], 'lead_id' => $lead->id, 'activity_id' => $activity->id, 'url' => '/leads/'.$lead->id];
                } catch (HttpExceptionInterface $error) {
                    // An inaccessible or inconsistent history context does not grant a link through a client document.
                    if (! in_array($error->getStatusCode(), [403, 404, 503], true)) {
                        throw $error;
                    }
                }
            }
        }
        Gate::forUser($this->actor($actor, false))->authorize('view', $identity->fresh());
        if ($source['kind'] === 'generated-document') {
            $this->authorizeRead($actor, $document->fresh());
        }

        return ['author' => ['name' => $source['author']['name']], 'source_created_at' => $source['source_created_at'], 'source_updated_at' => $source['source_updated_at'],
            'kind' => $source['kind'], 'context' => $context, ...($source['kind'] === 'generated-reference' ? ['item_id' => $source['source_id'], 'parent_item_id' => $source['parent_item_id'], 'reference_revision' => $source['reference_revision'], 'review_flags' => $source['review_flags']]
                : ($source['kind'] === 'generated-history' ? ['item_id' => $source['source_parent_id'], 'update_id' => $source['update_id'], 'reply_id' => $source['reply_id']]
                    : ($source['kind'] === 'generated-document' ? ['item_id' => $source['source_parent_id'], 'parent_item_id' => $source['parent_item_id'], 'source_id' => $source['source_id'], 'source_kind' => $source['entity_type'], 'access_scope' => $source['access_scope'], 'review_flags' => $source['review_flags']] : [])))];
    }

    private function locked($actor, string $id, bool $write): DocumentTransfer
    {
        $snapshot = DocumentTransfer::findOrFail(Metadata::uuid($id));
        $initial = Operation::findOrFail($snapshot->operation_id);
        $source = $snapshot->sourceContext();
        $context = $this->context($actor, $snapshot->boundary, $initial->batch_id, $snapshot->identity_mapping_id, $source);
        $mapping = Mapping::lockForUpdate()->findOrFail($initial->mapping_id);
        $operation = Operation::lockForUpdate()->findOrFail($initial->id);
        $transfer = DocumentTransfer::lockForUpdate()->findOrFail($snapshot->id);
        abort_unless($transfer->getAttributes() === $snapshot->getAttributes() && $transfer->operation_id === $operation->id
            && $transfer->source_item_mapping_id === $source->contextMappingId() && $transfer->history_mapping_id === ($source->data['history_mapping_id'] ?? null)
            && $operation->actor_id === $context['actor']->id && $mapping->only(array_keys($this->sourceIdentity($context, $source))) === $this->sourceIdentity($context, $source)
            && $mapping->boundary === $transfer->boundary && $mapping->provider === $context['batch']->provider && $mapping->source_account === $context['batch']->source_account,
            409, 'Document transfer context changed.');
        $info = $this->transferInfo($transfer);
        abort_unless(hash_equals($operation->source_fingerprint, $this->sourceFingerprint($context, $source, $info))
            && ($context['identity'] instanceof Contact ? $transfer->contact_id === $context['identity']->id && $transfer->company_id === null
                : $transfer->company_id === $context['identity']->id && $transfer->contact_id === null)
            && hash_equals($transfer->storage_boundary, $this->storage->boundary()), 409, 'Document transfer context changed.');
        if ($write) {
            abort_unless($transfer->state === 'reserved' && $operation->state === 'claimed' && $operation->reservation_expires_at->greaterThan(now())
                && ! Document::where('private_path', $transfer->private_path)->exists(), 409, 'Document transfer requires reconciliation.');
        }

        return $transfer;
    }

    /** Metadata and all current Gates precede reading the one protected original link cell. */
    private function externalContext($actor, string $boundary, string $batchId, int $identityMappingId, DocumentSource $source, bool $write, bool $resolve): array
    {
        $user = $this->actor($actor, $write);
        $this->boundary($boundary);
        $data = $source->data;
        $external = ExternalDocumentSource::from($data);
        $batch = Batch::query()->when($write, fn ($q) => $q->lockForUpdate())->findOrFail(Metadata::uuid($batchId));
        abort_unless($batch->boundary === $boundary && (! $write || $batch->state === 'open'), 409, 'External document batch changed.');
        $external->assertCustody($batch, 'core.document', $write);
        $ids = array_values(array_unique([$identityMappingId, $data['item_mapping_id'], $data['original_mapping_id']]));
        sort($ids);
        $maps = Mapping::whereIn('id', $ids)->orderBy('id')->when($write, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        abort_unless(count($ids) === $maps->count(), 409, 'External document parents are unavailable.');
        foreach ($maps as $map) {
            $this->mapping($map, $batch);
        }
        $identityMapping = $maps[$identityMappingId];
        $item = $maps[$data['item_mapping_id']];
        $originalMap = $maps[$data['original_mapping_id']];
        $identity = match ($identityMapping->target_type) {
            'core.contact' => Contact::findOrFail($this->targetId($identityMapping)),
            'core.company' => Company::findOrFail($this->targetId($identityMapping)),
            default => abort(409, 'External document identity changed.'),
        };
        $guard = function () use ($user, $batch, $maps, $identity, $item, $data, $write): void {
            $freshUser = $this->actor($user, $write);
            $freshIdentity = $identity->fresh();
            abort_unless($freshIdentity !== null, 409, 'External document identity changed.');
            Gate::forUser($freshUser)->authorize($write ? 'update' : 'view', $freshIdentity);
            $related = [];
            $includeContact = static function (Contact $contact) use (&$related): void {
                $related['contact:'.$contact->id] = $contact;
                $companyId = $contact->getAttribute('company_id');
                if ($companyId !== null) {
                    $related['company:'.$companyId] = Company::findOrFail($companyId);
                }
            };
            if ($freshIdentity instanceof Contact) {
                $includeContact($freshIdentity);
            }
            abort_unless($item->entity_type === 'item' && $item->entity_id === $data['item_id'] && $item->board_id === $data['board_id'], 409, 'External document Source parent changed.');
            if ($item->target_type === 'core.lead') {
                $lead = Lead::findOrFail($this->targetId($item));
                Gate::forUser($freshUser)->authorize($write ? 'update' : 'view', $lead);
                abort_unless($freshIdentity instanceof Contact ? $lead->contact_id === $freshIdentity->id : $lead->company_id === $freshIdentity->id, 409, 'External document profile association changed.');
                if ($lead->contact_id !== null) {
                    $includeContact(Contact::findOrFail($lead->contact_id));
                }
                if ($lead->company_id !== null) {
                    $related['company:'.$lead->company_id] = Company::findOrFail($lead->company_id);
                }
            } else {
                abort_unless($item->target_type === ($freshIdentity instanceof Contact ? 'core.contact' : 'core.company') && $item->target_id === (string) $freshIdentity->id, 409, 'External document profile changed.');
            }
            foreach ($related as $associated) {
                Gate::forUser($freshUser)->authorize('view', $associated);
            }
            foreach ($maps as $map) {
                $fresh = $map->fresh();
                abort_unless($fresh && $fresh->only([...self::MAPPING_FIELDS, 'state']) === $map->only([...self::MAPPING_FIELDS, 'state']), 409, 'External document mappings changed.');
                $this->mapping($fresh, $batch);
            }
            abort_unless(! $write || $batch->fresh()?->state === 'open', 409, 'External document batch changed.');
        };
        $guard();
        if ($write) {
            $this->sources->authorize($user, $batch, $identityMapping, $item, $source);
            $guard();
        }
        $canonical = $external->assertCustody($batch, 'core.document', $write);
        if ($resolve && ($canonical === null || $canonical->target_id === null)) {
            app(ExternalDocumentProviders::class)->authorize($batch->provider, $external);
        }
        abort_unless($originalMap->target_type === 'core.document' && $originalMap->board_id === $item->board_id, 409, 'External original mapping changed.');
        $originalTransfer = DocumentTransfer::whereIn('operation_id', Operation::where('mapping_id', $originalMap->id)->select('id'))->where('state', 'committed')->sole();
        $origin = $originalTransfer->sourceContext()->data;
        abort_unless($origin['kind'] === 'generated-reference', 409, 'An exact retained original-field reference is required.');
        $originalDocument = Document::findOrFail($originalTransfer->document_id);
        $this->authorizeRead($user, $originalDocument);
        $originalTransfer->refresh();
        $originalDocument->refresh();
        $this->verifyReceipt($originalTransfer, $originalDocument);
        $origin = $originalTransfer->sourceContext()->data;
        abort_unless($origin['kind'] === 'generated-reference' && $originalTransfer->source_item_mapping_id === $item->id
            && $origin['source_id'] === $data['item_id'] && $origin['reference_revision'] === $data['original_revision']
            && in_array($data['column_id'], $origin['reference_columns'], true), 409, 'External original field association changed.');
        $bytes = $this->storage->inspect($originalTransfer);
        abort_unless($bytes['exists'] && $bytes['bytes_match'], 409, 'External original bytes changed.');
        $original = null;
        if ($resolve) {
            // Transport registration is required before newly resolving a capability for a fetch.
            // Replays with a retained canonical target resolve only for exact original integrity.
            $raw = $this->storage->readVerified($originalTransfer, 3145728);
            $header = "Generated source reference — created by Base CRM, not an original uploaded file.\n\n";
            abort_unless(str_starts_with($raw, $header), 409, 'External original format changed.');
            $payload = json_decode(substr($raw, strlen($header)), true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            unset($raw);
            abort_unless(is_array($payload) && ($payload['provider'] ?? null) === $batch->provider && ($payload['account_id'] ?? null) === $batch->source_account
                && ($payload['board_id'] ?? null) === $data['board_id'] && ($payload['item_id'] ?? null) === $data['item_id'], 409, 'External original Source identity changed.');
            $cells = $payload['cells'] ?? null;
            abort_unless(is_array($cells) && array_is_list($cells) && count($cells) <= 250, 409, 'External original fields changed.');
            $selected = array_values(array_filter($cells, fn ($cell) => is_array($cell) && ($cell['id'] ?? null) === $data['column_id']));
            abort_unless(count($selected) === 1 && $selected[0]['type'] === 'link' && $selected[0]['representation'] === 'json-string' && $selected[0]['available'] && is_string($selected[0]['value']), 422, 'An exact retained typed link is required.');
            $original = ExternalDocumentOriginal::fromJson($selected[0]['value']);
            unset($payload, $cells, $selected);
            abort_unless($data['link_digest'] === null || hash_equals($data['link_digest'], $original->digest()), 409, 'External original changed.');
        }
        $guard();
        $external->assertCustody($batch, 'core.document', $write);
        $latestOriginal = $originalTransfer->fresh();
        $latestDocument = $originalDocument->fresh();
        abort_unless($latestOriginal && $latestDocument && $latestOriginal->getAttributes() === $originalTransfer->getAttributes()
            && $latestDocument->getAttributes() === $originalDocument->getAttributes(), 409, 'External original evidence changed.');
        $this->verifyReceipt($latestOriginal, $latestDocument);
        $latestBytes = $this->storage->inspect($latestOriginal);
        abort_unless($latestBytes['exists'] && $latestBytes['bytes_match'], 409, 'External original bytes changed.');
        $historyFingerprint = $this->digest('external-original', [$originalMap->only(self::MAPPING_FIELDS), Operation::findOrFail($originalTransfer->operation_id)->result_fingerprint]);

        return ['actor' => $user, 'batch' => $batch, 'identity_mapping' => $identityMapping, 'source_item' => $item,
            'identity' => $identity, 'history_fingerprint' => $historyFingerprint, 'original' => $original];
    }

    private function context($actor, string $boundary, string $batchId, int $identityMappingId, DocumentSource $source): array
    {
        if ($source->isExternal()) {
            return $this->externalContext($actor, $boundary, $batchId, $identityMappingId, $source, true, true);
        }
        $user = $this->actor($actor);
        $this->boundary($boundary);
        $batch = Batch::lockForUpdate()->findOrFail(Metadata::uuid($batchId));
        abort_unless($batch->boundary === $boundary && $batch->state === 'open', 409, 'Import batch is unavailable.');
        if ($source->isSourceActivity()) {
            $user = $this->activityActor($user);
            app(SourceActivityLedger::class)->assertCustody($batch, $this->activityIdentity($batch, $source), 'core.document', true);
        }
        $ids = array_values(array_unique(array_filter([$identityMappingId, $source->contextMappingId(), ($source->data['history_mapping_id'] ?? null), $source->data['reply_to_document_mapping_id'] ?? null, $source->data['parent_item_mapping_id'] ?? null, $source->data['thread_mapping_id'] ?? null,
            ...($source->isSourceActivity() ? SourceActivityEvidence::mappingIds($source->data['evidence']) : [])])));
        sort($ids);
        $maps = Mapping::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($identityMappingId > 0 && $maps->count() === count($ids), 409, 'Verified document source mappings are required.');
        foreach ($maps as $map) {
            $this->mapping($map, $batch);
        }
        $identityMapping = $maps[$identityMappingId];
        $identity = match ($identityMapping->target_type) {
            'core.contact' => Contact::lockForUpdate()->findOrFail($this->targetId($identityMapping)),
            'core.company' => Company::lockForUpdate()->findOrFail($this->targetId($identityMapping)),
            default => abort(409, 'A verified source identity mapping is required.'),
        };
        Gate::forUser($user)->authorize('update', $identity);
        $item = $maps[$source->contextMappingId()];
        abort_unless($item->entity_type === ($source->usesBoardContext() ? 'board' : 'item') && $item->entity_id === $source->data['source_parent_id'], 409, 'Document source parent changed.');
        $lead = null;
        if ($item->target_type === 'core.lead') {
            $lead = Lead::lockForUpdate()->findOrFail($this->targetId($item));
            Gate::forUser($user)->authorize('update', $lead);
            abort_unless($identity instanceof Contact ? $lead->contact_id === $identity->id : $lead->company_id === $identity->id, 409, 'Document identity association changed.');
        } else {
            abort_unless($item->target_type === $identityMapping->target_type && $item->target_id === $identityMapping->target_id, 409, 'Document identity association changed.');
        }
        $historyFingerprint = null;
        if (($source->data['history_mapping_id'] ?? null) !== null) {
            $history = $maps[$source->data['history_mapping_id']];
            abort_unless($lead && $history->board_id === $item->board_id && $history->target_role === 'legacy-history' && $history->target_type === 'core.activity'
                && $history->entity_type === $source->data['kind'] && $history->entity_id === ($source->data['kind'] === 'reply' ? $source->data['reply_id'] : $source->data['update_id']), 409, 'Document history association changed.');
            $activity = Activity::where('lead_id', $lead->id)->where('event', Activity::LEGACY_EVENT)->lockForUpdate()->findOrFail($this->targetId($history));
            abort_unless(($activity->details['parent_mapping_id'] ?? null) === $item->id && ($activity->details['source_mapping_id'] ?? null) === $history->id
                && ($activity->details['kind'] ?? null) === $source->data['kind'], 409, 'Document history association changed.');
            app(LegacyHistory::class)->entry($user, $lead, $activity->id);
            if ($source->data['kind'] === 'reply') {
                $update = Activity::where('lead_id', $lead->id)->where('event', Activity::LEGACY_EVENT)->findOrFail($activity->details['reply_to_activity_id'] ?? 0);
                $updateMapping = Mapping::findOrFail($update->details['source_mapping_id'] ?? 0);
                $this->mapping($updateMapping, $batch);
                abort_unless($updateMapping->entity_type === 'update' && $updateMapping->entity_id === $source->data['update_id']
                    && ($update->details['parent_mapping_id'] ?? null) === $item->id, 409, 'Document reply parent changed.');
                app(LegacyHistory::class)->entry($user, $lead, $update->id);
            }
            $historyFingerprint = Operation::findOrFail($activity->details['operation_id'])->result_fingerprint;
        }
        $this->sources->authorize($user, $batch, $identityMapping, $item, $source);
        if ($source->usesBoardContext()) {
            $historyFingerprint = $this->boardContext($user, $batch, $identityMapping, $item, $source);
        }
        if ($source->isSourceActivity()) {
            $historyFingerprint = $this->activityReferences($user, $batch, $source, true);
        }
        if ($source->data['kind'] === 'generated-document') {
            $this->sources->authorizeGeneratedDocument($user, $batch, $identityMapping, $item, $source);
            $this->documentContext($user, $batch, $identityMapping, $item, $source->data['parent_item_mapping_id'] === null ? null : $maps[$source->data['parent_item_mapping_id']], $source);
        }
        if ($source->data['kind'] === 'generated-history') {
            $this->sources->authorizeGeneratedHistory($user, $batch, $identityMapping, $item, $source);
            abort_unless($identity instanceof Company && $item->target_type === 'core.company', 409, 'Generated history requires an approved internal Company context.');
            if ($source->data['entity_type'] === 'reply') {
                $update = $maps[$source->data['reply_to_document_mapping_id']];
                abort_unless($update->board_id === $item->board_id && $update->entity_type === 'update' && $update->entity_id === $source->data['update_id'], 409, 'Generated history reply parent changed.');
                $retained = $this->retained($user, $update);
                $parentSource = $retained->sourceContext()->data;
                abort_unless($retained->source_item_mapping_id === $item->id && $parentSource['kind'] === 'generated-history' && $parentSource['entity_type'] === 'update'
                    && $parentSource['source_id'] === $source->data['update_id'], 409, 'Generated history reply parent changed.');
                $historyFingerprint = Operation::findOrFail($retained->operation_id)->result_fingerprint;
            }
        }
        if ($source->data['kind'] === 'generated-reference') {
            $this->sources->authorizeFields($user, $batch, $identityMapping, $item, $source, $source->data['reference_columns']);
            abort_unless($source->data['parent_item_id'] === null || $item->target_role === 'subitem-context', 409, 'Generated reference lineage changed.');
            $prior = DocumentTransfer::where('source_item_mapping_id', $item->id)->where('source_metadata->kind', 'generated-reference')
                ->where('source_metadata->role', $source->data['role'])->where('state', '<>', 'cleaned')->get();
            $revision = $source->data['reference_revision'];
            $earlier = $prior->filter(fn ($t) => ($t->sourceContext()->data['reference_revision'] ?? 0) < $revision);
            if ($revision > 1) {
                $previous = $earlier->filter(fn ($t) => ($t->sourceContext()->data['reference_revision'] ?? null) === $revision - 1);
                abort_unless($previous->count() === 1 && $previous->first()->state === 'committed', 409, 'Generated reference predecessor is unavailable.');
                $this->verifyCommitted($user, $previous->first());
                abort_unless($source->data['reference_digest'] === null || ! hash_equals($previous->first()->sourceContext()->data['reference_digest'], $source->data['reference_digest']), 409, 'Unchanged original fields must reuse their reference revision.');
            }
            abort_unless($prior->every(fn ($t) => ($t->sourceContext()->data['reference_revision'] ?? 0) <= $revision), 409, 'Generated reference revision is stale.');
        }
        $user = $this->actor($user);
        $identity = $identity->fresh();
        abort_unless($identity !== null && $batch->fresh()?->state === 'open', 409, 'Import context changed.');
        Gate::forUser($user)->authorize('update', $identity);
        if ($lead !== null) {
            $lead = $lead->fresh();
            abort_unless($lead !== null, 409, 'Document source parent changed.');
            Gate::forUser($user)->authorize('update', $lead);
            abort_unless($identity instanceof Contact ? $lead->contact_id === $identity->id : $lead->company_id === $identity->id, 409, 'Document identity association changed.');
        }
        foreach ($maps as $map) {
            $fresh = $map->fresh();
            abort_unless($fresh && $fresh->only(self::MAPPING_FIELDS) === $map->only(self::MAPPING_FIELDS), 409, 'Document source mappings changed.');
            $this->mapping($fresh, $batch);
        }
        if ($source->isSourceActivity()) {
            abort_unless(hash_equals($historyFingerprint, $this->activityReferences($this->actor($user), $batch, $source, true)),
                409, 'Source activity references changed.');
        }
        if (isset($activity)) {
            app(LegacyHistory::class)->entry($user, $lead, $activity->id);
        }
        $this->boundary($boundary);

        return ['actor' => $user, 'batch' => $batch, 'identity_mapping' => $identityMapping, 'source_item' => $item, 'identity' => $identity,
            'history_fingerprint' => $historyFingerprint];
    }

    private function authorizeBoardRead($actor, Document $document, DocumentTransfer $transfer): void
    {
        $user = $this->actor($actor);
        abort_unless($document->contact_id === null && $document->company_id !== null, 409, 'Board discussion identity changed.');
        $company = Company::findOrFail($document->company_id);
        Gate::forUser($user)->authorize('view', $company);
        $operation = Operation::findOrFail($transfer->operation_id);
        $batch = Batch::findOrFail($operation->batch_id);
        $identity = Mapping::findOrFail($transfer->identity_mapping_id);
        $board = Mapping::findOrFail($transfer->source_item_mapping_id);
        $source = $transfer->sourceContext();
        $this->mapping($identity, $batch);
        $this->mapping($board, $batch);
        abort_unless($source->contextMappingId() === $board->id && $identity->target_id === (string) $company->id,
            409, 'Board discussion identity changed.');
        $history = $this->boardContext($user, $batch, $identity, $board, $source);
        $mapping = Mapping::findOrFail($operation->mapping_id);
        $this->mapping($mapping, $batch);
        abort_unless($mapping->board_id === $board->board_id && $mapping->entity_type === $source->data['entity_type']
            && $mapping->entity_id === $source->data['source_id'] && $mapping->target_role === 'identity-document'
            && hash_equals($operation->source_fingerprint, $this->sourceFingerprint([
                'identity_mapping' => $identity, 'source_item' => $board, 'history_fingerprint' => $history,
            ], $source, $this->transferInfo($transfer))), 409, 'Board discussion source evidence changed.');
        foreach ([$identity, $board] as $original) {
            $fresh = $original->fresh();
            abort_unless($fresh && $fresh->only(self::MAPPING_FIELDS) === $original->only(self::MAPPING_FIELDS), 409, 'Board discussion source context changed.');
            $this->mapping($fresh, $batch);
        }
        Gate::forUser($this->actor($actor))->authorize('view', $company->fresh());
    }

    private function activityIdentity(Batch $batch, DocumentSource $source): SourceActivityIdentity
    {
        abort_unless($source->isSourceActivity() && $source->data['metadata']['account_id'] === $batch->source_account, 409, 'Source activity account changed.');

        return SourceActivityIdentity::from(['boundary' => $batch->boundary, 'provider' => $batch->provider, 'source_account' => $batch->source_account,
            'board_id' => $source->data['source_parent_id'], 'event_id' => $source->data['source_id'], 'revision' => $source->data['activity_revision']]);
    }

    /** Metadata-only associations; filter membership never becomes a profile placement or exclusive-owner claim. */
    private function activityReferences($actor, Batch $batch, DocumentSource $source, bool $write): string
    {
        $user = $this->activityActor($actor);
        $evidence = $source->data['evidence'];
        $descriptors = array_map(fn ($entry) => ['board_id' => $entry['board_id'], 'entity_type' => 'item', 'source_id' => $entry['item_id'], 'mapping_id' => $entry['mapping_id']], $evidence['provider_matches']);
        $descriptors = [...$descriptors, ...$evidence['interpreted_references']];
        $facts = [];
        foreach ($descriptors as $entry) {
            if ($entry['mapping_id'] === null) {
                continue;
            }
            $map = Mapping::findOrFail($entry['mapping_id']);
            $this->mapping($map, $batch);
            abort_unless($map->board_id === $entry['board_id'] && $map->entity_type === $entry['entity_type'] && $map->entity_id === $entry['source_id'],
                409, 'Source activity reference mapping changed.');
            $target = match ($map->target_type) {
                'core.lead' => Lead::findOrFail($this->targetId($map)),
                'core.contact' => Contact::findOrFail($this->targetId($map)),
                'core.company' => Company::findOrFail($this->targetId($map)),
                default => abort(409, 'A verified Core source activity reference is required.'),
            };
            Gate::forUser($user)->authorize($write ? 'update' : 'view', $target);
            $association = [];
            if ($target instanceof Lead) {
                $association = ['contact_id' => $target->contact_id, 'company_id' => $target->company_id];
                if ($target->contact_id !== null) {
                    $association['contact_company_id'] = Contact::findOrFail($target->contact_id)->getAttribute('company_id');
                }
                foreach ($association as $key => $id) {
                    if ($id !== null) {
                        Gate::forUser($user)->authorize($write ? 'update' : 'view', ($key === 'contact_id' ? Contact::class : Company::class)::findOrFail($id));
                    }
                }
            } elseif ($target instanceof Contact) {
                $companyId = $target->getAttribute('company_id');
                $association = ['company_id' => $companyId];
                if ($companyId !== null) {
                    Gate::forUser($user)->authorize($write ? 'update' : 'view', Company::findOrFail($companyId));
                }
            }
            $facts[$map->id] = [$map->only(self::MAPPING_FIELDS), $association];
        }
        ksort($facts);

        return $this->digest('source-activity-context', $facts);
    }

    private function authorizeActivityRead($actor, Document $document, DocumentTransfer $transfer): void
    {
        $user = $this->activityActor($actor);
        $this->boundary($transfer->boundary);
        abort_unless($document->contact_id === null && $document->company_id !== null, 409, 'Source activity review identity changed.');
        $company = Company::findOrFail($document->company_id);
        Gate::forUser($user)->authorize('view', $company);
        $operation = Operation::findOrFail($transfer->operation_id);
        $batch = Batch::findOrFail($operation->batch_id);
        $source = $transfer->sourceContext();
        $canonical = app(SourceActivityLedger::class);
        $identity = $this->activityIdentity($batch, $source);
        // Never load another module's original while determining custody.
        $mapping = $canonical->assertCustody($batch, $identity, 'core.document');
        abort_unless($mapping && $mapping->id === $operation->mapping_id && $mapping->only(array_keys($canonical->source($identity))) === $canonical->source($identity),
            409, 'Canonical source activity mapping changed.');
        $this->mapping($mapping, $batch);
        $identityMap = Mapping::findOrFail($transfer->identity_mapping_id);
        $board = Mapping::findOrFail($transfer->source_item_mapping_id);
        foreach ([$identityMap, $board] as $map) {
            $this->mapping($map, $batch);
        }
        abort_unless($source->contextMappingId() === $board->id && $identityMap->target_id === (string) $company->id, 409, 'Source activity review context changed.');
        $this->boardContext($user, $batch, $identityMap, $board, $source);
        $this->sources->authorize($user, $batch, $identityMap, $board, $source);
        $history = $this->activityReferences($user, $batch, $source, false);
        abort_unless(hash_equals($operation->source_fingerprint, $this->sourceFingerprint(['identity_mapping' => $identityMap, 'source_item' => $board,
            'history_fingerprint' => $history], $source, $this->transferInfo($transfer))), 409, 'Source activity references changed.');
        $bytes = $this->storage->readVerified($transfer, 3145728);
        try {
            abort_unless(str_starts_with($bytes, SourceActivityOriginals::EXPORT_HEADER), 409, 'Retained source activity changed.');
            $export = json_decode(substr($bytes, strlen(SourceActivityOriginals::EXPORT_HEADER)), true, 64, JSON_THROW_ON_ERROR);
            abort_unless(is_array($export) && is_array($export['originals'] ?? null), 409, 'Retained source activity changed.');
            $originals = SourceActivityOriginals::from($export['originals']);
            $originals->assertIdentity($identity);
            abort_unless($originals->metadata() === $source->data['metadata'] && $export === $this->activityExport($batch, $source, $originals)
                && hash_equals($source->data['activity_digest'], $this->digest('source-activity-content', [array_diff_key($source->data, ['activity_digest' => true]), $originals->original()])),
                409, 'Retained source activity original changed.');
            $this->sources->authorizeSourceActivity($this->actor($actor), $batch, $identityMap, $board, $source, $originals);
        } catch (\JsonException|\InvalidArgumentException) {
            abort(409, 'Retained source activity requires reconciliation.');
        } finally {
            unset($bytes, $export, $originals);
        }
        foreach ([$identityMap, $board, $mapping] as $map) {
            $fresh = $map->fresh();
            abort_unless($fresh && $fresh->only(self::MAPPING_FIELDS) === $map->only(self::MAPPING_FIELDS), 409, 'Source activity context changed.');
            $this->mapping($fresh, $batch);
        }
        abort_unless(hash_equals($history, $this->activityReferences($this->actor($actor), $batch, $source, false)), 409, 'Source activity references changed.');
        Gate::forUser($this->actor($actor))->authorize('view', $company->fresh());
        $this->boundary($transfer->boundary);
    }

    private function activityActor($actor)
    {
        $user = $this->actor($actor);
        abort_unless($user->can('leads.view.all') && $user->can('identities.view.all') && app(Modules::class)->enabled('sales'),
            403, 'Source activity review requires broad current Core access.');

        return $user;
    }

    private function activityExport(Batch $batch, DocumentSource $source, SourceActivityOriginals $originals): array
    {
        return ['provider' => $batch->provider, 'account_id' => $batch->source_account, 'board_id' => $source->data['source_parent_id'],
            'source' => array_diff_key($source->data, array_flip(['source_board_mapping_id', 'activity_digest', 'metadata'])), 'originals' => $originals->original()];
    }

    /** The physical journal FK keeps its legacy name; its source metadata and Mapping are explicitly a board. */
    private function boardContext($actor, Batch $batch, Mapping $identity, Mapping $board, DocumentSource $source): ?string
    {
        $this->actor($actor);
        abort_unless($source->usesBoardContext() && $identity->board_id === 'account' && $identity->entity_type === 'account'
            && $identity->entity_id === $batch->source_account && $identity->target_role === 'internal-company' && $identity->target_type === 'core.company'
            && $board->entity_type === 'board' && $board->entity_id === $source->data['source_parent_id'] && $board->board_id === $board->entity_id
            && $board->target_role === 'internal-board-context' && $board->target_type === 'core.company' && $board->target_id === $identity->target_id,
            409, 'Board discussion requires a verified internal Company and board context.');
        if ($source->data['kind'] === 'generated-board-discussion' || $source->isSourceActivity()) {
            return null;
        }
        $thread = Mapping::findOrFail($source->data['thread_mapping_id']);
        $this->mapping($thread, $batch);
        abort_unless($thread->board_id === $board->board_id && $thread->entity_type === 'board-post' && $thread->entity_id === $source->data['post_id']
            && $thread->target_role === 'identity-document' && $thread->target_type === 'core.document', 409, 'Board attachment thread changed.');
        $transfers = DocumentTransfer::whereIn('operation_id', Operation::where('mapping_id', $thread->id)->where('batch_id', $batch->id)->select('id'))
            ->where('state', 'committed')->limit(2)->get();
        abort_unless($transfers->count() === 1, 409, 'A retained board discussion is required.');
        $retained = $transfers->first();
        $root = $retained->sourceContext();
        abort_unless($root->data['kind'] === 'generated-board-discussion' && $root->data['post_id'] === $source->data['post_id']
            && $root->contextMappingId() === $board->id && $retained->identity_mapping_id === $identity->id
            && $retained->contact_id === null && (string) $retained->company_id === $identity->target_id, 409, 'Board attachment thread changed.');
        $document = Document::findOrFail($retained->document_id);
        $this->verifyReceipt($retained, $document);
        $this->authorizeBoardRead($actor, $document, $retained);
        $bytes = $this->storage->readVerified($retained, 3145728);
        try {
            abort_unless(str_starts_with($bytes, BoardDiscussionOriginals::HEADER), 409, 'Retained board discussion changed.');
            $export = json_decode(substr($bytes, strlen(BoardDiscussionOriginals::HEADER)), true, 64, JSON_THROW_ON_ERROR);
            abort_unless(is_array($export) && is_array($export['originals'] ?? null), 409, 'Retained board discussion changed.');
            Metadata::exact($export, ['provider', 'account_id', 'board_id', 'source', 'originals']);
            $payload = BoardDiscussionOriginals::validate($root, $export['originals']);
            abort_unless($export === $this->discussionExport($batch, $root, $payload)
                && hash_equals($root->data['discussion_digest'], $this->digest('board-discussion-content', [array_diff_key($root->data, ['discussion_digest' => true]), $payload]))
                && BoardDiscussionOriginals::hasAsset($payload, $source->data['post_id'], $source->data['reply_id'], $source->data['source_id']),
                409, 'The asset is not retained in this board discussion.');
        } catch (\JsonException) {
            abort(409, 'Retained board discussion requires reconciliation.');
        }
        $this->actor($actor);

        return Operation::findOrFail($retained->operation_id)->result_fingerprint;
    }

    private function discussionExport(Batch $batch, DocumentSource $source, #[\SensitiveParameter] array $payload): array
    {
        return ['provider' => $batch->provider, 'account_id' => $batch->source_account, 'board_id' => $source->data['source_parent_id'],
            'source' => array_diff_key($source->data, array_flip(['source_board_mapping_id', 'discussion_digest'])), 'originals' => $payload];
    }

    private function documentContext($actor, Batch $batch, Mapping $identity, Mapping $item, ?Mapping $parent, DocumentSource $source): void
    {
        $data = $source->data;
        $this->actor($actor, $data['access_scope'] === 'import-review');
        abort_unless(($item->target_role === 'subitem-context') === ($data['parent_item_id'] !== null), 409, 'Original document child lineage changed.');
        if ($data['parent_item_id'] !== null) {
            abort_unless($parent && $item->target_role === 'subitem-context' && $parent->entity_type === 'item'
                && $parent->entity_id === $data['parent_item_id'] && $parent->board_id === $data['parent_board_id'] && $parent->target_type === $item->target_type
                && $parent->target_id === $item->target_id, 409, 'Original document parent context changed.');
            $this->mapping($parent, $batch);
        }
        if ($data['access_scope'] === 'import-review') {
            abort_unless($identity->entity_type === 'account' && $identity->entity_id === $batch->source_account
                && $identity->target_role === 'internal-company' && $identity->target_type === 'core.company'
                && $item->target_type === 'core.company' && $item->target_id === $identity->target_id
                && in_array($item->target_role, ['internal-reference-context', 'subitem-context'], true)
                && ($parent === null || $parent->target_role === 'internal-reference-context'), 409, 'Import review requires an approved internal Company context.');
        }
    }

    private function mapping(Mapping $mapping, Batch $batch): void
    {
        abort_unless($mapping->boundary === $batch->boundary && $mapping->provider === $batch->provider && $mapping->source_account === $batch->source_account
            && $mapping->state === 'verified' && $mapping->target_id !== null && Operation::where('mapping_id', $mapping->id)->where('state', 'verified')
                ->where('result_target_type', $mapping->target_type)->where('result_target_id', $mapping->target_id)->exists(), 409, 'Verified document source mappings are required.');
    }

    private function retained($actor, Mapping $mapping): DocumentTransfer
    {
        $transfers = DocumentTransfer::whereIn('operation_id', Operation::where('mapping_id', $mapping->id)->select('id'))->where('state', 'committed')->limit(2)->get();
        abort_unless($mapping->target_type === 'core.document' && $transfers->count() === 1 && (string) $transfers->first()->document_id === $mapping->target_id, 409, 'Document target requires reconciliation.');
        $transfer = $transfers->first();
        $this->verifyCommitted($actor, $transfer);

        return $transfer;
    }

    private function verifyCommitted($actor, DocumentTransfer $transfer): void
    {
        $document = Document::findOrFail($transfer->document_id);
        $this->verifyReceipt($transfer, $document);
        abort_unless(hash_equals($transfer->storage_boundary, $this->storage->boundary()), 409, 'Document storage boundary changed.');
        $bytes = $this->storage->inspect($transfer);
        abort_unless($bytes['exists'] && $bytes['bytes_match'], 409, 'Retained document bytes require reconciliation.');
        $identity = $document->contact_id !== null ? Contact::findOrFail($document->contact_id) : Company::findOrFail($document->company_id);
        Gate::forUser($this->actor($actor))->authorize('update', $identity);
        $this->documents->verifyStored($document);
        if ($transfer->sourceContext()->isSourceActivity()) {
            $this->authorizeRead($actor, $document);
        }
    }

    private function verifyReceipt(DocumentTransfer $transfer, Document $document): void
    {
        $operation = Operation::findOrFail($transfer->operation_id);
        $mapping = Mapping::findOrFail($operation->mapping_id);
        abort_unless($transfer->state === 'committed' && $transfer->document_id === $document->id && $document->private_path === $transfer->private_path
            && $document->contact_id === $transfer->contact_id && $document->company_id === $transfer->company_id && $document->original_name === $transfer->original_name
            && $document->mime_type === $transfer->mime_type && $document->size_bytes === $transfer->size_bytes && hash_equals($document->sha256, $transfer->sha256)
            && $document->uploaded_by === $operation->actor_id && $operation->state === 'verified' && $mapping->state === 'verified'
            && $mapping->target_type === 'core.document' && $mapping->target_id === (string) $document->id && $operation->result_target_type === 'core.document'
            && $operation->result_target_id === (string) $document->id && hash_equals($operation->result_fingerprint, $this->fingerprint($document->id, $transfer)),
            409, 'Document source evidence requires reconciliation.');
    }

    private function sourceIdentity(array $context, DocumentSource $source): array
    {
        if ($source->isExternal()) {
            return ExternalDocumentSource::from($source->data)->identity();
        }
        if ($source->isSourceActivity()) {
            return app(SourceActivityLedger::class)->source($this->activityIdentity($context['batch'], $source));
        }
        $data = $source->data;

        $occurrenceKeys = ['role', 'kind', 'column_id', 'source_index', 'update_id', 'reply_id', 'history_mapping_id', 'parent_item_id', 'reference_revision', 'reply_to_document_mapping_id'];
        if ($source->isBoardDiscussion()) {
            $occurrenceKeys = [...$occurrenceKeys, 'post_id', 'thread_mapping_id'];
        }

        return ['board_id' => $context['source_item']->board_id, 'entity_type' => $data['entity_type'], 'entity_id' => $data['source_id'], 'target_role' => 'identity-document',
            'relation_key' => $this->digest('occurrence', [$context['identity_mapping']->id, $context['source_item']->only(self::MAPPING_FIELDS),
                array_intersect_key($data, array_flip($occurrenceKeys))])];
    }

    private function sourceFingerprint(array $context, DocumentSource $source, array $info): string
    {
        return $this->digest('source', [$context['identity_mapping']->only(self::MAPPING_FIELDS), $context['source_item']->only(self::MAPPING_FIELDS),
            $context['history_fingerprint'], $source->data, $info]);
    }

    private function transferInfo(DocumentTransfer $transfer): array
    {
        return ['name' => $transfer->original_name, 'extension' => strtolower(pathinfo($transfer->original_name, PATHINFO_EXTENSION)),
            'mime' => $transfer->mime_type, 'size' => $transfer->size_bytes, 'sha256' => $transfer->sha256];
    }

    private function fingerprint(int $documentId, DocumentTransfer $transfer): string
    {
        $document = Document::findOrFail($documentId);

        $attributes = $document->getAttributes();
        $attributes['created_at'] = CarbonImmutable::parse($document->created_at)->toISOString();

        return $this->digest('target', [$attributes, $transfer->only(['id', 'operation_id', 'boundary', 'storage_boundary', 'identity_mapping_id',
            'source_item_mapping_id', 'history_mapping_id', 'contact_id', 'company_id', 'private_path', 'original_name', 'mime_type', 'size_bytes', 'sha256', 'source_metadata'])]);
    }

    private function verifiedResult(DocumentTransfer $transfer): array
    {
        return ['state' => 'verified', 'target_type' => 'core.document', 'target_id' => (string) $transfer->document_id, 'result_fingerprint' => $this->fingerprint($transfer->document_id, $transfer)];
    }

    private function result(array $receipt, ?DocumentTransfer $transfer, bool $new): array
    {
        return ['receipt' => $receipt, 'transfer_id' => $transfer?->id, 'document_id' => $receipt['state'] === 'verified' ? $transfer?->document_id : null, 'new_transfer' => $new];
    }

    private function targetId(Mapping $mapping): int
    {
        abort_unless(is_string($mapping->target_id) && ctype_digit($mapping->target_id) && (string) (int) $mapping->target_id === $mapping->target_id && (int) $mapping->target_id > 0, 409, 'Document target mapping changed.');

        return (int) $mapping->target_id;
    }

    private function actor($actor, bool $write = true)
    {
        $user = $actor?->fresh();
        abort_unless($user && $user->active && $user->hasVerifiedEmail() && (! $write || $user->can('imports.manage')), 403);

        return $user;
    }

    private function boundary(string $boundary): void
    {
        abort_unless(hash_equals(Runtime::current()['boundary'], Metadata::digest($boundary)), 409, 'Import runtime boundary changed.');
    }

    private function outsideTransaction(): void
    {
        abort_unless(DB::transactionLevel() === 0, 409, 'Document import reservation requires a committed transaction boundary.');
    }

    private function digest(string $purpose, #[\SensitiveParameter] array $data): string
    {
        return hash_hmac('sha256', 'core-import-document:v1:'.$purpose."\0".json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), app('encrypter')->getKey());
    }
}
