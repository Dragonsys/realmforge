<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The rulesets this checkout ships, one config file each in config/rulesets/<key>.php. A server runs exactly one,
 * chosen at install (config game.ruleset). Each names its engine family (`family`, empire when left out); the family
 * turns the config into a running game (GameFamily::start()).
 *
 * The made-up `test` ruleset (tests/rulesets/test.php) is never listed, so the installer never offers it, but a test
 * server may still run it by setting game.ruleset to "test" (or REALMFORGE_RULESET=test).
 */
final class Rulesets
{
    /** Ruleset keys are short lowercase words; they also name the ruleset's migration folder and table prefix. */
    public const KEY_PATTERN = '/^[a-z][a-z0-9]{1,19}$/';

    /** The ruleset only tests and test servers run. */
    public const TEST = 'test';

    /** The family of a ruleset whose config does not name one. */
    public const DEFAULT_FAMILY = 'empire';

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
                $out[$key] = self::withDefaults($data, $key);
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
        if (isset($all[$key])) {
            return $all[$key];
        }
        if ($key === self::TEST && $dir === null) {
            return self::withDefaults(require dirname(__DIR__, 2) . '/tests/rulesets/test.php', $key);
        }
        throw new \RuntimeException("Unknown ruleset: $key");
    }

    /** The key of the ruleset's family. */
    public static function family(string $key, ?string $dir = null): string
    {
        return (string)self::load($key, $dir)['family'];
    }

    /** @return array<string,mixed> */
    private static function withDefaults(array $data, string $key): array
    {
        return $data + ['key' => $key, 'name' => $key, 'family' => self::DEFAULT_FAMILY];
    }
}
