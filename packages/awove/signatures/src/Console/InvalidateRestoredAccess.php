<?php

namespace Awove\Signatures\Console;

use App\Models\User;
use Awove\Signatures\Services\RestoredAccess;
use Illuminate\Console\Command;

final class InvalidateRestoredAccess extends Command
{
    protected $signature = 'signatures:invalidate-restored-access {--confirm-installation= : Exact installation ID} {--actor= : Existing active verified Administrator email}';

    protected $description = 'Invalidate restored signing credentials while maintenance and worker pauses remain in place';

    public function handle(RestoredAccess $access): int
    {
        $installation = config('core.installation');
        $confirmation = $this->option('confirm-installation');
        if (! is_string($installation) || $installation === '' || ! is_string($confirmation) || ! hash_equals($installation, $confirmation)) {
            $this->error('Confirm the exact installation ID before invalidating restored access.');

            return self::FAILURE;
        }
        if (! app()->isDownForMaintenance()) {
            $this->error('Keep the application in maintenance mode and pause workers before invalidating restored access.');

            return self::FAILURE;
        }
        $actor = User::where('email', mb_strtolower(trim((string) $this->option('actor'))))->first();
        if (! $actor || ! $actor->active || ! $actor->hasVerifiedEmail() || ! $actor->hasRole('Administrator') || ! $actor->can('settings.manage') || ! $actor->can('signatures.settings')) {
            $this->error('An active verified Administrator with core settings and Signatures settings permissions is required.');

            return self::FAILURE;
        }
        try {
            $counts = $access->invalidate($actor->id);
        } catch (\Throwable) {
            $this->error('Access invalidation did not finish. Keep maintenance and workers paused; resolve the failure and rerun.');

            return self::FAILURE;
        }
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
        $this->info('Restored signing access invalidated. Review recovery checks before resuming the application and workers.');

        return self::SUCCESS;
    }
}
