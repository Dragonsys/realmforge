<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Random;

/**
 * Makes a round's universe from the rules of a ruleset and the game's dice (docs/TRADERS_PLAN.md, build phase 2; rows U-01 to U-09
 * of docs/TRADERS_PARITY.md). It is a pure calculation: the same rules and the same dice always make the same universe, and nothing
 * here touches the database.
 *
 * The random web has four steps.
 * 1. Positions. The sectors lie on a spiral that winds outwards from sector 1 at the centre, so sectors with neighbouring numbers
 *    are neighbours in space, each moved off the spiral by a random amount so the galaxy does not look drawn with a compass. The
 *    spiral covers the disc evenly and nothing lies outside it.
 * 2. The chain. Sector 1 is linked to 2, 2 to 3 and so on, and the last sector is linked back to 1: a loop that reaches everything,
 *    so every sector can be reached from sector 1 and can get back to it.
 * 3. Extra links. Every sector gets from `extra_links.min` to `extra_links.max` more two-way links, most of them to sectors that
 *    lie close by and the rest to any sector in the galaxy, which shortens the long ways round. No sector ends with more links than
 *    `max_links`, and no sector is linked to itself or twice to the same one.
 * 4. Zones. Concord Space is sector 1 and the sectors it is linked to. The free-port zone and the conflict zone are each one
 *    connected blob, grown outwards from a random sector one neighbour at a time, and they stay out of Concord Space and out of each
 *    other.
 */
final class UniverseGenerator
{
    /** How far a sector may lie from its place on the spiral, as a share of the space between two sectors on it. */
    private const JITTER = 0.5;
    /** The chance that an extra link goes to a sector chosen from the whole galaxy and not from those close by. */
    private const FAR = 0.1;
    /** How many neighbours in space a sector looks for a partner among, at least. */
    private const CLOSE = 8;
    /** How many partners a sector tries for one link before it gives up on it (half of them among the close ones). */
    private const TRIES = 40;
    /** How many times a zone's blob is started again when it runs out of room before it is big enough. */
    private const BLOB_TRIES = 8;

    /**
     * The universe of the random web layout.
     * @param array{sectors:int, radius:int, extra_links:array{min:int, max:int}, max_links:int} $universe the `universe` section, with defaults
     * @param array{free_port:array{percent:int|float, min:int}, conflict:array{percent:int|float, min:int}} $zones the `zones` section, with defaults
     */
    public static function web(array $universe, array $zones, Random $random): Universe
    {
        $n = $universe['sectors'];
        $places = self::positions($n, $universe['radius'], $random);
        $links = self::links($n, $places, $universe, $random);
        $zone = self::zones($n, $links, $zones, $random);
        $sectors = [];
        for ($no = 1; $no <= $n; $no++) {
            $sectors[] = ['no' => $no, 'x' => $places[$no][0], 'y' => $places[$no][1], 'zone' => $zone[$no]];
        }
        return new Universe($sectors, $links);
    }

    /** How many sectors a sized zone takes: its share of the universe, and never fewer than its minimum. @param array{percent:int|float, min:int} $zone */
    public static function zoneSize(int $sectors, array $zone): int
    {
        return max($zone['min'], (int)round($sectors * $zone['percent'] / 100));
    }

    // ------------------------------------------------------------------ the dice

    /** A whole number from $low to $high, both included. */
    private static function int(Random $random, int $low, int $high): int
    {
        return $high <= $low ? $low : min($high, max($low, (int)floor($random->between($low, $high + 1))));
    }

    // ------------------------------------------------------------------ positions

    /**
     * Where each sector lies, as whole light-years from the centre.
     * @return array<int,array{0:int, 1:int}> sector number => [x, y]
     */
    private static function positions(int $n, int $radius, Random $random): array
    {
        // The Archimedean spiral that puts sector s at distance radius * sqrt((s - 1) / n) from the centre, turning by sqrt(4 * pi * (s - 1))
        // radians, keeps the sectors evenly spread and the gap between the turns equal to the gap between neighbours along it.
        $spacing = $radius * sqrt(M_PI / $n);
        $jitter = $spacing * self::JITTER;
        $out = [1 => [0, 0]];
        for ($s = 2; $s <= $n; $s++) {
            $r = $radius * sqrt(($s - 1) / $n);
            $angle = sqrt(4 * M_PI * ($s - 1));
            $x = $r * cos($angle) + $random->between(-$jitter, $jitter);
            $y = $r * sin($angle) + $random->between(-$jitter, $jitter);
            $length = hypot($x, $y);
            if ($length > $radius) {
                $x *= $radius / $length;
                $y *= $radius / $length;
            }
            $out[$s] = [(int)round($x), (int)round($y)];
        }
        return $out;
    }

    // ------------------------------------------------------------------ links

    /**
     * The chain and the extra links.
     * @param array<int,array{0:int, 1:int}> $places
     * @param array{sectors:int, radius:int, extra_links:array{min:int, max:int}, max_links:int} $universe
     * @return list<array{0:int, 1:int}> each pair once, the lower number first, in order
     */
    private static function links(int $n, array $places, array $universe, Random $random): array
    {
        $max = $universe['max_links'];
        $extraMin = $universe['extra_links']['min'];
        $extraMax = $universe['extra_links']['max'];
        $degree = array_fill(1, $n, 0);
        $extra = array_fill(1, $n, 0);
        $linked = [];
        $links = [];
        $join = static function (int $a, int $b, bool $chain) use (&$degree, &$extra, &$linked, &$links): void {
            [$a, $b] = $a < $b ? [$a, $b] : [$b, $a];
            $linked[$a * 8192 + $b] = true;
            $links[] = [$a, $b];
            $degree[$a]++;
            $degree[$b]++;
            if (!$chain) {
                $extra[$a]++;
                $extra[$b]++;
            }
        };
        for ($s = 1; $s < $n; $s++) {
            $join($s, $s + 1, true);
        }
        $join($n, 1, true);

        $cell = max(1.0, $universe['radius'] * sqrt(M_PI / $n) * 1.6);
        $buckets = [];
        foreach ($places as $s => [$x, $y]) {
            $buckets[self::bucket($x, $y, $universe['radius'], $cell)][] = $s;
        }
        $rings = (int)ceil(2 * $universe['radius'] / $cell) + 1;
        $target = [];
        for ($s = 1; $s <= $n; $s++) {
            $target[$s] = self::int($random, $extraMin, $extraMax);
        }
        foreach (self::shuffled(range(1, $n), $random) as $s) {
            $close = null;
            for ($try = 0; $try < self::TRIES && $extra[$s] < $target[$s] && $degree[$s] < $max; $try++) {
                if ($try >= self::TRIES / 2 || $random->between(0, 1) < self::FAR) {
                    $t = self::int($random, 1, $n);
                } else {
                    $close ??= self::close($s, $places, $buckets, $universe['radius'], $cell, $rings);
                    $t = $close[self::int($random, 0, count($close) - 1)] ?? $s;
                }
                $pair = min($s, $t) * 8192 + max($s, $t);
                if ($t !== $s && !isset($linked[$pair]) && $degree[$t] < $max && $extra[$t] < $extraMax) {
                    $join($s, $t, false);
                }
            }
        }
        usort($links, static fn(array $p, array $q): int => $p <=> $q);
        return $links;
    }

    private static function bucket(int $x, int $y, int $radius, float $cell): int
    {
        return (int)floor(($x + $radius) / $cell) * 65536 + (int)floor(($y + $radius) / $cell);
    }

    /**
     * The sectors near one in space: those in the squares of the grid around its own, as many rings of squares as it takes to find
     * CLOSE of them (or the whole galaxy, when there are not that many).
     * @param array<int,array{0:int, 1:int}> $places
     * @param array<int,list<int>> $buckets
     * @return list<int>
     */
    private static function close(int $s, array $places, array $buckets, int $radius, float $cell, int $rings): array
    {
        [$x, $y] = $places[$s];
        $cx = (int)floor(($x + $radius) / $cell);
        $cy = (int)floor(($y + $radius) / $cell);
        $found = [];
        for ($ring = 1; $ring <= $rings; $ring++) {
            $found = [];
            for ($i = $cx - $ring; $i <= $cx + $ring; $i++) {
                for ($j = $cy - $ring; $j <= $cy + $ring; $j++) {
                    foreach ($buckets[$i * 65536 + $j] ?? [] as $t) {
                        if ($t !== $s) {
                            $found[] = $t;
                        }
                    }
                }
            }
            if (count($found) >= self::CLOSE) {
                break;
            }
        }
        return $found;
    }

    /**
     * The list in a random order (Fisher-Yates, on the game's dice).
     * @param list<int> $list
     * @return list<int>
     */
    private static function shuffled(array $list, Random $random): array
    {
        for ($i = count($list) - 1; $i > 0; $i--) {
            $j = self::int($random, 0, $i);
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
        }
        return $list;
    }

    // ------------------------------------------------------------------ zones

    /**
     * Every sector's zone.
     * @param list<array{0:int, 1:int}> $links
     * @param array{free_port:array{percent:int|float, min:int}, conflict:array{percent:int|float, min:int}} $zones
     * @return array<int,string> sector number => zone key
     */
    private static function zones(int $n, array $links, array $zones, Random $random): array
    {
        $near = array_fill(1, $n, []);
        foreach ($links as [$a, $b]) {
            $near[$a][] = $b;
            $near[$b][] = $a;
        }
        $zone = array_fill(1, $n, Zone::Open->value);
        $zone[1] = Zone::Concord->value;
        foreach ($near[1] as $s) {
            $zone[$s] = Zone::Concord->value;
        }
        $taken = array_filter($zone, static fn(string $z): bool => $z !== Zone::Open->value);
        foreach ([Zone::FreePort, Zone::Conflict] as $which) {
            $size = min(self::zoneSize($n, $zones[$which->value]), $n - count($taken));
            if ($size < 1) {
                continue;
            }
            foreach (self::blob($size, $near, $taken, $random) as $s) {
                $zone[$s] = $which->value;
                $taken[$s] = $which->value;
            }
        }
        return $zone;
    }

    /**
     * One connected blob of sectors, grown from a random start one neighbour at a time among the sectors that are free. When it runs
     * out of room before it is big enough it starts again somewhere else, and after several tries the biggest it reached is kept.
     * @param array<int,list<int>> $near
     * @param array<int,string> $taken sectors in another zone (the keys count)
     * @return list<int>
     */
    private static function blob(int $size, array $near, array $taken, Random $random): array
    {
        $n = count($near);
        $best = [];
        for ($try = 0; $try < self::BLOB_TRIES; $try++) {
            $start = self::freeStart($n, $taken, $random);
            if ($start === null) {
                break;
            }
            $in = [$start => true];
            $waiting = [];
            $queued = [];
            $add = static function (int $s) use (&$waiting, &$queued, &$in, $near, $taken): void {
                foreach ($near[$s] as $t) {
                    if (!isset($in[$t]) && !isset($queued[$t]) && !isset($taken[$t])) {
                        $queued[$t] = true;
                        $waiting[] = $t;
                    }
                }
            };
            $add($start);
            while (count($in) < $size && $waiting !== []) {
                $i = self::int($random, 0, count($waiting) - 1);
                $pick = $waiting[$i];
                $waiting[$i] = $waiting[count($waiting) - 1];
                array_pop($waiting);
                $in[$pick] = true;
                $add($pick);
            }
            if (count($in) >= $size) {
                return array_keys($in);
            }
            if (count($in) > count($best)) {
                $best = array_keys($in);
            }
        }
        return $best;
    }

    /** A random sector no zone has taken; null when none is left. @param array<int,string> $taken */
    private static function freeStart(int $n, array $taken, Random $random): ?int
    {
        for ($try = 0; $try < 200; $try++) {
            $s = self::int($random, 1, $n);
            if (!isset($taken[$s])) {
                return $s;
            }
        }
        for ($s = 1; $s <= $n; $s++) {
            if (!isset($taken[$s])) {
                return $s;
            }
        }
        return null;
    }
}
