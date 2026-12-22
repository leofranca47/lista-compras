<?php

use App\Events\ListItemMutated;
use App\Livewire\List\Index;
use App\Livewire\List\Trash;
use App\Models\Item;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->other = User::factory()->create();

    Auth::login($this->owner);
});

function createItemFor(User $user, array $attributes = []): Item
{
    return Item::create(array_merge([
        'product' => 'ARROZ',
        'quantity' => 2,
        'user_id' => $user->id,
        'finish' => false,
    ], $attributes));
}

it('broadcasts created payload on the owner private channel when saving a new item', function () {
    Event::fake([ListItemMutated::class]);

    Livewire::test(Index::class)
        ->set('item', 'arroz')
        ->set('quantity', 3)
        ->call('save');

    $stored = Item::whereUserId($this->owner->id)->firstOrFail();

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($stored) {
        $channel = $event->broadcastOn();

        return $event->id === $stored->id
            && $event->product === 'ARROZ'
            && $event->quantity === 3
            && $event->finish === false
            && $event->action === 'created'
            && $event->userId === $this->owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$this->owner->id
            && $channel->name !== 'private-list.'.$this->other->id;
    });
});

it('broadcasts updated payload when editing an existing item', function () {
    Event::fake([ListItemMutated::class]);

    $item = createItemFor($this->owner, ['product' => 'FEIJAO', 'quantity' => 2, 'finish' => true]);

    Livewire::test(Index::class)
        ->call('edit', $item)
        ->set('item', 'feijao preto')
        ->set('quantity', 5)
        ->call('save');

    $item->refresh();

    expect($item->product)->toBe('FEIJAO PRETO')
        ->and($item->quantity)->toBe(5)
        ->and((bool) $item->finish)->toBeFalse();

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'FEIJAO PRETO'
            && $event->quantity === 5
            && $event->finish === false
            && $event->action === 'updated'
            && $event->userId === $this->owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$this->owner->id;
    });
});

it('broadcasts updated payload when saving merges quantity into an existing product', function () {
    Event::fake([ListItemMutated::class]);

    $item = createItemFor($this->owner, ['product' => 'LEITE', 'quantity' => 2, 'finish' => false]);

    Livewire::test(Index::class)
        ->set('item', 'leite')
        ->set('quantity', 4)
        ->call('save');

    $item->refresh();

    expect($item->quantity)->toBe(6);

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'LEITE'
            && $event->quantity === 6
            && $event->finish === false
            && $event->action === 'updated'
            && $event->userId === $this->owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$this->owner->id;
    });
});

it('broadcasts toggled payload on the owner private channel', function () {
    Event::fake([ListItemMutated::class]);

    $item = createItemFor($this->owner, ['product' => 'CAFE', 'quantity' => 1, 'finish' => false]);

    Livewire::test(Index::class)
        ->call('toggle', $item);

    $item->refresh();

    expect((bool) $item->finish)->toBeTrue();

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'CAFE'
            && $event->quantity === 1
            && $event->finish === true
            && $event->action === 'toggled'
            && $event->userId === $this->owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$this->owner->id;
    });
});

it('broadcasts deleted payload on the owner private channel', function () {
    Event::fake([ListItemMutated::class]);

    $item = createItemFor($this->owner, ['product' => 'ACUCAR', 'quantity' => 2, 'finish' => false]);

    Livewire::test(Index::class)
        ->call('delete', $item);

    expect(Item::find($item->id))->toBeNull()
        ->and(Item::withTrashed()->find($item->id))->not->toBeNull();

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'ACUCAR'
            && $event->quantity === 2
            && $event->finish === false
            && $event->action === 'deleted'
            && $event->userId === $this->owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$this->owner->id;
    });
});

it('broadcasts cleared payloads for all owner items when clearing all and never for another user', function () {
    Event::fake([ListItemMutated::class]);

    $first = createItemFor($this->owner, ['product' => 'PAO', 'quantity' => 1, 'finish' => false]);
    $second = createItemFor($this->owner, ['product' => 'QUEIJO', 'quantity' => 2, 'finish' => false]);
    $otherItem = createItemFor($this->other, ['product' => 'PRESUNTO', 'quantity' => 3, 'finish' => false]);

    Livewire::test(Trash::class)
        ->call('clearAll');

    expect(Item::whereUserId($this->owner->id)->count())->toBe(0)
        ->and(Item::whereUserId($this->other->id)->count())->toBe(1);

    Event::assertDispatchedTimes(ListItemMutated::class, 2);

    $dispatchedIds = [];
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use (&$dispatchedIds, $first, $second, $otherItem) {
        $channel = $event->broadcastOn();

        expect($event->action)->toBe('cleared')
            ->and($event->userId)->toBe($this->owner->id)
            ->and($channel)->toBeInstanceOf(PrivateChannel::class)
            ->and($channel->name)->toBe('private-list.'.$this->owner->id)
            ->and($channel->name)->not->toBe('private-list.'.$this->other->id)
            ->and($event->id)->not->toBe($otherItem->id);

        $dispatchedIds[] = $event->id;

        return true;
    });

    expect($dispatchedIds)->toEqualCanonicalizing([$first->id, $second->id]);
});

it('broadcasts cleared payloads only for finished owner items when clearing selected', function () {
    Event::fake([ListItemMutated::class]);

    $finished = createItemFor($this->owner, ['product' => 'MANTEIGA', 'quantity' => 1, 'finish' => true]);
    $pending = createItemFor($this->owner, ['product' => 'OVOS', 'quantity' => 6, 'finish' => false]);
    $otherFinished = createItemFor($this->other, ['product' => 'CAFE', 'quantity' => 1, 'finish' => true]);

    Livewire::test(Trash::class)
        ->call('clearSelected');

    expect(Item::withTrashed()->find($finished->id)?->trashed())->toBeTrue()
        ->and(Item::find($pending->id))->not->toBeNull()
        ->and(Item::find($otherFinished->id))->not->toBeNull();

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($finished, $otherFinished) {
        $channel = $event->broadcastOn();

        return $event->id === $finished->id
            && $event->product === 'MANTEIGA'
            && $event->quantity === 1
            && $event->finish === true
            && $event->action === 'cleared'
            && $event->userId === $this->owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$this->owner->id
            && $event->id !== $otherFinished->id;
    });
});
