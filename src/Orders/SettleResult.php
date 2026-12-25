<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What a ruleset's `settle()` hook adds to a turn: news items (language keys with parameters, never finished English) and notes
 * for each side's report, by side id.
 */
final readonly class SettleResult
{
    /**
     * @param list<array{event:string, params:array<string,mixed>, public:bool, side:?int}> $news
     * @param array<int,list<array{key:string, params:array<string,mixed>}>> $notes
     */
    public function __construct(public array $news = [], public array $notes = []) {}

    public static function none(): self
    {
        return new self();
    }
}
