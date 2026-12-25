<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\GameError;
use RealmForge\Core\ModuleHost;

/**
 * The module host of the Orders family: a module on API 2 cannot play a move for a player here. Playing a side means writing
 * sealed orders, which a module may do only through the family's own calls once they exist (docs/ORDERS_PLAN.md), and an Orders
 * game has no stake or turn cost for the host to charge. Both entries refuse with `module_off`, which is also what a ruleset with
 * no entry for the module gets.
 */
final class OrdersModuleHost implements ModuleHost
{
    /** @param string $module the module this host is bound to (Game::moduleHost()) */
    public function __construct(private string $module) {}

    public function play(int $userId, string $kind, callable $move, array $options = []): array
    {
        throw new GameError('module_off', ['module' => $this->module]);
    }

    public function forEmpire(int $empireId, callable $change): void
    {
        throw new GameError('module_off', ['module' => $this->module]);
    }
}
