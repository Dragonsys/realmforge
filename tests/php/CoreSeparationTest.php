<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Database;
use RealmForge\Core\GameFamilies;
use RealmForge\Core\GameFamily;
use RealmForge\Core\Rulesets;
use RealmForge\Engine\EmpireFamily;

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
        $this->assertSame(['empire' => EmpireFamily::class], GameFamilies::all());
        $family = GameFamilies::get('empire');
        $this->assertTrue($family instanceof EmpireFamily);
        $this->assertSame('empire', $family->key());
        $this->assertThrows(\RuntimeException::class, fn() => GameFamilies::get('saga'));
    }

    public function testEveryRulesetNamesItsFamily(): void
    {
        foreach (Rulesets::all() as $key => $config) {
            $this->assertSame('empire', $config['family'], "$key's family");
            $this->assertSame('empire', Rulesets::family($key));
            $this->assertTrue(GameFamilies::forRuleset($config) instanceof GameFamily);
        }
        $this->assertSame('empire', Rulesets::family('test'));
        $this->assertSame('empire', EmpireFamily::ruleset('test')->family());
    }

    public function testARulesetWithoutAFamilyIsAnEmpire(): void
    {
        $dir = sys_get_temp_dir() . '/rf_rulesets_' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/plain.php', "<?php return ['key' => 'plain', 'name' => 'Plain'];\n");
        try {
            $this->assertSame(Rulesets::DEFAULT_FAMILY, Rulesets::load('plain', $dir)['family']);
        } finally {
            unlink($dir . '/plain.php');
            rmdir($dir);
        }
    }

    public function testAnIdentityOnlyRulesetStartsNoGame(): void
    {
        $db = new Database(['database' => []]);
        $this->assertNull((new EmpireFamily())->start($db, Rulesets::load('corner'), []));
        $this->assertNull((new EmpireFamily())->viewDir('corner'), 'corner has no own templates yet');
    }
}
