<?php

use App\Http\Middleware\VerifyAlexaRequest;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\AlexaRequestFactory;

const ALEXA_TEST_ACCESS_TOKEN = 'token-secreto-alexa';

beforeEach(function () {
    config([
        'alexa.application_id' => AlexaRequestFactory::APPLICATION_ID,
        'alexa.client.id' => 'client-id-secreto-teste',
        'alexa.client.secret' => 'client-secret-secreto-teste',
    ]);
    Cache::flush();
    AlexaRequestFactory::fakeCertificateChain();

    Route::post('/_test/alexa-verification', function () {
        return response()->json(['ok' => true]);
    })->middleware(VerifyAlexaRequest::class);
});

/**
 * @param  array<string, mixed>  $payload
 */
function alexaRequestWithAccessToken(array $payload, string $accessToken = ALEXA_TEST_ACCESS_TOKEN): array
{
    return array_replace_recursive($payload, [
        'context' => [
            'System' => [
                'user' => [
                    'accessToken' => $accessToken,
                ],
            ],
        ],
    ]);
}

/**
 * @param  array<string, mixed>  $payload
 */
function alexaVerificationExcludedValues(array $payload, string $accessToken): array
{
    return array_values(array_filter([
        AlexaRequestFactory::body($payload),
        $accessToken,
        (string) config('alexa.client.id'),
        (string) config('alexa.client.secret'),
    ], static fn (string $value): bool => $value !== ''));
}

function alexaVerificationFlatten(mixed $value): string
{
    if (is_array($value)) {
        return implode(' ', array_map(alexaVerificationFlatten(...), $value));
    }

    if (is_string($value)) {
        return $value;
    }

    if (is_scalar($value) || $value === null) {
        return (string) json_encode($value);
    }

    return (string) json_encode($value);
}

/**
 * @param  array<string, mixed>  $payload
 */
function alexaVerificationAssertRejected(
    object $log,
    TestResponse $response,
    string $reason,
    array $payload,
    string $accessToken = ALEXA_TEST_ACCESS_TOKEN,
): void {
    $response->assertStatus(400)
        ->assertExactJson(['message' => 'Requisição inválida.'])
        ->assertJsonMissingPath('version')
        ->assertJsonMissingPath('response');

    $excludedValues = alexaVerificationExcludedValues($payload, $accessToken);

    $log->shouldHaveReceived('warning')
        ->withArgs(function (string $message, array $context = []) use ($reason, $excludedValues): bool {
            if ($message !== 'Alexa request rejected' || ($context['reason'] ?? null) !== $reason) {
                return false;
            }

            $serialized = $message.' '.alexaVerificationFlatten($context);

            foreach ($excludedValues as $excluded) {
                if (str_contains($serialized, $excluded)) {
                    return false;
                }
            }

            return true;
        })
        ->once();
}

it('allows a valid SHA1 signed request with an anchored chain to reach the controller', function () {
    $log = Log::spy();
    $user = User::factory()->create();
    $payload = AlexaRequestFactory::payload();
    $headers = AlexaRequestFactory::headers($payload);

    expect($headers)
        ->toHaveKey('Signature')
        ->not->toHaveKey('Signature-256');

    $response = $this->postJson('/_test/alexa-verification', $payload, $headers);

    $response->assertOk()->assertJson(['ok' => true]);
    $log->shouldNotHaveReceived('warning');
    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('allows a valid request signed with Signature-256 using SHA256', function () {
    $log = Log::spy();
    $payload = AlexaRequestFactory::payload();
    $headers = AlexaRequestFactory::headers($payload, includeSha1: false, includeSha256: true);

    expect($headers)
        ->toHaveKey('Signature-256')
        ->not->toHaveKey('Signature');

    $response = $this->postJson('/_test/alexa-verification', $payload, $headers);

    $response->assertOk()->assertJson(['ok' => true]);
    $log->shouldNotHaveReceived('warning');
});

it('accepts the request when at least one present signature header verifies', function () {
    $payload = AlexaRequestFactory::payload();
    $headers = AlexaRequestFactory::headers(
        $payload,
        signature: base64_encode('assinatura-sha1-invalida'),
        includeSha256: true,
    );

    expect($headers)->toHaveKeys(['Signature', 'Signature-256']);

    $response = $this->postJson('/_test/alexa-verification', $payload, $headers);

    $response->assertOk()->assertJson(['ok' => true]);
});

it('builds factory signatures verifiable with the matching SHA1 and SHA256 algorithms', function () {
    $chain = AlexaRequestFactory::certChain();
    preg_match('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $chain, $matches);
    $leaf = openssl_x509_read($matches[0]);
    $publicKey = openssl_pkey_get_public($leaf);

    expect($publicKey)->not->toBeFalse();

    $payload = AlexaRequestFactory::payload();
    $body = AlexaRequestFactory::body($payload);

    $sha1 = base64_decode(AlexaRequestFactory::sign($body, null, OPENSSL_ALGO_SHA1), true);
    $sha256 = base64_decode(AlexaRequestFactory::sign($body, null, OPENSSL_ALGO_SHA256), true);

    expect(openssl_verify($body, $sha1, $publicKey, OPENSSL_ALGO_SHA1))->toBe(1)
        ->and(openssl_verify($body, $sha256, $publicKey, OPENSSL_ALGO_SHA256))->toBe(1);
});

it('rejects a certificate chain whose leaf has a divergent SAN with san_mismatch', function () {
    $log = Log::spy();
    $user = User::factory()->create();
    AlexaRequestFactory::fakeCertificateChain(AlexaRequestFactory::wrongSanCertChain());

    $payload = alexaRequestWithAccessToken(AlexaRequestFactory::payload());
    $headers = AlexaRequestFactory::headers($payload);

    $response = $this->postJson('/_test/alexa-verification', $payload, $headers);

    alexaVerificationAssertRejected($log, $response, 'san_mismatch', $payload);
    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('rejects a certificate chain that is not anchored in a trusted root with chain_invalid', function () {
    $log = Log::spy();
    $user = User::factory()->create();

    $systemTrustStore = openssl_get_cert_locations()['default_cert_file'] ?? null;
    AlexaRequestFactory::useTrustStore(
        is_string($systemTrustStore) && is_readable($systemTrustStore)
            ? $systemTrustStore
            : '/dev/null'
    );

    $payload = alexaRequestWithAccessToken(AlexaRequestFactory::payload());
    $headers = AlexaRequestFactory::headers($payload);

    $response = $this->postJson('/_test/alexa-verification', $payload, $headers);

    alexaVerificationAssertRejected($log, $response, 'chain_invalid', $payload);
    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('rejects a request whose signatures are invalid in all present headers with signature_invalid', function () {
    $log = Log::spy();
    $user = User::factory()->create();
    $payload = alexaRequestWithAccessToken(AlexaRequestFactory::payload());
    $headers = AlexaRequestFactory::headers(
        $payload,
        base64_encode('assinatura-invalida'),
        base64_encode('assinatura-256-invalida'),
    );

    $response = $this->postJson('/_test/alexa-verification', $payload, $headers);

    alexaVerificationAssertRejected($log, $response, 'signature_invalid', $payload);
    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('rejects a request with a timestamp 151 seconds in the past with timestamp_expired', function () {
    $log = Log::spy();
    $user = User::factory()->create();
    $payload = alexaRequestWithAccessToken(AlexaRequestFactory::payload([
        'request' => ['timestamp' => now()->subSeconds(151)->utc()->format('Y-m-d\TH:i:s\Z')],
    ]));

    $response = $this->postJson('/_test/alexa-verification', $payload, AlexaRequestFactory::headers($payload));

    alexaVerificationAssertRejected($log, $response, 'timestamp_expired', $payload);
    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('rejects a request with a timestamp 151 seconds in the future with timestamp_expired', function () {
    $log = Log::spy();
    $payload = alexaRequestWithAccessToken(AlexaRequestFactory::payload([
        'request' => ['timestamp' => now()->addSeconds(151)->utc()->format('Y-m-d\TH:i:s\Z')],
    ]));

    $response = $this->postJson('/_test/alexa-verification', $payload, AlexaRequestFactory::headers($payload));

    alexaVerificationAssertRejected($log, $response, 'timestamp_expired', $payload);
});

it('rejects a request with a divergent applicationId with application_id_mismatch', function () {
    $log = Log::spy();
    $user = User::factory()->create();
    $payload = alexaRequestWithAccessToken(AlexaRequestFactory::payload([
        'session' => ['application' => ['applicationId' => 'amzn1.ask.skill.outra']],
    ]));

    $response = $this->postJson('/_test/alexa-verification', $payload, AlexaRequestFactory::headers($payload));

    alexaVerificationAssertRejected($log, $response, 'application_id_mismatch', $payload);
    expect(Item::whereUserId($user->id)->count())->toBe(0);
});

it('rejects a SignatureCertChainUrl outside the Amazon allowlist with cert_url_invalid', function () {
    $log = Log::spy();
    $user = User::factory()->create();
    $payload = alexaRequestWithAccessToken(AlexaRequestFactory::payload());
    $headers = AlexaRequestFactory::headers($payload);
    $headers['SignatureCertChainUrl'] = 'https://evil.example.com/echo.api/cert.pem';

    $response = $this->postJson('/_test/alexa-verification', $payload, $headers);

    alexaVerificationAssertRejected($log, $response, 'cert_url_invalid', $payload);
    expect(Item::whereUserId($user->id)->count())->toBe(0);
});
