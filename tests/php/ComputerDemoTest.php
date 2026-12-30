<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\ComputerSettings;
use RealmForge\Engine\Computer\EmpireStrategy;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The built-in computer strategy on the `hearthvale` ruleset (docs/CORE_SPEC.md#computer-players), which has a map, raiders, a bank, offers
 * and treaties the `test` ruleset does not: every personality and difficulty plays a day of sessions among each other without an
 * error, and the empires are still in play afterward. It is the check that the strategy reads any ruleset's config.
 */
final class ComputerDemoTest extends DbTestCase
{
    protected const RULESET = 'hearthvale';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;

    public function testEveryKindPlaysADayOnTheDemoRuleset(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $clock = new Clock(self::T0);
        $config = require __DIR__ . '/../../rulesets/hearthvale/config.php';
        $meta = json_decode((string)file_get_contents(__DIR__ . '/../../rulesets/hearthvale/ruleset.json'), true);
        $config = $meta + $config;
        $game = new Game($db, new ConfigRuleset($config), static::$config, $clock, new SeededRandom(11));
        $game->rounds->start('Round 1', 30);
        $ids = [];
        foreach (EmpireStrategy::personalities() as $personality) {
            foreach (ComputerSettings::DIFFICULTIES as $difficulty) {
                $ids[] = $game->computers->add($personality, $difficulty);
            }
        }
        $db->execute('UPDATE empires SET turns_used = 20');
        $played = 0;
        $refused = 0;
        $notes = [];
        for ($h = 1; $h <= 12; $h++) {
            $clock->set(self::T0 + $h * self::HOUR);
            $game->turns->accrue(1);
            foreach ($ids as $id) {
                $r = $game->computers->wake($id, true);
                $this->assertSame(null, $r['error'], "player $id, hour $h");
                $played += $r['played'];
                $refused += $r['refused'];
                foreach ($r['notes'] as $n) {
                    $notes[(str_starts_with($n, 'refused') ? $n : explode(':', $n)[0])] = ($notes[(str_starts_with($n, 'refused') ? $n : explode(':', $n)[0])] ?? 0) + 1;
                }
            }
        }
        fwrite(STDERR, "\nplayed $played refused $refused " . json_encode($notes) . "\n");
        $this->assertTrue($played > 12 * count($ids), "they played $played moves");
        $round = $game->rounds->current()['round_id'];
        $inPlay = 0;
        foreach ($ids as $id) {
            $inPlay += $game->store->forPlayer($round, $id)?->inPlay() ? 1 : 0;
        }
        $this->assertTrue($inPlay >= count($ids) - 2, "$inPlay of " . count($ids) . ' still in play');
    }

    /** The round's goal is a pile of gold the computer players could reach: they play a day, never end the round, and play a wide set of moves. */
    public function testNoComputerMoveEndsADemoRoundThatAGoalCouldEnd(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $clock = new Clock(self::T0);
        $config = (json_decode((string)file_get_contents(__DIR__ . '/../../rulesets/hearthvale/ruleset.json'), true)) + require __DIR__ . '/../../rulesets/hearthvale/config.php';
        $game = new Game($db, new ConfigRuleset($config), static::$config, $clock, new SeededRandom(5));
        $round = $game->rounds->start('Round 1', 30, [], ['key' => 'hoard', 'target' => 1200]);
        $ids = [];
        foreach (EmpireStrategy::personalities() as $personality) {
            $ids[] = $game->computers->add($personality, 'hard');
        }
        $db->execute('UPDATE empires SET turns_used = 20');
        $kinds = [];
        for ($h = 1; $h <= 12; $h++) {
            $clock->set(self::T0 + $h * self::HOUR);
            $game->turns->accrue(1);
            foreach ($ids as $id) {
                $r = $game->computers->wake($id, true);
                $this->assertSame(null, $r['error'], "player $id, hour $h");
                foreach ($r['notes'] as $n) {
                    $kinds[explode(':', $n)[0]] = true;
                }
            }
            $this->assertTrue($game->rounds->current() !== null, "hour $h: the round is still running");
        }
        $this->assertSame(null, $game->rounds->endReason($round), 'no computer move ended it');
        $this->assertTrue(count($kinds) >= 8, 'a wide set of moves: ' . implode(', ', array_keys($kinds)));
    }
}
