<?php

declare(strict_types=1);

namespace Realmforge\Engine;

/**
 * What one tick did: the new state, and the events to show the player. An event is a text key from the ruleset's
 * language file plus its numbers, never finished English, so each game can word it in its own voice.
 */
final class TickReport
{
    /** @var list<array{event:string,params:array<string,int|float|string>}> */
    private array $events = [];

    public function __construct(public EmpireState $state) {}

    /** @param array<string,int|float|string> $params */
    public function add(string $event, array $params = []): void
    {
        $this->events[] = ['event' => $event, 'params' => $params];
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
