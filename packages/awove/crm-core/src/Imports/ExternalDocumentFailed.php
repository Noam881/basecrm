<?php

namespace Awove\Core\Imports;

/** Fixed transport categories only; no previous exception, URL, header, source value or file bytes. */
final class ExternalDocumentFailed extends \RuntimeException
{
    private const CATEGORIES = ['source_asset_invalid', 'source_host_unapproved', 'source_dns_unavailable', 'source_address_rejected',
        'source_transport_unavailable', 'source_transfer_failed', 'source_transfer_timeout', 'source_size_mismatch'];

    public function __construct(string $category)
    {
        parent::__construct(in_array($category, self::CATEGORIES, true) ? $category : 'source_transfer_failed');
    }
}
