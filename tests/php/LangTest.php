<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Lang;

/** Player-facing text: engine wording, ruleset overrides, item names and number formatting. */
final class LangTest extends TestCase
{
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/rf_lang_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/hearthvale');
        file_put_contents(self::$dir . '/engine/en.php', "<?php return ['news.founded' => 'The realm of {empire} was founded.',"
            . " 'event.produced' => 'Made {amount} {target}.', 'error.cannot_build' => 'No {building}: {reason}.',"
            . " 'reason.max' => 'too many', 'greeting' => 'Hello',"
            . " 'error.wrong_unit' => '{unit} cannot go on the {action}: only {units} can.',"
            . " 'news.aid_received' => '{empire} sent you aid: {goods}.',"
            . " 'error.treaty_binding' => 'That treaty is binding until {until}; you cannot end it before then.'];");
        file_put_contents(self::$dir . '/hearthvale/en.php', "<?php return ['greeting' => 'Hail', 'name.plains' => 'Grasslands',"
            . " 'building.hall' => 'Great Hall'];");
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['engine', 'hearthvale'] as $d) {
            @unlink(self::$dir . "/$d/en.php");
            @rmdir(self::$dir . "/$d");
        }
        @rmdir(self::$dir);
    }

    public function testRulesetOverridesTheEngine(): void
    {
        $this->assertSame('Hail', (new Lang('hearthvale', 'en', self::$dir))->t('greeting'));
        $this->assertSame('Hello', (new Lang('other', 'en', self::$dir))->t('greeting'));
    }

    public function testParametersAreFilledIn(): void
    {
        $lang = new Lang('hearthvale', 'en', self::$dir);
        $this->assertSame('Made 1,500 Grasslands.', $lang->t('event.produced', ['amount' => 1500, 'target' => 'plains']));
        $this->assertSame('Made 2.50 Ore.', $lang->t('event.produced', ['amount' => 2.5, 'target' => 'ore']));
        $this->assertSame('The realm of iron_keep was founded.', $lang->t('news.founded', ['empire' => 'iron_keep']), 'names stay as typed');
        $this->assertSame('No Great Hall: too many.', $lang->t('error.cannot_build', ['building' => 'hall', 'reason' => 'max']));
        $this->assertSame('Made {amount} Gold.', $lang->t('event.produced', ['target' => 'gold']), 'a missing parameter stays visible');
        $this->assertSame('Spy cannot go on the Raid: only Soldier, Archer or Grasslands can.', $lang->t('error.wrong_unit',
            ['unit' => 'spy', 'action' => 'raid', 'units' => ['soldier', 'archer', 'plains']]), 'a list names each item');
        $this->assertSame('Spy cannot go on the Raid: only Soldier can.', $lang->t('error.wrong_unit',
            ['unit' => 'spy', 'action' => 'raid', 'units' => ['soldier']]));
        $this->assertSame('Kai sent you aid: 1,000 Gold, 5 Grasslands.', $lang->t('news.aid_received',
            ['empire' => 'Kai', 'goods' => ['gold' => 1000, 'plains' => 5]]), 'a map counts each item');
        $this->assertSame('That treaty is binding until 15 Jan 08:00 UTC; you cannot end it before then.',
            $lang->t('error.treaty_binding', ['until' => 1_800_000_000]), 'a time is a date');
    }

    public function testNamesAreJoinedWithAFinalAnd(): void
    {
        $lang = new Lang('hearthvale');
        $this->assertSame('', $lang->andList([]));
        $this->assertSame('North', $lang->andList(['North']));
        $this->assertSame('North and South', $lang->andList(['North', 'South']), 'two names take "and", no comma');
        $this->assertSame('North, South and East', $lang->andList(['North', 'South', 'East']), 'more take commas and a final "and"');
        $this->assertSame('North, South and East', (new Lang('other', 'en', self::$dir))->andList(['North', 'South', 'East']),
            'a language file without word.and still reads');
    }

    public function testUnknownKeysAndNames(): void
    {
        $lang = new Lang('hearthvale', 'en', self::$dir);
        $this->assertSame('error.nothing', $lang->t('error.nothing'));
        $this->assertSame('Food stores', $lang->name('food_stores'));
        $this->assertSame('Grasslands', $lang->name('plains', 'land_type'));
        $this->assertTrue($lang->has('greeting'));
        $this->assertFalse($lang->has('nothing'));
    }

    public function testADurationInASentenceIsWorkedOutInFull(): void
    {
        $lang = new Lang('hearthvale');
        $cases = [0 => 'under a minute', 59 => 'under a minute', 60 => '1 minute', 120 => '2 minutes', 5400 => '90 minutes',
            3600 => '1 hour', 6 * 3600 => '6 hours', 7199 => '119 minutes', 7260 => '2 hours', 24 * 3600 => '1 day',
            48 * 3600 => '2 days', 25 * 3600 => '25 hours', 90000 + 60 => '25 hours', 172800 + 3599 => '2 days',
            30 * 86400 => '30 days', 30 * 86400 - 1 => '29 days', 36 * 3600 => '36 hours', -5 => 'under a minute'];
        foreach ($cases as $seconds => $text) {
            $this->assertSame($text, $lang->duration($seconds), "$seconds seconds");
        }
        $this->assertSame('6 h', $lang->span(6 * 3600), 'the brief form is still there for tables');
        $this->assertSame('1 d', $lang->span(86400));
    }

    public function testTheShippedEngineFileCoversEveryRefusal(): void
    {
        $lang = new Lang('test');
        $src = '';
        foreach (glob(dirname(__DIR__, 2) . '/src/Engine/*.php') ?: [] as $f) {
            $src .= file_get_contents($f);
        }
        preg_match_all("/new GameError\\('([a-z_]+)'/", $src, $m);
        $this->assertTrue(count($m[1]) > 10, 'found the refusals');
        foreach (array_unique($m[1]) as $key) {
            $this->assertTrue($lang->has("error.$key"), "lang/engine/en.php lacks error.$key");
        }
        foreach (['explored', 'produced', 'taxes', 'upkeep', 'unpaid', 'fed', 'famine', 'population', 'decay', 'unrest_worse', 'unrest_better'] as $event) {
            $this->assertTrue($lang->has("event.$event"), "lang/engine/en.php lacks event.$event");
        }
        foreach (\RealmForge\Engine\Notices::EVENTS as $event) {
            $this->assertTrue($lang->has("news.$event"), "lang/engine/en.php lacks news.$event, a notice");
        }
    }
}
