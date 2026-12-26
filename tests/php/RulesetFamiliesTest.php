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
        $this->assertSame(['empire', 'orders'], array_keys($families), 'every family the engine ships, in the order of config/families.php');
        $this->assertTrue(isset($families['empire']['hearthvale']), 'the demo ships with the engine');
        $this->assertSame('Hearthvale', $families['empire']['hearthvale']['name']);
    }

    public function testAFamilyWithoutAPackageOffersItsTestRulesetAndSaysSo(): void
    {
        $orders = Rulesets::switchable()['orders'];
        $this->assertSame(['orderstest'], array_keys($orders), 'no Orders package is installed, so the made-up one is offered');
        $this->assertTrue($orders['orderstest']['test'], 'and it is marked as a test ruleset');
        $this->assertSame('orders', $orders['orderstest']['family']);
        $this->assertSame('Orders Test', $orders['orderstest']['name']);
    }

    public function testAFamilyWithPackagesNeverShowsItsTestRuleset(): void
    {
        foreach (Rulesets::switchable()['empire'] as $key => $config) {
            $this->assertFalse(isset($config['test']), "$key is a package, not a test ruleset");
        }
        $this->assertFalse(isset(Rulesets::switchable()['empire']['test']), 'empire has the demo, so the made-up test ruleset stays out');

        $dir = RulesetPackagesTest::package('arena', ['family' => 'orders']);
        try {
            $both = Rulesets::switchable(false, null, $dir);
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
        $dir = RulesetPackagesTest::package('arena', ['family' => 'orders']);
        try {
            // verification is on and the package is not on the tested list, so the Ruleset page would not offer it either
            $orders = Rulesets::switchable(true, [], $dir)['orders'];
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
        $orders = Rulesets::starting('orders');
        $this->assertSame('orderstest', $orders['key'], 'Orders has no demo yet, so it starts with its test ruleset');
        $this->assertTrue($orders['test']);
        $this->assertNull(Rulesets::starting('saga'), 'a family the engine does not ship has nothing to start with');
    }

    public function testAFamilyWithPackagesButNoDemoHasNothingToStartWith(): void
    {
        $dir = RulesetPackagesTest::package('arena', ['family' => 'orders']);
        try {
            $this->assertNull(Rulesets::starting('orders', false, null, $dir), 'it has a package, so no test ruleset, and no demo');
            $this->assertSame('test', Rulesets::starting('empire', false, null, $dir)['key'], 'Empire has none at all here, so its test ruleset');
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testADemoPackageIsWhatItsFamilyStartsWith(): void
    {
        $dir = RulesetPackagesTest::package('hearthvale', ['family' => 'empire']);
        try {
            $this->assertSame('hearthvale', Rulesets::starting('empire', false, null, $dir)['key']);
            $this->assertFalse(isset(Rulesets::starting('empire', false, null, $dir)['test']));
        } finally {
            RulesetPackagesTest::remove($dir);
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
        $this->assertSame([], Rulesets::fileProblems('demo'), 'the old key checks the same tested files');
        $this->assertFalse(isset(Rulesets::all()['demo']), 'but it is never listed as a ruleset of its own');
    }

    public function testNoPackageCanTakeTheOldKey(): void
    {
        $dir = RulesetPackagesTest::package('demo');
        try {
            $this->assertSame([], Rulesets::all($dir), 'a folder called demo is not a usable package');
            $why = implode(' ', Rulesets::problems($dir)['demo'] ?? []);
            $this->assertContains('old key of hearthvale', $why);
            $this->assertFalse(isset(Rulesets::switchable(false, null, $dir)['empire']['demo']), 'and it is not offered');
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
            ['modules' => ['verify' => false]], 'empire', 'hearthvale');
        $this->assertSame([], $modules->misfits('x', ['rulesets' => ['demo']]), 'a module made for `demo` works on Hearthvale');
        $this->assertCount(1, $modules->misfits('x', ['rulesets' => ['baronies']]));
    }
}
