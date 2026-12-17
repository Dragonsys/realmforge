<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * A module's read-only look at the running round's map (ModuleContext::map(), module API 2): its places and who stands
 * where, as the game shows them to anyone. It has no way to place, move or take anything off the map. Each call reads the
 * round that is running when it is made, and answers empty (or null) when none is.
 */
final class MapReader
{
    /** @param \Closure $round gives the running round's id, or null */
    public function __construct(private GameMap $map, private \Closure $round) {}

    /** The kind of map: grid, hex or graph. */
    public function kind(): string
    {
        return (string)$this->map->spec()['kind'];
    }

    /**
     * @return ?array<string,mixed> the map as the game shows it (GameMap::view(): kind, size, terrain, places with what stands on
     *   them, links), or null when no round is running
     */
    public function view(): ?array
    {
        $round = ($this->round)();
        return $round === null ? null : $this->map->view($round);
    }

    /** @return list<array<string,mixed>> every place: key, name, x, y, terrain, terrain name and occupants (kind, ref, name) */
    public function places(): array
    {
        return $this->view()['places'] ?? [];
    }

    /** One place with the places next to it (GameMap::detail()), or null. @return ?array{place:array<string,mixed>, neighbours:list<array<string,mixed>>} */
    public function place(string $key): ?array
    {
        $view = $this->view();
        return $view === null ? null : GameMap::detail($view, $key);
    }

    /** What stands on the map: kind, ref, the place's key and the thing's name, in one place or all. @return list<array{kind:string, ref:int, place:string, name:string}> */
    public function occupants(?string $place = null): array
    {
        $out = [];
        foreach ($this->places() as $p) {
            foreach ($place === null || $place === $p['key'] ? $p['occupants'] : [] as $o) {
                $out[] = ['kind' => $o['kind'], 'ref' => $o['ref'], 'place' => $p['key'], 'name' => $o['name']];
            }
        }
        return $out;
    }

    /** Where a thing stands (its place's key, name, terrain, x and y), or null. @return ?array<string,mixed> */
    public function whereIs(string $kind, int $ref): ?array
    {
        $round = ($this->round)();
        return $round === null ? null : $this->map->whereIs($round, $kind, $ref);
    }
}
