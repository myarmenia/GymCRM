<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class VisitorServiceSessionExpired implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public int $sellerId,
        public int $serviceUseId,
        public string $personName,
        public string $serviceName,
        public string $expiresAt,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.' . $this->sellerId)];
    }

    public function broadcastAs(): string
    {
        return 'visitor.service.session.expired';
    }

    public function broadcastWith(): array
    {
        return [
            'seller_id' => $this->sellerId,
            'service_use_id' => $this->serviceUseId,
            'person_name' => $this->personName,
            'service_name' => $this->serviceName,
            'expires_at' => $this->expiresAt,
        ];
    }
}

