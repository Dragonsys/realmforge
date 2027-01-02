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
 * ruleset to the Orders family's demo, Reedmere, and back, with the Orders tables made on the way in, the same refusals as
 * for any ruleset, and no way in for a made-up test ruleset (a family that has a package never offers its own). Needs the test database server.
 */
final class FamilySwitchTest extends DbTestCase
{
    protected const RULESET = 'test';

    private function switcher(): RulesetSwitch
    {
        $db = $this->db();
        $clock = new Clock(1_800_000_000);
        return new RulesetSwitch($db, $clock, [], null, null,
            new GameListRegistrar($db, $clock, new ProbeListTransport($db), new GameListSettings($db, $clock), 'https://rf.dragonroost.org'));
    }

    private function tableExists(string $name): bool
    {
        return $this->db()->fetchValue('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t',
            ['t' => $name]) > 0;
    }

    public function testTheOrdersDemoIsOfferedAndTheEmpireOnesAreToo(): void
    {
        $sw = $this->switcher();
        $this->assertSame([], $sw->problems('test', 'reedmere'), 'the Orders family has its demo package, so a switch to it is offered');
        $this->assertSame([], $sw->problems('test', 'hearthvale'));
        $this->assertSame('reedmere', $sw->targetKey('reedmere'));
        $this->assertNull($sw->targetKey('Reedmere'), 'only the exact key');
        $this->assertNull($sw->targetKey('orderstest'), 'the Orders family has a package, so its test ruleset is not offered');
        $this->assertNull($sw->targetKey('test'), 'empire has packages, so its test ruleset is not offered');
        $this->assertNull($sw->targetKey('sagatest'), 'the Saga family has its demo package, so its test ruleset is not offered');
        $this->assertSame('brackenmoor', $sw->targetKey('brackenmoor'));
        $this->assertSame([], $sw->problems('test', 'brackenmoor'), 'the Saga demo is offered like the others');
    }

    public function testAFamilyIsResolvedToItsStartingGame(): void
    {
        $sw = $this->switcher();
        $this->assertSame('hearthvale', $sw->startingKey('empire'));
        $this->assertSame('reedmere', $sw->startingKey('orders'));
        $this->assertSame('brackenmoor', $sw->startingKey('saga'));
        $this->assertNull($sw->startingKey('gladiators'));
        $this->assertNull($sw->startingKey('../..'));
    }

    public function testASwitchWithinAFamilyIsToldFromOneAcrossFamilies(): void
    {
        $sw = $this->switcher();
        $this->assertSame(['empire', 'orders'], $sw->otherFamily('test', 'reedmere'));
        $this->assertSame(['orders', 'empire'], $sw->otherFamily('reedmere', 'hearthvale'));
        $this->assertNull($sw->otherFamily('test', 'hearthvale'), 'both are Empire games');
        $this->assertNull($sw->otherFamily('test', 'nosuch'), 'a key the server does not offer is refused elsewhere');
    }

    public function testOnlyAnOfferedKeyIsAccepted(): void
    {
        $sw = $this->switcher();
        foreach (['test' => 'hearthvale', 'nosuch' => 'test', '../..' => 'test', 'reedmere ' => 'test', 'orderstest' => 'test', '' => 'test', 'bare' => 'test'] as $to => $from) {
            $this->assertTrue($sw->problems($from, (string)$to) !== [], "'$to' is refused");
            $this->assertThrows(GameError::class, fn() => $sw->run($from, (string)$to, null), "the switch itself refuses '$to'");
        }
        $this->assertSame(['the server already runs that ruleset'], $sw->problems('reedmere', 'reedmere'));
        $this->assertSame('test', (new Settings($this->db(), new Clock()))->ruleset() ?? 'test', 'nothing was switched');
    }

    public function testASwitchToTheOrdersDemoMakesItsTablesAndSwitchingBackWorks(): void
    {
        $db = $this->db();
        $sw = $this->switcher();
        $this->assertFalse($this->tableExists('ord_sides'), 'an Empire server has no Orders tables');

        $done = $sw->run('test', 'reedmere', null);
        $this->assertTrue(in_array('orders/0001_orders', $done['applied'], true), 'the family\'s migration ran');
        $this->assertTrue($this->tableExists('ord_sides') && $this->tableExists('ord_units') && $this->tableExists('ord_orders'));
        $this->assertSame('reedmere', (new Settings($db, new Clock()))->ruleset());

        // a refusal from there: Empire's made-up test ruleset is not on offer while Hearthvale is installed
        $this->assertTrue($sw->problems('reedmere', 'test') !== []);

        // an Orders round that ended leaves its rows; the old game's hooks clear them on the way out
        $db->execute("INSERT INTO rounds (name, ruleset, status, starts_at, ends_at, settings) VALUES ('Old', 'reedmere', 'ended', 1, 2, '{}')");
        $round = (int)$db->lastInsertId();
        $db->execute("INSERT INTO users (username, email, password_hash, created_at) VALUES ('north', 'north@example.test', 'x', 0)");
        $db->execute("INSERT INTO ord_sides (round_id, user_id, name, joined_at, state) VALUES (:r, :u, 'North', 0, '{}')", ['r' => $round, 'u' => $db->lastInsertId()]);
        $this->assertSame(1, (int)$db->fetchValue('SELECT COUNT(*) FROM ord_sides'));
        $game = new Game($db, OrdersFamily::ruleset(Rulesets::load('reedmere')), static::$config, new Clock(), new FixedRandom());
        $done = $sw->run('reedmere', 'hearthvale', $game);
        $this->assertSame('hearthvale', (new Settings($db, new Clock()))->ruleset());
        $this->assertSame(0, (int)$db->fetchValue('SELECT COUNT(*) FROM ord_sides'), 'the old Orders game\'s play data is gone');
        $this->assertTrue($done['dropped'] === [], 'Reedmere has no tables of its own');

        // and into the Orders family again, which finds its tables already there
        $sw->run('hearthvale', 'reedmere', null);
        $this->assertSame('reedmere', (new Settings($db, new Clock()))->ruleset());
    }

    public function testNoSwitchWhileARoundRuns(): void
    {
        $db = $this->db();
        $sw = $this->switcher();
        $db->execute("INSERT INTO rounds (name, ruleset, status, starts_at, ends_at, settings) VALUES ('Live', 'test', 'active', 1, 9999999999, '{}')");
        $before = (new Settings($db, new Clock()))->ruleset();
        $why = $sw->problems('test', 'reedmere');
        $this->assertTrue(count($why) === 1 && str_contains($why[0], 'the round "Live" is still running'), 'refused while a round runs');
        $this->assertThrows(GameError::class, fn() => $sw->run('test', 'reedmere', null));
        $this->assertSame($before, (new Settings($db, new Clock()))->ruleset(), 'nothing was switched');
        $db->execute("DELETE FROM rounds WHERE name = 'Live'");
    }
}
