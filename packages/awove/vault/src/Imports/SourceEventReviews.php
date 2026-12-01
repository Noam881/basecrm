<?php

namespace Awove\Vault\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\Runtime;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityLedger;
use Awove\Core\Imports\SourceActivityReviewContext;
use Awove\Vault\Access;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Read-only HTTP discovery. No provider, context or target supplied by the browser grants access. */
final class SourceEventReviews
{
    private array $resolvers = [];

    public function __construct(private SourceEvents $events) {}

    public function register(string $provider, SourceEventReviewResolver $resolver): void
    {
        Metadata::token($provider, 32);
        if (isset($this->resolvers[$provider])) {
            throw new \LogicException('Protected activity review is already registered.');
        }
        $this->resolvers[$provider] = $resolver;
    }

    /** Bounded keyset scan; no raw total or encrypted original is loaded. */
    public function listing(Request $request, ?string $cursor = null): array
    {
        $this->actor($request);
        $after = $this->position($cursor);
        $candidates = $this->query()->where('id', '>', $after)->orderBy('id')->limit(26)->get();
        $items = [];
        foreach ($candidates->take(25) as $mapping) {
            try {
                $resolved = $this->resolve($request, (int) $mapping->id);
                $items[] = $resolved['metadata'];
            } catch (AuthorizationException|HttpExceptionInterface $error) {
                // Inaccessible/unregistered entries do not leak through list metadata or counts.
                if (! $error instanceof AuthorizationException && ! in_array($error->getStatusCode(), [403, 404], true)) {
                    throw $error;
                }
                $this->actor($request);
            }
        }
        $this->actor($request);

        return ['items' => $items, 'next_cursor' => $candidates->count() > 25 ? Crypt::encryptString(SourceActivityEnvelope::json([
            'purpose' => 'vault-source-history', 'boundary' => Runtime::current()['boundary'], 'after' => (int) $candidates[24]->id,
        ])) : null];
    }

    /** Authenticated opaque position only; every page still repeats all current authorization. */
    private function position(?string $cursor): int
    {
        if ($cursor === null) {
            return 0;
        }
        abort_unless($cursor !== '' && strlen($cursor) <= 2048, 422);
        try {
            $position = json_decode(Crypt::decryptString($cursor), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(422);
        }
        abort_unless(is_array($position) && count($position) === 3 && isset($position['after'], $position['boundary'], $position['purpose'])
            && is_int($position['after']) && $position['after'] > 0 && $position['purpose'] === 'vault-source-history'
            && $position['boundary'] === Runtime::current()['boundary'], 422);

        return $position['after'];
    }

    public function entry(Request $request, int $mappingId): array
    {
        $resolved = $this->resolve($request, $mappingId);
        $entry = $this->events->entry($request, ...$resolved['arguments']);
        // A resolver/receipt changed during raw authorization must not release the old original.
        abort_unless(SourceActivityEnvelope::json($resolved) === SourceActivityEnvelope::json($this->resolve($request, $mappingId)), 409);

        return $entry;
    }

    public function export(Request $request, int $mappingId): StreamedResponse
    {
        $this->resolve($request, $mappingId);

        return response()->streamDownload(function () use ($request, $mappingId): void {
            // Resolve again at output time; no decrypted original is captured in this callback.
            $resolved = $this->resolve($request, $mappingId);
            $bytes = SourceActivityEnvelope::json($this->entry($request, $mappingId));
            try {
                abort_unless(SourceActivityEnvelope::json($resolved) === SourceActivityEnvelope::json($this->resolve($request, $mappingId)), 409);
                echo $bytes;
            } finally {
                sodium_memzero($bytes);
            }
        }, 'protected-source-activity.json', ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** @return Builder<Mapping> */
    private function query(): Builder
    {
        return Mapping::where('boundary', Runtime::current()['boundary'])->whereIn('provider', array_keys($this->resolvers))
            ->where('entity_type', 'activity-event')->where('target_role', SourceActivityLedger::TARGET_ROLE)
            ->where('relation_key', SourceActivityLedger::RELATION_KEY)->where('state', 'verified')
            ->where('target_type', SourceEvents::TARGET_TYPE)->whereNotNull('target_id');
    }

    private function resolve(Request $request, int $mappingId): array
    {
        $this->actor($request);
        $mapping = $this->query()->find($mappingId);
        abort_unless($mapping instanceof Mapping, 404);
        $operation = Operation::where('mapping_id', $mapping->id)->where('state', 'verified')->where('result_target_type', SourceEvents::TARGET_TYPE)
            ->where('result_target_id', $mapping->target_id)->orderBy('id')->first();
        abort_unless($operation instanceof Operation, 409);
        $batch = Batch::findOrFail($operation->batch_id);
        abort_unless($batch->boundary === $mapping->boundary && $batch->provider === $mapping->provider && $batch->source_account === $mapping->source_account, 409);
        $resolved = $this->resolvers[$mapping->provider]->resolve($batch, $mapping, $operation);
        abort_unless($resolved !== null, 404);
        $keys = ['identity_mapping_id', 'board_mapping_id', 'context'];
        abort_unless(array_diff(array_keys($resolved), $keys) === [] && array_diff($keys, array_keys($resolved)) === []
            && is_int($resolved['identity_mapping_id']) && $resolved['identity_mapping_id'] > 0
            && is_int($resolved['board_mapping_id']) && $resolved['board_mapping_id'] > 0 && is_array($resolved['context']), 409);
        $context = SourceActivityReviewContext::validate($resolved['context']);
        $arguments = [$batch->boundary, $batch->id, $resolved['identity_mapping_id'], $resolved['board_mapping_id'], $context];
        $metadata = $this->events->metadata($request, ...$arguments);
        abort_unless($metadata['id'] === (int) $mapping->id, 409);

        return compact('arguments', 'metadata');
    }

    private function actor(Request $request): void
    {
        ImportWindow::require($request);
        $user = Access::actor($request->user());
        abort_unless($user->can('imports.manage') && $user->can('vault.admin') && $user->can('vault.read'), 403);
    }
}
