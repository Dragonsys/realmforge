<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * New empires are untouchable for a while, measured the way their turn model counts time: spent turns (DailyTurns),
 * hours (ContinuousWithActions) or in-game days (WorldCalendar), all from the ruleset's pace.
 *
 * What it keeps an empire out of is the ruleset's `protection.blocks`: attacks and ops by default, and on top of those
 * trade deals, aid and the market where the ruleset says so.
 */
final class Protection
{
    public function __construct(private RulesetInterface $ruleset, private Clock $clock) {}

    public function active(Empire $e): bool
    {
        return $this->remaining($e) > 0;
    }

    /** Does protection keep empires out of this (attack, ops, trade, aid or market)? */
    public function blocks(string $what): bool
    {
        return in_array($what, $this->ruleset->protection()['blocks'], true);
    }

    /** Is the empire under protection that keeps it out of this? */
    public function shields(Empire $e, string $what): bool
    {
        return $this->blocks($what) && $this->active($e);
    }

    /**
     * Refuse when protection keeps either side out of a trade deal, aid or the market.
     * @throws GameError empire_out (the actor), target_out (the other side), protected_trade, protected_aid,
     *     protected_market (the actor), partner_protected_trade, partner_protected_aid (the other side)
     */
    public function check(string $what, Empire $actor, ?Empire $other = null): void
    {
        if (!$actor->inPlay()) {
            throw new GameError('empire_out', ['name' => $actor->name]);
        }
        if ($other !== null && !$other->inPlay()) {
            throw new GameError('target_out', ['name' => $other->name]);
        }
        if ($this->shields($actor, $what)) {
            throw match ($what) {
                'trade' => new GameError('protected_trade'),
                'aid' => new GameError('protected_aid'),
                default => new GameError('protected_market'),
            };
        }
        if ($other !== null && $this->shields($other, $what)) {
            throw $what === 'aid' ? new GameError('partner_protected_aid', ['name' => $other->name])
                : new GameError('partner_protected_trade', ['name' => $other->name]);
        }
    }

    /**
     * What is left of the protection: turns for DailyTurns, otherwise seconds. 0 when it is over, or when the empire
     * left it early.
     */
    public function remaining(Empire $e): int
    {
        if ($e->protectionEndedAt !== null) {
            return 0;
        }
        $pace = $this->ruleset->pace();
        $left = match ($this->ruleset->turnModel()) {
            TurnModel::DailyTurns => $pace['protection_turns'] - $e->turnsUsed,
            TurnModel::ContinuousWithActions => $e->createdAt + $pace['protection_hours'] * 3600 - $this->clock->now(),
            TurnModel::WorldCalendar => $e->createdAt + $pace['protection_days'] * $pace['day_minutes'] * 60 - $this->clock->now(),
        };
        return max(0, $left);
    }
}
