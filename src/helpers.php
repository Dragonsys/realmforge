<?php

declare(strict_types=1);

/** Escape a value for HTML text or a quoted attribute. Every template uses it for every value it prints. */
function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * A public asset's URL with its change time as a version (/assets/css/site.css?v=1765720000), so a cache in front of
 * the site (a browser, a CDN) fetches the file again after an upgrade instead of serving the old copy.
 */
function asset(string $path): string
{
    $file = dirname(__DIR__) . '/public' . $path;
    $time = is_file($file) ? filemtime($file) : false;
    return $time === false ? $path : $path . '?v=' . $time;
}

