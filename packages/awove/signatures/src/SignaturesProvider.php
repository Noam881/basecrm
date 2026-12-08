<?php

namespace Awove\Signatures;

use Awove\Core\Modules;
use Awove\Signatures\Contracts\SmsGateway;
use Awove\Signatures\Providers\UnavailableSms;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class SignaturesProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/signatures.php', 'signatures');
        $this->app->bindIf(SmsGateway::class, UnavailableSms::class);
    }

    public function boot(Modules $modules): void
    {
        $modules->register(new SignaturesModule);
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'signatures');
        if ($this->app->runningInConsole()) {
            $this->commands([Console\GenerateKey::class, Console\PdfPreflight::class, Console\VerifyExport::class, Console\Maintain::class, Console\Export::class, Console\InvalidateRestoredAccess::class]);
        }
        $this->app->afterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('signatures:maintain')->everyMinute()->withoutOverlapping());
        $this->loadJsonTranslationsFrom(__DIR__.'/../resources/lang/backend');
        foreach (['web.php', 'signing.php'] as $file) {
            if (is_file(__DIR__.'/../routes/'.$file)) {
                $this->loadRoutesFrom(__DIR__.'/../routes/'.$file);
            }
        }
    }
}
