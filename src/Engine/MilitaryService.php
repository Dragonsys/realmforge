<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Training and releasing units (soldiers, agents, mages). Training pays the unit's cost times the unit_cost
 * modifier and takes no turn; releasing refunds the unit's `sell` share of its base cost, rounded down.
 *
 * A unit with `buyable: false` is never trained (it comes from production or the ruleset's own rules), and with
 * `military.buy: false` no unit is; a unit's `max` caps how many an empire may own.
 *
 * A unit in `military.market` comes from a supply the whole round shares: that many may be trained a day (UTC), and
 * the count starts again each day. It is kept per round and unit in `military_market`.
 */
final class MilitaryService
{
    public function __construct(
        private RulesetInterface $ruleset,
        private EmpireService $empires,
        private ?Database $db = null,
        private ?Clock $clock = null,
        private ?Management $management = null,
    ) {}

    /** How many of a unit the round may still train today; null when it has no daily supply. */
    public function supplyLeft(int $roundId, string $unit): ?int
    {
        $supply = $this->ruleset->military()['market'][$unit] ?? null;
        if ($supply === null || $this->db === null) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT day, sold FROM military_market WHERE round_id = :r AND unit = :u',
            ['r' => $roundId, 'u' => $unit]);
        $sold = $row !== null && (int)$row['day'] === $this->day() ? (int)$row['sold'] : 0;
        return max(0, $supply - $sold);
    }

    /**
     * Take units from the round's daily supply, inside the training's transaction.
     * @throws GameError unit_supply
     */
    private function draw(int $roundId, string $unit, int $count): void
    {
        $supply = $this->ruleset->military()['market'][$unit] ?? null;
        if ($supply === null || $this->db === null) {
            return;
        }
        $day = $this->day();
        $this->db->execute('INSERT INTO military_market (round_id, unit, day, sold) VALUES (:r, :u, :d, 0)
            ON DUPLICATE KEY UPDATE sold = IF(day = :d2, sold, 0), day = :d3',
            ['r' => $roundId, 'u' => $unit, 'd' => $day, 'd2' => $day, 'd3' => $day]);
        $sold = (int)$this->db->fetchValue('SELECT sold FROM military_market WHERE round_id = :r AND unit = :u FOR UPDATE',
            ['r' => $roundId, 'u' => $unit]);
        if ($sold + $count > $supply) {
            throw new GameError('unit_supply', ['unit' => $unit, 'left' => max(0, $supply - $sold)]);
        }
        $this->db->execute('UPDATE military_market SET sold = sold + :n WHERE round_id = :r AND unit = :u',
            ['n' => $count, 'r' => $roundId, 'u' => $unit]);
    }

    private function day(): int
    {
        return intdiv($this->clock?->now() ?? time(), 86400);
    }

    /** True when units may be bought at all and this one is buyable (its race aside: mayTrain()). */
    public function buyable(string $unit): bool
    {
        return $this->ruleset->military()['buy'] && ($this->ruleset->units()[$unit]['buyable'] ?? true);
    }

    /**
     * Train units, paying the turns `management.train` costs.
     * @throws GameError unknown, bad_count, not_buyable, wrong_race, unit_max, unit_supply, not_enough, no_turns, plan_it
     */
    public function train(int $empireId, string $unit, int $count): Empire
    {
        isset($this->ruleset->units()[$unit]) || throw new GameError('unknown', ['item' => $unit]);
        EmpireService::checkCount($count);
        return $this->empires->change($empireId, function (Empire $e) use ($unit, $count): void {
            $this->management?->charge($e, 'train');
            $this->trainIn($e, $unit, $count);
        });
    }

    /**
     * train() on an empire already locked for change, without the turns (planned training in WorldCalendar).
     * @throws GameError unknown, bad_count, not_buyable, wrong_race, unit_max, unit_supply, not_enough
     */
    public function trainIn(Empire $e, string $unit, int $count): void
    {
        $def = $this->ruleset->units()[$unit] ?? throw new GameError('unknown', ['item' => $unit]);
        EmpireService::checkCount($count);
        if (!$this->buyable($unit)) {
            throw new GameError('not_buyable', ['unit' => $unit]);
        }
        if (!$this->ruleset->mayTrain($e->state, $unit)) {
            throw new GameError('wrong_race', ['unit' => $unit]);
        }
        if (isset($def['max']) && ($e->state->units[$unit] ?? 0) + $count > $def['max']) {
            throw new GameError('unit_max', ['unit' => $unit, 'max' => $def['max']]);
        }
        $price = Costs::times($def['cost'], $count, $this->ruleset->modifier($e->state, 'unit_cost'));
        $s = Costs::pay($e->state, $price);
        $this->draw($e->roundId, $unit, $count);
        $e->state = $s->with(['units' => [$unit => ($s->units[$unit] ?? 0) + $count] + $s->units]);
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
