<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What happened to one unit in a settled turn: where it started and ended (null when it was destroyed), the order that was applied
 * once it was normalised, and how it went. This is the row of `ord_results`, and what a report is cut from.
 *
 * `outcome` is one of the constants below. `reason` is set when the order the player wrote could not be carried out and the unit
 * held instead (`not_adjacent`, `blocked_terrain`, `cannot_move`, `bad_place`, `bad_order`, `support_off` or `unknown_order`).
 * `detail` holds what else is worth keeping: `support` (`effective`, `cut` or `void`) and `cut_by` for a support, `full` and `push`
 * (the strengths) for a move, `strength` for a unit that stayed, `standoff` for a move that bounced at a standoff, and
 * `dislodged_by` with `before` (what the unit's own order had come to) for a unit that was pushed out.
 */
final readonly class UnitResult
{
    public const HELD = 'held';
    public const MOVED = 'moved';
    public const BOUNCED = 'bounced';
    public const SUPPORTED = 'supported';
    public const CUT = 'cut';
    public const VOID = 'void';
    public const RETREATED = 'retreated';
    public const DESTROYED = 'destroyed';

    /**
     * @param array{type:string, to?:string, at?:string, from?:string} $applied
     * @param array<string,mixed> $detail
     */
    public function __construct(
        public int $unit,
        public int $side,
        public string $start,
        public ?string $end,
        public array $applied,
        public string $outcome,
        public ?string $reason = null,
        public array $detail = [],
    ) {}

    /** Whether the unit was pushed out of its place by another unit's move. */
    public function dislodged(): bool
    {
        return isset($this->detail['dislodged_by']);
    }
}
