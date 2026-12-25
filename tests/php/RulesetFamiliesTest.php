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
        $this->assertTrue(isset($families['empire']['demo']), 'the demo ships with the engine');
        $this->assertSame('Hearthvale', $families['empire']['demo']['name']);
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
        $lang = new \RealmForge\Core\Lang('demo');
        foreach (array_keys(Rulesets::switchable()) as $family) {
            $this->assertTrue($lang->has("family.$family"), "lang/engine/en.php names the $family family");
            $this->assertTrue($lang->has("family.$family.about"), "and says what its games are like");
        }
    }

    public function testAFamilyStartsWithItsDemoOrElseItsTestRuleset(): void
    {
        $this->assertSame('demo', Rulesets::FAMILY_DEMOS['empire']);
        $this->assertSame('demo', Rulesets::starting('empire')['key'], 'Empire starts with the demo, Hearthvale');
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
        $dir = RulesetPackagesTest::package('demo', ['family' => 'empire']);
        try {
            $this->assertSame('demo', Rulesets::starting('empire', false, null, $dir)['key']);
            $this->assertFalse(isset(Rulesets::starting('empire', false, null, $dir)['test']));
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }
}
