<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Http;

class AlexaRequestFactory
{
    public const CERT_CHAIN_URL = 'https://s3.amazonaws.com/echo.api/echo-api-cert.pem';

    public const APPLICATION_ID = 'amzn1.ask.skill.test';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function payload(array $overrides = []): array
    {
        $applicationId = (string) (config('alexa.application_id') ?: self::APPLICATION_ID);

        return array_replace_recursive([
            'version' => '1.0',
            'session' => [
                'new' => true,
                'sessionId' => 'amzn1.echo-api.session.test',
                'application' => [
                    'applicationId' => $applicationId,
                ],
                'user' => [
                    'userId' => 'amzn1.ask.account.test',
                ],
            ],
            'context' => [
                'System' => [
                    'application' => [
                        'applicationId' => $applicationId,
                    ],
                    'user' => [
                        'userId' => 'amzn1.ask.account.test',
                    ],
                    'apiEndpoint' => 'https://api.amazonalexa.com',
                ],
            ],
            'request' => [
                'type' => 'LaunchRequest',
                'requestId' => 'amzn1.echo-api.request.test',
                'timestamp' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'locale' => 'pt-BR',
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $slots
     * @return array<string, mixed>
     */
    public static function intentPayload(string $intentName, array $slots = [], string $accessToken = 'token-valid'): array
    {
        return self::payload([
            'session' => ['new' => false],
            'context' => ['System' => ['user' => ['accessToken' => $accessToken]]],
            'request' => [
                'type' => 'IntentRequest',
                'intent' => [
                    'name' => $intentName,
                    'slots' => $slots,
                ],
            ],
        ]);
    }

    /**
     * @return array<string, string>
     */
    public static function slot(string $name, string $value): array
    {
        return [
            'name' => $name,
            'value' => $value,
            'confirmationStatus' => 'NONE',
        ];
    }

    public static function certChain(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/Alexa/cert_chain.pem'));
    }

    public static function privateKey(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/Alexa/private.pem'));
    }

    public static function sign(string $body, ?string $privateKey = null): string
    {
        $key = $privateKey ?? self::privateKey();
        openssl_sign($body, $signature, $key, OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function body(array $payload): string
    {
        return (string) json_encode($payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public static function headers(array $payload, ?string $signature = null): array
    {
        $body = self::body($payload);

        return [
            'CONTENT_TYPE' => 'application/json',
            'Signature' => $signature ?? self::sign($body),
            'SignatureCertChainUrl' => self::CERT_CHAIN_URL,
        ];
    }

    public static function fakeCertificateChain(): void
    {
        Http::fake([
            self::CERT_CHAIN_URL => Http::response(self::certChain(), 200),
        ]);
    }
}
