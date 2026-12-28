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

it('creates a new item from a single digit slot with extracted quantity and unit', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', '2 pacotes de arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false);

    $speech = (string) $response->json('response.outputSpeech.ssml');

    expect($speech)->toContain('arroz')
        ->and($speech)->toContain('2')
        ->and($speech)->toContain('pacotes')
        ->and($speech)->toContain('à sua lista');

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('ARROZ')
        ->and($item->quantity)->toBe(2)
        ->and($item->unit)->toBe('pacote')
        ->and($item->source)->toBe('alexa')
        ->and($item->original_text)->toBe('2 pacotes de arroz')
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

it('extracts a spelled-out quantity and unit from the single slot', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'três dúzias de ovo'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('OVO')
        ->and($item->quantity)->toBe(3)
        ->and($item->unit)->toBe('dúzia')
        ->and($item->original_text)->toBe('três dúzias de ovo')
        ->and((string) $response->json('response.outputSpeech.ssml'))->toContain('dúzias');
});

it('normalizes the kg synonym from the single slot', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'dois quilos de arroz'),
    ]);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('ARROZ')
        ->and($item->quantity)->toBe(2)
        ->and($item->unit)->toBe('kg');
});

it('defaults quantity to 1 and unit to null when the slot has no quantity', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'arroz'),
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('ARROZ')
        ->and($item->quantity)->toBe(1)
        ->and($item->unit)->toBeNull()
        ->and($item->original_text)->toBe('arroz')
        ->and((string) $response->json('response.outputSpeech.ssml'))->toContain('1');
});

it('treats the remaining word as product when quantity and unit consume the whole text', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', 'um pacote'),
    ]);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('PACOTE')
        ->and($item->quantity)->toBe(1)
        ->and($item->unit)->toBeNull()
        ->and($item->original_text)->toBe('um pacote');
});

it('rounds a decimal quantity extracted from the single slot to an integer greater than or equal to 1', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', '2,5 litros de leite'),
    ]);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('LEITE')
        ->and($item->quantity)->toBe(3)
        ->and($item->unit)->toBe('litro');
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
        'item' => AlexaRequestFactory::slot('item', '2 pacotes de arroz'),
    ]);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $existing->refresh();

    expect($existing->quantity)->toBe(3)
        ->and($existing->unit)->toBe('caixa')
        ->and(Item::whereUserId($owner->id)->count())->toBe(1);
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
        'item' => AlexaRequestFactory::slot('item', '2 pacotes de arroz'),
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

    $payload = AlexaRequestFactory::intentPayload('AdicionarItemIntent', []);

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
        'item' => AlexaRequestFactory::slot('item', '2 pacotes de arroz'),
    ]);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $otherItem->refresh();

    expect($otherItem->quantity)->toBe(5)
        ->and($otherItem->source)->toBe('web')
        ->and(Item::whereUserId($owner->id)->firstOrFail()->quantity)->toBe(2);
});
