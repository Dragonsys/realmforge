<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a game family and its ruleset hand the map (GameMap), since the core knows no empires and no ruleset classes. Each is
 * optional; a game that gives none gets the built-in generator, the placement the `map` section names, and names such as
 * "Empire 4" for what stands on a place.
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
     */
    public function __construct(
        public readonly ?\Closure $generate = null,
        public readonly ?\Closure $choose = null,
        public readonly ?\Closure $populate = null,
        public readonly ?\Closure $describe = null,
        public readonly ?\Closure $locked = null,
    ) {}
}
