<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\ClosedModuleHost;

/**
 * The module host of the Orders family: a module on API 2 cannot play a move for a player here. Playing a side means writing
 * sealed orders, which a module may do only through the family's own calls once they exist (docs/ORDERS_PLAN.md), and an Orders
 * game has no stake or turn cost for the host to charge. Both entries refuse with `module_off`, which is also what a ruleset with
 * no entry for the module gets.
 */
final class OrdersModuleHost extends ClosedModuleHost {}
