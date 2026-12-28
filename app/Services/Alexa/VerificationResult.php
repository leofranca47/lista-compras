<?php

namespace App\Services\Alexa;

final readonly class VerificationResult
{
    public const CERT_URL_INVALID = 'cert_url_invalid';

    public const SAN_MISMATCH = 'san_mismatch';

    public const CHAIN_INVALID = 'chain_invalid';

    public const SIGNATURE_INVALID = 'signature_invalid';

    public const TIMESTAMP_EXPIRED = 'timestamp_expired';

    public const APPLICATION_ID_MISMATCH = 'application_id_mismatch';

    public const MISSING_HEADERS = 'missing_headers';

    public const EMPTY_BODY = 'empty_body';

    public const INVALID_PAYLOAD = 'invalid_payload';

    public const CHAIN_FETCH_FAILED = 'chain_fetch_failed';

    private function __construct(
        private bool $ok,
        private ?string $reason,
    ) {
    }

    public static function ok(): self
    {
        return new self(true, null);
    }

    public static function fail(string $reason): self
    {
        return new self(false, $reason);
    }

    public function isOk(): bool
    {
        return $this->ok;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }
}
