<?php

namespace App\Events;

class GymRolePublicationChanged
{
    public function __construct(public readonly string $gymUuid) {}
}
