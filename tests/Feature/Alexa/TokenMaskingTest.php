<?php

use App\Models\User;
use App\Services\Alexa\IntentDispatcher;
use App\Services\Alexa\TokenResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;
use Tests\Support\AlexaRequestFactory;

beforeEach(function () {
    config(['alexa.application_id' => AlexaRequestFactory::APPLICATION_ID]);
    Cache::flush();
    AlexaRequestFactory::fakeCertificateChain();
});

it('masks the access token in access logs and never logs the full token', function () {
    Log::spy();

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read', 'lista:write']);

    $token = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $masked = 'abcd…(len '.strlen($token).')';

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent', [], $token);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertOk();

    Log::shouldHaveReceived('info')->withArgs(function (string $message) use ($masked, $token) {
        return str_contains($message, $masked)
            && ! str_contains($message, $token);
    })->once();

    Log::shouldNotHaveReceived('error');
});

it('masks the access token in token resolution failure logs', function () {
    Log::spy();

    $token = 'token-invalido-super-secreto-123456';
    $masked = 'toke…(len '.strlen($token).')';

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent', [], $token);

    $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload))->assertStatus(401);

    Log::shouldHaveReceived('warning')->withArgs(function (string $message) use ($masked, $token) {
        return str_contains($message, $masked)
            && ! str_contains($message, $token);
    })->once();
});

it('returns a clean error without stack trace or SQL when an exception occurs in the API route', function () {
    Log::spy();

    $owner = User::factory()->create();
    Passport::actingAs($owner, ['lista:read']);

    $this->mock(IntentDispatcher::class, function ($mock): void {
        $mock->shouldReceive('dispatch')
            ->andThrow(new RuntimeException('SQLSTATE[HY000] creditos secretos'));
    });

    $token = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $masked = 'abcd…(len '.strlen($token).')';

    $payload = AlexaRequestFactory::intentPayload('ListarItensIntent', [], $token);

    $response = $this->postJson('/api/alexa', $payload, AlexaRequestFactory::headers($payload));

    $response->assertOk()
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('response.shouldEndSession', false);

    $body = (string) $response->getContent();

    expect((string) $response->json('response.outputSpeech.ssml'))
        ->toContain('Não consegui agora. Tenta de novo.')
        ->and($body)->not->toContain('SQLSTATE')
        ->and($body)->not->toContain('RuntimeException')
        ->and($body)->not->toContain('trace')
        ->and($body)->not->toContain('#0')
        ->and($body)->not->toContain('Não foi possível processar a requisição.')
        ->and($body)->not->toContain($token);

    Log::shouldHaveReceived('error')->withArgs(function (string $message) use ($masked, $token) {
        return str_contains($message, $masked)
            && ! str_contains($message, $token);
    })->once();
});

it('masks short and missing tokens without ever exposing the raw value', function () {
    expect(TokenResolver::mask(null))->toBe('(ausente)')
        ->and(TokenResolver::mask(''))->toBe('(ausente)')
        ->and(TokenResolver::mask('abcd'))->toBe('****(len 4)')
        ->and(TokenResolver::mask('abcde'))->toBe('abcd…(len 5)');
});
