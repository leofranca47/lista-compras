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

function speechText($response): string
{
    return html_entity_decode(strip_tags((string) $response->json('response.outputSpeech.ssml')), ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function addItemPayload(string $text): array
{
    return AlexaRequestFactory::intentPayload('AdicionarItemIntent', [
        'item' => AlexaRequestFactory::slot('item', $text),
    ]);
}

it('adds a single new item without spoken quantity and ends the session', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = addItemPayload('leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', true);

    expect(speechText($response))->toBe('Adicionei leite à lista.');

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('LEITE')
        ->and($item->quantity)->toBe(1)
        ->and($item->unit)->toBeNull()
        ->and($item->source)->toBe('alexa')
        ->and(Item::whereUserId($other->id)->count())->toBe(0);

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, function (ListItemMutated $event) use ($item, $owner, $other) {
        $channel = $event->broadcastOn();

        return $event->id === $item->id
            && $event->product === 'LEITE'
            && $event->quantity === 1
            && $event->finish === false
            && $event->action === 'updated'
            && $event->userId === $owner->id
            && $channel instanceof PrivateChannel
            && $channel->name === 'private-list.'.$owner->id
            && $channel->name !== 'private-list.'.$other->id;
    });
});

it('adds a single new item with extracted quantity and unit', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = addItemPayload('2 pacotes de arroz');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', true);

    expect(speechText($response))->toBe('Adicionei 2 pacotes de arroz à lista.');

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('ARROZ')
        ->and($item->quantity)->toBe(2)
        ->and($item->unit)->toBe('pacote')
        ->and($item->original_text)->toBe('2 pacotes de arroz');
});

it('extracts a spelled-out quantity and unit from the single slot', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = addItemPayload('três dúzias de ovo');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('OVO')
        ->and($item->quantity)->toBe(3)
        ->and($item->unit)->toBe('dúzia')
        ->and($item->original_text)->toBe('três dúzias de ovo');
});

it('normalizes the kg synonym from the single slot', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = addItemPayload('dois quilos de arroz');

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('ARROZ')
        ->and($item->quantity)->toBe(2)
        ->and($item->unit)->toBe('kg');
});

it('treats the remaining word as product when quantity and unit consume the whole text', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = addItemPayload('um pacote');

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

    $payload = addItemPayload('2,5 litros de leite');

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->product)->toBe('LEITE')
        ->and($item->quantity)->toBe(3)
        ->and($item->unit)->toBe('litro');
});

it('does not mutate when an existing item has the same quantity', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    Item::create([
        'product' => 'LEITE',
        'quantity' => 1,
        'user_id' => $owner->id,
        'finish' => false,
        'source' => 'web',
        'original_text' => 'leite',
    ]);

    $payload = addItemPayload('leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(speechText($response))->toBe('Leite já estava na lista.');

    $item = Item::whereUserId($owner->id)->firstOrFail();

    expect($item->quantity)->toBe(1)
        ->and(Item::whereUserId($owner->id)->count())->toBe(1);

    Event::assertNotDispatched(ListItemMutated::class);
});

it('does not clobber existing quantity when quantity is not spoken', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    Item::create([
        'product' => 'LEITE',
        'quantity' => 5,
        'user_id' => $owner->id,
        'finish' => false,
        'source' => 'web',
    ]);

    $payload = addItemPayload('leite');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    expect(speechText($response))->toBe('Leite já estava na lista.');

    expect(Item::whereUserId($owner->id)->firstOrFail()->quantity)->toBe(5);
    Event::assertNotDispatched(ListItemMutated::class);
});

it('replaces the quantity of an existing item when the spoken quantity differs', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $existing = Item::create([
        'product' => 'LEITE',
        'quantity' => 2,
        'user_id' => $owner->id,
        'finish' => false,
        'source' => 'web',
    ]);

    $payload = addItemPayload('5 leites');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(speechText($response))->toBe('Atualizei leite para 5.');

    $existing->refresh();

    expect($existing->quantity)->toBe(5)
        ->and(Item::whereUserId($owner->id)->count())->toBe(1);

    Event::assertDispatchedTimes(ListItemMutated::class, 1);
    Event::assertDispatched(ListItemMutated::class, fn (ListItemMutated $event) => $event->id === $existing->id
        && $event->quantity === 5
        && $event->action === 'updated'
        && $event->userId === $owner->id);
});

it('replaces the unit of an existing item when the spoken quantity differs', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $existing = Item::create([
        'product' => 'ARROZ',
        'quantity' => 1,
        'user_id' => $owner->id,
        'finish' => false,
        'source' => 'web',
        'unit' => null,
    ]);

    $payload = addItemPayload('2 kg de arroz');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    expect(speechText($response))->toBe('Atualizei arroz para 2.');

    $existing->refresh();

    expect($existing->quantity)->toBe(2)
        ->and($existing->unit)->toBe('kg');
});

it('adds multiple new items in a single command', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = addItemPayload('1 pão, 1 batata, 20 ovos');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(speechText($response))->toBe('Adicionei pão, batata e 20 ovos à lista.');

    $items = Item::whereUserId($owner->id)->orderBy('id')->get();

    expect($items)->toHaveCount(3)
        ->and($items[0]->product)->toBe('PÃO')
        ->and($items[0]->quantity)->toBe(1)
        ->and($items[1]->product)->toBe('BATATA')
        ->and($items[1]->quantity)->toBe(1)
        ->and($items[2]->product)->toBe('OVOS')
        ->and($items[2]->quantity)->toBe(20);

    Event::assertDispatchedTimes(ListItemMutated::class, 3);
});

it('adds mixed new and already existing items in canonical order', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    Item::create([
        'product' => 'PÃO',
        'quantity' => 1,
        'user_id' => $owner->id,
        'finish' => false,
        'source' => 'web',
    ]);

    $payload = addItemPayload('pão, batata e ovos');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(speechText($response))->toBe('Adicionei batata e ovos à lista. Pão já estava na lista.');

    expect(Item::whereUserId($owner->id)->count())->toBe(3);
    Event::assertDispatchedTimes(ListItemMutated::class, 2);
});

it('reports all existing items as already on the list without mutations', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    foreach (['PÃO', 'BATATA'] as $product) {
        Item::create([
            'product' => $product,
            'quantity' => 1,
            'user_id' => $owner->id,
            'finish' => false,
            'source' => 'web',
        ]);
    }

    $payload = addItemPayload('pão e batata');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(speechText($response))->toBe('Pão e batata já estavam na lista.');

    expect(Item::whereUserId($owner->id)->count())->toBe(2);
    Event::assertNotDispatched(ListItemMutated::class);
});

it('combines added, already existing and updated items in canonical order', function () {
    Event::fake([ListItemMutated::class]);

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    Item::create([
        'product' => 'PÃO',
        'quantity' => 1,
        'user_id' => $owner->id,
        'finish' => false,
        'source' => 'web',
    ]);

    $milk = Item::create([
        'product' => 'LEITE',
        'quantity' => 2,
        'user_id' => $owner->id,
        'finish' => false,
        'source' => 'web',
    ]);

    $payload = addItemPayload('arroz, pão e 5 leites');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', true);

    expect(speechText($response))->toBe('Adicionei arroz à lista. Pão já estava na lista. Atualizei leite para 5.');

    expect(Item::whereUserId($owner->id)->count())->toBe(3)
        ->and(Item::whereProduct('ARROZ')->whereUserId($owner->id)->firstOrFail()->quantity)->toBe(1)
        ->and(Item::whereProduct('PÃO')->whereUserId($owner->id)->firstOrFail()->quantity)->toBe(1)
        ->and($milk->refresh()->quantity)->toBe(5);

    Event::assertDispatchedTimes(ListItemMutated::class, 2);
});

it('asks for the item again when the required item slot is missing', function () {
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

it('treats a separators-only slot as missing without mutations', function () {
    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $payload = addItemPayload(', , e');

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

    $payload = addItemPayload('2 pacotes de arroz');

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    $otherItem->refresh();

    expect($otherItem->quantity)->toBe(5)
        ->and($otherItem->source)->toBe('web')
        ->and(Item::whereUserId($owner->id)->firstOrFail()->quantity)->toBe(2);
});
