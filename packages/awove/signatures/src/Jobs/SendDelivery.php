<?php

namespace Awove\Signatures\Jobs;

use Awove\Signatures\Services\Deliveries;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Identifiers only: no bearer URL, OTP, customer body or document in persistent queue payloads. */
final class SendDelivery implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public readonly string $deliveryId) {}

    public function handle(Deliveries $deliveries): void
    {
        $deliveries->deliver($this->deliveryId);
    }
}
