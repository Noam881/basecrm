<?php

namespace Awove\Vault\Imports;

use Awove\Vault\Unlocks;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/** One actual HTTP operation cannot inherit a later unlock issued to the same session. */
final readonly class ImportWindow
{
    private const ATTRIBUTE = '_vault_monday_import_window';

    private function __construct(private string $actor, private string $session, private string $grant, private string $fingerprint,
        private string $issued, private string $expires, public CarbonImmutable $expiresAt) {}

    public static function require(Request $request): self
    {
        $proof = app(Unlocks::class)->importGrantSnapshot($request);
        $existing = $request->attributes->get(self::ATTRIBUTE);
        if ($existing === null) {
            $existing = new self($proof['actor'], $proof['session'], $proof['grant'], $proof['fingerprint'], $proof['issued'], $proof['expires'], CarbonImmutable::parse($proof['expires']));
            $request->attributes->set(self::ATTRIBUTE, $existing);
        }
        abort_unless($existing instanceof self && $existing->actor === $proof['actor'] && hash_equals($existing->session, $proof['session'])
            && $existing->grant === $proof['grant'] && hash_equals($existing->fingerprint, $proof['fingerprint'])
            && $existing->issued === $proof['issued'] && $existing->expires === $proof['expires'] && $existing->expiresAt->isFuture(), 423);

        return $existing;
    }
}
