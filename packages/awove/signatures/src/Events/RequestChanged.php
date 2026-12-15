<?php

namespace Awove\Signatures\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** Consumers must reauthorize and recheck module state; this event never moves Sales/Finance itself. */
final class RequestChanged implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly string $requestId, public readonly string $status) {}
}
