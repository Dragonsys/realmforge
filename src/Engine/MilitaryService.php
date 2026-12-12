<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\GameError;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Training and releasing units (soldiers, agents, mages). Training pays the unit's cost times the unit_cost
 * modifier and takes no turn; releasing refunds the unit's `sell` share of its base cost, rounded down.
 *
 * A unit with `buyable: false` is never trained (it comes from production or the ruleset's own rules), and with
 * `military.buy: false` no unit is; a unit's `max` caps how many an empire may own.
 */
final class MilitaryService
{
    public function __construct(private RulesetInterface $ruleset, private EmpireService $empires) {}

    /** True when units may be bought at all and this one is buyable (its race aside: mayTrain()). */
    public function buyable(string $unit): bool
    {
        return $this->ruleset->military()['buy'] && ($this->ruleset->units()[$unit]['buyable'] ?? true);
    }

    /** @throws GameError unknown, bad_count, not_buyable, wrong_race, unit_max, not_enough */
    public function train(int $empireId, string $unit, int $count): Empire
    {
        $def = $this->ruleset->units()[$unit] ?? throw new GameError('unknown', ['item' => $unit]);
        EmpireService::checkCount($count);
        if (!$this->buyable($unit)) {
            throw new GameError('not_buyable', ['unit' => $unit]);
        }
        return $this->empires->change($empireId, function (Empire $e) use ($def, $unit, $count): void {
            if (!$this->ruleset->mayTrain($e->state, $unit)) {
                throw new GameError('wrong_race', ['unit' => $unit]);
            }
            if (isset($def['max']) && ($e->state->units[$unit] ?? 0) + $count > $def['max']) {
                throw new GameError('unit_max', ['unit' => $unit, 'max' => $def['max']]);
            }
            $price = Costs::times($def['cost'], $count, $this->ruleset->modifier($e->state, 'unit_cost'));
            $s = Costs::pay($e->state, $price);
            $e->state = $s->with(['units' => [$unit => ($s->units[$unit] ?? 0) + $count] + $s->units]);
        });
    }

    /** @throws GameError unknown, bad_count, too_few */
    public function release(int $empireId, string $unit, int $count): Empire
    {
        $def = $this->ruleset->units()[$unit] ?? throw new GameError('unknown', ['item' => $unit]);
        EmpireService::checkCount($count);
        return $this->empires->change($empireId, function (Empire $e) use ($def, $unit, $count): void {
            $have = $e->state->units[$unit] ?? 0;
            if ($have < $count) {
                throw new GameError('too_few', ['unit' => $unit, 'have' => $have]);
            }
            $refund = [];
            foreach ($def['cost'] as $resource => $amount) {
                $back = (int)floor($amount * $count * ($def['sell'] ?? 0) + 1e-9);
                if ($back > 0) {
                    $refund[$resource] = $back;
                }
            }
            $units = $e->state->units;
            $units[$unit] = $have - $count;
            $e->state = Costs::receive($e->state->with(['units' => array_filter($units)]), $refund);
        });
    }
}
