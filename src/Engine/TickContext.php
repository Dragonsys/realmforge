<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Random;
use RealmForge\Core\SystemRandom;

/**
 * What the engine tells a ruleset when it runs one tick for one empire.
 *
 * - $action: the focus action the turn was spent on (a key from the ruleset's `actions`), or null for a plain tick
 *   (a scheduled economy tick, or an auto-played day).
 * - $scale: the share of a full turn this tick stands for. DailyTurns and WorldCalendar ticks are 1.0; a
 *   ContinuousWithActions ruleset that ticks every 10 minutes but states its numbers per hour passes 1/6.
 * - $protected: the empire is still under new-empire protection.
 * - $now: the time the tick stands for (Unix seconds).
 * - $random: the engine's dice. A ruleset that rolls anything in its tick (a lucky find, a bad harvest) asks this
 *   source, never PHP's own functions, so tests can pass a source with known numbers.
 * - $world: the round-wide numbers (an empty World where the engine has none, such as a forecast).
 * - $nightly: this is the nightly run's step (RulesetInterface::nightly()), not a turn.
 * - $partners: the empire's partners in active treaties (EmpireStore::partners()): treaty, type, the empire's role,
 *   the partner's id, land, score and net worth as last saved, and whole hours held.
 */
final readonly class TickContext
{
    public function __construct(
        public ?string $action = null,
        public float $scale = 1.0,
        public bool $protected = false,
        public int $now = 0,
        public Random $random = new SystemRandom(),
        public World $world = new World(),
        public bool $nightly = false,
        /** @var list<array{treaty_id:int, type:string, role:string, empire_id:int, land:int, score:int, networth:int, hours:int, terms:array<string,int|float>|null}> */
        public array $partners = [],
    ) {}
}
