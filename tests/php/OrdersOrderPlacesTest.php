<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\OrdersPagesController;
use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Rulesets;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Orders\BoardView;
use RealmForge\Orders\Computer\OrdersHost;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

require_once __DIR__ . '/OrdersGameCase.php';

/**
 * The places an order of the ruleset's own may name, narrowed by its optional `orderPlaces()` hook
 * (docs/ORDERS_PLAN.md#narrowing-the-places-an-order-may-name): the orders page offers only those places, a computer player's view carries
 * them, and a ruleset that leaves the hook alone is offered every place of the map as before. The page is drawn in-process, signed in through
 * a CLI session.
 *
 * The board is the one of OrdersGameCase (4 by 3 places): north has footmen on `0_0` and `3_0`, a tower on `2_0` and a ship on `1_1`; south a
 * footman on `3_1` and a tower on `1_2`. `recall` may name any place of the map, and `muster` is a side's own order that has to name one.
 */
final class OrdersOrderPlacesTest extends OrdersGameCase
{
    private ?NarrowedPlaces $rules = null;
    private bool $plain = false;

    protected function ruleset(array $config): OrdersRulesetInterface
    {
        return $this->plain ? new ConfigOrdersRuleset($config) : $this->rules = new NarrowedPlaces($config);
    }

    public function setUp(): void
    {
        $this->plain = false;
        $_SESSION = [];
        $_POST = [];
        parent::setUp();
    }

    private function narrow(): NarrowedPlaces
    {
        return $this->rules ?? throw new \LogicException('The test game has no narrowing rules');
    }

    /** The side's homes: the places its units stand on. @return list<string> */
    private static function homes(BoardView $board): array
    {
        return array_values(array_unique(array_column($board->own, 'place')));
    }

    /** The test ruleset with a second order that may name any place, `scout`, which the hook never narrows. */
    private function withScout(): void
    {
        $orders = Rulesets::load('orderstest')['orders'];
        $orders['extra'][] = ['type' => 'scout', 'place' => 'any'];
        $this->start(['orders' => $orders]);
    }

    private function controller(int $user): OrdersPagesController
    {
        $session = new Session();
        $auth = new PlayerAuth($session, $this->game->players);
        $auth->signIn($user);
        $csrf = new Csrf($session);
        $lang = new Lang('orderstest');
        $_POST = ['csrf_token' => $csrf->token()];
        $view = new View(['config' => static::$config, 'csrf' => $csrf, 'ruleset' => Rulesets::load('orderstest'), 'gameName' => 'Test',
            'admin' => false, 'lang' => $lang, 'player' => null, 'gameOpen' => true, 'announcements' => [], 'moduleLinks' => [], 'adminLinks' => []]);
        return new OrdersPagesController($view, $this->game, $auth, $csrf, $session, $lang);
    }

    /** The player's orders page as the controller draws it. */
    private function pages(int $user): string
    {
        $page = $this->controller($user)->show();
        $_POST = [];
        return $page;
    }

    /**
     * Post an order from the unit's form, then draw the page that follows it, as a browser does.
     * @param array<string,mixed> $form
     */
    private function order(int $user, int $unit, array $form): string
    {
        $controller = $this->controller($user);
        $_POST += ['unit' => (string)$unit] + $form;
        $controller->order();
        $_POST = [];
        return $controller->show();
    }

    /** One unit's form out of the page. */
    private static function formOf(string $page, int $unit): string
    {
        $form = substr($page, (int)strpos($page, 'name="unit" value="' . $unit . '"'));
        return substr($form, 0, (int)strpos($form, '</form>'));
    }

    /**
     * The places a select offers, in the order shown, without the empty choice.
     * @param string $select an attribute that finds it, such as `name="place_any_recall"`
     * @return list<string>
     */
    private static function offered(string $html, string $select): array
    {
        $at = (int)strpos($html, $select);
        $list = substr($html, $at, (int)strpos($html, '</select>', $at) - $at);
        preg_match_all('/<option value="([^"]+)"/', $list, $m);
        return $m[1];
    }

    // ------------------------------------------------------------------ the hook's default

    public function testARulesetThatLeavesTheHookAloneOffersEveryPlace(): void
    {
        $this->plain = true;
        $this->start();
        $north = $this->join('north');
        $this->join('south');

        $this->assertNull($this->game->ruleset->orderPlaces(new BoardView(), 'recall'), 'the default answer is every place');
        $this->assertSame([], $this->game->orderPlaces($this->round, $north['side']), 'so nothing is narrowed');

        $page = $this->pages($north['user']);
        $form = self::formOf($page, $north['units'][0]);
        $every = ['0_0', '0_1', '0_2', '1_0', '1_1', '1_2', '2_0', '2_1', '2_2', '3_0', '3_1', '3_2'];
        $places = self::offered($form, 'name="place_any"');
        sort($places);
        $this->assertSame($every, $places, 'a unit\'s order that may name any place lists the whole map');
        $this->assertContains('<option value="recall" data-fields="place_any fallback" >Recall</option>', $form);
        $this->assertNotContains('place_any_recall', $page);
        $this->assertSame(12, count(self::offered($page, 'id="side_muster_place"')), 'and so does an order the side gives as a whole');
    }

    // ------------------------------------------------------------------ the page

    public function testANarrowedListIsTheOneThePageOffers(): void
    {
        $this->narrow()->answers = [
            'recall' => static fn(BoardView $b): array => self::homes($b),
            'muster' => static fn(): array => ['3_2', '2_2'],
        ];
        $north = $this->join('north');
        $south = $this->join('south');

        $page = $this->pages($north['user']);
        foreach ([$north['units'][0], $north['units'][2]] as $unit) {
            $form = self::formOf($page, $unit);
            $homes = self::offered($form, 'name="place_any_recall"');
            sort($homes);
            $this->assertSame(['0_0', '1_1', '2_0', '3_0'], $homes, 'a unit\'s recall names one of the side\'s own homes, not all twelve places');
            $this->assertContains('<option value="recall" data-fields="place_any_recall fallback" >Recall</option>', self::formOf($page, $north['units'][0]));
            $this->assertContains('data-field="place_any_recall"', $form);
            $this->assertNotContains('name="place_any"', $form, 'the list that names every place is not drawn when no order needs it');
        }
        $muster = self::offered($page, 'id="side_muster_place"');
        sort($muster);
        $this->assertSame(['2_2', '3_2'], $muster, 'an order the side gives as a whole lists the places the hook gave');

        // the hook is asked with the side's own view of the board, for each order type that may name any place
        $asked = [];
        foreach ($this->narrow()->asked as [$type, $board]) {
            $asked[$type] = $board;
        }
        $this->assertSame(['recall', 'muster'], array_keys($asked));
        $this->assertSame([$north['side'], 'north'], [$asked['recall']->side, $asked['recall']->seat]);
        $this->assertSame(['footman', 'footman', 'tower', 'ship'], array_column($asked['recall']->own, 'type'), 'the side\'s units and no one else\'s');
        $this->assertSame(12, count($asked['recall']->terrain));

        // each side is offered its own
        $southForm = self::formOf($this->pages($south['user']), $south['units'][0]);
        $homes = self::offered($southForm, 'name="place_any_recall"');
        sort($homes);
        $this->assertSame(['1_2', '3_1'], $homes);
    }

    public function testTheOrderIsSavedFromTheNarrowedListAndStillChecked(): void
    {
        $this->narrow()->answers = ['recall' => static fn(BoardView $b): array => self::homes($b)];
        $north = $this->join('north');
        $this->join('south');
        $unit = $north['units'][0];

        $page = $this->order($north['user'], $unit, ['type' => 'recall', 'place_any_recall' => '2_0']);
        $this->assertContains('Order saved.', $page);
        $row = $this->db()->fetchOne('SELECT type, place FROM ord_orders WHERE unit_id = :u', ['u' => $unit]);
        $this->assertSame(['recall', '2_0'], [$row['type'] ?? null, $row['place'] ?? null], 'the list that is named for the order is the one read');
        $this->assertContains('<option value="2_0" selected>', self::formOf($page, $unit), 'and it stays chosen');

        $page = $this->order($north['user'], $unit, ['type' => 'recall', 'place_any_recall' => '9_9']);
        $this->assertContains('is not a place this order can name.', $page, 'the engine still refuses a place that is not on the map');
        $this->assertSame('2_0', $this->db()->fetchValue('SELECT place FROM ord_orders WHERE unit_id = :u', ['u' => $unit]), 'and changes nothing');
        $this->assertContains('This order needs a place.', $this->order($north['user'], $unit, ['type' => 'recall', 'place_any_recall' => '']));
    }

    public function testOnlyTheTypesTheHookNarrowsGetAListOfTheirOwn(): void
    {
        $this->withScout();
        $this->narrow()->answers = ['recall' => static fn(BoardView $b): array => self::homes($b)];
        $north = $this->join('north');
        $this->join('south');
        $unit = $north['units'][0];

        $form = self::formOf($this->pages($north['user']), $unit);
        $this->assertContains('<option value="recall" data-fields="place_any_recall fallback" >Recall</option>', $form);
        $this->assertContains('<option value="scout" data-fields="place_any fallback" >Scout</option>', $form, 'a type the hook leaves alone shares the full list');
        $this->assertSame(12, count(self::offered($form, 'name="place_any"')));
        $this->assertSame(4, count(self::offered($form, 'name="place_any_recall"')));

        $this->order($north['user'], $unit, ['type' => 'scout', 'place_any' => '3_2', 'place_any_recall' => '2_0']);
        $row = $this->db()->fetchOne('SELECT type, place FROM ord_orders WHERE unit_id = :u', ['u' => $unit]);
        $this->assertSame(['scout', '3_2'], [$row['type'] ?? null, $row['place'] ?? null], 'each type reads the list that is for it');
    }

    public function testAnOrderWithNowhereToGoIsLeftOffThePage(): void
    {
        $this->narrow()->answers = ['recall' => static fn(): array => [], 'muster' => static fn(): array => []];
        $north = $this->join('north');
        $this->join('south');

        $page = $this->pages($north['user']);
        $form = self::formOf($page, $north['units'][0]);
        $this->assertNotContains('value="recall"', $form, 'a unit\'s order that needs a place is not offered with none to name');
        $this->assertNotContains('place_any', $form);
        $this->assertContains('value="rally"', $form, 'the other orders are');
        $this->assertContains('value="disband"', $form);
        $this->assertNotContains('value="muster"', $page, 'nor is the side\'s, which has to name one');
        $this->assertNotContains('/orders/side-order', $page, 'and with nothing else of the side\'s to give, neither is its form');
    }

    // ------------------------------------------------------------------ the answer is checked

    public function testAnAnswerThatIsNotAListOfPlacesIsCheckedBeforeItIsUsed(): void
    {
        $north = $this->join('north');
        $this->join('south');
        $log = (string)ini_set('error_log', '/dev/null');
        try {
            // keys that are not places of the map, and repeats, are dropped
            $this->narrow()->answers = ['recall' => static fn(): array => ['0_0', '9_9', '0_0', 7, null, '3_2']];
            $this->assertSame(['recall' => ['0_0', '3_2']], $this->game->orderPlaces($this->round, $north['side']));

            // a hook that throws, or answers with something that is not a list, is as good as no answer
            $this->narrow()->answers = ['recall' => static function (): array {
                throw new \RuntimeException('the ruleset has a bug');
            }];
            $this->assertSame([], $this->game->orderPlaces($this->round, $north['side']));
            $this->narrow()->answers = ['recall' => static fn(): mixed => 'nonsense'];
            $this->assertSame([], $this->game->orderPlaces($this->round, $north['side']));
            $this->assertSame(12, count(self::offered(self::formOf($this->pages($north['user']), $north['units'][0]), 'name="place_any"')),
                'the page still draws, with every place');
        } finally {
            ini_set('error_log', $log);
        }
    }

    // ------------------------------------------------------------------ the computer players

    public function testAComputerPlayersViewCarriesTheNarrowedLists(): void
    {
        $this->narrow()->answers = [
            'recall' => static fn(BoardView $b): array => self::homes($b),
            'muster' => static fn(): array => ['2_2', '3_2'],
        ];
        $north = $this->join('north');
        $south = $this->join('south');
        $host = new OrdersHost($this->game, new Lang('orderstest'), new SeededRandom(1));

        $this->assertSame(['recall' => ['0_0', '3_0', '2_0', '1_1'], 'muster' => ['2_2', '3_2']], $host->computerView($north['user'])['order_places']);
        $this->assertSame(['recall' => ['3_1', '1_2'], 'muster' => ['2_2', '3_2']], $host->computerView($south['user'])['order_places'], 'each side\'s own');

        $this->plain = true;
        $this->start();
        $north = $this->join('north');
        $this->assertSame([], (new OrdersHost($this->game, new Lang('orderstest'), new SeededRandom(1)))->computerView($north['user'])['order_places'],
            'and none for a ruleset that leaves the hook alone');
    }
}

/** A test ruleset whose hook answers what a test gives it for each order type (null for a type with no answer: every place). */
final class NarrowedPlaces extends ConfigOrdersRuleset
{
    /** @var array<string,\Closure(BoardView): mixed> */
    public array $answers = [];

    /** @var list<array{0:string, 1:BoardView}> what the hook was asked */
    public array $asked = [];

    public function orderPlaces(BoardView $board, string $type): ?array
    {
        $this->asked[] = [$type, $board];
        $answer = $this->answers[$type] ?? null;
        return $answer === null ? null : $answer($board);
    }
}
