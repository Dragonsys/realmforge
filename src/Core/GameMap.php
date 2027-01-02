<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * A running game's map (docs/CORE_SPEC.md#the-map), for any family: it makes a round's map from the ruleset's `map` section,
 * places what the family has (empires, raider camps, items) and gives the one view of it that the page, the API and the
 * admin all read. It holds places and occupants, never empires: an occupant is a kind and the family's own id for it.
 *
 * - **Made at the round's start** (roundStarted(), inside the transaction that starts the round), and lazily by ensure() when a
 *   running round has none (a ruleset that gained a map under a round, or an update): the first thing that needs it makes it.
 * - **Placement** (place()) runs inside the transaction of the action that needs it, with the round's map row locked, so two
 *   empires never take the same place. `start.mode` is `spread` (the free place farthest from the others; the first anywhere),
 *   `random`, `fixed` (the places `start.places` lists, in order) or `class` (the ruleset's own choice, spread when it has none). A
 *   place holds `start.per_place` empires, one camp, any number of items; only terrain with `start: true` takes an empire or a
 *   camp. No place left refuses with `map_full`.
 * - **The view** (view()) is every reader's single door: fog of war is applied there once and reaches the page, the API
 *   and the module reader alike (the admin's page asks for everything).
 * - **The rules** (`map.rules`, docs/RULESETS.md#map-rules; batch 4) are read here for the family: reach (checkReach(), reachFrom()),
 *   travel (travelMinutes()) and sight (sight(), used by view() and reachFrom()). A thing with no place on the map has no rule
 *   applied to it. The ruleset's class may answer in place of the data (MapHooks `reach`, `travel` and `sight`).
 */
final class GameMap
{
    private MapStore $store;

    /** @var array<int,array{places:list<array<string,mixed>>, by:array<string,array<string,mixed>>, adj:array<string,array<string,int>>,
     *   dist:array<string,array<string,int>>}> what a round's map looks like, read once (a map does not change after it is made) */
    private array $layouts = [];

    /** @param array<string,mixed> $spec the normalized `map` section (MapSpec::normalize()) */
    public function __construct(
        private Database $db,
        private Clock $clock,
        private Random $random,
        private array $spec,
        private Lang $lang,
        private MapHooks $hooks = new MapHooks(),
    ) {
        $this->store = new MapStore($db);
    }

    /** @return array<string,mixed> the section with its defaults filled in */
    public function spec(): array
    {
        return $this->spec;
    }

    public function exists(int $roundId): bool
    {
        return $this->store->exists($roundId);
    }

    // ------------------------------------------------------------------ making the map

    /** Make a new round's map, inside the transaction that starts the round. */
    public function roundStarted(int $roundId): void
    {
        $this->make($roundId);
    }

    /** Make the round's map when it has none yet (a round that began before the ruleset had a map). */
    public function ensure(int $roundId): void
    {
        if ($this->store->exists($roundId)) {
            return;
        }
        $this->db->transaction(function () use ($roundId): void {
            try {
                if (!$this->store->lock($roundId)) {
                    $this->make($roundId);
                }
            } catch (\PDOException $e) {
                if ($e->getCode() !== '23000' || !$this->store->exists($roundId)) {   // another request made it first
                    throw $e;
                }
            }
        });
    }

    /**
     * Make the map again, as the admin's regenerate button asks: only while the round has no empire, since an empire stands
     * somewhere. What the family keeps (raider camps) is put on the new map. $inTransaction runs in the same transaction once the new map is
     * made, so something that must be recorded with it (the admin log) stands or falls with it.
     * @param ?callable():mixed $inTransaction
     * @throws GameError map_locked
     */
    public function regenerate(int $roundId, ?callable $inTransaction = null): void
    {
        $this->db->transaction(function () use ($roundId, $inTransaction): void {
            $this->store->lock($roundId);
            if ($this->locked($roundId)) {
                throw new GameError('map_locked');
            }
            $this->store->clear($roundId);
            $this->layouts = [];
            $this->make($roundId);
            if ($inTransaction !== null) {
                $inTransaction();
            }
        });
    }

    /** Whether the round has an empire already, which is the end of the admin's right to make the map again. */
    public function locked(int $roundId): bool
    {
        return $this->store->occupants($roundId, 'empire') !== [] || ($this->hooks->locked !== null && ($this->hooks->locked)($roundId));
    }

    private function make(int $roundId): void
    {
        $layout = $this->hooks->generate === null ? null : ($this->hooks->generate)($this->spec, $this->random);
        if ($layout !== null && ($problems = MapGenerator::problems($this->spec, $layout)) !== []) {
            throw new \LogicException("The ruleset's own map is not one this game can hold: " . implode('; ', $problems));
        }
        $this->layouts = [];
        $this->store->create($roundId, $this->spec, $layout ?? MapGenerator::make($this->spec, $this->random), $this->clock->now());
        if ($this->hooks->populate !== null) {
            ($this->hooks->populate)($roundId);
        }
    }

    // ------------------------------------------------------------------ what stands on it

    /**
     * Put a thing on the map where the ruleset's placement says (it leaves where it stood before), inside the caller's
     * transaction. Returns the place's key.
     * @param ?array{kind:string, ref:int} $owner what owns it (an item's holder)
     * @throws GameError map_full when no place can take it
     * @throws \InvalidArgumentException for a kind the map does not hold
     */
    public function place(int $roundId, string $kind, int $ref, ?array $owner = null): string
    {
        self::checkKind($kind);
        return $this->db->transaction(function () use ($roundId, $kind, $ref, $owner): string {
            $this->ensure($roundId);
            $this->store->lock($roundId);
            $this->store->remove($roundId, $kind, $ref);
            $this->store->forgetSeen($roundId, $kind, $ref);   // placed anew: it starts with nothing explored
            $key = $this->choose($roundId, $kind, $ref);
            $this->put($roundId, $kind, $ref, $key, $owner);
            return $key;
        });
    }

    /**
     * Put a thing on a named place, wherever it was before: the way a ruleset class moves something it placed itself.
     * @param ?array{kind:string, ref:int} $owner
     * @throws GameError no_such_place, map_full (when the map holds as many things as it may)
     */
    public function put(int $roundId, string $kind, int $ref, string $place, ?array $owner = null): void
    {
        self::checkKind($kind);
        $this->db->transaction(function () use ($roundId, $kind, $ref, $place, $owner): void {
            if (!in_array($place, array_column($this->store->places($roundId), 'key'), true)) {
                throw new GameError('no_such_place', ['place' => $place]);
            }
            $this->store->remove($roundId, $kind, $ref);
            if ($this->store->countOccupants($roundId) >= MapSpec::MAX_OCCUPANTS) {
                throw new GameError('map_full');
            }
            $this->store->put($roundId, $kind, $ref, $place, $owner['kind'] ?? null, $owner['ref'] ?? null, $this->clock->now());
        });
    }

    /** Take a thing off the map (an empire that fell, one that is removed); false when it was not on it. */
    public function vacate(int $roundId, string $kind, int $ref): bool
    {
        $this->store->forgetSeen($roundId, $kind, $ref);
        return $this->store->remove($roundId, $kind, $ref);
    }

    private static function checkKind(string $kind): void
    {
        if (!in_array($kind, MapSpec::OCCUPANTS, true)) {
            throw new \InvalidArgumentException("A map holds " . implode(', ', MapSpec::OCCUPANTS) . ", not $kind");
        }
    }

    /** How many of a kind one place holds: empires as many as `start.per_place`, one camp, one unit, any number of items (0). */
    private function capacity(string $kind): int
    {
        return match ($kind) {
            'empire' => $this->spec['start']['per_place'],
            'camp', 'unit' => 1,
            default => 0,
        };
    }

    /**
     * The place for a new occupant, by the ruleset's class when `start.mode` is `class` and it has an opinion, otherwise by the
     * mode.
     * @throws GameError map_full
     */
    private function choose(int $roundId, string $kind, int $ref): string
    {
        $places = $this->store->places($roundId);
        $occupants = $this->store->occupants($roundId);
        if (count($occupants) >= MapSpec::MAX_OCCUPANTS) {
            throw new GameError('map_full');
        }
        $held = [];
        foreach ($occupants as $o) {
            if ($o['kind'] === $kind) {
                $held[$o['place']] = ($held[$o['place']] ?? 0) + 1;
            }
        }
        $room = $this->capacity($kind);
        $free = array_values(array_filter($places, fn(array $p): bool => ($kind === 'item' || $this->spec['terrain'][$p['terrain']]['start'])
            && ($room === 0 || ($held[$p['key']] ?? 0) < $room)));
        if ($free === []) {
            throw new GameError('map_full');
        }
        $mode = $this->spec['start']['mode'];
        if ($mode === 'class' && $this->hooks->choose !== null) {
            $key = ($this->hooks->choose)($kind, $ref, $free, $occupants);
            if ($key !== null) {
                if (!in_array($key, array_column($free, 'key'), true)) {
                    throw new \LogicException("The ruleset's map choice, $key, is not a place with room");
                }
                return $key;
            }
        }
        if ($mode === 'fixed' && $kind === 'empire') {
            foreach ($this->spec['start']['places'] as $key) {
                if (in_array($key, array_column($free, 'key'), true)) {
                    return $key;
                }
            }
            throw new GameError('map_full');
        }
        return $mode === 'random' ? $this->pick($free)['key'] : $this->spread($roundId, $places, $free, $occupants);
    }

    /** @param list<array<string,mixed>> $list @return array<string,mixed> one of them, by the game's dice */
    private function pick(array $list): array
    {
        return $list[min(count($list) - 1, max(0, (int)floor($this->random->between(0, (float)count($list)))))];
    }

    /**
     * The free place farthest from every empire and camp (by steps on a grid or hex map, by the links' weights on a graph); with
     * none placed yet, or several as far, one by the dice.
     * @param list<array{key:string, x:int, y:int, terrain:string}> $places
     * @param list<array{key:string, x:int, y:int, terrain:string}> $free
     * @param list<array{kind:string, ref:int, place:string}> $occupants
     */
    private function spread(int $roundId, array $places, array $free, array $occupants): string
    {
        $from = array_values(array_unique(array_column(array_filter($occupants,
            static fn(array $o): bool => $o['kind'] !== 'item'), 'place')));
        $near = $from === [] ? [] : MapTopology::distances(MapTopology::adjacency($this->spec['kind'], $this->spec['neighbours'],
            $places, $this->store->links($roundId)), $from);
        $best = [];
        $most = -1;
        foreach ($free as $p) {
            $d = $near[$p['key']] ?? PHP_INT_MAX;
            if ($d > $most) {
                [$best, $most] = [[$p], $d];
            } elseif ($d === $most) {
                $best[] = $p;
            }
        }
        return $this->pick($best)['key'];
    }

    // ------------------------------------------------------------------ reading

    /**
     * The map as a viewer reads it: `kind`, `width`, `height`, `neighbours`, the `terrain` (name and colour), the `places` the
     * viewer may see (key, name, x, y, terrain, terrain name, `visible`, what stands on it and, in a game whose family gives a `holders` hook, `holder`: who holds the place,
     * or null, see holders()), the graph's `links` between
     * them (each pair once), `you` (the key of the place the viewer stands on), the `fog` (`mode`, and its `radius`) and the
     * `counts`. Null when the round has no map. $viewer is the one looking (sight() has its two shapes), or null for anyone: as
     * {kind, ref} (`empire` and its id) it is one thing, and an occupant is `mine` when it is that thing; with `things` (a side
     * and its units) every occupant that is one of the things is `mine`, and `you` is null, since the viewer stands in many
     * places. What the viewer sees is decided here, once, for every reader (docs/RULESETS.md#map-rules): with no fog all of it;
     * with fog only the places in sight (`visible`, with what stands on them) and, for `explored`, the places seen before (not
     * `visible`: the terrain only, no occupants). A place the viewer may not see is not in the list at all, nor are its links; a
     * viewer with no place sees none. $all skips the fog: the admin's page shows everything.
     * @param ?array{kind:string, ref:int, things?:list<array{kind:string, ref:int}>} $viewer
     * @return ?array{round_id:int, kind:string, width:int, height:int, neighbours:int,
     *   terrain:array<string,array{name:string, color:string}>, places:list<array<string,mixed>>,
     *   links:list<array{a:string, b:string, weight:int}>, you:?string, fog:array{mode:string, radius:?int},
     *   counts:array{places:int, occupants:int}}
     */
    public function view(int $roundId, ?array $viewer = null, bool $all = false): ?array
    {
        $info = $this->store->info($roundId);
        if ($info === null) {
            return null;
        }
        $sight = $all ? null : $this->sight($roundId, $viewer);
        $shows = static fn(string $place): bool => $sight === null || isset($sight['visible'][$place]);
        $own = $viewer === null ? [] : array_fill_keys(array_map(static fn(array $t): string => $t['kind'] . ':' . $t['ref'], self::parts($viewer)), true);
        $you = null;
        $seen = [];
        foreach ($this->store->occupants($roundId) as $o) {
            if (isset($own[$o['kind'] . ':' . $o['ref']]) && !isset($viewer['things'])) {
                $you = $o['place'];
            }
            if ($shows($o['place'])) {
                $seen[] = $o;
            }
        }
        $names = $this->hooks->describe === null || $seen === [] ? []
            : ($this->hooks->describe)($roundId, array_map(static fn(array $o): array => ['kind' => $o['kind'], 'ref' => $o['ref']], $seen));
        $on = [];
        foreach ($seen as $o) {
            $on[$o['place']][] = ['kind' => $o['kind'], 'ref' => $o['ref'], 'name' => (string)($names[$o['kind'] . ':' . $o['ref']] ?? ''),
                'mine' => isset($own[$o['kind'] . ':' . $o['ref']]), 'owner' => $o['owner_kind'] === null ? null : ['kind' => $o['owner_kind'], 'ref' => (int)$o['owner_ref']]];
        }
        $stored = $this->store->places($roundId);
        $held = $this->holders($roundId, $viewer, $own, $stored);
        $places = [];
        foreach ($stored as $p) {
            if ($sight !== null && !isset($sight['known'][$p['key']])) {
                continue;
            }
            $places[] = $p + ['name' => $this->placeName($p), 'terrain_name' => $this->lang->name($p['terrain'], 'terrain'),
                'visible' => $shows($p['key']), 'occupants' => $on[$p['key']] ?? []]
                + ($held === null ? [] : ['holder' => $held[$p['key']] ?? null]);
        }
        $terrain = [];
        foreach ($this->spec['terrain'] as $key => $t) {
            $terrain[(string)$key] = ['name' => $this->lang->name((string)$key, 'terrain'), 'color' => $t['color']];
        }
        $shown = array_flip(array_column($places, 'key'));
        return ['round_id' => $roundId, 'kind' => $info['kind'], 'width' => $info['width'], 'height' => $info['height'],
            'neighbours' => $info['neighbours'], 'terrain' => $terrain, 'places' => $places,
            'links' => $sight === null ? $this->store->links($roundId) : array_values(array_filter($this->store->links($roundId),
                static fn(array $l): bool => isset($shown[$l['a']], $shown[$l['b']]))),
            'you' => $you, 'fog' => ['mode' => $sight['mode'] ?? 'none', 'radius' => $sight['radius'] ?? null],
            'counts' => ['places' => count($places), 'occupants' => count($seen)]];
    }

    /**
     * Who holds each place, as the family's `holders` hook says (MapHooks): place key => `kind`, `ref`, `name`, `mine` (the holder is the
     * viewer, or one of its things), `tone` (a small number that tells the holders of the round apart, the same for every viewer: the
     * holder's rank by `ref` among all of them) and `label` ("held by <name>"). Null when the game has no such hook. Holding is public, so
     * it is not cut by the fog; a place the viewer does not know is not in the view at all. The hook is the family's own code: one that fails
     * or answers nonsense is logged and leaves the map as if nobody held anything, and a key that is not a place or a holder with no
     * name is dropped.
     * @param ?array{kind:string, ref:int, things?:list<array{kind:string, ref:int}>} $viewer
     * @param array<string,true> $own the viewer's things as "kind:ref"
     * @param list<array{key:string}> $stored the round's places
     * @return ?array<string,array{kind:string, ref:int, name:string, mine:bool, tone:int, label:string}>
     */
    private function holders(int $roundId, ?array $viewer, array $own, array $stored): ?array
    {
        if ($this->hooks->holders === null) {
            return null;
        }
        try {
            $answer = ($this->hooks->holders)($roundId);
        } catch (\Throwable $e) {
            error_log('RealmForge: the map\'s holders hook failed: ' . $e->getMessage());
            return [];
        }
        $places = array_column($stored, 'key', 'key');
        $valid = [];
        foreach (is_array($answer) ? $answer : [] as $key => $h) {
            $key = (string)$key;
            if (isset($places[$key]) && is_array($h) && is_string($h['kind'] ?? null) && is_int($h['ref'] ?? null) && is_string($h['name'] ?? null)
                && $h['name'] !== '') {
                $valid[$key] = $h;
            }
        }
        $refs = array_values(array_unique(array_column($valid, 'ref')));
        sort($refs);
        $out = [];
        foreach ($valid as $key => $h) {
            $mine = isset($own[$h['kind'] . ':' . $h['ref']]) || ($viewer !== null && $viewer['kind'] === $h['kind'] && $viewer['ref'] === $h['ref']);
            $out[$key] = ['kind' => $h['kind'], 'ref' => $h['ref'], 'name' => $h['name'], 'mine' => $mine,
                'tone' => (int)array_search($h['ref'], $refs, true), 'label' => $this->lang->t($mine ? 'map.held_by_you' : 'map.held_by', ['name' => $h['name']])];
        }
        return $out;
    }

    /**
     * A place's name: the ruleset's `place.<key>` wording when it has one (a fixed map), otherwise a graph place's key made
     * readable, or the `name` template of a generated map with {terrain}, {n} (its number), {x} and {y} (its column and row).
     * @param array{key:string, seq:int, x:int, y:int, terrain:string} $place
     */
    private function placeName(array $place): string
    {
        $key = $place['key'];
        if ($this->lang->has("place.$key")) {
            return $this->lang->t("place.$key");
        }
        if ($this->spec['places'] !== null) {
            return ucfirst(str_replace('_', ' ', $key));
        }
        [$x, $y] = $this->spec['kind'] === 'graph' ? [$place['x'], $place['y']] : array_map('intval', explode('_', $key));
        return strtr($this->spec['name'], ['{terrain}' => $this->lang->name($place['terrain'], 'terrain'), '{n}' => (string)$place['seq'],
            '{x}' => (string)$x, '{y}' => (string)$y]);
    }

    /**
     * What the page and the API answer: the round's map (made now if it has none yet), and with a place's key the details of
     * that place, both from view().
     * @param ?array{kind:string, ref:int} $viewer
     * @param bool $all show everything, whatever the fog (the admin's page)
     * @return array{map:array<string,mixed>, place:?array{place:array<string,mixed>, neighbours:list<array<string,mixed>>}}
     * @throws GameError no_such_place
     */
    public function read(int $roundId, ?array $viewer = null, ?string $place = null, bool $all = false): array
    {
        $this->ensure($roundId);
        $view = $this->view($roundId, $viewer, $all) ?? throw new \LogicException('The round has no map');
        $detail = $place === null || $place === '' ? null : self::detail($view, $place);
        if ($detail === null && $place !== null && $place !== '') {
            throw new GameError('no_such_place', ['place' => $place]);
        }
        return ['map' => $view, 'place' => $detail];
    }

    /**
     * One place of a view with the places next to it: `place` (as in the view) and `neighbours`, each with its key, name,
     * terrain, terrain name and the cost of the step (a graph link's weight; 1 on a grid or hex map). Null for a key the view has
     * not. Built from the view it is given, so what the viewer may not see is not here either.
     * @param array<string,mixed> $view
     * @return ?array{place:array<string,mixed>, neighbours:list<array<string,mixed>>}
     */
    public static function detail(array $view, string $key): ?array
    {
        $by = [];
        foreach ($view['places'] as $p) {
            $by[$p['key']] = $p;
        }
        if (!isset($by[$key])) {
            return null;
        }
        $near = MapTopology::adjacency($view['kind'], $view['neighbours'], $view['places'], $view['links'])[$key];
        $out = [];
        foreach ($near as $other => $weight) {
            $p = $by[$other];
            $out[] = ['key' => $other, 'name' => $p['name'], 'terrain' => $p['terrain'], 'terrain_name' => $p['terrain_name'], 'weight' => $weight];
        }
        return ['place' => $by[$key], 'neighbours' => $out];
    }

    /**
     * Where a thing stands: its place's key, name, terrain, terrain name, x and y, or null when it is not on the map (or the
     * round has none).
     * @return ?array{key:string, name:string, terrain:string, terrain_name:string, x:int, y:int}
     */
    public function whereIs(int $roundId, string $kind, int $ref): ?array
    {
        $p = $this->store->standing($roundId, $kind, $ref);
        return $p === null ? null : ['key' => $p['key'], 'name' => $this->placeName($p), 'terrain' => $p['terrain'],
            'terrain_name' => $this->lang->name($p['terrain'], 'terrain'), 'x' => $p['x'], 'y' => $p['y']];
    }

    /**
     * The names of a round's places, key => name, as the map shows them: a family that lists places in its own forms (the Orders
     * family's order page) words them the same way. Empty when the round has no map.
     * @return array<string,string>
     */
    public function placeNames(int $roundId): array
    {
        $out = [];
        foreach ($this->store->places($roundId) as $p) {
            $out[$p['key']] = $this->placeName($p);
        }
        return $out;
    }

    // ------------------------------------------------------------------ the rules: reach, travel and sight

    /**
     * Whether a thing may act on another (an attack, an op) by the map's rules, and refuse if not.
     * A thing with no place on the map (or a round with no map) has no rule applied: it is let through. `$type` is the attack type
     * or the op, whose own `range` replaces the general limit; null means any (the most generous of them).
     * @throws GameError out_of_reach
     */
    public function checkReach(int $roundId, string $action, ?string $type, string $kindA, int $a, string $kindB, int $b): void
    {
        $at = $this->quiet() ? null : $this->between($roundId, $kindA, $a, $kindB, $b);
        if ($at !== null && !$this->allowed($action, $type, $at)) {
            // fog: how far a place is that its seeker cannot see is not told
            $sight = $this->sight($roundId, ['kind' => $kindA, 'ref' => $a]);
            $far = $sight !== null && !isset($sight['visible'][$at['to']['place']]) ? $this->lang->t('map.out_of_sight') : $this->distanceText($at['distance']);
            throw new GameError('out_of_reach', ['distance' => $far, 'reach' => $this->reachText($action, $type)]);
        }
    }

    /**
     * The minutes a trip between two things takes by `rules.travel`: the minutes of a step times the steps (or link weights)
     * between them, or what the ruleset's class says. Zero for a thing with no place, a round with no map and a game with no
     * travel time. It is added to the time the family's own mechanism gives (an attack's `travel_minutes`, an op's `delay_minutes`).
     */
    public function travelMinutes(int $roundId, string $action, ?string $type, string $kindA, int $a, string $kindB, int $b): int
    {
        $per = $this->spec['rules']['travel']['minutes_per_step'];
        if ($per < 1 && $this->hooks->travel === null) {
            return 0;
        }
        $at = $this->between($roundId, $kindA, $a, $kindB, $b);
        if ($at === null) {
            return 0;
        }
        $minutes = ($at['distance'] ?? 0) * $per;
        $own = $this->hooks->travel === null ? null : ($this->hooks->travel)($action, $type, $at['from'], $at['to'], $at['distance'], $minutes);
        return max(0, $own ?? $minutes);
    }

    /**
     * How far each thing of a kind is from one thing, and whether the thing may reach it, for the lists that pick a target.
     * Fog applies (the viewer is the thing itself): where it hides a place, `distance` and `reach` are null. A thing with no
     * place has no distance, and `reach` is true for all (no rule applies to it).
     * @return array<int,array{place:string, distance:?int, reach:?bool}> by the others' ref; empty when the round has no map
     */
    public function reachFrom(int $roundId, string $action, ?string $type, string $kind, int $ref, string $toKind): array
    {
        $layout = $this->layout($roundId);
        $from = $layout === null ? null : $this->store->standing($roundId, $kind, $ref);
        $others = $layout === null ? [] : $this->store->occupants($roundId, $toKind);
        if ($from === null) {
            return array_column(array_map(static fn(array $o): array => [$o['ref'], ['place' => $o['place'], 'distance' => null, 'reach' => true]],
                $others), 1, 0);
        }
        $here = self::thing($from, $kind, $ref);
        $dist = $this->distancesFrom($roundId, $from['key']);
        $sight = $this->sight($roundId, ['kind' => $kind, 'ref' => $ref]);
        $out = [];
        foreach ($others as $o) {
            if ($sight !== null && !isset($sight['visible'][$o['place']])) {
                $out[$o['ref']] = ['place' => $o['place'], 'distance' => null, 'reach' => null];
                continue;
            }
            $d = $dist[$o['place']] ?? null;
            $at = ['from' => $here, 'to' => self::thing($layout['by'][$o['place']], $toKind, $o['ref']), 'distance' => $d,
                'adjacent' => isset($layout['adj'][$from['key']][$o['place']]) || $o['place'] === $from['key']];
            $out[$o['ref']] = ['place' => $o['place'], 'distance' => $d, 'reach' => $this->quiet() || $this->allowed($action, $type, $at)];
        }
        return $out;
    }

    /**
     * What a viewer sees, or null when it sees everything (no fog). `visible` is the places in sight (what stands on them is shown),
     * `known` those and, for `explored`, the places seen before. A viewer with no place has no sight. For `explored` the places in
     * sight are kept (map_seen) as a side effect, which is how a place becomes known. The `mode` is `custom` when the ruleset's class
     * gave a sight to a game whose data has no fog.
     *
     * A viewer is one thing, `{kind, ref}` (an empire and its id), or a viewer made of several, `{kind, ref, things}` where `things`
     * is a list of `{kind, ref}` (the Orders family: a side, and every unit it owns). The sight of a viewer made of several is the
     * union of what each of its things sees, each thing's own place always included, and a thing that is not on the map adds
     * nothing. In a game with no fog, a thing the ruleset class has no opinion about sees everything, so the viewer does too. The
     * `kind` and `ref` of such a viewer name what the explored places are kept under (`map_seen`), so the memory belongs to the side
     * and survives the loss of any one unit. A viewer with no things sees nothing but what it remembers.
     * @param ?array{kind:string, ref:int, things?:list<array{kind:string, ref:int}>} $viewer
     * @return ?array{mode:string, radius:?int, visible:array<string,true>, known:array<string,true>}
     */
    public function sight(int $roundId, ?array $viewer): ?array
    {
        $fog = $this->spec['rules']['fog'];
        if ($fog['mode'] === 'none' && $this->hooks->sight === null) {
            return null;
        }
        $layout = $this->layout($roundId);
        $stands = $layout === null || $viewer === null ? [] : $this->stands($roundId, $viewer);
        $visible = [];
        $mode = $fog['mode'];
        foreach ($stands as [$thing, $place]) {
            $dist = $this->distancesFrom($roundId, $place);
            $keys = $this->hooks->sight === null ? null : ($this->hooks->sight)($thing + ['place' => $place], $dist);
            if ($keys === null && $fog['mode'] === 'none') {
                return null;   // the class has no opinion about this thing, and the data has no fog
            }
            $mode = $keys !== null && $fog['mode'] === 'none' ? 'custom' : $mode;
            $keys ??= array_keys(array_filter($dist, static fn(int $d): bool => $d <= $fog['radius']));
            foreach ([...$keys, $place] as $key) {
                if (isset($layout['by'][$key])) {
                    $visible[$key] = true;
                }
            }
        }
        $known = $visible;
        if ($mode === 'explored' && $viewer !== null) {
            $before = array_flip($this->store->seen($roundId, $viewer['kind'], $viewer['ref']));
            $new = array_values(array_diff(array_keys($visible), array_keys($before)));
            if ($new !== []) {
                $this->store->markSeen($roundId, $viewer['kind'], $viewer['ref'], $new, $this->clock->now());
            }
            $known += $before;
        }
        return ['mode' => $mode, 'radius' => $fog['radius'], 'visible' => $visible, 'known' => $known];
    }

    /**
     * The things a viewer is made of: itself, or its `things`.
     * @param array{kind:string, ref:int, things?:list<array{kind:string, ref:int}>} $viewer
     * @return list<array{kind:string, ref:int}>
     */
    private static function parts(array $viewer): array
    {
        return isset($viewer['things']) ? $viewer['things'] : [['kind' => $viewer['kind'], 'ref' => $viewer['ref']]];
    }

    /**
     * Each of a viewer's things that is on the map, with the key of its place. A single thing costs one query, a viewer made of
     * several one query for all of them.
     * @param array{kind:string, ref:int, things?:list<array{kind:string, ref:int}>} $viewer
     * @return list<array{0:array{kind:string, ref:int}, 1:string}>
     */
    private function stands(int $roundId, array $viewer): array
    {
        if (!isset($viewer['things'])) {
            $at = $this->store->standing($roundId, $viewer['kind'], $viewer['ref']);
            return $at === null ? [] : [[['kind' => $viewer['kind'], 'ref' => $viewer['ref']], $at['key']]];
        }
        $want = array_fill_keys(array_map(static fn(array $t): string => $t['kind'] . ':' . $t['ref'], $viewer['things']), true);
        $out = [];
        foreach ($this->store->occupants($roundId) as $o) {
            if (isset($want[$o['kind'] . ':' . $o['ref']])) {
                $out[] = [['kind' => $o['kind'], 'ref' => $o['ref']], $o['place']];
            }
        }
        return $out;
    }

    /** Whether the data rules and the hooks leave reach alone: no limit is set and the class has no say. */
    private function quiet(): bool
    {
        $r = $this->spec['rules'];
        $set = static fn(array $limit): bool => ($limit['max_distance'] ?? null) !== null || ($limit['adjacent_only'] ?? false)
            || array_filter($limit['range'], static fn(array $x): bool => $x['max'] !== null || $x['adjacent']) !== [];
        return $this->hooks->reach === null && !$set($r['attack']) && !$set($r['op']);
    }
    /**
     * The map of a round as it is stored, read once: places, who is next to whom and, as they are asked for, the distances from a
     * place. Null when the round has no map.
     * @return ?array{places:list<array<string,mixed>>, by:array<string,array<string,mixed>>, adj:array<string,array<string,int>>,
     *   dist:array<string,array<string,int>>}
     */
    private function layout(int $roundId): ?array
    {
        if (isset($this->layouts[$roundId])) {
            return $this->layouts[$roundId];
        }
        $info = $this->store->info($roundId);
        if ($info === null) {
            return null;
        }
        $places = $this->store->places($roundId);
        return $this->layouts[$roundId] = ['places' => $places, 'by' => array_column($places, null, 'key'), 'dist' => [],
            'adj' => MapTopology::adjacency($info['kind'], $info['neighbours'], $places, $this->store->links($roundId))];
    }

    /** @return array<string,int> every place that can be reached from $place and what it costs (steps, or link weights) */
    private function distancesFrom(int $roundId, string $place): array
    {
        $layout = $this->layout($roundId) ?? throw new \LogicException('The round has no map');
        return $this->layouts[$roundId]['dist'][$place] ??= MapTopology::distances($layout['adj'], [$place]);
    }

    /**
     * Where two things stand and how far apart: `from` and `to` (kind, ref and place key, x, y, terrain), the `distance` (null
     * when no route joins them) and whether they are `adjacent` (or on the same place). Null when either has no place.
     * @return ?array{from:array<string,mixed>, to:array<string,mixed>, distance:?int, adjacent:bool}
     */
    private function between(int $roundId, string $kindA, int $a, string $kindB, int $b): ?array
    {
        $layout = $this->layout($roundId);
        $from = $layout === null ? null : $this->store->standing($roundId, $kindA, $a);
        $to = $layout === null ? null : $this->store->standing($roundId, $kindB, $b);
        if ($from === null || $to === null) {
            return null;
        }
        return ['from' => self::thing($from, $kindA, $a), 'to' => self::thing($to, $kindB, $b),
            'distance' => $this->distancesFrom($roundId, $from['key'])[$to['key']] ?? null,
            'adjacent' => $from['key'] === $to['key'] || isset($layout['adj'][$from['key']][$to['key']])];
    }

    /**
     * The ruleset class's answer, else the data: every limit that applies (the type's own `range`, or the general one) must hold; with
     * no type, one that any limit holds for.
     * @param array{from:array<string,mixed>, to:array<string,mixed>, distance:?int, adjacent:bool} $at
     */
    private function allowed(string $action, ?string $type, array $at): bool
    {
        $own = $this->hooks->reach === null ? null : ($this->hooks->reach)($action, $type, $at['from'], $at['to'], $at['distance']);
        if ($own !== null) {
            return $own;
        }
        foreach ($this->limits($action, $type) as $limit) {
            if (($limit['max'] === null || ($at['distance'] !== null && $at['distance'] <= $limit['max'])) && (!$limit['adjacent'] || $at['adjacent'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * The limits that may apply to an action: for a type, its own range or else the general limit; for any type, the general limit
     * and every range. The `op` limits that are not set follow the `attack` ones.
     * @return list<array{max:?int, adjacent:bool}>
     */
    private function limits(string $action, ?string $type): array
    {
        $r = $this->spec['rules'];
        $group = $r[$action === 'op' ? 'op' : 'attack'];
        $general = ['max' => $group['max_distance'] ?? $r['attack']['max_distance'],
            'adjacent' => (bool)($group['adjacent_only'] ?? $r['attack']['adjacent_only'])];
        if ($type !== null) {
            return [$group['range'][$type] ?? $general];
        }
        return [$general, ...array_values($group['range'])];
    }

    /**
     * A thing and where it stands, as the ruleset's hooks are given it: its `kind` and `ref`, its `place` (key) and that place's `x`, `y` and
     * `terrain`.
     * @param array<string,mixed> $place
     * @return array<string,mixed>
     */
    private static function thing(array $place, string $kind, int $ref): array
    {
        return ['kind' => $kind, 'ref' => $ref, 'place' => $place['key'], 'x' => $place['x'], 'y' => $place['y'], 'terrain' => $place['terrain']];
    }

    private function distanceText(?int $distance): string
    {
        return $distance === null ? $this->lang->t('map.no_route') : $this->steps($distance);
    }

    private function steps(int $n): string
    {
        return $n === 1 ? $this->lang->t('map.one_step') : $this->lang->t('map.n_steps', ['n' => $n]);
    }

    /** What the reach is, in words, for the refusal: "up to 3 steps", "the places next to you", "your own place only". */
    private function reachText(string $action, ?string $type): string
    {
        if ($this->hooks->reach !== null) {
            return $this->lang->t('map.reach_class');
        }
        $limit = $this->limits($action, $type)[0];
        return match (true) {
            $limit['adjacent'] => $this->lang->t('map.reach_adjacent'),
            $limit['max'] === 0 => $this->lang->t('map.reach_here'),
            default => $this->lang->t('map.reach_up_to', ['distance' => $this->steps((int)$limit['max'])]),
        };
    }
}
