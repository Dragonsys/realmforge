<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * What an empire can afford now: for each building, unit, acre of the land market and good of the world market, the
 * price of one with every modifier applied (`each`, as the action charges it), the most it can buy at once (`max`:
 * its resources, and the limits the action checks: free land, building slots and maximums, a unit's maximum and the
 * realm's daily supply, the land market's allowance and stock, the world market's stock) and what it lacks for one
 * (`short`, resource => amount; empty when it has enough). A thing it may not buy at all has max 0 and no shortfall.
 */
final class Afford
{
    public function __construct(private Game $game) {}

    /**
     * The most of something costing $cost each (times $modifier, rounded up as Costs::times() does) that $have pays
     * for, up to $cap.
     * @param array<string,int|float> $cost @param array<string,int> $have
     */
    public static function most(array $cost, float $modifier, array $have, int $cap = EmpireService::MAX_COUNT): int
    {
        $n = $cap;
        foreach ($cost as $resource => $amount) {
            $each = $amount * $modifier;
            if ($each > 0) {
                $n = min($n, (int)floor((($have[$resource] ?? 0) + 1e-9) / $each));
            }
        }
        $n = max(0, $n);
        while ($n > 0 && self::short(Costs::times($cost, $n, $modifier), $have) !== []) {
            $n--; // rounding up may make the last one dearer than the division said
        }
        return $n;
    }

    /**
     * What $have lacks to pay $price.
     * @param array<string,int> $price @param array<string,int> $have
     * @return array<string,int>
     */
    public static function short(array $price, array $have): array
    {
        $out = [];
        foreach ($price as $resource => $amount) {
            if ($amount > ($have[$resource] ?? 0)) {
                $out[$resource] = $amount - ($have[$resource] ?? 0);
            }
        }
        return $out;
    }

    /**
     * Everything at once, as the API gives it.
     * @return array{buildings:array<string,array{each:array<string,int>, max:int, short:array<string,int>}>,
     *     units:array<string,array{each:array<string,int>, max:int, short:array<string,int>}>,
     *     land:?array{each:array<string,int>, max:int, short:array<string,int>},
     *     goods:array<string,array{each:array<string,int>, max:int, short:array<string,int>}>}
     */
    public function of(Empire $e): array
    {
        return ['buildings' => $this->buildings($e), 'units' => $this->units($e), 'land' => $this->land($e), 'goods' => $this->goods($e)];
    }

    /** @return array<string,array{each:array<string,int>, max:int, short:array<string,int>}> */
    public function buildings(Empire $e): array
    {
        $r = $this->game->ruleset;
        $s = $e->state;
        $modifier = $r->modifier($s, 'build_cost');
        // as building does: buildings under way count as built
        $built = $s->buildings;
        foreach ($s->queued() as $k => $n) {
            $built[$k] = ($built[$k] ?? 0) + $n;
        }
        $check = $s->with(['buildings' => $built]);
        $free = Limits::usesAcres($r) ? Limits::free($r, $s) : null;
        $slots = $r->construction()['slots'];
        $out = [];
        foreach ($r->buildings() as $k => $def) {
            $each = Costs::times($def['cost'], 1, $modifier);
            $max = 0;
            if ($r->cannotBuild($check, $k) === null) {
                $max = self::most($def['cost'], $modifier, $s->resources);
                $acres = (int)($def['acres'] ?? 0);
                if ($acres > 0 && $free !== null) {
                    $max = min($max, intdiv(isset($def['land']) ? ($free['types'][$def['land']] ?? 0) : $free['total'], $acres));
                }
                if ($slots !== null && (int)($def['build_turns'] ?? 0) > 0) {
                    $max = min($max, max(0, $slots - array_sum($s->queued())));
                }
                $max = $this->buildable($check, $k, $max);
            }
            $out[$k] = ['each' => $each, 'max' => $max, 'short' => self::short($each, $s->resources)];
        }
        return $out;
    }

    /** The most of a building, up to $max, the ruleset's own checks (such as a maximum) allow one at a time. */
    private function buildable(EmpireState $check, string $building, int $max): int
    {
        $low = min(1, $max);
        $high = $max;
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            $more = $check->with(['buildings' => [$building => ($check->buildings[$building] ?? 0) + $mid - 1] + $check->buildings]);
            if ($this->game->ruleset->cannotBuild($more, $building) === null) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }
        return $low;
    }

    /** @return array<string,array{each:array<string,int>, max:int, short:array<string,int>}> */
    public function units(Empire $e): array
    {
        $g = $this->game;
        $s = $e->state;
        $modifier = $g->ruleset->modifier($s, 'unit_cost');
        $out = [];
        foreach ($g->ruleset->units() as $k => $def) {
            $each = Costs::times($def['cost'], 1, $modifier);
            $max = 0;
            if ($g->military->buyable($k) && $g->ruleset->mayTrain($s, $k)) {
                $max = self::most($def['cost'], $modifier, $s->resources);
                if (isset($def['max'])) {
                    $max = min($max, max(0, (int)$def['max'] - ($s->units[$k] ?? 0)));
                }
                $supply = $g->military->supplyLeft($e->roundId, $k);
                if ($supply !== null) {
                    $max = min($max, $supply);
                }
            }
            $out[$k] = ['each' => $each, 'max' => $max, 'short' => self::short($each, $s->resources)];
        }
        return $out;
    }

    /** @return ?array{each:array<string,int>, max:int, short:array<string,int>} null without a land market */
    public function land(Empire $e): ?array
    {
        $land = $this->game->land;
        $money = $this->game->ruleset->resourceWithRole('money');
        if (!$land->enabled() || $money === null) {
            return null;
        }
        $each = [$money => $land->price($e)];
        $max = min(self::most($each, 1.0, $e->state->resources), $land->allowance($e),
            $land->stock($e->roundId) + $land->starterLeft($e));
        return ['each' => array_filter($each), 'max' => max(0, $max), 'short' => self::short($each, $e->state->resources)];
    }

    /** @return array<string,array{each:array<string,int>, max:int, short:array<string,int>}> the world market's goods */
    public function goods(Empire $e): array
    {
        $g = $this->game;
        $goods = $g->ruleset->worldMarket();
        $money = $g->ruleset->resourceWithRole('money');
        if ($goods === [] || $money === null) {
            return [];
        }
        $s = $e->state;
        $cash = $s->resources[$money] ?? 0;
        $shielded = $g->protection->shields($e, 'market');
        $out = [];
        foreach ($g->market->prices($e) as $k => $p) {
            $each = [$money => $p['buy']];
            $max = 0;
            if (!$shielded) {
                // the price climbs as the stock falls, so look for the most the cash covers
                $cost = fn(int $n): int => $g->market->buyCost($goods[$k], $p['stock'], $s->resources[$k] ?? 0, $n,
                    $g->ruleset->modifier($s, "price.$k"));
                $low = 0;
                $high = min($p['stock'], EmpireService::MAX_COUNT);
                while ($low < $high) {
                    $mid = intdiv($low + $high + 1, 2);
                    if ($cost($mid) <= $cash) {
                        $low = $mid;
                    } else {
                        $high = $mid - 1;
                    }
                }
                $max = $low;
            }
            $out[$k] = ['each' => array_filter($each), 'max' => $max, 'short' => self::short($each, $s->resources)];
        }
        return $out;
    }
}
