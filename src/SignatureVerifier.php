<?php

declare(strict_types=1);

/**
 * Verifies webhook authenticity: only someone who knows WEBHOOK_SECRET can forge the HMAC.
 * Compare with hash_equals() to avoid timing leaks (do not use === on raw strings for secrets).
 */
final class SignatureVerifier
{
    public function __construct(private string $secret) {}

    public function verify(string $rawBody, ?string $header): void
    {
        if ($header === null || $header === '') {
            throw new HttpException(401, 'missing signature');
        }
        // Header format must match what partners document (here: sha256=<hex of HMAC-SHA256(body)>).
        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $this->secret);
        if (! hash_equals($expected, $header)) {
            throw new HttpException(401, 'invalid signature');
        }
    }
}

final class HttpException extends Exception
{
    public function __construct(
        public int $statusCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
