<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * One empire's game state as plain numbers, with no database behind it. A ruleset's tick takes one and returns a
 * new one; the engine loads and saves it (phase 4). Every map is key => amount, keyed by the ruleset's own keys.
 */
final readonly class EmpireState
{
    /**
     * @param array<string,int>   $resources money, food and the ruleset's other stores
     * @param array<string,int>   $land      acres (or planets, regions) per land type
     * @param array<string,int>   $buildings finished buildings per building type
     * @param array<string,int>   $units     military units, agents and mages per unit type
     * @param array<string,int>   $workers   people assigned to each job (rulesets with workers)
     * @param array<string,mixed> $extra     ruleset-only state, stored as JSON
     * @param array<string,float> $effects   timed effects active now: modifier name => multiplier (all of them for one
     *                                       name multiplied together; for a `+` name, added together); loaded from
     *                                       empire_effects, never saved with the state
     * @param array<string,float> $meters    the ruleset's meters (support, morale, approval): meter key => value
     * @param list<string>        $opGroups  the op groups (spell books) the empire has learned for good
     * @param int                 $opTier    the highest op tier the empire may use (ops learned in order)
     * @param array<string,mixed> $settings  the player's empire settings (empire_settings): key => a map of shares,
     *                                       a rate, or the option chosen; a missing key is its default
     * @param int                 $unsettled acres won or bought that wait for the player to give them a land type
     * @param array<string,float> $skills    the average skill of each job's workers (jobs with `skill`)
     * @param list<array{id:int, building:string, count:int, left:float, cost:array<string,int>}> $queue buildings
     *                                       under way: what, how many, turns left, and what was paid (for a cancel)
     * @param array<string,int>   $debt      upkeep owed per resource (rulesets with `upkeep`), gaining interest daily
     * @param bool                $autoPayDebt pay debt from each tick's resources whenever it can
     */
    public function __construct(
        public array $resources = [],
        public int $population = 0,
        public array $land = [],
        public array $buildings = [],
        public array $units = [],
        public array $workers = [],
        public ?string $race = null,
        public string $unrest = '',
        public int $taxRate = 0,
        public array $extra = [],
        public array $effects = [],
        public array $meters = [],
        public array $opGroups = [],
        public int $opTier = 0,
        public array $settings = [],
        public int $unsettled = 0,
        public array $skills = [],
        public array $queue = [],
        public array $debt = [],
        public bool $autoPayDebt = false,
    ) {}

    /** A copy with some fields replaced: $state->with(['population' => 120]). */
    public function with(array $changes): self
    {
        $fields = get_object_vars($this);
        foreach ($changes as $name => $value) {
            if (!array_key_exists($name, $fields)) {
                throw new \InvalidArgumentException("EmpireState has no field '$name'");
            }
            $fields[$name] = $value;
        }
        return new self(...$fields);
    }

    public function totalLand(): int
    {
        return array_sum($this->land);
    }

    public function resource(string $key): int
    {
        return $this->resources[$key] ?? 0;
    }

    public function totalWorkers(): int
    {
        return array_sum($this->workers);
    }

    /** @return array<string,int> buildings under way: building => count */
    public function queued(): array
    {
        $out = [];
        foreach ($this->queue as $q) {
            $out[$q['building']] = ($out[$q['building']] ?? 0) + $q['count'];
        }
        return $out;
    }

    public function meter(string $key): float
    {
        return $this->meters[$key] ?? 0.0;
    }
}
