<?php

namespace Awove\Vault\Imports;

/** Optional reviewed migration adapter, never a default permit for arbitrary unknown originals. */
final class MondayActivityRegistration
{
    public static function configured(): bool
    {
        $path = config('vault.monday_activity_catalog_file');
        $hash = config('vault.monday_activity_catalog_sha256');

        return is_string($path) && $path !== '' && is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash) === 1;
    }

    public static function register(): void
    {
        if (! self::configured()) {
            return;
        }
        $custody = app(MondayActivityCustody::class);
        app(SourceEventSources::class)->register('monday', MondayActivityCatalog::ROLE, $custody);
        app(SourceEventReviews::class)->register('monday', $custody);
    }
}
