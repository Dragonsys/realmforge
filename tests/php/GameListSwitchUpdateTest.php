<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\GameListRegistrar;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\RulesetSwitch;

/**
 * A listed game tells the game list when the admin switches it to another ruleset (docs/GAME_LIST.md, #282): one update, sent
 * after the switch is done, and none for a switch the game refuses. The switch is one way for a test database, so the game that
 * is not listed has its own class (GameListSwitchQuietTest). Needs the test database server.
 */
final class GameListSwitchUpdateTest extends DbTestCase
{
    protected const RULESET = 'test';

    public function testASwitchUpdatesAListedGameOnce(): void
    {
        $db = $this->db();
        $clock = new Clock(1_800_000_000);
        $settings = new GameListSettings($db, $clock);
        $this->assertSame([], $settings->save(['enabled' => '1', 'description' => 'A calm round.', 'show_players' => '1',
            'show_active_players' => '1', 'address' => 'https://games.dragonsys.org']));
        $probe = new ProbeListTransport($db);
        $switch = new RulesetSwitch($db, $clock, [], null, null,
            new GameListRegistrar($db, $clock, $probe, $settings, 'https://rf.dragonroost.org'));

        $this->assertThrows(GameError::class, fn() => $switch->run('test', 'nosuchgame', null), 'a switch the game refuses');
        $this->assertSame(0, $probe->calls, 'nothing changed, nothing sent');

        $switch->run('test', 'hearthvale', null);
        $this->assertSame(1, $probe->calls, 'one update');
        $this->assertSame([false], $probe->inTransaction, 'sent when the switch was done');
        $this->assertSame('hearthvale', (new \RealmForge\Core\Settings($db, $clock))->ruleset(), 'the game runs the new ruleset');
        $last = (new GameListRegistrar($db, $clock, $probe, $settings, 'https://rf.dragonroost.org'))->last();
        $this->assertTrue($last !== null && $last['ok'] && $last['action'] === 'register', 'the result is kept for the Game list page');
    }
}
