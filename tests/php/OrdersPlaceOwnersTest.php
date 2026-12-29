<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Lang;
use RealmForge\Core\MapDrawing;
use RealmForge\Core\View;
use RealmForge\Orders\Board;
use RealmForge\Orders\Computer\OrdersHost;
use RealmForge\Orders\Computer\Picture;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;
use RealmForge\Orders\SideState;

require_once __DIR__ . '/OrdersGameCase.php';
require_once __DIR__ . '/CombatTest.php';

/**
 * A ruleset that says who holds a place once the units have moved on (`placeOwners()`, docs/RULESETS.md#own-rules-of-an-orders-game): the
 * Map page tints a held place in its holder's colour and names the holder in its title, its list, its details and its key; the API's map and
 * the computer players' view carry it too; and what the hook answers is checked first, so an unknown place, a side that does not exist or is
 * out, a value that is not a side's id and a hook that fails never reach a page.
 *
 * The board is the one of OrdersGameCase (4 by 3, `explored` fog one step around each unit): north has footmen on `0_0` and `3_0`, a tower on
 * `2_0` and a ship on `1_1`; south a footman on `3_1` and a tower on `1_2`. South sees `3_0`, `2_1`, `3_2` (from its footman) and `0_2`, `2_2`,
 * `1_1` (from its tower), and not `0_1`. The test hook reads the places a side claims from its own values (`claims`).
 */
final class OrdersPlaceOwnersTest extends OrdersGameCase
{
    private ?OwnerRules $rules = null;
    private bool $plain = false;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->plain ? new ConfigOrdersRuleset($config) : $this->rules = new OwnerRules($config);
    }

    /**
     * Two sides, north and south, with the places each claims.
     * @param list<string> $north
     * @param list<string> $south
     * @return array{0:array{user:int, side:int, units:list<int>}, 1:array{user:int, side:int, units:list<int>}}
     */
    private function claim(array $north = ['2_2', '3_2', '0_1'], array $south = ['2_1']): array
    {
        $sides = [$this->join('north'), $this->join('south')];
        foreach ([[$sides[0], $north], [$sides[1], $south]] as [$side, $places]) {
            $this->db()->execute('UPDATE ord_sides SET state = :s WHERE side_id = :id', ['s' => json_encode(['claims' => $places]), 'id' => $side['side']]);
        }
        return $sides;
    }

    /** @return array<string,array<string,mixed>> the places of what the viewer reads (the whole map when null), by key */
    private function places(?array $viewer, bool $all = false): array
    {
        $view = $this->game->map->view($this->round, $viewer, $all) ?? [];
        return array_column($view['places'] ?? [], null, 'key');
    }

    /** The Map page for a viewer, as the controller draws it (without the layout around it); `$place` opens that place's details. */
    private function page(?array $viewer, ?string $place = null): string
    {
        $read = $this->game->map->read($this->round, $viewer, $place);
        $view = new View(['lang' => new Lang('orderstest'), 'gameName' => 'Test']);
        return $view->render('map', ['title' => 'Map', 'round' => ['round_id' => $this->round], 'view' => $read['map'], 'detail' => $read['place'],
            'selected' => $place, 'drawing' => MapDrawing::draw($read['map'], $place)], null);
    }

    private function owners(): OwnerRules
    {
        return $this->rules ?? throw new \LogicException('The test game has no owner rules');
    }

    private function host(): OrdersHost
    {
        return new OrdersHost($this->game, new Lang('orderstest'), new SeededRandom(1));
    }

    // ------------------------------------------------------------------ the hook's default

    public function testARulesetThatLeavesTheHookAloneHoldsNothingAndIsDrawnAsBefore(): void
    {
        $this->assertSame([], (new ConfigOrdersRuleset(\RealmForge\Core\Rulesets::load('orderstest')))->placeOwners(new Board(), []));
        $this->plain = true;
        $this->start();
        $south = [$this->join('north'), $this->join('south')][1];
        $viewer = $this->game->mapSubject($south['user']);
        foreach ($this->places($viewer) as $p) {
            $this->assertFalse(array_key_exists('holder', $p), 'the places carry no holder at all');
        }
        $html = $this->page($viewer);
        $this->assertNotContains('map-held', $html);
        $this->assertNotContains('Held by', $html);
        foreach ($this->host()->computerView($south['user'])['map']['places'] as $key => $place) {
            $this->assertNull($place['owner'], "$key: a computer sees no holder either");
        }
    }

    public function testTheHookIsGivenTheBoardAndEverySideWithItsOwnValues(): void
    {
        [$north, $south] = $this->claim();
        $this->owners()->asked = [];
        $this->places(null, true);
        $this->assertCount(1, $this->owners()->asked);
        [$board, $sides] = $this->owners()->asked[0];
        $this->assertSame(6, count($board->units), 'every unit in play is on the board it reads');
        $this->assertSame([$north['side'], $south['side']], array_map(static fn(SideState $s): int => $s->sideId, $sides));
        $this->assertSame(['claims' => ['2_1']], $sides[1]->state);
        $this->assertSame('south', $sides[1]->seat);
    }

    // ------------------------------------------------------------------ the Map page

    public function testAHeldPlaceIsTintedInItsHoldersColourAndNamesItInTheTitleListAndKey(): void
    {
        [$north, $south] = $this->claim();
        $viewer = $this->game->mapSubject($south['user']);
        $places = $this->places($viewer);
        $this->assertSame(['kind' => 'side', 'ref' => $north['side'], 'name' => 'North', 'mine' => false, 'tone' => 0, 'label' => 'held by North'],
            $places['2_2']['holder']);
        $this->assertSame(['kind' => 'side', 'ref' => $south['side'], 'name' => 'South', 'mine' => true, 'tone' => 1, 'label' => 'held by you (South)'],
            $places['2_1']['holder']);
        $this->assertNull($places['0_2']['holder'], 'a place nobody holds');

        $html = $this->page($viewer);
        $this->assertSame(3, substr_count($html, 'class="map-held" fill="'), 'a tint on each of the three held places South can see');
        $this->assertSame(3 + 2, substr_count($html, 'class="map-held-edge"'), 'each held place and each line of the key sets its outline on a dark band, so a colour like the terrain\'s still shows');
        $this->assertContains('class="map-held" fill="#e69f00" stroke="#e69f00"', $html, 'north in the first colour');
        $this->assertContains('class="map-held" fill="#56b4e9" stroke="#56b4e9"', $html, 'south in the second');
        $this->assertContains('(Plain), held by North</title>', $html, 'the name is in the place\'s title, so it is not in colour alone');
        $this->assertContains('(Plain), held by you (South)</title>', $html);
        $this->assertContains('Held by North</li>', $html, 'a line in the key');
        $this->assertContains('Held by South (yours)</li>', $html);
        $this->assertContains('<th>Held by</th>', $html, 'and a column in the list of places');
        $this->assertContains('<td>North</td>', $html);
        $this->assertContains('<td>South (yours)</td>', $html);
        $this->assertContains('<span class="muted">Nobody</span></td>', $html, 'a place nobody holds says so');
    }

    public function testAPlacesDetailsSayWhoHoldsIt(): void
    {
        $south = $this->claim()[1];
        $html = $this->page($this->game->mapSubject($south['user']), '2_2');
        $this->assertContains('<dt>Held by</dt>', $html);
        $this->assertContains('<dd>North</dd>', $html);
        $this->assertNotContains('<dt>Held by</dt>', $this->page($this->game->mapSubject($south['user']), '0_2'), 'a place nobody holds has no such line');
    }

    public function testHoldingIsPublicOnAPlaceSeenBeforeButOutOfSightNowAndANeverSeenPlaceIsNotThere(): void
    {
        [$north, $south] = $this->claim(['3_2', '0_1'], []);
        $viewer = $this->game->mapSubject($south['user']);
        $this->places($viewer);   // looking explores what is in sight
        $this->db()->execute("DELETE FROM map_occupants WHERE round_id = :r AND kind = 'unit' AND ref_id = :u", ['r' => $this->round, 'u' => $south['units'][0]]);
        $places = $this->places($viewer);
        $this->assertFalse($places['3_2']['visible'], 'the footman that saw it is gone');
        $this->assertSame('North', $places['3_2']['holder']['name'] ?? null, 'but who holds it is still shown');
        $this->assertContains('held by North</title>', $this->page($viewer));
        $this->assertFalse(isset($places['0_1']), 'a place the side has never seen is not on its map, held or not');
        $this->assertNotContains('place=0_1', $this->page($viewer));
        $this->assertSame($north['side'], $this->host()->computerView($south['user'])['map']['places']['3_2']['owner']);
    }

    public function testTheAdminsMapShowsEveryHold(): void
    {
        $this->claim();
        $held = array_keys(array_filter($this->places(null, true), static fn(array $p): bool => $p['holder'] !== null));
        sort($held);
        $this->assertSame(['0_1', '2_1', '2_2', '3_2'], $held);
    }

    // ------------------------------------------------------------------ what the hook may answer

    public function testAnswersThatAreNotPlacesOrSidesInPlayAreIgnored(): void
    {
        [$north, $south] = $this->claim();
        $this->owners()->answer(static fn(Board $b, array $sides): array => [
            'nowhere' => $north['side'],       // not a place of the map
            '2_2' => 99999,                    // not a side of the round
            '3_2' => (string)$north['side'],   // not a side's id
            '2_1' => [$north['side']],         // nor is this
            '0_1' => true,                     // or this
            '3_1' => $south['side'],           // the one good answer
            7 => $north['side'],               // a number is not a place key
        ]);
        $held = array_filter($this->places(null, true), static fn(array $p): bool => $p['holder'] !== null);
        $this->assertSame(['3_1'], array_keys($held));
        $this->assertSame('South', $held['3_1']['holder']['name']);
        $this->assertSame(1, substr_count($this->page($this->game->mapSubject($south['user'])), 'class="map-held" fill="'));
    }

    public function testASideThatIsOutHoldsNothing(): void
    {
        [$north, $south] = $this->claim();
        $this->db()->execute("UPDATE ord_sides SET status = 'out' WHERE side_id = :s", ['s' => $south['side']]);
        $held = array_filter($this->places(null, true), static fn(array $p): bool => $p['holder'] !== null);
        $this->assertSame(['0_1', '2_2', '3_2'], array_keys($held), 'its claim is dropped, north\'s stay');
        $this->assertNotContains('South', $this->page(null) . ' ' . json_encode(array_column($held, 'holder')));
        // and a dormant side still does: it is in play, only silent
        $this->db()->execute("UPDATE ord_sides SET status = 'dormant' WHERE side_id = :s", ['s' => $south['side']]);
        $this->assertSame('South', $this->places(null, true)['2_1']['holder']['name'] ?? null);
    }

    public function testAHookThatFailsLeavesTheMapAsIfNobodyHeldAnything(): void
    {
        $south = $this->claim()[1];
        $viewer = $this->game->mapSubject($south['user']);
        $log = (string)ini_set('error_log', '/dev/null');
        try {
            $this->owners()->answer(static function (): array {
                throw new \RuntimeException('the ruleset has a bug');
            });
            $this->assertSame([], array_filter($this->places($viewer), static fn(array $p): bool => $p['holder'] !== null));
            $this->assertNotContains('map-held', $this->page($viewer), 'the page still draws');
            $this->owners()->answer(static fn(): mixed => 'nonsense');   // not even an array: a TypeError of the hook's own return type
            $this->assertSame([], array_filter($this->places($viewer), static fn(array $p): bool => $p['holder'] !== null));
            $this->assertNotContains('map-held', $this->page($viewer));
            $this->owners()->answer(null);
        } finally {
            ini_set('error_log', $log);
        }
        $this->assertSame(['2_1', '2_2', '3_2'], array_keys(array_filter($this->places($viewer), static fn(array $p): bool => $p['holder'] !== null)),
            'and once it works again the holds are back');
    }

    // ------------------------------------------------------------------ the computer players

    public function testAComputerSeesWhoHoldsEachPlaceAndThePictureKeepsIt(): void
    {
        [$north, $south] = $this->claim();
        $view = $this->host()->computerView($south['user']);
        $places = $view['map']['places'];
        $this->assertSame($north['side'], $places['2_2']['owner']);
        $this->assertSame($south['side'], $places['2_1']['owner']);
        $this->assertNull($places['0_2']['owner'], 'no one holds it');
        $this->assertFalse(isset($places['0_1']), 'a place out of its sight and never seen is not in its view, so who holds it is not either');

        $picture = new Picture($view, $this->game->ruleset->unitTypes(), false);
        $this->assertSame(['2_1' => $south['side'], '2_2' => $north['side'], '3_2' => $north['side']], $picture->owners + []);
    }
}

/** A test ruleset whose sides claim places in their own values and whose hook says so, or answers what a test gives it. */
final class OwnerRules extends ConfigOrdersRuleset
{
    /** @var list<array{0:Board, 1:list<SideState>}> what the hook was asked */
    public array $asked = [];

    /** @var ?\Closure(Board, list<SideState>): mixed */
    private ?\Closure $answer = null;

    /** @param ?\Closure(Board, list<SideState>): mixed $answer */
    public function answer(?\Closure $answer): void
    {
        $this->answer = $answer;
    }

    public function placeOwners(Board $board, array $sides): array
    {
        $this->asked[] = [$board, $sides];
        if ($this->answer !== null) {
            return ($this->answer)($board, $sides);
        }
        $out = [];
        foreach ($sides as $side) {
            foreach ((array)($side->state['claims'] ?? []) as $place) {
                $out[(string)$place] = $side->sideId;
            }
        }
        return $out;
    }
}
