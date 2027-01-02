<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\GameError;
use RealmForge\Traders\Rulesets\TradersRulesetInterface;

/**
 * How a ship gets from sector to sector (docs/TRADERS_PARITY.md rows U-17 and U-21 to U-24): a warp jump along a link, a free flight
 * straight to any sector when the ruleset allows it, the course plotter, and the autopilot that follows a plotted course. Each move is
 * one transaction (ShipTurn), so a ship is either where it was with the turns it had or where it wanted to be having paid for it.
 *
 * A jump costs one jump times the ship's turn multiplier, and a flight costs what Turns::flight() says times the same multiplier; both are
 * paid in hundredths of a turn, so a ship that pays half a turn a jump carries the half to its next jump. Everywhere it arrives the ship
 * explores the sector, and every sector new to it is a point of its score.
 */
final class TravelService
{
    public function __construct(
        private ShipTurn $turn,
        private SectorMap $sectors,
        private Exploration $exploration,
        private TradersRulesetInterface $ruleset,
        private AutopilotStops $stops,
    ) {}

    /**
     * A warp jump to a sector the ship's own is linked to.
     * @return array{from:int, to:int, spent:int, turns:int, sector:array{sector:int, name:string, zone:string}}
     * @throws GameError no_ship, round_closed, no_such_sector, already_there, not_linked, not_enough_turns
     */
    public function jump(int $shipId, int $to): array
    {
        return $this->turn->run($shipId, function (Ship $ship, int $now) use ($to): array {
            $this->checkDestination($ship, $to);
            if (!in_array($to, $this->sectors->near($ship->roundId, $ship->sector), true)) {
                throw new GameError('not_linked', ['from' => (string)$ship->sector, 'to' => (string)$to]);
            }
            return $this->travelled($ship, ShipTurn::pay($ship, $ship->multiplier), $to, $now);
        });
    }

    /**
     * A free flight straight to any sector, for as many turns as the distance asks.
     * @return array{from:int, to:int, spent:int, turns:int, sector:array{sector:int, name:string, zone:string}, distance:float}
     * @throws GameError no_ship, round_closed, free_flight_off, no_such_sector, already_there, not_enough_turns
     */
    public function fly(int $shipId, int $to): array
    {
        $flight = $this->ruleset->travel()['free_flight'];
        if (!$flight['enabled']) {
            throw new GameError('free_flight_off');
        }
        return $this->turn->run($shipId, function (Ship $ship, int $now) use ($to, $flight): array {
            $this->checkDestination($ship, $to);
            $distance = $this->distance($ship->roundId, $ship->sector, $to);
            $turns = Turns::flight($distance, $flight['speed'], $flight['cost_multiplier']);
            [$after, $answer] = $this->travelled($ship, ShipTurn::pay($ship, $turns * $ship->multiplier), $to, $now);
            return [$after, $answer + ['distance' => round($distance, 1)]];
        });
    }

    /**
     * The shortest course from where the ship stands to a sector, at most the ruleset's `max_jumps` long, and what it would cost the ship now.
     * It changes nothing, and is free.
     * @return array{from:int, to:int, route:list<array{sector:int, name:string, zone:string}>, jumps:int, turns:int, have:int, enough:bool,
     *     max_jumps:int}
     * @throws GameError no_ship, no_such_sector, already_there, route_too_long
     */
    public function plot(int $shipId, int $to): array
    {
        $ship = $this->turn->current($shipId);
        $this->checkDestination($ship, $to);
        $route = $this->course($ship, $to);
        $cost = Turns::charge(count($route) * $ship->multiplier, $ship->frac)['whole'];
        return ['from' => $ship->sector, 'to' => $to, 'route' => $this->sectors->describe($ship->roundId, $route), 'jumps' => count($route), 'turns' => $cost,
            'have' => $ship->turns, 'enough' => $cost <= $ship->turns, 'max_jumps' => $this->ruleset->travel()['max_jumps']];
    }

    /**
     * Fly the shortest course to a sector, jump by jump, until the ship gets there or something stops it (AutopilotStops: running out of
     * turns is the first reason). The jumps made stand even when it stops short, and all of them are one transaction. A ship that cannot
     * make the first jump is refused, as a jump would be.
     * @return array{from:int, to:int, route:list<array{sector:int, name:string, zone:string}>, moved:int, at:int, spent:int, turns:int,
     *     stopped:?string}
     * @throws GameError no_ship, round_closed, no_such_sector, already_there, route_too_long, not_enough_turns, autopilot_stopped
     */
    public function autopilot(int $shipId, int $to): array
    {
        return $this->turn->run($shipId, function (Ship $ship, int $now) use ($to): array {
            $this->checkDestination($ship, $to);
            $route = $this->course($ship, $to);
            $start = $ship;
            $moved = 0;
            $stopped = null;
            foreach ($route as $next) {
                $whole = Turns::charge($ship->multiplier, $ship->frac)['whole'];
                $stopped = $this->stops->reason($ship, $next, $whole);
                if ($stopped !== null) {
                    break;
                }
                $ship = $this->exploration->arrive(ShipTurn::pay($ship, $ship->multiplier), $next, $now);
                $moved++;
            }
            if ($moved === 0) {
                throw $stopped === 'turns' ? new GameError('not_enough_turns', ['need' => Turns::charge($ship->multiplier, $ship->frac)['whole'],
                    'have' => $ship->turns]) : new GameError('autopilot_stopped', ['reason' => (string)$stopped]);
            }
            return [$ship, ['from' => $start->sector, 'to' => $to, 'route' => $this->sectors->describe($ship->roundId, $route), 'moved' => $moved,
                'at' => $ship->sector, 'spent' => $start->turns - $ship->turns, 'turns' => $ship->turns, 'stopped' => $stopped]];
        });
    }

    // ------------------------------------------------------------------ the pieces

    /**
     * A sector the ship may travel to at all: one the universe has, other than the one it stands in.
     * @throws GameError no_such_sector, already_there
     */
    private function checkDestination(Ship $ship, int $to): void
    {
        if ($to < 1 || !$this->sectors->exists($ship->roundId, $to)) {
            throw new GameError('no_such_sector', ['sector' => (string)$to]);
        }
        if ($to === $ship->sector) {
            throw new GameError('already_there', ['sector' => (string)$to]);
        }
    }

    /**
     * The route from the ship's sector to another, within the ruleset's limit.
     * @return list<int> the sectors to pass through, the last of them the destination
     * @throws GameError route_too_long
     */
    private function course(Ship $ship, int $to): array
    {
        $max = $this->ruleset->travel()['max_jumps'];
        return Plotter::route($this->sectors->adjacency($ship->roundId), $ship->sector, $to, $max) ?? throw new GameError('route_too_long', ['max' => $max]);
    }

    /** How far apart two sectors are, in light-years. */
    private function distance(int $roundId, int $from, int $to): float
    {
        $a = $this->sectors->position($roundId, $from) ?? throw new GameError('no_such_sector', ['sector' => (string)$from]);
        $b = $this->sectors->position($roundId, $to) ?? throw new GameError('no_such_sector', ['sector' => (string)$to]);
        return hypot($a['x'] - $b['x'], $a['y'] - $b['y']);
    }

    /**
     * The ship arrives in a sector after paying for it: the answer of a jump or a flight.
     * @return array{0:Ship, 1:array{from:int, to:int, spent:int, turns:int, sector:array{sector:int, name:string, zone:string}}}
     */
    private function travelled(Ship $before, Ship $paid, int $to, int $now): array
    {
        $after = $this->exploration->arrive($paid, $to, $now);
        return [$after, ['from' => $before->sector, 'to' => $to, 'spent' => $before->turns - $after->turns, 'turns' => $after->turns,
            'sector' => $this->sectors->describe($after->roundId, [$to])[0]]];
    }
}
