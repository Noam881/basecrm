<?php

namespace Awove\Vault;

use Awove\Core\Modules;
use Awove\Vault\Http\NoStore;
use Awove\Vault\Imports\Board\Registration;
use Awove\Vault\Imports\Board\Sources;
use Awove\Vault\Imports\MondayActivityCatalog;
use Awove\Vault\Imports\MondayActivityCustody;
use Awove\Vault\Imports\MondayActivityRegistration;
use Awove\Vault\Imports\MondaySourceFailure;
use Awove\Vault\Imports\SourceEventReviews;
use Awove\Vault\Imports\SourceEventSources;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Events\Logout;
use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class VaultProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vault.php', 'vault');
        $this->app->singleton(Sources::class);
        $this->app->singleton(SourceEventSources::class);
        $this->app->singleton(SourceEventReviews::class);
        $this->app->singleton(MondayActivityCatalog::class);
        $this->app->singleton(MondayActivityCustody::class);
    }

    public function boot(): void
    {
        $this->app->make(Modules::class)->register(new VaultModule);
        MondayActivityRegistration::register();
        Registration::register();
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        TrimStrings::skipWhen(fn (Request $request) => $request->is('vault', 'vault/*'));
        ConvertEmptyStringsToNull::skipWhen(fn (Request $request) => $request->is('vault', 'vault/*'));
        $handler = $this->app->make(ExceptionHandler::class);
        // Debug exception pages and error reporters must never receive Vault values.
        $handler->reportable(function (\Throwable $error) {
            return request()->is('vault', 'vault/*') ? false : null;
        });
        $handler->renderable(function (\Throwable $error, Request $request) {
            if (! $request->is('vault', 'vault/*')) {
                return null;
            }
            if ($error instanceof AuthenticationException && ! $request->is('vault/api/*')) {
                return NoStore::headers(redirect()->guest(route('login')), $request);
            }
            $status = match (true) {
                $error instanceof ValidationException => 422,
                $error instanceof AuthenticationException => 401,
                $error instanceof AuthorizationException => 403,
                $error instanceof HttpExceptionInterface => $error->getStatusCode(),
                default => 500,
            };
            $message = match ($status) {
                401 => 'Sign in to the CRM to continue.',
                403, 404 => 'Vault action unavailable.',
                409 => 'Vault changed. Reload before saving.',
                422 => 'Check the vault form.',
                423 => 'Vault is locked. Unlock it and try again.',
                429 => 'Vault request rate limit reached.',
                default => 'Unable to complete the vault request.',
            };
            $body = ['message' => (string) __($message)];
            if ($error instanceof MondaySourceFailure) {
                $body = ['message' => (string) __('The source import could not be completed. Retry the retained request after reviewing the issue.'),
                    'import_error' => ['phase' => $error->phase, 'category' => $error->category]];
            }
            if ($error instanceof ValidationException) {
                $body['errors'] = $error->errors();
            }

            $response = response()->json($body, $status);
            if ($status === 429 && $error instanceof HttpExceptionInterface) {
                $retryAfter = $error->getHeaders()['Retry-After'] ?? null;
                if ((is_int($retryAfter) || is_string($retryAfter)) && preg_match('/^[1-9][0-9]{0,2}$/D', (string) $retryAfter) === 1 && (int) $retryAfter <= 900) {
                    $response->headers->set('Retry-After', (string) $retryAfter);
                }
            }

            return NoStore::headers($response, $request);
        });
        Event::listen(Logout::class, RevokeSessionUnlocks::class);
        AuthorizationRevocations::register();
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/../routes/data.php');
        if ($this->app->runningInConsole()) {
            $classes = array_map(fn ($path) => __NAMESPACE__.'\\Console\\'.basename($path, '.php'), glob(__DIR__.'/Console/*.php') ?: []);
            $this->commands(array_values(array_filter($classes, fn ($class) => is_subclass_of($class, Command::class) && ! (new \ReflectionClass($class))->isAbstract())));
        }
    }
}
