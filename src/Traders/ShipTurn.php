<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;

/**
 * The frame every action of a captain's ship runs in: one transaction, the ship's row taken first so two actions on it never overlap, the
 * round checked to be open, and the turns the ship is owed paid up to this moment before the action looks at them. What the action itself
 * decides is left to the callback, which is given the ship as it stands and the time, and answers with the ship as it became. The ship is
 * stored with the time of the action as the last it was played, so a refusal (an exception) leaves the ship exactly as it was: a turn is
 * never half spent.
 */
final class ShipTurn
{
    public function __construct(private Database $db, private Clock $clock, private ShipStore $ships, private Turns $turns) {}

    /**
     * Run $do on the ship in a transaction.
     * @template T
     * @param callable(Ship,int):array{0:Ship, 1:T} $do the ship with its turns paid and the time; the ship as it became, and what to answer
     * @return T
     * @throws GameError no_ship, round_closed, and whatever $do refuses with
     */
    public function run(int $shipId, callable $do): mixed
    {
        return $this->db->transaction(function () use ($shipId, $do): mixed {
            $ship = $this->ships->find($shipId, true) ?? throw new GameError('no_ship');
            $now = $this->clock->now();
            if ($this->ships->roundOpen($ship->roundId, $now) !== true) {
                throw new GameError('round_closed');
            }
            [$after, $answer] = $do($this->paid($ship, $now), $now);
            // a ship that has spent turns since it was full is told again when it next fills
            $this->ships->save($after->with(['actedAt' => $now, 'warned' => $after->warned && $after->turns >= $this->turns->cap()]));
            return $answer;
        });
    }

    /**
     * The ship as it stands now, with the turns it is owed counted in, without storing anything: what a page or a read of the API shows.
     * @throws GameError no_ship
     */
    public function current(int $shipId): Ship
    {
        return $this->paid($this->ships->find($shipId) ?? throw new GameError('no_ship'), $this->clock->now());
    }

    /** The ship with the turns it is owed up to $now. */
    public function paid(Ship $ship, int $now): Ship
    {
        $held = $this->turns->accrue($ship->turns, $ship->turnsAt, $ship->actedAt, $now);
        return $ship->with(['turns' => $held['turns'], 'turnsAt' => $held['at']]);
    }

    /**
     * The ship after paying a cost in hundredths of a turn.
     * @throws GameError not_enough_turns (params `need` and `have`)
     */
    public static function pay(Ship $ship, int $hundredths): Ship
    {
        $cost = Turns::charge($hundredths, $ship->frac);
        if ($cost['whole'] > $ship->turns) {
            throw new GameError('not_enough_turns', ['need' => $cost['whole'], 'have' => $ship->turns]);
        }
        return $ship->with(['turns' => $ship->turns - $cost['whole'], 'frac' => $cost['frac'], 'turnsUsed' => $ship->turnsUsed + $cost['whole']]);
    }
}
