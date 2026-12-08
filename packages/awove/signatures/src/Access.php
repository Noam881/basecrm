<?php

namespace Awove\Signatures;

use App\Models\User;
use Awove\Core\Access as CoreAccess;
use Awove\Core\Models\Company;
use Awove\Core\Models\Contact;
use Awove\Core\Models\Lead;
use Awove\Core\Modules;
use Awove\Signatures\Models\SignatureRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Module action permissions never replace the parent identity and opportunity policies. */
final class Access
{
    public static function user($actor, bool $requireEnabled = true): User
    {
        $user = $actor?->fresh();
        abort_unless($user instanceof User && $user->active && $user->hasVerifiedEmail(), 403);
        abort_if($requireEnabled && ! app(Modules::class)->enabled('signatures'), 404);

        return $user;
    }

    public static function available($actor): bool
    {
        $user = $actor?->fresh();

        return $user && $user->active && $user->hasVerifiedEmail() && app(Modules::class)->enabled('signatures')
            && ($user->can('signatures.view.own') || $user->can('signatures.view.all'));
    }

    public static function authorize($actor, string $ability, ?SignatureRequest $record = null): User
    {
        $user = self::user($actor);
        abort_unless(self::available($user), 403);
        $ability = str_starts_with($ability, 'signatures.') ? substr($ability, 11) : $ability;
        abort_unless(in_array($ability, ['view', 'templates.manage', 'prepare', 'send', 'remind', 'cancel', 'documents.view', 'evidence.export', 'settings'], true), 403);
        if ($record !== null) {
            self::view($user, $record);
        }
        if ($ability !== 'view') {
            abort_unless($user->can('signatures.'.$ability), 403);
        }

        return $user;
    }

    public static function can($actor, string $ability, ?SignatureRequest $record = null): bool
    {
        try {
            self::authorize($actor, $ability, $record);

            return true;
        } catch (HttpException|AuthorizationException) {
            return false;
        }
    }

    /** @return Builder<SignatureRequest> */
    public static function requests($actor): Builder
    {
        $query = SignatureRequest::query();
        if (! self::available($actor)) {
            return $query->whereRaw('1=0');
        }
        $user = self::user($actor);
        if (! $user->can('signatures.view.all')) {
            $query->where('created_by', $user->id);
        }

        return self::parentsScope($query, $user);
    }

    private static function parentsScope(Builder $query, User $user): Builder
    {
        $table = $query->getModel()->getTable();
        foreach (['contact_id' => Contact::class, 'company_id' => Company::class] as $foreign => $model) {
            $query->where(fn ($q) => $q->whereNull($table.'.'.$foreign)->orWhereIn($table.'.'.$foreign, CoreAccess::identities($user, $model)->select('id')));
        }
        $query->where(fn ($q) => $q->whereNull($table.'.lead_id')->orWhereIn($table.'.lead_id', CoreAccess::leads($user)->select('id')));
        // Optional business links need an owning-module access adapter before they can be used.
        $query->whereNull($table.'.related_module')->whereNull($table.'.related_type')->whereNull($table.'.related_id');

        return $query;
    }

    public static function view($actor, SignatureRequest $record): User
    {
        $user = self::user($actor);
        abort_unless(self::requests($user)->whereKey($record->getKey())->exists(), 403);
        self::parent($user, $record->contact_id, $record->company_id, $record->lead_id);

        return $user;
    }

    public static function action($actor, SignatureRequest $record, string $ability): User
    {
        return self::authorize($actor, $ability, $record);
    }

    public static function identity($actor, string $type, int $id): Contact|Company
    {
        $user = self::user($actor);
        abort_unless(self::available($user), 403);
        $model = match ($type) {
            'contacts', 'contact', Contact::class => Contact::class,
            'companies', 'company', Company::class => Company::class,
            default => abort(422, __('Invalid client type.')),
        };
        $identity = CoreAccess::identities($user, $model)->findOrFail($id);
        Gate::forUser($user)->authorize('view', $identity);

        return $identity;
    }

    /** @return array{contact:?Contact,company:?Company,lead:?Lead} */
    public static function parent($actor, ?int $contactId = null, ?int $companyId = null, ?int $leadId = null): array
    {
        $user = self::user($actor);
        $lead = null;
        if ($leadId !== null) {
            $lead = Lead::whereIn('id', CoreAccess::leads($user)->select('id'))->findOrFail($leadId);
            Gate::forUser($user)->authorize('view', $lead);
            abort_if($contactId !== null && $lead->contact_id !== $contactId, 422, __('The contact does not match the opportunity.'));
            abort_if($companyId !== null && $lead->company_id !== $companyId, 422, __('The company does not match the opportunity.'));
            $contactId ??= $lead->contact_id;
            $companyId ??= $lead->company_id;
        }
        $contact = $contactId === null ? null : self::identity($user, 'contacts', $contactId);
        $company = $companyId === null ? null : self::identity($user, 'companies', $companyId);

        if (($contact !== null && ! $contact instanceof Contact) || ($company !== null && ! $company instanceof Company)) {
            throw new \LogicException('The resolved parent has an unexpected identity type.');
        }

        return compact('contact', 'company', 'lead');
    }

    /** Recovery-only CLI access: disabling Signatures does not delete retained exports. */
    public static function retainedExport($actor, SignatureRequest $record): User
    {
        abort_unless(app()->runningInConsole(), 403);
        $user = self::user($actor, false);
        abort_unless($user->hasRole('Administrator') && $user->can('signatures.evidence.export'), 403);
        abort_unless(self::parentsScope(SignatureRequest::query(), $user)->whereKey($record->getKey())->exists(), 403);
        // Check the existing policies directly; only this module's enablement is bypassed.
        foreach (['contact_id' => Contact::class, 'company_id' => Company::class, 'lead_id' => Lead::class] as $foreign => $model) {
            if ($record->getAttribute($foreign) !== null) {
                Gate::forUser($user)->authorize('view', $model::findOrFail($record->getAttribute($foreign)));
            }
        }

        return $user;
    }
}
