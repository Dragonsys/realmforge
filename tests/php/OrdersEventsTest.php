<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Orders\Board;
use RealmForge\Orders\Event;
use RealmForge\Orders\Order;
use RealmForge\Orders\ResolveRules;
use RealmForge\Orders\Resolver;
use RealmForge\Orders\TurnEvents;
use RealmForge\Orders\Vision;

/**
 * The events a turn is cut into (docs/ORDERS_PLAN.md#the-turn-report), for each kind: move, bounce, standoff, cut, void, dislodge, retreat
 * and destroy. They are cut from the resolver's outcome alone, so the cases are a few units on a few named places and need no database.
 * Each case lists the events as "kind placeA>placeB units/sides".
 */
final class OrdersEventsTest extends TestCase
{
    /**
     * @param string $edges the places that are next to each other, as "a-b b-c"
     * @param array<int,array{0:int, 1:string}> $units unit id => [side, place]
     * @param list<Order> $orders
     * @return list<string> the events cut, each as "kind a>b u1,2 s1,2" (a place that is not there is left empty)
     */
    private function events(string $edges, array $units, array $orders, ?ResolveRules $rules = null): array
    {
        $adjacent = [];
        foreach (explode(' ', $edges) as $pair) {
            [$x, $y] = explode('-', $pair);
            $adjacent[$x][] = $y;
            $adjacent[$y][] = $x;
        }
        foreach ($adjacent as &$next) {
            sort($next);
        }
        unset($next);
        $on = [];
        foreach ($units as $id => [$side, $place]) {
            $on[$id] = ['side' => $side, 'type' => 'foot', 'power' => 1, 'place' => $place];
        }
        $board = new Board(array_fill_keys(array_keys($adjacent), 'plain'), $adjacent, $on);
        return array_map(static fn(Event $e): string => sprintf('%s %s>%s u%s s%s', $e->kind, $e->placeA ?? '', $e->placeB ?? '',
            implode(',', $e->units), implode(',', $e->actors)), TurnEvents::cut(Resolver::resolve($board, $orders, $rules)));
    }

    public function testAMoveIntoAnEmptyPlaceIsAMove(): void
    {
        $this->assertSame(['move a>b u1 s1'], $this->events('a-b', [1 => [1, 'a']], [Order::move(1, 'b')]));
    }

    public function testAnUneventfulTurnHasNoEvents(): void
    {
        $this->assertSame([], $this->events('a-b', [1 => [1, 'a'], 2 => [2, 'b']], [Order::hold(1)]));
    }

    public function testAMoveThatIsStoppedBouncesAgainstTheUnitThatStayed(): void
    {
        $this->assertSame(['bounce a>b u1,2 s1,2'], $this->events('a-b', [1 => [1, 'a'], 2 => [2, 'b']], [Order::move(1, 'b')]));
    }

    public function testAMoveIntoAUnitOfItsOwnSideBouncesAgainstIt(): void
    {
        $this->assertSame(['bounce a>b u1,2 s1'], $this->events('a-b', [1 => [1, 'a'], 2 => [1, 'b']], [Order::move(1, 'b')]));
    }

    public function testMovesThatMeetOnAnEmptyPlaceAreOneStandoff(): void
    {
        $events = $this->events('a-b b-c b-d', [1 => [1, 'a'], 2 => [2, 'c'], 3 => [3, 'd']],
            [Order::move(1, 'b'), Order::move(2, 'b'), Order::move(3, 'b')]);
        $this->assertSame(['standoff b> u1,2,3 s1,2,3'], $events, 'one event for the place, no bounce for each mover');
    }

    public function testTwoUnitsThatMeetHeadOnBounceAgainstEachOther(): void
    {
        $this->assertSame(['bounce a>b u1,2 s1,2', 'bounce b>a u2,1 s1,2'],
            $this->events('a-b', [1 => [1, 'a'], 2 => [2, 'b']], [Order::move(1, 'b'), Order::move(2, 'a')]));
    }

    public function testAMoveThatLosesToAStrongerMoveBouncesAgainstTheWinner(): void
    {
        // 1 and 3 both aim at b; 3 has the support of 4, so 3 enters and 1 bounces against it
        $events = $this->events('a-b b-c c-d b-d', [1 => [1, 'a'], 3 => [2, 'c'], 4 => [2, 'd']],
            [Order::move(1, 'b'), Order::move(3, 'b'), Order::supportMove(4, 'c', 'b')]);
        $this->assertSame(['move c>b u3 s2', 'bounce a>b u1,3 s1,2'], $events);
    }

    public function testASupportedMoveDislodgesAndATheUnitIsDestroyedWhenThereIsNoRetreat(): void
    {
        $events = $this->events('a-b b-c', [1 => [1, 'a'], 2 => [1, 'c'], 3 => [2, 'b']],
            [Order::move(1, 'b'), Order::supportMove(2, 'a', 'b')]);
        $this->assertSame(['move a>b u1 s1', 'dislodge b>a u3,1 s1,2', 'destroy b> u3,1 s1,2'], $events);
    }

    public function testADislodgedUnitThatFallsBackGivesARetreat(): void
    {
        $events = $this->events('a-b b-c b-d', [1 => [1, 'a'], 2 => [1, 'c'], 3 => [2, 'b']],
            [Order::move(1, 'b'), Order::supportMove(2, 'a', 'b'), Order::hold(3, ['d'])], new ResolveRules(dislodged: 'retreat', retreatChoices: 2));
        $this->assertSame(['move a>b u1 s1', 'dislodge b>a u3,1 s1,2', 'retreat b>d u3 s2'], $events);
    }

    public function testACutSupportIsAnEventAndTheMoveItBackedBounces(): void
    {
        // 2 supports 1's move into b; 4 attacks 2 from e, which cuts the support, so 1 bounces against 3, and 4 bounces against 2
        $events = $this->events('a-b b-c c-e', [1 => [1, 'a'], 2 => [1, 'c'], 3 => [2, 'b'], 4 => [3, 'e']],
            [Order::move(1, 'b'), Order::supportMove(2, 'a', 'b'), Order::move(4, 'c')]);
        $this->assertSame(['bounce a>b u1,3 s1,2', 'bounce e>c u4,2 s1,3', 'cut c>e u2,4 s1,3'], $events);
    }

    public function testASupportOfNothingIsVoid(): void
    {
        $this->assertSame(['void c> u2 s1'], $this->events('a-b b-c', [1 => [1, 'a'], 2 => [1, 'c']], [Order::supportHold(2, 'b')]));
    }

    public function testEventsAreCutInTheSameOrderWhateverTheOrderOfTheOrders(): void
    {
        $units = [1 => [1, 'a'], 2 => [1, 'c'], 3 => [2, 'b'], 4 => [3, 'e']];
        $orders = [Order::move(1, 'b'), Order::supportMove(2, 'a', 'b'), Order::move(4, 'c')];
        $this->assertSame($this->events('a-b b-c c-e', $units, $orders), $this->events('a-b b-c c-e', $units, array_reverse($orders)));
    }

    public function testWhatASideSeesIsTheJoinOfTheStartAndTheEndOfTheTurn(): void
    {
        $vision = new Vision([1 => ['a' => true], 2 => null], [1 => ['b' => true]]);
        $this->assertTrue($vision->saw(1, 'a'), 'seen at the start');
        $this->assertTrue($vision->saw(1, 'b'), 'seen at the end');
        $this->assertFalse($vision->saw(1, 'c'));
        $this->assertTrue($vision->sawAtEnd(1, 'b'));
        $this->assertFalse($vision->sawAtEnd(1, 'a'), 'the end alone, for the board');
        $this->assertTrue($vision->saw(2, 'z'), 'a side that nothing is hidden from sees every place at the start');
        $this->assertFalse($vision->sawAtEnd(2, 'z'), 'a side with no entry for the end sees nothing there');
        $this->assertFalse($vision->saw(3, 'a'), 'a side without an entry sees nothing');
    }
}
