<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * A turn once its moves are made: what the ruleset's `settle()` hook is told, the board as it stands afterwards, and what the reports
 * are built from (the board the turn started on, the resolver's outcome, the events cut from it and what each side could see).
 */
final readonly class Moved
{
    /** @param list<Event> $events */
    public function __construct(
        public TurnOutcome $outcome,
        public Board $board,
        public Outcome $result,
        public Board $before,
        public Vision $vision,
        public array $events,
    ) {}
}
