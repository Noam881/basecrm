<?php

namespace Awove\Vault\Imports\Board;

use Awove\Core\Imports\Metadata;

/** Trusted server registration only. Installing the module grants no provider custody. */
final class Sources
{
    private array $policies = [];

    public function register(string $provider, string $role, Policy $policy): void
    {
        Metadata::token($provider, 32);
        Metadata::token($role);
        $key = $provider.':'.$role;
        if (isset($this->policies[$key])) {
            throw new \LogicException('Protected board custody is already registered.');
        }
        $this->policies[$key] = $policy;
    }

    public function policy(string $provider, string $role): Policy
    {
        $policy = $this->policies[$provider.':'.$role] ?? null;
        abort_unless($policy instanceof Policy, 403);

        return $policy;
    }
}
