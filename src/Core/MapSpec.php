<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * A ruleset's `map` section (docs/RULESETS.md#map): what it may hold, the checks RulesetSchema runs on it and the section
 * with its defaults filled in, which the generator and the game read. A game with no `map` section has no map, and nothing
 * about it changes.
 *
 * The kinds are `grid` (4 or 8 neighbours), `hex` (axial, 6 neighbours) and `graph` (named places and weighted links). The
 * layout is fixed (`layout` rows for a grid or hex map, `places` and `links` for a graph) or generated at the round's start
 * (`width` and `height`, or `count` places, with the `terrain` weights and `smoothing`). Limits: 2,500 cells, 500 places
 * and 5,000 occupants, so a page and a round stay small. A family whose maps are large by nature (the Traders family's universes
 * number their sectors in the thousands) names its own ceiling for the places of a graph, at most MAX_PLACES_LARGE, when it checks and
 * normalizes its section; every other family keeps the 500.
 */
final class MapSpec
{
    public const KINDS = ['grid', 'hex', 'graph'];
    /** How a new empire is placed: far from the others, anywhere, in the order `start.places` lists, or by the ruleset's class. */
    public const MODES = ['spread', 'random', 'fixed', 'class'];
    /**
     * What can stand on a place: an empire (or character, ship), a raider camp, an item that may have an owner, or a unit (one
     * of the many pieces a side moves about the map, as in the Orders family; one to a place).
     */
    public const OCCUPANTS = ['empire', 'camp', 'item', 'unit'];
    public const MAX_CELLS = 2500;
    public const MAX_PLACES = 500;
    /** The most places a graph may have for a family that asks for more than MAX_PLACES (problems() and normalize() take the ceiling). */
    public const MAX_PLACES_LARGE = 5000;
    public const MAX_OCCUPANTS = 5000;
    public const MAX_SIDE = 100;
    public const MAX_TERRAIN = 16;
    public const MAX_SMOOTHING = 5;
    public const MAX_WEIGHT = 100;
    /** The words a place's name template may use. */
    public const NAME_WORDS = ['terrain', 'n', 'x', 'y'];
    public const KEY = '/^[a-z][a-z0-9_]{0,31}$/';
    /** What a ruleset may set under `rules` (batch 4): who may reach whom, how long it takes, and what a player sees. */
    public const RULES = ['attack', 'op', 'travel', 'fog'];
    /** How much of the map a player sees: all of it, what is within sight, or what has been within sight (kept). */
    public const FOG = ['none', 'radius', 'explored'];
    /** The largest distance, in steps or link weights, that a rule may name, and the most minutes a step may take. */
    public const MAX_DISTANCE = 10000;
    public const MAX_STEP_MINUTES = 1440;
    private const KEYS = ['kind', 'width', 'height', 'neighbours', 'count', 'density', 'terrain', 'smoothing', 'name', 'layout',
        'places', 'links', 'start', 'rules'];
    private const REACH_KEYS = ['max_distance', 'adjacent_only', 'range'];
    private const TERRAIN_KEYS = ['weight', 'color', 'start'];
    private const START_KEYS = ['mode', 'per_place', 'places'];
    private const DEFAULT_TERRAIN = ['open' => ['weight' => 1, 'color' => '#9aa987', 'start' => true]];

    /**
     * What is wrong with a `map` section, as [config path, message] pairs; empty when it is good (or not given). With the
     * ruleset's attack type keys and op keys, a `range` that names anything else is a problem too. `$maxPlaces` is the most places
     * a graph may have: MAX_PLACES, or up to MAX_PLACES_LARGE for a family whose maps are that big.
     * @param ?list<string> $attackTypes @param ?list<string> $ops
     * @return list<array{0:string,1:string}>
     */
    public static function problems(mixed $section, ?array $attackTypes = null, ?array $ops = null, int $maxPlaces = self::MAX_PLACES): array
    {
        if ($section === null) {
            return [];
        }
        $maxPlaces = max(self::MAX_PLACES, min(self::MAX_PLACES_LARGE, $maxPlaces));
        $out = [];
        $add = static function (string $path, string $message) use (&$out): void {
            $out[] = ['map' . ($path === '' ? '' : ".$path"), $message];
        };
        if (!is_array($section) || ($section !== [] && array_is_list($section))) {
            $add('', 'must be a list of settings (kind, ...)');
            return $out;
        }
        foreach (array_keys($section) as $k) {
            if (!in_array($k, self::KEYS, true)) {
                $add((string)$k, 'is not a map setting (' . implode(', ', self::KEYS) . ')');
            }
        }
        $kind = $section['kind'] ?? null;
        if (!in_array($kind, self::KINDS, true)) {
            $add('kind', 'must be one of ' . implode(', ', self::KINDS));
            return $out;
        }
        $terrain = self::terrainProblems($section['terrain'] ?? null, $add);
        $keys = array_keys($terrain ?? self::DEFAULT_TERRAIN);
        $named = $kind === 'graph' ? self::graphProblems($section, $keys, $add, $maxPlaces) : self::cellProblems($kind, $section, $keys, $add);
        $generated = $kind === 'graph' ? !isset($section['places']) : !isset($section['layout']);
        if ($generated && max(array_column($terrain ?? self::DEFAULT_TERRAIN, 'weight')) < 1) {
            $add('terrain', 'needs a weight above 0 on at least one terrain, since the map is generated');
        }
        if (isset($section['smoothing']) && (!is_int($section['smoothing']) || $section['smoothing'] < 0 || $section['smoothing'] > self::MAX_SMOOTHING)) {
            $add('smoothing', 'must be a whole number from 0 to ' . self::MAX_SMOOTHING);
        }
        if (isset($section['name']) && !self::nameOk($section['name'])) {
            $add('name', 'must be a short text that may use ' . implode(', ', array_map(static fn(string $w): string => '{' . $w . '}', self::NAME_WORDS)));
        }
        self::startProblems($section['start'] ?? null, $terrain ?? self::DEFAULT_TERRAIN, $named, $add);
        self::rulesProblems($section['rules'] ?? null, ['attack' => $attackTypes, 'op' => $ops], $add);
        return $out;
    }

    /**
     * The terrain types: key => weight (how often the generator draws it), color (#rrggbb) and start (may an empire start here).
     * @return ?array<string,array{weight:int, color:string, start:bool}> null when the section is not given or not a list
     */
    private static function terrainProblems(mixed $terrain, \Closure $add): ?array
    {
        if ($terrain === null) {
            return null;
        }
        if (!is_array($terrain) || $terrain === [] || array_is_list($terrain) || count($terrain) > self::MAX_TERRAIN) {
            $add('terrain', 'must be a list of terrain => settings, at most ' . self::MAX_TERRAIN);
            return null;
        }
        $out = [];
        foreach ($terrain as $key => $def) {
            $p = "terrain.$key";
            $def = $def === [] ? self::DEFAULT_TERRAIN['open'] : $def;
            if (preg_match(self::KEY, (string)$key) !== 1) {
                $add($p, 'is not a short lowercase key');
            }
            if (!is_array($def) || array_is_list($def)) {
                $add($p, 'must be a list of settings (' . implode(', ', self::TERRAIN_KEYS) . ')');
                $def = [];
            }
            foreach (array_keys($def) as $k) {
                if (!in_array($k, self::TERRAIN_KEYS, true)) {
                    $add("$p.$k", 'is not a terrain setting (' . implode(', ', self::TERRAIN_KEYS) . ')');
                }
            }
            if (isset($def['weight']) && (!is_int($def['weight']) || $def['weight'] < 0 || $def['weight'] > self::MAX_WEIGHT)) {
                $add("$p.weight", 'must be a whole number from 0 to ' . self::MAX_WEIGHT);
            }
            if (isset($def['color']) && (!is_string($def['color']) || preg_match('/^#[0-9a-fA-F]{6}$/', $def['color']) !== 1)) {
                $add("$p.color", 'must be a colour such as #8aa070');
            }
            if (isset($def['start']) && !is_bool($def['start'])) {
                $add("$p.start", 'must be true or false');
            }
            $out[(string)$key] = self::terrainOf($def);
        }
        if (!in_array(true, array_column($out, 'start'), true)) {
            $add('terrain', 'needs at least one terrain an empire may start on (start: true)');
        }
        return $out;
    }

    /**
     * A grid or hex map: its size (generated), or its rows (fixed). Returns the keys of its cells.
     * @param list<string> $terrain
     * @return list<string>
     */
    private static function cellProblems(string $kind, array $s, array $terrain, \Closure $add): array
    {
        foreach (['places', 'count', 'density', 'links'] as $k) {
            if (isset($s[$k])) {
                $add($k, 'is for a graph map');
            }
        }
        if (isset($s['neighbours']) && !in_array($s['neighbours'], $kind === 'hex' ? [6] : [4, 8], true)) {
            $add('neighbours', $kind === 'hex' ? 'is 6 for a hex map' : 'must be 4 or 8');
        }
        $rows = null;
        if (isset($s['layout'])) {
            $rows = self::rows($s['layout'], $terrain, $add);
        }
        $w = $rows === null ? ($s['width'] ?? null) : count($rows[0] ?? []);
        $h = $rows === null ? ($s['height'] ?? null) : count($rows);
        if ($rows !== null) {
            foreach (['width' => $w, 'height' => $h] as $k => $v) {
                if (isset($s[$k]) && $s[$k] !== $v) {
                    $add($k, "is $s[$k] but the layout is $v");
                }
            }
        }
        foreach (['width' => $w, 'height' => $h] as $k => $v) {
            if (!is_int($v) || $v < 1 || $v > self::MAX_SIDE) {
                $add($k, 'must be a whole number from 1 to ' . self::MAX_SIDE);
                return [];
            }
        }
        if ($w * $h > self::MAX_CELLS) {
            $add('width', 'and height make ' . $w * $h . ' cells, over the ' . self::MAX_CELLS . ' a map may have');
            return [];
        }
        $keys = [];
        for ($r = 0; $r < $h; $r++) {
            for ($c = 0; $c < $w; $c++) {
                $keys[] = $c . '_' . $r;
            }
        }
        return $keys;
    }

    /**
     * The rows of a fixed grid or hex layout: each a list of terrain keys or a text of them split by spaces, all as long as the
     * first. @param list<string> $terrain @return ?list<list<string>>
     */
    private static function rows(mixed $layout, array $terrain, \Closure $add): ?array
    {
        $rows = [];
        foreach (is_array($layout) && array_is_list($layout) ? $layout : [] as $i => $row) {
            $row = is_string($row) ? preg_split('/\s+/', trim($row), -1, PREG_SPLIT_NO_EMPTY) : $row;
            if (!is_array($row) || !array_is_list($row) || $row === [] || count($row) !== count($rows[0] ?? $row)) {
                $add("layout.$i", 'must be a row of terrain keys, as long as the first');
                return null;
            }
            foreach ($row as $key) {
                if (!is_string($key) || !in_array($key, $terrain, true)) {
                    $add("layout.$i", "names the terrain '" . (is_scalar($key) ? $key : '?') . "', which the terrain section does not have");
                    return null;
                }
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            $add('layout', 'must be a list of rows, each a list of terrain keys or a text of them');
            return null;
        }
        return $rows;
    }

    /**
     * A graph map: either `count` places to generate (with an optional `density` of extra links) or the places themselves with
     * their links. Returns the keys of its places.
     * @param list<string> $terrain
     * @return list<string>
     */
    private static function graphProblems(array $s, array $terrain, \Closure $add, int $maxPlaces): array
    {
        foreach (['width', 'height', 'neighbours', 'layout'] as $k) {
            if (isset($s[$k])) {
                $add($k, 'is for a grid or hex map');
            }
        }
        if (isset($s['places']) === isset($s['count'])) {
            $add('places', 'or count is needed, and only one: the places themselves, or how many to generate');
            return [];
        }
        if (isset($s['count'])) {
            if (isset($s['links'])) {
                $add('links', 'is for a graph with places of its own (a generated graph makes its own links)');
            }
            if (!is_int($s['count']) || $s['count'] < 2 || $s['count'] > $maxPlaces) {
                $add('count', 'must be a whole number from 2 to ' . $maxPlaces);
                return [];
            }
            if (isset($s['density']) && (!(is_int($s['density']) || is_float($s['density'])) || $s['density'] < 0 || $s['density'] > 1)) {
                $add('density', 'must be a number from 0 to 1');
            }
            return array_map(static fn(int $i): string => 'p' . $i, range(1, $s['count']));
        }
        if (isset($s['density'])) {
            $add('density', 'is for a generated graph (count)');
        }
        $places = $s['places'];
        if (!is_array($places) || $places === [] || array_is_list($places) || count($places) > $maxPlaces) {
            $add('places', 'must be a list of place => settings (terrain, x, y), at most ' . $maxPlaces);
            return [];
        }
        foreach ($places as $key => $def) {
            $p = "places.$key";
            if (preg_match(self::KEY, (string)$key) !== 1) {
                $add($p, 'is not a short lowercase key');
            }
            if (!is_array($def) || ($def !== [] && array_is_list($def))) {
                $add($p, 'must be a list of settings (terrain, x, y)');
                continue;
            }
            foreach (array_keys($def) as $k) {
                if (!in_array($k, ['terrain', 'x', 'y'], true)) {
                    $add("$p.$k", 'is not a place setting (terrain, x, y)');
                }
            }
            if (isset($def['terrain']) && !in_array($def['terrain'], $terrain, true)) {
                $add("$p.terrain", 'is not one of the terrain this map defines');
            }
            foreach (['x', 'y'] as $k) {
                if (isset($def[$k]) && (!is_int($def[$k]) || $def[$k] < -10000 || $def[$k] > 10000)) {
                    $add("$p.$k", 'must be a whole number from -10000 to 10000');
                }
            }
            if (isset($def['x']) !== isset($def['y'])) {
                $add($p, 'needs both x and y, or neither');
            }
        }
        $keys = array_map('strval', array_keys($places));
        self::linkProblems($s['links'] ?? [], $keys, $add);
        return $keys;
    }

    /** @param list<string> $keys the places */
    private static function linkProblems(mixed $links, array $keys, \Closure $add): void
    {
        if (!is_array($links) || !array_is_list($links)) {
            $add('links', 'must be a list of [place, place, weight]');
            return;
        }
        $seen = [];
        foreach ($links as $i => $l) {
            $p = "links.$i";
            if (!is_array($l) || !array_is_list($l) || count($l) < 2 || count($l) > 3 || !in_array($l[0], $keys, true) || !in_array($l[1], $keys, true)) {
                $add($p, 'must be [place, place] or [place, place, weight] of this map\'s places');
            } elseif ($l[0] === $l[1]) {
                $add($p, 'joins a place to itself');
            } elseif (isset($seen[min($l[0], $l[1]) . '|' . max($l[0], $l[1])])) {
                $add($p, 'is a second link between ' . $l[0] . ' and ' . $l[1]);
            } elseif (isset($l[2]) && (!is_int($l[2]) || $l[2] < 1 || $l[2] > self::MAX_WEIGHT)) {
                $add($p, 'has a weight that must be a whole number from 1 to ' . self::MAX_WEIGHT);
            } else {
                $seen[min($l[0], $l[1]) . '|' . max($l[0], $l[1])] = true;
            }
        }
    }

    /** The placement: how, how many empires to a place and, for `fixed`, where. @param array<string,array<string,mixed>> $terrain @param list<string> $places */
    private static function startProblems(mixed $start, array $terrain, array $places, \Closure $add): void
    {
        if ($start === null) {
            return;
        }
        if (!is_array($start) || ($start !== [] && array_is_list($start))) {
            $add('start', 'must be a list of settings (' . implode(', ', self::START_KEYS) . ')');
            return;
        }
        foreach (array_keys($start) as $k) {
            if (!in_array($k, self::START_KEYS, true)) {
                $add("start.$k", 'is not a placement setting (' . implode(', ', self::START_KEYS) . ')');
            }
        }
        if (isset($start['mode']) && !in_array($start['mode'], self::MODES, true)) {
            $add('start.mode', 'must be one of ' . implode(', ', self::MODES));
        }
        if (isset($start['per_place']) && (!is_int($start['per_place']) || $start['per_place'] < 1 || $start['per_place'] > self::MAX_WEIGHT)) {
            $add('start.per_place', 'must be a whole number from 1 to ' . self::MAX_WEIGHT);
        }
        if (($start['mode'] ?? null) === 'fixed' && ($start['places'] ?? []) === []) {
            $add('start.places', 'is needed with the mode fixed: the places empires start on, in order');
        }
        if (!isset($start['places'])) {
            return;
        }
        if (!is_array($start['places']) || !array_is_list($start['places'])) {
            $add('start.places', 'must be a list of place keys');
            return;
        }
        foreach ($start['places'] as $key) {
            if (!is_string($key) || ($places !== [] && !in_array($key, $places, true))) {
                $add('start.places', "names '" . (is_scalar($key) ? $key : '?') . "', which is not a place of this map");
            }
        }
    }

    /**
     * The map's rules (docs/RULESETS.md#map-rules): `attack` and `op` (reach: `max_distance`, `adjacent_only` and a `range` for
     * single attack types or ops), `travel` (`minutes_per_step`) and `fog` (`mode` and, for the modes that need one, `radius`).
     * @param array<string,?list<string>> $keys the attack type keys and op keys a `range` may name (null: not checked)
     */
    private static function rulesProblems(mixed $rules, array $keys, \Closure $add): void
    {
        if ($rules === null) {
            return;
        }
        if (!is_array($rules) || ($rules !== [] && array_is_list($rules))) {
            $add('rules', 'must be a list of settings (' . implode(', ', self::RULES) . ')');
            return;
        }
        foreach ($rules as $k => $v) {
            $p = "rules.$k";
            if (!in_array($k, self::RULES, true)) {
                $add($p, 'is not a map rule (' . implode(', ', self::RULES) . ')');
            } elseif (!is_array($v) || ($v !== [] && array_is_list($v))) {
                $add($p, 'must be a list of settings');
            } elseif ($k === 'attack' || $k === 'op') {
                self::reachProblems($v, $p, $keys[$k] ?? null, $k === 'attack' ? 'attack type' : 'op', $add);
            } elseif ($k === 'travel') {
                self::allowOnly($v, ['minutes_per_step'], $p, $add);
                if (isset($v['minutes_per_step']) && !self::whole($v['minutes_per_step'], self::MAX_STEP_MINUTES)) {
                    $add("$p.minutes_per_step", 'must be a whole number of minutes from 0 to ' . self::MAX_STEP_MINUTES);
                }
            } else {
                self::fogProblems($v, $p, $add);
            }
        }
    }

    /** @param array<string,mixed> $r @param ?list<string> $names the keys a range may name */
    private static function reachProblems(array $r, string $p, ?array $names, string $what, \Closure $add): void
    {
        self::allowOnly($r, self::REACH_KEYS, $p, $add);
        if (isset($r['max_distance']) && !self::whole($r['max_distance'], self::MAX_DISTANCE)) {
            $add("$p.max_distance", 'must be a whole number from 0 to ' . self::MAX_DISTANCE . ' (steps, or link weight on a graph)');
        }
        if (isset($r['adjacent_only']) && !is_bool($r['adjacent_only'])) {
            $add("$p.adjacent_only", 'must be true or false');
        }
        if (!isset($r['range'])) {
            return;
        }
        if (!is_array($r['range']) || ($r['range'] !== [] && array_is_list($r['range']))) {
            $add("$p.range", "must be a list of $what => range");
            return;
        }
        foreach ($r['range'] as $key => $range) {
            if ($names !== null && !in_array((string)$key, $names, true)) {
                $add("$p.range.$key", "is not one of this ruleset's {$what}s");
            }
            if (!self::whole($range, self::MAX_DISTANCE) && !in_array($range, ['adjacent', 'any'], true)) {
                $add("$p.range.$key", 'must be a distance (a whole number from 0), "adjacent" or "any"');
            }
        }
    }

    /** @param array<string,mixed> $f */
    private static function fogProblems(array $f, string $p, \Closure $add): void
    {
        self::allowOnly($f, ['mode', 'radius'], $p, $add);
        $mode = $f['mode'] ?? 'none';
        if (!in_array($mode, self::FOG, true)) {
            $add("$p.mode", 'must be one of ' . implode(', ', self::FOG));
            return;
        }
        if (isset($f['radius']) && !self::whole($f['radius'], self::MAX_DISTANCE)) {
            $add("$p.radius", 'must be a whole number from 0 to ' . self::MAX_DISTANCE . ' (steps, or link weight on a graph)');
        } elseif ($mode !== 'none' && !isset($f['radius'])) {
            $add("$p.radius", "is needed with the mode $mode: how far a player sees");
        } elseif ($mode === 'none' && isset($f['radius'])) {
            $add("$p.radius", 'is for the modes radius and explored');
        }
    }

    /** @param array<string,mixed> $values @param list<string> $allowed */
    private static function allowOnly(array $values, array $allowed, string $p, \Closure $add): void
    {
        foreach (array_keys($values) as $k) {
            if (!in_array($k, $allowed, true)) {
                $add("$p.$k", 'is not a setting here (' . implode(', ', $allowed) . ')');
            }
        }
    }

    private static function whole(mixed $v, int $max): bool
    {
        return is_int($v) && $v >= 0 && $v <= $max;
    }

    /**
     * The `rules` of a valid section with their defaults: nothing limits reach, travel costs no time, nobody is in the fog. An
     * `op` setting left out is null and follows the `attack` one. A `range` is {max: the farthest, or null for no limit,
     * adjacent: only the places next to it}.
     * @return array{attack:array{max_distance:?int, adjacent_only:bool, range:array<string,array{max:?int, adjacent:bool}>},
     *   op:array{max_distance:?int, adjacent_only:?bool, range:array<string,array{max:?int, adjacent:bool}>},
     *   travel:array{minutes_per_step:int}, fog:array{mode:string, radius:?int}}
     */
    private static function rulesOf(mixed $rules): array
    {
        $rules = is_array($rules) ? $rules : [];
        $reach = static function (mixed $r): array {
            $r = is_array($r) ? $r : [];
            $range = [];
            foreach (is_array($r['range'] ?? null) ? $r['range'] : [] as $key => $v) {
                $range[(string)$key] = ['max' => is_int($v) ? $v : null, 'adjacent' => $v === 'adjacent'];
            }
            return ['max_distance' => isset($r['max_distance']) ? (int)$r['max_distance'] : null,
                'adjacent_only' => isset($r['adjacent_only']) ? (bool)$r['adjacent_only'] : null, 'range' => $range];
        };
        $attack = $reach($rules['attack'] ?? null);
        $attack['adjacent_only'] ??= false;
        $fog = is_array($rules['fog'] ?? null) ? $rules['fog'] : [];
        return ['attack' => $attack, 'op' => $reach($rules['op'] ?? null),
            'travel' => ['minutes_per_step' => (int)($rules['travel']['minutes_per_step'] ?? 0)],
            'fog' => ['mode' => (string)($fog['mode'] ?? 'none'), 'radius' => isset($fog['radius']) ? (int)$fog['radius'] : null]];
    }


    private static function nameOk(mixed $name): bool
    {
        if (!is_string($name) || $name === '' || mb_strlen($name) > 64 || preg_match('/[<>"]/', $name) === 1) {
            return false;
        }
        preg_match_all('/\{([^{}]*)\}/', $name, $m);
        return array_diff($m[1], self::NAME_WORDS) === [];
    }

    /** @param array<string,mixed> $def @return array{weight:int, color:string, start:bool} */
    private static function terrainOf(array $def): array
    {
        return ['weight' => is_int($def['weight'] ?? null) ? $def['weight'] : 1,
            'color' => is_string($def['color'] ?? null) ? strtolower($def['color']) : '#9aa987',
            'start' => ($def['start'] ?? true) !== false];
    }

    /**
     * The section with its defaults filled in, or null for a ruleset with no map (or one that is not whole: the schema has
     * refused that). `layout` is the fixed rows of a grid or hex map (rows of terrain keys) or null; `places` and `links` are
     * a fixed graph's (x and y null where the ruleset gave none: the generator spaces them on a circle); `count` is the
     * places of a generated graph, and `max_places` the ceiling the section was checked against ($maxPlaces), which a layout that a
     * ruleset class makes is held to as well (MapGenerator::problems()).
     * @return ?array{kind:string, width:int, height:int, neighbours:int, count:int, density:float, max_places:int,
     *   terrain:array<string,array{weight:int, color:string, start:bool}>, smoothing:int, name:string,
     *   layout:?list<list<string>>, places:?array<string,array{terrain:string, x:?int, y:?int}>,
     *   links:list<array{0:string,1:string,2:int}>,
     *   start:array{mode:string, per_place:int, places:list<string>}, rules:array<string,mixed>}
     */
    public static function normalize(mixed $section, int $maxPlaces = self::MAX_PLACES): ?array
    {
        $maxPlaces = max(self::MAX_PLACES, min(self::MAX_PLACES_LARGE, $maxPlaces));
        if (!is_array($section) || self::problems($section, null, null, $maxPlaces) !== []) {
            return null;
        }
        $kind = (string)$section['kind'];
        $terrain = [];
        foreach (is_array($section['terrain'] ?? null) ? $section['terrain'] : self::DEFAULT_TERRAIN as $key => $def) {
            $terrain[(string)$key] = self::terrainOf(is_array($def) ? $def : []);
        }
        $rows = null;
        foreach (is_array($section['layout'] ?? null) ? $section['layout'] : [] as $row) {
            $rows[] = is_array($row) ? array_map('strval', $row) : (preg_split('/\s+/', trim((string)$row), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        }
        $places = null;
        foreach (is_array($section['places'] ?? null) ? $section['places'] : [] as $key => $def) {
            $places[(string)$key] = ['terrain' => (string)($def['terrain'] ?? array_key_first($terrain)),
                'x' => isset($def['x']) ? (int)$def['x'] : null, 'y' => isset($def['y']) ? (int)$def['y'] : null];
        }
        $start = is_array($section['start'] ?? null) ? $section['start'] : [];
        return ['kind' => $kind,
            'width' => $rows !== null ? count($rows[0]) : (int)($section['width'] ?? 0),
            'height' => $rows !== null ? count($rows) : (int)($section['height'] ?? 0),
            'neighbours' => $kind === 'hex' ? 6 : ($kind === 'grid' ? (int)($section['neighbours'] ?? 4) : 0),
            'count' => $places !== null ? count($places) : (int)($section['count'] ?? 0),
            'density' => (float)($section['density'] ?? 0.15),
            'max_places' => $maxPlaces,
            'terrain' => $terrain,
            'smoothing' => (int)($section['smoothing'] ?? 0),
            'name' => is_string($section['name'] ?? null) ? $section['name'] : '{terrain} {n}',
            'layout' => $rows, 'places' => $places,
            'links' => array_map(static fn(array $l): array => [(string)$l[0], (string)$l[1], (int)($l[2] ?? 1)],
                is_array($section['links'] ?? null) ? $section['links'] : []),
            'start' => ['mode' => (string)($start['mode'] ?? 'spread'), 'per_place' => (int)($start['per_place'] ?? 1),
                'places' => array_map('strval', is_array($start['places'] ?? null) ? $start['places'] : [])],
            'rules' => self::rulesOf($section['rules'] ?? null)];
    }
}
