<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GameFamilies;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\OrdersFamily;
use RealmForge\Orders\OrdersPaths;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetSchema;
use RealmForge\Orders\SideSeat;
use RealmForge\Rulesets\InvalidRulesetException;

/**
 * An Orders ruleset's config (docs/ORDERS_PLAN.md#the-family-contract): the test ruleset is good, the schema names what is wrong
 * with a bad file, the defaults fill in, and the family is found through config/families.php like the empire family.
 */
final class OrdersRulesetTest extends TestCase
{
    /** @return array<string,mixed> the test ruleset with some settings replaced */
    private static function config(array $changes = []): array
    {
        return array_replace(require __DIR__ . '/../rulesets/orders.php', $changes);
    }

    /** @return list<string> */
    private static function problems(array $config): array
    {
        return (new OrdersRulesetSchema())->validate($config);
    }

    private function assertProblem(string $needle, array $config): void
    {
        $this->assertContains($needle, implode("\n", self::problems($config)), "the schema names $needle");
    }

    // ------------------------------------------------------------------ the family

    public function testTheFamilyIsRegisteredAndReachedThroughTheTestRuleset(): void
    {
        $this->assertTrue(GameFamilies::get('orders') instanceof OrdersFamily);
        $this->assertSame('orders', Rulesets::family('orderstest'));
        $this->assertTrue(GameFamilies::forRuleset(Rulesets::load('orderstest')) instanceof OrdersFamily);
        $this->assertFalse(isset(Rulesets::all()['orderstest']), 'the test ruleset is no package, so the installer and the Ruleset page never list it');
        $this->assertFalse(Rulesets::exists('orderstest'));
    }

    public function testAnIdentityOnlyConfigIsNotPlayableYet(): void
    {
        $this->assertNull(OrdersFamily::playable(['key' => 'later', 'name' => 'Later', 'tagline' => 'Not yet.', 'family' => 'orders']));
        $this->assertTrue(OrdersFamily::playable(self::config()) instanceof ConfigOrdersRuleset);
    }

    public function testABadGameConfigIsThrownAndNotHiddenAsNotReady(): void
    {
        $e = $this->assertThrows(InvalidRulesetException::class, fn() => OrdersFamily::playable(self::config(['turns' => ['hour' => 25]])));
        $this->assertContains('turns.hour', $e->getMessage());
    }

    public function testTheFamilyHasItsEnginePaths(): void
    {
        $this->assertSame(['/orders', '/orders/join', '/orders/order', '/orders/side-order', '/orders/rename', '/reports', '/reports/{turn}'], OrdersPaths::paths());
    }

    // ------------------------------------------------------------------ a good file

    public function testTheTestRulesetIsGood(): void
    {
        $this->assertSame([], self::problems(self::config()));
        $this->assertSame([], (new OrdersRulesetSchema())->identity(self::config()));
    }

    public function testTheDefaultsAreFilledIn(): void
    {
        $config = self::config(['turns' => ['hour' => 6], 'idle' => null, 'resolution' => null, 'reports' => null, 'score' => null,
            'orders' => null]);
        $config = array_filter($config, static fn(mixed $v): bool => $v !== null);
        $ruleset = new ConfigOrdersRuleset($config);
        $this->assertSame(['hour' => 6, 'length_hours' => 24, 'first_window_hours' => 12, 'lock_seconds' => 0], $ruleset->turns());
        $this->assertSame(['dislodged' => 'destroy', 'retreat_choices' => 3], $ruleset->resolution());
        $this->assertSame(['dormant_after' => null, 'out_after' => null], $ruleset->idle());
        $this->assertSame(['reveal' => 'seen', 'keep' => 'round'], $ruleset->reports());
        $this->assertSame(['unit' => 1], $ruleset->scoring());
        $this->assertSame(['types' => ['hold', 'move', 'support'], 'support' => ['enabled' => true, 'foreign' => true], 'extra' => []], $ruleset->orderTypes());
    }

    public function testTheAccessorsReadTheConfig(): void
    {
        $ruleset = new ConfigOrdersRuleset(self::config());
        $this->assertSame('orderstest', $ruleset->key());
        $this->assertSame('orders', $ruleset->family());
        $this->assertSame(['hour' => 20, 'length_hours' => 24, 'first_window_hours' => 12, 'lock_seconds' => 300], $ruleset->turns());
        $this->assertSame(['footman', 'ship', 'tower'], array_keys($ruleset->unitTypes()));
        $this->assertSame(['plain', 'hills'], $ruleset->unitTypes()['footman']['terrain']);
        $this->assertSame(2, $ruleset->unitTypes()['ship']['limit']);
        $this->assertFalse($ruleset->unitTypes()['tower']['moves']);
        $this->assertSame(['north', 'south'], array_keys($ruleset->sides()['seats']));
        $this->assertSame(['0_0' => 'footman', '2_0' => 'tower'], $ruleset->sides()['seats']['north']['start']);
        $this->assertSame('retreat', $ruleset->resolution()['dislodged']);
        $this->assertSame(['dormant_after' => 3, 'out_after' => 6], $ruleset->idle());
        $this->assertSame('grid', $ruleset->map()['kind']);
        $this->assertSame(['plain', 'hills', 'lake'], array_keys($ruleset->map()['terrain']));
    }

    public function testAUnitWithNoTerrainMayEnterAllOfIt(): void
    {
        $config = self::config();
        $config['units']['scout'] = ['power' => 1];
        $this->assertSame(['plain', 'hills', 'lake'], (new ConfigOrdersRuleset($config))->unitTypes()['scout']['terrain']);
    }

    public function testASpawnGameIsGood(): void
    {
        $config = self::config(['sides' => ['mode' => 'spawn', 'spawn' => ['footman', 'footman', 'tower'], 'max' => 3]]);
        $this->assertSame([], self::problems($config));
        $ruleset = new ConfigOrdersRuleset($config);
        $this->assertSame(['footman', 'footman', 'tower'], $ruleset->sides()['spawn']);
        $start = $ruleset->startSide(new SideSeat(null, 'Newcomer', 1, []), []);
        $this->assertSame([['type' => 'footman', 'place' => null], ['type' => 'footman', 'place' => null], ['type' => 'tower', 'place' => null]], $start->units);
    }

    public function testASeatStartsWithItsUnitsAndTheDefaultHooksAreThePlainGame(): void
    {
        $ruleset = new ConfigOrdersRuleset(self::config());
        $start = $ruleset->startSide(new SideSeat('south', 'Southern', 1, []), []);
        $this->assertSame([['type' => 'footman', 'place' => '3_2'], ['type' => 'tower', 'place' => '1_2']], $start->units);
        $this->assertSame([], $ruleset->rankingsHide());
    }

    // ------------------------------------------------------------------ a bad file

    public function testTheIdentityIsChecked(): void
    {
        $this->assertProblem('key must be a short lowercase word', self::config(['key' => 'Bad Key']));
        $this->assertProblem('name must be text', self::config(['name' => '']));
        $this->assertProblem('tagline must be text', self::config(['tagline' => null]));
        $this->assertProblem('family must be orders', self::config(['family' => 'empire']));
        $this->assertProblem('colour is not a setting of an Orders ruleset', self::config(['colour' => 'red']));
    }

    public function testTheTurnsAreChecked(): void
    {
        $this->assertProblem('turns.hour is missing', self::config(['turns' => []]));
        $this->assertProblem('turns is missing', array_diff_key(self::config(), ['turns' => 1]));
        $this->assertProblem('turns.hour must be a whole number from 0 to 23', self::config(['turns' => ['hour' => 24]]));
        $this->assertProblem('turns.hour must be a whole number from 0 to 23', self::config(['turns' => ['hour' => '20']]));
        $this->assertProblem('turns.length_hours must be one of 1, 2, 3, 4, 6, 8, 12, 24', self::config(['turns' => ['hour' => 20, 'length_hours' => 5]]));
        $this->assertProblem('turns.first_window_hours must be a whole number from 0 to 24', self::config(['turns' => ['hour' => 20, 'first_window_hours' => 25]]));
        $this->assertProblem('turns.lock_seconds must be a whole number from 0 to 86399', self::config(['turns' => ['hour' => 20, 'lock_seconds' => 86400]]));
        $this->assertProblem('turns.lock_seconds must be a whole number from 0 to 3599', self::config(['turns' => ['hour' => 20, 'length_hours' => 1, 'lock_seconds' => 3600]]));
        $this->assertProblem('turns.minutes is not a setting here', self::config(['turns' => ['hour' => 20, 'minutes' => 5]]));
        $this->assertSame([], self::problems(self::config(['turns' => ['hour' => 0, 'length_hours' => 1, 'first_window_hours' => 0, 'lock_seconds' => 3599]])));
    }

    public function testTheMapIsRequiredAndChecked(): void
    {
        $this->assertProblem('map is missing', array_diff_key(self::config(), ['map' => 1]));
        $this->assertProblem('map.kind must be one of', self::config(['map' => ['kind' => 'sphere']]));
    }

    public function testTheUnitsAreChecked(): void
    {
        $this->assertProblem('units is missing', array_diff_key(self::config(), ['units' => 1]));
        $this->assertProblem('units must be a list', self::config(['units' => ['footman']]));
        $this->assertProblem('units.Foot is not a short lowercase key', self::config(['units' => ['Foot' => ['power' => 1]]]));
        $this->assertProblem('units.footman.power must be a whole number from 1 to 99', self::config(['units' => ['footman' => ['power' => 0]]]));
        $this->assertProblem('units.footman.moves must be true or false', self::config(['units' => ['footman' => ['moves' => 'yes']]]));
        $this->assertProblem('units.footman.limit must be a whole number', self::config(['units' => ['footman' => ['limit' => 0]]]));
        $this->assertProblem("units.footman.terrain names 'sand', which is not terrain of the map", self::config(['units' => ['footman' => ['terrain' => ['sand']]]]));
        $this->assertProblem('units.footman.terrain names a terrain twice', self::config(['units' => ['footman' => ['terrain' => ['plain', 'plain']]]]));
        $this->assertProblem('units.footman.terrain must be a list', self::config(['units' => ['footman' => ['terrain' => []]]]));
        $this->assertProblem('units.footman.speed is not a setting here', self::config(['units' => ['footman' => ['speed' => 2]]]));
    }

    public function testTheSidesAreChecked(): void
    {
        $seats = static fn(array $s): array => self::config(['sides' => ['mode' => 'seats', 'seats' => $s]]);
        $this->assertProblem('sides is missing', array_diff_key(self::config(), ['sides' => 1]));
        $this->assertProblem('sides.mode must be one of seats, spawn', self::config(['sides' => ['mode' => 'open']]));
        $this->assertProblem('sides.seats is needed with the mode seats', self::config(['sides' => ['mode' => 'seats']]));
        $this->assertProblem('sides.max is for the mode spawn', self::config(['sides' => ['mode' => 'seats', 'seats' => ['a' => ['start' => ['0_0' => 'footman']]], 'max' => 3]]));
        $this->assertProblem("names '9_9', which is not a place of the map", $seats(['a' => ['start' => ['9_9' => 'footman']]]));
        $this->assertProblem("names 'dragon', which is not a unit type", $seats(['a' => ['start' => ['0_0' => 'dragon']]]));
        $this->assertProblem('puts a unit on \'0_0\', where seat a starts too', $seats(['a' => ['start' => ['0_0' => 'footman']], 'b' => ['start' => ['0_0' => 'footman']]]));
        $this->assertProblem('puts ship on plain, which that unit type may not enter', $seats(['a' => ['start' => ['0_0' => 'ship']]]));
        $this->assertProblem('gives the seat 3 of ship, and its limit is 2', $seats(['a' => ['start' => ['1_1' => 'ship', '0_0' => 'ship', '3_0' => 'ship']]]));
        $this->assertProblem('sides.seats.a.start must be a list of place => unit type', $seats(['a' => ['start' => ['footman']]]));
        $this->assertProblem('sides.seats.A is not a short lowercase key', $seats(['A' => ['start' => ['0_0' => 'footman']]]));
        $this->assertProblem('sides.spawn is needed with the mode spawn', self::config(['sides' => ['mode' => 'spawn']]));
        $this->assertProblem("sides.spawn names 'dragon'", self::config(['sides' => ['mode' => 'spawn', 'spawn' => ['dragon']]]));
        $this->assertProblem('sides.spawn gives a side 3 of tower, and its limit is 2', self::config(['sides' => ['mode' => 'spawn', 'spawn' => ['tower', 'tower', 'tower']]]));
        $this->assertProblem('sides.seats is for the mode seats', self::config(['sides' => ['mode' => 'spawn', 'spawn' => ['footman'], 'seats' => []]]));
        $this->assertProblem('would not fit on the 12 places of the map', self::config(['sides' => ['mode' => 'spawn', 'spawn' => ['footman', 'footman', 'footman'], 'max' => 5]]));
    }

    public function testTheOrdersResolutionIdleReportsAndScoreAreChecked(): void
    {
        $this->assertProblem('orders.support.enabled must be true or false', self::config(['orders' => ['support' => ['enabled' => 1]]]));
        $this->assertProblem("orders.extra names 'hold', which every Orders game has already", self::config(['orders' => ['extra' => ['hold']]]));
        $this->assertProblem('orders.extra names an order type twice', self::config(['orders' => ['extra' => ['build', 'build']]]));
        $this->assertProblem('orders.extra must be a list', self::config(['orders' => ['extra' => 'build']]));
        $this->assertProblem('resolution.dislodged must be one of destroy, retreat', self::config(['resolution' => ['dislodged' => 'flee']]));
        $this->assertProblem('resolution.retreat.max_choices must be a whole number from 1 to 8', self::config(['resolution' => ['retreat' => ['max_choices' => 9]]]));
        $this->assertProblem('idle.dormant_after must be a whole number', self::config(['idle' => ['dormant_after' => 0]]));
        $this->assertProblem('idle.out_after needs dormant_after', self::config(['idle' => ['out_after' => 4]]));
        $this->assertProblem('reports.reveal must be one of all, seen, none', self::config(['reports' => ['reveal' => 'some']]));
        $this->assertProblem('reports.keep must be one of round', self::config(['reports' => ['keep' => 'forever']]));
        $this->assertProblem('score.unit must be a whole number from 0 to 1000', self::config(['score' => ['unit' => -1]]));
    }

    public function testAnOrderASideGivesWithoutAUnitIsDeclaredInOrdersExtra(): void
    {
        $ruleset = new ConfigOrdersRuleset(self::config(['orders' => ['extra' => ['raise', ['type' => 'tithe', 'scope' => 'unit'],
            ['type' => 'muster', 'scope' => 'side', 'place' => 'optional', 'per_turn' => 3], ['type' => 'tax', 'scope' => 'side']]]]));
        $this->assertSame(['hold', 'move', 'support', 'raise', 'tithe', 'muster', 'tax'], $ruleset->orderTypes()['types']);
        $this->assertSame(['raise', 'tithe', 'muster', 'tax'], $ruleset->orderTypes()['extra'], 'every extra type, whoever gives it');
        $this->assertSame(['muster' => ['place' => 'optional', 'per_turn' => 3], 'tax' => ['place' => 'required', 'per_turn' => 1]], $ruleset->sideOrders(),
            'only the side ones, with the place defaulting to required and one a turn');
        $this->assertSame(['muster' => ['place' => 'required', 'per_turn' => 2]], (new ConfigOrdersRuleset(self::config()))->sideOrders());
        $this->assertSame([], (new ConfigOrdersRuleset(self::config(['orders' => ['extra' => ['raise']]])))->sideOrders());
    }

    public function testAnOrderGivenToAUnitSaysWhereItsPlaceMayBe(): void
    {
        $extra = static fn(mixed ...$types): array => self::config(['orders' => ['extra' => $types]]);
        foreach (['none', 'adjacent', 'any'] as $place) {
            $this->assertSame([], self::problems($extra(['type' => 'raise', 'place' => $place])), "$place is allowed on a unit's order");
            $this->assertSame([], self::problems($extra(['type' => 'raise', 'scope' => 'unit', 'place' => $place])), "$place with the scope written out");
        }
        $this->assertProblem('orders.extra.place must be one of none, adjacent, any for an order given to a unit', $extra(['type' => 'raise', 'place' => 'optional']));
        $this->assertProblem('orders.extra.place must be one of none, adjacent, any for an order given to a unit', $extra(['type' => 'raise', 'place' => true]));
        $this->assertProblem('orders.extra.place must be one of none, adjacent, any for an order given to a unit', $extra(['type' => 'raise', 'place' => null]));

        $ruleset = new ConfigOrdersRuleset($extra('dig', ['type' => 'rally', 'place' => 'adjacent'], ['type' => 'recall', 'scope' => 'unit', 'place' => 'any'],
            ['type' => 'disband', 'place' => 'none'], ['type' => 'muster', 'scope' => 'side']));
        $this->assertSame(['dig' => ['place' => null], 'rally' => ['place' => 'adjacent'], 'recall' => ['place' => 'any'], 'disband' => ['place' => 'none']],
            $ruleset->unitOrders(), 'a unit\'s types, with a type that does not say its place left null, and no side type');
        $this->assertSame(['rally' => ['place' => 'adjacent'], 'recall' => ['place' => 'any'], 'disband' => ['place' => 'none']],
            (new ConfigOrdersRuleset(self::config()))->unitOrders());
    }

    public function testTheSideScopeOfAnExtraOrderTypeIsChecked(): void
    {
        $extra = static fn(array ...$types): array => self::config(['orders' => ['extra' => $types]]);
        $this->assertSame([], self::problems($extra(['type' => 'muster', 'scope' => 'side', 'place' => 'none', 'per_turn' => 20])));
        $this->assertSame([], self::problems($extra(['type' => 'raise'])), 'a map with only its type is a unit order');
        $this->assertProblem('orders.extra.scope must be one of unit, side', $extra(['type' => 'muster', 'scope' => 'realm']));
        $this->assertProblem('orders.extra.place must be one of required, optional, none', $extra(['type' => 'muster', 'scope' => 'side', 'place' => 'maybe']));
        $this->assertProblem('orders.extra.per_turn must be a whole number from 1 to 20', $extra(['type' => 'muster', 'scope' => 'side', 'per_turn' => 0]));
        $this->assertProblem('orders.extra.per_turn must be a whole number from 1 to 20', $extra(['type' => 'muster', 'scope' => 'side', 'per_turn' => 21]));
        $this->assertProblem('orders.extra.per_turn must be a whole number from 1 to 20', $extra(['type' => 'muster', 'scope' => 'side', 'per_turn' => '2']));
        $this->assertProblem('orders.extra.place must be one of none, adjacent, any for an order given to a unit', $extra(['type' => 'raise', 'place' => 'required']));
        $this->assertProblem('orders.extra.place must be one of none, adjacent, any for an order given to a unit', $extra(['type' => 'raise', 'scope' => 'unit', 'place' => 'maybe']));
        $this->assertProblem('orders.extra.place must be one of required, optional, none', $extra(['type' => 'muster', 'scope' => 'side', 'place' => 'any']));
        $this->assertProblem('orders.extra.per_turn is only for an order with side scope', $extra(['type' => 'raise', 'scope' => 'unit', 'per_turn' => 2]));
        $this->assertProblem("orders.extra names 'move', which every Orders game has already, so it cannot be given side scope", $extra(['type' => 'move', 'scope' => 'side']));
        $this->assertProblem("orders.extra names 'hold', which every Orders game has already", $extra(['type' => 'hold']));
        $this->assertProblem('orders.extra.colour is not a setting here', $extra(['type' => 'muster', 'colour' => 'red']));
        $this->assertProblem('orders.extra names an order type that is not a short lowercase key', $extra(['scope' => 'side']));
        $this->assertProblem('orders.extra names an order type twice', self::config(['orders' => ['extra' => ['muster', ['type' => 'muster', 'scope' => 'side']]]]));
        $this->assertProblem('orders.extra must be a list of settings', self::config(['orders' => ['extra' => [['muster', 'side']]]]));
    }

    public function testTheComputerHintsAreCheckedAndRead(): void
    {
        $hints = [
            'strategy' => 'FenStrategy', 'aggression' => 1.5,
            'personalities' => ['raider' => ['aggression' => 2], 'turtle' => ['aggression' => 0]],
            'values' => ['terrain' => ['hills' => 3], 'places' => ['3_1' => 9]],
            'orders' => ['raise' => ['weight' => 4, 'place' => 'frontier', 'extra' => ['gold' => 2, 'kind' => 'levy']], 'muster' => ['never' => true]],
            'names' => ['players' => ['Reedwick', 'Eel9'], 'sides' => ['Ash Marches', "O'Neill Hold"]],
        ];
        $with = static fn(array $computer): array => self::config(['orders' => ['support' => ['enabled' => true, 'foreign' => true],
            'extra' => ['raise', ['type' => 'muster', 'scope' => 'side', 'place' => 'required', 'per_turn' => 2]]], 'computer' => $computer]);
        $this->assertSame([], self::problems($with($hints)), 'a full set of hints is good');
        $this->assertSame([], self::problems($with([])), 'and so is an empty one');
        $this->assertSame([], self::problems(self::config()), 'a ruleset without the section is good');

        $read = (new ConfigOrdersRuleset($with($hints)))->computer();
        $this->assertSame('FenStrategy', $read['strategy']);
        $this->assertSame(1.5, $read['aggression']);
        $this->assertSame(['raider' => ['aggression' => 2.0], 'turtle' => ['aggression' => 0.0]], $read['personalities']);
        $this->assertSame(['terrain' => ['hills' => 3], 'places' => ['3_1' => 9]], $read['values']);
        $this->assertSame(['weight' => 4, 'never' => false, 'place' => 'frontier', 'extra' => ['gold' => 2, 'kind' => 'levy']], $read['orders']['raise']);
        $this->assertTrue($read['orders']['muster']['never']);
        $this->assertSame(['Reedwick', 'Eel9'], $read['names']['players']);
        $none = (new ConfigOrdersRuleset(self::config()))->computer();
        $this->assertSame([null, 1.0, [], []], [$none['strategy'], $none['aggression'], $none['personalities'], $none['orders']], 'the defaults are neutral');

        $this->assertProblem('computer.speed is not a known setting', $with(['speed' => 3]));
        $this->assertProblem('computer.strategy must be the name of a class', $with(['strategy' => 'not a class']));
        $this->assertProblem('computer.aggression must be a number from 0 to 3', $with(['aggression' => 4]));
        $this->assertProblem('computer.aggression must be a number from 0 to 3', $with(['aggression' => 'high']));
        $this->assertProblem('computer.personalities.pirate is not a personality', $with(['personalities' => ['pirate' => ['aggression' => 1]]]));
        $this->assertProblem('computer.personalities.raider.aggression must be a number from 0 to 3', $with(['personalities' => ['raider' => ['aggression' => -1]]]));
        $this->assertProblem('computer.values.terrain.marsh is not terrain of the map', $with(['values' => ['terrain' => ['marsh' => 1]]]));
        $this->assertProblem('computer.values.places.9_9 is not a place of the map', $with(['values' => ['places' => ['9_9' => 1]]]));
        $this->assertProblem('computer.values.places.3_1 must be a whole number from 0 to 10', $with(['values' => ['places' => ['3_1' => 11]]]));
        $this->assertProblem("computer.orders.tithe is not one of the ruleset's extra order types", $with(['orders' => ['tithe' => ['weight' => 1]]]));
        $this->assertProblem('computer.orders.raise.weight must be a whole number from 0 to 10', $with(['orders' => ['raise' => ['weight' => 11]]]));
        $this->assertProblem('computer.orders.raise.never must be true or false', $with(['orders' => ['raise' => ['never' => 'no']]]));
        $this->assertProblem('computer.orders.raise.place must be one of none, own, frontier, valued, rival', $with(['orders' => ['raise' => ['place' => 'sea']]]));
        $this->assertProblem('computer.orders.raise.extra.x y must be a whole number or text', $with(['orders' => ['raise' => ['extra' => ['x y' => 1]]]]));
        $this->assertProblem('computer.orders.raise.extra.gold must be a whole number or text', $with(['orders' => ['raise' => ['extra' => ['gold' => 1.5]]]]));
        $this->assertProblem('computer.names.players.0 must be 2 to 12 letters or digits', $with(['names' => ['players' => ['a b']]]));
        $this->assertProblem('computer.names.sides.0 must be a name a side may have', $with(['names' => ['sides' => ['x']]]));
        $this->assertProblem('computer.names.towns is not a known list', $with(['names' => ['towns' => ['Ash']]]));
        $this->assertProblem('computer must be a list of settings', self::config(['computer' => 'smart']));
    }

    public function testTheCoreSectionsAndPathsAreChecked(): void
    {
        $this->assertProblem('messages must be a list of settings', self::config(['messages' => 'on']));
        $this->assertProblem('messages.players must be true or false', self::config(['messages' => ['players' => 'yes']]));
        $this->assertProblem('paths.dossier is not the start of a game page', self::config(['paths' => ['dossier' => 'files']]));
        $this->assertSame([], self::problems(self::config(['paths' => ['reports' => 'dossiers']])), 'the reports can be renamed too');
        $this->assertProblem('would serve /orders and /reports at the same address', self::config(['paths' => ['reports' => 'orders']]));
        $this->assertProblem("paths.orders starts with 'news', which the engine uses", self::config(['paths' => ['orders' => 'news']]));
        $this->assertProblem('paths.orders must be one or more words', self::config(['paths' => ['orders' => 'Council Room']]));
        $this->assertSame([], self::problems(self::config(['paths' => ['orders' => 'council']])));
        $this->assertSame(['orders' => 'council'], (new ConfigOrdersRuleset(self::config(['paths' => ['orders' => 'council']])))->paths());
    }

    public function testEveryProblemIsListedAtOnce(): void
    {
        $e = $this->assertThrows(InvalidRulesetException::class, fn() => new ConfigOrdersRuleset(
            self::config(['turns' => ['hour' => 30], 'idle' => ['dormant_after' => 0], 'score' => ['unit' => 'x']])));
        $this->assertContains('turns.hour', $e->getMessage());
        $this->assertContains('idle.dormant_after', $e->getMessage());
        $this->assertContains('score.unit', $e->getMessage());
    }

    public function testThePlacesOfAFixedAndAGeneratedMap(): void
    {
        $fixed = (new ConfigOrdersRuleset(self::config()))->map();
        $where = OrdersRulesetSchema::places($fixed);
        $this->assertSame(12, count($where['keys']));
        $this->assertSame('lake', $where['terrain']['1_1']);
        $this->assertSame('hills', $where['terrain']['2_0']);
        $generated = OrdersRulesetSchema::places(\RealmForge\Core\MapSpec::normalize(['kind' => 'graph', 'count' => 4]) ?? []);
        $this->assertSame(['p1', 'p2', 'p3', 'p4'], $generated['keys']);
        $this->assertNull($generated['terrain']);
    }
}
