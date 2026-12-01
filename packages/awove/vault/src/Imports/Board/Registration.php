<?php

namespace Awove\Vault\Imports\Board;

/** Installing Vault never grants custody; only the private immutable plan enables this role. */
final class Registration
{
    public static function register(): void
    {
        if (Plan::configured()) {
            app(Sources::class)->register('monday', Plan::ROLE, app(CatalogPolicy::class));
        }
    }
}
