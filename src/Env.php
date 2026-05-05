<?php

declare(strict_types=1);

/** Tiny .env reader: keeps secrets out of git; real apps often use vlucas/phpdotenv or platform env. */
final class Env
{
    public static function load(string $baseDir): void
    {
        $path = $baseDir . '/.env';
        if (! is_readable($path)) {
            return;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (str_starts_with(trim($line), '#')) {
                continue;
            }
            [$k, $v] = array_map('trim', array_pad(explode('=', $line, 2), 2, ''));
            // Do not override real process env (Docker/K8s inject WEBHOOK_SECRET, etc.).
            if ($k !== '' && getenv($k) === false) {
                putenv("{$k}={$v}");
                $_ENV[$k] = $v;
            }
        }
    }

    public static function requireString(string $key): string
    {
        $v = getenv($key);
        if ($v === false || $v === '') {
            throw new RuntimeException("Missing required environment variable: {$key}");
        }

        return $v;
    }
}
