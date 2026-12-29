<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Orders\BoardView;
use RealmForge\Orders\OrderDraft;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * The orders a ruleset declares for its units in `orders.extra`, and where each may name its place (docs/ORDERS_PLAN.md#orders-given-to-a-unit-that-the-ruleset-adds):
 * `none`, `adjacent` or `any`, and a type that does not say, which is left to the ruleset's own check.
 *
 * The test ruleset declares `rally` (adjacent), `recall` (any) and `disband` (none). The board is the one of OrdersGameCase: north has
 * footmen on 0_0 and 3_0, a tower on 2_0 and a ship on 1_1, south a footman on 3_1 and a tower on 1_2.
 */
final class OrdersUnitExtrasTest extends OrdersGameCase
{
    /** Whether the game runs on UnitExtrasRules, which has types of its own and keeps the orders it is asked about. */
    private bool $custom = false;

    private ?UnitExtrasRules $rules = null;

    /** @var array{user:int, side:int, units:list<int>} */
    private array $north;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->custom ? $this->rules = new UnitExtrasRules($config) : parent::ruleset($config);
    }

    public function setUp(): void
    {
        $this->custom = false;
        parent::setUp();
        $this->north = $this->join('north');
        $this->join('south');
    }

    private function footA(): int
    {
        return $this->north['units'][0];   // 0_0
    }

    private function tower(): int
    {
        return $this->north['units'][2];   // 2_0, hills: none of its neighbours is hills, so it reaches none
    }

    private function ship(): int
    {
        return $this->north['units'][3];   // 1_1, the lake
    }

    /** @return list<array<string,mixed>> */
    private function put(OrderDraft $draft): array
    {
        return $this->game->book->set($this->round, $this->north['side'], [$draft]);
    }

    private function refuses(string $key, OrderDraft $draft): void
    {
        $before = (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_orders WHERE round_id = :r', ['r' => $this->round]);
        $this->assertSame($key, $this->refusal(fn() => $this->put($draft)), $draft->type . ' with ' . json_encode([$draft->to, $draft->at]));
        $this->assertSame($before, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM ord_orders WHERE round_id = :r', ['r' => $this->round]), "$key saves nothing");
    }

    /** @return array<string,mixed> the stored order, without the time it was written */
    private function stored(OrderDraft $draft): array
    {
        return array_diff_key($this->put($draft)[0], ['updated_at' => 1]);
    }

    // ------------------------------------------------------------------ adjacent

    public function testAnAdjacentOrderNamesAPlaceNextToTheUnitThatItsTypeMayEnter(): void
    {
        $this->assertSame(['unit' => $this->footA(), 'type' => 'rally', 'to' => '1_0', 'revision' => 1], $this->stored(new OrderDraft($this->footA(), 'rally', to: '1_0')));
        $this->assertSame('0_1', $this->stored(new OrderDraft($this->footA(), 'rally', at: '0_1'))['to'], 'a place written as `at` is the same place');
        $this->refuses('not_adjacent', new OrderDraft($this->footA(), 'rally', to: '2_1'));
        $this->refuses('bad_place', new OrderDraft($this->footA(), 'rally', to: '9_9'));
        $this->refuses('bad_place', new OrderDraft($this->footA(), 'rally', to: '0_0'));   // the unit's own place
        $this->refuses('blocked_terrain', new OrderDraft($this->ship(), 'rally', to: '1_0'));   // a ship does not enter plain
        $this->refuses('place_needed', new OrderDraft($this->footA(), 'rally'));
        $this->refuses('bad_order', new OrderDraft($this->footA(), 'rally', to: '1_0', at: '0_1'));
        $this->assertSame('rally', $this->game->book->ofSide($this->round, 1, $this->north['side'])[0]['type'], 'the refusals left the earlier order alone');
    }

    // ------------------------------------------------------------------ any

    public function testAnOrderThatMayNameAnyPlaceTakesOneAnywhereOnTheMap(): void
    {
        $this->assertSame('3_2', $this->stored(new OrderDraft($this->footA(), 'recall', to: '3_2'))['to'], 'far from the unit');
        $this->assertSame('0_0', $this->stored(new OrderDraft($this->footA(), 'recall', to: '0_0'))['to'], 'where it stands, as a side order may');
        $this->assertSame('1_1', $this->stored(new OrderDraft($this->footA(), 'recall', to: '1_1'))['to'], 'terrain it may not enter');
        $this->assertSame('3_2', $this->stored(new OrderDraft($this->tower(), 'recall', at: '3_2'))['to'], 'a unit that reaches no place, and a place written as `at`');
        $this->refuses('bad_place', new OrderDraft($this->footA(), 'recall', to: '9_9'));
        $this->refuses('place_needed', new OrderDraft($this->footA(), 'recall'));
        $this->refuses('bad_order', new OrderDraft($this->footA(), 'recall', to: '1_0', at: '0_1'));
    }

    // ------------------------------------------------------------------ none

    public function testAnOrderThatTakesNoPlaceIsRefusedOneAndKeepsNone(): void
    {
        $this->assertSame(['unit' => $this->footA(), 'type' => 'disband', 'revision' => 1], $this->stored(new OrderDraft($this->footA(), 'disband')));
        $this->refuses('bad_place', new OrderDraft($this->footA(), 'disband', to: '1_0'));
        $this->refuses('bad_place', new OrderDraft($this->footA(), 'disband', at: '1_0'));
        $this->refuses('bad_place', new OrderDraft($this->footA(), 'disband', to: '9_9'));
        $this->assertSame(['disband', null], [$this->game->book->ofSide($this->round, 1, $this->north['side'])[0]['type'],
            $this->game->book->ofSide($this->round, 1, $this->north['side'])[0]['to'] ?? null]);
        $this->assertSame(1, (int)$this->game->book->ofSide($this->round, 1, $this->north['side'])[0]['revision'], 'and the order is as it was');
    }

    // ------------------------------------------------------------------ what the engine leaves out

    public function testTheConfigRulesetTakesNoValuesOfAnOrderItCannotUnderstand(): void
    {
        $this->refuses('bad_order', new OrderDraft($this->footA(), 'rally', to: '1_0', extra: ['n' => 2]));
        $this->refuses('bad_order', new OrderDraft($this->footA(), 'unknown_order'));
    }

    public function testAnOrderGivenToAUnitWithNoPlaceSettingIsLeftToTheRulesetsCheck(): void
    {
        $this->custom = true;
        $this->start();
        $this->north = $this->join('north');
        $this->assertSame(['dig' => ['place' => null]] + ['fortify' => ['place' => 'none']], array_slice($this->game->ruleset->unitOrders(), 3), 'the types the test ruleset has come first');

        // no setting: the engine checks no place, so a far one, one the unit stands on and none at all are the ruleset's to judge
        $this->assertSame('3_2', $this->put(new OrderDraft($this->footA(), 'dig', to: '3_2', from: '0_1'))[0]['to']);
        $this->assertSame('dig', $this->put(new OrderDraft($this->footA(), 'dig'))[0]['type']);
        $this->refuses('bad_place', new OrderDraft($this->footA(), 'dig', to: '9_9'));
        // a setting is the engine's to enforce, before the ruleset is asked
        $rules = $this->rules ?? throw new \LogicException('The game runs on UnitExtrasRules');
        $asked = count($rules->asked);
        $this->refuses('bad_place', new OrderDraft($this->footA(), 'fortify', to: '1_0'));
        $this->assertSame($asked, count($rules->asked), 'a place that is refused is not put to the ruleset');
        $this->assertSame('fortify', $this->put(new OrderDraft($this->footA(), 'fortify'))[0]['type']);
        $this->assertSame('fortify', $rules->asked[count($rules->asked) - 1]->type, 'one that passes is');
    }

    public function testAnOrderOfTheKindIsHeldInPlaceWhenTheTurnIsSettled(): void
    {
        $this->put(new OrderDraft($this->footA(), 'recall', to: '3_2'));
        $this->put(new OrderDraft($this->north['units'][1], 'rally', to: '2_0'));
        $this->settle();
        $places = $this->db()->fetchAll("SELECT u.unit_id, o.place_key FROM ord_units u JOIN map_occupants o ON o.round_id = u.round_id AND o.kind = 'unit'
            AND o.ref_id = u.unit_id WHERE u.side_id = :s ORDER BY u.unit_id", ['s' => $this->north['side']]);
        $this->assertSame(['0_0', '3_0'], [$places[0]['place_key'], $places[1]['place_key']], 'the engine holds a unit that carries an order of the ruleset\'s own');
    }
}

/**
 * The test game with two more orders for a unit: `dig`, which says nothing of its place, and `fortify`, which takes none. Its check
 * keeps what it was asked and refuses a `dig` at 9_9.
 */
final class UnitExtrasRules extends ConfigOrdersRuleset
{
    /** @var list<OrderDraft> */
    public array $asked = [];

    /** @param array<string,mixed> $config */
    public function __construct(array $config)
    {
        $config['orders']['extra'][] = 'dig';
        $config['orders']['extra'][] = ['type' => 'fortify', 'place' => 'none'];
        parent::__construct($config);
    }

    public function checkOrder(OrderDraft $order, BoardView $board): ?string
    {
        $this->asked[] = $order;
        return $order->type === 'dig' && $order->to === '9_9' ? 'bad_place' : null;
    }
}