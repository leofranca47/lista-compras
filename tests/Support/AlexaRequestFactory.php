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

    public static function certChain(string $fixture = 'cert_chain.pem'): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/Alexa/'.$fixture));
    }

    public static function wrongSanCertChain(): string
    {
        return self::certChain('cert_chain_wrong_san.pem');
    }

    public static function privateKey(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/Alexa/private.pem'));
    }

    public static function trustStorePath(): string
    {
        return base_path('tests/Fixtures/Alexa/test-trust-store.pem');
    }

    public static function useTrustStore(string $path): void
    {
        config(['alexa.certificate.trust_store' => $path]);
    }

    public static function useTestTrustStore(): void
    {
        self::useTrustStore(self::trustStorePath());
    }

    public static function sign(
        string $body,
        ?string $privateKey = null,
        int $algorithm = OPENSSL_ALGO_SHA1,
    ): string {
        $key = $privateKey ?? self::privateKey();
        openssl_sign($body, $signature, $key, $algorithm);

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
    public static function headers(
        array $payload,
        ?string $signature = null,
        ?string $signature256 = null,
        bool $includeSha1 = true,
        bool $includeSha256 = false,
    ): array {
        $body = self::body($payload);

        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'SignatureCertChainUrl' => self::CERT_CHAIN_URL,
        ];

        if ($includeSha1) {
            $headers['Signature'] = $signature ?? self::sign($body, null, OPENSSL_ALGO_SHA1);
        } elseif ($signature !== null) {
            $headers['Signature'] = $signature;
        }

        if ($signature256 !== null) {
            $headers['Signature-256'] = $signature256;
        } elseif ($includeSha256) {
            $headers['Signature-256'] = self::sign($body, null, OPENSSL_ALGO_SHA256);
        }

        return $headers;
    }

    private static ?string $fakeChain = null;

    public static function fakeCertificateChain(?string $chain = null): void
    {
        self::useTestTrustStore();
        self::$fakeChain = $chain ?? self::certChain();

        Http::fake(function ($request) {
            if ($request->url() === self::CERT_CHAIN_URL) {
                return Http::response((string) self::$fakeChain, 200);
            }

            return Http::response('', 404);
        });
    }
}
