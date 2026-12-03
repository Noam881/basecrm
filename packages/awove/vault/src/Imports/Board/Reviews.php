<?php

namespace Awove\Vault\Imports\Board;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\BoardDiscussionOriginals;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\SourceActivityEnvelope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Exact server-owned plan resolver; a browser Mapping ID is never source context or authority. */
final class Reviews
{
    public function __construct(private Context $context, private Notes $notes, private Assets $assets) {}

    public function listing(Request $request): array
    {
        $this->context->actor($request);
        $plan = Plan::load();
        $entries = [];
        // A configured plan can precede its first import batch.
        $threads = Batch::whereKey($plan->data['batch_key'])->exists() ? $plan->data['threads'] : [];
        foreach ($threads as $thread) {
            try {
                $meta = $this->notes->metadata($request, ...$this->arguments($plan, $thread));
                $entries[] = $meta + ['reply_count' => count($thread['metadata']['replies']), 'asset_count' => count($thread['assets'])];
            } catch (AuthorizationException|HttpExceptionInterface $error) {
                if (! $error instanceof AuthorizationException && ! in_array($error->getStatusCode(), [403, 404], true)) {
                    throw $error;
                }
                $this->context->actor($request);
            }
        }
        $plan->assertCurrent();
        $this->context->actor($request);

        return ['entries' => $entries, 'next_after' => null];
    }

    public function entry(Request $request, int $mappingId): array
    {
        [$plan, $thread] = $this->resolve($request, $mappingId);
        $entry = $this->notes->entry($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $plan->source($thread)->data);
        $assets = $this->assets->metadata($request, $mappingId);
        $this->resolve($request, $mappingId);

        return ['kind' => 'board-thread', 'source' => ['board_id' => $entry['originals']['board_id'], 'post_id' => $entry['originals']['post']['id']],
            'originals' => $entry['originals'], 'assets' => $assets];
    }

    public function export(Request $request, int $mappingId): StreamedResponse
    {
        $this->resolve($request, $mappingId);

        return response()->streamDownload(function () use ($request, $mappingId): void {
            $bytes = BoardDiscussionOriginals::HEADER.SourceActivityEnvelope::json($this->entry($request, $mappingId));
            try {
                $this->resolve($request, $mappingId);
                echo $bytes;
            } finally {
                sodium_memzero($bytes);
            }
        }, 'protected-board-discussion.txt', ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function download(Request $request, int $mappingId, string $transferId): StreamedResponse
    {
        $this->resolve($request, $mappingId);

        return $this->assets->download($request, $mappingId, $transferId);
    }

    private function resolve(Request $request, int $mappingId): array
    {
        $this->context->actor($request);
        $plan = Plan::load();
        $map = Mapping::whereKey($mappingId)->where('boundary', $plan->data['boundary'])->where('provider', 'monday')
            ->where('source_account', $plan->data['account_id'])->where('state', 'verified')->where('target_type', Notes::TARGET_TYPE)->firstOrFail();
        $thread = $plan->thread($map->entity_id);
        $meta = $this->notes->metadata($request, ...$this->arguments($plan, $thread));
        abort_unless($meta['mapping_id'] === $mappingId, 404);
        $plan->assertCurrent();

        return [$plan, $thread];
    }

    private function arguments(Plan $plan, array $thread): array
    {
        return [$plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $plan->source($thread)];
    }
}
