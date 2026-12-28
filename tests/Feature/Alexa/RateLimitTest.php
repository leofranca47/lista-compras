<?php

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passport\Passport;
use Tests\Support\AlexaRequestFactory;

beforeEach(function () {
    config(['alexa.application_id' => AlexaRequestFactory::APPLICATION_ID]);
    Cache::flush();
    AlexaRequestFactory::fakeCertificateChain();
});

function alexaRateLimitRequest(string $token, string $ip = '127.0.0.1')
{
    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent', [], $token);

    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));
}

it('returns 429 without an Alexa envelope for the 61st request in the same minute with the same token', function () {
    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    for ($i = 1; $i <= 60; $i++) {
        alexaRateLimitRequest('token-valid')
            ->assertOk();
    }

    alexaRateLimitRequest('token-valid')
        ->assertStatus(429)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');

    RateLimiter::clear(md5('alexa'.'token:'.hash('sha256', 'token-valid')));
});

it('applies the per-IP guard across different tokens', function () {
    config([
        'alexa.rate_limit.per_token' => 60,
        'alexa.rate_limit.per_ip' => 2,
    ]);

    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    alexaRateLimitRequest('token-a', '10.0.0.1')->assertOk();
    alexaRateLimitRequest('token-b', '10.0.0.1')->assertOk();

    alexaRateLimitRequest('token-c', '10.0.0.1')
        ->assertStatus(429)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');

    alexaRateLimitRequest('token-d', '10.0.0.2')->assertOk();

    RateLimiter::clear(md5('alexa'.'ip:10.0.0.1'));
    RateLimiter::clear(md5('alexa'.'ip:10.0.0.2'));
});

it('enforces the per-token limit even when requests come from different IPs', function () {
    config([
        'alexa.rate_limit.per_token' => 2,
        'alexa.rate_limit.per_ip' => 1000,
    ]);

    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    alexaRateLimitRequest('token-same', '10.0.0.10')->assertOk();
    alexaRateLimitRequest('token-same', '10.0.0.11')->assertOk();

    alexaRateLimitRequest('token-same', '10.0.0.12')
        ->assertStatus(429)
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');

    RateLimiter::clear(md5('alexa'.'token:'.hash('sha256', 'token-same')));
});

it('processes requests normally while below both limits', function () {
    config([
        'alexa.rate_limit.per_token' => 5,
        'alexa.rate_limit.per_ip' => 5,
    ]);

    $user = User::factory()->create();
    Passport::actingAs($user, ['lista:read']);

    alexaRateLimitRequest('token-under-limit')
        ->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false);
});
