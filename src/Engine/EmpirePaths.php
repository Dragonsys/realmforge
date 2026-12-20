<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * The empire family's game pages by their engine paths: every route Game::routes() registers, which a ruleset's `paths` section
 * may rename (docs/RULESETS.md#paths). A {name} is a placeholder. Rulesets\RulesetSchema checks the map against this list, and
 * Game::routes() registers exactly these, so the two cannot drift.
 */
final class EmpirePaths
{
    /** @var list<array{0:string, 1:string}> method and engine path */
    public const ROUTES = [
        ['GET', '/empire'],
        ['POST', '/empire/new'],
        ['POST', '/empire/restart'],
        ['POST', '/empire/abdicate'],
        ['POST', '/empire/turns'],
        ['POST', '/empire/build'],
        ['POST', '/empire/train'],
        ['POST', '/empire/release'],
        ['POST', '/empire/land'],
        ['POST', '/empire/tax'],
        ['GET', '/empire/war'],
        ['GET', '/empire/plans'],
        ['GET', '/empire/diplomacy'],
        ['GET', '/empire/market'],
        ['GET', '/empire/bank'],
        ['GET', '/empire/offers'],
        ['POST', '/empire/offers/{id}/accept'],
        ['POST', '/empire/offers/{id}/decline'],
        ['GET', '/messages'],
        ['GET', '/messages/{id}'],
        ['POST', '/empire/act/{action}'],
        ['GET', '/empire/actions'],
        ['GET', '/empire/actions/{page}'],
    ];

    /** @return list<string> the engine paths, each once */
    public static function paths(): array
    {
        return array_values(array_unique(array_column(self::ROUTES, 1)));
    }
}
