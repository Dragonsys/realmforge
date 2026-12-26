<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Orders\Board;
use RealmForge\Orders\Order;
use RealmForge\Orders\Outcome;
use RealmForge\Orders\ResolveRules;
use RealmForge\Orders\Resolver;

require_once __DIR__ . '/ResolverCase.php';

/**
 * The resolver of the Orders family, case by case (docs/ORDERS_PLAN.md#the-cases-the-tests-must-cover). It needs no database: every case
 * is a handful of units on named places, played on a 4-neighbour grid, an 8-neighbour grid, a hex map and a graph, with the orders
 * as given, reversed and shuffled and with the units renumbered the other way round, and the answer must be the same every time
 * (ResolverCase). Units are written as `id => [side, place, power, type]`; each test names the case of the plan's list it covers.
 */
final class ResolverTest extends ResolverCase
{
    private static function retreat(int $choices = 3): ResolveRules
    {
        return new ResolveRules(dislodged: 'retreat', retreatChoices: $choices);
    }

    private function reason(Outcome $o, int $unit): ?string
    {
        return $o->units[$unit]->reason;
    }

    // ------------------------------------------------------------------ case 1: moves into the empty, and moves that cannot be made

    public function testALoneMoveIntoAnEmptyPlaceSucceeds(): void
    {
        $this->play('a-b', [1 => [1, 'a']], fn($k) => [Order::move(1, $k('b'))], [1 => 'b'],
            check: function (Outcome $o): void {
                $this->assertSame(['moved', null], [$o->units[1]->outcome, $o->units[1]->reason]);
                $this->assertSame(['type' => 'move', 'to' => $o->units[1]->end], $o->units[1]->applied);
            });
    }

    public function testAMoveToAPlaceThatIsNotNextToTheUnitBecomesAHold(): void
    {
        $this->play('a-b c', [1 => [1, 'a']], fn($k) => [Order::move(1, $k('c'))], [1 => 'a'], apart: [['a', 'c']],
            check: function (Outcome $o): void {
                $this->assertSame(['held', 'not_adjacent', ['type' => 'hold']], [$o->units[1]->outcome, $this->reason($o, 1), $o->units[1]->applied]);
            });
    }

    public function testAMoveIntoForbiddenTerrainBecomesAHold(): void
    {
        $walker = ['moves' => true, 'terrain' => ['plain']];
        $this->play('a-b', [1 => [1, 'a', 1, 'walker']], fn($k) => [Order::move(1, $k('b'))], [1 => 'a'],
            terrain: ['b' => 'lake'], types: ['walker' => $walker],
            check: fn(Outcome $o) => $this->assertSame('blocked_terrain', $this->reason($o, 1)));
    }

    public function testAMoveToAPlaceThatIsNotOnTheMapOrNamesNoPlaceBecomesAHold(): void
    {
        $this->play('a-b', [1 => [1, 'a']], fn($k) => [Order::move(1, 'nowhere')], [1 => 'a'],
            check: fn(Outcome $o) => $this->assertSame('bad_place', $this->reason($o, 1)));
        $this->play('a-b', [1 => [1, 'a']], fn($k) => [Order::move(1, $k('a'))], [1 => 'a'],
            check: fn(Outcome $o) => $this->assertSame('bad_place', $this->reason($o, 1)));
        $this->play('a-b', [1 => [1, 'a']], fn($k) => [new Order(1, 'move')], [1 => 'a'],
            check: fn(Outcome $o) => $this->assertSame('bad_order', $this->reason($o, 1)));
    }

    // ------------------------------------------------------------------ cases 2 and 3: two units at an empty place

    public function testTwoEqualUnitsAimingAtAnEmptyPlaceBounceAndLeaveItEmpty(): void
    {
        $this->play('a-b b-c b-d d-e d-f', [1 => [1, 'a'], 2 => [2, 'c'], 3 => [3, 'd'], 4 => [4, 'e'], 5 => [4, 'f']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('b')), Order::hold(3, [$k('b')]), Order::move(4, $k('d')),
                Order::supportMove(5, $k('e'), $k('d'))],
            [1 => 'a', 2 => 'c', 3 => null, 4 => 'd', 5 => 'f'], self::retreat(),
            check: function (Outcome $o, \Closure $k): void {
                $this->assertSame([$k('b')], $o->standoffs);
                $this->assertSame(['bounced', 'bounced', 'destroyed'], [$o->units[1]->outcome, $o->units[2]->outcome, $o->units[3]->outcome],
                    'the unit pushed out may not fall back into the standoff, so it is destroyed');
                $this->assertTrue($o->units[1]->detail['standoff'] ?? false);
            });
    }

    public function testTheSupportedOneOfTwoUnitsAimingAtAnEmptyPlaceEnters(): void
    {
        $this->play('a-b b-c b-d', [1 => [1, 'a'], 2 => [2, 'c'], 3 => [1, 'd']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('b')), Order::supportMove(3, $k('a'), $k('b'))],
            [1 => 'b', 2 => 'c', 3 => 'd'],
            check: function (Outcome $o): void {
                $this->assertSame([], $o->standoffs);
                $this->assertSame([2, 2], [$o->units[1]->detail['full'], $o->units[1]->detail['push']]);
            });
    }

    // ------------------------------------------------------------------ case 4: a move into a holding unit

    public function testAMoveIntoAHoldingUnitOfEqualStrengthBounces(): void
    {
        $this->play('a-b', [1 => [1, 'a'], 2 => [2, 'b']], fn($k) => [Order::move(1, $k('b'))], [1 => 'a', 2 => 'b']);
    }

    public function testASupportedMoveDislodgesAHolder(): void
    {
        $this->play('a-b b-c', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b'))], [1 => 'b', 2 => null, 3 => 'c'],
            check: function (Outcome $o): void {
                $this->assertSame([1, 'held'], [$o->units[2]->detail['dislodged_by'], $o->units[2]->detail['before']]);
                $this->assertSame([2], $o->toTurnOutcome(1, 1)->dislodged);
                $this->assertSame([2], $o->toTurnOutcome(1, 1)->destroyed);
            });
    }

    public function testASupportedHoldAgainstASupportedMoveOfTheSameStrengthBounces(): void
    {
        $this->play('a-b b-c b-d', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c'], 4 => [2, 'd']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b')), Order::supportHold(4, $k('b'))],
            [1 => 'a', 2 => 'b', 3 => 'c', 4 => 'd']);
    }

    // ------------------------------------------------------------------ case 5: a unit of the same side, and supports from the occupant's side

    public function testAMoveIntoAUnitOfTheSameSideBouncesHoweverManySupportsItHasAndStillBlocksAThirdUnit(): void
    {
        $this->play('a-b b-c b-d b-e', [1 => [1, 'a'], 2 => [1, 'b'], 3 => [1, 'c'], 4 => [1, 'd'], 5 => [3, 'e', 2]],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b')), Order::supportMove(4, $k('a'), $k('b')), Order::move(5, $k('b'))],
            [1 => 'a', 2 => 'b', 3 => 'c', 4 => 'd', 5 => 'e'],
            check: function (Outcome $o): void {
                $this->assertSame([3, 0], [$o->units[1]->detail['full'], $o->units[1]->detail['push']], 'it pushes with nothing against its own side');
                $this->assertSame('bounced', $o->units[5]->outcome, 'the third unit would dislodge the holder alone, but the first one blocks it');
            });
    }

    public function testSupportsFromTheOccupantsSideDoNotHelpDislodgeIt(): void
    {
        $this->play('a-b b-c', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [2, 'c']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b'))], [1 => 'a', 2 => 'b', 3 => 'c'],
            check: function (Outcome $o): void {
                $this->assertSame([2, 1], [$o->units[1]->detail['full'], $o->units[1]->detail['push']]);
                $this->assertSame('supported', $o->units[3]->outcome, 'the support is effective, it just does not push');
            });
        $this->play('a-b b-c b-d', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [2, 'c'], 4 => [3, 'd']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b')), Order::supportMove(4, $k('a'), $k('b'))],
            [1 => 'b', 2 => null, 3 => 'c', 4 => 'd'], check: fn(Outcome $o) => $this->assertSame(2, $o->units[1]->detail['push']));
    }

    // ------------------------------------------------------------------ case 6: cutting supports

    public function testASupportIsCutByAMoveOfAnotherSideEvenIfItBounces(): void
    {
        $this->play('x-s s-h h-y h-z', [1 => [1, 's'], 2 => [1, 'h'], 3 => [2, 'x'], 4 => [2, 'y'], 5 => [2, 'z']],
            fn($k) => [Order::supportHold(1, $k('h')), Order::move(3, $k('s')), Order::move(4, $k('h')), Order::supportMove(5, $k('y'), $k('h'))],
            [1 => 's', 2 => null, 3 => 'x', 4 => 'h', 5 => 'z'],
            check: function (Outcome $o): void {
                $this->assertSame(['cut', 3], [$o->units[1]->outcome, $o->units[1]->detail['cut_by']]);
                $this->assertSame('bounced', $o->units[3]->outcome);
            });
    }

    public function testASupportIsNotCutByAMoveOfItsOwnSide(): void
    {
        $this->play('x-s s-h h-y h-z', [1 => [1, 's'], 2 => [1, 'h'], 3 => [1, 'x'], 4 => [2, 'y'], 5 => [2, 'z']],
            fn($k) => [Order::supportHold(1, $k('h')), Order::move(3, $k('s')), Order::move(4, $k('h')), Order::supportMove(5, $k('y'), $k('h'))],
            [1 => 's', 2 => 'h', 3 => 'x', 4 => 'y', 5 => 'z'],
            check: fn(Outcome $o) => $this->assertSame('supported', $o->units[1]->outcome));
    }

    public function testASupportForAMoveIsNotCutByAMoveFromThePlaceBeingEntered(): void
    {
        $this->play('a-b b-s', [1 => [1, 'a'], 2 => [1, 's'], 3 => [2, 'b']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(2, $k('a'), $k('b')), Order::move(3, $k('s'))],
            [1 => 'b', 2 => 's', 3 => null],
            check: function (Outcome $o): void {
                $this->assertSame('supported', $o->units[2]->outcome);
                $this->assertSame('bounced', $o->units[3]->detail['before'], 'the strike at the supporter failed, and did not cut');
            });
    }

    // ------------------------------------------------------------------ case 7: void supports

    public function testASupportOfAHoldIsVoidWhenTheUnitThereMoves(): void
    {
        $this->play('s-h h-m', [1 => [1, 's'], 2 => [2, 'h']], fn($k) => [Order::supportHold(1, $k('h')), Order::move(2, $k('m'))],
            [1 => 's', 2 => 'm'], check: fn(Outcome $o) => $this->assertSame(['void', 'void'], [$o->units[1]->outcome, $o->units[1]->detail['support']]));
    }

    public function testASupportOfAMoveIsVoidWhenTheUnitThereHoldsOrMovesElsewhere(): void
    {
        $this->play('a-b a-c s-b', [1 => [1, 'a'], 2 => [1, 's']], fn($k) => [Order::supportMove(2, $k('a'), $k('b'))],
            [1 => 'a', 2 => 's'], check: fn(Outcome $o) => $this->assertSame('void', $o->units[2]->outcome));
        $this->play('a-b a-c s-b', [1 => [1, 'a'], 2 => [1, 's']], fn($k) => [Order::move(1, $k('c')), Order::supportMove(2, $k('a'), $k('b'))],
            [1 => 'c', 2 => 's'], check: fn(Outcome $o) => $this->assertSame('void', $o->units[2]->outcome));
    }

    public function testAVoidSupportAddsNothingToTheMoveNearIt(): void
    {
        // the supporter names a move from a that is not given, so the unit that really moves in has only its own strength
        $this->play('a-b c-b s-b', [1 => [1, 'a'], 2 => [2, 'c'], 3 => [1, 's']],
            fn($k) => [Order::move(2, $k('b')), Order::supportMove(3, $k('a'), $k('b'))], [1 => 'a', 2 => 'b', 3 => 's']);
    }

    // ------------------------------------------------------------------ cases 8 and 9: orders that cannot be carried out

    public function testASupportNamingAPlaceTheSupporterDoesNotNeighbourBecomesAHold(): void
    {
        $this->play('s-h f', [1 => [1, 's']], fn($k) => [Order::supportHold(1, $k('f'))], [1 => 's'], apart: [['s', 'f']],
            check: fn(Outcome $o) => $this->assertSame(['held', 'not_adjacent'], [$o->units[1]->outcome, $this->reason($o, 1)]));
        $this->play('s-h q', [1 => [1, 's']], fn($k) => [Order::supportMove(1, $k('q'), $k('h'))], [1 => 's'], apart: [['q', 'h']],
            check: fn(Outcome $o) => $this->assertSame('not_adjacent', $this->reason($o, 1)));
        $this->play('s-h', [1 => [1, 's']], fn($k) => [Order::supportHold(1, $k('s'))], [1 => 's'],
            check: fn(Outcome $o) => $this->assertSame('bad_place', $this->reason($o, 1)));
    }

    public function testANormalisedMoveGivesItsSupportersNothingToMatchAndCutsNothing(): void
    {
        $walker = ['moves' => true, 'terrain' => ['plain']];
        // the walker may not enter the lake where the supporter stands, so its strike at it is a hold and cuts nothing
        $this->play('a-t t-h h-y h-z', [1 => [2, 'a', 1, 'walker'], 2 => [1, 't'], 3 => [1, 'h'], 4 => [2, 'y'], 5 => [2, 'z']],
            fn($k) => [Order::move(1, $k('t')), Order::supportHold(2, $k('h')), Order::move(4, $k('h')), Order::supportMove(5, $k('y'), $k('h'))],
            [1 => 'a', 2 => 't', 3 => 'h', 4 => 'y', 5 => 'z'], terrain: ['t' => 'lake'], types: ['walker' => $walker],
            check: function (Outcome $o): void {
                $this->assertSame('blocked_terrain', $this->reason($o, 1));
                $this->assertSame('supported', $o->units[2]->outcome);
            });
        // and a support for that move has nothing to match
        $this->play('a-c s-c', [1 => [1, 'a', 1, 'walker'], 2 => [2, 's']],
            fn($k) => [Order::move(1, $k('c')), Order::supportMove(2, $k('a'), $k('c'))], [1 => 'a', 2 => 's'], terrain: ['c' => 'lake'],
            types: ['walker' => $walker], check: fn(Outcome $o) => $this->assertSame('void', $o->units[2]->outcome));
    }

    // ------------------------------------------------------------------ cases 10 and 11: head to head

    public function testTwoUnitsMovingIntoEachOthersPlacesDoNotSwap(): void
    {
        $this->play('a-b', [1 => [1, 'a'], 2 => [2, 'b']], fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('a'))], [1 => 'a', 2 => 'b']);
    }

    public function testTheStrongerOfTwoUnitsMovingIntoEachOthersPlacesWins(): void
    {
        $this->play('a-b b-c a-e', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('a')), Order::supportMove(3, $k('a'), $k('b'))], [1 => 'b', 2 => null, 3 => 'c']);
    }

    public function testTheLoserOfAHeadToHeadHoldsNobodyOutOfThePlaceItWasHeadingFor(): void
    {
        $this->play('a-b b-c a-e', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c'], 4 => [3, 'e']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('a')), Order::supportMove(3, $k('a'), $k('b')), Order::move(4, $k('a'))],
            [1 => 'b', 2 => null, 3 => 'c', 4 => 'a']);
        // with no difference in strength the two bounce, and both still block the place
        $this->play('a-b b-c a-e', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [3, 'e']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('a')), Order::move(3, $k('a'))], [1 => 'a', 2 => 'b', 3 => 'e']);
    }

    public function testAHeadToHeadWinnerMeetingAThirdUnitAsStrongBouncesWithEveryone(): void
    {
        $this->play('a-b b-c b-d b-f', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c'], 4 => [3, 'd'], 5 => [3, 'f']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('a')), Order::supportMove(3, $k('a'), $k('b')), Order::move(4, $k('b')),
                Order::supportMove(5, $k('d'), $k('b'))],
            [1 => 'a', 2 => 'b', 3 => 'c', 4 => 'd', 5 => 'f'],
            check: fn(Outcome $o) => $this->assertSame([], $o->toTurnOutcome(1, 1)->dislodged));
    }

    public function testAStrongerThirdUnitTakesThePlaceAndDislodgesTheHeadToHeadLoser(): void
    {
        $this->play('a-b b-c b-d b-f b-g', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c'], 4 => [3, 'd'], 5 => [3, 'f'], 6 => [3, 'g']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('a')), Order::supportMove(3, $k('a'), $k('b')), Order::move(4, $k('b')),
                Order::supportMove(5, $k('d'), $k('b')), Order::supportMove(6, $k('d'), $k('b'))],
            [1 => 'a', 2 => null, 3 => 'c', 4 => 'b', 5 => 'f', 6 => 'g']);
    }

    // ------------------------------------------------------------------ case 12: chains

    public function testAChainOfMovesAllSucceeds(): void
    {
        $this->play('a-b b-c c-d', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('c')), Order::move(3, $k('d'))], [1 => 'b', 2 => 'c', 3 => 'd']);
    }

    public function testAChainWhoseHeadIsBlockedFailsBehindIt(): void
    {
        $this->play('a-b b-c c-d d-e', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c'], 4 => [3, 'e']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('c')), Order::move(3, $k('d')), Order::move(4, $k('d'))],
            [1 => 'a', 2 => 'b', 3 => 'c', 4 => 'e'], check: fn(Outcome $o) => $this->assertTrue($o->units[3]->detail['standoff'] ?? false));
    }

    // ------------------------------------------------------------------ cases 13 and 14: rotations

    public function testARotationOfThreeSucceedsTogether(): void
    {
        $this->play('a-b b-c c-a', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [3, 'c']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('c')), Order::move(3, $k('a'))], [1 => 'b', 2 => 'c', 3 => 'a']);
    }

    public function testARotationBlockedByAStrongerOutsiderFailsAndTheRestBounceAgainstUnitsThatStay(): void
    {
        $this->play('a-b b-c c-a b-x b-y', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [3, 'c'], 4 => [4, 'x'], 5 => [4, 'y']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('c')), Order::move(3, $k('a')), Order::move(4, $k('b')),
                Order::supportMove(5, $k('x'), $k('b'))],
            [1 => 'a', 2 => null, 3 => 'c', 4 => 'b', 5 => 'y'],
            check: fn(Outcome $o) => $this->assertSame(['bounced', 'bounced', 'bounced'],
                [$o->units[1]->outcome, $o->units[2]->detail['before'], $o->units[3]->outcome]));
    }

    public function testASupportedMoveOfTheRotationDislodgesTheUnitAheadOfItWhileTheRestOfItTurns(): void
    {
        $this->play('a-b b-c c-a b-x b-y a-w', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [3, 'c'], 4 => [4, 'x'], 5 => [4, 'y'], 6 => [3, 'w']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('c')), Order::move(3, $k('a')), Order::move(4, $k('b')),
                Order::supportMove(5, $k('x'), $k('b')), Order::supportMove(6, $k('c'), $k('a'))],
            [1 => null, 2 => 'c', 3 => 'a', 4 => 'b', 5 => 'y', 6 => 'w']);
    }

    public function testARotationOfFourIsDecidedLikeAnyOther(): void
    {
        $this->play('a-b b-c c-d d-a', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [3, 'c'], 4 => [4, 'd']],
            fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('c')), Order::move(3, $k('d')), Order::move(4, $k('a'))],
            [1 => 'b', 2 => 'c', 3 => 'd', 4 => 'a']);
    }

    public function testTwoSeparateRotationsAreDecidedEachOnItsOwn(): void
    {
        $units = [1 => [1, 'a'], 2 => [2, 'b'], 3 => [3, 'c'], 4 => [4, 'd'], 5 => [5, 'e'], 6 => [6, 'f'], 7 => [7, 'g']];
        $orders = fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('c')), Order::move(3, $k('a')), Order::move(4, $k('e')),
            Order::move(5, $k('f')), Order::move(6, $k('g')), Order::move(7, $k('d'))];
        $this->play('a-b b-c c-a d-e e-f f-g g-d', $units, $orders, [1 => 'b', 2 => 'c', 3 => 'a', 4 => 'e', 5 => 'f', 6 => 'g', 7 => 'd']);
        // a triangle turns while a square next to it is held up by a unit that ties with one of its moves
        $this->play('a-b b-c c-a d-e e-f f-g g-d e-y', $units + [8 => [8, 'y']], fn($k) => [...$orders($k), Order::move(8, $k('e'))],
            [1 => 'b', 2 => 'c', 3 => 'a', 4 => 'd', 5 => 'e', 6 => 'f', 7 => 'g', 8 => 'y']);
    }

    // ------------------------------------------------------------------ cases 15 and 16: supports of units that move, supports of units pushed out

    public function testASupportOfAHoldIsVoidWhenTheUnitThereMovedEvenIfItsMoveFailed(): void
    {
        $this->play('s-h h-m x-h z-h', [1 => [1, 's'], 2 => [1, 'h'], 3 => [2, 'm'], 4 => [2, 'x'], 5 => [2, 'z']],
            fn($k) => [Order::supportHold(1, $k('h')), Order::move(2, $k('m')), Order::move(4, $k('h')), Order::supportMove(5, $k('x'), $k('h'))],
            [1 => 's', 2 => null, 3 => 'm', 4 => 'h', 5 => 'z'],
            check: fn(Outcome $o) => $this->assertSame(['void', 'bounced'], [$o->units[1]->outcome, $o->units[2]->detail['before']]));
    }

    public function testAUnitThatMovesAwayLeavesNothingForAHoldSupportToMatch(): void
    {
        $this->play('s-h h-m x-h z-h', [1 => [1, 's'], 2 => [1, 'h'], 4 => [2, 'x'], 5 => [2, 'z']],
            fn($k) => [Order::supportHold(1, $k('h')), Order::move(2, $k('m')), Order::move(4, $k('h')), Order::supportMove(5, $k('x'), $k('h'))],
            [1 => 's', 2 => 'm', 4 => 'h', 5 => 'z'], check: fn(Outcome $o) => $this->assertSame('void', $o->units[1]->outcome));
    }

    public function testAUnitPushedOutStillGivesTheSupportItWasNotCutFrom(): void
    {
        $this->play('a-b b-s s-z b-r', [1 => [1, 'a'], 2 => [1, 's'], 3 => [2, 'b'], 4 => [2, 'z'], 5 => [3, 'r']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(2, $k('a'), $k('b')), Order::move(3, $k('s')),
                Order::supportMove(4, $k('b'), $k('s')), Order::move(5, $k('b'))],
            [1 => 'b', 2 => null, 3 => 's', 4 => 'z', 5 => 'r'],
            check: function (Outcome $o): void {
                $this->assertSame(['effective', 3, 'supported'], [$o->units[2]->detail['support'], $o->units[2]->detail['dislodged_by'], $o->units[2]->detail['before']],
                    'being pushed out is not being cut');
                $this->assertSame([2, 2], [$o->units[1]->detail['full'], $o->units[1]->detail['push']], 'so the unit it backed had the full strength');
            });
    }

    // ------------------------------------------------------------------ case 17: dislodged units, destroy and retreat

    public function testWithDestroyADislodgedUnitIsGoneAndItsPlaceIsTheAttackers(): void
    {
        $this->play('a-d s-d d-r', [1 => [2, 'd'], 2 => [1, 'a'], 3 => [1, 's']],
            fn($k) => [Order::hold(1, [$k('r')]), Order::move(2, $k('d')), Order::supportMove(3, $k('a'), $k('d'))], [1 => null, 2 => 'd', 3 => 's'],
            check: function (Outcome $o, \Closure $k): void {
                $this->assertSame(['destroyed', 'held'], [$o->units[1]->outcome, $o->units[1]->detail['before']], 'its list is not read');
                $this->assertSame([2 => [$k('a'), $k('d')]], $o->toTurnOutcome(1, 1)->moved, 'only the attacker moved');
            });
    }

    public function testADislodgedUnitFallsBackToAUsableFirstChoice(): void
    {
        $this->play('a-d s-d d-r d-q', [1 => [2, 'd'], 2 => [1, 'a'], 3 => [1, 's']],
            fn($k) => [Order::hold(1, [$k('r'), $k('q')]), Order::move(2, $k('d')), Order::supportMove(3, $k('a'), $k('d'))],
            [1 => 'r', 2 => 'd', 3 => 's'], self::retreat(),
            check: function (Outcome $o, \Closure $k): void {
                $this->assertSame('retreated', $o->units[1]->outcome);
                $this->assertSame([$k('d'), $k('r')], $o->toTurnOutcome(1, 1)->moved[1], 'a retreat counts as a move');
            });
    }

    public function testADislodgedUnitMayNotFallBackToWhereTheAttackerCameFrom(): void
    {
        $this->play('a-d s-d d-r d-q', [1 => [2, 'd'], 2 => [1, 'a'], 3 => [1, 's']],
            fn($k) => [Order::hold(1, [$k('a'), $k('q')]), Order::move(2, $k('d')), Order::supportMove(3, $k('a'), $k('d'))],
            [1 => 'q', 2 => 'd', 3 => 's'], self::retreat());
    }

    public function testADislodgedUnitMayNotFallBackToAStandoff(): void
    {
        $this->play('a-d s-d d-r d-q r-x r-y', [1 => [2, 'd'], 2 => [1, 'a'], 3 => [1, 's'], 4 => [3, 'x'], 5 => [4, 'y']],
            fn($k) => [Order::hold(1, [$k('r'), $k('q')]), Order::move(2, $k('d')), Order::supportMove(3, $k('a'), $k('d')),
                Order::move(4, $k('r')), Order::move(5, $k('r'))],
            [1 => 'q', 2 => 'd', 3 => 's', 4 => 'x', 5 => 'y'], self::retreat());
    }

    public function testADislodgedUnitMayNotFallBackToAPlaceTakenByAUnitThatDidNotMove(): void
    {
        $this->play('a-d s-d d-r d-q', [1 => [2, 'd'], 2 => [1, 'a'], 3 => [1, 's'], 4 => [3, 'r']],
            fn($k) => [Order::hold(1, [$k('r'), $k('q')]), Order::move(2, $k('d')), Order::supportMove(3, $k('a'), $k('d'))],
            [1 => 'q', 2 => 'd', 3 => 's', 4 => 'r'], self::retreat());
    }

    public function testTwoDislodgedUnitsThatChooseTheSamePlaceBothMoveOn(): void
    {
        $edges = 'a1-d1 s1-d1 a2-d2 s2-d2 d1-r d2-r d1-p1 d2-p2';
        $units = [1 => [5, 'd1'], 2 => [6, 'd2'], 3 => [1, 'a1'], 4 => [1, 's1'], 5 => [2, 'a2'], 6 => [2, 's2']];
        $attack = fn($k) => [Order::move(3, $k('d1')), Order::supportMove(4, $k('a1'), $k('d1')), Order::move(5, $k('d2')),
            Order::supportMove(6, $k('a2'), $k('d2'))];
        $this->play($edges, $units, fn($k) => [Order::hold(1, [$k('r'), $k('p1')]), Order::hold(2, [$k('r'), $k('p2')]), ...$attack($k)],
            [1 => 'p1', 2 => 'p2', 3 => 'd1', 4 => 's1', 5 => 'd2', 6 => 's2'], self::retreat());
        // one of them has nothing else to go to
        $this->play($edges, $units, fn($k) => [Order::hold(1, [$k('r')]), Order::hold(2, [$k('r'), $k('p2')]), ...$attack($k)],
            [1 => null, 2 => 'p2', 3 => 'd1', 4 => 's1', 5 => 'd2', 6 => 's2'], self::retreat());
    }

    public function testDislodgedUnitsThatKeepClashingAreAllDestroyed(): void
    {
        $this->play('a1-d1 s1-d1 a2-d2 s2-d2 d1-r d2-r d1-p d2-p', [1 => [5, 'd1'], 2 => [6, 'd2'], 3 => [1, 'a1'], 4 => [1, 's1'], 5 => [2, 'a2'], 6 => [2, 's2']],
            fn($k) => [Order::hold(1, [$k('r'), $k('p')]), Order::hold(2, [$k('r'), $k('p')]), Order::move(3, $k('d1')),
                Order::supportMove(4, $k('a1'), $k('d1')), Order::move(5, $k('d2')), Order::supportMove(6, $k('a2'), $k('d2'))],
            [1 => null, 2 => null, 3 => 'd1', 4 => 's1', 5 => 'd2', 6 => 's2'], self::retreat());
    }

    public function testADislodgedUnitWithNoChoiceLeftIsDestroyed(): void
    {
        $orders = fn(array $list) => fn($k) => [Order::hold(1, array_map($k, $list)), Order::move(2, $k('d')), Order::supportMove(3, $k('a'), $k('d'))];
        $units = [1 => [2, 'd'], 2 => [1, 'a'], 3 => [1, 's']];
        $this->play('a-d s-d d-r d-q', $units, $orders([]), [1 => null, 2 => 'd', 3 => 's'], self::retreat());
        $this->play('a-d s-d d-r d-q', $units, $orders(['a']), [1 => null, 2 => 'd', 3 => 's'], self::retreat());
        // the places a unit listed beyond the most the ruleset allows are not read
        $this->play('a-d s-d d-r d-q', $units, $orders(['a', 'q']), [1 => null, 2 => 'd', 3 => 's'], self::retreat(1));
    }

    public function testADislodgedUnitMayNotFallBackToForbiddenTerrainOrAPlaceThatIsNotNextToIt(): void
    {
        $walker = ['moves' => true, 'terrain' => ['plain']];
        $this->play('a-d s-d d-r d-q', [1 => [2, 'd', 1, 'walker'], 2 => [1, 'a'], 3 => [1, 's']],
            fn($k) => [Order::hold(1, [$k('r'), $k('q')]), Order::move(2, $k('d')), Order::supportMove(3, $k('a'), $k('d'))],
            [1 => 'q', 2 => 'd', 3 => 's'], self::retreat(), terrain: ['r' => 'lake'], types: ['walker' => $walker]);
        $this->play('a-d s-d d-q far', [1 => [2, 'd'], 2 => [1, 'a'], 3 => [1, 's']],
            fn($k) => [Order::hold(1, [$k('far'), $k('q')]), Order::move(2, $k('d')), Order::supportMove(3, $k('a'), $k('d'))],
            [1 => 'q', 2 => 'd', 3 => 's'], self::retreat(), apart: [['d', 'far']]);
    }

    // ------------------------------------------------------------------ cases 18 and 19: idle sides, units that cannot move

    public function testASideThatGaveNoOrdersHoldsDefendsAndCanBeSupportedByOthers(): void
    {
        $this->play('a-b', [1 => [1, 'a'], 2 => [2, 'b']], fn($k) => [Order::move(1, $k('b'))], [1 => 'a', 2 => 'b']);
        $this->play('a-b b-c', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [3, 'c']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b'))], [1 => 'b', 2 => null, 3 => 'c'],
            check: fn(Outcome $o) => $this->assertSame(['held', null], [$o->units[2]->detail['before'], $this->reason($o, 2)]));
        $this->play('a-b b-c b-d', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c'], 4 => [3, 'd']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b')), Order::supportHold(4, $k('b'))],
            [1 => 'a', 2 => 'b', 3 => 'c', 4 => 'd']);
    }

    public function testAUnitThatCannotMoveHoldsWhenOrderedToMove(): void
    {
        $tower = ['moves' => false, 'terrain' => ['plain']];
        $this->play('a-b', [1 => [1, 'a', 2, 'tower']], fn($k) => [Order::move(1, $k('b'))], [1 => 'a'], types: ['tower' => $tower],
            check: fn(Outcome $o) => $this->assertSame(['held', 'cannot_move'], [$o->units[1]->outcome, $this->reason($o, 1)]));
    }

    // ------------------------------------------------------------------ case 20: every case on every kind of map, in any order

    public function testACaseIsPlayedOnEveryKindOfMapThatCanHoldIt(): void
    {
        $maps = $this->play('a-b b-c', [1 => [1, 'a'], 2 => [2, 'c']], fn($k) => [Order::move(1, $k('b')), Order::move(2, $k('b'))], [1 => 'a', 2 => 'c']);
        $this->assertSame(4, $maps, 'both grids, the hex map and a graph');
        $this->assertSame(3, $this->play('a-b b-c c-a', [1 => [1, 'a']], fn($k) => [], [1 => 'a']), 'a triangle needs the 8-neighbour grid, hexes or a graph');
        $this->assertSame(4, $this->play('a-b b-c c-d d-a', [1 => [1, 'a']], fn($k) => [], [1 => 'a']));
    }

    public function testABusyTurnSettlesTheSameInAnyOrder(): void
    {
        // a cut support, head-to-heads that tie and a move that fails against a unit that cannot get away, all in one turn
        $this->play('a-b b-c c-d d-e f-g g-h h-i j-k k-l', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c'], 4 => [3, 'd'], 5 => [4, 'f'], 6 => [5, 'g'],
            7 => [6, 'h'], 8 => [6, 'j'], 9 => [7, 'k'], 10 => [7, 'l']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b')), Order::move(4, $k('c')), Order::move(5, $k('g')),
                Order::move(6, $k('f')), Order::move(8, $k('k')), Order::move(9, $k('l')), Order::move(10, $k('k'))],
            [1 => 'a', 2 => 'b', 3 => 'c', 4 => 'd', 5 => 'f', 6 => 'g', 7 => 'h', 8 => 'j', 9 => 'k', 10 => 'l'],
            self::retreat(), check: function (Outcome $o): void {
                $this->assertSame(['cut', 4], [$o->units[3]->outcome, $o->units[3]->detail['cut_by']]);
            });
    }

    // ------------------------------------------------------------------ the rest of the contract

    public function testSupportOrdersAreHoldsWhenTheRulesetHasNone(): void
    {
        $this->play('a-b b-c', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c']],
            fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b'))], [1 => 'a', 2 => 'b', 3 => 'c'],
            new ResolveRules(support: false), check: fn(Outcome $o) => $this->assertSame('support_off', $this->reason($o, 3)));
    }

    public function testASupportMayBeLimitedToUnitsOfTheSupportersOwnSide(): void
    {
        $orders = fn($k) => [Order::move(1, $k('b')), Order::supportMove(3, $k('a'), $k('b'))];
        $units = [1 => [1, 'a'], 2 => [2, 'b'], 3 => [3, 'c']];
        $this->play('a-b b-c', $units, $orders, [1 => 'b', 2 => null, 3 => 'c']);
        $this->play('a-b b-c', $units, $orders, [1 => 'a', 2 => 'b', 3 => 'c'], new ResolveRules(foreign: false),
            check: fn(Outcome $o) => $this->assertSame('void', $o->units[3]->outcome));
        $this->play('a-b b-c', [1 => [1, 'a'], 2 => [2, 'b'], 3 => [1, 'c']], $orders, [1 => 'b', 2 => null, 3 => 'c'], new ResolveRules(foreign: false));
    }

    public function testAnOrderTypeTheResolverDoesNotKnowIsAHoldAndOtherShapesAreRefused(): void
    {
        $this->play('a-b', [1 => [1, 'a']], fn($k) => [new Order(1, 'raise', to: $k('b'))], [1 => 'a'],
            check: fn(Outcome $o) => $this->assertSame('unknown_order', $this->reason($o, 1)));
        $this->play('a-b', [1 => [1, 'a']], fn($k) => [new Order(1, 'support', to: $k('b'), at: $k('b'))], [1 => 'a'],
            check: fn(Outcome $o) => $this->assertSame('bad_order', $this->reason($o, 1)));
        $this->play('a-b q', [1 => [1, 'a']], fn($k) => [Order::supportMove(1, $k('q'), $k('b'))], [1 => 'a'], apart: [['q', 'b']],
            check: fn(Outcome $o) => $this->assertSame('not_adjacent', $this->reason($o, 1)));
    }

    public function testOrdersForUnitsNotOnTheBoardAreIgnoredAndBadBoardsAreRefused(): void
    {
        $board = new Board(['a' => 'plain', 'b' => 'plain'], ['a' => ['b'], 'b' => ['a']], [1 => ['side' => 1, 'type' => 'foot', 'power' => 1, 'place' => 'a']]);
        $outcome = Resolver::resolve($board, [Order::move(9, 'b'), Order::move(1, 'b')]);
        $this->assertSame([1], array_keys($outcome->units));
        $this->assertSame('b', $outcome->units[1]->end);
        $this->assertThrows(\InvalidArgumentException::class, fn() => Resolver::resolve($board, [Order::hold(1), Order::move(1, 'b')]));
        $crowded = new Board($board->terrain, $board->adjacent, $board->units + [2 => ['side' => 2, 'type' => 'foot', 'power' => 1, 'place' => 'a']]);
        $this->assertThrows(\InvalidArgumentException::class, fn() => Resolver::resolve($crowded, []));
    }

    public function testTheOutcomeAnswersForTheRulesetsHooksAndTheBoardAfterwards(): void
    {
        $board = new Board(['a' => 'plain', 'b' => 'plain', 'c' => 'plain'], ['a' => ['b'], 'b' => ['a', 'c'], 'c' => ['b']], [
            1 => ['side' => 1, 'type' => 'foot', 'power' => 2, 'place' => 'a'],
            2 => ['side' => 2, 'type' => 'foot', 'power' => 1, 'place' => 'b'],
            3 => ['side' => 3, 'type' => 'foot', 'power' => 1, 'place' => 'c'],
        ]);
        $outcome = Resolver::resolve($board, [Order::move(1, 'b')]);
        $turn = $outcome->toTurnOutcome(7, 3);
        $this->assertSame([7, 3, [1 => ['a', 'b']], [2], [2], []], [$turn->roundId, $turn->turnNo, $turn->moved, $turn->dislodged, $turn->destroyed, $turn->standoffs]);
        $this->assertSame([1 => 'b', 3 => 'c'], $outcome->positions());
        $after = $outcome->after($board);
        $this->assertSame([1, 3], array_keys($after->units));
        $this->assertSame(['side' => 1, 'type' => 'foot', 'power' => 2, 'place' => 'b'], $after->units[1]);
        $this->assertSame($board->adjacent, $after->adjacent);
        $this->assertSame([2, 'moved'], [$outcome->units[1]->detail['full'], $outcome->units[1]->outcome]);
    }
}
