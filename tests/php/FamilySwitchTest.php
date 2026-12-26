<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\GameListRegistrar;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\Rulesets;
use RealmForge\Core\RulesetSwitch;
use RealmForge\Core\Settings;
use RealmForge\Orders\Game;
use RealmForge\Orders\OrdersFamily;

require_once __DIR__ . '/CombatTest.php';

/**
 * Switching between families through RulesetSwitch (the dashboard's family switch posts to the same code): from an Empire
 * ruleset to the Orders family's made-up `orderstest` and back, with the Orders tables made on the way in, the same refusals as
 * for any ruleset, and no way in for a test ruleset that is not the one offered. Needs the test database server.
 */
final class FamilySwitchTest extends DbTestCase
{
    protected const RULESET = 'test';

    private function switcher(): RulesetSwitch
    {
        $db = $this->db();
        $clock = new Clock(1_800_000_000);
        return new RulesetSwitch($db, $clock, ['rulesets' => ['verify' => false]], null, null,
            new GameListRegistrar($db, $clock, new ProbeListTransport($db), new GameListSettings($db, $clock), 'https://rf.dragonroost.org'));
    }

    private function tableExists(string $name): bool
    {
        return $this->db()->fetchValue('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t',
            ['t' => $name]) > 0;
    }

    public function testTheOrdersTestRulesetIsOfferedAndTheEmpireOnesAreToo(): void
    {
        $sw = $this->switcher();
        $this->assertSame([], $sw->problems('test', 'orderstest'), 'the Orders family has no package, so its test ruleset is offered');
        $this->assertSame([], $sw->problems('test', 'hearthvale'));
        $this->assertSame('orderstest', $sw->targetKey('orderstest'));
        $this->assertNull($sw->targetKey('Orderstest'), 'only the exact key');
        $this->assertNull($sw->targetKey('test'), 'empire has packages, so its test ruleset is not offered');
    }

    public function testAFamilyIsResolvedToItsStartingGame(): void
    {
        $sw = $this->switcher();
        $this->assertSame('hearthvale', $sw->startingKey('empire'));
        $this->assertSame('orderstest', $sw->startingKey('orders'));
        $this->assertNull($sw->startingKey('saga'));
        $this->assertNull($sw->startingKey('../..'));
    }

    public function testASwitchWithinAFamilyIsToldFromOneAcrossFamilies(): void
    {
        $sw = $this->switcher();
        $this->assertSame(['empire', 'orders'], $sw->otherFamily('test', 'orderstest'));
        $this->assertSame(['orders', 'empire'], $sw->otherFamily('orderstest', 'hearthvale'));
        $this->assertNull($sw->otherFamily('test', 'hearthvale'), 'both are Empire games');
        $this->assertNull($sw->otherFamily('test', 'nosuch'), 'a key the server does not offer is refused elsewhere');
    }

    public function testOnlyAnOfferedKeyIsAccepted(): void
    {
        $sw = $this->switcher();
        foreach (['test' => 'hearthvale', 'nosuch' => 'test', '../..' => 'test', 'orderstest ' => 'test', '' => 'test', 'bare' => 'test'] as $to => $from) {
            $this->assertTrue($sw->problems($from, (string)$to) !== [], "'$to' is refused");
            $this->assertThrows(GameError::class, fn() => $sw->run($from, (string)$to, null), "the switch itself refuses '$to'");
        }
        $this->assertSame(['the server already runs that ruleset'], $sw->problems('orderstest', 'orderstest'));
        $this->assertSame('test', (new Settings($this->db(), new Clock()))->ruleset() ?? 'test', 'nothing was switched');
    }

    public function testASwitchToTheOrdersTestRulesetMakesItsTablesAndSwitchingBackWorks(): void
    {
        $db = $this->db();
        $sw = $this->switcher();
        $this->assertFalse($this->tableExists('ord_sides'), 'an Empire server has no Orders tables');

        $done = $sw->run('test', 'orderstest', null);
        $this->assertTrue(in_array('orders/0001_orders', $done['applied'], true), 'the family\'s migration ran');
        $this->assertTrue($this->tableExists('ord_sides') && $this->tableExists('ord_units') && $this->tableExists('ord_orders'));
        $this->assertSame('orderstest', (new Settings($db, new Clock()))->ruleset());

        // a refusal from there: its own family's test ruleset is not on offer while the demo is installed
        $this->assertTrue($sw->problems('orderstest', 'test') !== []);

        // an Orders round that ended leaves its rows; the old game's hooks clear them on the way out
        $db->execute("INSERT INTO rounds (name, ruleset, status, starts_at, ends_at, settings) VALUES ('Old', 'orderstest', 'ended', 1, 2, '{}')");
        $round = (int)$db->lastInsertId();
        $db->execute("INSERT INTO users (username, email, password_hash, created_at) VALUES ('north', 'north@example.test', 'x', 0)");
        $db->execute("INSERT INTO ord_sides (round_id, user_id, name, joined_at, state) VALUES (:r, :u, 'North', 0, '{}')", ['r' => $round, 'u' => $db->lastInsertId()]);
        $this->assertSame(1, (int)$db->fetchValue('SELECT COUNT(*) FROM ord_sides'));
        $game = new Game($db, OrdersFamily::ruleset(Rulesets::load('orderstest')), static::$config, new Clock(), new FixedRandom());
        $done = $sw->run('orderstest', 'hearthvale', $game);
        $this->assertSame('hearthvale', (new Settings($db, new Clock()))->ruleset());
        $this->assertSame(0, (int)$db->fetchValue('SELECT COUNT(*) FROM ord_sides'), 'the old Orders game\'s play data is gone');
        $this->assertTrue($done['dropped'] === [], 'orderstest has no tables of its own');

        // and into the Orders family again, which finds its tables already there
        $sw->run('hearthvale', 'orderstest', null);
        $this->assertSame('orderstest', (new Settings($db, new Clock()))->ruleset());
    }

    public function testNoSwitchWhileARoundRuns(): void
    {
        $db = $this->db();
        $sw = $this->switcher();
        $db->execute("INSERT INTO rounds (name, ruleset, status, starts_at, ends_at, settings) VALUES ('Live', 'test', 'active', 1, 9999999999, '{}')");
        $before = (new Settings($db, new Clock()))->ruleset();
        $why = $sw->problems('test', 'orderstest');
        $this->assertTrue(count($why) === 1 && str_contains($why[0], 'the round "Live" is still running'), 'refused while a round runs');
        $this->assertThrows(GameError::class, fn() => $sw->run('test', 'orderstest', null));
        $this->assertSame($before, (new Settings($db, new Clock()))->ruleset(), 'nothing was switched');
        $db->execute("DELETE FROM rounds WHERE name = 'Live'");
    }
}
