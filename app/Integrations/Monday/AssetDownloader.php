<?php

namespace App\Integrations\Monday;

use Awove\Core\Imports\ExternalDocumentFailed;
use Awove\Core\Imports\HttpsFileTransport;
use SensitiveParameter;

/** Existing Monday source contract, backed by the shared exact-address HTTPS byte transport. */
class AssetDownloader extends HttpsFileTransport
{
    private array $hosts;

    public function __construct(?array $allowedHosts = null)
    {
        $hosts = $allowedHosts ?? config('services.monday.asset_hosts', ['files.monday.com']);
        if (! is_array($hosts) || ! array_is_list($hosts) || $hosts === [] || count($hosts) > 20) {
            throw new AssetDownloadFailed('source_host_unapproved');
        }
        foreach ($hosts as $host) {
            if (! is_string($host) || strlen($host) > 253 || $host !== strtolower($host)
                || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host) !== 1) {
                throw new AssetDownloadFailed('source_host_unapproved');
            }
        }
        $this->hosts = array_values(array_unique($hosts));
    }

    public function download(#[SensitiveParameter] AssetLocation $asset, int $maximumBytes): string
    {
        try {
            return $this->downloadUrl($asset->sourceUrl(), $this->hosts, $maximumBytes, $asset->size());
        } catch (ExternalDocumentFailed $error) {
            throw new AssetDownloadFailed($error->getMessage());
        }
    }
}
