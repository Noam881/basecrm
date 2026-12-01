<?php

namespace Awove\Marketing\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use SensitiveParameter;

final class SourceActivitySources
{
    private array $policies = [];

    public function register(string $provider, string $role, #[SensitiveParameter] SourceActivityPolicy $policy): void
    {
        $key = Metadata::token($provider, 32).':'.Metadata::token($role);
        if (isset($this->policies[$key])) {
            throw new \LogicException('Marketing activity custody already registered.');
        }
        $this->policies[$key] = $policy;
    }

    public function policy($actor, Batch $batch, Mapping $identity, Mapping $board, #[SensitiveParameter] array $context, string $operation): SourceActivityPolicy
    {
        $policy = $this->policies[$batch->provider.':'.$context['role']] ?? null;
        abort_unless($policy instanceof SourceActivityPolicy, 403, 'Marketing activity custody is not registered.');
        $policy->authorize($actor, $batch, $identity, $board, $context, $operation);

        return $policy;
    }
}
