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

/** The empire family: barren, falcon, solar, arcadia, corner and seventh (docs/REALMFORGE_PLAN.md). */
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
        $dir = dirname(__DIR__) . '/Rulesets/' . ucfirst($ruleset) . '/Views';
        return is_dir($dir) ? $dir : null;
    }

    /**
     * The playable ruleset: its own class (src/Rulesets/<Name>/<Name>Ruleset.php) when it has one, otherwise
     * ConfigRuleset straight from the config file.
     *
     * @throws InvalidRulesetException when the config file is not a whole game yet (only its identity is filled in)
     */
    public static function ruleset(string $key, ?string $dir = null): RulesetInterface
    {
        $config = Rulesets::load($key, $dir);
        $name = ucfirst($key);
        $class = "RealmForge\\Rulesets\\$name\\{$name}Ruleset";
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
