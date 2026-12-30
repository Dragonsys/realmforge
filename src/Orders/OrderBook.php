<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\Hooks;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * The sealed orders of the open turn (docs/ORDERS_PLAN.md#units-and-orders): writing, changing, clearing and reading them.
 *
 * A unit has at most one order for a turn, and only the latest is kept, with a revision count and the time of the last change.
 * Every change runs in one transaction that first locks the turn's row `FOR UPDATE`, the row a settlement locks as well. A write
 * that arrives once the deadline (less the ruleset's `lock_seconds`) has passed, or after a settlement began, is refused with
 * `turn_closed` and saves nothing, and a request with several orders is all or none.
 *
 * An order is checked here only against what its writer could know: that the unit is theirs and alive, that its shape is right,
 * that it names places next to the unit that the unit's type may enter. Whether a place is empty or occupied is never asked, since
 * refusing on it would tell the writer what stands there; the settlement checks the orders again against the real board.
 *
 * A side may also give orders no unit carries (an extra type with `scope: side`, docs/ORDERS_PLAN.md#orders-a-side-gives-without-a-unit):
 * a few for each type (`per_turn`), each in a numbered slot, written and taken back under the same lock and with the same refusals.
 *
 * Sealing: every read here is for one side, named by the caller, and nothing reads another side's orders of an open turn. The only
 * summary that spans sides, progress(), holds counts and the names of sides with no order.
 */
final class OrderBook
{
    /** The core order types. Anything else must be one the ruleset declared as extra. */
    private const SHAPES = ['hold', 'move', 'support'];

    /** The most the JSON of an order's own values may take, as stored (the column is TEXT). */
    private const MAX_EXTRA = 65535;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private TurnClock $turnClock,
        private OrdersRulesetInterface $ruleset,
        private RoundMap $facts,
        private UnitService $units,
        private SideStore $sides,
        private Hooks $hooks,
        private GameMap $map,
    ) {}

    // ------------------------------------------------------------------ writing

    /**
     * Write or replace the orders of some of a side's units for the open turn, all of them or none. The units not named keep their
     * orders. An order that is the same as the unit's current one changes nothing (not its revision, not its time).
     * @param list<OrderDraft> $drafts
     * @return list<array<string,mixed>> the orders as stored, one for each draft, in the order given
     * @throws GameError no_side, side_out, turn_closed, not_your_unit, unit_gone, bad_order, bad_place, not_adjacent, blocked_terrain,
     *     cannot_move, support_off, too_many_choices, place_needed (an extra order that takes a place and names none), or the key the
     *     ruleset's checkOrder() gives
     */
    public function set(int $roundId, int $sideId, array $drafts): array
    {
        return $this->db->transaction(function () use ($roundId, $sideId, $drafts): array {
            $turnNo = $this->lockOpenTurn($roundId, $sideId);
            $own = $this->units->owned($roundId, $sideId);
            $seen = [];
            $rows = [];
            foreach ($drafts as $draft) {
                if (isset($seen[$draft->unit])) {
                    throw new GameError('bad_order');   // two orders for one unit in one request
                }
                $seen[$draft->unit] = true;
                $rows[] = ['unit' => $draft->unit] + $this->check($roundId, $sideId, $draft, $own);
            }
            $current = $this->rows($roundId, $turnNo, $sideId);
            $changed = [];
            foreach ($rows as $row) {
                $now = $this->clock->now();
                $before = $current[$row['unit']] ?? null;
                if ($before !== null && self::same($before, $row)) {
                    continue;
                }
                $values = ['r' => $roundId, 'n' => $turnNo, 'u' => $row['unit'], 't' => $row['type'], 'p' => $row['place'], 'f' => $row['from'],
                    're' => $row['retreat'] === [] ? null : json_encode($row['retreat'], JSON_THROW_ON_ERROR),
                    'x' => $row['extra'] === [] ? null : json_encode($row['extra'], JSON_THROW_ON_ERROR), 'now' => $now];
                if ($before === null) {
                    $this->db->execute('INSERT INTO ord_orders (round_id, turn_no, unit_id, side_id, type, place, from_place, retreat, extra, revision, updated_at)
                        VALUES (:r, :n, :u, :s, :t, :p, :f, :re, :x, 1, :now)', $values + ['s' => $sideId]);
                } else {
                    $this->db->execute('UPDATE ord_orders SET type = :t, place = :p, from_place = :f, retreat = :re, extra = :x, revision = revision + 1,
                        updated_at = :now WHERE round_id = :r AND turn_no = :n AND unit_id = :u', $values);
                }
                $changed[] = $row['unit'];
            }
            if ($changed !== []) {
                $this->sides->wake($sideId);
                $this->hooks->fire('orders.set', ['round_id' => $roundId, 'turn_no' => $turnNo, 'side_id' => $sideId, 'units' => $changed,
                    'slots' => [], 'cleared' => false]);
            }
            $stored = $this->rows($roundId, $turnNo, $sideId);
            return array_map(static fn(OrderDraft $d): array => self::shown($d->unit, $stored[$d->unit]), $drafts);
        });
    }

    /**
     * Take back the orders of some of a side's units for the open turn, so they hold. A unit with no order is left as it is.
     * @param list<int> $unitIds
     * @return int how many orders there were to take back
     * @throws GameError no_side, side_out, turn_closed, not_your_unit, unit_gone
     */
    public function clear(int $roundId, int $sideId, array $unitIds): int
    {
        return $this->db->transaction(function () use ($roundId, $sideId, $unitIds): int {
            $turnNo = $this->lockOpenTurn($roundId, $sideId);
            $own = $this->units->owned($roundId, $sideId);
            foreach ($unitIds as $id) {
                if (!isset($own[$id])) {
                    throw new GameError('not_your_unit');
                }
                if ($own[$id]['status'] !== 'active') {
                    throw new GameError('unit_gone');
                }
            }
            return $this->drop($roundId, $turnNo, $sideId, array_values(array_unique($unitIds)));
        });
    }

    /**
     * Take back every order of the side for the open turn, those of its units and those it gave as a whole.
     * @return int how many orders there were to take back
     * @throws GameError no_side, side_out, turn_closed
     */
    public function clearAll(int $roundId, int $sideId): int
    {
        return $this->db->transaction(function () use ($roundId, $sideId): int {
            $turnNo = $this->lockOpenTurn($roundId, $sideId);
            return $this->drop($roundId, $turnNo, $sideId, null);
        });
    }

    /** @param ?list<int> $unitIds null for all of the side's, its side orders too */
    private function drop(int $roundId, int $turnNo, int $sideId, ?array $unitIds): int
    {
        $gone = [];
        foreach ($this->rows($roundId, $turnNo, $sideId) as $unit => $row) {
            if ($unitIds === null || in_array($unit, $unitIds, true)) {
                $gone[] = $unit;
            }
        }
        foreach ($gone as $unit) {
            $this->db->execute('DELETE FROM ord_orders WHERE round_id = :r AND turn_no = :n AND unit_id = :u', ['r' => $roundId, 'n' => $turnNo, 'u' => $unit]);
        }
        $slots = $unitIds === null ? $this->dropSide($roundId, $turnNo, $sideId, null) : [];
        if ($gone !== [] || $slots !== []) {
            $this->hooks->fire('orders.set', ['round_id' => $roundId, 'turn_no' => $turnNo, 'side_id' => $sideId, 'units' => $gone, 'slots' => $slots,
                'cleared' => true]);
        }
        return count($gone) + count($slots);
    }

    /**
     * The first steps of every change, inside its transaction: the side must exist and be in play, and the turn's row is locked and
     * must still be open with its orders open (the deadline less the lock has not been reached). A settlement holds the same row, so
     * a change that arrives during one waits and then finds the turn settled.
     * @return int the open turn's number
     * @throws GameError no_side, side_out, turn_closed
     */
    private function lockOpenTurn(int $roundId, int $sideId): int
    {
        $status = $this->db->fetchValue('SELECT status FROM ord_sides WHERE side_id = :s AND round_id = :r', ['s' => $sideId, 'r' => $roundId]);
        if ($status === null) {
            throw new GameError('no_side');
        }
        if ($status === 'out') {
            throw new GameError('side_out');
        }
        $latest = $this->db->fetchValue('SELECT MAX(turn_no) FROM ord_turns WHERE round_id = :r', ['r' => $roundId]);
        if ($latest === null) {
            throw new GameError('turn_closed');
        }
        $turn = $this->db->fetchOne('SELECT status, deadline FROM ord_turns WHERE round_id = :r AND turn_no = :n FOR UPDATE',
            ['r' => $roundId, 'n' => (int)$latest]);
        if ($turn === null || $turn['status'] !== 'open' || !$this->turnClock->ordersOpen((int)$turn['deadline'], $this->clock->now())) {
            throw new GameError('turn_closed');
        }
        return (int)$latest;
    }

    // ------------------------------------------------------------------ checking what the writer could know

    /**
     * A refusal that names a place: the place's key as the player wrote it (`place`) and its name as the map shows it (`place_name`; the key
     * itself for one the map does not have). The answers wording a refusal read `place_name`; `place` stays for whatever reads the key.
     */
    private function refusal(int $roundId, string $key, ?string $place): GameError
    {
        if ($place === null) {
            return new GameError($key);
        }
        return new GameError($key, ['place' => $place, 'place_name' => $this->map->placeNames($roundId)[$place] ?? $place]);
    }

    /**
     * An order checked and put in the form it is stored in.
     * @param array<int,array{type:string, status:string, place:?string}> $own the side's units
     * @return array{type:string, place:?string, from:?string, retreat:list<string>, extra:array<string,mixed>}
     */
    private function check(int $roundId, int $sideId, OrderDraft $d, array $own): array
    {
        $unit = $own[$d->unit] ?? throw new GameError('not_your_unit');
        if ($unit['status'] !== 'active' || $unit['place'] === null) {
            throw new GameError('unit_gone');
        }
        $kinds = $this->ruleset->orderTypes();
        if (!in_array($d->type, $kinds['types'], true)) {
            throw new GameError($d->type === 'support' ? 'support_off' : 'bad_order');
        }
        $facts = $this->facts->of($roundId);
        $type = $this->ruleset->unitTypes()[$unit['type']];
        $named = fn(string $place) => $this->nearby($roundId, $facts, $unit['place'], $type['terrain'], $place);
        $row = ['type' => $d->type, 'place' => null, 'from' => null, 'retreat' => [], 'extra' => []];

        if (!in_array($d->type, self::SHAPES, true)) {
            if (isset($this->ruleset->sideOrders()[$d->type])) {
                throw new GameError('bad_order');   // an order a side gives as a whole is not carried by a unit
            }
            $this->unitExtra($roundId, $facts, $unit, $type['terrain'], $d);
            $refusal = $this->ruleset->checkOrder($d, $this->viewOf($roundId, $sideId, $facts, $own));
            if ($refusal !== null) {
                throw $this->refusal($roundId, $refusal, $d->to ?? $d->at);
            }
            return ['place' => $d->to ?? $d->at, 'from' => $d->from, 'retreat' => [], 'extra' => $d->extra] + $row;
        }

        if ($d->type === 'hold') {
            if ($d->to !== null || $d->at !== null || $d->from !== null) {
                throw new GameError('bad_order');
            }
        } elseif ($d->type === 'move') {
            if ($d->to === null || $d->at !== null || $d->from !== null) {
                throw new GameError('bad_order');
            }
            if (!$type['moves']) {
                throw new GameError('cannot_move');
            }
            $named($d->to);
            $row['place'] = $d->to;
        } elseif ($d->at !== null && $d->to === null && $d->from === null) {
            $named($d->at);   // a support of a hold
            $row['place'] = $d->at;
        } elseif ($d->at === null && $d->to !== null && $d->from !== null) {
            $named($d->to);   // a support of a move: the supporter neighbours the place entered, and the mover neighbours it too
            $this->exists($roundId, $facts, $unit['place'], $d->from);
            if ($d->from === $d->to) {
                throw new GameError('bad_order');
            }
            if (!in_array($d->from, $facts['adjacent'][$d->to] ?? [], true)) {
                throw $this->refusal($roundId, 'not_adjacent', $d->from);
            }
            $row['place'] = $d->to;
            $row['from'] = $d->from;
        } else {
            throw new GameError('bad_order');
        }

        if ($d->retreat !== []) {
            $row['retreat'] = $this->retreat($roundId, $facts, $unit['place'], $type['terrain'], $d->retreat);
        }
        return $row;
    }

    /**
     * What the engine can check of the place of an extra order given to a unit, as the ruleset's `orders.extra` says it takes one
     * (`unitOrders()`): `none` takes no place, `adjacent` needs one next to the unit that its type may enter (as a move does), `any` needs
     * one on the map. A type that does not say is left entirely to the ruleset's `checkOrder()`.
     * @param array{terrain:array<string,string>, adjacent:array<string,list<string>>} $facts
     * @param array{type:string, status:string, place:?string} $unit
     * @param list<string> $enter the terrain the unit's type may enter
     * @throws GameError bad_order, bad_place, place_needed, not_adjacent, blocked_terrain
     */
    private function unitExtra(int $roundId, array $facts, array $unit, array $enter, OrderDraft $d): void
    {
        $mode = $this->ruleset->unitOrders()[$d->type]['place'] ?? null;
        if ($mode === null) {
            return;
        }
        if ($d->to !== null && $d->at !== null) {
            throw new GameError('bad_order');
        }
        $place = $d->to ?? $d->at;
        if ($mode === 'none') {
            if ($place !== null) {
                throw $this->refusal($roundId, 'bad_place', $place);
            }
            return;
        }
        if ($place === null) {
            throw new GameError('place_needed');
        }
        if ($mode === 'adjacent') {
            $this->nearby($roundId, $facts, (string)$unit['place'], $enter, $place);
        } elseif (!isset($facts['terrain'][$place])) {
            throw $this->refusal($roundId, 'bad_place', $place);
        }
    }

    /**
     * A place an order names for the unit to go to or to support at: it exists, is not the unit's own, is next to the unit, and the
     * unit's type may enter its terrain.
     * @param array{terrain:array<string,string>, adjacent:array<string,list<string>>} $facts
     * @param list<string> $enter the terrain the unit's type may enter
     * @throws GameError bad_place, not_adjacent, blocked_terrain
     */
    private function nearby(int $roundId, array $facts, string $from, array $enter, string $place): void
    {
        $this->exists($roundId, $facts, $from, $place);
        if (!in_array($place, $facts['adjacent'][$from] ?? [], true)) {
            throw $this->refusal($roundId, 'not_adjacent', $place);
        }
        if (!in_array($facts['terrain'][$place], $enter, true)) {
            throw $this->refusal($roundId, 'blocked_terrain', $place);
        }
    }

    /**
     * @param array{terrain:array<string,string>, adjacent:array<string,list<string>>} $facts
     * @throws GameError bad_place when the key names no place of the map, or the unit's own
     */
    private function exists(int $roundId, array $facts, string $own, string $place): void
    {
        if (!isset($facts['terrain'][$place]) || $place === $own) {
            throw $this->refusal($roundId, 'bad_place', $place);
        }
    }

    /**
     * The places a unit would fall back to, in order of preference: only for a ruleset whose dislodged units retreat, at most
     * `retreat.max_choices` of them, each next to the unit on terrain its type may enter, none twice.
     * @param array{terrain:array<string,string>, adjacent:array<string,list<string>>} $facts
     * @param list<string> $enter
     * @param list<string> $places
     * @return list<string>
     * @throws GameError bad_order, too_many_choices, bad_place, not_adjacent, blocked_terrain
     */
    private function retreat(int $roundId, array $facts, string $from, array $enter, array $places): array
    {
        $rules = $this->ruleset->resolution();
        if ($rules['dislodged'] !== 'retreat') {
            throw new GameError('bad_order');   // a unit that is dislodged here is destroyed, so there is nowhere to write
        }
        if (count($places) > $rules['retreat_choices']) {
            throw new GameError('too_many_choices', ['max' => $rules['retreat_choices']]);
        }
        if (count(array_unique($places)) !== count($places)) {
            throw new GameError('bad_order');
        }
        foreach ($places as $place) {
            $this->nearby($roundId, $facts, $from, $enter, $place);
        }
        return $places;
    }

    // ------------------------------------------------------------------ reading a side's own orders

    /**
     * The side's own orders for a turn, lowest unit first. Always for one side, named by the caller: there is no way to ask for
     * another's.
     * @return list<array<string,mixed>> each with `unit`, `type`, the places it names (`to`, `at`, `from`, `retreat`), `revision` and `updated_at`
     */
    public function ofSide(int $roundId, int $turnNo, int $sideId): array
    {
        $rows = $this->rows($roundId, $turnNo, $sideId);
        return array_map(static fn(array $row, int $unit): array => self::shown($unit, $row), $rows, array_keys($rows));
    }

    /** How many of the side's units have an order for the turn. */
    public function ordered(int $roundId, int $turnNo, int $sideId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM ord_orders WHERE round_id = :r AND turn_no = :n AND side_id = :s',
            ['r' => $roundId, 'n' => $turnNo, 's' => $sideId]);
    }

    /**
     * How far the sides are with a turn, for the admin: how many are in play, how many have written at least one order, and the
     * names of those that have not. It holds no order and no count of orders, so it is as far as an admin sees.
     * @return array{sides:int, written:int, waiting:list<string>}
     */
    public function progress(int $roundId, int $turnNo): array
    {
        $rows = $this->db->fetchAll(
            "SELECT s.name, EXISTS (SELECT 1 FROM ord_orders o WHERE o.round_id = s.round_id AND o.turn_no = :n AND o.side_id = s.side_id)
                    OR EXISTS (SELECT 1 FROM ord_side_orders o WHERE o.round_id = s.round_id AND o.turn_no = :n2 AND o.side_id = s.side_id) AS written
             FROM ord_sides s WHERE s.round_id = :r AND s.status <> 'out' ORDER BY s.side_id", ['n' => $turnNo, 'n2' => $turnNo, 'r' => $roundId]);
        $waiting = [];
        $written = 0;
        foreach ($rows as $r) {
            if ((int)$r['written'] === 1) {
                $written++;
            } else {
                $waiting[] = (string)$r['name'];
            }
        }
        return ['sides' => count($rows), 'written' => $written, 'waiting' => $waiting];
    }

    // ------------------------------------------------------------------ the orders a side gives as a whole

    /**
     * Write an order the side gives as a whole, with no unit to carry it (an extra order type with `scope: side`), for the open turn. A
     * side has up to `per_turn` of each such type, each in a numbered slot, and the slots are shared by all the side's orders of this kind.
     * With no $slot the order goes into the first free slot, unless the side has this very order already (then nothing changes); with a
     * $slot it takes that slot's place, whatever was there. Writing what the slot holds already changes nothing, not even its revision.
     *
     * The engine checks first what it can know: that the type is one of the side-scoped types, that it has a place if it needs one (and
     * a place on the map) and none if it takes none, and that the side does not go over `per_turn`. Then the ruleset's `checkOrder()`
     * is asked, with a draft made by OrderDraft::forSide() and a BoardView of the side (no unit is the writer's).
     * @param array<string,mixed> $extra
     * @return array<string,mixed> the order as stored: `slot`, `type`, `place` and `extra` when there are any, `revision` and `updated_at`
     * @throws GameError no_side, side_out, turn_closed, bad_order, place_needed, bad_place, too_many_orders, or the key the ruleset's checkOrder() gives
     */
    public function setSide(int $roundId, int $sideId, string $type, ?string $place = null, array $extra = [], ?int $slot = null): array
    {
        return $this->db->transaction(function () use ($roundId, $sideId, $type, $place, $extra, $slot): array {
            $turnNo = $this->lockOpenTurn($roundId, $sideId);
            $kinds = $this->ruleset->sideOrders();
            $rule = $kinds[$type] ?? throw new GameError('bad_order');
            $facts = $this->facts->of($roundId);
            if ($place === null && $rule['place'] === 'required') {
                throw new GameError('place_needed');
            }
            if ($place !== null && ($rule['place'] === 'none' || !isset($facts['terrain'][$place]))) {
                throw $this->refusal($roundId, 'bad_place', $place);
            }
            if (strlen(json_encode($extra, JSON_THROW_ON_ERROR)) > self::MAX_EXTRA) {
                throw new GameError('bad_order');
            }
            $draft = OrderDraft::forSide($type, $place, $extra);
            $refusal = $this->ruleset->checkOrder($draft, $this->viewOf($roundId, $sideId, $facts, $this->units->owned($roundId, $sideId)));
            if ($refusal !== null) {
                throw $this->refusal($roundId, $refusal, $place);
            }
            $row = ['type' => $type, 'place' => $place, 'extra' => $extra];
            $current = $this->sideRows($roundId, $turnNo, $sideId);
            $capacity = array_sum(array_column($kinds, 'per_turn'));
            if ($slot === null) {
                foreach ($current as $n => $before) {
                    if (self::sameSide($before, $row)) {
                        return self::shownSide($n, $before);
                    }
                }
                $slot = 1;
                while (isset($current[$slot])) {
                    $slot++;
                }
            } elseif ($slot < 1) {
                throw new GameError('bad_order');
            }
            $held = count(array_filter($current, static fn(array $o, int $n): bool => $o['type'] === $type && $n !== $slot, ARRAY_FILTER_USE_BOTH));
            if ($slot > $capacity || $held >= $rule['per_turn']) {
                throw new GameError('too_many_orders', ['max' => $rule['per_turn']]);
            }
            $before = $current[$slot] ?? null;
            if ($before === null || !self::sameSide($before, $row)) {
                $values = ['r' => $roundId, 'n' => $turnNo, 's' => $sideId, 'slot' => $slot, 't' => $type, 'p' => $place,
                    'x' => $extra === [] ? null : json_encode($extra, JSON_THROW_ON_ERROR), 'now' => $this->clock->now()];
                if ($before === null) {
                    $this->db->execute('INSERT INTO ord_side_orders (round_id, turn_no, side_id, slot, type, place, extra, revision, updated_at)
                        VALUES (:r, :n, :s, :slot, :t, :p, :x, 1, :now)', $values);
                } else {
                    $this->db->execute('UPDATE ord_side_orders SET type = :t, place = :p, extra = :x, revision = revision + 1, updated_at = :now
                        WHERE round_id = :r AND turn_no = :n AND side_id = :s AND slot = :slot', $values);
                }
                $this->sides->wake($sideId);
                $this->hooks->fire('orders.set', ['round_id' => $roundId, 'turn_no' => $turnNo, 'side_id' => $sideId, 'units' => [], 'slots' => [$slot],
                    'cleared' => false]);
            }
            return self::shownSide($slot, $this->sideRows($roundId, $turnNo, $sideId)[$slot]);
        });
    }

    /**
     * Take back the side's order in a slot for the open turn.
     * @return int how many orders there were to take back: 1, or 0 when the slot was empty
     * @throws GameError no_side, side_out, turn_closed
     */
    public function clearSide(int $roundId, int $sideId, int $slot): int
    {
        return $this->db->transaction(function () use ($roundId, $sideId, $slot): int {
            $turnNo = $this->lockOpenTurn($roundId, $sideId);
            return count($this->dropSide($roundId, $turnNo, $sideId, [$slot]));
        });
    }

    /**
     * Take the orders in some of the side's slots back, or all of them, and say which slots held one.
     * @param ?list<int> $slots null for every slot
     * @return list<int>
     */
    private function dropSide(int $roundId, int $turnNo, int $sideId, ?array $slots): array
    {
        $gone = [];
        foreach (array_keys($this->sideRows($roundId, $turnNo, $sideId)) as $slot) {
            if ($slots === null || in_array($slot, $slots, true)) {
                $gone[] = $slot;
                $this->db->execute('DELETE FROM ord_side_orders WHERE round_id = :r AND turn_no = :n AND side_id = :s AND slot = :slot',
                    ['r' => $roundId, 'n' => $turnNo, 's' => $sideId, 'slot' => $slot]);
            }
        }
        if ($slots !== null && $gone !== []) {
            $this->hooks->fire('orders.set', ['round_id' => $roundId, 'turn_no' => $turnNo, 'side_id' => $sideId, 'units' => [], 'slots' => $gone, 'cleared' => true]);
        }
        return $gone;
    }

    /**
     * The side's own orders of this kind for a turn, lowest slot first. Always for one side, named by the caller.
     * @return list<array<string,mixed>> each as setSide() answers
     */
    public function sideOrdersOf(int $roundId, int $turnNo, int $sideId): array
    {
        $rows = $this->sideRows($roundId, $turnNo, $sideId);
        return array_map(static fn(array $row, int $slot): array => self::shownSide($slot, $row), array_values($rows), array_keys($rows));
    }

    /**
     * The side's orders for the turn as stored, by slot.
     * @return array<int,array{type:string, place:?string, extra:array<string,mixed>, revision:int, updated_at:int}>
     */
    private function sideRows(int $roundId, int $turnNo, int $sideId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT slot, type, place, extra, revision, updated_at FROM ord_side_orders
            WHERE round_id = :r AND turn_no = :n AND side_id = :s ORDER BY slot', ['r' => $roundId, 'n' => $turnNo, 's' => $sideId]) as $r) {
            $out[(int)$r['slot']] = ['type' => (string)$r['type'], 'place' => $r['place'] === null ? null : (string)$r['place'],
                'extra' => $r['extra'] === null ? [] : (array)json_decode((string)$r['extra'], true),
                'revision' => (int)$r['revision'], 'updated_at' => (int)$r['updated_at']];
        }
        return $out;
    }

    /**
     * Whether a stored side order and a checked one say the same.
     * @param array<string,mixed> $before
     * @param array<string,mixed> $row
     */
    private static function sameSide(array $before, array $row): bool
    {
        return $before['type'] === $row['type'] && $before['place'] === $row['place'] && $before['extra'] === $row['extra'];
    }

    /**
     * A side order as the API and the pages show it.
     * @param array{type:string, place:?string, extra:array<string,mixed>, revision:int, updated_at:int} $row
     * @return array<string,mixed>
     */
    private static function shownSide(int $slot, array $row): array
    {
        $out = ['slot' => $slot, 'type' => $row['type']];
        if ($row['place'] !== null) {
            $out['place'] = $row['place'];
        }
        if ($row['extra'] !== []) {
            $out['extra'] = $row['extra'];
        }
        return $out + ['revision' => $row['revision'], 'updated_at' => $row['updated_at']];
    }

    /**
     * The places the ruleset's `orderPlaces()` hook narrows each of these order types to, for a side: only the types it gave a list for are
     * here, and a type it answered null for (any place of the map) is left out. The list is checked before it is used: a value that is not the key
     * of a place of the map is dropped, and so is a repeat, and a hook that throws is logged and counts as no answer. Nothing is written.
     * @param list<string> $types
     * @return array<string,list<string>> order type => the places it may name
     */
    public function narrowedPlaces(int $roundId, int $sideId, array $types): array
    {
        $out = [];
        try {
            $facts = $this->facts->of($roundId);
            $view = $this->viewOf($roundId, $sideId, $facts, $this->units->owned($roundId, $sideId));
            foreach ($types as $type) {
                // A ruleset's answer is checked rather than trusted, whatever its docblock promises.
                /** @var array<mixed>|null $answer */
                $answer = $this->ruleset->orderPlaces($view, $type);
                if ($answer === null) {
                    continue;
                }
                $places = [];
                foreach ($answer as $place) {
                    if ((is_string($place) || is_int($place)) && isset($facts['terrain'][(string)$place]) && !in_array((string)$place, $places, true)) {
                        $places[] = (string)$place;
                    }
                }
                $out[$type] = $places;
            }
        } catch (\Throwable $e) {
            error_log("RealmForge: the order places hook of '{$this->ruleset->key()}' failed: " . $e->getMessage());
            return [];
        }
        return $out;
    }

    /**
     * What the writer of an order may know, for the ruleset's check: the map's terrain and neighbours, the side's own units in play,
     * and who the side is.
     * @param array{terrain:array<string,string>, adjacent:array<string,list<string>>} $facts
     * @param array<int,array{type:string, status:string, place:?string}> $own the side's units
     */
    private function viewOf(int $roundId, int $sideId, array $facts, array $own): BoardView
    {
        $mine = $this->sides->stateOf($roundId, $sideId) ?? ['seat' => null, 'state' => []];
        return new BoardView($facts['terrain'], $facts['adjacent'], array_map(
            static fn(array $u): array => ['type' => $u['type'], 'place' => (string)$u['place']],
            array_filter($own, static fn(array $u): bool => $u['status'] === 'active' && $u['place'] !== null)),
            $sideId, $mine['seat'], $mine['state']);
    }

    // ------------------------------------------------------------------ rows

    /**
     * The side's orders for the turn as stored, by unit id.
     * @return array<int,array{type:string, place:?string, from:?string, retreat:list<string>, extra:array<string,mixed>, revision:int, updated_at:int}>
     */
    private function rows(int $roundId, int $turnNo, int $sideId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT unit_id, type, place, from_place, retreat, extra, revision, updated_at FROM ord_orders
            WHERE round_id = :r AND turn_no = :n AND side_id = :s ORDER BY unit_id', ['r' => $roundId, 'n' => $turnNo, 's' => $sideId]) as $r) {
            $out[(int)$r['unit_id']] = ['type' => (string)$r['type'], 'place' => $r['place'] === null ? null : (string)$r['place'],
                'from' => $r['from_place'] === null ? null : (string)$r['from_place'],
                'retreat' => $r['retreat'] === null ? [] : array_map('strval', (array)json_decode((string)$r['retreat'], true)),
                'extra' => $r['extra'] === null ? [] : (array)json_decode((string)$r['extra'], true),
                'revision' => (int)$r['revision'], 'updated_at' => (int)$r['updated_at']];
        }
        return $out;
    }

    /**
     * Whether a stored order and a checked one say the same.
     * @param array<string,mixed> $before
     * @param array<string,mixed> $row
     */
    private static function same(array $before, array $row): bool
    {
        foreach (['type', 'place', 'from', 'retreat', 'extra'] as $k) {
            if ($before[$k] !== $row[$k]) {
                return false;
            }
        }
        return true;
    }

    /**
     * An order as the API and the pages show it: the places named as the player wrote them (`to`, `at` or `from` and `to`).
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shown(int $unit, array $row): array
    {
        $out = ['unit' => $unit, 'type' => $row['type']];
        if ($row['type'] === 'support' && $row['from'] === null) {
            $out['at'] = $row['place'];
        } else {
            if ($row['from'] !== null) {
                $out['from'] = $row['from'];
            }
            if ($row['place'] !== null) {
                $out['to'] = $row['place'];
            }
        }
        if ($row['retreat'] !== []) {
            $out['retreat'] = $row['retreat'];
        }
        if ($row['extra'] !== []) {
            $out['extra'] = $row['extra'];
        }
        return $out + ['revision' => $row['revision'], 'updated_at' => $row['updated_at']];
    }
}
