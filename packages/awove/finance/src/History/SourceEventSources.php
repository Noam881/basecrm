<?php

namespace Awove\Finance\History;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use SensitiveParameter;

/** Empty until an installation explicitly registers a reviewed ordinary Financial source role. */
final class SourceEventSources
{
    private array $policies = [];

    public function register(string $provider, string $role, SourceEventPolicy $policy): void
    {
        Metadata::token($provider, 32);
        Metadata::token($role, 64);
        $key = $provider.':'.$role;
        if (isset($this->policies[$key])) {
            throw new \LogicException('Financial activity custody is already registered.');
        }
        $this->policies[$key] = $policy;
    }

    public function policy($actor, Batch $batch, Mapping $identity, Mapping $board, #[SensitiveParameter] array $context): SourceEventPolicy
    {
        abort_unless(in_array($context['whole_owner'], ['unknown', 'finance'], true), 403, 'Financial custody of this original is not approved.');
        $policy = $this->policies[$batch->provider.':'.$context['role']] ?? null;
        abort_unless($policy instanceof SourceEventPolicy, 403, 'Financial activity custody is not registered.');
        $policy->authorize($actor, $batch, $identity, $board, $context);

        return $policy;
    }
}
