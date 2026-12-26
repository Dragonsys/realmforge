<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/** A turn once its moves are made: what the ruleset's `settle()` hook is told, and the board as it stands afterwards. */
final readonly class Moved
{
    public function __construct(public TurnOutcome $outcome, public Board $board) {}
}
