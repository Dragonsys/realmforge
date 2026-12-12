<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameFamily;
use RealmForge\Core\Rulesets;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\RulesetInterface;

/**
 * The empire family: the demo ruleset, and the add-ons baronies, glassfalcon, sovereign, shires, cornerkings and seventh
 * (docs/REALMFORGE_PLAN.md).
 */
final class EmpireFamily implements GameFamily
{
    public const KEY = 'empire';

    public function key(): string
    {
        return self::KEY;
    }

    public function start(Database $db, array $ruleset, array $config, ?Clock $clock = null): ?FamilyGame
    {
        $rules = self::playable((string)$ruleset['key']);
        return $rules === null ? null : new Game($db, $rules, $config, $clock ?? new Clock());
    }

    public function viewDir(string $ruleset): ?string
    {
        $dir = Rulesets::path($ruleset) . '/views';
        return Rulesets::path($ruleset) !== null && is_dir($dir) ? $dir : null;
    }

    /**
     * The playable ruleset: the class its manifest names (rulesets/<key>/src/<Class>.php, namespace
     * RealmForge\Rulesets\<Key>) when it has one, otherwise ConfigRuleset straight from its config.
     *
     * @throws InvalidRulesetException when the config file is not a whole game yet (only its identity is filled in)
     */
    public static function ruleset(string $key, ?string $dir = null): RulesetInterface
    {
        $config = Rulesets::load($key, $dir);
        if (!is_string($config['class'] ?? null)) {
            return new ConfigRuleset($config);
        }
        $namespace = 'RealmForge\\Rulesets\\' . ucfirst($key) . '\\';
        self::autoload($namespace, Rulesets::path($key, $dir) . '/src');
        $class = $namespace . $config['class'];
        if (!class_exists($class)) {
            throw new \LogicException("$class is not in the ruleset's src/{$config['class']}.php");
        }
        $ruleset = new $class($config);
        if (!$ruleset instanceof RulesetInterface) {
            throw new \LogicException("$class must implement RulesetInterface");
        }
        return $ruleset;
    }

    /** Load a ruleset package's classes, in $namespace, from its src/ folder. */
    private static function autoload(string $namespace, string $src): void
    {
        static $registered = [];
        if (isset($registered[$src]) || !is_dir($src)) {
            return;
        }
        $registered[$src] = true;
        spl_autoload_register(static function (string $class) use ($namespace, $src): void {
            if (str_starts_with($class, $namespace)) {
                $file = $src . '/' . str_replace('\\', '/', substr($class, strlen($namespace))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });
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
