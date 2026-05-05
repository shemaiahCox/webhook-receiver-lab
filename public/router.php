<?php

declare(strict_types=1);

/**
 * Front controller for `php -S`: serve static files if present; otherwise run `index.php`.
 * Without this, only `index.php` would run and `/webhook` would 404.
 */
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if ($uri !== '/' && $uri !== '/webhook' && file_exists(__DIR__ . $uri)) {
    return false;
}

require __DIR__ . '/index.php';
