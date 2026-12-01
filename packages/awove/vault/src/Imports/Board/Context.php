<?php

namespace Awove\Vault\Imports\Board;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\Runtime;
use Awove\Core\Models\Company;
use Awove\Vault\Access;
use Awove\Vault\Imports\ImportWindow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Genuine account/Board to one internal Company; no Item, column or customer assertion. */
final class Context
{
    public function __construct(private Sources $sources) {}

    public function require(Request $request, string $boundary, string $batchId, int $identityId, DocumentSource $source, bool $write = false): array
    {
        $user = $this->actor($request, $write);
        abort_unless($source->data['kind'] === 'generated-board-discussion' && $source->data['access_scope'] === 'import-review'
            && in_array('migration_pending_review', $source->data['review_flags'], true)
            && in_array('whole_owner_unclassified', $source->data['review_flags'], true), 422);
        $batch = Batch::whereKey(Metadata::uuid($batchId))->when($write, fn ($q) => $q->lockForUpdate())->firstOrFail();
        abort_unless($batch->boundary === Metadata::digest($boundary) && hash_equals(Runtime::current()['boundary'], $boundary)
            && (! $write || $batch->state === 'open'), 409);
        $ids = [$identityId, $source->data['source_board_mapping_id']];
        abort_unless($identityId > 0 && $ids[0] !== $ids[1], 409);
        $maps = Mapping::whereIn('id', $ids)->orderBy('id')->when($write, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        abort_unless($maps->count() === 2, 409);
        foreach ($maps as $map) {
            abort_unless($map->boundary === $boundary && $map->provider === $batch->provider && $map->source_account === $batch->source_account
                && $map->state === 'verified' && $map->target_type === 'core.company' && is_string($map->target_id) && ctype_digit($map->target_id)
                && (int) $map->target_id > 0 && (string) (int) $map->target_id === $map->target_id
                && Operation::where('mapping_id', $map->id)->where('state', 'verified')->where('result_target_type', 'core.company')->where('result_target_id', $map->target_id)->exists(), 409);
        }
        $identity = $maps[$identityId];
        $board = $maps[$source->data['source_board_mapping_id']];
        abort_unless($identity->board_id === 'account' && $identity->entity_type === 'account' && $identity->entity_id === $batch->source_account && $identity->target_role === 'internal-company'
            && $board->entity_type === 'board' && $board->entity_id === $board->board_id && $board->board_id === $source->data['source_parent_id']
            && $board->target_role === 'internal-board-context' && $board->target_id === $identity->target_id, 409);
        $parent = Company::findOrFail((int) $identity->target_id);
        Gate::forUser($user)->authorize($write ? 'update' : 'view', $parent);
        $policy = $this->sources->policy($batch->provider, $source->data['role']);
        $policy->authorize($user, $batch, $identity, $board, $source);
        $fresh = $this->actor($request, $write);
        Gate::forUser($fresh)->authorize($write ? 'update' : 'view', Company::findOrFail($parent->id));
        $fields = ['id', 'boundary', 'provider', 'source_account', 'board_id', 'entity_type', 'entity_id', 'target_role', 'relation_key', 'target_type', 'target_id', 'state'];
        foreach ($maps as $map) {
            abort_unless(Mapping::findOrFail($map->id)->only($fields) === $map->only($fields)
                && Operation::where('mapping_id', $map->id)->where('state', 'verified')->where('result_target_type', 'core.company')->where('result_target_id', $map->target_id)->exists(), 409);
        }

        return compact('user', 'batch', 'identity', 'board', 'parent', 'policy') + ['facts' => [$identity->only($fields), $board->only($fields)]];
    }

    public function actor(Request $request, bool $write = false)
    {
        ImportWindow::require($request);
        $user = Access::actor($request->user());
        abort_unless($user->hasRole('Administrator') && $user->can('imports.manage') && $user->can('vault.admin') && $user->can('vault.read') && (! $write || $user->can('vault.create')), 403);

        return $user;
    }
}
