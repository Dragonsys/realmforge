<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Who is next to whom on a map, whatever its kind (docs/CORE_SPEC.md#the-map). A grid cell is at column x and row y with
 * 4 or 8 neighbours; a hex cell is at axial q (x) and r (y) with 6; a graph place has the places it is linked to, each
 * with the link's weight. A cell's key is "<column>_<row>" for both kinds (a hex cell's column counts from the left edge
 * of its row, so a key never has a minus sign); a graph place has the key its ruleset gave it.
 */
final class MapTopology
{
    private const GRID4 = [[1, 0], [-1, 0], [0, 1], [0, -1]];
    private const GRID8 = [[1, 0], [-1, 0], [0, 1], [0, -1], [1, 1], [1, -1], [-1, 1], [-1, -1]];
    private const HEX = [[1, 0], [-1, 0], [0, 1], [0, -1], [1, -1], [-1, 1]];

    /** The key of the cell at x and y. A hex cell's x is its axial q, so its column is q plus half its row. */
    public static function key(string $kind, int $x, int $y): string
    {
        return ($kind === 'hex' ? $x + intdiv($y, 2) : $x) . '_' . $y;
    }

    /** The x and y of a cell's key, or null when it is not one. @return ?array{0:int,1:int} */
    public static function coords(string $kind, string $key): ?array
    {
        if (preg_match('/^(\d{1,3})_(\d{1,3})$/', $key, $m) !== 1) {
            return null;
        }
        $row = (int)$m[2];
        return [$kind === 'hex' ? (int)$m[1] - intdiv($row, 2) : (int)$m[1], $row];
    }

    /**
     * The cells next to (x, y), whether they are on the map or not: 4 or 8 for a grid, 6 for a hex map.
     * @return list<array{0:int,1:int}>
     */
    public static function around(string $kind, int $neighbours, int $x, int $y): array
    {
        $steps = $kind === 'hex' ? self::HEX : ($neighbours === 8 ? self::GRID8 : self::GRID4);
        return array_map(static fn(array $d): array => [$x + $d[0], $y + $d[1]], $steps);
    }

    /**
     * Every place's neighbours as place => [neighbour => weight], from the places and, for a graph, its links.
     * @param list<array{key:string, x:int, y:int}> $places
     * @param list<array{a:string, b:string, weight:int}> $links each link once; it joins both ways
     * @return array<string,array<string,int>>
     */
    public static function adjacency(string $kind, int $neighbours, array $places, array $links): array
    {
        $out = [];
        foreach ($places as $p) {
            $out[$p['key']] = [];
        }
        if ($kind === 'graph') {
            foreach ($links as $l) {
                $out[$l['a']][$l['b']] = $l['weight'];
                $out[$l['b']][$l['a']] = $l['weight'];
            }
            return $out;
        }
        foreach ($places as $p) {
            foreach (self::around($kind, $neighbours, $p['x'], $p['y']) as [$x, $y]) {
                $key = self::key($kind, $x, $y);
                if (isset($out[$key])) {
                    $out[$p['key']][$key] = 1;
                }
            }
        }
        return $out;
    }

    /**
     * The cheapest way from any of $from to every place that can be reached (the sources are at 0), by the links' weights:
     * on a grid or hex map, the number of steps. A place that cannot be reached is left out.
     * @param array<string,array<string,int>> $adjacency
     * @param list<string> $from
     * @return array<string,int>
     */
    public static function distances(array $adjacency, array $from): array
    {
        $dist = [];
        $queue = new \SplPriorityQueue();
        foreach ($from as $key) {
            if (isset($adjacency[$key])) {
                $dist[$key] = 0;
                $queue->insert($key, 0);
            }
        }
        while (!$queue->isEmpty()) {
            $key = $queue->extract();
            $here = $dist[$key];
            foreach ($adjacency[$key] as $next => $weight) {
                if (!isset($dist[$next]) || $here + $weight < $dist[$next]) {
                    $dist[$next] = $here + $weight;
                    $queue->insert($next, -($here + $weight));
                }
            }
        }
        return $dist;
    }
}
