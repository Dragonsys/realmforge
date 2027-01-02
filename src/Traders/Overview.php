<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Clock;
use RealmForge\Core\Lang;
use RealmForge\Core\RoundService;
use RealmForge\Traders\Rulesets\TradersRulesetInterface;

/**
 * What a player sees of the running round and of their own ship, as plain data for the pages and the JSON API (docs/API.md): the round, the
 * galactic date, and the ship with its turns, where it stands and what it can do from there. It reads only; the turns the ship is owed are
 * counted in as they would be paid, so the numbers are what the next action will find.
 */
final class Overview
{
    public function __construct(
        private Clock $clock,
        private Lang $lang,
        private TradersRulesetInterface $ruleset,
        private RoundService $rounds,
        private ShipStore $ships,
        private ShipTurn $turn,
        private ExploredStore $explored,
        private SectorMap $sectors,
        private ShipService $service,
        private Turns $turns,
    ) {}

    /**
     * The running round (null with none), whether it is open for play, the galactic date and the player's ship (null before it is made).
     * @return array{round:?array{round_id:int, name:string, number:int}, open:bool, gsd:?array{day:int, hundredths:int, text:string},
     *     ship:?array<string,mixed>}
     */
    public function of(int $userId): array
    {
        $round = $this->rounds->current();
        if ($round === null) {
            return ['round' => null, 'open' => false, 'gsd' => null, 'ship' => null];
        }
        $ship = $this->ships->forPlayer($round['round_id'], $userId);
        return ['round' => ['round_id' => $round['round_id'], 'name' => $round['name'], 'number' => $round['number']],
            'open' => $this->rounds->isOpen($round), 'gsd' => GalacticDate::at($this->clock->now(), $round['starts_at']),
            'ship' => $ship === null ? null : $this->describe($ship, $round['starts_at'])];
    }

    /**
     * A ship, described: `ship_id`, `name`, the `sector` it stands in and its `links`, its `turns` (`held`, the cap `max`, the warning mark
     * `warn_at`, `near`, `full`, `full_in` in seconds, what a tick gives and how often), the `turn_multiplier`, `turns_used`, `score` (the
     * sectors explored, which is also how many it has in the `explored` count), its `rank`, the `reminder` setting, what the ruleset lets it
     * do (`free_flight`, `long_range_scan`, `max_jumps`) and the galactic date.
     * @return array<string,mixed>
     */
    public function describe(Ship $ship, ?int $roundStart = null): array
    {
        $now = $this->clock->now();
        $paid = $this->turn->paid($ship, $now);
        $travel = $this->ruleset->travel();
        $start = $roundStart ?? ($this->rounds->details($ship->roundId)['starts_at'] ?? $now);
        return ['ship_id' => $ship->id, 'name' => $ship->name, 'sector' => $this->sectors->describe($ship->roundId, [$ship->sector])[0],
            'links' => $this->sectors->describe($ship->roundId, $this->sectors->near($ship->roundId, $ship->sector)),
            'turns' => ['held' => $paid->turns, 'per_tick' => $this->turns->perTick(), 'tick_minutes' => intdiv($this->turns->tickSeconds, 60)]
                + $this->turns->status($paid->turns, $paid->turnsAt, $now),
            'turn_multiplier' => $ship->multiplier / 100, 'turns_used' => $ship->turnsUsed, 'score' => $ship->score,
            'rank' => $this->ships->rank($ship->roundId, $ship->id), 'explored' => $this->explored->count($ship->id),
            'reminder' => $this->service->reminderOn($ship->userId),
            'free_flight' => $travel['free_flight']['enabled'], 'long_range_scan' => $travel['long_range_scan']['enabled'],
            'max_jumps' => $travel['max_jumps'], 'gsd' => GalacticDate::at($now, $start)];
    }

    /** The note under every page's header for a ship whose turns are nearly or completely full, or null while they are not. */
    public function note(int $userId): ?string
    {
        $round = $this->rounds->current();
        $ship = $round === null ? null : $this->ships->forPlayer($round['round_id'], $userId);
        if ($ship === null) {
            return null;
        }
        $now = $this->clock->now();
        $paid = $this->turn->paid($ship, $now);
        $status = $this->turns->status($paid->turns, $paid->turnsAt, $now);
        if ($status['full']) {
            return $this->lang->t('turns.full', ['max' => $status['max']]);
        }
        return $status['near'] ? $this->lang->t('turns.near', ['turns' => $paid->turns, 'max' => $status['max']]) . ' '
            . strtr($this->lang->t('turns.full_in'), ['{time}' => $this->lang->span($status['full_in'])]) : null;
    }
}
