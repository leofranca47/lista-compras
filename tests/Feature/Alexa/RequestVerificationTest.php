<?php

use App\Http\Middleware\VerifyAlexaRequest;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\Support\AlexaRequestFactory;

beforeEach(function () {
    config(['alexa.application_id' => AlexaRequestFactory::APPLICATION_ID]);
    Cache::flush();
    AlexaRequestFactory::fakeCertificateChain();

    Route::post('/_test/alexa-verification', function () {
        return response()->json(['ok' => true]);
    })->middleware(VerifyAlexaRequest::class);
});

it('rejects a request with an invalid signature without mutating items', function () {
    $user = User::factory()->create();
    $payload = AlexaRequestFactory::payload();
    $payload['context']['System']['user']['accessToken'] = 'token';
    $headers = AlexaRequestFactory::headers($payload, base64_encode('assinatura-invalida'));

    $response = $this->postJson('/_test/alexa-verification', $payload, $headers);

    $response->assertStatus(400)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');

    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('rejects a request with a timestamp older than 150 seconds', function () {
    $user = User::factory()->create();
    $payload = AlexaRequestFactory::payload([
        'request' => ['timestamp' => now()->subSeconds(151)->utc()->format('Y-m-d\TH:i:s\Z')],
    ]);

    $response = $this->postJson('/_test/alexa-verification', $payload, AlexaRequestFactory::headers($payload));

    $response->assertStatus(400)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');

    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('rejects a request with a timestamp more than 150 seconds in the future', function () {
    $payload = AlexaRequestFactory::payload([
        'request' => ['timestamp' => now()->addSeconds(151)->utc()->format('Y-m-d\TH:i:s\Z')],
    ]);

    $response = $this->postJson('/_test/alexa-verification', $payload, AlexaRequestFactory::headers($payload));

    $response->assertStatus(400)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');
});

it('rejects a request with a divergent applicationId', function () {
    $user = User::factory()->create();
    $payload = AlexaRequestFactory::payload([
        'session' => ['application' => ['applicationId' => 'amzn1.ask.skill.outra']],
    ]);

    $response = $this->postJson('/_test/alexa-verification', $payload, AlexaRequestFactory::headers($payload));

    $response->assertStatus(400)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');

    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('rejects a certificate chain URL outside the Amazon allowlist', function () {
    $payload = AlexaRequestFactory::payload();
    $headers = AlexaRequestFactory::headers($payload);
    $headers['SignatureCertChainUrl'] = 'https://evil.example.com/echo.api/cert.pem';

    $response = $this->postJson('/_test/alexa-verification', $payload, $headers);

    $response->assertStatus(400);
});

it('allows a valid signed request to reach the controller', function () {
    $payload = AlexaRequestFactory::payload();

    $response = $this->postJson('/_test/alexa-verification', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()->assertJson(['ok' => true]);
});
