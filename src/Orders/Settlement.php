<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Database;
use RealmForge\Core\GameMap;
use RealmForge\Core\NewsService;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\Rulesets\OrdersRulesetSchema;

/**
 * What settling a turn does to the database (docs/ORDERS_PLAN.md#data-model), always inside the transaction of TurnService::settle():
 * it reads the board and the turn's orders, runs the Resolver, writes a row of `ord_results` and the events for every unit, moves the
 * survivors and removes the destroyed on the core's map, and then, once the moves are made, hands the turn to the ruleset's `settle()`
 * hook, applies what that asks for (new values for the sides, units added and units taken away), asks its `beaten()` hook which of the
 * sides still in play can fight no more and puts those out, keeps the sides' scores and asks its `roundEnd()` hook whether the round is over. Once the next turn is open, it has the reports of the turn built and stored (ReportService).
 *
 * The turn's orders stay in `ord_orders`, under their turn number, and `ord_results` keeps the order each unit was given as it was applied.
 */
final class Settlement
{
    /** The most a side's or unit's own values may take once stored (the column is TEXT). */
    private const MAX_STATE = 65535;

    public function __construct(
        private readonly Database $db,
        private readonly OrdersRulesetInterface $ruleset,
        private readonly RoundMap $facts,
        private readonly GameMap $map,
        private readonly NewsService $news,
        private readonly ReportService $reports,
        private readonly SideStore $sides,
        private readonly UnitService $units,
    ) {}

    /** The rules of the ruleset that the resolver applies. */
    public function rules(): ResolveRules
    {
        $orders = $this->ruleset->orderTypes();
        $resolution = $this->ruleset->resolution();
        return new ResolveRules($orders['support']['enabled'], $orders['support']['foreign'], $resolution['dislodged'], $resolution['retreat_choices']);
    }

    /**
     * Settle the movement of a turn: resolve its orders and write what happened (the results and the events), and see what each side
     * could see before and after the moves, which its report is cut from.
     */
    public function move(int $roundId, int $turnNo): Moved
    {
        $board = $this->board($roundId);
        $outcome = Resolver::resolve($board, $this->orders($roundId, $turnNo), $this->rules());
        $start = $this->sight($roundId, $board);
        $this->record($roundId, $turnNo, $outcome);
        $events = TurnEvents::cut($outcome);
        $this->reports->writeEvents($roundId, $turnNo, $events);
        $this->place($roundId, $turnNo, $outcome);
        $after = $outcome->after($board);
        return new Moved($outcome->toTurnOutcome($roundId, $turnNo, $this->extraOrders($roundId, $turnNo)), $after, $outcome, $board,
            new Vision($start, $this->sight($roundId, $after)), $events);
    }

    /**
     * What the ruleset does with a turn whose moves are made: its `settle()` hook (seeded from the round and the turn number, given every
     * side of the round), the changes it asks for, its news, the sides its `beaten()` hook puts out, then every side's score and its
     * `roundEnd()` hook, which read the sides and the board as the changes left them (a side that was beaten no longer counts as in play).
     * @throws InvalidSettleResult when the hook asks for something that cannot be done; the turn is then rolled back
     */
    public function conclude(int $roundId, int $turnNo, Moved $moved): Concluded
    {
        $sides = $this->sides->states($roundId);
        $result = $this->ruleset->settle($moved->outcome, $moved->board, new TurnRandom($roundId, $turnNo), $sides);
        $applied = $this->apply($roundId, $turnNo, $result, $moved, $sides);
        foreach ($result->news as $item) {
            $this->news->post($roundId, $item['side'], $item['event'], $item['params'], $item['public']);
        }
        $board = $applied->none() ? $moved->board : $this->board($roundId);
        $notes = $result->notes;
        foreach ($this->beat($roundId, $board) as $side) {
            $notes[$side][] = ['key' => 'beaten', 'params' => []];
        }
        // turns keep running while too few sides are in play; only the win is held back (the round's time and an admin still end it)
        $scored = $this->scoreSides($roundId);
        $ended = $this->sides->countInPlay($roundId) < $this->ruleset->sides()['min_to_win'] ? null : $this->ruleset->roundEnd($scored, $board);
        return new Concluded($ended, $notes, $applied);
    }

    /**
     * Build and store every side's report of the turn, and post the news that points to it. The turn's next one is open by now
     * ($nextDeadline is its deadline, or null when the round gets no more turns).
     */
    public function report(int $roundId, int $turnNo, Moved $moved, Concluded $done, int $resolvedAt, ?int $nextDeadline): void
    {
        $this->reports->publish($roundId, $turnNo, $moved, $done->notes, $done->applied, $resolvedAt, $nextDeadline);
    }

    /**
     * What each side of the round sees of the board as it stands on the map: the places in sight of any of its units, by the map's own
     * fog rules, or null for a side that nothing is hidden from. The map's `explored` memory is added to, as it is whenever a side looks.
     * @return array<int,?array<string,true>>
     */
    private function sight(int $roundId, Board $board): array
    {
        /** @var array<int,list<array{kind:string, ref:int}>> $things */
        $things = [];
        foreach ($this->db->fetchAll('SELECT side_id FROM ord_sides WHERE round_id = :r ORDER BY side_id', ['r' => $roundId]) as $r) {
            $things[(int)$r['side_id']] = [];
        }
        foreach ($board->units as $id => $unit) {
            $things[$unit['side']][] = ['kind' => 'unit', 'ref' => $id];
        }
        $out = [];
        foreach ($things as $side => $units) {
            $sight = $this->map->sight($roundId, ['kind' => 'side', 'ref' => $side, 'things' => $units]);
            $out[$side] = $sight === null ? null : $sight['visible'];
        }
        return $out;
    }

    // ------------------------------------------------------------------ reading

    /** Every unit in play with where it stands (the core's map), and the round's places: what a turn is settled on, and what `placeOwners()` reads. */
    public function board(int $roundId): Board
    {
        $facts = $this->facts->of($roundId);
        $types = $this->ruleset->unitTypes();
        $units = [];
        foreach ($this->db->fetchAll(
            "SELECT u.unit_id, u.side_id, u.type, o.place_key FROM ord_units u
             JOIN map_occupants o ON o.round_id = u.round_id AND o.kind = 'unit' AND o.ref_id = u.unit_id
             WHERE u.round_id = :r AND u.status = 'active' ORDER BY u.unit_id", ['r' => $roundId]) as $r) {
            $type = (string)$r['type'];
            $units[(int)$r['unit_id']] = ['side' => (int)$r['side_id'], 'type' => $type, 'power' => isset($types[$type]) ? $types[$type]['power'] : 1,
                'place' => (string)$r['place_key']];
        }
        return new Board($facts['terrain'], $facts['adjacent'], $units,
            array_map(static fn(array $t): array => ['moves' => $t['moves'], 'terrain' => $t['terrain']], $types));
    }

    /**
     * The orders written for the turn, as the resolver reads them (a support of a hold keeps its place in `at`, one of a move has `from` and `to`).
     * @return list<Order>
     */
    private function orders(int $roundId, int $turnNo): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT unit_id, type, place, from_place, retreat FROM ord_orders WHERE round_id = :r AND turn_no = :n ORDER BY unit_id',
            ['r' => $roundId, 'n' => $turnNo]) as $r) {
            $place = $r['place'] === null ? null : (string)$r['place'];
            $from = $r['from_place'] === null ? null : (string)$r['from_place'];
            $holds = $r['type'] === 'support' && $from === null;
            $out[] = new Order((int)$r['unit_id'], (string)$r['type'], $holds ? null : $place, $holds ? $place : null, $from,
                $r['retreat'] === null ? [] : array_values(array_map('strval', (array)json_decode((string)$r['retreat'], true))));
        }
        return $out;
    }

    /**
     * The turn's orders of the ruleset's own types, for its `settle()` hook (TurnOutcome::$orders): those given to units, lowest unit id
     * first, then those a side gave as a whole (`unit` null, with the `slot` they held), by side id and slot.
     * @return list<array{unit:?int, side:int, type:string, place:?string, from:?string, extra:array<string,mixed>, slot:?int}>
     */
    private function extraOrders(int $roundId, int $turnNo): array
    {
        $core = implode(', ', array_map(static fn(string $t): string => "'$t'", OrdersRulesetSchema::CORE_ORDERS));
        $out = [];
        foreach ($this->db->fetchAll("SELECT unit_id, side_id, type, place, from_place, extra FROM ord_orders
            WHERE round_id = :r AND turn_no = :n AND type NOT IN ($core) ORDER BY unit_id", ['r' => $roundId, 'n' => $turnNo]) as $r) {
            $extra = $r['extra'] === null ? [] : json_decode((string)$r['extra'], true);
            $out[] = ['unit' => (int)$r['unit_id'], 'side' => (int)$r['side_id'], 'type' => (string)$r['type'],
                'place' => $r['place'] === null ? null : (string)$r['place'], 'from' => $r['from_place'] === null ? null : (string)$r['from_place'],
                'extra' => is_array($extra) ? $extra : [], 'slot' => null];
        }
        foreach ($this->db->fetchAll('SELECT side_id, slot, type, place, extra FROM ord_side_orders WHERE round_id = :r AND turn_no = :n ORDER BY side_id, slot',
            ['r' => $roundId, 'n' => $turnNo]) as $r) {
            $extra = $r['extra'] === null ? [] : json_decode((string)$r['extra'], true);
            $out[] = ['unit' => null, 'side' => (int)$r['side_id'], 'type' => (string)$r['type'], 'place' => $r['place'] === null ? null : (string)$r['place'],
                'from' => null, 'extra' => is_array($extra) ? $extra : [], 'slot' => (int)$r['slot']];
        }
        return $out;
    }

    // ------------------------------------------------------------------ writing

    /** One row of `ord_results` for every unit: where it started and ended, the order as applied, and how it went. */
    private function record(int $roundId, int $turnNo, Outcome $outcome): void
    {
        foreach ($outcome->units as $id => $r) {
            $detail = ($r->reason === null ? [] : ['reason' => $r->reason]) + $r->detail;
            $this->db->execute('INSERT INTO ord_results (round_id, turn_no, unit_id, start_place, end_place, applied, outcome, detail)
                VALUES (:r, :n, :u, :start, :end, :applied, :outcome, :detail)',
                ['r' => $roundId, 'n' => $turnNo, 'u' => $id, 'start' => $r->start, 'end' => $r->end,
                    'applied' => json_encode($r->applied, JSON_THROW_ON_ERROR), 'outcome' => $r->outcome,
                    'detail' => $detail === [] ? null : json_encode($detail, JSON_THROW_ON_ERROR)]);
        }
    }

    /** Take the destroyed units off the map and out of play, then stand the others where they ended. */
    private function place(int $roundId, int $turnNo, Outcome $outcome): void
    {
        foreach ($outcome->units as $id => $r) {
            if ($r->end === null) {
                $this->end($roundId, $turnNo, $id);
            }
        }
        foreach ($outcome->units as $id => $r) {
            if ($r->end !== null && $r->end !== $r->start) {
                $this->map->put($roundId, 'unit', $id, $r->end, ['kind' => 'side', 'ref' => $r->side]);
            }
        }
    }

    /** A unit is out of play: off the map, and marked destroyed in the turn. */
    private function end(int $roundId, int $turnNo, int $unit): void
    {
        $this->map->vacate($roundId, 'unit', $unit);
        $this->db->execute("UPDATE ord_units SET status = 'destroyed', ended_turn = :n WHERE unit_id = :u", ['n' => $turnNo, 'u' => $unit]);
    }

    // ------------------------------------------------------------------ what the settle hook asks for

    /**
     * Carry out what the ruleset's `settle()` hook asked for, inside the settlement's transaction: the sides' new values, then the units it
     * takes off the board, then the units it puts on it. Anything that cannot be done throws, and the turn is not settled.
     * @param list<SideState> $sides every side of the round
     * @throws InvalidSettleResult
     */
    private function apply(int $roundId, int $turnNo, SettleResult $result, Moved $moved, array $sides): Applied
    {
        $known = array_fill_keys(array_map(static fn(SideState $s): int => $s->sideId, $sides), true);
        foreach ($result->states as $side => $state) {
            if (!isset($known[$side])) {
                throw $this->refused("states names side $side, which is not a side of the round");
            }
            $this->sides->setState($roundId, $side, $this->json($state, "the state of side $side"));
        }
        $removed = $this->takeOff($roundId, $turnNo, $result->remove, $moved->board);
        $created = $this->putOn($roundId, $turnNo, $result->create, $moved->board, $known, array_column($removed, 'unit'));
        if ($removed === [] && $created === []) {
            return new Applied();
        }
        $applied = new Applied($created, $removed, new Vision($moved->vision->start, $this->sight($roundId, $this->board($roundId))));
        $this->reports->writeEvents($roundId, $turnNo, $applied->events());
        return $applied;
    }

    /**
     * Take units off the board as a destroyed unit is (off the map, status destroyed, ended in this turn).
     * @param list<int> $ids
     * @return list<array{unit:int, side:int, type:string, place:string}>
     */
    private function takeOff(int $roundId, int $turnNo, array $ids, Board $board): array
    {
        $out = [];
        foreach ($ids as $i => $id) {
            if (!isset($board->units[$id])) {
                throw $this->refused("remove[$i] names unit $id, which is not in play in this round");
            }
            if (in_array($id, array_column($out, 'unit'), true)) {
                throw $this->refused("remove[$i] names unit $id a second time");
            }
            $unit = $board->units[$id];
            $this->end($roundId, $turnNo, $id);
            $out[] = ['unit' => $id, 'side' => $unit['side'], 'type' => $unit['type'], 'place' => $unit['place']];
        }
        return $out;
    }

    /**
     * Put new units on the board through the same path a joining side's units take (UnitService::create()). They come into play in the
     * turn after this one (`created_turn`), so they can be ordered at once.
     * @param list<array<string,mixed>> $requests
     * @param array<int,true> $sides the ids of the round's sides
     * @param list<int> $removed the units just taken off, whose places are free again
     * @return list<array{unit:int, side:int, type:string, place:string}>
     */
    private function putOn(int $roundId, int $turnNo, array $requests, Board $board, array $sides, array $removed): array
    {
        $types = $this->ruleset->unitTypes();
        $terrain = $this->facts->of($roundId)['terrain'];
        $taken = [];
        $have = [];
        foreach ($board->units as $id => $unit) {
            if (!in_array($id, $removed, true)) {
                $taken[$unit['place']] = true;
                $have[$unit['side']][$unit['type']] = ($have[$unit['side']][$unit['type']] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($requests as $i => $c) {
            $what = "create[$i]";
            $side = $c['side'] ?? null;
            $type = $c['type'] ?? null;
            $place = $c['place'] ?? null;
            $name = $c['name'] ?? null;
            if (!is_int($side) || !isset($sides[$side])) {
                throw $this->refused("$what names a side that is not a side of the round");
            }
            if (!is_string($type) || !isset($types[$type])) {
                throw $this->refused("$what names a unit type the ruleset does not have");
            }
            if (!is_string($place) || !isset($terrain[$place])) {
                throw $this->refused("$what names a place that is not on the map");
            }
            if (!in_array($terrain[$place], $types[$type]['terrain'], true)) {
                throw $this->refused("$what puts a $type on $place, which is {$terrain[$place]}, ground it may not enter");
            }
            if (isset($taken[$place])) {
                throw $this->refused("$what puts a $type on $place, where a unit already stands");
            }
            $limit = $types[$type]['limit'];
            if ($limit !== null && ($have[$side][$type] ?? 0) >= $limit) {
                throw $this->refused("$what gives side $side more than the $limit units of type $type that it may have");
            }
            if ($name !== null && (!is_string($name) || ($name !== '' && !UnitService::validName($name)))) {
                throw $this->refused("$what gives the unit a name that is not allowed");
            }
            $unit = $this->units->create($roundId, $side, $type, $place, $turnNo + 1, $name === '' ? null : $name);
            $taken[$place] = true;
            $have[$side][$type] = ($have[$side][$type] ?? 0) + 1;
            $out[] = ['unit' => $unit, 'side' => $side, 'type' => $type, 'place' => $place];
        }
        return $out;
    }

    /**
     * A side's values as the JSON that is stored: an object (so an empty set is `{}`), small enough for the column.
     * @param array<mixed> $state the values a ruleset handed back, checked here since a list may slip past its declared type
     * @throws InvalidSettleResult
     */
    private function json(array $state, string $what): string
    {
        if ($state === []) {
            return '{}';
        }
        if (array_is_list($state)) {
            throw $this->refused("$what must be a map of values, not a list");
        }
        try {
            $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            throw $this->refused("$what cannot be stored: " . $e->getMessage(), $e);
        }
        if (strlen($json) > self::MAX_STATE) {
            throw $this->refused("$what is too big to store");
        }
        return $json;
    }

    private function refused(string $why, ?\Throwable $previous = null): InvalidSettleResult
    {
        return new InvalidSettleResult("The settle hook of '{$this->ruleset->key()}' asked for something that cannot be done: $why", 0, $previous);
    }

    /**
     * Ask the ruleset's `beaten()` hook about every side still in play, once the turn's changes are made, and put the ones it names out of
     * play (SideStore::retire()) with a news item each. A side that is out already is not asked, and a hook that throws is logged and counts as
     * "not beaten" for that side, so a fault in the ruleset never rolls a turn back. Units a beaten side still has stay where they stand.
     * @return list<int> the ids of the sides that were beaten, lowest first
     */
    private function beat(int $roundId, Board $board): array
    {
        $out = [];
        foreach ($this->sides->states($roundId) as $side) {
            if ($side->status === 'out') {
                continue;
            }
            try {
                $beaten = $this->ruleset->beaten($side, $board);
            } catch (\Throwable $e) {
                error_log("RealmForge: the beaten hook of '{$this->ruleset->key()}' failed for side {$side->sideId}: " . $e->getMessage());
                continue;
            }
            if ($beaten && $this->sides->retire($roundId, $side->sideId)) {
                $this->news->post($roundId, $side->sideId, 'orders_beaten', ['name' => $side->name], true, $side->name);
                $out[] = $side->sideId;
            }
        }
        return $out;
    }

    /**
     * Every side of the round as the ruleset's hooks read it, with its score worked out by the ruleset's `score()` and kept.
     * @return list<SideState>
     */
    private function scoreSides(int $roundId): array
    {
        $kept = [];
        foreach ($this->db->fetchAll('SELECT side_id, score FROM ord_sides WHERE round_id = :r', ['r' => $roundId]) as $r) {
            $kept[(int)$r['side_id']] = (int)$r['score'];
        }
        $out = $this->sides->states($roundId);
        foreach ($out as $side) {
            $score = $this->ruleset->score($side);
            if ($score !== ($kept[$side->sideId] ?? null)) {
                $this->db->execute('UPDATE ord_sides SET score = :score WHERE side_id = :s', ['score' => $score, 's' => $side->sideId]);
            }
        }
        return $out;
    }
}
