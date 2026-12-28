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

function purchaseItemFor(User $user, string $product, int $quantity = 1, bool $finish = false): Item
{
    return Item::create([
        'product' => $product,
        'quantity' => $quantity,
        'user_id' => $user->id,
        'finish' => $finish,
        'source' => 'web',
    ]);
}

it('marks an active item as purchased, broadcasts toggled and confirms by voice', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $item = purchaseItemFor($owner, 'ARROZ', 2, false);

    $payload = AlexaRequestFactory::intentPayload('MarcarCompradoIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false);

    expect((string) $response->json('response.outputSpeech.ssml'))
        ->toContain('Marquei')
        ->toContain('ARROZ')
        ->toContain('comprado');

    $item->refresh();

    expect((bool) $item->finish)->toBeTrue();

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item, $owner, $other) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'ARROZ'
            && $event->quantity === 2
            && $event->finish === true
            && $event->action === 'toggled'
            && $event->userId === $owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$owner->id
            && $channel->name !== 'private-list.'.$other->id;
    });
});

it('is idempotent when the item is already purchased and informs its state without mutating', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $item = purchaseItemFor($owner, 'ARROZ', 2, true);
    $updatedAt = $item->updated_at;

    $payload = AlexaRequestFactory::intentPayload('MarcarCompradoIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    $speech = (string) $response->json('response.outputSpeech.ssml');

    expect($speech)->toContain('já está')
        ->and($speech)->toContain('comprado');

    $item->refresh();

    expect((bool) $item->finish)->toBeTrue()
        ->and($item->updated_at->equalTo($updatedAt))->toBeTrue();

    Event::assertNotDispatched(ListItemMutated::class);
});

it('responds not found without mutating when the item does not exist', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    purchaseItemFor($other, 'ARROZ', 3, false);

    $payload = AlexaRequestFactory::intentPayload('MarcarCompradoIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    expect((string) $response->json('response.outputSpeech.ssml'))
        ->toContain('Não encontrei')
        ->toContain('arroz')
        ->and(Item::whereUserId($owner->id)->count())->toBe(0)
        ->and((bool) Item::whereUserId($other->id)->firstOrFail()->finish)->toBeFalse();

    Event::assertNotDispatched(ListItemMutated::class);
});

it('treats an item present only in the trash as not found', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $deleted = purchaseItemFor($owner, 'ARROZ', 2, false);
    $deleted->delete();

    $payload = AlexaRequestFactory::intentPayload('MarcarCompradoIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    expect((string) $response->json('response.outputSpeech.ssml'))->toContain('Não encontrei');

    $trashed = Item::withTrashed()->findOrFail($deleted->id);

    expect((bool) $trashed->finish)->toBeFalse()
        ->and($trashed->trashed())->toBeTrue();

    Event::assertNotDispatched(ListItemMutated::class);
});
