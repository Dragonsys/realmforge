<?php

declare(strict_types=1);

namespace RealmForge\Rulesets\Reedmere;

use RealmForge\Core\ComputerContext;
use RealmForge\Core\ComputerMove;
use RealmForge\Core\ComputerStrategy;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * A strategy for the tests of the computer players service (OrdersComputerPlayersTest), named by `computer.strategy` of the Reedmere
 * ruleset: on its first pass it asks for an order the game refuses, and once it has been shown that refusal it falls back to a hold,
 * as the built-in Orders strategy does. With `$stubborn` set it keeps asking for the refused order and never falls back. Every call to
 * decide() is counted in `$calls`.
 */
final class ScriptedStrategy implements ComputerStrategy
{
    public static int $calls = 0;
    public static bool $stubborn = false;

    public function __construct(OrdersRulesetInterface $ruleset) {}

    public function decide(ComputerContext $context): array
    {
        self::$calls++;
        $side = $context->view['side'] ?? null;
        $unit = is_array($side) ? ($side['units'][0]['unit_id'] ?? null) : null;
        if ($unit === null || ($side['orders'] ?? []) !== []) {
            return [];
        }
        if ($context->refused === [] || self::$stubborn) {
            return [new ComputerMove('set_order', ['unit' => $unit, 'type' => 'move', 'to' => '99_99'], 'a move onto no place')];
        }
        return [new ComputerMove('set_order', ['unit' => $unit, 'type' => 'hold'], 'falls back to a hold')];
    }
}
