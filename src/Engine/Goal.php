<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Rulesets\RulesetInterface;

/**
 * The goal a round is played for (docs/RULESETS.md#round-goals): a measure of an empire and a kind, `first_to` (the round
 * ends when an empire reaches the target) or `best` (the final standings are ranked by the measure). Built from the
 * round's stored choice (RoundService::goal()), so it holds for the round's length whatever the ruleset says later.
 */
final class Goal
{
    public function __construct(
        public readonly string $key,
        public readonly string $measure,
        public readonly string $kind,
        public readonly ?int $target,
    ) {}

    /** @param array{key:string, measure:string, kind:string, target:?int} $goal RoundService::goal() */
    public static function of(array $goal): self
    {
        return new self($goal['key'], $goal['measure'], $goal['kind'], $goal['target']);
    }

    public function firstTo(): bool
    {
        return $this->kind === 'first_to';
    }

    /**
     * How much the empire has of the measure, as last worked out: its score, net worth or ranking column as saved, and
     * its land, people, military, resources, units or buildings from its state.
     */
    public function value(RulesetInterface $ruleset, Empire $e): int|float
    {
        return match (true) {
            $this->measure === 'score' => $e->score,
            $this->measure === 'networth' => $e->networth,
            array_key_exists($this->measure, $e->columns) => $e->columns[$this->measure],
            default => self::ofState($ruleset, $e->state, $this->measure),
        };
    }

    /** Whether the empire has reached the target of a first-to goal. */
    public function reached(RulesetInterface $ruleset, Empire $e): bool
    {
        return $this->target !== null && $this->value($ruleset, $e) >= $this->target;
    }

    /**
     * What an empire's state holds of a measure: `land`, `population`, `military` (all military units),
     * `resource.<key>`, `unit.<key>` or `building.<key>`; 0 for any other. (The Hall of Fame's honours use it too.)
     */
    public static function ofState(RulesetInterface $ruleset, EmpireState $s, string $measure): int
    {
        [$kind, $item] = array_pad(explode('.', $measure, 2), 2, '');
        return match ($kind) {
            'land' => $s->totalLand(),
            'population' => $s->population,
            'military' => array_sum(array_filter($s->units, static fn(int $n, string $u): bool =>
                ($ruleset->units()[$u]['role'] ?? 'military') === 'military', ARRAY_FILTER_USE_BOTH)),
            'resource' => $s->resources[$item] ?? 0,
            'unit' => $s->units[$item] ?? 0,
            'building' => $s->buildings[$item] ?? 0,
            default => 0,
        };
    }
}
