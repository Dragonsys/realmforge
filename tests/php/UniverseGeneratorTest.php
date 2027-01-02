<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Traders\Universe;
use RealmForge\Traders\UniverseGenerator;
use RealmForge\Traders\Zone;

require_once __DIR__ . '/TradersDice.php';

/**
 * The web layout of a Traders universe, with no database (docs/TRADERS_PLAN.md, parity rows U-01 to U-04, U-07 to U-09): its numbering,
 * positions, links and zones, for several sizes and seeds, and the same universe again from the same seed.
 */
final class UniverseGeneratorTest extends TestCase
{
    private const ZONES = ['free_port' => ['percent' => 8, 'min' => 3], 'conflict' => ['percent' => 8, 'min' => 3]];

    private static function universe(int $sectors, int $seed = 1, array $changes = []): Universe
    {
        $settings = array_replace(['sectors' => $sectors, 'radius' => 1000, 'layout' => 'web', 'extra_links' => ['min' => 2, 'max' => 5],
            'max_links' => 10, 'name' => 'Sector {n}'], $changes);
        return UniverseGenerator::web($settings, self::ZONES, new TradersDice($seed));
    }

    /** @return array<int,int> sector => how many links it has */
    private static function degrees(Universe $u): array
    {
        $degree = array_fill(1, $u->count(), 0);
        foreach ($u->links as [$a, $b]) {
            $degree[$a]++;
            $degree[$b]++;
        }
        return $degree;
    }

    public function testSectorsAreNumberedFromOneAndSectorOneIsAtTheCentre(): void
    {
        foreach ([10, 120, 1000] as $n) {
            $u = self::universe($n);
            $this->assertSame($n, $u->count());
            $this->assertSame(range(1, $n), array_column($u->sectors, 'no'), "$n sectors are numbered 1 to $n");
            $this->assertSame([0, 0], [$u->sectors[0]['x'], $u->sectors[0]['y']], 'sector 1 is at the centre');
        }
    }

    public function testEverySectorLiesInTheDisc(): void
    {
        $u = self::universe(500, 3, ['radius' => 800]);
        foreach ($u->sectors as $s) {
            $this->assertTrue(hypot($s['x'], $s['y']) <= 801, "sector {$s['no']} is inside the radius");
        }
    }

    public function testEverySectorCanBeReachedFromSectorOneAndTheLinksAreSound(): void
    {
        foreach ([10, 60, 400, 2000] as $n) {
            foreach ([1, 2, 3] as $seed) {
                $this->assertSame([], self::universe($n, $seed)->problems(), "$n sectors, seed $seed");
            }
        }
    }

    public function testNoSectorHasMoreLinksThanTheLimitAndEveryOneHasTheChain(): void
    {
        foreach ([[120, 10], [1000, 6], [2000, 10]] as [$n, $limit]) {
            $u = self::universe($n, 5, ['max_links' => $limit, 'extra_links' => ['min' => 1, 'max' => min(4, $limit - 2)]]);
            foreach (self::degrees($u) as $sector => $degree) {
                $this->assertTrue($degree <= $limit, "sector $sector has $degree links, at most $limit");
                $this->assertTrue($degree >= 2, "sector $sector has its two chain links at least");
            }
            $pairs = [];
            foreach ($u->links as [$a, $b]) {
                $this->assertTrue($a < $b, 'a link is listed once, low number first');
                $pairs["$a-$b"] = true;
            }
            $this->assertSame(count($u->links), count($pairs), 'no link is listed twice');
            for ($s = 1; $s < $n; $s++) {
                $this->assertTrue(isset($pairs[$s . '-' . ($s + 1)]), "the chain joins $s and " . ($s + 1));
            }
            $this->assertTrue(isset($pairs['1-' . $n]), 'the chain closes into a loop');
        }
    }

    public function testExtraLinksStayInTheirRange(): void
    {
        $u = self::universe(300, 9, ['extra_links' => ['min' => 0, 'max' => 0]]);
        $this->assertSame(300, count($u->links), 'with no extra links the universe is the loop and no more');
        $plenty = self::universe(300, 9, ['extra_links' => ['min' => 3, 'max' => 3], 'max_links' => 12]);
        $this->assertTrue(count($plenty->links) > 300 + 300, 'three extra links a sector adds a great many links');
    }

    public function testTheZonesAreTheRightSizeAndHangTogether(): void
    {
        $u = self::universe(1000, 4);
        $counts = $u->zoneCounts();
        $this->assertSame(80, $counts['free_port'], 'eight percent of a thousand');
        $this->assertSame(80, $counts['conflict']);
        $neighbours = [];
        foreach ($u->links as [$a, $b]) {
            $neighbours[$a][] = $b;
            $neighbours[$b][] = $a;
        }
        $zone = array_column($u->sectors, 'zone', 'no');
        $this->assertSame('concord', $zone[1], 'sector 1 is in Concord Space');
        foreach ($neighbours[1] as $n) {
            $this->assertSame('concord', $zone[$n], "sector $n is linked to sector 1, so it is in Concord Space");
        }
        $this->assertSame(1 + count($neighbours[1]), $counts['concord'], 'Concord Space is sector 1 and its neighbours, no more');
        foreach (['free_port', 'conflict'] as $key) {
            $members = array_keys(array_filter($zone, static fn($z) => $z === $key));
            $seen = [$members[0] => true];
            $queue = [$members[0]];
            while ($queue !== []) {
                $at = array_pop($queue);
                foreach ($neighbours[$at] as $to) {
                    if ($zone[$to] === $key && !isset($seen[$to])) {
                        $seen[$to] = true;
                        $queue[] = $to;
                    }
                }
            }
            $this->assertSame(count($members), count($seen), "the $key zone is one connected piece");
        }
    }

    public function testAZoneHasItsLeastSizeInASmallUniverse(): void
    {
        $this->assertSame(3, UniverseGenerator::zoneSize(20, ['percent' => 8, 'min' => 3]), 'the least size beats a small share');
        $this->assertSame(80, UniverseGenerator::zoneSize(1000, ['percent' => 8, 'min' => 3]));
        $counts = self::universe(60, 2)->zoneCounts();
        $this->assertTrue($counts['free_port'] >= 3 && $counts['conflict'] >= 3);
    }

    public function testTheSameSeedMakesTheSameUniverseAndAnotherSeedAnotherOne(): void
    {
        $this->assertSame(serialize(self::universe(200, 77)), serialize(self::universe(200, 77)));
        $this->assertTrue(serialize(self::universe(200, 77)) !== serialize(self::universe(200, 78)));
    }

    public function testTheBiggestUniverseIsMadeQuickly(): void
    {
        $start = microtime(true);
        $u = self::universe(5000, 1, ['radius' => 5000]);
        $seconds = microtime(true) - $start;
        $this->assertSame([], $u->problems());
        $this->assertTrue($seconds < 5.0, 'five thousand sectors took ' . round($seconds, 2) . ' seconds');
    }

    public function testAProblemIsFoundInAHandMadeUniverse(): void
    {
        $good = self::universe(12);
        $this->assertSame([], $good->problems());
        $island = new Universe($good->sectors, array_values(array_filter($good->links, static fn($l) => $l[0] !== 6 && $l[1] !== 6)));
        $this->assertTrue($island->problems() !== [], 'a sector no link leads to is found');
        $badZone = $good->sectors;
        $badZone[3]['zone'] = 'lava';
        $this->assertTrue((new Universe($badZone, $good->links))->problems() !== [], 'an unknown zone is found');
        $this->assertTrue(in_array(Zone::Open->value, Zone::keys(), true));
    }
}
