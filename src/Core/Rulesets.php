<?php

declare(strict_types=1);

namespace Realmforge\Core;

/**
 * The rulesets this checkout ships, one config file each in config/rulesets/<key>.php. A server runs exactly one,
 * chosen at install (config game.ruleset).
 */
final class Rulesets
{
    /** Ruleset keys are short lowercase words; they also name the ruleset's migration folder and table prefix. */
    public const KEY_PATTERN = '/^[a-z][a-z0-9]{1,19}$/';

    /** @return array<string,array<string,mixed>> key => that ruleset's config, in name order */
    public static function all(?string $dir = null): array
    {
        $dir ??= dirname(__DIR__, 2) . '/config/rulesets';
        $out = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $key = basename($file, '.php');
            if (!preg_match(self::KEY_PATTERN, $key)) {
                continue;
            }
            $data = require $file;
            if (is_array($data)) {
                $out[$key] = $data + ['key' => $key, 'name' => $key];
            }
        }
        ksort($out);
        return $out;
    }

    public static function exists(string $key, ?string $dir = null): bool
    {
        return preg_match(self::KEY_PATTERN, $key) === 1 && isset(self::all($dir)[$key]);
    }

    /** @return array<string,mixed> the ruleset's config */
    public static function load(string $key, ?string $dir = null): array
    {
        $all = self::all($dir);
        if (!isset($all[$key])) {
            throw new \RuntimeException("Unknown ruleset: $key");
        }
        return $all[$key];
    }
}
