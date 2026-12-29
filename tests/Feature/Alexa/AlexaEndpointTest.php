<?php

use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;
use Tests\Support\AlexaRequestFactory;

beforeEach(function () {
    config(['alexa.application_id' => AlexaRequestFactory::APPLICATION_ID]);
    Cache::flush();
    AlexaRequestFactory::fakeCertificateChain();
});

it('returns a LinkAccount card without mutating items when accessToken is missing', function () {
    $user = User::factory()->create();
    $payload = AlexaRequestFactory::payload([
        'request' => [
            'type' => 'IntentRequest',
            'intent' => ['name' => 'AdicionarItemIntent', 'slots' => []],
        ],
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.card.type', 'LinkAccount')
        ->assertJsonPath('response.shouldEndSession', true);

    expect($response->json('response.outputSpeech.ssml'))->toContain('vincular sua conta')
        ->and(Item::whereUserId($user->id)->count())->toBe(0);
});

it('returns 401 without an Alexa envelope for an invalid access token', function () {
    $user = User::factory()->create();
    $payload = AlexaRequestFactory::payload([
        'context' => ['System' => ['user' => ['accessToken' => 'token-invalido']]],
        'request' => [
            'type' => 'IntentRequest',
            'intent' => ['name' => 'ListarItensIntent', 'slots' => []],
        ],
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertStatus(401)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');

    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('returns 403 without an Alexa envelope when a read-only token tries a mutation intent', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    $payload = AlexaRequestFactory::payload([
        'context' => ['System' => ['user' => ['accessToken' => 'token-read-only']]],
        'request' => [
            'type' => 'IntentRequest',
            'intent' => [
                'name' => 'AdicionarItemIntent',
                'slots' => [
                    'item' => ['name' => 'item', 'value' => 'arroz', 'confirmationStatus' => 'NONE'],
                ],
            ],
        ],
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertStatus(403)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');

    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('responds to a LaunchRequest with the short welcome and reprompt', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    $payload = AlexaRequestFactory::payload([
        'context' => ['System' => ['user' => ['accessToken' => 'token-valid']]],
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false)
        ->assertJsonPath('response.reprompt.outputSpeech.ssml', '<speak>Pode falar o item.</speak>');

    $speech = (string) $response->json('response.outputSpeech.ssml');

    expect($speech)->toContain('Despensa certa')
        ->and($speech)->not->toContain('Olá')
        ->and($speech)->not->toContain('lista de compras');
});

it('returns 200 without outputSpeech and without error log for SessionEndedRequest', function () {
    Log::spy();

    $payload = AlexaRequestFactory::payload([
        'request' => ['type' => 'SessionEndedRequest', 'reason' => 'USER_INITIATED'],
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', true)
        ->assertJsonMissingPath('response.outputSpeech');

    Log::shouldNotHaveReceived('error');
});

it('responds in Portuguese to Help, Stop, Cancel and Fallback intents', function (string $intent, string $expectedText, bool $shouldEndSession) {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    $payload = AlexaRequestFactory::payload([
        'context' => ['System' => ['user' => ['accessToken' => 'token-valid']]],
        'request' => [
            'type' => 'IntentRequest',
            'intent' => ['name' => $intent, 'slots' => []],
        ],
    ]);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', $shouldEndSession);

    expect((string) $response->json('response.outputSpeech.ssml'))->toContain($expectedText);
})->with([
    'help' => ['AMAZON.HelpIntent', 'adicione', false],
    'stop' => ['AMAZON.StopIntent', 'Até logo', true],
    'cancel' => ['AMAZON.CancelIntent', 'Até logo', true],
    'fallback' => ['AMAZON.FallbackIntent', 'Não entendi', false],
]);
