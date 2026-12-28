<?php

use App\Events\ListItemMutated;
use App\Models\Item;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\Passport;
use Tests\Support\AlexaRequestFactory;

beforeEach(function () {
    config(['alexa.application_id' => AlexaRequestFactory::APPLICATION_ID]);
    Cache::flush();
    Event::fake([ListItemMutated::class]);
    AlexaRequestFactory::fakeCertificateChain();
});

function removeItemFor(User $user, string $product, int $quantity = 1): Item
{
    return Item::create([
        'product' => $product,
        'quantity' => $quantity,
        'user_id' => $user->id,
        'finish' => false,
        'source' => 'web',
    ]);
}

it('soft deletes an active item belonging to the token owner, broadcasts deleted and confirms by voice', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $item = removeItemFor($owner, 'ARROZ', 2);

    $payload = AlexaRequestFactory::intentPayload('RemoverItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false);

    expect((string) $response->json('response.outputSpeech.ssml'))
        ->toContain('Removi')
        ->toContain('ARROZ');

    $item->refresh();

    expect($item->trashed())->toBeTrue()
        ->and($item->deleted_at)->not->toBeNull()
        ->and(Item::whereUserId($owner->id)->count())->toBe(0)
        ->and(Item::withTrashed()->whereUserId($owner->id)->count())->toBe(1);

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item, $owner, $other) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'ARROZ'
            && $event->quantity === 2
            && $event->finish === false
            && $event->action === 'deleted'
            && $event->userId === $owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$owner->id
            && $channel->name !== 'private-list.'.$other->id;
    });
});

it('responds not found without mutating when the item does not exist', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    removeItemFor($other, 'ARROZ', 3);

    $payload = AlexaRequestFactory::intentPayload('RemoverItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', false);

    expect((string) $response->json('response.outputSpeech.ssml'))
        ->toContain('Não encontrei')
        ->toContain('arroz')
        ->and(Item::whereUserId($owner->id)->count())->toBe(0)
        ->and(Item::whereUserId($other->id)->count())->toBe(1);

    Event::assertNotDispatched(ListItemMutated::class);
});

it('treats an item present only in the trash as not found without mutating', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $deleted = removeItemFor($owner, 'ARROZ', 2);
    $deleted->delete();
    $deletedAt = $deleted->deleted_at;

    $payload = AlexaRequestFactory::intentPayload('RemoverItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    expect((string) $response->json('response.outputSpeech.ssml'))->toContain('Não encontrei');

    $deleted->refresh();

    expect($deleted->deleted_at->equalTo($deletedAt))->toBeTrue()
        ->and(Item::withTrashed()->whereUserId($owner->id)->count())->toBe(1);

    Event::assertNotDispatched(ListItemMutated::class);
});

it('does not remove an item owned by another user', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $otherItem = removeItemFor($other, 'ARROZ', 5);

    $payload = AlexaRequestFactory::intentPayload('RemoverItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    $otherItem->refresh();

    expect($otherItem->trashed())->toBeFalse()
        ->and($otherItem->quantity)->toBe(5)
        ->and((string) $response->json('response.outputSpeech.ssml'))->toContain('Não encontrei');

    Event::assertNotDispatched(ListItemMutated::class);
});
