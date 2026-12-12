<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Random;

/**
 * What the engine tells a ruleset when it performs one of the ruleset's own actions (RulesetInterface::perform()).
 *
 * - $now: the time the action takes effect (Unix seconds); for a queued action, when it is resolved.
 * - $random: the engine's dice; a ruleset rolls through it, never PHP's own functions.
 * - $world: the round-wide numbers.
 * - $protected: the acting empire is still under new-empire protection.
 * - $queued: the action was queued and is being resolved now (the nightly run or its set time).
 */
final readonly class ActionContext
{
    public function __construct(
        public int $now,
        public Random $random,
        public World $world = new World(),
        public bool $protected = false,
        public bool $queued = false,
    ) {}
}
