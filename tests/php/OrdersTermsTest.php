<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Lang;

/**
 * An Orders game's pages say what the ruleset calls a side where the core says "empire" (#349): the family's term fallbacks in
 * lang/family/orders.php, a ruleset's own `term.empire` over them, and the Empire family left as it was. No database needed.
 */
final class OrdersTermsTest extends TestCase
{
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/rf_orderterms_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/family');
        foreach (['wardens', 'realm', 'plain'] as $key) {
            mkdir(self::$dir . "/$key");
        }
        $root = dirname(__DIR__, 2) . '/lang';
        copy("$root/engine/en.php", self::$dir . '/engine/en.php');
        copy("$root/family/orders.php", self::$dir . '/family/orders.php');
        // a game whose sides are orders of knights, so the article reads "an order"
        file_put_contents(self::$dir . '/wardens/en.php', "<?php return ['term.side' => 'order', 'term.sides' => 'orders', 'ranking.score' => 'Renown'];");
        // a game that sets the empire term itself, and keeps it
        file_put_contents(self::$dir . '/realm/en.php', "<?php return ['term.side' => 'house', 'term.sides' => 'houses',"
            . " 'term.empire' => 'realm', 'term.empires' => 'realms'];");
        file_put_contents(self::$dir . '/plain/en.php', '<?php return [];');
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['engine/en.php', 'family/orders.php', 'wardens/en.php', 'realm/en.php', 'plain/en.php'] as $file) {
            @unlink(self::$dir . "/$file");
        }
        foreach (['engine', 'family', 'wardens', 'realm', 'plain'] as $d) {
            @rmdir(self::$dir . "/$d");
        }
        @rmdir(self::$dir);
    }

    public function testAnOrdersGameSaysSideWhereTheCoreSaysEmpire(): void
    {
        $lang = new Lang('wardens', 'en', self::$dir, 'orders');
        $this->assertSame(['order', 'Order', 'an order', 'orders', 'Orders'],
            [$lang->term('empire'), $lang->term('empire', true), $lang->aTerm('empire'), $lang->term('empires'), $lang->term('empires', true)]);
        $this->assertSame('You have no order in this round yet.', $lang->t('error.no_empire'));
        $this->assertSame('You already have an order in this round.', $lang->t('error.has_empire'));
        $this->assertSame('An order name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes.', $lang->t('error.bad_empire_name'));
        $this->assertSame(['Order', 'My order', 'Found your order'], array_map($lang->page(...), ['empire', 'my_empire', 'found']));
        $this->assertSame('Top orders', $lang->t('hall.empire'));
        $this->assertSame('1 order', $lang->counted(1, 'empire'));
        $this->assertSame('3 orders', $lang->counted(3, 'empire'));
    }

    public function testARulesetThatSetsTheEmpireTermKeepsIt(): void
    {
        $lang = new Lang('realm', 'en', self::$dir, 'orders');
        $this->assertSame(['realm', 'Realm', 'a realm', 'realms'],
            [$lang->term('empire'), $lang->term('empire', true), $lang->aTerm('empire'), $lang->term('empires')]);
        $this->assertSame('house', $lang->term('side'), 'the side term is still its own');
        $this->assertSame('You have no realm in this round yet.', $lang->t('error.no_empire'));
    }

    public function testTheEmpireFamilyIsUnchanged(): void
    {
        $lang = new Lang('plain', 'en', self::$dir, 'empire');
        $this->assertSame(['empire', 'Empire', 'an empire', 'empires'],
            [$lang->term('empire'), $lang->term('empire', true), $lang->aTerm('empire'), $lang->term('empires')]);
        $this->assertSame('You have no empire in this round yet.', $lang->t('error.no_empire'));
        $this->assertSame('side', $lang->term('side'));
        // the shipped Empire games read as they always did
        $this->assertSame('realm', (new Lang('hearthvale'))->term('empire'));
        $this->assertSame('empire', (new Lang('test'))->term('empire'));
    }

    public function testTheShippedOrdersGamesLookTheirFamilyUp(): void
    {
        $reedmere = new Lang('reedmere');
        $this->assertSame(['house', 'House', 'a house', 'houses'],
            [$reedmere->term('empire'), $reedmere->term('empire', true), $reedmere->aTerm('empire'), $reedmere->term('empires')]);
        $test = new Lang('orderstest');
        $this->assertSame(['side', 'Side', 'a side', 'sides'],
            [$test->term('empire'), $test->term('empire', true), $test->aTerm('empire'), $test->term('empires')]);
    }

    public function testTheOrdersLinesNameASideInTheRulesetsOwnWord(): void
    {
        $reedmere = new Lang('reedmere');
        $this->assertSame('You do not have a house in this round.', $reedmere->t('orders.no_side'));
        $this->assertSame('About your house', $reedmere->t('reports.news'));
        $this->assertSame('Your house has no report for that turn.', $reedmere->t('reports.missing'));
        $this->assertSame('the round is not taking new houses', $reedmere->t('why.over'));
        $this->assertSame('Your house has 30 points and stands in place 1.', $reedmere->t('report.standing', ['score' => 30, 'rank' => 1]));
    }

    /** @param array<string,list<array<string,mixed>>> $fame */
    private function renderFame(array $fame, Lang $lang, ?Lang $fameLang = null): string
    {
        $show = static function () use ($fame, $lang, $fameLang): void {
            include dirname(__DIR__, 2) . '/src/Views/partials/fame.php';
        };
        ob_start();
        try {
            $show();
        } finally {
            $out = (string)ob_get_clean();
        }
        return $out;
    }

    public function testTheHallOfFameHeadsAnOrdersRoundInTheRulesetsWords(): void
    {
        $fame = ['side' => [['rank' => 1, 'name' => 'Ash', 'player' => 'ann', 'value' => 30, 'details' => []]]];
        $wardens = $this->renderFame($fame, new Lang('wardens', 'en', self::$dir, 'orders'));
        $this->assertContains('<h3>Top orders</h3>', $wardens, 'the list is headed with the ruleset\'s plural side');
        $this->assertContains('<th class="num">Renown</th>', $wardens, 'and its score column has the Rankings page\'s name');
        $this->assertNotContains('Score', $wardens);
        $this->assertNotContains('Top sides', $wardens);
        $house = $this->renderFame($fame, new Lang('reedmere'));
        $this->assertContains('<h3>Top houses</h3>', $house);
        $this->assertContains('<th class="num">Score</th>', $house, 'a ruleset that names no score keeps the engine\'s word');
        $plain = $this->renderFame($fame, new Lang('plain', 'en', self::$dir, 'orders'));
        $this->assertContains('<h3>Top sides</h3>', $plain, 'the engine\'s word when the ruleset names none');
    }

    public function testARoundIsWordedInTheRulesetItWasPlayedWith(): void
    {
        $fame = ['side' => [['rank' => 1, 'name' => 'Ash', 'player' => null, 'value' => 30, 'details' => []]]];
        $running = new Lang('plain', 'en', self::$dir, 'empire');
        $past = $this->renderFame($fame, $running, new Lang('wardens', 'en', self::$dir, 'orders'));
        $this->assertContains('<h3>Top orders</h3>', $past, 'an Orders round on a server that now runs an Empire game');
        $this->assertContains('Renown', $past);
    }

    public function testTheEmpireHallOfFameReadsAsItAlwaysDid(): void
    {
        $fame = [
            'winner' => [['rank' => 1, 'name' => 'Malland', 'player' => 'mal', 'value' => 500, 'details' => []]],
            'empire' => [['rank' => 1, 'name' => 'Malland', 'player' => 'mal', 'value' => 500, 'details' => []]],
            'alliance' => [['rank' => 1, 'name' => 'Pact', 'player' => null, 'value' => 500, 'details' => []]],
        ];
        $html = $this->renderFame($fame, new Lang('plain', 'en', self::$dir, 'empire'));
        foreach (['<h3>Winner</h3>', '<h3>Top empires</h3>', '<h3>Top alliances</h3>'] as $heading) {
            $this->assertContains($heading, $html);
        }
        $this->assertSame(3, substr_count($html, '<th class="num">Score</th>'));
        $this->assertContains('<h3>Top realms</h3>', $this->renderFame(['empire' => $fame['empire']], new Lang('hearthvale')), 'a game that renames its empires still does');
    }

    public function testTheAdminsRoundBoxSaysWhatEachFamilyClears(): void
    {
        $orders = new Lang('wardens', 'en', self::$dir, 'orders');
        $this->assertSame(
            'Ending a round keeps its final standings and Hall of Fame. Every order of the round goes, with its units, orders and reports, and so does the map, for the next round.',
            $orders->t('family.orders.round_clears')
        );
        $this->assertSame(
            'Ending a round keeps its final standings and Hall of Fame, and clears every empire, alliance and market for the next round.',
            (new Lang('plain', 'en', self::$dir, 'empire'))->t('family.empire.round_clears')
        );
        // the admin pages' word for a player's place: the ruleset's side in an Orders game, the plain "empire" in an Empire game
        $this->assertSame(['order', 'orders'], [$orders->thing('orders'), $orders->thing('orders', true)]);
        $hearthvale = new Lang('hearthvale');
        $this->assertSame(['empire', 'empires'], [$hearthvale->thing('empire'), $hearthvale->thing('empire', true)], 'a game that renames its empires keeps this wording');
        $this->assertSame(['realm', 'realms'], [$hearthvale->thing(null), $hearthvale->thing('gladiators', true)], 'a family with no line reads the empire term');
        $this->assertSame(['character', 'characters'], [$hearthvale->thing('saga'), $hearthvale->thing('saga', true)], 'Saga names its players\' place a character');
    }

    public function testAComputerPlayerIsCalledByTheRulesetsSideWord(): void
    {
        $call = static function (string $thing, Lang $lang): string {
            $controller = (new \ReflectionClass(\RealmForge\Controllers\AdminComputerController::class))->newInstanceWithoutConstructor();
            foreach (['thing' => $thing, 'lang' => $lang] as $name => $value) {
                $property = new \ReflectionProperty(\RealmForge\Controllers\AdminComputerController::class, $name);
                $property->setValue($controller, $value);
            }
            return (new \ReflectionMethod($controller, 'word'))->invoke($controller);
        };
        $this->assertSame('house', $call('side', new Lang('reedmere')));
        $this->assertSame('order', $call('side', new Lang('wardens', 'en', self::$dir, 'orders')));
        $this->assertSame('empire', $call('empire', new Lang('hearthvale')), 'an Empire game keeps its wording');
    }

    public function testAFallbackThatLoopsStopsInsteadOfRunningAway(): void
    {
        $dir = self::$dir . '/loop';
        mkdir("$dir/family", 0777, true);
        mkdir("$dir/engine");
        mkdir("$dir/odd");
        file_put_contents("$dir/engine/en.php", "<?php return ['term.empire' => 'empire', 'term.side' => 'side'];");
        file_put_contents("$dir/family/orders.php", "<?php return ['term.empire' => 'term.side', 'term.side' => 'term.empire'];");
        file_put_contents("$dir/odd/en.php", '<?php return [];');
        try {
            $lang = new Lang('odd', 'en', $dir, 'orders');
            $this->assertSame('string', gettype($lang->term('empire')));
        } finally {
            foreach (['family/orders.php', 'engine/en.php', 'odd/en.php'] as $file) {
                @unlink("$dir/$file");
            }
            foreach (['family', 'engine', 'odd'] as $d) {
                @rmdir("$dir/$d");
            }
            @rmdir($dir);
        }
    }
}
