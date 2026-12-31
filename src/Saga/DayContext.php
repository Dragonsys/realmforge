<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Random;

/** What a new day's hook is given besides the character: the day's number (counted from the round's first day) and the game's dice. */
final readonly class DayContext
{
    public function __construct(public int $day, public Random $random) {}
}
