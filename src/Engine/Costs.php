<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\GameError;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Prices: a cost map times a count and a modifier, and paying it from an empire's resources; and goods (resources and
 * units) moving between empires.
 */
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

    /**
     * Pay goods that may be units as well as resources (keys in $units are units).
     * @param array<string,int> $goods
     * @param array<array-key,mixed> $units the ruleset's units
     * @throws GameError not_enough
     */
    public static function payGoods(EmpireState $s, array $goods, array $units): EmpireState
    {
        [$resources, $troops] = self::split($goods, $units);
        $s = self::pay($s, $resources);
        $have = $s->units;
        foreach ($troops as $unit => $n) {
            if (($have[$unit] ?? 0) < $n) {
                throw new GameError('not_enough', ['resource' => $unit, 'need' => $n, 'have' => $have[$unit] ?? 0]);
            }
            $have[$unit] -= $n;
        }
        return $troops === [] ? $s : $s->with(['units' => $have]);
    }

    /**
     * Receive goods that may be units as well as resources.
     * @param array<string,int> $goods
     * @param array<array-key,mixed> $units the ruleset's units
     */
    public static function receiveGoods(EmpireState $s, array $goods, array $units): EmpireState
    {
        [$resources, $troops] = self::split($goods, $units);
        $s = self::receive($s, $resources);
        $have = $s->units;
        foreach ($troops as $unit => $n) {
            $have[$unit] = ($have[$unit] ?? 0) + $n;
        }
        return $troops === [] ? $s : $s->with(['units' => $have]);
    }

    /**
     * Goods arriving from another empire, through the ruleset's onTransfer hook: the receiver's state once it has them.
     * The hook may only keep or shrink what was sent.
     * @param array<string,int> $goods
     */
    public static function arrive(RulesetInterface $ruleset, array $goods, EmpireState $from, EmpireState $to, string $kind): EmpireState
    {
        $out = $ruleset->onTransfer($goods, $from, $to, $kind);
        $arrived = [];
        foreach ($out['goods'] as $key => $n) {
            if (isset($goods[$key]) && $n > 0) {
                $arrived[$key] = min((int)$n, $goods[$key]);
            }
        }
        return self::receiveGoods($out['to'], $arrived, $ruleset->units());
    }

    /**
     * @param array<string,int> $goods
     * @param array<array-key,mixed> $units
     * @return array{0:array<string,int>, 1:array<string,int>} resources, units
     */
    private static function split(array $goods, array $units): array
    {
        $resources = [];
        $troops = [];
        foreach ($goods as $key => $n) {
            if (isset($units[$key])) {
                $troops[$key] = $n;
            } else {
                $resources[$key] = $n;
            }
        }
        return [$resources, $troops];
    }
}
