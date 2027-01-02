<?php

declare(strict_types=1);

namespace RealmForge\Traders;

/**
 * Why the autopilot stops before a jump (docs/TRADERS_PARITY.md row U-22): a list of checks, each given the ship, the sector it is about to
 * enter and the whole turns that jump costs, and answering a reason (a key the game words as `traders.stop.<reason>`) or null to go on.
 * The first reason wins. The standard list has one check, running out of turns; the phases that add mines, sector fighters, threatening
 * ships and customs stops add theirs with with(), and nothing else has to change.
 */
final readonly class AutopilotStops
{
    /** @param list<callable(Ship,int,int):?string> $checks */
    public function __construct(private array $checks = []) {}

    /** The checks every game has: the ship stops when it cannot pay for the next jump. */
    public static function standard(): self
    {
        return new self([static fn(Ship $ship, int $next, int $whole): ?string => $whole > $ship->turns ? 'turns' : null]);
    }

    /** The same checks with one more, run after those already there. @param callable(Ship,int,int):?string $check */
    public function with(callable $check): self
    {
        return new self([...$this->checks, $check]);
    }

    /** The reason the ship stops before entering $next, or null when it may go on. */
    public function reason(Ship $ship, int $next, int $whole): ?string
    {
        foreach ($this->checks as $check) {
            $reason = $check($ship, $next, $whole);
            if ($reason !== null) {
                return $reason;
            }
        }
        return null;
    }
}
