<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Rulesets;

/**
 * What the admin dashboard's family switch offers (Rulesets::switchable()): the packages of every family, and the made-up test
 * ruleset only for a family that has none.
 */
final class RulesetFamiliesTest extends TestCase
{
    public function testEveryFamilyIsListedWithItsOfferedRulesets(): void
    {
        $families = Rulesets::switchable();
        $this->assertSame(['empire', 'orders', 'saga', 'traders'], array_keys($families), 'every family the engine ships, in the order of config/families.php');
        $this->assertTrue(isset($families['empire']['hearthvale']), 'the demo ships with the engine');
        $this->assertSame('Hearthvale', $families['empire']['hearthvale']['name']);
    }

    public function testAFamilyWithoutAPackageOffersItsTestRulesetAndSaysSo(): void
    {
        $none = sys_get_temp_dir() . '/rf_rulesets_' . bin2hex(random_bytes(4));
        mkdir($none);
        try {
            $orders = Rulesets::switchable($none)['orders'];
        } finally {
            rmdir($none);
            Rulesets::forget();
        }
        $this->assertSame(['orderstest'], array_keys($orders), 'no Orders package is installed in that folder, so the made-up one is offered');
        $this->assertTrue($orders['orderstest']['test'], 'and it is marked as a test ruleset');
        $this->assertSame('orders', $orders['orderstest']['family']);
        $this->assertSame('Orders Test', $orders['orderstest']['name']);
    }

    public function testOrdersShipsItsDemoSoItsTestRulesetIsNotOffered(): void
    {
        $orders = Rulesets::switchable()['orders'];
        $this->assertSame(['reedmere'], array_keys($orders), 'Reedmere ships with the engine, so the made-up test ruleset stays out');
        $this->assertFalse(isset($orders['reedmere']['test']));
        $this->assertSame('Reedmere', $orders['reedmere']['name']);
    }

    public function testSagaShipsItsDemoSoItsTestRulesetIsNotOffered(): void
    {
        $saga = Rulesets::switchable()['saga'];
        $this->assertSame(['brackenmoor'], array_keys($saga), 'Brackenmoor ships with the engine, so the made-up test ruleset stays out');
        $this->assertFalse(isset($saga['brackenmoor']['test']));
        $this->assertSame('Brackenmoor', $saga['brackenmoor']['name']);

        $none = sys_get_temp_dir() . '/rf_rulesets_' . bin2hex(random_bytes(4));
        mkdir($none);
        try {
            $bare = Rulesets::switchable($none)['saga'];
        } finally {
            rmdir($none);
            Rulesets::forget();
        }
        $this->assertSame(['sagatest'], array_keys($bare), 'with no Saga package installed in the folder, the made-up one is offered');
        $this->assertTrue($bare['sagatest']['test']);
    }

    public function testTradersShipsItsDemoSoItsTestRulesetIsNotOffered(): void
    {
        $traders = Rulesets::switchable()['traders'];
        $this->assertSame(['emberwake'], array_keys($traders), 'Emberwake ships with the engine, so the made-up test ruleset stays out');
        $this->assertFalse(isset($traders['emberwake']['test']));
        $this->assertSame('Emberwake', $traders['emberwake']['name']);

        $none = sys_get_temp_dir() . '/rf_rulesets_' . bin2hex(random_bytes(4));
        mkdir($none);
        try {
            $bare = Rulesets::switchable($none)['traders'];
        } finally {
            rmdir($none);
            Rulesets::forget();
        }
        $this->assertSame(['traderstest'], array_keys($bare), 'with no Traders package installed in the folder, the made-up one is offered');
        $this->assertTrue($bare['traderstest']['test']);
    }

    public function testAFamilyWithPackagesNeverShowsItsTestRuleset(): void
    {
        foreach (Rulesets::switchable()['empire'] as $key => $config) {
            $this->assertFalse(isset($config['test']), "$key is a package, not a test ruleset");
        }
        $this->assertFalse(isset(Rulesets::switchable()['empire']['test']), 'empire has the demo, so the made-up test ruleset stays out');

        $dir = RulesetPackagesTest::package('arena', ['family' => 'orders']);
        try {
            $both = Rulesets::switchable($dir);
            $this->assertSame(['arena'], array_keys($both['orders']), "an installed Orders package takes the place of orderstest");
            $this->assertFalse(isset($both['orders']['arena']['test']));
            $this->assertSame(['test'], array_keys($both['empire']), "a folder holding only an Orders package leaves empire to its test ruleset");
            $this->assertTrue($both['empire']['test']['test']);
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testAPackageThatIsNotOfferedDoesNotCountAsInstalled(): void
    {
        $dir = RulesetPackagesTest::package('arena', ['family' => 'orders', 'engine' => '^9.0']);
        try {
            // it needs another engine, so the Ruleset page would not offer it either
            $orders = Rulesets::switchable($dir)['orders'];
            $this->assertSame(['orderstest'], array_keys($orders));
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testEveryFamilyHasAName(): void
    {
        $lang = new \RealmForge\Core\Lang('hearthvale');
        foreach (array_keys(Rulesets::switchable()) as $family) {
            $this->assertTrue($lang->has("family.$family"), "lang/engine/en.php names the $family family");
            $this->assertTrue($lang->has("family.$family.about"), "and says what its games are like");
        }
    }

    public function testAFamilyStartsWithItsDemoOrElseItsTestRuleset(): void
    {
        $this->assertSame('hearthvale', Rulesets::FAMILY_DEMOS['empire']);
        $this->assertSame('hearthvale', Rulesets::starting('empire')['key'], 'Empire starts with the demo, Hearthvale');
        $this->assertFalse(isset(Rulesets::starting('empire')['test']));
        $this->assertSame('reedmere', Rulesets::FAMILY_DEMOS['orders']);
        $orders = Rulesets::starting('orders');
        $this->assertSame('reedmere', $orders['key'], 'Orders starts with its demo, Reedmere');
        $this->assertFalse(isset($orders['test']));
        $this->assertSame('brackenmoor', Rulesets::FAMILY_DEMOS['saga']);
        $saga = Rulesets::starting('saga');
        $this->assertSame('brackenmoor', $saga['key'], 'Saga starts with its demo, Brackenmoor');
        $this->assertFalse(isset($saga['test']));
        $this->assertSame('emberwake', Rulesets::FAMILY_DEMOS['traders']);
        $traders = Rulesets::starting('traders');
        $this->assertSame('emberwake', $traders['key'], 'Traders starts with its demo, Emberwake');
        $this->assertFalse(isset($traders['test']));
        $this->assertNull(Rulesets::starting('gladiators'), 'a family the engine does not ship has nothing to start with');
    }

    public function testAFamilyWithPackagesButNoDemoStartsWithItsPackage(): void
    {
        $dir = RulesetPackagesTest::package('arena', ['family' => 'orders']);
        try {
            $orders = Rulesets::starting('orders', $dir);
            $this->assertSame('arena', $orders['key'], 'it has no demo, so it starts with its own package, not the test ruleset');
            $this->assertFalse(isset($orders['test']));
            $this->assertSame('test', Rulesets::starting('empire', $dir)['key'], 'Empire has none at all here, so its test ruleset');
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testADemoPackageIsWhatItsFamilyStartsWith(): void
    {
        $dir = RulesetPackagesTest::package('hearthvale', ['family' => 'empire']);
        try {
            $this->assertSame('hearthvale', Rulesets::starting('empire', $dir)['key']);
            $this->assertFalse(isset(Rulesets::starting('empire', $dir)['test']));
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testAnOrdersFamilyWithNoPackageAtAllStartsWithItsTestRuleset(): void
    {
        $none = sys_get_temp_dir() . '/rf_rulesets_' . bin2hex(random_bytes(4));
        mkdir($none);
        try {
            $orders = Rulesets::starting('orders', $none);
            $this->assertSame('orderstest', $orders['key'], 'with nothing installed, Orders runs on its test ruleset');
            $this->assertTrue($orders['test']);
        } finally {
            rmdir($none);
            Rulesets::forget();
        }
    }

    // ------------------------------------------------------------------ the family demos (#363)

    public function testOnlyTheFamilyDemosAreDemos(): void
    {
        foreach (['hearthvale', 'reedmere', 'brackenmoor', 'emberwake', 'demo'] as $key) {
            $this->assertTrue(Rulesets::isDemo($key), "$key is a demo");
        }
        foreach (['test', 'orderstest', 'sagatest', 'traderstest', 'baronies', 'dynasty', 'Hearthvale', ''] as $key) {
            $this->assertFalse(Rulesets::isDemo($key), "'$key' is not a demo");
        }
    }

    // ------------------------------------------------------------------ the old key `demo` (#318)

    public function testTheOldDemoKeyIsAnAliasOfHearthvale(): void
    {
        $this->assertSame(['demo' => 'hearthvale'], Rulesets::LEGACY_KEYS);
        $this->assertSame('hearthvale', Rulesets::canonical('demo'));
        foreach (['hearthvale', 'test', 'orderstest', 'baronies', 'Demo', 'demo ', ''] as $key) {
            $this->assertSame($key, Rulesets::canonical($key), "'$key' is left as it is");
        }
        $this->assertTrue(Rulesets::exists('demo'));
        $this->assertSame('hearthvale', Rulesets::load('demo')['key'], 'the package that answers is Hearthvale itself');
        $this->assertSame('Hearthvale', Rulesets::name('demo'));
        $this->assertSame('empire', Rulesets::family('demo'));
        $this->assertSame(Rulesets::path('hearthvale'), Rulesets::path('demo'));
        $this->assertTrue(str_ends_with((string)Rulesets::path('demo'), '/rulesets/hearthvale'), 'the folder is hearthvale');
        $this->assertFalse(isset(Rulesets::all()['demo']), 'but it is never listed as a ruleset of its own');
    }

    public function testNoPackageCanTakeTheOldKey(): void
    {
        $dir = RulesetPackagesTest::package('demo');
        try {
            $this->assertSame([], Rulesets::all($dir), 'a folder called demo is not a usable package');
            $why = implode(' ', Rulesets::problems($dir)['demo'] ?? []);
            $this->assertContains('old key of hearthvale', $why);
            $this->assertFalse(isset(Rulesets::switchable($dir)['empire']['demo']), 'and it is not offered');
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testAMigratorTakenWithTheOldKeyUsesHearthvale(): void
    {
        $db = new \RealmForge\Core\Database(['database' => []]);
        $old = new \RealmForge\Services\Migrator($db, 'demo');
        $this->assertSame(array_keys((new \RealmForge\Services\Migrator($db, 'hearthvale'))->files()), array_keys($old->files()));
        $this->assertTrue(isset($old->files()['core/0021_hearthvale_key']), 'it finds the engine\'s migrations as before');
    }

    public function testAModuleThatNamesTheOldKeyStillFits(): void
    {
        $modules = new \RealmForge\Core\Modules(new \RealmForge\Core\Database(['database' => []]), new \RealmForge\Core\Clock(),
            [], 'empire', 'hearthvale');
        $this->assertSame([], $modules->misfits('x', ['rulesets' => ['demo']]), 'a module made for `demo` works on Hearthvale');
        $this->assertCount(1, $modules->misfits('x', ['rulesets' => ['baronies']]));
    }
}
