<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Makes a round's map from a ruleset's `map` section (MapSpec::normalize()): the fixed layout the ruleset wrote, or one
 * generated from the game's dice. The same section and the same dice give the same map.
 *
 * A generated grid or hex map draws each cell's terrain by the terrain weights, then smooths it, `smoothing` times: a cell
 * takes the terrain most of its neighbours have, so land comes in patches. A generated graph spreads `count` places on a
 * loose grid (a place moves by up to 30 of the 100 between two of them), links each to the places beside and below it, adds a
 * diagonal link with the chance `density`, and smooths over the links.
 *
 * The result is the shape a ruleset class's own generator returns too (RulesetInterface::mapLayout()): `places`, each with its
 * key, x, y and terrain, and `links`, each place pair once with its weight.
 */
final class MapGenerator
{
    /** The width of the circle a fixed graph's places without a position are put on, and the gap between generated graph places. */
    private const SPAN = 1000;
    private const GAP = 100;
    private const JITTER = 30;

    /**
     * @param array<string,mixed> $spec the normalized section
     * @return array{places:list<array{key:string, x:int, y:int, terrain:string}>, links:list<array{0:string,1:string,2:int}>}
     */
    public static function make(array $spec, Random $random): array
    {
        if ($spec['kind'] === 'graph') {
            return $spec['places'] !== null ? self::fixedGraph($spec) : self::generatedGraph($spec, $random);
        }
        return ['places' => self::cells($spec, $random), 'links' => []];
    }

    /**
     * Whether a layout (from a ruleset class's own generator) is a map this game can hold: places with keys of their own and a
     * terrain the section defines, links between them, and no more than the limits.
     * @param array<string,mixed> $spec @param array<string,mixed> $layout
     * @return list<string> what is wrong, empty when it is good
     */
    public static function problems(array $spec, array $layout): array
    {
        $places = is_array($layout['places'] ?? null) ? $layout['places'] : [];
        $limit = $spec['kind'] === 'graph' ? (int)($spec['max_places'] ?? MapSpec::MAX_PLACES) : MapSpec::MAX_CELLS;
        $out = [];
        if ($places === [] || count($places) > $limit) {
            $out[] = 'a map needs from 1 to ' . $limit . ' places, not ' . count($places);
        }
        $keys = [];
        foreach ($places as $p) {
            if (!is_array($p) || !is_string($p['key'] ?? null) || preg_match('/^[a-z0-9][a-z0-9_]{0,31}$/', $p['key']) !== 1
                || !is_int($p['x'] ?? null) || !is_int($p['y'] ?? null) || !isset($spec['terrain'][$p['terrain'] ?? ''])) {
                $out[] = 'a place needs a key, whole x and y and a terrain of the map';
                break;
            }
            if ($spec['kind'] !== 'graph' && $p['key'] !== MapTopology::key($spec['kind'], $p['x'], $p['y'])) {
                $out[] = 'a grid or hex cell\'s key is its column and row, such as 3_2';
                break;
            }
            $keys[$p['key']] = true;
        }
        if (count($keys) !== count($places)) {
            $out[] = 'place keys must be different';
        }
        foreach (is_array($layout['links'] ?? null) ? $layout['links'] : [] as $l) {
            if (!is_array($l) || !isset($keys[$l[0] ?? ''], $keys[$l[1] ?? '']) || !is_int($l[2] ?? null) || $l[2] < 1) {
                $out[] = 'a link needs two places of the map and a weight from 1';
                break;
            }
        }
        return $out;
    }

    /** @return list<array{key:string, x:int, y:int, terrain:string}> */
    private static function cells(array $spec, Random $random): array
    {
        $hex = $spec['kind'] === 'hex';
        $cells = [];
        for ($row = 0; $row < $spec['height']; $row++) {
            for ($col = 0; $col < $spec['width']; $col++) {
                $x = $hex ? $col - intdiv($row, 2) : $col;
                $key = $col . '_' . $row;
                $terrain = $spec['layout'] !== null ? $spec['layout'][$row][$col] : self::draw($spec['terrain'], $random);
                $cells[$key] = ['key' => $key, 'x' => $x, 'y' => $row, 'terrain' => $terrain];
            }
        }
        if ($spec['layout'] === null) {
            $near = MapTopology::adjacency($spec['kind'], $spec['neighbours'], array_values($cells), []);
            $cells = self::smooth($cells, $near, $spec);
        }
        return array_values($cells);
    }

    /**
     * @param array<string,array{key:string, x:int, y:int, terrain:string}> $places key => place
     * @param array<string,array<string,int>> $near
     * @return array<string,array{key:string, x:int, y:int, terrain:string}>
     */
    private static function smooth(array $places, array $near, array $spec): array
    {
        $order = array_keys($spec['terrain']);
        for ($pass = 0; $pass < $spec['smoothing']; $pass++) {
            $next = $places;
            foreach ($places as $key => $p) {
                $count = [];
                foreach (array_keys($near[$key]) as $other) {
                    $count[$places[$other]['terrain']] = ($count[$places[$other]['terrain']] ?? 0) + 1;
                }
                // the most common terrain around it, the first of the section's order among equals, when it is more than half
                $best = null;
                $most = 0;
                foreach ($order as $t) {
                    if (($count[$t] ?? 0) > $most) {
                        [$best, $most] = [$t, $count[$t]];
                    }
                }
                if ($best !== null && $most * 2 > count($near[$key])) {
                    $next[$key]['terrain'] = $best;
                }
            }
            $places = $next;
        }
        return $places;
    }

    /** @param array<string,array{weight:int}> $terrain */
    private static function draw(array $terrain, Random $random): string
    {
        $roll = $random->between(0, (float)array_sum(array_column($terrain, 'weight')));
        $last = (string)array_key_first($terrain);
        $sum = 0;
        foreach ($terrain as $key => $t) {
            if ($t['weight'] > 0) {
                $last = (string)$key;
                $sum += $t['weight'];
                if ($roll < $sum) {
                    return $last;
                }
            }
        }
        return $last;
    }

    /**
     * @return array{places:list<array{key:string, x:int, y:int, terrain:string}>, links:list<array{0:string,1:string,2:int}>}
     */
    private static function fixedGraph(array $spec): array
    {
        $places = [];
        $n = count($spec['places']);
        $i = 0;
        foreach ($spec['places'] as $key => $p) {
            $angle = 2 * M_PI * $i++ / $n;
            $places[] = ['key' => (string)$key, 'terrain' => $p['terrain'],
                'x' => $p['x'] ?? (int)round(self::SPAN / 2 + self::SPAN * 0.4 * cos($angle)),
                'y' => $p['y'] ?? (int)round(self::SPAN / 2 + self::SPAN * 0.4 * sin($angle))];
        }
        return ['places' => $places, 'links' => $spec['links']];
    }

    /**
     * @return array{places:list<array{key:string, x:int, y:int, terrain:string}>, links:list<array{0:string,1:string,2:int}>}
     */
    private static function generatedGraph(array $spec, Random $random): array
    {
        $n = $spec['count'];
        $cols = (int)ceil(sqrt($n));
        $places = [];
        for ($i = 0; $i < $n; $i++) {
            $key = 'p' . ($i + 1);
            $places[$key] = ['key' => $key, 'terrain' => '', 'x' => 0, 'y' => 0];
            foreach (['x' => $i % $cols, 'y' => intdiv($i, $cols)] as $axis => $cell) {
                $places[$key][$axis] = $cell * self::GAP + (int)round($random->between(-self::JITTER, self::JITTER));
            }
            $places[$key]['terrain'] = self::draw($spec['terrain'], $random);
        }
        $links = [];
        $near = array_fill_keys(array_keys($places), []);
        $join = function (int $i, int $j) use (&$links, &$near, $places): void {
            [$a, $b] = ['p' . ($i + 1), 'p' . ($j + 1)];
            $weight = max(1, (int)round(hypot($places[$a]['x'] - $places[$b]['x'], $places[$a]['y'] - $places[$b]['y']) / self::GAP));
            $links[] = [$a, $b, $weight];
            $near[$a][$b] = $near[$b][$a] = $weight;
        };
        for ($i = 0; $i < $n; $i++) {
            if (($i + 1) % $cols !== 0 && $i + 1 < $n) {
                $join($i, $i + 1);
            }
            if ($i + $cols < $n) {
                $join($i, $i + $cols);
            }
            if (($i + 1) % $cols !== 0 && $i + $cols + 1 < $n && $random->between(0, 1) < $spec['density']) {
                $join($i, $i + $cols + 1);
            }
        }
        return ['places' => array_values(self::smooth($places, $near, $spec)), 'links' => $links];
    }
}
