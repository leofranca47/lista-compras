<?php

use App\Events\ListItemMutated;
use App\Models\Item;
use App\Models\User;
use App\Services\Items\UpsertItem;
use Illuminate\Support\Facades\Event;

it('creates a new item with normalized product and voice metadata', function () {
    Event::fake([ListItemMutated::class]);

    $user = User::factory()->create();

    $result = app(UpsertItem::class)->handle(
        user: $user,
        product: '  arroz ',
        quantity: 2,
        source: 'alexa',
        originalText: 'arroz',
    );

    $item = $result['item'];

    expect($result['isNew'])->toBeTrue()
        ->and($item)->toBeInstanceOf(Item::class)
        ->and($item->product)->toBe('ARROZ')
        ->and($item->quantity)->toBe(2)
        ->and($item->user_id)->toBe($user->id)
        ->and($item->source)->toBe('alexa')
        ->and($item->original_text)->toBe('arroz');

    Event::assertNotDispatched(ListItemMutated::class);
});

it('defaults source to web when metadata is not provided', function () {
    $user = User::factory()->create();

    $result = app(UpsertItem::class)->handle(
        user: $user,
        product: 'leite',
        quantity: 1,
    );

    expect($result['item']->source)->toBe('web')
        ->and($result['item']->original_text)->toBeNull();
});

it('merges quantity into an existing item while preserving its original metadata', function () {
    $user = User::factory()->create();

    $existing = Item::create([
        'product' => 'ARROZ',
        'quantity' => 1,
        'user_id' => $user->id,
        'finish' => false,
        'source' => 'web',
        'original_text' => 'arroz original',
    ]);

    $result = app(UpsertItem::class)->handle(
        user: $user,
        product: 'arroz',
        quantity: 2,
        source: 'alexa',
        originalText: 'arroz falado',
    );

    $item = $result['item'];

    expect($result['isNew'])->toBeFalse()
        ->and($item->id)->toBe($existing->id)
        ->and($item->quantity)->toBe(3)
        ->and($item->source)->toBe('web')
        ->and($item->original_text)->toBe('arroz original')
        ->and(Item::whereUserId($user->id)->count())->toBe(1);
});

it('keeps items isolated per user for the same normalized product', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $ownerResult = app(UpsertItem::class)->handle($owner, 'cafe', 2, 'alexa', 'cafe');
    $otherResult = app(UpsertItem::class)->handle($other, 'cafe', 5, 'alexa', 'cafe');

    expect($ownerResult['item']->id)->not->toBe($otherResult['item']->id)
        ->and($ownerResult['item']->quantity)->toBe(2)
        ->and($otherResult['item']->quantity)->toBe(5)
        ->and(Item::whereUserId($owner->id)->count())->toBe(1)
        ->and(Item::whereUserId($other->id)->count())->toBe(1);
});
