<?php

namespace Awove\Signatures\Jobs;

use Awove\Signatures\Services\Finalization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class AdvanceRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public readonly string $requestId) {}

    public function handle(Finalization $finalization): void
    {
        $finalization->advance($this->requestId);
    }
}
