<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\GameError;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * What managing an empire costs in turns (the ruleset's `management`): building, training, trading (trade deals and
 * player listings) and treaties. 0 by default. In the turn models with turns the cost is paid like any turn; in
 * WorldCalendar a step that costs turns is planned on the Plans page instead, where it fills that many day slots, and
 * the steps that can't be planned (accepting a deal or a treaty, listings) cost nothing there.
 */
final class Management
{
    public const KINDS = ['build', 'train', 'trade', 'treaty'];

    public function __construct(private RulesetInterface $ruleset, private TurnService $turns) {}

    /** The turns a kind of step costs. */
    public function cost(string $kind): int
    {
        return $this->ruleset->management()[$kind] ?? 0;
    }

    /** The day slots a planned step of this kind fills in WorldCalendar: its cost, at least one. */
    public function slots(string $kind): int
    {
        return max(1, $this->cost($kind));
    }

    /**
     * Pay for a step inside its transaction. In WorldCalendar a step that costs turns and can be planned is refused:
     * it must be planned.
     * @throws GameError no_turns, plan_it
     */
    public function charge(Empire $e, string $kind, bool $plannable = true): void
    {
        $cost = $this->cost($kind);
        if ($cost < 1) {
            return;
        }
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            if ($plannable) {
                throw new GameError('plan_it', ['slots' => $cost]);
            }
            return;
        }
        $this->turns->pay($e, $cost);
    }
}
