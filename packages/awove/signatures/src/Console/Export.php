<?php

namespace Awove\Signatures\Console;

use Awove\Signatures\Access;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\Exports;
use Illuminate\Console\Command;

class Export extends Command
{
    protected $signature = 'signatures:export {request} {directory : A new private output directory outside public storage} {--actor= : Existing active Administrator email}';

    protected $description = 'Recover retained completed evidence with an authorized admin even when Signatures is disabled';

    public function handle(): int
    {
        $path = (string) $this->argument('directory');
        $user = config('auth.providers.users.model')::where('email', $this->option('actor'))->first();
        $r = SignatureRequest::findOrFail($this->argument('request'));
        Access::retainedExport($user, $r);
        abort_unless($r->status === 'completed', 409);
        $parent = str_starts_with($path, '/') && ! str_contains($path, "\0") ? realpath(dirname($path)) : false;
        if (! $parent || file_exists($path) || is_link($path)) {
            $this->error('Choose a new absolute output directory outside the web root.');

            return self::FAILURE;
        }
        try {
            Artifacts::assertPrivateLocalPath($path);
        } catch (\RuntimeException) {
            $this->error('Choose a new private output directory outside the web root and public storage.');

            return self::FAILURE;
        }
        $files = app(Exports::class)->entries($user, $r, true);
        $mask = umask(0077);
        try {
            if (! mkdir($path, 0700)) {
                throw new \RuntimeException;
            }
            foreach ($files as $name => $bytes) {
                Access::retainedExport($user->fresh(), $r->fresh());
                if (file_put_contents($path.'/'.$name, $bytes, LOCK_EX) !== strlen($bytes)) {
                    throw new \RuntimeException;
                }
                chmod($path.'/'.$name, 0600);
            }
            $this->info('Private evidence export written. Verify it with an independently trusted public fingerprint.');

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Export failed; inspect the private output directory before retrying.');

            return self::FAILURE;
        } finally {
            umask($mask);
        }
    }
}
