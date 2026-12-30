<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * The Orders family's game pages by their engine paths: every route Game::routes() registers, which a ruleset's `paths` section
 * may rename (docs/RULESETS.md#paths). A {name} is a placeholder. OrdersRulesetSchema checks the map against this list, and
 * Game::routes() registers exactly these, so the two cannot drift.
 */
final class OrdersPaths
{
    /** @var list<array{0:string, 1:string}> method and engine path */
    public const ROUTES = [
        ['GET', '/orders'],
        ['POST', '/orders/join'],
        ['POST', '/orders/order'],
        ['POST', '/orders/side-order'],
        ['POST', '/orders/rename'],
        ['GET', '/reports'],
        ['GET', '/reports/{turn}'],
    ];

    /** @return list<string> the engine paths, each once */
    public static function paths(): array
    {
        return array_values(array_unique(array_column(self::ROUTES, 1)));
    }
}
