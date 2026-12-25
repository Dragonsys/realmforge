<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * An order as a player wrote it, before it is stored: the unit it is for, its type, and the places it names (`to` for a move or
 * for the place a support moves into, `at` for the place a support holds, `from` for where a supported move starts). `retreat`
 * is the ordered list of places a unit would fall back to, and `extra` holds what an extra order type of the ruleset carries.
 */
final readonly class OrderDraft
{
    /**
     * @param list<string> $retreat
     * @param array<string,mixed> $extra
     */
    public function __construct(
        public int $unit,
        public string $type,
        public ?string $to = null,
        public ?string $at = null,
        public ?string $from = null,
        public array $retreat = [],
        public array $extra = [],
    ) {}
}
