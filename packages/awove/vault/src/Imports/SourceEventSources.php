<?php

namespace Awove\Vault\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use SensitiveParameter;

/** No role is enabled by default; only reviewed server registration grants whole-original custody. */
final class SourceEventSources
{
    private array $policies = [];

    public function register(string $provider, string $role, SourceEventPolicy $policy): void
    {
        Metadata::token($provider, 32);
        Metadata::token($role, 64);
        $key = $provider.':'.$role;
        if (isset($this->policies[$key])) {
            throw new \LogicException('Protected activity custody is already registered.');
        }
        $this->policies[$key] = $policy;
    }

    public function policy($actor, Batch $batch, Mapping $identity, Mapping $board, #[SensitiveParameter] array $context): SourceEventPolicy
    {
        abort_unless(in_array($context['whole_owner'], ['vault', 'mixed', 'unknown'], true), 403);
        $policy = $this->policies[$batch->provider.':'.$context['role']] ?? null;
        abort_unless($policy instanceof SourceEventPolicy, 403);
        $policy->authorize($actor, $batch, $identity, $board, $context);

        return $policy;
    }
}
