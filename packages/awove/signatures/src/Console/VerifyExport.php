<?php

namespace Awove\Signatures\Console;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class VerifyExport extends Command
{
    protected $signature = 'signatures:verify-export {directory : Unpacked export directory} {--fingerprint=* : Independently trusted current or historical public-key SHA-256 fingerprint}';

    protected $description = 'Verify an exported signature manifest, every file and individual acceptance without using private keys';

    public function handle(): int
    {
        if (! $this->option('fingerprint')) {
            $this->error('Supply at least one independently trusted public fingerprint.');

            return self::FAILURE;
        }
        $process = new Process([PHP_BINARY, __DIR__.'/../../tools/verify-export.php', $this->argument('directory'), ...$this->option('fingerprint')], timeout: 60);
        $process->run();
        $this->output->write($process->getOutput());
        if (! $process->isSuccessful()) {
            $this->error(trim($process->getErrorOutput()));
        }

        return $process->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }
}
