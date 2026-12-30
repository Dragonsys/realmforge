<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Database;
use RealmForge\Core\NewsService;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * The record of a settled turn and the report each side gets of it (docs/ORDERS_PLAN.md#the-turn-report), kept in `ord_events` and
 * `ord_reports`.
 *
 * Both are written by the settlement, inside its one transaction: writeEvents() once the units have been moved, publish() once the
 * ruleset's hooks have run and the next turn is open. A report is built once, from that turn's outcome and the fog the sides had then, and
 * stored as one JSON body per side, so it reads the same later and a change to the fog rules does not rewrite it. Every read here is
 * of one side's report, named by the caller; there is no way to ask for another side's.
 */
final class ReportService
{
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(
        private Database $db,
        private OrdersRulesetInterface $ruleset,
        private OrderBook $book,
        private SideStore $sides,
        private NewsService $news,
    ) {}

    /**
     * Write the events of a turn to `ord_events`, in the order they were cut.
     * @param list<Event> $events
     */
    public function writeEvents(int $roundId, int $turnNo, array $events): void
    {
        foreach ($events as $e) {
            $this->db->execute('INSERT INTO ord_events (round_id, turn_no, kind, place_a, place_b, actors, detail) VALUES (:r, :n, :kind, :a, :b, :actors, :detail)',
                ['r' => $roundId, 'n' => $turnNo, 'kind' => $e->kind, 'a' => $e->placeA, 'b' => $e->placeB,
                    'actors' => json_encode($e->actors, self::JSON), 'detail' => json_encode(['units' => $e->units] + $e->detail, self::JSON)]);
        }
    }

    /**
     * Build and store the report of every side of the round for the turn that was just settled, and post a news item for each side
     * that points to it. Called inside the settlement's transaction, after the scores are worked out.
     * @param array<int,list<array{key:string, params:array<string,mixed>}>> $notes side => what the ruleset's `settle()` noted
     * @param Applied $applied the units the hook added and took away
     * @param ?int $nextDeadline the deadline of the turn that opened next, or null when none did
     */
    public function publish(int $roundId, int $turnNo, Moved $moved, array $notes, Applied $applied, int $resolvedAt, ?int $nextDeadline): void
    {
        $ranks = [];
        foreach ($this->sides->rankings($roundId, 1000) as $row) {
            $ranks[(int)$row['side_id']] = (int)$row['rank'];
        }
        $sides = [];
        foreach ($this->db->fetchAll('SELECT side_id, name, score FROM ord_sides WHERE round_id = :r ORDER BY side_id', ['r' => $roundId]) as $r) {
            $id = (int)$r['side_id'];
            $sides[$id] = ['name' => (string)$r['name'], 'score' => (int)$r['score'], 'rank' => $ranks[$id] ?? null];
        }
        $names = [];
        foreach ($this->db->fetchAll('SELECT unit_id, name FROM ord_units WHERE round_id = :r AND name IS NOT NULL', ['r' => $roundId]) as $r) {
            $names[(int)$r['unit_id']] = (string)$r['name'];
        }
        $given = [];
        foreach (array_keys($sides) as $side) {
            foreach ($this->book->ofSide($roundId, $turnNo, $side) as $order) {
                $given[$side][(int)$order['unit']] = array_intersect_key($order, array_flip(['type', 'to', 'at', 'from', 'retreat']));
            }
        }
        $gave = [];
        foreach (array_keys($sides) as $side) {
            foreach ($this->book->sideOrdersOf($roundId, $turnNo, $side) as $order) {
                $gave[$side][] = ['slot' => (int)$order['slot'], 'type' => (string)$order['type'], 'place' => $order['place'] ?? null,
                    'extra' => (array)($order['extra'] ?? [])];
            }
        }
        $builder = new ReportBuilder($turnNo, $resolvedAt, $moved->before, $moved->result, [...$moved->events, ...$applied->events()],
            $applied->vision ?? $moved->vision, $sides, $given, $names, $notes, $nextDeadline, $this->ruleset->reports()['reveal'], $applied, $gave);
        foreach ($sides as $side => $facts) {
            $this->db->execute('INSERT INTO ord_reports (side_id, turn_no, round_id, body, created_at) VALUES (:s, :n, :r, :body, :now)',
                ['s' => $side, 'n' => $turnNo, 'r' => $roundId, 'body' => json_encode($builder->forSide($side), self::JSON), 'now' => $resolvedAt]);
            $this->news->post($roundId, $side, 'orders_report', ['turn' => $turnNo], false, $facts['name']);
        }
    }

    /**
     * A side's reports, newest first: the turn, when it was settled and the counts of what the side saw.
     * @return list<array{turn_no:int, resolved_at:int, summary:array<string,int>}>
     */
    public function list(int $roundId, int $sideId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT turn_no, body, created_at FROM ord_reports WHERE round_id = :r AND side_id = :s ORDER BY turn_no DESC',
            ['r' => $roundId, 's' => $sideId]) as $row) {
            $body = self::decode((string)$row['body']);
            $summary = is_array($body['summary'] ?? null) ? array_map('intval', $body['summary']) : [];
            $out[] = ['turn_no' => (int)$row['turn_no'], 'resolved_at' => (int)($body['resolved_at'] ?? $row['created_at']), 'summary' => $summary];
        }
        return $out;
    }

    /**
     * One report of a side, or null when the side has none for that turn (the turn does not exist, is still open, or was settled before
     * the side joined).
     * @return ?array<string,mixed>
     */
    public function one(int $roundId, int $sideId, int $turnNo): ?array
    {
        $body = $this->db->fetchValue('SELECT body FROM ord_reports WHERE round_id = :r AND side_id = :s AND turn_no = :n',
            ['r' => $roundId, 's' => $sideId, 'n' => $turnNo]);
        return $body === null ? null : self::decode((string)$body);
    }

    /** @return array<string,mixed> */
    private static function decode(string $json): array
    {
        $body = json_decode($json, true);
        return is_array($body) ? $body : [];
    }
}
