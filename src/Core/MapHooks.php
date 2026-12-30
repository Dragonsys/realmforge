<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a game family and its ruleset hand the map (GameMap), since the core knows no empires and no ruleset classes. Each is
 * optional; a game that gives none gets the built-in generator, the placement the `map` section names, names such as
 * "Empire 4" for what stands on a place, and the `map.rules` data for reach, travel and sight.
 */
final class MapHooks
{
    /**
     * @param ?\Closure $generate (spec, Random): the ruleset class's own layout (MapGenerator's shape), or null for the built-in
     * @param ?\Closure $choose (kind, ref, free places, occupants): the place key a ruleset class picks for a new occupant, or null
     *     to place it by the section's `start.mode`; the free places are those with room, each with key, x, y and terrain
     * @param ?\Closure $populate (round id): after a map is made, put on it what the family keeps already (raider camps)
     * @param ?\Closure $describe (round id, list of kind and ref): the names of what stands on the map, "kind:ref" => name
     * @param ?\Closure $locked (round id): whether the round has an empire yet, which ends the admin's right to regenerate
     * @param ?\Closure $reach (action, type, from, to, distance): whether the one may act on the other, or null for the `rules`;
     *     `from` and `to` are the things (`kind`, `ref`, and their place: `place`, `x`, `y`, `terrain`), `distance` the steps (or
     *     link weights) between them, null when no route joins them
     * @param ?\Closure $travel (action, type, from, to, distance, minutes): the minutes the trip takes (`minutes` is what the
     *     `rules` say), or null for the `rules`
     * @param ?\Closure $sight (viewer, distances): the keys of the places the viewer sees (`viewer` is one thing: `kind`, `ref` and its
     *     `place` (asked once for each of a viewer's things when it is made of several); `distances` is place key => distance from it), or null for the `rules`
     * @param ?\Closure $holders (round id): who holds each place whose standing the family keeps itself, as place key => `kind`, `ref` and
     *     `name` of the holder (a side, in an Orders game). The view marks those places and ignores a key it does not have; the answer is
     *     public, so it shows on every place the viewer knows, in sight or not. Null for a game with no such holding
     */
    public function __construct(
        public readonly ?\Closure $generate = null,
        public readonly ?\Closure $choose = null,
        public readonly ?\Closure $populate = null,
        public readonly ?\Closure $describe = null,
        public readonly ?\Closure $locked = null,
        public readonly ?\Closure $reach = null,
        public readonly ?\Closure $travel = null,
        public readonly ?\Closure $sight = null,
        public readonly ?\Closure $holders = null,
    ) {}
}
