<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/** A ruleset's decision to end the round: the winning side (or null for none) and the reason, a language key. */
final readonly class RoundOutcome
{
    public function __construct(public ?int $winnerSideId, public string $reason) {}
}
