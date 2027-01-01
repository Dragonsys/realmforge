<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * What a new day did to a character: the character as the day leaves it, and notes for the player, each a language key with its
 * parameters (never finished English), worded from `note.<key>`.
 */
final readonly class DayReport
{
    /** @param list<array{key:string, params:array<string,mixed>}> $notes */
    public function __construct(public CharacterState $state, public array $notes = []) {}
}
