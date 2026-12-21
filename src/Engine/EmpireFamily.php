<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameFamily;
use RealmForge\Core\RoundService;
use RealmForge\Core\Rulesets;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\InvalidRoundModifiers;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\RoundModifiers;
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

    /**
     * The running game. While a round runs, its round modifiers (stored in the round's settings) are applied to the
     * ruleset's config before the ruleset is built (RoundModifiers::apply()), so the ruleset's classes, which read their
     * config, play the modified game; with no round the ruleset is as its package gives it. A round whose modifiers no
     * longer apply (the ruleset's files changed under a running round) plays unmodified and the problem is logged.
     */
    public function start(Database $db, array $ruleset, array $config, ?Clock $clock = null): ?FamilyGame
    {
        $key = (string)$ruleset['key'];
        $keys = RoundService::keys(RoundService::activeSettings($db, $key)['modifiers'] ?? []);
        try {
            $rules = self::playable($key, null, $keys);
        } catch (InvalidRoundModifiers $e) {
            error_log("RealmForge: the running round's modifiers do not apply to the $key ruleset: " . $e->getMessage());
            $rules = self::playable($key);
        }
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
     * $modifiers are round modifiers applied to the config first (RoundModifiers::apply()).
     *
     * @param list<string> $modifiers
     * @throws InvalidRulesetException when the config file is not a whole game yet (only its identity is filled in)
     * @throws InvalidRoundModifiers when the modifiers do not apply
     */
    public static function ruleset(string $key, ?string $dir = null, array $modifiers = []): RulesetInterface
    {
        $config = Rulesets::load($key, $dir);
        if ($modifiers !== []) {
            $config = RoundModifiers::apply($config, $modifiers);
        }
        $namespace = 'RealmForge\\Rulesets\\' . ucfirst($key) . '\\';
        if (!is_string($config['class'] ?? null)) {
            // a ruleset with no class of its own may still have a computer strategy class in its src/ (Game::computerStrategy())
            if (is_string($config['computer']['strategy'] ?? null)) {
                self::autoload($namespace, Rulesets::path($key, $dir) . '/src');
            }
            return new ConfigRuleset($config);
        }
        self::autoload($namespace, Rulesets::path($key, $dir) . '/src');
        $class = $namespace . $config['class'];
        if (!class_exists($class)) {
            throw new \LogicException("$class is not in the ruleset's src/{$config['class']}.php");
        }
        // with modifiers, the class's refusal of the modified config is the modifiers' fault (start() then plays it plain)
        $ruleset = $modifiers !== [] ? ConfigRuleset::build($class, $config, $modifiers) : new $class($config);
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

    /**
     * The playable ruleset, or null while its config file is not a whole game yet.
     * @param list<string> $modifiers round modifiers to apply (ruleset())
     * @throws InvalidRoundModifiers
     */
    public static function playable(string $key, ?string $dir = null, array $modifiers = []): ?RulesetInterface
    {
        try {
            return self::ruleset($key, $dir, $modifiers);
        } catch (InvalidRulesetException) {
            return null;
        }
    }
}
