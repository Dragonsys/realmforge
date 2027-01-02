<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\AdminLog;
use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Rulesets;
use RealmForge\Traders\Game;
use RealmForge\Traders\Rulesets\ConfigTradersRuleset;

require_once __DIR__ . '/TradersDice.php';

/**
 * A round's universe in the database (docs/TRADERS_PLAN.md, parity rows U-01 to U-12): it is made when the round starts, in one
 * transaction, from the seedable dice; the core's map holds its sectors as places and their links, the family's table holds the
 * zones; the admin can make it again until a ship stands in it; and a universe of two thousand sectors is allowed.
 */
final class UniverseTest extends DbTestCase
{
    protected const RULESET = 'traderstest';

    private Clock $clock;
    private Game $game;
    private int $round = 0;

    public function setUp(): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM admin_log');
        $this->clock = new Clock(1_800_000_000);
        $this->start();
    }

    /** @param array<string,mixed> $changes sections of the test ruleset to replace */
    private function start(array $changes = [], int $seed = 11): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->game = new Game($this->db(), new ConfigTradersRuleset(array_replace(Rulesets::load(self::RULESET), $changes)), static::$config,
            $this->clock, new TradersDice($seed));
        $this->round = $this->game->rounds->start('Round 1', 10);
    }

    /** @return array<string,mixed> the universe section of the test ruleset with some settings replaced */
    private static function universe(array $changes): array
    {
        return ['universe' => array_replace(Rulesets::load(self::RULESET)['universe'], $changes)];
    }

    public function testTheUniverseIsMadeWhenTheRoundStarts(): void
    {
        $universe = $this->game->universe;
        $this->assertTrue($universe->exists($this->round));
        $summary = $universe->summary($this->round) ?? [];
        $this->assertSame(60, $summary['sectors']);
        $this->assertSame(500, $summary['radius']);
        $this->assertSame(60, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_sectors WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame(60, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM map_places WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame($summary['links'] * 2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM map_links WHERE round_id = :r', ['r' => $this->round]),
            'every link is stored both ways');
        $this->assertTrue($summary['links'] >= 60, 'at least the loop');
        $this->assertSame(60, array_sum($summary['zones']));
        $this->assertTrue($summary['zones']['free_port'] >= 3 && $summary['zones']['conflict'] >= 3);
    }

    public function testSectorsAreMapPlacesNumberedOneUpWithSectorOneAtTheCentre(): void
    {
        $places = $this->db()->fetchAll('SELECT place_key, seq, x, y, terrain FROM map_places WHERE round_id = :r ORDER BY seq', ['r' => $this->round]);
        $this->assertSame(range(1, 60), array_map(static fn($p) => (int)$p['seq'], $places));
        $this->assertSame(array_map('strval', range(1, 60)), array_column($places, 'place_key'), 'the place key is the sector number');
        $this->assertSame([0, 0], [(int)$places[0]['x'], (int)$places[0]['y']]);
        $this->assertSame('concord', $places[0]['terrain']);
        $zones = $this->db()->fetchAll('SELECT sector_no, zone FROM tr_sectors WHERE round_id = :r ORDER BY sector_no', ['r' => $this->round]);
        foreach ($zones as $i => $row) {
            $this->assertSame($places[$i]['terrain'], $row['zone'], 'the map shows the zone the family table holds, sector ' . $row['sector_no']);
        }
        $view = $this->game->map()->view($this->round, null, true);
        $this->assertSame('Sector 1', $view['places'][0]['name']);
    }

    public function testTheSameSeedMakesTheSameUniverse(): void
    {
        $first = $this->db()->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r ORDER BY place_a, place_b', ['r' => $this->round]);
        $this->start([], 11);
        $again = $this->db()->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r ORDER BY place_a, place_b', ['r' => $this->round]);
        $this->assertSame($first, $again, 'the same seed, the same links');
        $this->start([], 12);
        $other = $this->db()->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r ORDER BY place_a, place_b', ['r' => $this->round]);
        $this->assertTrue($first !== $other, 'another seed, another universe');
    }

    public function testEverySectorCanBeReachedAndNoSectorHasTooManyLinks(): void
    {
        $links = $this->db()->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r', ['r' => $this->round]);
        $near = [];
        foreach ($links as $l) {
            $near[(int)$l['place_a']][] = (int)$l['place_b'];
        }
        $seen = [1 => true];
        $queue = [1];
        while ($queue !== []) {
            foreach ($near[array_pop($queue)] as $to) {
                if (!isset($seen[$to])) {
                    $seen[$to] = true;
                    $queue[] = $to;
                }
            }
        }
        $this->assertSame(60, count($seen), 'every sector is reachable from sector 1');
        foreach ($near as $sector => $list) {
            $this->assertTrue(count($list) <= 8, "sector $sector has " . count($list) . ' links, at most 8');
        }
    }

    public function testTheUniverseCannotBeMadeTwiceButCanBeMadeAgainBeforeAnyoneJoins(): void
    {
        $universe = $this->game->universe;
        $e = $this->assertThrows(GameError::class, fn() => $universe->create($this->round));
        $this->assertSame('universe_exists', $e->key);
        $before = $this->db()->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r ORDER BY place_a, place_b', ['r' => $this->round]);
        $made = $universe->regenerate($this->round);
        $this->assertSame(60, $made['sectors']);
        $after = $this->db()->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r ORDER BY place_a, place_b', ['r' => $this->round]);
        $this->assertTrue($before !== $after, 'the dice go on, so it is a new universe');
        $this->assertSame(60, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_sectors WHERE round_id = :r', ['r' => $this->round]), 'no sector is left over');
    }

    public function testAShipInTheUniverseLocksIt(): void
    {
        $this->game->universe->map->place($this->round, 'empire', 1, null);
        $this->assertTrue($this->game->universe->locked($this->round));
        $e = $this->assertThrows(GameError::class, fn() => $this->game->universe->regenerate($this->round));
        $this->assertSame('map_locked', $e->key);
    }

    public function testCreatingAfterTheMapWasClearedMakesIt(): void
    {
        $this->game->universe->purge($this->round);
        $this->assertFalse($this->game->universe->exists($this->round));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_sectors WHERE round_id = :r', ['r' => $this->round]));
        $e = $this->assertThrows(GameError::class, fn() => $this->game->universe->regenerate($this->round));
        $this->assertSame('no_universe', $e->key);
        $made = $this->game->universe->create($this->round);
        $this->assertSame(60, $made['sectors']);
    }

    public function testTheCallbackRunsInTheSameTransactionSoAFailureUndoesTheUniverse(): void
    {
        $universe = $this->game->universe;
        $before = $this->db()->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r ORDER BY place_a, place_b', ['r' => $this->round]);
        $this->assertThrows(\RuntimeException::class, fn() => $universe->regenerate($this->round, static function (): void {
            throw new \RuntimeException('the log could not be written');
        }));
        $after = $this->db()->fetchAll('SELECT place_a, place_b FROM map_links WHERE round_id = :r ORDER BY place_a, place_b', ['r' => $this->round]);
        $this->assertSame($before, $after, 'the old universe is still there, whole');
        $this->assertSame(60, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_sectors WHERE round_id = :r', ['r' => $this->round]));
    }

    public function testAFailureHalfwayLeavesNothingBehind(): void
    {
        // break the family's table, so the map is stored and then the sectors cannot be
        $this->game->universe->purge($this->round);
        $this->db()->execute('RENAME TABLE tr_sectors TO tr_sectors_away');
        try {
            $this->assertThrows(\Throwable::class, fn() => $this->game->universe->create($this->round));
        } finally {
            $this->db()->execute('RENAME TABLE tr_sectors_away TO tr_sectors');
        }
        $this->assertFalse($this->game->universe->exists($this->round), 'no half of a universe stands');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM map_places WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM map_links WHERE round_id = :r', ['r' => $this->round]));
    }

    public function testThePurgeAtTheEndOfARoundClearsTheUniverse(): void
    {
        $this->assertTrue($this->game->rounds->end($this->round));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM tr_sectors WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM map_places WHERE round_id = :r', ['r' => $this->round]));
    }

    public function testTheRoundPageSettingsDescribeTheUniverse(): void
    {
        $sections = $this->game->roundInfo($this->round);
        $this->assertSame('round', $sections[0]['key']);
        $rows = array_column($sections[0]['rows'], 'data', 'key');
        $this->assertSame(60, $rows['sectors']);
        $this->assertSame(500, $rows['radius']);
        $this->assertSame(6, $rows['free_port']);
        $this->assertSame(5, $rows['conflict']);
    }

    public function testAnOrdinaryFamilyStillStopsAtFiveHundredPlaces(): void
    {
        $big = ['kind' => 'graph', 'count' => 501];
        $this->assertTrue(\RealmForge\Core\MapSpec::problems($big) !== [], 'a graph of 501 places is refused by default');
        $this->assertTrue(\RealmForge\Core\MapSpec::problems($big, null, null, \RealmForge\Core\MapSpec::MAX_PLACES_LARGE) === [], 'and allowed where the family asks for more');
        $this->assertTrue(\RealmForge\Core\MapSpec::problems(['kind' => 'graph', 'count' => 5001], null, null, 99999) !== [], 'five thousand is the most anyone gets');
    }

    public function testAUniverseOfTwoThousandSectorsIsBuiltAndRead(): void
    {
        $this->start(self::universe(['sectors' => 2000, 'radius' => 1000, 'max_links' => 10, 'extra_links' => ['min' => 2, 'max' => 5]]));
        $summary = $this->game->universe->summary($this->round) ?? [];
        $this->assertSame(2000, $summary['sectors']);
        $this->assertSame(2000, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM map_places WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame(200, $summary['zones']['free_port'], 'a tenth of two thousand');
        $read = $this->game->map()->read($this->round, null, null, true);
        $this->assertSame(2000, count($read['map']['places']));
    }
}
