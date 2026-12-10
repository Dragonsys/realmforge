<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\GameError;

/** Prices: a cost map times a count and a modifier, and paying it from an empire's resources. */
final class Costs
{
    /**
     * @param array<string,int|float> $cost resource => amount for one
     * @return array<string,int> resource => whole amount for $count, rounded up
     */
    public static function times(array $cost, int $count, float $modifier = 1.0): array
    {
        $out = [];
        foreach ($cost as $resource => $amount) {
            $total = (int)ceil($amount * $count * $modifier - 1e-9);
            if ($total > 0) {
                $out[$resource] = $total;
            }
        }
        return $out;
    }

    /**
     * The state after paying; refuses the whole payment when any resource is short.
     * @param array<string,int> $price
     * @throws GameError not_enough (resource, need, have)
     */
    public static function pay(EmpireState $s, array $price): EmpireState
    {
        $resources = $s->resources;
        foreach ($price as $resource => $amount) {
            $have = $resources[$resource] ?? 0;
            if ($have < $amount) {
                throw new GameError('not_enough', ['resource' => $resource, 'need' => $amount, 'have' => $have]);
            }
            $resources[$resource] = $have - $amount;
        }
        return $s->with(['resources' => $resources]);
    }

    /**
     * @param array<string,int> $amounts
     */
    public static function receive(EmpireState $s, array $amounts): EmpireState
    {
        $resources = $s->resources;
        foreach ($amounts as $resource => $amount) {
            $resources[$resource] = ($resources[$resource] ?? 0) + $amount;
        }
        return $s->with(['resources' => $resources]);
    }
}
