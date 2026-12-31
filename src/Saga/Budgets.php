<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * The arithmetic of a character's daily budgets for anything that costs some: a walk into a place, meeting a monster, challenging another
 * character. A cost is budget key => amount, as the ruleset's config gives it.
 */
final class Budgets
{
    /**
     * The first budget a cost asks more of than is left: its key, what is needed and what is there; null when it can all be paid.
     * @param array<string,int> $cost
     * @param array<string,int> $budgets
     * @return ?array{budget:string, need:int, have:int}
     */
    public static function short(array $cost, array $budgets): ?array
    {
        foreach ($cost as $budget => $amount) {
            if (($budgets[$budget] ?? 0) < $amount) {
                return ['budget' => $budget, 'need' => $amount, 'have' => $budgets[$budget] ?? 0];
            }
        }
        return null;
    }

    /**
     * The budgets with a cost taken from them. The caller has checked with short() that it can be paid.
     * @param array<string,int> $cost
     * @param array<string,int> $budgets
     * @return array<string,int>
     */
    public static function spend(array $cost, array $budgets): array
    {
        foreach ($cost as $budget => $amount) {
            $budgets[$budget] = ($budgets[$budget] ?? 0) - $amount;
        }
        return $budgets;
    }
}
