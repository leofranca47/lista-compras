<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class ListItemMutated implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(
        public ?int $id,
        public ?string $product,
        public ?int $quantity,
        public ?bool $finish,
        public string $action,
        public int $userId,
    ) {
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('list.'.$this->userId);
    }
}
