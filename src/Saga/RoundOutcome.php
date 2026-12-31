<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/** A ruleset's decision to end the round: the winning character's id (or null for none) and the reason, a language key. */
final readonly class RoundOutcome
{
    public function __construct(public ?int $winnerCharacterId, public string $reason) {}
}
