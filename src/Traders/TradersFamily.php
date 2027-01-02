<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameFamily;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\RulesetPackages;
use RealmForge\Traders\Rulesets\ConfigTradersRuleset;
use RealmForge\Traders\Rulesets\TradersRulesetInterface;
use RealmForge\Traders\Rulesets\TradersRulesetSchema;

/**
 * The Traders family: space trading and combat among numbered sectors, the fourth engine family after Empire, Orders and Saga
 * (docs/TRADERS_PLAN.md). A ruleset names it with `"family": "traders"` in its manifest.
 *
 * Phase 2, part 1 builds the universe (sectors, warp links, zones), its admin pages and the galaxy map; ships, turns and travel follow
 * in part 2. A ruleset whose config is only an identity (a name and a tagline) has no game yet, and start() answers null, the core's word
 * for that: the front page says the realm is being forged and the admin dashboard says no round can start.
 */
final class TradersFamily implements GameFamily
{
    use RulesetPackages;

    public const KEY = 'traders';

    public function key(): string
    {
        return self::KEY;
    }

    /**
     * The running game, or null while the ruleset's config is only an identity (its game is not written yet). A config that tries to be a
     * game and is wrong is a mistake that must be seen, so it is thrown, with every problem listed, and not hidden as "not ready".
     * @throws InvalidRulesetException
     */
    public function start(Database $db, array $ruleset, array $config, ?Clock $clock = null): ?FamilyGame
    {
        $rules = self::playable($ruleset);
        return $rules === null ? null : new Game($db, $rules, $config, $clock ?? new Clock());
    }

    /**
     * The playable ruleset: the class its manifest names (rulesets/<key>/src/<Class>.php, namespace RealmForge\Rulesets\<Key>) when it
     * has one, otherwise ConfigTradersRuleset straight from its config.
     *
     * @param array<string,mixed> $config the ruleset's config (Rulesets::load())
     * @throws InvalidRulesetException when the config is not a whole, sound Traders game
     */
    public static function ruleset(array $config): TradersRulesetInterface
    {
        if (!is_string($config['class'] ?? null)) {
            return new ConfigTradersRuleset($config);
        }
        return self::packageRuleset($config, TradersRulesetInterface::class);
    }

    /**
     * The playable ruleset, or null while its config is only an identity.
     * @param array<string,mixed> $config
     * @throws InvalidRulesetException
     */
    public static function playable(array $config): ?TradersRulesetInterface
    {
        return (new TradersRulesetSchema())->identityOnly($config) ? null : self::ruleset($config);
    }
}
