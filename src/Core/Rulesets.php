<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\RulesetInterface;

/**
 * The rulesets this checkout ships, one config file each in config/rulesets/<key>.php. A server runs exactly one,
 * chosen at install (config game.ruleset).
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
        if (isset($all[$key])) {
            return $all[$key];
        }
        if ($key === self::TEST && $dir === null) {
            return require dirname(__DIR__, 2) . '/tests/rulesets/test.php';
        }
        throw new \RuntimeException("Unknown ruleset: $key");
    }

    /**
     * The playable ruleset: its own class (src/Rulesets/<Name>/<Name>Ruleset.php) when it has one, otherwise
     * ConfigRuleset straight from the config file.
     *
     * @throws InvalidRulesetException when the config file is not a whole game yet (only its identity is filled in)
     */
    public static function ruleset(string $key, ?string $dir = null): RulesetInterface
    {
        $config = self::load($key, $dir);
        $name = ucfirst($key);
        $class = "RealmForge\Rulesets\$name\{$name}Ruleset";
        if (!class_exists($class)) {
            return new ConfigRuleset($config);
        }
        $ruleset = new $class($config);
        if (!$ruleset instanceof RulesetInterface) {
            throw new \LogicException("$class must implement RulesetInterface");
        }
        return $ruleset;
    }

    /** The playable ruleset, or null while its config file is not a whole game yet. */
    public static function playable(string $key, ?string $dir = null): ?RulesetInterface
    {
        try {
            return self::ruleset($key, $dir);
        } catch (InvalidRulesetException) {
            return null;
        }
    }
}
