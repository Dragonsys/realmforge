<?php

declare(strict_types=1);

namespace RealmForge\Orders\Rulesets;

use RealmForge\Core\ComputerSettings;
use RealmForge\Core\GamePaths;
use RealmForge\Core\MapSpec;
use RealmForge\Core\Rulesets;
use RealmForge\Orders\OrdersFamily;
use RealmForge\Orders\Computer\OrdersStrategy;
use RealmForge\Orders\OrdersPaths;
use RealmForge\Orders\SideService;

/**
 * The shape of an Orders ruleset's config (rulesets/<key>/config.php), and the checks that catch a bad file before a game runs on
 * it (docs/ORDERS_PLAN.md#the-family-contract). validate() returns a list of problems, each naming the config path
 * ("units.footsoldier.power must be ..."), so a mistake in a balance change shows up as one clear line rather than a broken
 * round; an empty list means the file is good.
 *
 * The family's own sections (`turns`, `sides`, `units`, `orders`, `resolution`, `idle`, `reports`, `score`, `rankings`) and the core's `map`
 * are checked in full, and so are the cross-references between them: a seat starts on a place that is on the map, with a unit
 * type that may enter its terrain, and a unit may enter only terrain the map has. The core's page sections (`navigation`,
 * `layout`, `theme`, `themes`, `images`, `messages`, `modules`, `round`) are checked for their shape only for now; the paths are
 * checked against the family's pages.
 */
final class OrdersRulesetSchema
{
    /** The top-level settings a config may have. */
    public const SECTIONS = ['key', 'name', 'tagline', 'family', 'version', 'class', 'turns', 'sides', 'units', 'orders', 'resolution',
        'idle', 'reports', 'score', 'rankings', 'map', 'round', 'messages', 'navigation', 'paths', 'layout', 'theme', 'themes', 'default_theme',
        'images', 'modules', 'computer'];

    /** The sections that make it a game and not only an identity. */
    public const GAME_SECTIONS = ['turns', 'sides', 'units', 'orders', 'resolution', 'idle', 'reports', 'score', 'map'];

    /** The order types every Orders game has; a ruleset's extra types may not reuse them. */
    public const CORE_ORDERS = ['hold', 'move', 'support'];

    /** A turn is a whole number of hours that divides the day, so its deadlines fall on the same hours every day. */
    public const LENGTHS = [1, 2, 3, 4, 6, 8, 12, 24];

    /** Whom an extra order type is given to: a unit, or a side as a whole. */
    public const SCOPES = ['unit', 'side'];

    /** Whether an order a side gives without a unit names a place. */
    public const SIDE_PLACES = ['required', 'optional', 'none'];

    /** Where an order given to a unit may aim: no place, a place next to the unit, or any place of the map. */
    public const UNIT_PLACES = ['none', 'adjacent', 'any'];

    public const MODES = ['seats', 'spawn'];
    public const DISLODGED = ['destroy', 'retreat'];
    public const REVEAL = ['all', 'seen', 'none'];
    public const KEEP = ['round'];
    public const TIEBREAK = ['units', 'none'];

    /** Keys inside a section: short lowercase words. */
    public const ITEM_KEY = '/^[a-z][a-z0-9_]{0,31}$/';

    /** The most a unit's power, a retreat list or a side's scoring may be. */
    private const MAX_POWER = 99;
    private const MAX_RETREAT = 8;
    private const MAX_SIDES = 200;
    private const MAX_PER_TURN = 20;

    /** @var list<string> */
    private array $errors = [];

    /** @return list<string> problems with the identity part, which every ruleset file must have */
    public function identity(array $c): array
    {
        $this->errors = [];
        $this->checkIdentity($c);
        return $this->errors;
    }

    /** Whether the config is still only an identity (a ruleset whose game is not written yet). */
    public function identityOnly(array $c): bool
    {
        return array_intersect(self::GAME_SECTIONS, array_keys($c)) === [];
    }

    /** @return list<string> every problem in a whole ruleset; empty when it is playable */
    public function validate(array $c): array
    {
        $this->errors = [];
        $this->checkIdentity($c);
        foreach (array_keys($c) as $k) {
            if (!in_array($k, self::SECTIONS, true)) {
                $this->error((string)$k, 'is not a setting of an Orders ruleset (' . implode(', ', self::SECTIONS) . ')');
            }
        }
        $this->checkTurns($c['turns'] ?? null);
        $map = $this->checkMap($c['map'] ?? null);
        $terrain = $map === null ? null : array_keys($map['terrain']);
        $units = $this->checkUnits($c['units'] ?? null, $terrain);
        $this->checkSides($c['sides'] ?? null, $units, $map);
        $this->checkOrders($c['orders'] ?? null);
        $this->checkResolution($c['resolution'] ?? null);
        $this->checkIdle($c['idle'] ?? null);
        $this->checkReports($c['reports'] ?? null);
        $this->checkScore($c['score'] ?? null);
        $this->checkRankings($c['rankings'] ?? null);
        $this->checkCore($c);
        $this->checkComputer($c['computer'] ?? null, $map, $c['orders'] ?? null);
        return $this->errors;
    }

    // ------------------------------------------------------------------ identity

    private function checkIdentity(array $c): void
    {
        if (!is_string($c['key'] ?? null) || preg_match(Rulesets::KEY_PATTERN, $c['key']) !== 1) {
            $this->error('key', 'must be a short lowercase word');
        }
        foreach (['name', 'tagline'] as $field) {
            if (!is_string($c[$field] ?? null) || trim($c[$field]) === '') {
                $this->error($field, 'must be text');
            }
        }
        if (($c['family'] ?? null) !== OrdersFamily::KEY) {
            $this->error('family', 'must be ' . OrdersFamily::KEY . ' (this schema checks Orders rulesets)');
        }
    }

    // ------------------------------------------------------------------ turns

    private function checkTurns(mixed $turns): void
    {
        if (!$this->settings($turns, 'turns', ['hour', 'length_hours', 'first_window_hours', 'lock_seconds'], true)) {
            return;
        }
        $this->int($turns, 'hour', 'turns', 0, true, 23);
        $length = $turns['length_hours'] ?? 24;
        if (!is_int($length) || !in_array($length, self::LENGTHS, true)) {
            $this->error('turns.length_hours', 'must be one of ' . implode(', ', self::LENGTHS) . ' (a turn must divide the day, so its deadlines keep the same hours)');
            $length = 24;
        }
        $this->int($turns, 'first_window_hours', 'turns', 0, false, 24);
        $this->int($turns, 'lock_seconds', 'turns', 0, false, $length * 3600 - 1);
    }

    // ------------------------------------------------------------------ map

    /**
     * The `map` section: the core's checks, and the Orders family needs one, since units stand on it.
     * @return ?array<string,mixed> the normalised map, or null when it is missing or wrong
     */
    private function checkMap(mixed $map): ?array
    {
        if ($map === null) {
            $this->error('map', 'is missing (units stand on the map)');
            return null;
        }
        $problems = MapSpec::problems($map);
        foreach ($problems as [$path, $message]) {
            $this->error($path, $message);
        }
        return $problems === [] ? MapSpec::normalize($map) : null;
    }

    /**
     * The keys of a map's places and, where the ruleset fixes the layout, the terrain of each; null terrain where it is generated.
     * @param array<string,mixed> $spec the normalised map
     * @return array{keys:list<string>, terrain:?array<string,string>}
     */
    public static function places(array $spec): array
    {
        if ($spec['kind'] === 'graph') {
            if ($spec['places'] !== null) {
                return ['keys' => array_map('strval', array_keys($spec['places'])), 'terrain' => array_map(
                    static fn(array $p): string => (string)$p['terrain'], $spec['places'])];
            }
            return ['keys' => array_map(static fn(int $i): string => 'p' . $i, range(1, max(1, $spec['count']))), 'terrain' => null];
        }
        $keys = [];
        $terrain = [];
        for ($r = 0; $r < $spec['height']; $r++) {
            for ($c = 0; $c < $spec['width']; $c++) {
                $keys[] = $c . '_' . $r;
                if ($spec['layout'] !== null) {
                    $terrain[$c . '_' . $r] = (string)$spec['layout'][$r][$c];
                }
            }
        }
        return ['keys' => $keys, 'terrain' => $spec['layout'] !== null ? $terrain : null];
    }

    // ------------------------------------------------------------------ units

    /**
     * @param ?list<string> $terrain the map's terrain keys, or null when the map is not usable
     * @return array<string,array<string,mixed>> the unit types as they were written, by key (those that are well formed)
     */
    private function checkUnits(mixed $units, ?array $terrain): array
    {
        if (!is_array($units) || $units === [] || array_is_list($units)) {
            $this->error('units', $units === null ? 'is missing' : 'must be a list of unit type => settings (power, moves, terrain, limit)');
            return [];
        }
        $ok = [];
        foreach ($units as $key => $def) {
            $p = "units.$key";
            if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['power', 'moves', 'terrain', 'limit'], false)) {
                continue;
            }
            $this->int($def, 'power', $p, 1, false, self::MAX_POWER);
            if (array_key_exists('moves', $def) && !is_bool($def['moves'])) {
                $this->error("$p.moves", 'must be true or false');
            }
            if (array_key_exists('limit', $def) && $def['limit'] !== null) {
                $this->int($def, 'limit', $p, 1, true, self::MAX_SIDES * 10);
            }
            if (array_key_exists('terrain', $def)) {
                $this->terrainList($def['terrain'], "$p.terrain", $terrain);
            }
            $ok[(string)$key] = $def;
        }
        return $ok;
    }

    /** @param ?list<string> $terrain */
    private function terrainList(mixed $list, string $path, ?array $terrain): void
    {
        if (!is_array($list) || $list === [] || !array_is_list($list)) {
            $this->error($path, 'must be a list of the terrain this unit may enter');
            return;
        }
        foreach ($list as $t) {
            if (!is_string($t) || ($terrain !== null && !in_array($t, $terrain, true))) {
                $this->error($path, "names '" . (is_scalar($t) ? (string)$t : '?') . "', which is not terrain of the map");
            }
        }
        if (count(array_unique(array_map('strval', $list))) !== count($list)) {
            $this->error($path, 'names a terrain twice');
        }
    }

    // ------------------------------------------------------------------ sides

    /**
     * @param array<string,array<string,mixed>> $units
     * @param ?array<string,mixed> $map the normalised map, or null when it is not usable
     */
    private function checkSides(mixed $sides, array $units, ?array $map): void
    {
        if (!$this->settings($sides, 'sides', ['mode', 'seats', 'spawn', 'max', 'rename_units', 'min_to_win'], true)) {
            return;
        }
        if (array_key_exists('rename_units', $sides) && !is_bool($sides['rename_units'])) {
            $this->error('sides.rename_units', 'must be true or false');
        }
        $this->int($sides, 'min_to_win', 'sides', 1, false, self::MAX_SIDES);
        $mode = $sides['mode'] ?? null;
        if (!in_array($mode, self::MODES, true)) {
            $this->error('sides.mode', 'must be one of ' . implode(', ', self::MODES));
            return;
        }
        $where = $map === null ? ['keys' => [], 'terrain' => null] : self::places($map);
        if ($mode === 'seats') {
            foreach (['spawn', 'max'] as $k) {
                if (array_key_exists($k, $sides)) {
                    $this->error("sides.$k", 'is for the mode spawn (a game with seats has as many sides as seats)');
                }
            }
            $this->checkSeats($sides['seats'] ?? null, $units, $where, $map !== null);
            if (is_int($sides['min_to_win'] ?? null) && is_array($sides['seats'] ?? null) && $sides['min_to_win'] > count($sides['seats'])) {
                $this->error('sides.min_to_win', 'asks for more sides than the ' . count($sides['seats']) . ' seats, so no round could ever be won');
            }
            return;
        }
        if (array_key_exists('seats', $sides)) {
            $this->error('sides.seats', 'is for the mode seats');
        }
        $spawn = $sides['spawn'] ?? null;
        if (!is_array($spawn) || $spawn === [] || !array_is_list($spawn)) {
            $this->error('sides.spawn', 'is needed with the mode spawn: the list of unit types a new side starts with');
        } else {
            $count = [];
            foreach ($spawn as $type) {
                if (!is_string($type) || !isset($units[$type])) {
                    $this->error('sides.spawn', "names '" . (is_scalar($type) ? (string)$type : '?') . "', which is not a unit type");
                } else {
                    $count[$type] = ($count[$type] ?? 0) + 1;
                }
            }
            foreach ($count as $type => $n) {
                if (isset($units[$type]['limit']) && $n > $units[$type]['limit']) {
                    $this->error('sides.spawn', "gives a side $n of $type, and its limit is {$units[$type]['limit']}");
                }
            }
        }
        if (array_key_exists('max', $sides)) {
            $this->int($sides, 'max', 'sides', 1, true, self::MAX_SIDES);
            if (is_int($sides['max'] ?? null) && is_array($spawn) && $map !== null && $where['keys'] !== []
                && $sides['max'] * count($spawn) > count($where['keys'])) {
                $this->error('sides.max', 'sides of ' . count($spawn) . ' units would not fit on the ' . count($where['keys']) . ' places of the map');
            }
            if (is_int($sides['max'] ?? null) && is_int($sides['min_to_win'] ?? null) && $sides['min_to_win'] > $sides['max']) {
                $this->error('sides.min_to_win', 'asks for more sides than sides.max allows, so no round could ever be won');
            }
        }
    }

    /**
     * @param array<string,array<string,mixed>> $units
     * @param array{keys:list<string>, terrain:?array<string,string>} $where
     */
    private function checkSeats(mixed $seats, array $units, array $where, bool $mapOk): void
    {
        if (!is_array($seats) || $seats === [] || array_is_list($seats)) {
            $this->error('sides.seats', 'is needed with the mode seats: a list of seat => settings (start)');
            return;
        }
        if (count($seats) > self::MAX_SIDES) {
            $this->error('sides.seats', 'may hold at most ' . self::MAX_SIDES . ' seats');
        }
        $taken = [];
        foreach ($seats as $seat => $def) {
            $p = "sides.seats.$seat";
            if (preg_match(self::ITEM_KEY, (string)$seat) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['start'], true)) {
                continue;
            }
            $start = $def['start'] ?? null;
            if (!is_array($start) || $start === [] || array_is_list($start)) {
                $this->error("$p.start", 'must be a list of place => unit type, at least one');
                continue;
            }
            $count = [];
            foreach ($start as $place => $type) {
                $place = (string)$place;
                if ($mapOk && !in_array($place, $where['keys'], true)) {
                    $this->error("$p.start", "names '$place', which is not a place of the map");
                    continue;
                }
                if (isset($taken[$place])) {
                    $this->error("$p.start", "puts a unit on '$place', where seat {$taken[$place]} starts too (a place holds one unit)");
                }
                $taken[$place] = (string)$seat;
                if (!is_string($type) || !isset($units[$type])) {
                    $this->error("$p.start.$place", "names '" . (is_scalar($type) ? (string)$type : '?') . "', which is not a unit type");
                    continue;
                }
                $count[$type] = ($count[$type] ?? 0) + 1;
                $ground = $where['terrain'][$place] ?? null;
                $enter = $units[$type]['terrain'] ?? null;
                if ($ground !== null && is_array($enter) && !in_array($ground, $enter, true)) {
                    $this->error("$p.start.$place", "puts $type on $ground, which that unit type may not enter");
                }
            }
            foreach ($count as $type => $n) {
                if (isset($units[$type]['limit']) && $n > $units[$type]['limit']) {
                    $this->error("$p.start", "gives the seat $n of $type, and its limit is {$units[$type]['limit']}");
                }
            }
        }
    }

    // ------------------------------------------------------------------ orders, resolution, idle, reports, score

    private function checkOrders(mixed $orders): void
    {
        if ($orders === null || !$this->settings($orders, 'orders', ['support', 'extra'], false)) {
            return;
        }
        if (array_key_exists('support', $orders)) {
            if ($this->settings($orders['support'], 'orders.support', ['enabled', 'foreign'], false)) {
                foreach (['enabled', 'foreign'] as $k) {
                    if (array_key_exists($k, $orders['support']) && !is_bool($orders['support'][$k])) {
                        $this->error("orders.support.$k", 'must be true or false');
                    }
                }
            }
        }
        if (array_key_exists('extra', $orders)) {
            $extra = $orders['extra'];
            if (!is_array($extra) || !array_is_list($extra)) {
                $this->error('orders.extra', 'must be a list of extra order types');
                return;
            }
            $named = [];
            foreach ($extra as $entry) {
                $type = is_array($entry) ? $this->checkExtraType($entry) : $entry;
                if (!is_string($type) || preg_match(self::ITEM_KEY, $type) !== 1) {
                    $this->error('orders.extra', 'names an order type that is not a short lowercase key');
                } elseif (in_array($type, self::CORE_ORDERS, true)) {
                    $this->error('orders.extra', "names '$type', which every Orders game has already"
                        . (is_array($entry) && ($entry['scope'] ?? null) === 'side' ? ', so it cannot be given side scope' : ''));
                } else {
                    $named[] = $type;
                }
            }
            if (count(array_unique($named)) !== count($named)) {
                $this->error('orders.extra', 'names an order type twice');
            }
        }
    }

    /**
     * One extra order type written as a list of settings: its `type`, the `place` it takes and, for an order a side gives without a unit
     * (`scope` side), how many of it a side may give in a turn (`per_turn`). A side's order takes its place as `required`, `optional` or
     * `none`; an order given to a unit as `none`, `adjacent` (a place next to the unit) or `any` (any place of the map).
     * @param array<mixed> $entry
     * @return mixed the type's key as written, for the checks every key gets
     */
    private function checkExtraType(array $entry): mixed
    {
        if (!$this->settings($entry, 'orders.extra', ['type', 'scope', 'place', 'per_turn'], true)) {
            return null;
        }
        $scope = $entry['scope'] ?? 'unit';
        if (!in_array($scope, self::SCOPES, true)) {
            $this->error('orders.extra.scope', 'must be one of ' . implode(', ', self::SCOPES));
        } elseif ($scope === 'unit') {
            if (array_key_exists('place', $entry) && !in_array($entry['place'], self::UNIT_PLACES, true)) {
                $this->error('orders.extra.place', 'must be one of ' . implode(', ', self::UNIT_PLACES) . ' for an order given to a unit');
            }
            if (array_key_exists('per_turn', $entry)) {
                $this->error('orders.extra.per_turn', 'is only for an order with side scope; a unit has one order a turn');
            }
        } else {
            if (array_key_exists('place', $entry) && !in_array($entry['place'], self::SIDE_PLACES, true)) {
                $this->error('orders.extra.place', 'must be one of ' . implode(', ', self::SIDE_PLACES));
            }
            $this->int($entry, 'per_turn', 'orders.extra', 1, false, self::MAX_PER_TURN);
        }
        return $entry['type'] ?? null;
    }

    private function checkResolution(mixed $r): void
    {
        if ($r === null || !$this->settings($r, 'resolution', ['dislodged', 'retreat'], false)) {
            return;
        }
        if (array_key_exists('dislodged', $r) && !in_array($r['dislodged'], self::DISLODGED, true)) {
            $this->error('resolution.dislodged', 'must be one of ' . implode(', ', self::DISLODGED));
        }
        if (array_key_exists('retreat', $r) && $this->settings($r['retreat'], 'resolution.retreat', ['max_choices'], false)) {
            $this->int($r['retreat'], 'max_choices', 'resolution.retreat', 1, false, self::MAX_RETREAT);
        }
    }

    private function checkIdle(mixed $idle): void
    {
        if ($idle === null || !$this->settings($idle, 'idle', ['dormant_after', 'out_after'], false)) {
            return;
        }
        foreach (['dormant_after', 'out_after'] as $k) {
            if (($idle[$k] ?? null) !== null) {
                $this->int($idle, $k, 'idle', 1, true, 1000);
            }
        }
        if (($idle['out_after'] ?? null) !== null && ($idle['dormant_after'] ?? null) === null) {
            $this->error('idle.out_after', 'needs dormant_after: a side drops out only after it has been dormant');
        }
    }

    private function checkReports(mixed $reports): void
    {
        if ($reports === null || !$this->settings($reports, 'reports', ['reveal', 'keep'], false)) {
            return;
        }
        if (array_key_exists('reveal', $reports) && !in_array($reports['reveal'], self::REVEAL, true)) {
            $this->error('reports.reveal', 'must be one of ' . implode(', ', self::REVEAL));
        }
        if (array_key_exists('keep', $reports) && !in_array($reports['keep'], self::KEEP, true)) {
            $this->error('reports.keep', 'must be one of ' . implode(', ', self::KEEP));
        }
    }

    private function checkScore(mixed $score): void
    {
        if ($score !== null && $this->settings($score, 'score', ['unit'], false)) {
            $this->int($score, 'unit', 'score', 0, false, 1000);
        }
    }

    private function checkRankings(mixed $rankings): void
    {
        if ($rankings === null || !$this->settings($rankings, 'rankings', ['tiebreak'], false)) {
            return;
        }
        if (array_key_exists('tiebreak', $rankings) && !in_array($rankings['tiebreak'], self::TIEBREAK, true)) {
            $this->error('rankings.tiebreak', 'must be one of ' . implode(', ', self::TIEBREAK));
        }
    }

    // ------------------------------------------------------------------ computer players

    /**
     * The optional `computer` section: how the engine's computer players play this game (docs/RULESETS.md#computer-players-orders). Every key
     * is optional: `strategy` (the name of a class in the ruleset's src/), `aggression` (0 to 3), `personalities` (each with its own
     * `aggression`), `values` (`terrain` and `places`, each a map to a number from 0 to 10), `orders` (a hint for each extra order type: `weight`
     * from 0 to 10, `never`, `place` and fixed `extra` values) and `names` (`players` and `sides`).
     * @param ?array<string,mixed> $map the normalised map, or null when it is not usable
     */
    private function checkComputer(mixed $c, ?array $map, mixed $orders): void
    {
        if ($c === null) {
            return;
        }
        if (!is_array($c) || ($c !== [] && array_is_list($c))) {
            $this->error('computer', 'must be a list of settings');
            return;
        }
        foreach (array_keys($c) as $key) {
            if (!in_array($key, ['strategy', 'aggression', 'personalities', 'values', 'orders', 'names'], true)) {
                $this->error("computer.$key", 'is not a known setting (strategy, aggression, personalities, values, orders, names)');
            }
        }
        if (array_key_exists('strategy', $c) && (!is_string($c['strategy']) || preg_match('/^[A-Z][A-Za-z0-9]{0,63}$/', $c['strategy']) !== 1)) {
            $this->error('computer.strategy', 'must be the name of a class in the ruleset\'s src/ folder (letters and digits, starting with a capital)');
        }
        $this->aggression($c, 'computer');
        if (array_key_exists('personalities', $c)) {
            if (!is_array($c['personalities']) || ($c['personalities'] !== [] && array_is_list($c['personalities']))) {
                $this->error('computer.personalities', 'must map personalities to settings');
            } else {
                foreach ($c['personalities'] as $name => $p) {
                    if (!in_array($name, ComputerSettings::PERSONALITIES, true)) {
                        $this->error("computer.personalities.$name", 'is not a personality (' . implode(', ', ComputerSettings::PERSONALITIES) . ')');
                    } elseif ($this->settings($p, "computer.personalities.$name", ['aggression'], true)) {
                        $this->aggression($p, "computer.personalities.$name");
                    }
                }
            }
        }
        if (array_key_exists('values', $c)) {
            $this->checkComputerValues($c['values'], $map);
        }
        if (array_key_exists('orders', $c)) {
            $this->checkComputerOrders($c['orders'], $orders);
        }
        if (array_key_exists('names', $c)) {
            $this->checkComputerNames($c['names']);
        }
    }

    /** @param array<mixed> $a */
    private function aggression(array $a, string $path): void
    {
        if (array_key_exists('aggression', $a) && ((!is_int($a['aggression']) && !is_float($a['aggression'])) || $a['aggression'] < 0 || $a['aggression'] > 3)) {
            $this->error("$path.aggression", 'must be a number from 0 to 3');
        }
    }

    /** @param ?array<string,mixed> $map */
    private function checkComputerValues(mixed $values, ?array $map): void
    {
        if (!$this->settings($values, 'computer.values', ['terrain', 'places'], true)) {
            return;
        }
        $terrain = $map === null ? null : array_keys($map['terrain']);
        $places = $map === null ? null : self::places($map)['keys'];
        foreach (['terrain' => $terrain, 'places' => $places] as $kind => $known) {
            if (!array_key_exists($kind, $values)) {
                continue;
            }
            if (!is_array($values[$kind]) || ($values[$kind] !== [] && array_is_list($values[$kind]))) {
                $this->error("computer.values.$kind", 'must map ' . ($kind === 'terrain' ? 'terrain' : 'place') . ' keys to a number from 0 to 10');
                continue;
            }
            foreach ($values[$kind] as $key => $worth) {
                if ($known !== null && !in_array((string)$key, array_map('strval', $known), true)) {
                    $this->error("computer.values.$kind.$key", 'is not ' . ($kind === 'terrain' ? 'terrain' : 'a place') . ' of the map');
                } elseif (!is_int($worth) || $worth < 0 || $worth > 10) {
                    $this->error("computer.values.$kind.$key", 'must be a whole number from 0 to 10');
                }
            }
        }
    }

    /** @param mixed $orders the config's `orders` section, for the extra types it declares */
    private function checkComputerOrders(mixed $hints, mixed $orders): void
    {
        if (!is_array($hints) || ($hints !== [] && array_is_list($hints))) {
            $this->error('computer.orders', 'must map the ruleset\'s extra order types to hints (weight, never, place, extra)');
            return;
        }
        $types = [];
        foreach (is_array($orders) && is_array($orders['extra'] ?? null) ? $orders['extra'] : [] as $entry) {
            $type = is_array($entry) ? ($entry['type'] ?? null) : $entry;
            if (is_string($type)) {
                $types[] = $type;
            }
        }
        foreach ($hints as $type => $hint) {
            $p = "computer.orders.$type";
            if (!in_array((string)$type, $types, true)) {
                $this->error($p, 'is not one of the ruleset\'s extra order types' . ($types === [] ? ' (it has none)' : ' (' . implode(', ', $types) . ')'));
                continue;
            }
            if (!$this->settings($hint, $p, ['weight', 'never', 'place', 'extra'], true)) {
                continue;
            }
            $this->int($hint, 'weight', $p, 0, false, 10);
            if (array_key_exists('never', $hint) && !is_bool($hint['never'])) {
                $this->error("$p.never", 'must be true or false');
            }
            if (array_key_exists('place', $hint) && !in_array($hint['place'], OrdersStrategy::PLACE_HINTS, true)) {
                $this->error("$p.place", 'must be one of ' . implode(', ', OrdersStrategy::PLACE_HINTS));
            }
            if (array_key_exists('extra', $hint)) {
                if (!is_array($hint['extra']) || ($hint['extra'] !== [] && array_is_list($hint['extra']))) {
                    $this->error("$p.extra", 'must map names to whole numbers or short text');
                } else {
                    foreach ($hint['extra'] as $name => $value) {
                        if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', (string)$name) !== 1 || (!is_int($value) && !(is_string($value) && $value !== '' && strlen($value) <= 64))) {
                            $this->error("$p.extra.$name", 'must be a whole number or text of at most 64 characters, under a name of letters, digits and _.:-');
                        }
                    }
                }
            }
        }
    }

    private function checkComputerNames(mixed $names): void
    {
        if (!is_array($names) || ($names !== [] && array_is_list($names))) {
            $this->error('computer.names', 'must list `players` and `sides` words');
            return;
        }
        foreach ($names as $kind => $words) {
            $rule = $kind === 'players' ? '/^[A-Za-z0-9]{2,12}$/' : ($kind === 'sides' ? SideService::NAME_PATTERN : null);
            if ($rule === null) {
                $this->error("computer.names.$kind", 'is not a known list (players, sides)');
                continue;
            }
            if (!is_array($words) || !array_is_list($words)) {
                $this->error("computer.names.$kind", 'must be a list of words');
                continue;
            }
            foreach ($words as $i => $w) {
                if (!is_string($w) || preg_match($rule, $w) !== 1 || str_contains($w, '  ')) {
                    $this->error("computer.names.$kind.$i", $kind === 'players' ? 'must be 2 to 12 letters or digits'
                        : 'must be a name a side may have (3 to 32 letters, digits, spaces, dots, dashes or apostrophes)');
                }
            }
        }
    }

    // ------------------------------------------------------------------ the core's sections

    /** The core's page sections: their shape only (see the class comment); the paths are checked against the family's pages. */
    private function checkCore(array $c): void
    {
        foreach (['round', 'messages', 'navigation', 'layout', 'theme', 'themes', 'images', 'modules'] as $name) {
            if (array_key_exists($name, $c) && !is_array($c[$name])) {
                $this->error($name, 'must be a list of settings');
            }
        }
        if (is_array($c['messages'] ?? null) && array_key_exists('players', $c['messages']) && !is_bool($c['messages']['players'])) {
            $this->error('messages.players', 'must be true or false');
        }
        if (array_key_exists('default_theme', $c) && $c['default_theme'] !== null && !is_string($c['default_theme'])) {
            $this->error('default_theme', 'must be the key of a theme');
        }
        if (is_array($c['round'] ?? null) && array_key_exists('names', $c['round']) && !is_array($c['round']['names']) && !is_string($c['round']['names'])) {
            $this->error('round.names', 'must be a list of names');
        }
        $this->checkPaths($c['paths'] ?? null);
    }

    /**
     * The web paths of the family's pages (optional): engine path => the ruleset's own path, both without a leading slash. A key
     * is the start, in whole segments, of one of OrdersPaths::ROUTES; a value is one or more segments of lowercase letters, digits
     * and dashes, the first not one of GamePaths::RESERVED. No two of the resulting routes may be able to answer one request.
     */
    private function checkPaths(mixed $paths): void
    {
        if ($paths === null) {
            return;
        }
        if (!is_array($paths) || ($paths !== [] && array_is_list($paths))) {
            $this->error('paths', 'must be a list of engine path => path, such as \'orders\' => \'council\'');
            return;
        }
        $engine = OrdersPaths::paths();
        $map = [];
        foreach ($paths as $from => $to) {
            $p = "paths.$from";
            $from = (string)$from;
            if ($from === '' || str_starts_with($from, '/') || str_ends_with($from, '/') || str_contains($from, '{')) {
                $this->error($p, 'must be an engine path without a slash at either end and without a placeholder, such as orders or reports');
                continue;
            }
            $known = false;
            foreach ($engine as $path) {
                $known = $known || array_slice(GamePaths::segments($path), 0, count(GamePaths::segments($from))) === GamePaths::segments($from);
            }
            if (!$known) {
                $this->error($p, 'is not the start of a game page (' . implode(', ', array_unique(array_map(
                    static fn(string $x): string => GamePaths::segments($x)[0], $engine))) . ' and what is under them)');
            } elseif (!is_string($to) || $to === '' || str_starts_with($to, '/') || str_ends_with($to, '/') || !GamePaths::valid($to)) {
                $this->error($p, 'must be one or more words of lowercase letters, digits and dashes, joined by /, with no slash at either end');
            } elseif (in_array(GamePaths::segments($to)[0], GamePaths::RESERVED, true)) {
                $this->error($p, "starts with '" . GamePaths::segments($to)[0] . "', which the engine uses for its own pages");
            } else {
                $map[$from] = $to;
            }
        }
        $mapped = new GamePaths($map);
        $urls = [];
        foreach ($engine as $path) {
            $urls[$path] = $mapped->url($path);
        }
        $reported = [];
        foreach ($urls as $a => $urlA) {
            foreach ($urls as $b => $urlB) {
                if ($a < $b && GamePaths::collides($urlA, $urlB) && !isset($reported[$a . $b])) {
                    $reported[$a . $b] = true;
                    $this->error('paths', "would serve $a and $b at the same address (" . ($urlA === $urlB ? $urlA : "$urlA meets $urlB") . ')');
                }
            }
        }
    }

    // ------------------------------------------------------------------ small checks

    /**
     * Whether $value is a list of settings (an array that is not a list) with only $allowed keys; reports the problem if not.
     * @param list<string> $allowed
     */
    private function settings(mixed $value, string $path, array $allowed, bool $required): bool
    {
        if ($value === null && !$required) {
            return false;
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->error($path, $value === null ? 'is missing' : 'must be a list of settings (' . implode(', ', $allowed) . ')');
            return false;
        }
        foreach (array_keys($value) as $k) {
            if (!in_array($k, $allowed, true)) {
                $this->error("$path.$k", 'is not a setting here (' . implode(', ', $allowed) . ')');
            }
        }
        return true;
    }

    /** @param array<string,mixed> $a */
    private function int(array $a, string $key, string $path, int $min, bool $required, int $max): void
    {
        if (!array_key_exists($key, $a)) {
            if ($required) {
                $this->error("$path.$key", 'is missing');
            }
            return;
        }
        if (!is_int($a[$key]) || $a[$key] < $min || $a[$key] > $max) {
            $this->error("$path.$key", "must be a whole number from $min to $max");
        }
    }

    private function error(string $path, string $message): void
    {
        $this->errors[] = "$path $message";
    }
}
