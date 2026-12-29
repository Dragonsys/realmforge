<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Lang;
use RealmForge\Orders\OrderWords;

/**
 * A unit's order in words always ends in one full stop (#358): the ruleset's own orders that take no place used to come out as the bare
 * name of the order, and a name that already ends in a stop is not given a second. No database needed.
 */
final class OrdersOrderWordsTest extends TestCase
{
    private const PLACES = ['1_0' => 'Marchgate', '2_0' => 'Hillfort'];

    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/rf_orderwords_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/stops');
        copy(dirname(__DIR__, 2) . '/lang/engine/en.php', self::$dir . '/engine/en.php');
        file_put_contents(self::$dir . '/stops/en.php', "<?php return ['order.drill' => 'Drill hard.'];");
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['engine/en.php', 'stops/en.php'] as $file) {
            @unlink(self::$dir . "/$file");
        }
        @rmdir(self::$dir . '/engine');
        @rmdir(self::$dir . '/stops');
        @rmdir(self::$dir);
    }

    private function words(string $ruleset = 'stops'): OrderWords
    {
        return new OrderWords(new Lang($ruleset, 'en', self::$dir, 'orders'));
    }

    public function testAnOrderThatNamesNoPlaceEndsInAFullStop(): void
    {
        $words = $this->words();
        $this->assertSame('Disband.', $words->summary(['type' => 'disband'], self::PLACES));
        $this->assertSame('Raise a banner.', $words->summary(['type' => 'raise_a_banner'], self::PLACES));
        $this->assertSame('Disband.', $words->summary(['type' => 'disband', 'to' => null], self::PLACES));
    }

    public function testOtherOrdersKeepTheirOneFullStop(): void
    {
        $words = $this->words();
        $this->assertSame('Hold.', $words->summary(['type' => 'hold'], self::PLACES));
        $this->assertSame('Move to Marchgate.', $words->summary(['type' => 'move', 'to' => '1_0'], self::PLACES));
        $this->assertSame('Rally at Hillfort.', $words->summary(['type' => 'rally', 'to' => '2_0'], self::PLACES));
        $this->assertSame('Support the unit that holds Hillfort.', $words->summary(['type' => 'support', 'at' => '2_0'], self::PLACES));
    }

    public function testAStopThatTheNameBringsIsNotDoubled(): void
    {
        $this->assertSame('Drill hard.', $this->words()->summary(['type' => 'drill'], self::PLACES));
    }

    public function testAFallBackListFollowsAFullStop(): void
    {
        $words = $this->words();
        $this->assertSame('Disband. If pushed out, fall back to Marchgate.', $words->summary(['type' => 'disband', 'retreat' => ['1_0']], self::PLACES));
        $this->assertSame('Move to Hillfort. If pushed out, fall back to Marchgate, Hillfort.',
            $words->summary(['type' => 'move', 'to' => '2_0', 'retreat' => ['1_0', '2_0']], self::PLACES));
    }

    public function testTheCountOfOrderedUnitsAgreesWithItsVerb(): void
    {
        $lang = new Lang('stops', 'en', self::$dir, 'orders');
        $this->assertSame('1 of 4 units has an order. A unit with none holds its place.', $lang->t('orders.ordered_one', ['ordered' => 1, 'units' => 4]));
        $this->assertSame('2 of 4 units have an order. A unit with none holds its place.', $lang->t('orders.ordered', ['ordered' => 2, 'units' => 4]));
        $this->assertSame('Place (anywhere on the map)', $lang->t('orders.place_any'));
    }
}
