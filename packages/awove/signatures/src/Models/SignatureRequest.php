<?php

namespace Awove\Signatures\Models;

use App\Models\User;
use Awove\Core\Models\Company;
use Awove\Core\Models\Contact;
use Awove\Core\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property array<string,mixed>|null $frozen_config
 * @property array<string,mixed>|null $frozen_values
 * @property int $revision
 * @property int $version
 * @property bool $legal_hold
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $declined_at
 * @property CarbonImmutable|null $retention_until
 * @property CarbonImmutable|null $last_error_at
 * @property TemplateVersion $templateVersion
 * @property Artifact|null $currentArtifact
 * @property Artifact|null $initialArtifact
 * @property Contact|null $contact
 * @property Company|null $company
 * @property Lead|null $lead
 * @property User $creator
 * @property Collection<int,Recipient> $recipients
 * @property Collection<int,Artifact> $artifacts
 * @property Collection<int,Acceptance> $acceptances
 * @property Collection<int,EvidenceEvent> $events
 * @property Collection<int,Delivery> $deliveries
 */
class SignatureRequest extends UuidRecord
{
    protected $table = 'signature_requests';

    protected $hidden = ['frozen_values', 'frozen_config'];

    protected function casts(): array
    {
        return ['frozen_config' => 'array', 'frozen_values' => 'encrypted:array', 'revision' => 'integer', 'version' => 'integer',
            'legal_hold' => 'boolean', 'sent_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime', 'declined_at' => 'immutable_datetime',
            'retention_until' => 'immutable_datetime', 'last_error_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<TemplateVersion, $this> */
    public function templateVersion(): BelongsTo
    {
        return $this->belongsTo(TemplateVersion::class, 'template_version_id');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<Recipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(Recipient::class, 'request_id')->orderBy('signing_order');
    }

    /** @return HasMany<Artifact, $this> */
    public function artifacts(): HasMany
    {
        return $this->hasMany(Artifact::class, 'request_id');
    }

    /** @return HasMany<Acceptance, $this> */
    public function acceptances(): HasMany
    {
        return $this->hasMany(Acceptance::class, 'request_id')->orderBy('accepted_at');
    }

    /** @return HasMany<EvidenceEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(EvidenceEvent::class, 'request_id')->orderBy('sequence');
    }

    /** @return HasMany<Delivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'request_id')->orderBy('created_at');
    }

    /** @return BelongsTo<Artifact, $this> */
    public function currentArtifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class, 'current_artifact_id');
    }

    /** @return BelongsTo<Artifact, $this> */
    public function initialArtifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class, 'initial_artifact_id');
    }

    /** @return BelongsTo<SignatureRequest, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_request_id');
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Cancel signature requests; retain the documents and evidence.'));
    }
}
