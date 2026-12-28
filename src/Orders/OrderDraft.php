<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * An order as a player wrote it, before it is stored: the unit it is for, its type, and the places it names (`to` for a move or
 * for the place a support moves into, `at` for the place a support holds, `from` for where a supported move starts). `retreat`
 * is the ordered list of places a unit would fall back to, and `extra` holds what an extra order type of the ruleset carries.
 *
 * An order a side gives as a whole, with no unit to carry it (an extra type with `scope: side`), has the unit 0, which no unit ever
 * has, and names its place, if it takes one, in `to`; forSide() makes one and isForSide() tells it.
 */
final readonly class OrderDraft
{
    /** The unit of an order that no unit carries. */
    public const NO_UNIT = 0;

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

    /**
     * An order of a side as a whole.
     * @param array<string,mixed> $extra
     */
    public static function forSide(string $type, ?string $place = null, array $extra = []): self
    {
        return new self(self::NO_UNIT, $type, $place, null, null, [], $extra);
    }

    /** Whether the order is one no unit carries. */
    public function isForSide(): bool
    {
        return $this->unit === self::NO_UNIT;
    }
}
