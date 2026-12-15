<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\GameError;
use RealmForge\Core\ModuleError;
use RealmForge\Core\ModuleHost;
use RealmForge\Core\ModuleLimits;
use RealmForge\Core\ModuleState;
use RealmForge\Engine\Adapters\EmpirePurse;
use RealmForge\Rulesets\TurnModel;

/**
 * The module host of the empire family, for one module (Game::moduleHost()). A move runs inside the empire's own change
 * (EmpireService::change()): the empire's row is locked, the stake is checked and the turns are paid against what it
 * holds, the module's move runs, the daily count goes up and the empire is saved, all in one transaction. Whatever
 * throws, from a refusal to the module's own code, rolls the whole move back.
 *
 * The ruleset's limits for the module come from its `modules` section (ModuleLimits); a module with no entry is
 * refused with `module_off`.
 *
 * forEmpire() changes an empire for a module that works on the round (a draw on `round.daily`): the same locked change,
 * with the module's EmpireChange, clamped by the ruleset's `allow`.
 */
final class EmpireModuleHost implements ModuleHost
{
    /** What a kind of move is called. */
    private const KIND = '/^[a-z][a-z0-9_]{0,31}$/';

    public function __construct(private Game $game, private string $module) {}

    public function play(int $userId, string $kind, callable $move, array $options = []): array
    {
        if (preg_match(self::KIND, $kind) !== 1) {
            throw new \InvalidArgumentException('A kind of move is a short lower-case word (letters, digits and _)');
        }
        $unknown = array_diff(array_keys($options), ['stake', 'turns']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('play() has no option ' . implode(', ', $unknown));
        }
        $game = $this->game;
        if ($game->db->inTransaction()) {
            throw new ModuleError('play() starts a change of its own, so it cannot run inside another one (a hook listener '
                . 'inside a turn): the outer change would save over it. Call it from the module\'s own page or action.');
        }
        $round = $game->rounds->current() ?? throw new GameError('no_round');
        if (!$game->rounds->isOpen($round)) {
            throw new GameError('round_closed');
        }
        $empire = $game->store->forPlayer((int)$round['round_id'], $userId) ?? throw new GameError('no_empire');
        $limits = ModuleLimits::of($this->module, $game->ruleset->feature('modules'))
            ?? throw new GameError('module_off', ['module' => $this->module]);
        $stake = 0;
        if (array_key_exists('stake', $options)) {
            $stake = $options['stake'];
            if (!is_int($stake) || $stake < 1) {
                throw new GameError('bad_stake');
            }
            if ($limits->resource === null) {
                throw new \LogicException("The ruleset's modules.{$this->module} names no resource to stake");
            }
        }
        $cost = $options['turns'] ?? $limits->turns ?? 0;
        $whole = is_int($cost) && $cost >= 0;
        $range = is_array($cost) && array_is_list($cost) && count($cost) === 2 && is_int($cost[0]) && is_int($cost[1])
            && $cost[0] >= 0 && $cost[0] <= $cost[1];
        if (!$whole && !$range) {
            throw new \InvalidArgumentException('The turn cost is a number of turns, or [lowest, highest]');
        }
        $out = [];
        $game->empires->change($empire->id, function (Empire $e) use ($game, $limits, $kind, $move, $stake, $cost, &$out): void {
            $state = new ModuleState($game->db, $game->clock);
            $owner = EmpirePurse::owner($e)->key();
            if ($limits->daily !== null && $state->movesToday($this->module, $owner, $e->roundId) >= $limits->daily) {
                throw new GameError('daily_limit', ['max' => $limits->daily]);
            }
            // a game that does not count turns (WorldCalendar) ignores the cost, as it does for every other action
            $charged = $game->ruleset->turnModel() === TurnModel::WorldCalendar ? 0 : $game->turns->charge($e, $cost);
            $this->checkStake($e, $limits, $stake);
            $play = new EmpirePlay($game, $e, $limits, $state, $kind, $stake);
            $result = $move($play);
            $state->countMove($this->module, $owner, $e->roundId);
            $out = ['kind' => $kind, 'stake' => $stake, 'resource' => $limits->resource, 'net' => $play->net(),
                'balance' => $limits->resource === null ? null : $e->state->resource($limits->resource), 'turns' => $charged,
                'result' => is_array($result) ? $result : []];
        });
        return $out;
    }

    public function forEmpire(int $empireId, callable $change): void
    {
        $game = $this->game;
        if ($game->db->inTransaction()) {
            throw new ModuleError('forEmpire() starts a change of its own, so it cannot run inside another one: in a listener of '
                . 'empire.turn_ended, ask through the EmpireChange the module gets from change($event).');
        }
        $round = $game->rounds->current() ?? throw new GameError('no_round');
        if (!$game->rounds->isOpen($round)) {
            throw new GameError('round_closed');
        }
        if (ModuleLimits::of($this->module, $game->ruleset->feature('modules')) === null) {
            throw new GameError('module_off', ['module' => $this->module]);
        }
        $game->empires->change($empireId, function (Empire $e) use ($game, $change, $round): void {
            if ($e->roundId !== (int)$round['round_id']) {
                throw new GameError('no_empire');
            }
            $set = new EmpireChanges($e, $game->ruleset, $game->db, $game->news, $game->empires, $game->clock->now());
            $change($set->by($this->module));
            $set->apply();
        });
    }

    /**
     * The stake against the cap and the balance, now that the turn cost is paid.
     * @throws GameError stake_too_high, not_enough
     */
    private function checkStake(Empire $e, ModuleLimits $limits, int $stake): void
    {
        if ($stake < 1 || $limits->resource === null) {
            return;
        }
        $have = $e->state->resource($limits->resource);
        $cap = $limits->cap($have);
        if ($cap !== null && $stake > $cap) {
            throw new GameError('stake_too_high', ['max' => $cap, 'resource' => $limits->resource]);
        }
        if ($stake > $have) {
            throw new GameError('not_enough', ['resource' => $limits->resource, 'need' => $stake, 'have' => $have]);
        }
    }
}
