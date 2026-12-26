<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameListRegistrar;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\RulesetSwitch;

/**
 * A game that is not listed on the game list sends it nothing when the admin switches the ruleset (docs/GAME_LIST.md, #282).
 * Needs the test database server.
 */
final class GameListSwitchQuietTest extends DbTestCase
{
    protected const RULESET = 'test';

    public function testASwitchSendsNothingWhileTheGameIsNotListed(): void
    {
        $db = $this->db();
        $clock = new Clock(1_800_000_000);
        $settings = new GameListSettings($db, $clock);
        $probe = new ProbeListTransport($db);
        $switch = new RulesetSwitch($db, $clock, [], null, null,
            new GameListRegistrar($db, $clock, $probe, $settings, 'https://rf.dragonroost.org'));

        $switch->run('test', 'hearthvale', null);
        $this->assertSame('hearthvale', (new \RealmForge\Core\Settings($db, $clock))->ruleset(), 'the switch happened');
        $this->assertSame(0, $probe->calls, 'the game is not listed: nothing sent');
    }
}
