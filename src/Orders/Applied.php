<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What the settlement did with the changes a ruleset's `settle()` hook asked for (SettleResult): the units it took off the board and
 * the units it put on it (each with its id, its side, its type and the place it stood on or was put on), and what each side could see
 * of the board once they were made. The reports are built from it, and its events are written to `ord_events` after the movement's own.
 */
final readonly class Applied
{
    /**
     * @param list<array{unit:int, side:int, type:string, place:string}> $created
     * @param list<array{unit:int, side:int, type:string, place:string}> $removed
     * @param ?Vision $vision what the sides see at the end of the turn once the units are changed; null when nothing was changed
     */
    public function __construct(
        public array $created = [],
        public array $removed = [],
        public ?Vision $vision = null,
    ) {}

    /** Whether no unit was added or taken away. */
    public function none(): bool
    {
        return $this->created === [] && $this->removed === [];
    }

    /**
     * The events of the changes, in the order they were made: the units taken off the board, then the ones put on it, each by unit id.
     * @return list<Event>
     */
    public function events(): array
    {
        $out = [];
        foreach ([[Event::REMOVE, $this->removed], [Event::CREATE, $this->created]] as [$kind, $units]) {
            usort($units, static fn(array $a, array $b): int => $a['unit'] <=> $b['unit']);
            foreach ($units as $u) {
                $out[] = new Event($kind, $u['place'], null, [$u['unit']], [$u['side']], ['type' => $u['type']]);
            }
        }
        return $out;
    }
}
