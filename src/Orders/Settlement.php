<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Database;
use RealmForge\Core\GameMap;
use RealmForge\Core\NewsService;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * What settling a turn does to the database (docs/ORDERS_PLAN.md#data-model), always inside the transaction of TurnService::settle():
 * it reads the board and the turn's orders, runs the Resolver, writes a row of `ord_results` and the events for every unit, moves the
 * survivors and removes the destroyed on the core's map, and then, once the moves are made, hands the turn to the ruleset's `settle()`
 * hook, keeps the sides' scores and asks its `roundEnd()` hook whether the round is over. Once the next turn is open, it has the
 * reports of the turn built and stored (ReportService).
 *
 * The turn's orders stay in `ord_orders`, under their turn number, and `ord_results` keeps the order each unit was given as it was applied.
 */
final class Settlement
{
    public function __construct(
        private readonly Database $db,
        private readonly OrdersRulesetInterface $ruleset,
        private readonly RoundMap $facts,
        private readonly GameMap $map,
        private readonly NewsService $news,
        private readonly ReportService $reports,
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
        return new Moved($outcome->toTurnOutcome($roundId, $turnNo), $after, $outcome, $board, new Vision($start, $this->sight($roundId, $after)), $events);
    }

    /**
     * What the ruleset does with a turn whose moves are made: its `settle()` hook (seeded from the round and the turn number, with the
     * news it asks for posted), then every side's score, then its `roundEnd()` hook.
     */
    public function conclude(int $roundId, int $turnNo, Moved $moved): Concluded
    {
        $result = $this->ruleset->settle($moved->outcome, $moved->board, new TurnRandom($roundId, $turnNo));
        foreach ($result->news as $item) {
            $this->news->post($roundId, $item['side'], $item['event'], $item['params'], $item['public']);
        }
        return new Concluded($this->ruleset->roundEnd($this->scoreSides($roundId), $moved->board), $result->notes);
    }

    /**
     * Build and store every side's report of the turn, and post the news that points to it. The turn's next one is open by now
     * ($nextDeadline is its deadline, or null when the round gets no more turns).
     */
    public function report(int $roundId, int $turnNo, Moved $moved, Concluded $done, int $resolvedAt, ?int $nextDeadline): void
    {
        $this->reports->publish($roundId, $turnNo, $moved, $done->notes, $resolvedAt, $nextDeadline);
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

    /** Every unit in play with where it stands (the core's map), and the round's places. */
    private function board(int $roundId): Board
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
                $this->map->vacate($roundId, 'unit', $id);
                $this->db->execute("UPDATE ord_units SET status = 'destroyed', ended_turn = :n WHERE unit_id = :u", ['n' => $turnNo, 'u' => $id]);
            }
        }
        foreach ($outcome->units as $id => $r) {
            if ($r->end !== null && $r->end !== $r->start) {
                $this->map->put($roundId, 'unit', $id, $r->end, ['kind' => 'side', 'ref' => $r->side]);
            }
        }
    }

    /**
     * Every side of the round as the ruleset's hooks read it, with its score worked out by the ruleset's `score()` and kept.
     * @return list<SideState>
     */
    private function scoreSides(int $roundId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            "SELECT s.side_id, s.name, s.status, s.score, s.state, (SELECT COUNT(*) FROM ord_units u WHERE u.side_id = s.side_id AND u.status = 'active') AS units
             FROM ord_sides s WHERE s.round_id = :r ORDER BY s.side_id", ['r' => $roundId]) as $r) {
            $side = new SideState((int)$r['side_id'], (string)$r['name'], (string)$r['status'], (int)$r['units'],
                (array)json_decode((string)$r['state'], true));
            $score = $this->ruleset->score($side);
            if ($score !== (int)$r['score']) {
                $this->db->execute('UPDATE ord_sides SET score = :score WHERE side_id = :s', ['score' => $score, 's' => $side->sideId]);
            }
            $out[] = $side;
        }
        return $out;
    }
}
