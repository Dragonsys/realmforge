<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * What is boosting or hurting an empire now: the total of each modifier and bonus in force (as the engine applies
 * them outside a turn's action), and where each part comes from: its race, buildings, chosen settings
 * and the round's modifiers (RulesetInterface::modifierSources()), treaties and timed effects
 * (EmpireStore::effectSources()). Timed effects another empire put on it are marked hostile.
 */
final class Bonuses
{
    public function __construct(private Game $game) {}

    /**
     * A round modifier's part has the kind `round` and the key `round:<key>`, and its `name` when the ruleset words it.
     * @return array{totals:array<string,float>, sources:list<array{kind:string, key:string, count:int, modifier:string,
     *     value:float, hostile:bool, expires_at:?int, partner:?int, partner_name:?string, name?:?string}>}
     */
    public function of(Empire $e): array
    {
        $r = $this->game->ruleset;
        $sources = [];
        foreach ($r->modifierSources($e->state) as $src) {
            foreach ($src['modifiers'] as $name => $value) {
                $sources[] = ['kind' => $src['kind'], 'key' => $src['key'], 'count' => $src['count'], 'modifier' => (string)$name,
                    'value' => $value, 'hostile' => false, 'expires_at' => null, 'partner' => null, 'partner_name' => null]
                    + (array_key_exists('name', $src) ? ['name' => $src['name']] : []);
            }
        }
        foreach ($this->game->store->effectSources($e->id) as $fx) {
            $sources[] = ['count' => 1] + $fx;
        }
        $totals = [];
        foreach (array_unique(array_column($sources, 'modifier')) as $name) {
            $bonus = str_starts_with($name, '+');
            $total = $bonus ? $r->bonus($e->state, $name) : $r->modifier($e->state, $name);
            if (abs($total - ($bonus ? 0.0 : 1.0)) > 1e-9) {
                $totals[$name] = $total;
            }
        }
        ksort($totals);
        return ['totals' => $totals, 'sources' => $sources];
    }
}
