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

it('lists at most 10 items with quantities and summarizes the remaining ones', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    for ($i = 1; $i <= 13; $i++) {
        listItemFor($user, sprintf('ITEM%02d', $i), $i);
    }

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false);

    $speech = (string) $response->json('response.outputSpeech.ssml');

    expect($speech)->toContain('e mais 3 itens');

    for ($i = 1; $i <= 10; $i++) {
        expect($speech)->toContain(sprintf('%d ITEM%02d', $i, $i));
    }

    expect($speech)->not->toContain('ITEM11')
        ->and($speech)->not->toContain('ITEM12')
        ->and($speech)->not->toContain('ITEM13');
});

it('orders items by finish asc and id asc', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    listItemFor($user, 'COMPRADO PRIMEIRO', 1, true);
    listItemFor($user, 'PENDENTE PRIMEIRO', 2, false);
    listItemFor($user, 'PENDENTE SEGUNDO', 3, false);
    listItemFor($user, 'COMPRADO SEGUNDO', 4, true);

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();
    $speech = (string) $response->json('response.outputSpeech.ssml');

    expect($speech)->toContain('PENDENTE PRIMEIRO')
        ->and($speech)->toContain('PENDENTE SEGUNDO')
        ->and($speech)->toContain('COMPRADO PRIMEIRO')
        ->and($speech)->toContain('COMPRADO SEGUNDO')
        ->and(strpos($speech, 'PENDENTE PRIMEIRO'))->toBeLessThan(strpos($speech, 'PENDENTE SEGUNDO'))
        ->and(strpos($speech, 'PENDENTE SEGUNDO'))->toBeLessThan(strpos($speech, 'COMPRADO PRIMEIRO'))
        ->and(strpos($speech, 'COMPRADO PRIMEIRO'))->toBeLessThan(strpos($speech, 'COMPRADO SEGUNDO'));
});

it('mentions all items without a summary when there are 10 or fewer', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    listItemFor($user, 'ARROZ', 2);
    listItemFor($user, 'FEIJAO', 1);

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();
    $speech = (string) $response->json('response.outputSpeech.ssml');

    expect($speech)->toContain('2 ARROZ')
        ->and($speech)->toContain('1 FEIJAO')
        ->and($speech)->not->toContain('e mais');
});

it('lists only active items belonging to the token owner', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Passport::actingAs($owner, ['lista:read']);

    listItemFor($owner, 'ARROZ', 2);
    $deleted = listItemFor($owner, 'ARROZ DELETADO', 3);
    $deleted->delete();
    listItemFor($other, 'ITEM DE OUTRO', 4);

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();
    $speech = (string) $response->json('response.outputSpeech.ssml');

    expect($speech)->toContain('ARROZ')
        ->and($speech)->not->toContain('ARROZ DELETADO')
        ->and($speech)->not->toContain('ITEM DE OUTRO');
});

it('responds that the list is empty when there are no active items', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent');

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk();

    expect((string) $response->json('response.outputSpeech.ssml'))->toContain('vazia');
});
