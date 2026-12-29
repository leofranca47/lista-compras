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

function markSpeechText($response): string
{
    return html_entity_decode(strip_tags((string) $response->json('response.outputSpeech.ssml')), ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function markItemPayload(string $text): array
{
    return AlexaRequestFactory::intentPayload('MarcarCompradoIntent', [
        'item' => AlexaRequestFactory::slot('item', $text),
    ]);
}

it('marks an active item as purchased, broadcasts toggled and confirms by voice ending the session', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $item = purchaseItemFor($owner, 'LEITE', 2, false);

    $payload = markItemPayload('leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', true);

    expect(markSpeechText($response))->toBe('Marquei leite como comprado.');

    $item->refresh();

    expect((bool) $item->finish)->toBeTrue();

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item, $owner, $other) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'LEITE'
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

    $payload = markItemPayload('arroz');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(markSpeechText($response))->toBe('Arroz já estava comprado.');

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

    $payload = markItemPayload('arroz');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(markSpeechText($response))->toBe('Arroz não estava na lista.')
        ->and(Item::whereUserId($owner->id)->count())->toBe(0)
        ->and((bool) Item::whereUserId($other->id)->firstOrFail()->finish)->toBeFalse();

    Event::assertNotDispatched(ListItemMutated::class);
});

it('marks multiple items and groups missing items in canonical order', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $bread = purchaseItemFor($owner, 'PÃO', 1, false);

    $payload = markItemPayload('pão e leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(markSpeechText($response))->toBe('Marquei pão como comprado. Leite não estava na lista.');

    expect((bool) $bread->refresh()->finish)->toBeTrue();
    Event::assertDispatchedTimes(ListItemMutated::class, 1);
});

it('marks pending items and reports already purchased items in their own sentence', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $bread = purchaseItemFor($owner, 'PÃO', 1, true);
    $breadUpdatedAt = $bread->updated_at;
    $milk = purchaseItemFor($owner, 'LEITE', 2, false);

    $payload = markItemPayload('pão e leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(markSpeechText($response))->toBe('Marquei leite como comprado. Pão já estava comprado.');

    expect((bool) $milk->refresh()->finish)->toBeTrue()
        ->and((bool) $bread->refresh()->finish)->toBeTrue()
        ->and($bread->updated_at->equalTo($breadUpdatedAt))->toBeTrue();

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, fn (ListItemMutated $event) => $event->id === $milk->id
        && $event->action === 'toggled'
        && $event->userId === $owner->id);
});

it('reports marked, missing and already purchased items in canonical order', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $bread = purchaseItemFor($owner, 'PÃO', 1, true);
    $milk = purchaseItemFor($owner, 'LEITE', 2, false);

    $payload = markItemPayload('pão, leite e arroz');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(markSpeechText($response))->toBe(
        'Marquei leite como comprado. Arroz não estava na lista. Pão já estava comprado.'
    );

    expect((bool) $milk->refresh()->finish)->toBeTrue()
        ->and((bool) $bread->refresh()->finish)->toBeTrue();
    Event::assertDispatchedTimes(ListItemMutated::class, 1);
});

it('treats an item present only in the trash as not found', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $deleted = purchaseItemFor($owner, 'ARROZ', 2, false);
    $deleted->delete();

    $payload = markItemPayload('arroz');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(markSpeechText($response))->toBe('Arroz não estava na lista.');

    $trashed = Item::withTrashed()->findOrFail($deleted->id);

    expect((bool) $trashed->finish)->toBeFalse()
        ->and($trashed->trashed())->toBeTrue();

    Event::assertNotDispatched(ListItemMutated::class);
});

it('asks for the item again when the required item slot is missing', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('MarcarCompradoIntent', []);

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

    $payload = markItemPayload(', , e');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', false)
        ->assertJsonStructure(['response' => ['reprompt' => ['outputSpeech' => ['ssml']]]]);

    expect((string) $response->json('response.outputSpeech.ssml'))->toContain('Qual item')
        ->and(Item::whereUserId($owner->id)->count())->toBe(0);

    Event::assertNotDispatched(ListItemMutated::class);
});
