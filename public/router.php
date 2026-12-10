<?php

// Router script for PHP's built-in server: php -S localhost:8000 -t public public/router.php
// Serves real files, runs the installer at /setup/, and sends everything else to index.php.

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    return;
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Only this fixed folder runs its own index.php, so the request path never decides which file is included.
if (rtrim($requestPath, '/') === '/setup' && is_file(__DIR__ . '/setup/index.php')) {
    require __DIR__ . '/setup/index.php';
    return true;
}

if ($requestPath !== '/' && !str_contains($requestPath, '..') && !str_ends_with($requestPath, '.php')
    && is_file(__DIR__ . $requestPath)) {
    return false;
}

require __DIR__ . '/index.php';
