<?php

declare(strict_types=1);

/**
 * One JSON object per line on stderr — easy to ship to Datadog, CloudWatch, Loki, etc.
 * Key fields (request_id, idempotency_key) should match what support teams see in HTTP headers.
 */
final class Logger
{
    public static function log(string $level, string $message, array $context = []): void
    {
        $row = array_merge([
            'ts' => gmdate('c'),
            'level' => $level,
            'message' => $message,
        ], $context);
        fwrite(STDERR, json_encode($row, JSON_UNESCAPED_SLASHES) . "\n");
    }
}
