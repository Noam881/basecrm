<?php

namespace Tests\Support;

use Illuminate\Config\Repository;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;

/** In-memory native file services only. Never boots providers, dotenv, HTTP, mail or SQL. */
final class EncryptedIntakeFixture
{
    public static function application(string $root): Application
    {
        foreach ([$root, $root.'/public', $root.'/storage', $root.'/storage/framework', $root.'/storage/app', $root.'/storage/app/public', $root.'/retained'] as $directory) {
            if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
                throw new \RuntimeException('Fictional intake directory unavailable.');
            }
            chmod($directory, 0700);
        }
        $app = new Application($root);
        $app->useStoragePath($root.'/storage');
        $app->instance('config', new Repository(['app' => ['locale' => 'en'], 'filesystems' => ['default' => 'local', 'disks' => ['local' => [
            'driver' => 'local', 'root' => $root.'/retained', 'throw' => true,
        ]]]]));
        $app->instance('events', new Dispatcher($app));
        $app->instance('translator', new Translator(new ArrayLoader, 'en'));
        $app->instance('validator', new Factory($app['translator'], $app));
        $app->instance('encrypter', new Encrypter(str_repeat('f', 32), 'AES-256-CBC'));
        $app->singleton('filesystem', static fn ($app) => new FilesystemManager($app));
        $app->bind('db', static fn () => throw new \RuntimeException('SQL is forbidden in encrypted intake unit fixtures.'));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        return $app;
    }
}
