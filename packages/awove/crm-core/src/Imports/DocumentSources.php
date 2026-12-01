<?php

namespace Awove\Core\Imports;

/** No HTTP/configurable registration and no default provider: Vault sources cannot opt into ordinary storage. */
final class DocumentSources
{
    /** @var array<string, DocumentSourcePolicy> */
    private array $policies = [];

    public function register(string $provider, string $role, DocumentSourcePolicy $policy): void
    {
        $key = Metadata::token($provider, 32).':'.Metadata::token($role);
        if (isset($this->policies[$key])) {
            throw new \LogicException('Document source ownership is already registered.');
        }
        $this->policies[$key] = $policy;
    }

    public function authorize($actor, Batch $batch, Mapping $identity, Mapping $sourceItem, DocumentSource $source): void
    {
        $policy = $this->policies[$batch->provider.':'.$source->data['role']] ?? null;
        abort_unless($policy !== null, 403, 'This source is not authorized for ordinary document storage.');
        abort_unless(! $policy instanceof GeneratedDocumentSourcePolicy || $source->data['kind'] === 'generated-document', 403, 'Use the generated document writer.');
        abort_unless($source->isBoardDiscussion() === ($policy instanceof BoardDiscussionSourcePolicy), 403, 'Board discussion ownership is not registered.');
        abort_unless($source->isSourceActivity() === ($policy instanceof SourceActivitySourcePolicy), 403, 'Source activity custody is not registered.');
        abort_unless($source->isExternal() === ($policy instanceof ExternalDocumentSourcePolicy), 403, 'External document ownership is not registered.');
        $policy->authorize($actor, $batch, $identity, $sourceItem, $source);
    }

    public function authorizeSourceActivity($actor, Batch $batch, Mapping $identity, Mapping $sourceBoard, DocumentSource $source, SourceActivityOriginals $originals): void
    {
        $this->authorize($actor, $batch, $identity, $sourceBoard, $source);
        $policy = $this->policies[$batch->provider.':'.$source->data['role']] ?? null;
        abort_unless($source->isSourceActivity() && $policy instanceof SourceActivitySourcePolicy, 403, 'Source activity custody is not registered.');
        $policy->authorizeActivity($actor, $batch, $identity, $sourceBoard, $source, $originals);
    }

    public function authorizeBoardDiscussion($actor, Batch $batch, Mapping $identity, Mapping $sourceBoard, DocumentSource $source, #[\SensitiveParameter] array $payload): void
    {
        $this->authorize($actor, $batch, $identity, $sourceBoard, $source);
        $policy = $this->policies[$batch->provider.':'.$source->data['role']] ?? null;
        abort_unless($source->data['kind'] === 'generated-board-discussion' && $policy instanceof BoardDiscussionSourcePolicy, 403, 'Board discussion ownership is not registered.');
        $policy->authorizeDiscussion($actor, $batch, $identity, $sourceBoard, $source, $payload);
    }

    public function authorizeFields($actor, Batch $batch, Mapping $identity, Mapping $sourceItem, DocumentSource $source, array $columns): void
    {
        $this->authorize($actor, $batch, $identity, $sourceItem, $source);
        $policy = $this->policies[$batch->provider.':'.$source->data['role']] ?? null;
        abort_unless($source->data['kind'] === 'generated-reference' && $policy instanceof ReferenceSourcePolicy, 403, 'Original column ownership is not registered.');
        $policy->authorizeFields($actor, $batch, $identity, $sourceItem, $source, $columns);
    }

    public function authorizeGeneratedHistory($actor, Batch $batch, Mapping $identity, Mapping $sourceItem, DocumentSource $source): void
    {
        $this->authorize($actor, $batch, $identity, $sourceItem, $source);
        $policy = $this->policies[$batch->provider.':'.$source->data['role']] ?? null;
        abort_unless($source->data['kind'] === 'generated-history' && $policy instanceof GeneratedHistorySourcePolicy, 403, 'Generated history ownership is not registered.');
    }

    public function authorizeGeneratedDocument($actor, Batch $batch, Mapping $identity, Mapping $sourceItem, DocumentSource $source, #[\SensitiveParameter] ?array $payload = null): void
    {
        $this->authorize($actor, $batch, $identity, $sourceItem, $source);
        $policy = $this->policies[$batch->provider.':'.$source->data['role']] ?? null;
        abort_unless($source->data['kind'] === 'generated-document' && $policy instanceof GeneratedDocumentSourcePolicy
            && $policy->accessScope() === $source->data['access_scope'], 403, 'Generated document ownership is not registered.');
        if ($payload !== null) {
            $policy->authorizeDocument($actor, $batch, $identity, $sourceItem, $source, $payload);
        }
    }
}
