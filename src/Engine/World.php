<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * Round-wide numbers: what every empire in the round holds together, worked out once per batch (WorldService) and
 * handed to a ruleset through TickContext::$world, ActionContext::$world and daily(). A rule that depends on the
 * whole round (oil that earns by its share of all oil planets, merchants whose profit falls as they spread) reads it.
 */
final readonly class World
{
    /**
     * @param array<string,int> $land      acres per land type, all empires together
     * @param array<string,int> $units     units per unit type
     * @param array<string,int> $workers   workers per job
     * @param array<string,int> $resources each resource held, all empires together
     * @param array<string,int> $pools     the round pools' amounts (rulesets with pools)
     * @param ?float            $sharedTaxRate the round's shared tax rate, once the daily run has set it
     */
    public function __construct(
        public int $empires = 0,
        public array $land = [],
        public array $units = [],
        public array $workers = [],
        public array $resources = [],
        public int $population = 0,
        public int $totalScore = 0,
        public int $totalNetworth = 0,
        public array $pools = [],
        public ?float $sharedTaxRate = null,
    ) {}

    public function totalLand(): int
    {
        return array_sum($this->land);
    }

    public function averageLand(): float
    {
        return $this->empires === 0 ? 0.0 : $this->totalLand() / $this->empires;
    }

    public function averageScore(): float
    {
        return $this->empires === 0 ? 0.0 : $this->totalScore / $this->empires;
    }

    public function averageNetworth(): float
    {
        return $this->empires === 0 ? 0.0 : $this->totalNetworth / $this->empires;
    }
}
