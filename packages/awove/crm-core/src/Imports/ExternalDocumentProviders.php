<?php

namespace Awove\Core\Imports;

/** No provider or route is enabled by default. Metadata authorization precedes any protected URL resolution. */
final class ExternalDocumentProviders
{
    private array $policies = [];

    public function __construct(private HttpsFileTransport $transport) {}

    public function register(string $provider, string $role, string $remoteProvider, ExternalDocumentProvider $policy): void
    {
        $key = $this->key($provider, $role, $remoteProvider);
        if (isset($this->policies[$key])) {
            throw new \LogicException('External document provider is already registered.');
        }
        $this->policies[$key] = $policy;
    }

    public function authorize(string $provider, ExternalDocumentSource $source): void
    {
        abort_unless(isset($this->policies[$this->key($provider, $source->data['role'], $source->data['remote_provider'])]), 403, 'External document provider is not registered.');
    }

    public function download(string $provider, ExternalDocumentSource $source, ExternalDocumentOriginal $original): ExternalDocumentDownload
    {
        $this->authorize($provider, $source);

        return ExternalDocumentDownload::fetch($original, $this->policies[$this->key($provider, $source->data['role'], $source->data['remote_provider'])], $this->transport);
    }

    private function key(string $provider, string $role, string $remoteProvider): string
    {
        return Metadata::token($provider, 32).':'.Metadata::token($role).':'.Metadata::token($remoteProvider);
    }
}
