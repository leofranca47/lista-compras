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

it('creates a new item for the token owner with voice metadata and confirmation speech', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
        'quantidade' => AlexaRequestFactory::slot('quantidade', '2'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false);

    $speech = (string) $response->json('response.outputSpeech.ssml');

    expect($speech)->toContain('arroz')
        ->and($speech)->toContain('2');

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('ARROZ')
        ->and($item->quantity)->toBe(2)
        ->and($item->source)->toBe('alexa')
        ->and($item->original_text)->toBe('arroz')
        ->and(Item::whereUserId($other->id)->count())->toBe(0);

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item, $owner, $other) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'ARROZ'
            && $event->quantity === 2
            && $event->finish === false
            && $event->action === 'updated'
            && $event->userId === $owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$owner->id
            && $channel->name !== 'private-list.'.$other->id;
    });
});

it('persists the unit slot on creation and includes the unit in the confirmation speech', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
        'quantidade' => AlexaRequestFactory::slot('quantidade', '2'),
        'unidade' => AlexaRequestFactory::slot('unidade', 'pacote'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    $speech = (string) $response->json('response.outputSpeech.ssml');
    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->unit)->toBe('pacote')
        ->and($speech)->toContain('arroz')
        ->and($speech)->toContain('2')
        ->and($speech)->toContain('pacotes')
        ->and($speech)->toContain('à sua lista');
});

it('persists a null unit when the unidade slot is absent', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
        'quantidade' => AlexaRequestFactory::slot('quantidade', '2'),
    ]);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    expect(Item::whereUserId($owner->id)->firstOrFail()->unit)->toBeNull();
});

it('preserves the original unit when merging into an existing item', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $existing = Item::create([
        'product' => 'ARROZ',
        'quantity' => 1,
        'user_id' => $owner->id,
        'finish' => false,
        'source' => 'alexa',
        'original_text' => 'arroz',
        'unit' => 'caixa',
    ]);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
        'quantidade' => AlexaRequestFactory::slot('quantidade', '2'),
        'unidade' => AlexaRequestFactory::slot('unidade', 'pacote'),
    ]);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $existing->refresh();

    expect($existing->quantity)->toBe(3)
        ->and($existing->unit)->toBe('caixa')
        ->and(Item::whereUserId($owner->id)->count())->toBe(1);
});

it('defaults quantity to 1 when the quantidade slot is absent', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'feijao'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    expect((string) $response->json('response.outputSpeech.ssml'))->toContain('1')
        ->and(Item::whereUserId($owner->id)->firstOrFail()->quantity)->toBe(1);
});

it('rounds a non-integer quantity to an integer greater than or equal to 1', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'leite'),
        'quantidade' => AlexaRequestFactory::slot('quantidade', '2.5'),
    ]);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->quantity)->toBeInt()
        ->and($item->quantity)->toBeGreaterThanOrEqual(1)
        ->and($item->quantity)->toBe(3);
});

it('merges quantity into an existing item without changing its original metadata', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $existing = Item::create([
        'product' => 'ARROZ',
        'quantity' => 1,
        'user_id' => $owner->id,
        'finish' => false,
        'source' => 'web',
        'original_text' => 'arroz cadastrado na web',
    ]);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
        'quantidade' => AlexaRequestFactory::slot('quantidade', '2'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    $existing->refresh();
    $speech = (string) $response->json('response.outputSpeech.ssml');

    expect($existing->quantity)->toBe(3)
        ->and($existing->source)->toBe('web')
        ->and($existing->original_text)->toBe('arroz cadastrado na web')
        ->and(Item::whereUserId($owner->id)->count())->toBe(1)
        ->and($speech)->toContain('já estava')
        ->and($speech)->toContain('2')
        ->and($speech)->toContain('3');

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($existing, $owner) {
        return $event->id === $existing->id
            && $event->product === 'ARROZ'
            && $event->quantity === 3
            && $event->finish === false
            && $event->action === 'updated'
            && $event->userId === $owner->id
            && $event->broadcastOn()->name === 'private-list.'.$owner->id;
    });
});

it('asks for the item again when the required item slot is missing', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'quantidade' => AlexaRequestFactory::slot('quantidade', '2'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', false)
        ->assertJsonStructure(['response' => ['reprompt' => ['outputSpeech' => ['ssml']]]]);

    expect((string) $response->json('response.outputSpeech.ssml'))->toContain('Qual item')
        ->and(Item::whereUserId($owner->id)->count())->toBe(0);

    Event::assertNotDispatched(ListItemMutated::class);
});

it('does not touch items owned by another user', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $otherItem = Item::create([
        'product' => 'ARROZ',
        'quantity' => 5,
        'user_id' => $other->id,
        'finish' => false,
        'source' => 'web',
        'original_text' => 'outro usuario',
    ]);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
        'quantidade' => AlexaRequestFactory::slot('quantidade', '2'),
    ]);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $otherItem->refresh();

    expect($otherItem->quantity)->toBe(5)
        ->and($otherItem->source)->toBe('web')
        ->and(Item::whereUserId($owner->id)->firstOrFail()->quantity)->toBe(2);
});
