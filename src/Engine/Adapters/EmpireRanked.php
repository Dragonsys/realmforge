<?php

declare(strict_types=1);

namespace RealmForge\Engine\Adapters;

use RealmForge\Engine\EmpireState;
use RealmForge\Engine\EmpireStore;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Ranked;

/**
 * The empire family's Ranked: score, land, population, net worth and the ruleset's ranking columns, led as the
 * rankings sort them (ties to the higher score, then the older empire). Any other category reads as a ranking column
 * nobody has (0).
 */
final class EmpireRanked implements Ranked
{
    public function __construct(private EmpireStore $store, private RulesetInterface $ruleset) {}

    public function categories(): array
    {
        return ['score', 'land', 'population', 'networth', ...array_map('strval', array_keys($this->ruleset->rankingColumns(new EmpireState())))];
    }

    public function leader(int $roundId, string $category): ?array
    {
        $top = $this->store->rankings($roundId, 1, $category)[0] ?? null;
        if ($top === null) {
            return null;
        }
        $value = in_array($category, ['score', 'land', 'population', 'networth'], true) ? $top[$category] : ($top['columns'][$category] ?? 0);
        return ['owner' => new Owner(EmpirePurse::KIND, $top['empire_id'], $roundId, $top['name']), 'value' => $value];
    }

    /** The empires in play from the top of the rankings, or from the bottom (of the first thousand). */
    public function standings(int $roundId, string $category, int $count, bool $lowest = false): array
    {
        $count = max(1, $count);
        $rows = $this->store->rankings($roundId, $lowest ? 1000 : $count, $category);
        $rows = $lowest ? array_reverse(array_slice($rows, -$count)) : $rows;
        return array_map(static fn(array $r): Owner => new Owner(EmpirePurse::KIND, $r['empire_id'], $roundId, $r['name']), $rows);
    }
}
