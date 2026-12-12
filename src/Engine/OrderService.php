<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * Orders that travel (the ruleset's `orders`): the units leave home when the order is sent, so they can't defend it,
 * and the order takes effect when it arrives, travel_minutes later. A timed task resolves the orders that have
 * arrived, each in its own transaction: the effect applies, the survivors come home, the order is gone.
 *
 * Phase 5 has one effect, explore (claim acres_per_unit acres of land_type for each unit sent, losing a share of the
 * units on the way). Phase 6 adds attacks.
 */
final class OrderService
{
    /** Most orders one run resolves; the rest wait for the next run. */
    public const BATCH = 200;

    /** Most units of one kind an order may take. */
    public const MAX_UNITS = 1000000;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireService $empires,
        private TurnService $turns,
        private NewsService $news,
        private Clock $clock,
    ) {}

    public function enabled(): bool
    {
        return $this->ruleset->orders() !== [];
    }

    /**
     * Send an order now, paying its turns (DailyTurns, each running an economy tick) or action turns
     * (ContinuousWithActions). In WorldCalendar an
     * order is planned as a day's action instead (CalendarService::plan).
     *
     * @param array<string,int> $units unit key => count
     * @throws GameError plan_orders, unknown, bad_count, wrong_unit, no_turns, too_few
     */
    public function send(int $empireId, string $order, array $units): Empire
    {
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            throw new GameError('plan_orders');
        }
        $units = $this->checkUnits($order, $units);
        $cost = (int)($this->ruleset->orders()[$order]['turns'] ?? 1);
        return $this->empires->change($empireId, function (Empire $e) use ($order, $units, $cost): void {
            $this->turns->pay($e, $cost);
            $this->dispatch($e, $order, $units, $this->clock->now());
        });
    }

    /**
     * Check an order and its units before sending or planning it.
     * @param array<string,mixed> $units unit key => count
     * @return array<string,int> the units, with the empty ones left out
     * @throws GameError unknown, bad_count, wrong_unit, no_units
     */
    public function checkUnits(string $order, array $units): array
    {
        $def = $this->ruleset->orders()[$order] ?? throw new GameError('unknown', ['item' => $order]);
        $allowed = $def['units'] === 'all' ? array_keys($this->ruleset->units()) : $def['units'];
        $out = [];
        foreach ($units as $unit => $count) {
            $count = is_int($count) ? $count : (is_string($count) && ctype_digit($count) ? (int)$count : -1);
            if ($count === 0) {
                continue;
            }
            if ($count < 0 || $count > self::MAX_UNITS) {
                throw new GameError('bad_count');
            }
            if (!in_array($unit, $allowed, true)) {
                throw new GameError('wrong_unit', ['unit' => (string)$unit, 'action' => $order, 'units' => array_values($allowed)]);
            }
            $out[(string)$unit] = $count;
        }
        if ($out === []) {
            throw new GameError('no_units', ['action' => $order, 'units' => array_values($allowed)]);
        }
        return $out;
    }

    /**
     * Inside an empire's change: take the units from home and put the order on its way, leaving at $at.
     * @param array<string,int> $units checked by checkUnits()
     * @throws GameError too_few
     */
    public function dispatch(Empire $e, string $order, array $units, int $at): void
    {
        $home = $e->state->units;
        foreach ($units as $unit => $count) {
            $have = $home[$unit] ?? 0;
            if ($have < $count) {
                throw new GameError('too_few', ['unit' => $unit, 'have' => $have]);
            }
            $home[$unit] = $have - $count;
        }
        $e->state = $e->state->with(['units' => $home]);
        $minutes = (int)$this->ruleset->orders()[$order]['travel_minutes'];
        $this->db->execute(
            'INSERT INTO empire_orders (empire_id, order_key, units, sent_at, arrives_at)
             VALUES (:empire, :order, :units, :sent, :arrives)',
            ['empire' => $e->id, 'order' => $order, 'units' => (string)json_encode($units, JSON_THROW_ON_ERROR),
                'sent' => $at, 'arrives' => $at + $minutes * 60]
        );
        $this->news->post($e->roundId, $e->id, 'order_sent',
            ['order' => $order, 'units' => array_sum($units), 'minutes' => $minutes], false, $e->name);
    }

    /**
     * The empire's orders on their way, soonest first.
     * @return list<array{order_id:int, order:string, units:array<string,int>, sent_at:int, arrives_at:int}>
     */
    public function outgoing(int $empireId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT order_id, order_key, units, sent_at, arrives_at FROM empire_orders WHERE empire_id = :id
             ORDER BY arrives_at, order_id',
            ['id' => $empireId]
        ) as $row) {
            $out[] = ['order_id' => (int)$row['order_id'], 'order' => (string)$row['order_key'],
                'units' => self::unitsOf((string)$row['units']), 'sent_at' => (int)$row['sent_at'],
                'arrives_at' => (int)$row['arrives_at']];
        }
        return $out;
    }

    /**
     * Resolve the orders that have arrived, oldest first, up to $limit, each in its own transaction. One order failing
     * doesn't stop the others; the run then reports the failures.
     * @return int orders resolved
     */
    public function resolve(int $limit = self::BATCH): int
    {
        $due = $this->db->fetchAll(
            'SELECT order_id, empire_id FROM empire_orders WHERE arrives_at <= :now ORDER BY arrives_at, order_id LIMIT '
                . max(1, min(1000, $limit)),
            ['now' => $this->clock->now()]
        );
        $done = 0;
        $failed = [];
        foreach ($due as $row) {
            try {
                $this->empires->change((int)$row['empire_id'], fn(Empire $e) => $this->arrive($e, (int)$row['order_id']));
                $done++;
            } catch (\Throwable $ex) {
                $failed[] = "order {$row['order_id']}: {$ex->getMessage()}";
            }
        }
        if ($failed !== []) {
            throw new \RuntimeException('resolved ' . $done . ', failed ' . implode('; ', $failed));
        }
        return $done;
    }

    /** Inside the sender's change: apply the order's effect and bring the survivors home. */
    private function arrive(Empire $e, int $orderId): void
    {
        $row = $this->db->fetchOne(
            'SELECT order_key, units FROM empire_orders WHERE order_id = :id FOR UPDATE', ['id' => $orderId]
        );
        if ($row === null) {
            return; // another run resolved it
        }
        $this->db->execute('DELETE FROM empire_orders WHERE order_id = :id', ['id' => $orderId]);
        $key = (string)$row['order_key'];
        $sent = self::unitsOf((string)$row['units']);
        $def = $this->ruleset->orders()[$key] ?? null;
        $loss = (float)($def['loss'] ?? 0);
        $home = $e->state->units;
        $lost = 0;
        foreach ($sent as $unit => $count) {
            $dead = $def === null ? 0 : min($count, (int)round($count * $loss));
            $lost += $dead;
            $home[$unit] = ($home[$unit] ?? 0) + $count - $dead;
        }
        $changes = ['units' => $home];
        $acres = 0;
        if (($def['effect'] ?? null) === 'explore') {
            $acres = (int)floor(array_sum($sent) * (float)$def['acres_per_unit']);
            $type = (string)$def['land_type'];
            $changes['land'] = [$type => ($e->state->land[$type] ?? 0) + $acres] + $e->state->land;
        }
        $e->state = $e->state->with($changes);
        $this->news->post($e->roundId, $e->id, 'order_back', ['order' => $key, 'acres' => $acres, 'lost' => $lost],
            false, $e->name);
    }

    /** @return array<string,int> */
    private static function unitsOf(string $json): array
    {
        $units = json_decode($json, true);
        return is_array($units) ? array_map('intval', $units) : [];
    }
}
