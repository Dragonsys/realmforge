<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameFamily;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\Rulesets\OrdersRulesetSchema;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\RulesetPackages;

/**
 * The Orders family: sealed-order games on the core's map, where every player writes an order for each unit during the day and the
 * server settles them all at one fixed hour (docs/ORDERS_PLAN.md). A ruleset names it with `"family": "orders"` in its manifest.
 */
final class OrdersFamily implements GameFamily
{
    use RulesetPackages;

    public const KEY = 'orders';

    public function key(): string
    {
        return self::KEY;
    }

    /**
     * The running game, or null while the ruleset's config is only an identity (its game is not written yet). A config that tries to
     * be a game and is wrong is a mistake that must be seen, so it is thrown, with every problem listed, and not hidden as "not
     * ready".
     * @throws InvalidRulesetException
     */
    public function start(Database $db, array $ruleset, array $config, ?Clock $clock = null): ?FamilyGame
    {
        $rules = self::playable($ruleset);
        return $rules === null ? null : new Game($db, $rules, $config, $clock ?? new Clock());
    }

    /**
     * The playable ruleset: the class its manifest names (rulesets/<key>/src/<Class>.php, namespace RealmForge\Rulesets\<Key>) when it
     * has one, otherwise ConfigOrdersRuleset straight from its config.
     *
     * @param array<string,mixed> $config the ruleset's config (Rulesets::load())
     * @throws InvalidRulesetException when the config is not a whole, sound Orders game
     */
    public static function ruleset(array $config): OrdersRulesetInterface
    {
        if (!is_string($config['class'] ?? null)) {
            return new ConfigOrdersRuleset($config);
        }
        return self::packageRuleset($config, OrdersRulesetInterface::class);
    }

    /**
     * The playable ruleset, or null while its config is only an identity.
     * @param array<string,mixed> $config
     * @throws InvalidRulesetException
     */
    public static function playable(array $config): ?OrdersRulesetInterface
    {
        return (new OrdersRulesetSchema())->identityOnly($config) ? null : self::ruleset($config);
    }
}
