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

function removeSpeechText($response): string
{
    return html_entity_decode(strip_tags((string) $response->json('response.outputSpeech.ssml')), ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function removeItemPayload(string $text): array
{
    return AlexaRequestFactory::intentPayload('RemoverItemIntent', [
        'item' => AlexaRequestFactory::slot('item', $text),
    ]);
}

it('soft deletes an active item, broadcasts deleted and confirms by voice ending the session', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $item = removeItemFor($owner, 'LEITE', 2);

    $payload = removeItemPayload('leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', true);

    expect(removeSpeechText($response))->toBe('Removi leite da lista.');

    $item->refresh();

    expect($item->trashed())->toBeTrue()
        ->and($item->deleted_at)->not->toBeNull()
        ->and(Item::whereUserId($owner->id)->count())->toBe(0)
        ->and(Item::withTrashed()->whereUserId($owner->id)->count())->toBe(1);

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item, $owner, $other) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'LEITE'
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

    removeItemFor($other, 'LEITE', 3);

    $payload = removeItemPayload('leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(removeSpeechText($response))->toBe('Leite não estava na lista.')
        ->and(Item::whereUserId($owner->id)->count())->toBe(0)
        ->and(Item::whereUserId($other->id)->count())->toBe(1);

    Event::assertNotDispatched(ListItemMutated::class);
});

it('removes multiple items in a single command in canonical order', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $bread = removeItemFor($owner, 'PÃO', 1);
    $milk = removeItemFor($owner, 'LEITE', 2);

    $payload = removeItemPayload('pão e leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(removeSpeechText($response))->toBe('Removi pão e leite da lista.');

    expect($bread->refresh()->trashed())->toBeTrue()
        ->and($milk->refresh()->trashed())->toBeTrue()
        ->and(Item::whereUserId($owner->id)->count())->toBe(0);

    Event::assertDispatchedTimes(ListItemMutated::class, 2);
    Event::assertDispatched(ListItemMutated::class, fn (ListItemMutated $event) => $event->id === $bread->id
        && $event->action === 'deleted'
        && $event->userId === $owner->id);
    Event::assertDispatched(ListItemMutated::class, fn (ListItemMutated $event) => $event->id === $milk->id
        && $event->action === 'deleted'
        && $event->userId === $owner->id);
});

it('groups missing items without mutating anything', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = removeItemPayload('arroz e leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(removeSpeechText($response))->toBe('Arroz e leite não estavam na lista.')
        ->and(Item::whereUserId($owner->id)->count())->toBe(0);

    Event::assertNotDispatched(ListItemMutated::class);
});

it('reports removed items first and missing items grouped', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $bread = removeItemFor($owner, 'PÃO', 1);

    $payload = removeItemPayload('pão, arroz e leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(removeSpeechText($response))->toBe('Removi pão da lista. Arroz e leite não estavam na lista.');

    expect($bread->refresh()->trashed())->toBeTrue();
    Event::assertDispatchedTimes(ListItemMutated::class, 1);
});

it('treats an item present only in the trash as not found without mutating', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $deleted = removeItemFor($owner, 'ARROZ', 2);
    $deleted->delete();
    $deletedAt = $deleted->deleted_at;

    $payload = removeItemPayload('arroz');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(removeSpeechText($response))->toBe('Arroz não estava na lista.');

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

    $payload = removeItemPayload('arroz');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    $otherItem->refresh();

    expect($otherItem->trashed())->toBeFalse()
        ->and($otherItem->quantity)->toBe(5)
        ->and(removeSpeechText($response))->toBe('Arroz não estava na lista.');

    Event::assertNotDispatched(ListItemMutated::class);
});

it('asks for the item again when the required item slot is missing', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('RemoverItemIntent', []);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', false)
        ->assertJsonStructure(['response' => ['reprompt' => ['outputSpeech' => ['ssml']]]]);

    expect((string) $response->json('response.outputSpeech.ssml'))->toContain('Qual item')
        ->and(Item::whereUserId($owner->id)->count())->toBe(0);

    Event::assertNotDispatched(ListItemMutated::class);
});

it('treats a separators-only slot as missing without mutations', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = removeItemPayload(', , e');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', false)
        ->assertJsonStructure(['response' => ['reprompt' => ['outputSpeech' => ['ssml']]]]);

    expect((string) $response->json('response.outputSpeech.ssml'))->toContain('Qual item')
        ->and(Item::whereUserId($owner->id)->count())->toBe(0);

    Event::assertNotDispatched(ListItemMutated::class);
});
