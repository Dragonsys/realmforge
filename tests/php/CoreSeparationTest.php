<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Database;
use RealmForge\Core\GameFamilies;
use RealmForge\Core\GameFamily;
use RealmForge\Core\Rulesets;
use RealmForge\Engine\EmpireFamily;

require_once __DIR__ . '/RulesetPackagesTest.php';

/**
 * Phase 4b: the core serves every engine family, so it must not depend on any of them (docs/REALMFORGE_PLAN.md,
 * "Game families"). Families are found through config/families.php and each ruleset's `family`.
 */
final class CoreSeparationTest extends TestCase
{
    public function testTheCoreNamesNoFamily(): void
    {
        $dir = dirname(__DIR__, 2) . '/src/Core';
        $files = glob($dir . '/*.php') ?: [];
        $this->assertTrue($files !== [], 'src/Core has files');
        foreach ($files as $file) {
            $code = (string)file_get_contents($file);
            foreach (['Engine', 'Rulesets'] as $namespace) {
                $this->assertSame(0, preg_match('/RealmForge\\\\+' . $namespace . '\b/', $code),
                    basename($file) . " references RealmForge\\$namespace");
            }
        }
    }

    public function testFamiliesComeFromConfig(): void
    {
        $this->assertSame(['empire' => EmpireFamily::class, 'orders' => \RealmForge\Orders\OrdersFamily::class, 'saga' => \RealmForge\Saga\SagaFamily::class, 'traders' => \RealmForge\Traders\TradersFamily::class], GameFamilies::all());
        $family = GameFamilies::get('empire');
        $this->assertTrue($family instanceof EmpireFamily);
        $this->assertSame('empire', $family->key());
        $this->assertThrows(\RuntimeException::class, fn() => GameFamilies::get('gladiators'));
    }

    public function testEveryRulesetNamesItsFamily(): void
    {
        $expected = ['brackenmoor' => 'saga', 'emberwake' => 'traders', 'hearthvale' => 'empire', 'reedmere' => 'orders'];
        $this->assertSame(array_keys($expected), array_keys(Rulesets::all()), 'the demos the engine ships');
        foreach (Rulesets::all() as $key => $config) {
            $this->assertSame($expected[$key], $config['family'], "$key's family");
            $this->assertSame($expected[$key], Rulesets::family($key));
            $this->assertTrue(GameFamilies::forRuleset($config) instanceof GameFamily);
        }
        $this->assertSame('empire', Rulesets::family('test'));
        $this->assertSame('empire', EmpireFamily::ruleset('test')->family());
    }

    public function testARulesetWithoutAFamilyIsAnEmpire(): void
    {
        $dir = RulesetPackagesTest::package('plain', ['family' => null], ['turn_model' => 'DailyTurns']);
        try {
            $this->assertSame(Rulesets::DEFAULT_FAMILY, Rulesets::load('plain', $dir)['family']);
            $this->assertNull(EmpireFamily::playable('plain', $dir), 'an identity-only ruleset is not playable yet');
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testARulesetWithoutTemplatesHasNoViewFolder(): void
    {
        $this->assertNull((new EmpireFamily())->viewDir('hearthvale'), 'hearthvale uses the engine\'s templates');
        $this->assertNull((new EmpireFamily())->viewDir('test'));
    }
}
