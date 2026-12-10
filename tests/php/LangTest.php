<?php

declare(strict_types=1);

namespace Realmforge\Tests;

use Realmforge\Core\Lang;

/** Player-facing text: engine wording, ruleset overrides, item names and number formatting. */
final class LangTest extends TestCase
{
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/rf_lang_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/demo');
        file_put_contents(self::$dir . '/engine/en.php', "<?php return ['news.founded' => 'The realm of {empire} was founded.',"
            . " 'event.produced' => 'Made {amount} {target}.', 'error.cannot_build' => 'No {building}: {reason}.',"
            . " 'reason.max' => 'too many', 'greeting' => 'Hello'];");
        file_put_contents(self::$dir . '/demo/en.php', "<?php return ['greeting' => 'Hail', 'name.plains' => 'Grasslands',"
            . " 'building.hall' => 'Great Hall'];");
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['engine', 'demo'] as $d) {
            @unlink(self::$dir . "/$d/en.php");
            @rmdir(self::$dir . "/$d");
        }
        @rmdir(self::$dir);
    }

    public function testRulesetOverridesTheEngine(): void
    {
        $this->assertSame('Hail', (new Lang('demo', 'en', self::$dir))->t('greeting'));
        $this->assertSame('Hello', (new Lang('other', 'en', self::$dir))->t('greeting'));
    }

    public function testParametersAreFilledIn(): void
    {
        $lang = new Lang('demo', 'en', self::$dir);
        $this->assertSame('Made 1,500 Grasslands.', $lang->t('event.produced', ['amount' => 1500, 'target' => 'plains']));
        $this->assertSame('Made 2.50 Ore.', $lang->t('event.produced', ['amount' => 2.5, 'target' => 'ore']));
        $this->assertSame('The realm of iron_keep was founded.', $lang->t('news.founded', ['empire' => 'iron_keep']), 'names stay as typed');
        $this->assertSame('No Great Hall: too many.', $lang->t('error.cannot_build', ['building' => 'hall', 'reason' => 'max']));
        $this->assertSame('Made {amount} Gold.', $lang->t('event.produced', ['target' => 'gold']), 'a missing parameter stays visible');
    }

    public function testUnknownKeysAndNames(): void
    {
        $lang = new Lang('demo', 'en', self::$dir);
        $this->assertSame('error.nothing', $lang->t('error.nothing'));
        $this->assertSame('Food stores', $lang->name('food_stores'));
        $this->assertSame('Grasslands', $lang->name('plains', 'land_type'));
        $this->assertTrue($lang->has('greeting'));
        $this->assertFalse($lang->has('nothing'));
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
    }
}
