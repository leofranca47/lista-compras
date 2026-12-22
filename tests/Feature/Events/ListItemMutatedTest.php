<?php

use App\Events\ListItemMutated;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

it('broadcasts the CT-02 payload on the private channel of the owner', function () {
    $event = new ListItemMutated(
        id: 10,
        product: 'ARROZ',
        quantity: 2,
        finish: false,
        action: 'created',
        userId: 7,
    );

    expect($event)->toBeInstanceOf(ShouldBroadcast::class)
        ->and($event->broadcastOn())->toBeInstanceOf(PrivateChannel::class)
        ->and($event->broadcastOn()->name)->toBe('private-list.7')
        ->and($event->id)->toBe(10)
        ->and($event->product)->toBe('ARROZ')
        ->and($event->quantity)->toBe(2)
        ->and($event->finish)->toBeFalse()
        ->and($event->action)->toBe('created')
        ->and($event->userId)->toBe(7);
});
