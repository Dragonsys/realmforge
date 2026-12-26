<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * A unit's order as the resolver reads it. `hold` has no places. `move` names the place it enters in `to`. A support names what
 * it backs: `at` for a hold at that place, or `from` and `to` for a move from the first place into the second. `retreat` is the
 * ordered list of places the unit would fall back to if it were pushed out. Orders name places, never other units
 * (docs/ORDERS_PLAN.md#units-and-orders).
 *
 * Any other type is an order the ruleset declared as its own; the resolver does not know it and holds the unit.
 */
final readonly class Order
{
    /** @param list<string> $retreat */
    public function __construct(
        public int $unit,
        public string $type,
        public ?string $to = null,
        public ?string $at = null,
        public ?string $from = null,
        public array $retreat = [],
    ) {}

    /** @param list<string> $retreat */
    public static function hold(int $unit, array $retreat = []): self
    {
        return new self($unit, 'hold', retreat: $retreat);
    }

    /** @param list<string> $retreat */
    public static function move(int $unit, string $to, array $retreat = []): self
    {
        return new self($unit, 'move', to: $to, retreat: $retreat);
    }

    /** A support for the unit that holds at $at. @param list<string> $retreat */
    public static function supportHold(int $unit, string $at, array $retreat = []): self
    {
        return new self($unit, 'support', at: $at, retreat: $retreat);
    }

    /** A support for the move from $from into $to. @param list<string> $retreat */
    public static function supportMove(int $unit, string $from, string $to, array $retreat = []): self
    {
        return new self($unit, 'support', to: $to, from: $from, retreat: $retreat);
    }

    public function isMove(): bool
    {
        return $this->type === 'move';
    }

    /** @return array{type:string, to?:string, at?:string, from?:string} the order without its empty parts, as ord_results keeps it */
    public function applied(): array
    {
        $out = ['type' => $this->type];
        if ($this->to !== null) {
            $out['to'] = $this->to;
        }
        if ($this->at !== null) {
            $out['at'] = $this->at;
        }
        if ($this->from !== null) {
            $out['from'] = $this->from;
        }
        return $out;
    }
}
