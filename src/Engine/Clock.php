<?php

declare(strict_types=1);

namespace Realmforge\Engine;

/** The time the engine works with: the real time, or a fixed one that tests set and move. */
final class Clock
{
    public function __construct(private ?int $fixed = null) {}

    public function now(): int
    {
        return $this->fixed ?? time();
    }

    /** Fix the time (tests). */
    public function set(int $time): void
    {
        $this->fixed = $time;
    }

    /** Move a fixed time on by some seconds (tests). */
    public function advance(int $seconds): void
    {
        $this->fixed = $this->now() + $seconds;
    }
}
