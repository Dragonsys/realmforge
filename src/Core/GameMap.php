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
 * - **The view** (view()) is every reader's single door: a later fog of war is applied there once and reaches the page, the API
 *   and the module reader alike.
 */
final class GameMap
{
    private MapStore $store;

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
     * somewhere. What the family keeps (raider camps) is put on the new map.
     * @throws GameError map_locked
     */
    public function regenerate(int $roundId): void
    {
        $this->db->transaction(function () use ($roundId): void {
            $this->store->lock($roundId);
            if ($this->locked($roundId)) {
                throw new GameError('map_locked');
            }
            $this->store->clear($roundId);
            $this->make($roundId);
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
        return $this->store->remove($roundId, $kind, $ref);
    }

    private static function checkKind(string $kind): void
    {
        if (!in_array($kind, MapSpec::OCCUPANTS, true)) {
            throw new \InvalidArgumentException("A map holds " . implode(', ', MapSpec::OCCUPANTS) . ", not $kind");
        }
    }

    /** How many of a kind one place holds: empires as many as `start.per_place`, one camp, any number of items (0). */
    private function capacity(string $kind): int
    {
        return match ($kind) {
            'empire' => $this->spec['start']['per_place'],
            'camp' => 1,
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
     * The map as everyone reads it: `kind`, `width`, `height`, `neighbours`, the `terrain` (name and colour), every `place`
     * (key, name, x, y, terrain, terrain name and what stands on it), the graph's `links` (each pair once), `you` (the key of the
     * place the viewer stands on) and the `counts`. Null when the round has no map. $viewer is the one looking, as
     * {kind, ref} (`empire` and its id), or null for anyone: what the viewer sees of the map is decided here, once, for every
     * reader.
     * @param ?array{kind:string, ref:int} $viewer
     * @return ?array{round_id:int, kind:string, width:int, height:int, neighbours:int,
     *   terrain:array<string,array{name:string, color:string}>, places:list<array<string,mixed>>,
     *   links:list<array{a:string, b:string, weight:int}>, you:?string, counts:array{places:int, occupants:int}}
     */
    public function view(int $roundId, ?array $viewer = null): ?array
    {
        $info = $this->store->info($roundId);
        if ($info === null) {
            return null;
        }
        $occupants = $this->store->occupants($roundId);
        $names = $this->hooks->describe === null || $occupants === [] ? []
            : ($this->hooks->describe)($roundId, array_map(static fn(array $o): array => ['kind' => $o['kind'], 'ref' => $o['ref']], $occupants));
        $on = [];
        $you = null;
        foreach ($occupants as $o) {
            $mine = $viewer !== null && $viewer['kind'] === $o['kind'] && $viewer['ref'] === $o['ref'];
            $you = $mine ? $o['place'] : $you;
            $on[$o['place']][] = ['kind' => $o['kind'], 'ref' => $o['ref'], 'name' => (string)($names[$o['kind'] . ':' . $o['ref']] ?? ''),
                'mine' => $mine, 'owner' => $o['owner_kind'] === null ? null : ['kind' => $o['owner_kind'], 'ref' => (int)$o['owner_ref']]];
        }
        $places = [];
        foreach ($this->store->places($roundId) as $p) {
            $places[] = $p + ['name' => $this->placeName($p), 'terrain_name' => $this->lang->name($p['terrain'], 'terrain'),
                'occupants' => $on[$p['key']] ?? []];
        }
        $terrain = [];
        foreach ($this->spec['terrain'] as $key => $t) {
            $terrain[(string)$key] = ['name' => $this->lang->name((string)$key, 'terrain'), 'color' => $t['color']];
        }
        return ['round_id' => $roundId, 'kind' => $info['kind'], 'width' => $info['width'], 'height' => $info['height'],
            'neighbours' => $info['neighbours'], 'terrain' => $terrain, 'places' => $places, 'links' => $this->store->links($roundId),
            'you' => $you, 'counts' => ['places' => count($places), 'occupants' => count($occupants)]];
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
     * @return array{map:array<string,mixed>, place:?array{place:array<string,mixed>, neighbours:list<array<string,mixed>>}}
     * @throws GameError no_such_place
     */
    public function read(int $roundId, ?array $viewer = null, ?string $place = null): array
    {
        $this->ensure($roundId);
        $view = $this->view($roundId, $viewer) ?? throw new \LogicException('The round has no map');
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
}
