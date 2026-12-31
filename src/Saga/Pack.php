<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * What a character owns, counted: what it carries and what it wears, and how many of an item or of a kind of item that comes to. What it
 * may hold (the stack and the limit of an item's kind) is the services' rule, and this only answers how much there is.
 */
final readonly class Pack
{
    /**
     * @param array<string,int> $carried item key => how many are carried
     * @param array<string,string> $worn slot => the item worn there
     * @param array<string,array{type:string}> $items the ruleset's items, to tell what kind each is
     */
    public function __construct(public array $carried, public array $worn, private array $items) {}

    /** How many of an item, carried and worn together. */
    public function held(string $item): int
    {
        return ($this->carried[$item] ?? 0) + count(array_keys($this->worn, $item, true));
    }

    /** How many items of a kind, carried and worn together. */
    public function ofType(string $type): int
    {
        $count = 0;
        foreach (array_unique([...array_keys($this->carried), ...array_values($this->worn)]) as $item) {
            if (($this->items[$item]['type'] ?? null) === $type) {
                $count += $this->held($item);
            }
        }
        return $count;
    }
}
