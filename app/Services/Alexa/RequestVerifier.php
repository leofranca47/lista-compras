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
    public function verify(Request $request): VerificationResult
    {
        $certChainUrl = $request->header('SignatureCertChainUrl');
        $signature = $request->header('Signature');
        $signature256 = $request->header('Signature-256');

        $hasSignature = (is_string($signature) && trim($signature) !== '')
            || (is_string($signature256) && trim($signature256) !== '');

        if (! is_string($certChainUrl) || trim($certChainUrl) === '' || ! $hasSignature) {
            return VerificationResult::fail(VerificationResult::MISSING_HEADERS);
        }

        if (! $this->isAllowedCertChainUrl($certChainUrl)) {
            return VerificationResult::fail(VerificationResult::CERT_URL_INVALID);
        }

        $rawBody = $request->getContent();

        if ($rawBody === '') {
            return VerificationResult::fail(VerificationResult::EMPTY_BODY);
        }

        $chain = $this->fetchCertificateChain($certChainUrl);

        if ($chain === null) {
            return VerificationResult::fail(VerificationResult::CHAIN_FETCH_FAILED);
        }

        $certificates = $this->parseCertificates($chain);

        if ($certificates === []) {
            return VerificationResult::fail(VerificationResult::CHAIN_INVALID);
        }

        if (! $this->hasRequiredSan($certificates[0])) {
            return VerificationResult::fail(VerificationResult::SAN_MISMATCH);
        }

        if (! $this->isValidCertificateChain($certificates)) {
            return VerificationResult::fail(VerificationResult::CHAIN_INVALID);
        }

        if (! $this->isValidSignature($rawBody, $signature, $signature256, $certificates[0])) {
            return VerificationResult::fail(VerificationResult::SIGNATURE_INVALID);
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            return VerificationResult::fail(VerificationResult::INVALID_PAYLOAD);
        }

        if (! $this->isTimestampFresh(data_get($payload, 'request.timestamp'))) {
            return VerificationResult::fail(VerificationResult::TIMESTAMP_EXPIRED);
        }

        if (! $this->matchesApplicationId(data_get($payload, 'session.application.applicationId'))) {
            return VerificationResult::fail(VerificationResult::APPLICATION_ID_MISMATCH);
        }

        return VerificationResult::ok();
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

        return $this->isAnchoredInTrustStore($certificates[$count - 1]);
    }

    /**
     * Ancora a cadeia numa raiz confiável do trust store do sistema.
     *
     * A cadeia real da Amazon termina no Amazon Root CA 1, que é assinado pelo
     * Starfield Services Root CA - G2 e não vem no arquivo baixado. Exigir que
     * o último cert do arquivo seja autoassinado rejeitaria requisições
     * legítimas; a âncora correta é o bundle de CAs do SO/PHP (ou o override
     * configurado em alexa.certificate.trust_store).
     */
    private function isAnchoredInTrustStore(OpenSSLCertificate $certificate): bool
    {
        $trustStore = $this->resolveTrustStorePath();

        if ($trustStore === null) {
            return false;
        }

        return @openssl_x509_checkpurpose($certificate, X509_PURPOSE_ANY, [$trustStore]) === true;
    }

    private function resolveTrustStorePath(): ?string
    {
        $configured = config('alexa.certificate.trust_store');

        if (is_string($configured) && trim($configured) !== '') {
            return is_readable($configured) ? $configured : null;
        }

        $iniCafile = ini_get('openssl.cafile');

        if (is_string($iniCafile) && trim($iniCafile) !== '') {
            return is_readable($iniCafile) ? $iniCafile : null;
        }

        $locations = openssl_get_cert_locations();

        $defaultCertFile = $locations['default_cert_file'] ?? null;

        if (is_string($defaultCertFile) && $defaultCertFile !== '' && is_readable($defaultCertFile)) {
            return $defaultCertFile;
        }

        $defaultCertDir = $locations['default_cert_dir'] ?? null;

        if (is_string($defaultCertDir) && $defaultCertDir !== '' && is_dir($defaultCertDir)) {
            return $defaultCertDir;
        }

        return null;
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
        $requiredSan = (string) config('alexa.certificate.required_san', 'echo-api.amazon.com');

        if (! is_string($san)) {
            return false;
        }

        return preg_match('/(?:^|,\s*)DNS:'.preg_quote($requiredSan, '/').'(?:\s*,|$)/i', $san) === 1;
    }

    private function isValidSignature(
        string $body,
        mixed $signatureHeader,
        mixed $signature256Header,
        OpenSSLCertificate $certificate,
    ): bool {
        $publicKey = @openssl_pkey_get_public($certificate);

        if (! $publicKey instanceof OpenSSLAsymmetricKey) {
            return false;
        }

        $candidates = [
            [$signatureHeader, OPENSSL_ALGO_SHA1],
            [$signature256Header, OPENSSL_ALGO_SHA256],
        ];

        foreach ($candidates as [$headerValue, $algorithm]) {
            if (! is_string($headerValue) || trim($headerValue) === '') {
                continue;
            }

            $signature = base64_decode($headerValue, true);

            if ($signature === false || $signature === '') {
                continue;
            }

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
