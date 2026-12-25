<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameFamily;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\Rulesets\OrdersRulesetSchema;
use RealmForge\Rulesets\InvalidRulesetException;

/**
 * The Orders family: sealed-order games on the core's map, where every player writes an order for each unit during the day and the
 * server settles them all at one fixed hour (docs/ORDERS_PLAN.md). A ruleset names it with `"family": "orders"` in its manifest.
 */
final class OrdersFamily implements GameFamily
{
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

    public function viewDir(string $ruleset): ?string
    {
        $path = Rulesets::path($ruleset);
        return $path !== null && is_dir("$path/views") ? "$path/views" : null;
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
        $key = (string)$config['key'];
        self::autoload('RealmForge\\Rulesets\\' . ucfirst($key) . '\\', (string)Rulesets::path($key) . '/src');
        $class = 'RealmForge\\Rulesets\\' . ucfirst($key) . '\\' . $config['class'];
        if (!class_exists($class)) {
            throw new \LogicException("$class is not in the ruleset's src/{$config['class']}.php");
        }
        $ruleset = new $class($config);
        if (!$ruleset instanceof OrdersRulesetInterface) {
            throw new \LogicException("$class must implement " . OrdersRulesetInterface::class);
        }
        return $ruleset;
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
}
