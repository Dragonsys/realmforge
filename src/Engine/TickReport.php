<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * What one tick did: the new state, and the events to show the player. An event is a text key from the ruleset's
 * language file plus its numbers, never finished English, so each game can word it in its own voice.
 */
final class TickReport
{
    /** @var list<array{event:string,params:array<string,int|float|string>}> */
    private array $events = [];

    /** @var array<string,int> round pool => amount paid in (above 0) or asked out (below 0) */
    private array $pools = [];

    public function __construct(public EmpireState $state) {}

    /** @param array<string,int|float|string> $params */
    public function add(string $event, array $params = []): void
    {
        $this->events[] = ['event' => $event, 'params' => $params];
    }

    /**
     * Pay into a round pool ($amount above 0: the state has already given it up) or ask for a payout (below 0: the
     * engine takes up to that much from the pool and adds it to the state's resource of the pool's kind).
     */
    public function pool(string $pool, int $amount): void
    {
        $this->pools[$pool] = ($this->pools[$pool] ?? 0) + $amount;
    }

    /** @return array<string,int> */
    public function pools(): array
    {
        return $this->pools;
    }

    /** @return list<array{event:string,params:array<string,int|float|string>}> */
    public function events(): array
    {
        return $this->events;
    }

    public function has(string $event): bool
    {
        foreach ($this->events as $e) {
            if ($e['event'] === $event) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,int|float|string> the parameters of the first event with this key */
    public function params(string $event): array
    {
        foreach ($this->events as $e) {
            if ($e['event'] === $event) {
                return $e['params'];
            }
        }
        throw new \OutOfBoundsException("No '$event' event in this report");
    }
}
