<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\Random;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\Board;
use RealmForge\Orders\BoardView;
use RealmForge\Orders\Game;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\ReportWords;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\SettleResult;
use RealmForge\Orders\TurnOutcome;
use RealmForge\Services\Migrator;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * The orders a side gives as a whole, with no unit to carry them (docs/ORDERS_PLAN.md#orders-a-side-gives-without-a-unit): writing,
 * replacing and taking them back, the checks of the engine and of the ruleset, the limit for a turn, sealing, idle counting, what the
 * settle hook is given and what the side's report says. The test ruleset declares `muster` (a place is needed, two a turn); some tests
 * add `tithe` (no place, one a turn), `scout` (a place if the side likes, one a turn) and `raise` (an order of a unit).
 *
 * The board is the one of OrdersGameCase: north has footmen on 0_0 and 3_0, a tower on 2_0 and a ship on 1_1, south a footman on
 * 3_1 and a tower on 1_2.
 */
final class OrdersSideOrdersTest extends OrdersGameCase
{
    private ?SideRules $rules = null;

    /** @var array{user:int, side:int, units:list<int>} */
    private array $north;
    /** @var array{user:int, side:int, units:list<int>} */
    private array $south;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->rules = new SideRules($config);
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->seat();
    }

    private function rules(): SideRules
    {
        return $this->rules ?? throw new \LogicException('The game has its ruleset from start() on');
    }

    private function seat(): void
    {
        $this->north = $this->join('north');
        $this->south = $this->join('south');
    }

    /** A game whose side orders are muster (two a turn, a place needed), tithe (one, no place), scout (one, a place if wanted) and the unit order raise. */
    private function many(): void
    {
        $this->start(['orders' => ['support' => ['enabled' => true, 'foreign' => true], 'extra' => [
            ['type' => 'muster', 'scope' => 'side', 'place' => 'required', 'per_turn' => 2],
            ['type' => 'tithe', 'scope' => 'side', 'place' => 'none'],
            ['type' => 'scout', 'scope' => 'side', 'place' => 'optional'],
            'raise',
        ]]]);
        $this->seat();
    }

    /** @return array<string,mixed> */
    private function put(string $type, ?string $place = null, array $extra = [], ?int $slot = null, ?array $side = null): array
    {
        return $this->game->book->setSide($this->round, ($side ?? $this->north)['side'], $type, $place, $extra, $slot);
    }

    private function rows(?int $side = null, int $turn = 1): int
    {
        return (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_side_orders WHERE round_id = :r AND turn_no = :n' . ($side === null ? '' : ' AND side_id = :s'),
            ['r' => $this->round, 'n' => $turn] + ($side === null ? [] : ['s' => $side]));
    }

    /** @return array<string,mixed> */
    private function stored(int $slot, ?int $side = null): array
    {
        return $this->db()->fetchOne('SELECT * FROM ord_side_orders WHERE round_id = :r AND turn_no = 1 AND side_id = :s AND slot = :n',
            ['r' => $this->round, 's' => $side ?? $this->north['side'], 'n' => $slot]) ?? [];
    }

    private function refuses(string $key, string $type, ?string $place = null, array $extra = [], ?int $slot = null): GameError
    {
        $before = $this->rows();
        $e = $this->assertThrows(GameError::class, fn() => $this->put($type, $place, $extra, $slot));
        $this->assertTrue($e instanceof GameError && $e->key === $key, "$type at " . ($place ?? 'nowhere') . " is refused with $key");
        $this->assertSame($before, $this->rows(), "$key saves nothing");
        return $e instanceof GameError ? $e : new GameError('x');
    }

    // ------------------------------------------------------------------ writing

    public function testAnOrderGoesIntoTheFirstFreeSlotAndIsReadBackWithItsDetails(): void
    {
        $this->clock->set(self::at(0, 9));
        $first = $this->put('muster', '1_0');
        $this->assertSame(['slot' => 1, 'type' => 'muster', 'place' => '1_0', 'revision' => 1, 'updated_at' => self::at(0, 9)], $first);
        $this->clock->set(self::at(0, 10));
        $second = $this->put('muster', '0_1');
        $this->assertSame(['slot' => 2, 'type' => 'muster', 'place' => '0_1', 'revision' => 1, 'updated_at' => self::at(0, 10)], $second);
        $this->assertSame([$first, $second], $this->game->book->sideOrdersOf($this->round, 1, $this->north['side']));
        $this->assertSame(['muster', '1_0', null, '1'], [$this->stored(1)['type'], $this->stored(1)['place'], $this->stored(1)['extra'], (string)$this->stored(1)['revision']]);
        $this->assertSame([2, 0], [$this->rows($this->north['side']), $this->rows($this->south['side'])], 'the rows are the side\'s own');
        $this->assertSame([], $this->game->book->ofSide($this->round, 1, $this->north['side']), 'and they are not the orders of a unit');
    }

    public function testTheValuesOfAnOrderAreKeptAsJson(): void
    {
        $this->start(['orders' => ['extra' => [['type' => 'muster', 'scope' => 'side']]]]);
        $this->seat();
        $this->rules()->values = true;
        $out = $this->put('muster', '1_0', ['size' => 3, 'note' => 'north gate']);
        $this->assertSame(['size' => 3, 'note' => 'north gate'], $out['extra']);
        $this->assertSame(['size' => 3, 'note' => 'north gate'], (array)json_decode((string)$this->stored(1)['extra'], true));
        $this->assertSame('bad_order', $this->refusal(fn() => $this->put('muster', '0_1', ['blob' => str_repeat('x', 70000)], 1)), 'a value too big for the column is refused');
        $this->assertSame(3, $this->game->book->sideOrdersOf($this->round, 1, $this->north['side'])[0]['extra']['size']);
    }

    public function testWritingTheSameOrderAgainChangesNothing(): void
    {
        $this->clock->set(self::at(0, 9));
        $heard = [];
        $this->put('muster', '1_0');
        $this->game->hooks->add('orders.set', static function (array $event) use (&$heard): void {
            $heard[] = $event;
        });
        $this->clock->set(self::at(0, 10));
        $again = $this->put('muster', '1_0');   // with no slot: the side has this order already
        $named = $this->put('muster', '1_0', slot: 1);   // naming the slot that holds it
        $this->assertSame($again, $named);
        $this->assertSame([1, 1, self::at(0, 9)], [$again['slot'], $again['revision'], $again['updated_at']]);
        $this->assertSame(1, $this->rows());
        $this->assertSame([], $heard, 'no change, no event');
    }

    public function testNamingASlotReplacesWhatItHoldsAndNamingAFreeOneFillsIt(): void
    {
        $this->clock->set(self::at(0, 9));
        $this->put('muster', '1_0');
        $this->put('muster', '0_1');
        $this->clock->set(self::at(0, 11));
        $replaced = $this->put('muster', '2_2', slot: 2);
        $this->assertSame(['slot' => 2, 'type' => 'muster', 'place' => '2_2', 'revision' => 2, 'updated_at' => self::at(0, 11)], $replaced);
        $this->assertSame([1, self::at(0, 9)], [$this->stored(1)['revision'] + 0, (int)$this->stored(1)['updated_at']], 'the other slot is as it was');
        $this->assertSame(2, $this->rows());

        $this->game->book->clearSide($this->round, $this->north['side'], 1);
        $filled = $this->put('muster', '3_2', slot: 1);   // a free slot, named
        $this->assertSame([1, 1], [$filled['slot'], $filled['revision']]);
        $this->assertSame('too_many_orders', $this->refusal(fn() => $this->put('muster', '0_2', slot: 3)), 'there is no third slot');
        $this->assertSame('bad_order', $this->refusal(fn() => $this->put('muster', '0_2', slot: 0)));
        $this->assertSame(2, $this->rows());
    }

    public function testASideMayGiveNoMoreOfAKindThanPerTurnAllows(): void
    {
        $this->put('muster', '1_0');
        $this->put('muster', '0_1');
        $e = $this->refuses('too_many_orders', 'muster', '2_2');
        $this->assertSame(['max' => 2], $e->params);
        $this->refuses('too_many_orders', 'muster', '1_0', slot: 3);
        $this->put('muster', '2_2', slot: 1);   // replacing is not adding
        $this->game->book->clearSide($this->round, $this->north['side'], 2);
        $this->assertSame(2, $this->put('muster', '0_2')['slot'], 'the freed slot is the first free one');
        $lang = new Lang('orderstest');
        $this->assertContains('at most 2 orders of this kind', $lang->t('error.too_many_orders', $e->params));
    }

    public function testEachKindHasItsOwnLimitAndTheSlotsAreSharedBetweenThem(): void
    {
        $this->many();
        $this->assertSame(1, $this->put('tithe')['slot']);
        $this->assertSame(2, $this->put('muster', '1_0')['slot']);
        $this->assertSame(3, $this->put('scout')['slot'], 'the slots are the side\'s, whatever the kind');
        $this->assertSame(4, $this->put('muster', '0_1')['slot']);
        $this->assertSame('too_many_orders', $this->refusal(fn() => $this->put('tithe', null, [], 5)), 'there are four slots in all and a tithe is allowed once');
        $this->assertSame('too_many_orders', $this->refusal(fn() => $this->put('scout', '0_0')), 'one scout a turn');
        $this->assertSame(['tithe', 'muster', 'scout', 'muster'], array_column($this->game->book->sideOrdersOf($this->round, 1, $this->north['side']), 'type'));
        // a slot may change its kind when the new kind has room
        $this->assertSame('too_many_orders', $this->refusal(fn() => $this->put('scout', '0_0', [], 1)), 'a second scout is one too many');
        $this->assertSame('too_many_orders', $this->refusal(fn() => $this->put('muster', '2_2', [], 3)), 'and a third muster');
        $this->game->book->clearSide($this->round, $this->north['side'], 4);
        $changed = $this->put('muster', '2_2', slot: 3);
        $this->assertSame(['muster', 2], [$changed['type'], $changed['revision']], 'the scout became a muster');
        $this->assertSame(4, $this->put('scout', '3_2')['slot'], 'which leaves room for a scout');
    }

    // ------------------------------------------------------------------ what the engine checks

    public function testThePlaceIsNeededNamedOnTheMapOrLeftOutAsTheKindSays(): void
    {
        $this->many();
        $this->assertSame('place_needed', $this->refuses('place_needed', 'muster')->key);
        $e = $this->refuses('bad_place', 'muster', '9_9');
        $this->assertSame(['place' => '9_9', 'place_name' => '9_9'], $e->params);
        $e = $this->refuses('bad_place', 'tithe', '1_0');
        $this->assertSame('1_0', $e->params['place']);
        $this->assertTrue(isset($e->params['place_name']), 'the refusal names the place as the map does');
        $this->assertSame([null, '1_0'], [$this->put('scout')['place'] ?? null, $this->put('scout', '1_0', slot: 1)['place']], 'a place that may be left out, or named');
        $this->assertSame('bad_place', $this->refusal(fn() => $this->put('scout', 'nowhere', [], 1)));
        $this->assertSame('1_0', $this->stored(1)['place'], 'the order in the slot is as it was');
        $this->assertContains('9_9 is not a place this order can name.', (new Lang('orderstest'))->t('error.bad_place', ['place' => '9_9', 'place_name' => '9_9']));
        $this->assertContains('needs a place', (new Lang('orderstest'))->t('error.place_needed'));
    }

    public function testOnlyTheKindsDeclaredWithSideScopeCanBeGivenAsWhole(): void
    {
        $this->many();
        foreach (['raise', 'move', 'hold', 'support', 'build'] as $type) {
            $this->refuses('bad_order', $type, '1_0');
        }
        // and an order of a unit cannot be of a side kind
        $this->assertSame('bad_order', $this->refusal(fn() => $this->game->book->set($this->round, $this->north['side'], [new OrderDraft($this->north['units'][0], 'muster', to: '1_0')])));
        $this->assertSame('not_your_unit', $this->refusal(fn() => $this->game->book->set($this->round, $this->north['side'], [OrderDraft::forSide('muster', '1_0')])),
            'the draft of a side order is no way to give a unit one');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_orders WHERE round_id = :r', ['r' => $this->round]));
        // raise, on the other hand, is a unit's
        $stored = $this->game->book->set($this->round, $this->north['side'], [new OrderDraft($this->north['units'][0], 'raise', to: '1_0')]);
        $this->assertSame('raise', $stored[0]['type']);
    }

    // ------------------------------------------------------------------ what the ruleset checks

    public function testTheRulesetsCheckSeesTheSideAndNoUnitAndMayRefuse(): void
    {
        $this->db()->execute("UPDATE ord_sides SET state = :s WHERE side_id = :id", ['s' => '{"gold":7}', 'id' => $this->north['side']]);
        $this->put('muster', '1_0', slot: 1);
        $draft = $this->rules?->draft;
        $this->assertTrue($draft instanceof OrderDraft && $draft->isForSide(), 'the draft is one of a side');
        $this->assertSame([0, 'muster', '1_0', null, null, [], []], [$draft?->unit, $draft?->type, $draft?->to, $draft?->at, $draft?->from, $draft?->retreat, $draft?->extra]);
        $view = $this->rules?->view;
        $this->assertTrue($view instanceof BoardView);
        $this->assertSame([$this->north['side'], 'north', ['gold' => 7]], [$view?->side, $view?->seat, $view?->state]);
        $this->assertSame($this->north['units'], array_keys($view?->own ?? []), 'all its units in play and nobody else\'s');
        $this->assertSame(12, count($view?->terrain ?? []));
        $this->assertSame(['footman', '0_0'], [$view?->own[$this->north['units'][0]]['type'], $view?->own[$this->north['units'][0]]['place']]);

        // the ruleset refuses the lake, and the refusal names the place like any other
        $e = $this->refuses('blocked_terrain', 'muster', '1_1');
        $this->assertSame('1_1', $e->params['place']);
        $this->assertSame('1_0', $this->stored(1)['place']);
        // the engine's own checks come first: the ruleset is not asked about a type or a place the engine refused
        $this->rules()->draft = null;
        $this->refuses('bad_place', 'muster', '9_9');
        $this->assertNull($this->rules()->draft);
    }

    public function testAConfigOnlyRulesetTakesASideOrderWithoutValuesOfItsOwn(): void
    {
        $game = new Game($this->db(), new ConfigOrdersRuleset(Rulesets::load('orderstest')), static::$config, $this->clock, new FixedRandom());
        $this->db()->execute('DELETE FROM rounds');
        $round = $game->rounds->start('Round 2', 10);
        $joined = $game->joiner->join($round, $this->user('eve'), 'north', null);
        $this->assertSame(1, $game->book->setSide($round, $joined['side_id'], 'muster', '1_0')['slot']);
        $e = $this->assertThrows(GameError::class, fn() => $game->book->setSide($round, $joined['side_id'], 'muster', '0_1', ['size' => 3]));
        $this->assertSame('bad_order', $e instanceof GameError ? $e->key : '', 'nothing says what its values mean');
    }

    // ------------------------------------------------------------------ the turn, the side

    public function testNothingIsSavedWhenTheTurnIsClosedOrTheSideIsOutOrThereIsNone(): void
    {
        $this->put('muster', '1_0');
        $this->clock->set(self::at(0, 19, 56));   // inside the lock of five minutes
        $this->assertSame('turn_closed', $this->refusal(fn() => $this->put('muster', '0_1')));
        $this->assertSame('turn_closed', $this->refusal(fn() => $this->game->book->clearSide($this->round, $this->north['side'], 1)));
        $this->assertSame(1, $this->rows());
        $this->clock->set(self::at(0, 12));
        $this->db()->execute("UPDATE ord_turns SET status = 'resolving' WHERE round_id = :r", ['r' => $this->round]);
        $this->assertSame('turn_closed', $this->refusal(fn() => $this->put('muster', '0_1')), 'a settlement in progress');
        $this->db()->execute("UPDATE ord_turns SET status = 'open' WHERE round_id = :r", ['r' => $this->round]);

        $this->db()->execute("UPDATE ord_sides SET status = 'out' WHERE side_id = :s", ['s' => $this->north['side']]);
        $this->assertSame('side_out', $this->refusal(fn() => $this->put('muster', '0_1')));
        $this->assertSame('side_out', $this->refusal(fn() => $this->game->book->clearSide($this->round, $this->north['side'], 1)));
        $this->assertSame('no_side', $this->refusal(fn() => $this->game->book->setSide($this->round, 424242, 'muster', '0_1')));
        $this->assertSame('no_side', $this->refusal(fn() => $this->game->book->clearSide($this->round, 424242, 1)));
        $this->assertSame(1, $this->rows());
    }

    public function testASideCannotUseAnotherRoundsOrAnotherSidesSlots(): void
    {
        $this->put('muster', '1_0');
        $theirs = $this->put('muster', '3_2', side: $this->south);
        $this->assertSame(1, $theirs['slot'], 'each side has slots of its own');
        $this->assertSame(1, $this->game->book->clearSide($this->round, $this->south['side'], 1));
        $this->assertSame([1, 0], [$this->rows($this->north['side']), $this->rows($this->south['side'])]);
        $this->assertSame('muster', $this->stored(1)['type']);
    }

    // ------------------------------------------------------------------ taking them back

    public function testAnOrderIsTakenBackBySlotAndAllAtOnceWithTheUnitOrders(): void
    {
        $this->put('muster', '1_0');
        $this->put('muster', '0_1');
        $this->game->book->set($this->round, $this->north['side'], [new OrderDraft($this->north['units'][0], 'hold')]);
        $this->assertSame(1, $this->game->book->clearSide($this->round, $this->north['side'], 1));
        $this->assertSame(0, $this->game->book->clearSide($this->round, $this->north['side'], 1), 'an empty slot has nothing to take back');
        $this->assertSame([2], array_column($this->game->book->sideOrdersOf($this->round, 1, $this->north['side']), 'slot'));
        $this->assertSame(1, $this->game->book->clear($this->round, $this->north['side'], [$this->north['units'][0]]), 'a unit\'s order is taken back on its own');
        $this->assertSame(1, $this->rows(), 'and that leaves the side\'s order');
        $this->put('muster', '2_2');
        $this->game->book->set($this->round, $this->north['side'], [new OrderDraft($this->north['units'][1], 'hold')]);
        $this->assertSame(3, $this->game->book->clearAll($this->round, $this->north['side']), 'the unit\'s order and both of the side\'s');
        $this->assertSame([0, 0], [$this->rows(), (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_orders WHERE round_id = :r', ['r' => $this->round])]);
        $this->assertSame(0, $this->game->book->clearAll($this->round, $this->north['side']));
    }

    public function testTheHookTellsTheSlotsThatChangedAndNeverTheOrders(): void
    {
        $seen = [];
        $this->game->hooks->add('orders.set', static function (array $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->put('muster', '1_0');
        $this->put('muster', '0_1');
        $this->put('muster', '2_2', slot: 2);
        $this->game->book->clearSide($this->round, $this->north['side'], 1);
        $this->game->book->clearAll($this->round, $this->north['side']);
        $base = ['round_id' => $this->round, 'turn_no' => 1, 'side_id' => $this->north['side'], 'units' => []];
        $this->assertSame([
            $base + ['slots' => [1], 'cleared' => false],
            $base + ['slots' => [2], 'cleared' => false],
            $base + ['slots' => [2], 'cleared' => false],
            $base + ['slots' => [1], 'cleared' => true],
            $base + ['slots' => [2], 'cleared' => true],
        ], $seen);
        $this->assertNotContains('1_0', json_encode($seen, JSON_THROW_ON_ERROR), 'no place of an order is in what a module hears');
    }

    // ------------------------------------------------------------------ idle sides

    public function testAnOrderOfTheSideWakesItAndCountsAsWrittenWhenIdlesAreCounted(): void
    {
        $this->db()->execute("UPDATE ord_sides SET status = 'dormant', idle_turns = 4 WHERE side_id = :s", ['s' => $this->north['side']]);
        $this->put('muster', '1_0');
        $this->assertSame(['active', '0'], [$this->side($this->north['side'])['status'], (string)$this->side($this->north['side'])['idle_turns']]);

        $this->settle();   // north gave only a side order, south gave none
        $this->assertSame(['active', '0'], [$this->side($this->north['side'])['status'], (string)$this->side($this->north['side'])['idle_turns']], 'a turn with a side order is a turn written');
        $this->assertSame(['active', '1'], [$this->side($this->south['side'])['status'], (string)$this->side($this->south['side'])['idle_turns']]);
    }

    public function testASideThatOnlyGivesSideOrdersIsNeverMarkedDormant(): void
    {
        for ($turn = 1; $turn <= 4; $turn++) {
            $this->put('muster', '1_0');
            $this->settle();
        }
        $this->assertSame(['active', '0'], [$this->side($this->north['side'])['status'], (string)$this->side($this->north['side'])['idle_turns']]);
        $this->assertSame('dormant', $this->side($this->south['side'])['status'], 'three turns of silence, and the silent side is dormant');
    }

    public function testTheAdminSeesThatASideHasWrittenAndNothingMore(): void
    {
        $this->clock->set(self::at(0, 9));
        $this->put('muster', '1_0');
        $progress = $this->game->turnProgress($this->round, 1);
        $this->assertSame(['sides' => 2, 'written' => 1, 'waiting' => ['South']], $progress);
        $this->assertSame(['sides', 'written', 'waiting'], array_keys($progress));
        $this->assertNotContains('muster', json_encode($progress, JSON_THROW_ON_ERROR));
        $this->assertSame(1, $this->game->activePlayerCount($this->round, self::at(0, 8) + 1), 'the side counts as having been active');
    }

    // ------------------------------------------------------------------ sealing

    public function testNoOneReadsAnotherSidesOrdersOfAnOpenTurn(): void
    {
        $this->put('muster', '1_0');
        $this->put('muster', '0_1');
        $this->assertSame([], $this->game->book->sideOrdersOf($this->round, 1, $this->south['side']), 'a read is of the side named, and south has none');
        $mine = $this->game->overview($this->south['user']);
        $this->assertSame([], $mine['side']['side_orders'] ?? null);
        $theirs = $this->game->overview($this->north['user']);
        $this->assertSame([1, 2], array_column($theirs['side']['side_orders'] ?? [], 'slot'));
        $this->assertSame([0, 4], [$theirs['turn']['ordered'] ?? null, $theirs['turn']['units'] ?? null], 'the count of ordered units is of units only');
        $this->assertNotContains('1_0', json_encode($mine, JSON_THROW_ON_ERROR), 'nothing of north\'s order is in south\'s view');
        // the API's lists, asked as south, hold nothing of north's
        $lists = $this->game->apiLists();
        $answer = ($lists['orders'])($this->south['user'], []);
        $this->assertSame([], $answer['side_orders']);
        $own = ($lists['orders'])($this->north['user'], []);
        $this->assertSame([1, 2], array_column($own['side_orders'], 'slot'));
    }

    // ------------------------------------------------------------------ settlement

    public function testTheSettleHookIsGivenTheSideOrdersWithNoUnitAfterTheOnesOfUnits(): void
    {
        $this->many();
        $this->put('muster', '1_0');
        $this->put('tithe', null, [], null, $this->south);
        $this->put('muster', '0_1', side: $this->south);
        $this->put('muster', '2_2');
        $this->game->book->set($this->round, $this->south['side'], [new OrderDraft($this->south['units'][0], 'raise', to: '2_1', from: '3_0')]);
        $this->game->book->set($this->round, $this->north['side'], [new OrderDraft($this->north['units'][2], 'raise', to: '3_2')]);
        $this->settle();

        $orders = $this->rules?->outcomes[0]->orders ?? [];
        $n = $this->north['side'];
        $s = $this->south['side'];
        $this->assertSame([
            ['unit' => $this->north['units'][2], 'side' => $n, 'type' => 'raise', 'place' => '3_2', 'from' => null, 'extra' => [], 'slot' => null],
            ['unit' => $this->south['units'][0], 'side' => $s, 'type' => 'raise', 'place' => '2_1', 'from' => '3_0', 'extra' => [], 'slot' => null],
            ['unit' => null, 'side' => $n, 'type' => 'muster', 'place' => '1_0', 'from' => null, 'extra' => [], 'slot' => 1],
            ['unit' => null, 'side' => $n, 'type' => 'muster', 'place' => '2_2', 'from' => null, 'extra' => [], 'slot' => 2],
            ['unit' => null, 'side' => $s, 'type' => 'tithe', 'place' => null, 'from' => null, 'extra' => [], 'slot' => 1],
            ['unit' => null, 'side' => $s, 'type' => 'muster', 'place' => '0_1', 'from' => null, 'extra' => [], 'slot' => 2],
        ], $orders, 'units\' orders first by unit, then the sides\' by side and slot');
    }

    public function testTheSettleHookCanActOnASideOrder(): void
    {
        $this->rules()->raise = true;
        $this->put('muster', '1_0');
        $this->put('muster', '0_1');
        $this->settle();
        $units = $this->db()->fetchAll("SELECT u.side_id, u.type, o.place_key FROM ord_units u JOIN map_occupants o ON o.kind = 'unit' AND o.ref_id = u.unit_id
            WHERE u.round_id = :r AND u.created_turn = 2 ORDER BY o.place_key", ['r' => $this->round]);
        $this->assertSame([[$this->north['side'], 'footman', '0_1'], [$this->north['side'], 'footman', '1_0']],
            array_map(static fn(array $u): array => [(int)$u['side_id'], (string)$u['type'], (string)$u['place_key']], $units), 'the hook raised a footman at each place mustered');
    }

    public function testTheOrdersStayUnderTheirTurnAndTheNextTurnStartsWithNone(): void
    {
        $this->put('muster', '1_0');
        $this->settle();
        $this->assertSame([1, 0], [$this->rows(null, 1), $this->rows(null, 2)]);
        $this->assertSame([], $this->game->book->sideOrdersOf($this->round, 2, $this->north['side']));
        $this->assertSame([], $this->game->overview($this->north['user'])['side']['side_orders'] ?? null, 'nothing carries over to the next turn');
        $this->assertSame(1, $this->put('muster', '1_0')['slot'], 'and the slots start from the first again');
        $this->assertSame([1, 1], [$this->rows(null, 1), $this->rows(null, 2)]);
    }

    // ------------------------------------------------------------------ the report

    public function testTheReportTellsTheSideItsOwnOrdersAndNoOneElses(): void
    {
        $this->put('muster', '1_0');
        $this->put('muster', '0_1');
        $this->put('muster', '3_2', side: $this->south);
        $this->settle();
        $north = $this->game->reports->one($this->round, $this->north['side'], 1) ?? [];
        $south = $this->game->reports->one($this->round, $this->south['side'], 1) ?? [];
        $this->assertSame([[1, 'muster', '1_0', []], [2, 'muster', '0_1', []]],
            array_map(static fn(array $o): array => [$o['slot'], $o['type'], $o['place'], $o['extra']], $north['side_orders']));
        $this->assertSame([[1, 'muster', '3_2', []]], array_map(static fn(array $o): array => [$o['slot'], $o['type'], $o['place'], $o['extra']], $south['side_orders']));
        $this->assertNotContains('"slot":2', json_encode($south, JSON_THROW_ON_ERROR), 'south\'s report has nothing of north\'s second order');

        $words = new ReportWords(new Lang('orderstest'), $this->game->map->placeNames($this->round));
        $told = $words->tell($north);
        $this->assertCount(2, $told['side_orders']);
        $names = $this->game->map->placeNames($this->round);
        $this->assertSame(['Your side ordered: Muster at ' . ($names['1_0'] ?? '1_0') . '.', 'Your side ordered: Muster at ' . ($names['0_1'] ?? '0_1') . '.'], $told['side_orders']);
    }

    public function testASideWithNoSideOrdersHasAnEmptyListInItsReport(): void
    {
        $this->settle();
        $report = $this->game->reports->one($this->round, $this->north['side'], 1) ?? [];
        $this->assertSame([], $report['side_orders'] ?? null);
        $this->assertSame([], (new ReportWords(new Lang('orderstest'), []))->tell($report)['side_orders']);
    }

    // ------------------------------------------------------------------ the round's end and the migration

    public function testTheRoundsEndClearsTheOrders(): void
    {
        $this->put('muster', '1_0');
        $this->put('muster', '1_0', side: $this->south);
        $this->assertSame(2, $this->rows());
        $this->game->rounds->end($this->round, 'admin');
        $this->assertSame(0, $this->rows(), 'cleared with the round\'s other play data');
    }

    public function testTheMigrationRunsTwiceWithoutHarm(): void
    {
        $again = (new Migrator($this->db(), static::RULESET))->migrate();
        $this->assertTrue($again['success']);
        $sql = (string)preg_replace('/^--.*$/m', '', (string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/orders/0003_side_orders.sql'));
        $this->db()->execute($sql);   // the file's own statement, again: it must not fail on a table that is there
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM schema_migrations WHERE name = 'orders/0003_side_orders'"));
        $columns = array_column($this->db()->fetchAll("SELECT column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'ord_side_orders' ORDER BY ordinal_position"), 'c');
        $this->assertSame(['round_id', 'turn_no', 'side_id', 'slot', 'type', 'place', 'extra', 'revision', 'updated_at'], $columns);
    }

    public function testASideOrderNeedsItsTurnAndHasOneRowForASlot(): void
    {
        $this->put('muster', '1_0');
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute("INSERT INTO ord_side_orders (round_id, turn_no, side_id, slot, type, updated_at) VALUES (:r, 9, :s, 1, 'muster', 0)",
            ['r' => $this->round, 's' => $this->north['side']]), 'a turn that does not exist');
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute("INSERT INTO ord_side_orders (round_id, turn_no, side_id, slot, type, updated_at) VALUES (:r, 1, :s, 1, 'muster', 0)",
            ['r' => $this->round, 's' => $this->north['side']]), 'the same slot twice');
    }

    // ------------------------------------------------------------------ the API

    public function testTheApiGivesAndTakesBackSideOrders(): void
    {
        $actions = $this->game->apiActions();
        $this->assertSame(['type', 'place', 'extra', 'slot'], $actions['set_side_order']['params']);
        $this->assertSame(['slot'], $actions['clear_side_order']['params']);
        $set = fn(array $p): array => ($actions['set_side_order']['run'])($this->north['user'], $p);
        $out = $set(['type' => 'muster', 'place' => '1_0']);
        $this->assertSame(['slot' => 1, 'type' => 'muster', 'place' => '1_0'], array_intersect_key($out['order'], ['slot' => 1, 'type' => 1, 'place' => 1]));
        $this->assertSame(['revision', 'updated_at'], array_values(array_intersect(array_keys($out['order']), ['revision', 'updated_at'])));
        $this->assertSame(2, $set(['type' => 'muster', 'place' => '0_1', 'slot' => '2'])['order']['slot'], 'a slot may come as digits, as a form sends it');
        $this->assertSame(1, $set(['type' => 'muster', 'place' => '2_2', 'slot' => 1])['order']['slot']);
        $this->assertSame('2_2', $this->stored(1)['place']);
        $this->assertSame('too_many_orders', $this->refusal(fn() => $set(['type' => 'muster', 'place' => '3_2'])));
        $this->assertSame('place_needed', $this->refusal(fn() => $set(['type' => 'muster', 'slot' => 1])));
        foreach ([[['type' => 'muster', 'place' => '1_0', 'slot' => 0], 'slot'], [['type' => 'muster', 'place' => '1_0', 'slot' => 'x'], 'slot'],
            [['type' => 'muster', 'place' => '1_0', 'extra' => ['a', 'b']], 'extra'], [['place' => '1_0'], 'type'], [['type' => 'muster', 'place' => 5], 'place']] as [$params, $param]) {
            $e = $this->assertThrows(GameError::class, fn() => $set($params));
            $this->assertSame(['bad_param', ['param' => $param]], [$e instanceof GameError ? $e->key : '', $e instanceof GameError ? $e->params : []], json_encode($params, JSON_THROW_ON_ERROR));
        }
        $listed = ($this->game->apiLists()['orders'])($this->north['user'], []);
        $this->assertSame([1, 2], array_column($listed['side_orders'], 'slot'));
        $this->assertSame(['turn_no', 'orders', 'side_orders'], array_keys($listed));
        $this->assertSame(['cleared' => 1], ($actions['clear_side_order']['run'])($this->north['user'], ['slot' => 1]));
        $this->assertSame(['cleared' => 0], ($actions['clear_side_order']['run'])($this->north['user'], ['slot' => 1]));
        $this->assertSame(['cleared' => 1], ($actions['clear_orders']['run'])($this->north['user'], []), 'clear_orders takes back what is left');
        $this->assertSame(0, $this->rows());
        $this->assertSame('no_side', $this->refusal(fn() => ($actions['set_side_order']['run'])($this->user('nobody'), ['type' => 'muster', 'place' => '1_0'])));
    }
}

/**
 * The test game with a check of its own for the orders a side gives as a whole, and a settle hook that raises a footman at the place of
 * each `muster`. It keeps what its hooks were given.
 */
final class SideRules extends ConfigOrdersRuleset
{
    public ?OrderDraft $draft = null;
    public ?BoardView $view = null;

    /** Whether an order may carry values of its own. */
    public bool $values = false;

    /** Whether `settle()` raises a footman at the place of each muster. */
    public bool $raise = false;

    /** @var list<TurnOutcome> */
    public array $outcomes = [];

    public function checkOrder(OrderDraft $order, BoardView $board): ?string
    {
        if (!$order->isForSide()) {
            return $order->type === 'raise' ? null : parent::checkOrder($order, $board);
        }
        $this->draft = $order;
        $this->view = $board;
        if ($order->to !== null && ($board->terrain[$order->to] ?? '') === 'lake') {
            return 'blocked_terrain';
        }
        return $order->extra === [] || $this->values ? null : 'bad_order';
    }

    public function settle(TurnOutcome $outcome, Board $board, Random $random, array $sides): SettleResult
    {
        $this->outcomes[] = $outcome;
        $create = [];
        foreach ($this->raise ? $outcome->orders : [] as $o) {
            if ($o['type'] === 'muster' && $o['unit'] === null && $o['place'] !== null) {
                $create[] = ['side' => $o['side'], 'type' => 'footman', 'place' => $o['place']];
            }
        }
        return new SettleResult(create: $create);
    }
}
