<?php

declare(strict_types=1);

namespace RealmForge\Shared\Contracts;

use RealmForge\Core\Random;

/**
 * What a family does for a round-wide event that needs its ruleset (an event with `hook: true`, shared feature
 * `events`): the family hands the event to its ruleset's own code and applies whatever that code returns to the
 * owners, each owner in a transaction of its own, the way its daily run applies a ruleset's items. The feature never
 * sees the family's items, only how many owners they changed.
 */
interface Strike
{
    /**
     * Run an event for the owners the feature chose (its scope), once.
     * @param list<Owner> $owners the owners in scope, oldest first; the ruleset changes none outside them
     * @return int how many owners it changed
     */
    public function strike(int $roundId, string $event, array $owners, Random $random): int;
}
