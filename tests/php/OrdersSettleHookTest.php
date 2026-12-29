<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\Random;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Board;
use RealmForge\Orders\BoardView;
use RealmForge\Orders\InvalidSettleResult;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\ReportWords;
use RealmForge\Orders\RoundOutcome;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\SettleResult;
use RealmForge\Orders\SideState;
use RealmForge\Orders\TurnOutcome;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * What a ruleset's `settle()` hook can read and change (docs/ORDERS_PLAN.md#after-phase-4-the-settle-hook-can-act): every side of the round
 * with its seat and its own values, the turn's orders of the ruleset's own types, and the answer's `states`, `create` and `remove`, which
 * the settlement applies in its one transaction before the scores and `roundEnd()`; a request it cannot carry out rolls the whole turn back.
 * It covers too what an order check knows of its writer, the rankings' tiebreak and the names of places in refusals.
 *
 * The board is the one of OrdersGameCase (4 by 3; `1_1` is the lake, `2_0` and `1_2` hills) with its two seats: north has footmen on `0_0` and
 * `3_0`, a tower on `2_0` and a ship on `1_1`, south a footman on `3_1` and a tower on `1_2`. The fog sees one place around each unit, so
 * south, whose tower stands on `1_2`, sees `0_2` but not `0_1`.
 */
final class OrdersSettleHookTest extends OrdersGameCase
{
    private ?HookRules $rules = null;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->rules = new HookRules($config);
    }

    /**
     * Start a round of the test game with the extra order types `raise` and `tithe`, and let the hook answer with $on.
     * @param ?\Closure(TurnOutcome, Board, list<SideState>): SettleResult $on
     * @param array<string,mixed> $changes
     * @return array{0:array{user:int, side:int, units:list<int>}, 1:array{user:int, side:int, units:list<int>}}
     */
    private function play(?\Closure $on = null, array $changes = []): array
    {
        $this->start(['orders' => ['support' => ['enabled' => true, 'foreign' => true], 'extra' => ['raise', 'tithe']]] + $changes);
        $this->rules?->answer($on);
        return [$this->join('north'), $this->join('south')];
    }

    private function placeOf(int $unit): ?string
    {
        $place = $this->db()->fetchValue("SELECT place_key FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND ref_id = :u",
            ['r' => $this->round, 'u' => $unit]);
        return $place === null ? null : (string)$place;
    }

    private function count(string $table, string $where = ''): int
    {
        return (int)$this->db()->fetchValue("SELECT COUNT(*) FROM $table WHERE round_id = :r" . ($where === '' ? '' : " AND $where"), ['r' => $this->round]);
    }

    /** @return array<string,mixed> the state of a side as stored */
    private function stored(int $side): array
    {
        return (array)json_decode((string)$this->side($side)['state'], true);
    }

    /** @return array<string,mixed> the report of a side for a turn as stored */
    private function report(int $side, int $turn = 1): array
    {
        return $this->game->reports->one($this->round, $side, $turn) ?? [];
    }

    /**
     * Everything a settlement writes or changes, to compare before and after a turn that was rolled back.
     * @return array<string,mixed>
     */
    private function snapshot(): array
    {
        $db = $this->db();
        $r = ['r' => $this->round];
        $counts = [];
        foreach (['ord_results', 'ord_events', 'ord_reports', 'ord_orders', 'ord_units', 'ord_turns', 'news'] as $table) {
            $counts[$table] = $this->count($table);
        }
        return [
            'counts' => $counts,
            'units' => $db->fetchAll('SELECT unit_id, side_id, type, name, status, created_turn, ended_turn FROM ord_units WHERE round_id = :r ORDER BY unit_id', $r),
            'places' => $db->fetchAll("SELECT place_key, ref_id FROM map_occupants WHERE round_id = :r AND kind = 'unit' ORDER BY ref_id", $r),
            'sides' => $db->fetchAll('SELECT side_id, status, score, state, idle_turns FROM ord_sides WHERE round_id = :r ORDER BY side_id', $r),
            'turn' => $this->turn(1)['status'],
        ];
    }

    /** Run the settlement of the open turn, which must fail with a mistake of the ruleset, and say what it was. */
    private function failing(): string
    {
        $this->clock->set($this->game->turns->open($this->round)['deadline']);
        $log = (string)ini_set('error_log', '/dev/null');
        try {
            return $this->assertThrows(InvalidSettleResult::class, fn() => $this->game->turns->run())->getMessage();
        } finally {
            ini_set('error_log', $log);
        }
    }

    // ------------------------------------------------------------------ what the hook is given

    public function testTheHookIsGivenEverySideWithItsSeatItsUnitsAndItsOwnValues(): void
    {
        [$north, $south] = $this->play();
        $this->db()->execute('UPDATE ord_sides SET state = :s WHERE side_id = :id', ['s' => '{"gold":12,"list":[1,2]}', 'id' => $north['side']]);
        $this->db()->execute("UPDATE ord_sides SET status = 'dormant' WHERE side_id = :id", ['id' => $south['side']]);
        $this->game->book->set($this->round, $north['side'], [new OrderDraft($north['units'][0], 'move', to: '0_1')]);
        $this->settle();

        $this->assertSame(1, count($this->rules?->got ?? []));
        $sides = $this->rules->got[0]['sides'];
        $this->assertSame([$north['side'], $south['side']], array_map(static fn(SideState $s): int => $s->sideId, $sides), 'every side, lowest id first');
        [$n, $s] = $sides;
        $this->assertSame(['North', 'north', 'active', 4, ['gold' => 12, 'list' => [1, 2]]], [$n->name, $n->seat, $n->status, $n->units, $n->state]);
        $this->assertSame(['South', 'south', 'dormant', 2, []], [$s->name, $s->seat, $s->status, $s->units, $s->state], 'a dormant side is given too, with its empty values');
    }

    public function testASpawnedSideHasNoSeat(): void
    {
        $this->start(['sides' => ['mode' => 'spawn', 'spawn' => ['footman']]]);
        $user = $this->user('ann');
        $this->game->joiner->join($this->round, $user, null, 'Wanderers');
        $this->settle();
        $sides = $this->rules?->got[0]['sides'] ?? [];
        $this->assertSame([['Wanderers', null, 1]], array_map(static fn(SideState $s): array => [$s->name, $s->seat, $s->units], $sides));
    }

    public function testTheScoreAndRoundEndHooksAreGivenTheSeatToo(): void
    {
        $this->play();
        $this->settle();
        $this->assertSame(['north', 'south'], array_map(static fn(SideState $s): ?string => $s->seat, $this->rules?->ends[0]['sides'] ?? []));
        // each side was scored as it joined, and again by the settlement
        $this->assertSame(['north', 'south'], array_map(static fn(SideState $s): ?string => $s->seat, array_slice($this->rules?->scored ?? [], -2)));
    }

    public function testTheTurnsOrdersOfTheRulesetsOwnTypesReachTheHook(): void
    {
        [$north, $south] = $this->play();
        $this->game->book->set($this->round, $north['side'], [
            new OrderDraft($north['units'][0], 'raise', to: '0_1', extra: ['what' => 'footman', 'n' => 2]),
            new OrderDraft($north['units'][1], 'move', to: '3_1'),
            new OrderDraft($north['units'][2], 'tithe', at: '2_0', from: '3_0'),
        ]);
        $this->game->book->set($this->round, $south['side'], [new OrderDraft($south['units'][1], 'tithe')]);
        $this->settle();

        $orders = $this->rules?->got[0]['outcome']->orders ?? [];
        $this->assertSame([
            ['unit' => $north['units'][0], 'side' => $north['side'], 'type' => 'raise', 'place' => '0_1', 'from' => null, 'extra' => ['what' => 'footman', 'n' => 2], 'slot' => null],
            ['unit' => $north['units'][2], 'side' => $north['side'], 'type' => 'tithe', 'place' => '2_0', 'from' => '3_0', 'extra' => [], 'slot' => null],
            ['unit' => $south['units'][1], 'side' => $south['side'], 'type' => 'tithe', 'place' => null, 'from' => null, 'extra' => [], 'slot' => null],
        ], $orders, 'the extra orders only, by unit, with their fields and the decoded values');
        // the resolver holds those units in place and says why
        $row = $this->db()->fetchOne('SELECT outcome, applied, detail FROM ord_results WHERE round_id = :r AND turn_no = 1 AND unit_id = :u',
            ['r' => $this->round, 'u' => $north['units'][0]]) ?? [];
        $this->assertSame(['held', ['type' => 'hold'], 'extra_order'], [$row['outcome'], json_decode((string)$row['applied'], true), json_decode((string)$row['detail'], true)['reason']]);
        $this->assertSame('0_0', $this->placeOf($north['units'][0]));
        // the move is the resolver's, and the south footman held the place, so it bounced
        $this->assertSame('bounced', $this->db()->fetchValue('SELECT outcome FROM ord_results WHERE round_id = :r AND turn_no = 1 AND unit_id = :u', ['r' => $this->round, 'u' => $north['units'][1]]));
    }

    public function testATurnWithNoExtraOrdersHasNone(): void
    {
        $this->play();
        $this->settle();
        $this->assertSame([], $this->rules?->got[0]['outcome']->orders);
    }

    // ------------------------------------------------------------------ the sides' own values

    public function testNewStatesAreWrittenAndReadBackTheNextTurn(): void
    {
        [$north, $south] = $this->play(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(
            states: [$sides[0]->sideId => ['count' => (int)($sides[0]->state['count'] ?? 0) + 1, 'nested' => ['a' => [1, 2], 'name' => 'Ørn']]]));
        $this->settle();
        $this->assertSame(['count' => 1, 'nested' => ['a' => [1, 2], 'name' => 'Ørn']], $this->stored($north['side']));
        $this->assertSame([], $this->stored($south['side']), 'a side that was not named keeps its own');
        $this->assertSame('{}', (string)$this->side($south['side'])['state']);
        $this->settle();
        $this->assertSame(['count' => 2, 'nested' => ['a' => [1, 2], 'name' => 'Ørn']], $this->stored($north['side']));
        $this->assertSame(['count' => 1, 'nested' => ['a' => [1, 2], 'name' => 'Ørn']], $this->rules?->got[1]['sides'][0]->state, 'the second turn was told what the first one wrote');
    }

    public function testAnEmptyStateReplacesWhatWasThere(): void
    {
        [$north] = $this->play(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(states: [$sides[0]->sideId => []]));
        $this->db()->execute('UPDATE ord_sides SET state = :s WHERE side_id = :id', ['s' => '{"gold":3}', 'id' => $north['side']]);
        $this->settle();
        $this->assertSame('{}', (string)$this->side($north['side'])['state']);
    }

    public function testTheScoreAndTheRoundEndHooksSeeTheNewStateAndTheNewUnits(): void
    {
        [$north, $south] = $this->play();
        $first = $north['units'][0];
        $this->rules?->answer(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(
            states: [$north['side'] => ['bonus' => 7]],
            create: [['side' => $south['side'], 'type' => 'footman', 'place' => '3_2']],
            remove: [$first]));
        $this->settle();
        // north: three units left of four, 30 points and a bonus of 7; south: its two and the new one
        $this->assertSame([37, 30], [(int)$this->side($north['side'])['score'], (int)$this->side($south['side'])['score']]);
        $end = $this->rules?->ends[0] ?? ['sides' => [], 'board' => new Board()];
        [$sides, $board] = [$end['sides'], $end['board']];
        $this->assertSame([[$north['side'], 3, ['bonus' => 7]], [$south['side'], 3, []]], array_map(static fn(SideState $s): array => [$s->sideId, $s->units, $s->state], $sides));
        $this->assertSame(false, isset($board->units[$first]), 'the removed unit is not on the board roundEnd() is given');
        $this->assertSame(6, count($board->units), 'and the new one is');
        $this->assertSame([$south['side']], array_values(array_map(static fn(array $u): int => $u['side'], array_filter($board->units, static fn(array $u): bool => $u['place'] === '3_2'))));
    }

    // ------------------------------------------------------------------ creating and removing units

    public function testACreatedUnitStandsOnTheMapAndTakesOrdersNextTurn(): void
    {
        [$north, $south] = $this->play(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => $o->turnNo === 1
            ? new SettleResult(create: [['side' => $sides[0]->sideId, 'type' => 'footman', 'place' => '0_1', 'name' => 'Scout']]) : SettleResult::none());
        $this->settle();

        $row = $this->db()->fetchOne("SELECT unit_id, side_id, type, name, status, created_turn, ended_turn FROM ord_units WHERE round_id = :r AND name = 'Scout'",
            ['r' => $this->round]) ?? [];
        $scout = (int)$row['unit_id'];
        $this->assertSame([$north['side'], 'footman', 'Scout', 'active', 2, null], [(int)$row['side_id'], $row['type'], $row['name'], $row['status'], (int)$row['created_turn'], $row['ended_turn']],
            'it comes into play in the turn after the one that made it');
        $this->assertSame('0_1', $this->placeOf($scout));
        $owner = $this->db()->fetchOne("SELECT owner_kind, owner_ref FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND ref_id = :u", ['r' => $this->round, 'u' => $scout]);
        $this->assertSame(['side', $north['side']], [$owner['owner_kind'] ?? null, (int)($owner['owner_ref'] ?? 0)]);
        $this->assertSame(5, $this->count('ord_units', "side_id = {$north['side']} AND status = 'active'"));
        $this->assertSame(50, (int)$this->side($north['side'])['score'], 'it counts for the side\'s score');
        $this->assertSame(0, $this->count('ord_results', 'unit_id = ' . $scout), 'it was not part of the turn that made it');

        // it can be ordered at once, and moves in the next settlement
        $this->assertSame($scout, $this->game->units->forSide($this->round, $north['side'])[4]['unit_id']);
        $this->game->book->set($this->round, $north['side'], [new OrderDraft($scout, 'move', to: '0_2')]);
        $this->settle();
        $this->assertSame('0_2', $this->placeOf($scout));
        $this->assertSame(['active', 2], [$this->db()->fetchValue('SELECT status FROM ord_units WHERE unit_id = :u', ['u' => $scout]),
            (int)$this->db()->fetchValue('SELECT created_turn FROM ord_units WHERE unit_id = :u', ['u' => $scout])]);
    }

    public function testARemovedUnitIsOffTheMapAndEndedLikeADestroyedOne(): void
    {
        [$north, $south] = $this->play();
        $gone = $north['units'][0];
        $this->rules?->answer(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(remove: [$gone]));
        $this->settle();
        $row = $this->db()->fetchOne('SELECT status, ended_turn FROM ord_units WHERE unit_id = :u', ['u' => $gone]) ?? [];
        $this->assertSame(['destroyed', 1], [$row['status'], (int)$row['ended_turn']]);
        $this->assertSame(null, $this->placeOf($gone));
        $this->assertSame(30, (int)$this->side($north['side'])['score']);
        $this->assertSame(1, $this->count('ord_results', "unit_id = $gone"), 'it took its part in the turn first');
    }

    public function testAPlaceOfARemovedUnitMayTakeANewOneInTheSameAnswer(): void
    {
        [$north, $south] = $this->play();
        $gone = $north['units'][0];
        $this->rules?->answer(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(
            create: [['side' => $south['side'], 'type' => 'footman', 'place' => '0_0']], remove: [$gone]));
        $this->settle();
        $stands = $this->db()->fetchValue("SELECT ref_id FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND place_key = '0_0'", ['r' => $this->round]);
        $this->assertSame(true, $stands !== null && (int)$stands !== $gone);
        $this->assertSame(3, $this->count('ord_units', "side_id = {$south['side']} AND status = 'active'"));
    }

    public function testTheChangesAreWrittenToTheEventsAfterTheMovesOwn(): void
    {
        [$north, $south] = $this->play();
        $gone = $north['units'][1];
        $this->game->book->set($this->round, $north['side'], [new OrderDraft($north['units'][0], 'move', to: '1_0')]);
        $this->rules?->answer(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(
            create: [['side' => $north['side'], 'type' => 'footman', 'place' => '0_1']], remove: [$gone]));
        $this->settle();
        $kinds = array_map(static fn(array $e): string => $e['kind'] . ' ' . $e['place_a'] . ' ' . $e['actors'], $this->db()->fetchAll(
            'SELECT kind, place_a, actors FROM ord_events WHERE round_id = :r AND turn_no = 1 ORDER BY event_id', ['r' => $this->round]));
        $this->assertSame(['move 0_0 [' . $north['side'] . ']', 'remove 3_0 [' . $north['side'] . ']', 'create 0_1 [' . $north['side'] . ']'], $kinds);
    }

    // ------------------------------------------------------------------ what the reports tell

    public function testASideAlwaysLearnsOfItsOwnNewAndLostUnitsAndOthersOnlyWhenTheyWereInSight(): void
    {
        [$north, $south] = $this->play();
        $gone = $north['units'][0];
        $this->rules?->answer(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(
            create: [['side' => $north['side'], 'type' => 'footman', 'place' => '0_1', 'name' => 'Scout'], ['side' => $north['side'], 'type' => 'footman', 'place' => '0_2']],
            remove: [$gone]));
        $this->settle();

        $mine = $this->report($north['side']);
        $changes = array_map(static fn(array $c): string => "{$c['kind']} {$c['type']} {$c['place']} " . ($c['name'] ?? '-'), $mine['changes']);
        $this->assertSame(['remove footman 0_0 -', 'create footman 0_1 Scout', 'create footman 0_2 -'], $changes);
        $onBoard = array_map(static fn(array $b): string => $b['place'] . ($b['own'] ? '*' : ''), $mine['board']);
        $this->assertSame(false, in_array('0_0*', $onBoard, true), 'the removed unit is not on its board');
        $this->assertSame(true, in_array('0_1*', $onBoard, true) && in_array('0_2*', $onBoard, true), 'the new ones are');
        $this->assertSame([], $mine['seen'], 'its own units are told in `changes`, not in `seen`');

        // south sees 0_2 (its tower stands next to it), and so the unit raised there, but not 0_1 and not the unit that left 0_0
        $theirs = $this->report($south['side']);
        $this->assertSame([], $theirs['changes']);
        $this->assertSame([['create', '0_2', null, false, 'footman']], array_map(static fn(array $e): array => [$e['kind'], $e['place_a'], $e['place_b'], $e['who'][0]['own'], $e['who'][0]['type']], $theirs['seen']));
        $seenAt = array_map(static fn(array $b): string => $b['place'], array_filter($theirs['board'], static fn(array $b): bool => !$b['own']));
        $this->assertSame(true, in_array('0_2', $seenAt, true) && !in_array('0_1', $seenAt, true), 'and it sees the new unit on the board');
        $this->assertSame(['footman', 'North'], [$theirs['seen'][0]['who'][0]['type'], $theirs['seen'][0]['who'][0]['side']]);
    }

    public function testTheReportIsPutIntoWords(): void
    {
        [$north, $south] = $this->play();
        $gone = $north['units'][0];
        $this->rules?->answer(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(
            create: [['side' => $north['side'], 'type' => 'footman', 'place' => '0_1', 'name' => 'Scout'], ['side' => $north['side'], 'type' => 'footman', 'place' => '0_2']],
            remove: [$gone]));
        $this->settle();
        $words = new ReportWords(new Lang('orderstest'), $this->game->map->placeNames($this->round));
        $this->assertSame(['You lost your footman, which stood at Plain 1.', 'A new unit joined you at Plain 5: Scout, your footman.',
            'A new unit joined you at Plain 9: your footman.'], $words->tell($this->report($north['side']))['changes']);
        $this->assertSame(['The footman of North appeared at Plain 9.'], $words->tell($this->report($south['side']))['seen']);
    }

    // ------------------------------------------------------------------ mistakes of the ruleset roll the turn back

    public function testEveryRequestTheSettlementCannotCarryOutRollsTheWholeTurnBack(): void
    {
        $units = Rulesets::load('orderstest')['units'];
        $units['footman']['limit'] = 2;
        [$north, $south] = $this->play(null, ['units' => $units]);
        $this->game->book->set($this->round, $north['side'], [new OrderDraft($north['units'][0], 'move', to: '0_1'), new OrderDraft($north['units'][2], 'hold')]);
        $n = $north['side'];
        $new = static fn(array $c): array => $c + ['side' => $n, 'type' => 'footman', 'place' => '0_2'];
        $cases = [
            'a side that is not there' => [new SettleResult(create: [$new(['side' => 424242])]), 'not a side of the round'],
            'a unit type the ruleset does not have' => [new SettleResult(create: [$new(['type' => 'dragon'])]), 'unit type the ruleset does not have'],
            'a place that is not on the map' => [new SettleResult(create: [$new(['place' => '9_9'])]), 'not on the map'],
            'a place the type may not enter' => [new SettleResult(create: [$new(['type' => 'ship'])]), 'ground it may not enter'],
            'a place where a unit stands' => [new SettleResult(create: [$new(['place' => '3_1'])]), 'where a unit already stands'],
            'a tower where only hills will do' => [new SettleResult(create: [$new(['type' => 'tower', 'place' => '1_0'])]), 'ground it may not enter'],
            'two units on one place' => [new SettleResult(create: [$new(['side' => $south['side']]), $new(['side' => $south['side']])]), 'where a unit already stands'],
            'more units of a type than it allows' => [new SettleResult(create: [$new(['place' => '0_2'])]), 'more than the 2 units'],
            'a name that is not allowed' => [new SettleResult(create: [$new(['side' => $south['side'], 'name' => '<b>'])]), 'name that is not allowed'],
            'a unit that is not there' => [new SettleResult(remove: [424242]), 'not in play'],
            'a unit twice' => [new SettleResult(remove: [$south['units'][0], $south['units'][0]]), 'a second time'],
            'values of a side that is not there' => [new SettleResult(states: [424242 => ['a' => 1]]), 'not a side of the round'],
            'values that are a list' => [new SettleResult(states: [$n => [1, 2]]), 'not a list'],
            'values that cannot be stored' => [new SettleResult(states: [$n => ['x' => NAN]]), 'cannot be stored'],
            'values that are too big' => [new SettleResult(states: [$n => ['x' => str_repeat('a', 70000)]]), 'too big'],
            'a good change before a bad one' => [new SettleResult(states: [$n => ['ok' => true]], remove: [$south['units'][0]], create: [$new(['place' => '9_9'])]), 'not on the map'],
        ];
        $before = $this->snapshot();
        foreach ($cases as $what => [$answer, $why]) {
            $this->rules?->answer(fn(): SettleResult => $answer);
            $message = $this->failing();
            $this->assertContains($why, $message, $what);
            $this->assertSame($before, $this->snapshot(), "$what: nothing of the turn was kept");
            $this->assertSame('0_0', $this->placeOf($north['units'][0]), "$what: the units did not move");
        }
        // the next run, with a good answer, settles it
        $this->rules?->answer(null);
        $this->assertSame(1, $this->game->turns->run());
        $this->assertSame('0_1', $this->placeOf($north['units'][0]));
    }

    public function testAUnitTheTurnDestroyedCannotBeRemovedAgain(): void
    {
        $this->start(['sides' => ['mode' => 'seats', 'seats' => [
            'north' => ['start' => ['3_0' => 'footman', '2_1' => 'footman']],
            'south' => ['start' => ['3_1' => 'footman', '1_2' => 'tower']],
        ]], 'resolution' => ['dislodged' => 'destroy']]);
        $north = $this->join('north');
        $south = $this->join('south');
        $this->game->book->set($this->round, $north['side'], [new OrderDraft($north['units'][0], 'move', to: '3_1'),
            new OrderDraft($north['units'][1], 'support', to: '3_1', from: '3_0')]);
        $this->rules?->answer(fn(TurnOutcome $o, Board $b, array $sides): SettleResult => new SettleResult(remove: $o->destroyed));
        $this->assertContains('not in play', $this->failing());
        $this->assertSame(['3_0', '3_1'], [$this->placeOf($north['units'][0]), $this->placeOf($south['units'][0])]);
    }

    // ------------------------------------------------------------------ what an order check knows of its writer

    public function testTheOrderCheckKnowsTheWritersSideSeatAndValues(): void
    {
        [$north, $south] = $this->play();
        $this->db()->execute('UPDATE ord_sides SET state = :s WHERE side_id = :id', ['s' => '{"gold":9}', 'id' => $south['side']]);
        $this->game->book->set($this->round, $south['side'], [new OrderDraft($south['units'][0], 'raise', to: '3_2')]);
        $view = $this->rules?->view;
        $this->assertSame([$south['side'], 'south', ['gold' => 9]], [$view?->side, $view?->seat, $view?->state]);
        $this->assertSame([$south['units'][0], $south['units'][1]], array_keys($view?->own ?? []), 'and still only its own units');
        $this->game->book->set($this->round, $north['side'], [new OrderDraft($north['units'][0], 'raise', to: '0_1')]);
        $view = $this->rules?->view;
        $this->assertSame([$north['side'], 'north', []], [$view?->side, $view?->seat, $view?->state]);
    }

    // ------------------------------------------------------------------ the rankings' tiebreak

    /**
     * Two sides with the same score (no points for units): south joined first and has two units, north joined second and has four.
     * @param array<string,mixed> $rankings
     * @return array{0:array{user:int, side:int, units:list<int>}, 1:array{user:int, side:int, units:list<int>}}
     */
    private function tied(array $rankings): array
    {
        $this->start(['score' => ['unit' => 0]] + ($rankings === [] ? [] : ['rankings' => $rankings]));
        $south = $this->join('south');
        $north = $this->join('north');
        return [$north, $south];
    }

    public function testTheNoneTiebreakLeavesSidesWithTheSameScoreLevelAndListsThemInJoiningOrder(): void
    {
        [$north, $south] = $this->tied(['tiebreak' => 'none']);
        $this->assertSame(['none'], [$this->game->ruleset->rankings()['tiebreak']]);
        $this->assertSame([$south['side'], $north['side']], array_column($this->game->rankings($this->round, 10), 'side_id'), 'a stable order, nothing more');
        $this->assertSame([1, 1], [$this->game->sides->rank($this->round, $south['side']), $this->game->sides->rank($this->round, $north['side'])],
            'joining first is no place of its own');
        $this->settle();
        $this->assertSame([1, 1], [$this->report($south['side'])['rank'], $this->report($north['side'])['rank']]);
    }

    public function testTheUnitsTiebreakPutsTheSideWithMoreUnitsInPlayFirst(): void
    {
        [$north, $south] = $this->tied([]);
        $this->assertSame(['units'], [$this->game->ruleset->rankings()['tiebreak']], 'units is the default');
        $this->assertSame([$north['side'], $south['side']], array_column($this->game->rankings($this->round, 10), 'side_id'));
        $this->assertSame([1, 2], array_column($this->game->rankings($this->round, 10), 'rank'), 'more units is a better place, not a shared one');
        $this->settle();
        $this->assertSame([2, 1], [$this->report($south['side'])['rank'], $this->report($north['side'])['rank']], 'the report says the same');
        $final = $this->game->sides->standings($this->db(), $this->round);
        $this->assertSame([$north['side'], $south['side']], array_column($final, 'side_id'), 'and so do the final standings');
        // a higher score still wins
        $this->db()->execute('UPDATE ord_sides SET score = 5 WHERE side_id = :s', ['s' => $south['side']]);
        $this->assertSame([$south['side'], $north['side']], array_column($this->game->rankings($this->round, 10), 'side_id'));
    }

    public function testTheTiebreakIsCheckedByTheSchema(): void
    {
        $config = Rulesets::load('orderstest');
        $this->assertSame([], (new \RealmForge\Orders\Rulesets\OrdersRulesetSchema())->validate($config + ['rankings' => ['tiebreak' => 'units']]));
        $this->assertSame(['rankings.tiebreak must be one of units, none'], (new \RealmForge\Orders\Rulesets\OrdersRulesetSchema())->validate($config + ['rankings' => ['tiebreak' => 'random']]));
        $this->assertContains('rankings.size', implode(' ', (new \RealmForge\Orders\Rulesets\OrdersRulesetSchema())->validate($config + ['rankings' => ['size' => 3]])));
    }

    // ------------------------------------------------------------------ places in refusals

    public function testARefusalCarriesTheKeyAndTheNameOfThePlace(): void
    {
        [$north] = $this->play();
        $unit = $north['units'][0];
        $refused = function (OrderDraft $draft) use ($north): GameError {
            $e = $this->assertThrows(GameError::class, fn() => $this->game->book->set($this->round, $north['side'], [$draft]));
            return $e instanceof GameError ? $e : new GameError('none');
        };
        $e = $refused(new OrderDraft($unit, 'move', to: '3_2'));
        $this->assertSame(['not_adjacent', ['place' => '3_2', 'place_name' => 'Plain 12']], [$e->key, $e->params]);
        $e = $refused(new OrderDraft($north['units'][2], 'support', at: '2_1'));   // a tower stands on hills only
        $this->assertSame(['blocked_terrain', ['place' => '2_1', 'place_name' => 'Plain 7']], [$e->key, $e->params]);
        $e = $refused(new OrderDraft($unit, 'move', to: 'nowhere'));
        $this->assertSame(['bad_place', ['place' => 'nowhere', 'place_name' => 'nowhere']], [$e->key, $e->params], 'a place the map does not have is shown as it was written');
        $e = $refused(new OrderDraft($unit, 'support', from: '3_2', to: '1_0'));
        $this->assertSame(['not_adjacent', ['place' => '3_2', 'place_name' => 'Plain 12']], [$e->key, $e->params]);
        // a refusal of the ruleset's own check that names a place is given the same
        $e = $refused(new OrderDraft($unit, 'raise', to: '9_9'));
        $this->assertSame(['bad_place', ['place' => '9_9', 'place_name' => '9_9']], [$e->key, $e->params]);
        $e = $refused(new OrderDraft($unit, 'raise'));
        $this->assertSame(['bad_place', []], [$e->key, $e->params]);

        $lang = new Lang('orderstest');
        $this->assertSame('Plain 12 is not next to the unit.', $lang->t('error.not_adjacent', ['place' => '3_2', 'place_name' => 'Plain 12']));
        $this->assertSame('Lake 6 is not a place this order can name.', $lang->t('error.bad_place', ['place' => '1_1', 'place_name' => 'Lake 6']));
        // the places other messages name are still printed as they come
        $this->assertSame('There is no place called 9_9 on the map.', $lang->t('error.no_such_place', ['place' => '9_9']));
    }
}

/**
 * A ruleset of the test game with two extra order types, `raise` (that names a place) and `tithe`, that keeps a record of what its hooks
 * are given and answers `settle()` with what the test chose.
 */
final class HookRules extends ConfigOrdersRuleset
{
    /** @var list<array{outcome:TurnOutcome, board:Board, sides:list<SideState>}> */
    public array $got = [];

    /** @var list<array{sides:list<SideState>, board:Board}> */
    public array $ends = [];

    /** @var list<SideState> every side that `score()` was asked about last */
    public array $scored = [];

    public ?BoardView $view = null;

    /** @var ?\Closure(TurnOutcome, Board, list<SideState>): SettleResult */
    private ?\Closure $answer = null;

    /** @param ?\Closure(TurnOutcome, Board, list<SideState>): SettleResult $answer */
    public function answer(?\Closure $answer): void
    {
        $this->answer = $answer;
    }

    public function checkOrder(OrderDraft $order, BoardView $board): ?string
    {
        $this->view = $board;
        if ($order->type === 'raise') {
            return $order->to !== null && isset($board->terrain[$order->to]) ? null : 'bad_place';
        }
        return $order->type === 'tithe' ? null : 'bad_order';
    }

    public function settle(TurnOutcome $outcome, Board $board, Random $random, array $sides): SettleResult
    {
        $this->got[] = ['outcome' => $outcome, 'board' => $board, 'sides' => $sides];
        return $this->answer === null ? SettleResult::none() : ($this->answer)($outcome, $board, $sides);
    }

    public function score(SideState $side): int
    {
        $this->scored[] = $side;
        return parent::score($side) + (int)($side->state['bonus'] ?? 0);
    }

    public function roundEnd(array $sides, Board $board): ?RoundOutcome
    {
        $this->ends[] = ['sides' => $sides, 'board' => $board];
        return null;
    }
}
