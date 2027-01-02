<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\GameError;
use RealmForge\Traders\Rulesets\TradersRulesetInterface;

/**
 * What a ship can learn of the space around it (docs/TRADERS_PARITY.md rows U-25 and U-26): the local scan of the sector it stands in, which
 * is free, and the long-range scan of the sectors within a few jumps, which is a switch of the ruleset and costs turns. Both write the
 * explored-sector record (a scan of your own sector counts as visiting it, a long-range scan as seeing the others from afar), and every
 * sector a scan adds is a point of the ship's score. Each scan is one transaction.
 *
 * Phase 2 scans show what exists so far: the sector's zone, its warp links and the ships standing in it. Planets, ports, defences and the
 * sensor levels that lengthen the long-range scan come with the phases that build them.
 */
final class ScanService
{
    public function __construct(
        private ShipTurn $turn,
        private SectorMap $sectors,
        private Exploration $exploration,
        private TradersRulesetInterface $ruleset,
        private ShipStore $ships,
    ) {}

    /**
     * The local scan: the sector the ship stands in, its links and the other ships there. Free.
     * @return array{sector:array{sector:int, name:string, zone:string}, links:list<array{sector:int, name:string, zone:string}>,
     *     ships:list<array{ship_id:int, name:string}>}
     * @throws GameError no_ship, round_closed
     */
    public function local(int $shipId): array
    {
        return $this->turn->run($shipId, function (Ship $ship, int $now): array {
            $ship = $this->exploration->scan($ship, [], $now);
            $links = $this->sectors->describe($ship->roundId, $this->sectors->near($ship->roundId, $ship->sector));
            return [$ship, ['sector' => $this->sectors->describe($ship->roundId, [$ship->sector])[0], 'links' => $links,
                'ships' => $this->ships->standingAt($ship->roundId, $ship->sector, $ship->id)]];
        });
    }

    /**
     * The long-range scan: every sector within the ruleset's reach (nearest first, at most its limit), each with how many jumps away it is,
     * its zone and how many links it has. It costs the ruleset's turns, whatever the ship's turn multiplier.
     * @return array{sector:int, reach:int, spent:int, turns:int, sectors:list<array{sector:int, name:string, zone:string, jumps:int, links:int}>}
     * @throws GameError no_ship, round_closed, scan_off, not_enough_turns
     */
    public function long(int $shipId): array
    {
        $scan = $this->ruleset->travel()['long_range_scan'];
        if (!$scan['enabled']) {
            throw new GameError('scan_off');
        }
        return $this->turn->run($shipId, function (Ship $ship, int $now) use ($scan): array {
            $paid = ShipTurn::pay($ship, $scan['cost'] * 100);
            $near = $this->sectors->adjacency($ship->roundId);
            $within = Plotter::within($near, $ship->sector, $scan['reach'], $scan['limit']);
            $afar = array_column($within, 'sector');
            $after = $this->exploration->scan($paid, $afar, $now);
            $seen = $this->sectors->describe($ship->roundId, $afar);
            foreach ($within as $i => $row) {
                $seen[$i] += ['jumps' => $row['jumps'], 'links' => count($near[$row['sector']] ?? [])];
            }
            return [$after, ['sector' => $ship->sector, 'reach' => $scan['reach'], 'spent' => $ship->turns - $after->turns, 'turns' => $after->turns,
                'sectors' => $seen]];
        });
    }
}
