<?php

use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Laravel\Passport\Passport;
use Tests\Support\AlexaRequestFactory;

beforeEach(function () {
    config(['alexa.application_id' => AlexaRequestFactory::APPLICATION_ID]);
    Cache::flush();
    AlexaRequestFactory::fakeCertificateChain();
});

function listItemFor(User $user, string $product, int $quantity = 1, bool $finish = false): Item
{
    return Item::create([
        'product' => $product,
        'quantity' => $quantity,
        'user_id' => $user->id,
        'finish' => $finish,
        'source' => 'web',
    ]);
}

function listSpeechText($response): string
{
    return html_entity_decode(strip_tags((string) $response->json('response.outputSpeech.ssml')), ENT_QUOTES | ENT_XML1, 'UTF-8');
}

it('lists only pending items and omits purchased ones', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    listItemFor($user, 'LEITE', 1, false);
    listItemFor($user, 'PÃO', 1, true);

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false);

    $speech = listSpeechText($response);

    expect($speech)->toContain('Leite')
        ->and($speech)->not->toContain('Pão');
});

it('lists at most 10 pending items with quantities and summarizes the remaining pending ones', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    for ($i = 1; $i <= 12; $i++) {
        listItemFor($user, sprintf('ITEM%02d', $i), $i, false);
    }

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false);

    $speech = listSpeechText($response);

    expect($speech)->toContain('e mais 2 itens');

    for ($i = 1; $i <= 10; $i++) {
        expect($speech)->toContain(sprintf('Item%02d', $i));
    }

    expect($speech)->not->toContain('Item11')
        ->and($speech)->not->toContain('Item12');
});

it('does not summarize purchased items in the remaining count', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    for ($i = 1; $i <= 10; $i++) {
        listItemFor($user, sprintf('PENDENTE%02d', $i), 1, false);
    }

    for ($i = 1; $i <= 5; $i++) {
        listItemFor($user, sprintf('CONCLUIDO%02d', $i), 1, true);
    }

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', false);

    $speech = listSpeechText($response);

    expect($speech)->not->toContain('e mais');

    for ($i = 1; $i <= 10; $i++) {
        expect($speech)->toContain(sprintf('Pendente%02d', $i));
    }

    for ($i = 1; $i <= 5; $i++) {
        expect($speech)->not->toContain(sprintf('Concluido%02d', $i));
    }
});

it('orders pending items by id asc and mentions quantities', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    listItemFor($user, 'ARROZ', 2, false);
    listItemFor($user, 'FEIJAO', 1, false);

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', false);

    $speech = listSpeechText($response);

    expect($speech)->toContain('2 Arroz')
        ->and($speech)->toContain('Feijao')
        ->and($speech)->not->toContain('e mais')
        ->and(strpos($speech, 'Arroz'))->toBeLessThan(strpos($speech, 'Feijao'));
});

it('lists only pending items belonging to the token owner', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read']);

    listItemFor($owner, 'ARROZ', 2, false);
    $deleted = listItemFor($owner, 'ARROZ DELETADO', 3, false);
    $deleted->delete();
    listItemFor($other, 'ITEM DE OUTRO', 4, false);

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', false);

    $speech = listSpeechText($response);

    expect($speech)->toContain('Arroz')
        ->and($speech)->not->toContain('Arroz deletado')
        ->and($speech)->not->toContain('Item de outro');
});

it('responds that the list is empty when there are no pending items', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    listItemFor($user, 'PÃO', 1, true);

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('response.shouldEndSession', false);

    expect(listSpeechText($response))->toBe('Sua lista está vazia.');
});
