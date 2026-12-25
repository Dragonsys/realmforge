<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What happened when a turn was settled, as the ruleset's `settle()` hook receives it: who moved (unit id => [from, to]), who was
 * dislodged and who was destroyed (unit ids), and the places that ended empty after a tie (standoffs). A turn where everything
 * holds, which is all that phase 1 settles, has none of them.
 */
final readonly class TurnOutcome
{
    /**
     * @param array<int,array{0:string,1:string}> $moved
     * @param list<int> $dislodged
     * @param list<int> $destroyed
     * @param list<string> $standoffs
     */
    public function __construct(
        public int $roundId,
        public int $turnNo,
        public array $moved = [],
        public array $dislodged = [],
        public array $destroyed = [],
        public array $standoffs = [],
    ) {}

    /** The outcome of a turn in which every unit holds: nothing moves and nothing is lost. */
    public static function holdAll(int $roundId, int $turnNo): self
    {
        return new self($roundId, $turnNo);
    }
}
