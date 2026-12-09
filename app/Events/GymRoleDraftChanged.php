<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class GymRoleDraftChanged implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly string $gymUuid) {}
}
