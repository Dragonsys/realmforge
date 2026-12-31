<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * A character as the database holds it: the plain values the ruleset's hooks read (`state`) and what belongs to the service and never to
 * the ruleset, who it is (its name, its player, its round) and where it stands in time (the index of the game day it last began, DayClock).
 */
final readonly class StoredCharacter
{
    public function __construct(
        public int $id,
        public int $roundId,
        public int $userId,
        public string $name,
        public CharacterState $state,
        public int $dayIdx,
        public int $score,
        public int $createdAt,
        public int $actedAt,
    ) {}
}
