<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The engine families this checkout ships, from config/families.php (family key => class implementing GameFamily).
 * Reading them from config keeps src/Core free of any family's code.
 */
final class GameFamilies
{
    /** @return array<string,string> family key => class name */
    public static function all(?string $file = null): array
    {
        $list = require $file ?? dirname(__DIR__, 2) . '/config/families.php';
        return is_array($list) ? $list : [];
    }

    /** @throws \RuntimeException for a family this checkout does not ship */
    public static function get(string $key, ?string $file = null): GameFamily
    {
        $class = self::all($file)[$key] ?? throw new \RuntimeException("Unknown game family: $key");
        $family = new $class();
        if (!$family instanceof GameFamily) {
            throw new \LogicException("$class must implement " . GameFamily::class);
        }
        return $family;
    }

    /** The family of a ruleset, from its config (Rulesets::load()). */
    public static function forRuleset(array $ruleset): GameFamily
    {
        return self::get((string)($ruleset['family'] ?? Rulesets::DEFAULT_FAMILY));
    }

    /** The server's running game, or null while its ruleset is only an identity. */
    public static function start(Database $db, array $config, ?Clock $clock = null): ?FamilyGame
    {
        $ruleset = Rulesets::load(Settings::serverRuleset($db, $config));
        $family = self::forRuleset($ruleset);
        $game = $family->start($db, $ruleset, $config, $clock);
        if ($game !== null) {
            self::modules($db, $config, $ruleset, $family, $clock)->boot($game);
            // a round that starts, ends or is renamed (the scheduler, the computer players' worker) updates the game list at once
            GameListRegistrar::forServer($db, $clock ?? new Clock(), $config)->watch($game);
        }
        return $game;
    }

    /** The server's modules, for the ruleset's family (docs/MODULES.md). @param array<string,mixed> $ruleset */
    public static function modules(Database $db, array $config, array $ruleset, GameFamily $family, ?Clock $clock = null): Modules
    {
        return new Modules($db, $clock ?? new Clock(), $config, $family->key(), (string)$ruleset['key']);
    }
}
