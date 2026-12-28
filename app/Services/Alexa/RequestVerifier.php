<?php

namespace App\Services\Alexa;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use Throwable;

class RequestVerifier
{
    public function verify(Request $request): bool
    {
        $signature = $request->header('Signature');
        $certChainUrl = $request->header('SignatureCertChainUrl');

        if (! is_string($signature) || $signature === '') {
            return false;
        }

        if (! is_string($certChainUrl) || ! $this->isAllowedCertChainUrl($certChainUrl)) {
            return false;
        }

        $rawBody = $request->getContent();

        if ($rawBody === '') {
            return false;
        }

        $chain = $this->fetchCertificateChain($certChainUrl);

        if ($chain === null) {
            return false;
        }

        $certificates = $this->parseCertificates($chain);

        if ($certificates === [] || ! $this->isValidCertificateChain($certificates)) {
            return false;
        }

        if (! $this->isValidSignature($rawBody, $signature, $certificates[0])) {
            return false;
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            return false;
        }

        if (! $this->isTimestampFresh(data_get($payload, 'request.timestamp'))) {
            return false;
        }

        return $this->matchesApplicationId(data_get($payload, 'session.application.applicationId'));
    }

    private function isAllowedCertChainUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? null;
        $path = $parts['path'] ?? '';

        if ($scheme !== 'https') {
            return false;
        }

        if ($port !== null && (int) $port !== 443) {
            return false;
        }

        if ($host !== 's3.amazonaws.com' && ! str_ends_with($host, '.s3.amazonaws.com')) {
            return false;
        }

        if (! str_starts_with($path, '/echo.api/')) {
            return false;
        }

        if (str_contains($path, '..') || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return true;
    }

    private function fetchCertificateChain(string $url): ?string
    {
        $cacheKey = 'alexa.certificate_chain.'.hash('sha256', $url);
        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = Http::timeout(5)->get($url);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();

        if ($body === '') {
            return null;
        }

        $ttl = (int) config('alexa.certificate.cache_ttl_hours', 24);
        Cache::put($cacheKey, $body, now()->addHours($ttl));

        return $body;
    }

    /**
     * @return list<OpenSSLCertificate>
     */
    private function parseCertificates(string $chain): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $chain, $matches);

        $certificates = [];

        foreach ($matches[0] as $pem) {
            $certificate = @openssl_x509_read($pem);

            if ($certificate === false) {
                return [];
            }

            $certificates[] = $certificate;
        }

        return $certificates;
    }

    /**
     * @param  list<OpenSSLCertificate>  $certificates
     */
    private function isValidCertificateChain(array $certificates): bool
    {
        $count = count($certificates);

        foreach ($certificates as $index => $certificate) {
            if (! $this->isCertificateCurrent($certificate)) {
                return false;
            }

            if ($index === 0 && ! $this->hasRequiredSan($certificate)) {
                return false;
            }

            if ($index < $count - 1) {
                $issuerKey = @openssl_pkey_get_public($certificates[$index + 1]);

                if (! $issuerKey instanceof OpenSSLAsymmetricKey) {
                    return false;
                }

                if (@openssl_x509_verify($certificate, $issuerKey) !== 1) {
                    return false;
                }
            }
        }

        $rootKey = @openssl_pkey_get_public($certificates[$count - 1]);

        if (! $rootKey instanceof OpenSSLAsymmetricKey) {
            return false;
        }

        return @openssl_x509_verify($certificates[$count - 1], $rootKey) === 1;
    }

    private function isCertificateCurrent(OpenSSLCertificate $certificate): bool
    {
        $parsed = @openssl_x509_parse($certificate);

        if (! is_array($parsed)) {
            return false;
        }

        $validFrom = $parsed['validFrom_time_t'] ?? null;
        $validTo = $parsed['validTo_time_t'] ?? null;

        if (! is_int($validFrom) || ! is_int($validTo)) {
            return false;
        }

        $now = time();

        return $now >= $validFrom && $now <= $validTo;
    }

    private function hasRequiredSan(OpenSSLCertificate $certificate): bool
    {
        $parsed = @openssl_x509_parse($certificate);

        if (! is_array($parsed)) {
            return false;
        }

        $san = $parsed['extensions']['subjectAltName'] ?? '';
        $requiredSan = (string) config('alexa.certificate.required_san', 'echo.api.amazon.com');

        if (! is_string($san)) {
            return false;
        }

        return preg_match('/(?:^|,\s*)DNS:'.preg_quote($requiredSan, '/').'(?:\s*,|$)/i', $san) === 1;
    }

    private function isValidSignature(string $body, string $signatureHeader, OpenSSLCertificate $certificate): bool
    {
        $signature = base64_decode($signatureHeader, true);

        if ($signature === false || $signature === '') {
            return false;
        }

        $publicKey = @openssl_pkey_get_public($certificate);

        if (! $publicKey instanceof OpenSSLAsymmetricKey) {
            return false;
        }

        foreach ([OPENSSL_ALGO_SHA256, OPENSSL_ALGO_SHA1] as $algorithm) {
            if (@openssl_verify($body, $signature, $publicKey, $algorithm) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isTimestampFresh(mixed $timestamp): bool
    {
        if (! is_string($timestamp) || trim($timestamp) === '') {
            return false;
        }

        try {
            $parsed = Carbon::parse($timestamp);
        } catch (Throwable) {
            return false;
        }

        $tolerance = (int) config('alexa.timestamp_tolerance', 150);

        return abs(Carbon::now()->getTimestamp() - $parsed->getTimestamp()) <= $tolerance;
    }

    private function matchesApplicationId(mixed $applicationId): bool
    {
        $expected = config('alexa.application_id');

        if (! is_string($expected) || $expected === '') {
            return false;
        }

        return is_string($applicationId) && hash_equals($expected, $applicationId);
    }
}
