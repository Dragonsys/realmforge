<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What the ruleset decided once a turn's moves were made: whether the round is over, what its `settle()` hook noted for each
 * side's report (`SettleResult::$notes`), and the units it added or took away (`$applied`).
 */
final readonly class Concluded
{
    /** @param array<int,list<array{key:string, params:array<string,mixed>}>> $notes side id => notes */
    public function __construct(public ?RoundOutcome $ended = null, public array $notes = [], public Applied $applied = new Applied()) {}
}
