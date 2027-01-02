<?php

declare(strict_types=1);

namespace RealmForge\Traders;

/**
 * A ship exploring (docs/TRADERS_PARITY.md row U-28): every way it comes to know a sector goes through here, so the explored-sector record,
 * the core map's memory for the galaxy map's fog and the ship's score always agree. A ship scores a point for every sector that is new to it.
 * It writes inside the caller's transaction and stores nothing of the ship: the caller saves the ship this returns.
 */
final class Exploration
{
    public function __construct(private ExploredStore $explored, private SectorMap $sectors) {}

    /** The ship has arrived in a sector: it stands there now, and has explored it. */
    public function arrive(Ship $ship, int $sector, int $now): Ship
    {
        $new = $this->explored->mark($ship->id, [$sector], true, $now);
        $this->sectors->stand($ship->roundId, $ship->id, $sector, $now);
        $this->sectors->see($ship->roundId, $ship->id, $new, $now);
        return $ship->with(['sector' => $sector, 'score' => $ship->score + count($new)]);
    }

    /**
     * The ship has scanned: the sector it stands in counts as visited, and the others, seen from afar, as seen.
     * @param list<int> $afar
     */
    public function scan(Ship $ship, array $afar, int $now): Ship
    {
        $here = $this->explored->mark($ship->id, [$ship->sector], true, $now);
        $seen = $this->explored->mark($ship->id, $afar, false, $now);
        $this->sectors->see($ship->roundId, $ship->id, [...$here, ...$seen], $now);
        return $ship->with(['score' => $ship->score + count($here) + count($seen)]);
    }
}
