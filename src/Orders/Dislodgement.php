<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * The last step of the resolver (docs/ORDERS_PLAN.md#dislodged-units): what becomes of the units that were pushed out. With
 * `destroy` every one of them is destroyed. With `retreat`, each tries the places it listed, in order, and a place is usable when
 * it is next to the unit, its type may enter it, it is empty once the moves are made, it is not where the unit that pushed it out
 * came from, and it is not a standoff. When two or more units pick the same place, none of them takes it and each moves on to its next
 * choice; this repeats until no choice clashes. A unit with no choice left is destroyed.
 *
 * @internal part of Resolver
 */
final class Dislodgement
{
    /** @param array<int,Order> $orders every unit's normalised order */
    public function __construct(private readonly Board $board, private readonly array $orders, private readonly ResolveRules $rules) {}

    /**
     * @param array<int,int> $dislodgedBy unit that was pushed out => the unit whose move took its place
     * @param array<string,true> $occupied the places a unit that was not pushed out ends on
     * @param list<string> $standoffs
     * @return array<int,?string> unit that was pushed out => the place it falls back to, or null when it is destroyed
     */
    public function resolve(array $dislodgedBy, array $occupied, array $standoffs): array
    {
        ksort($dislodgedBy);
        $options = [];
        foreach ($dislodgedBy as $unit => $attacker) {
            $options[$unit] = $this->usable($unit, $this->board->units[$attacker]['place'], $occupied, $standoffs);
        }
        $next = array_fill_keys(array_keys($options), 0);
        while (($clashing = $this->clashing($options, $next)) !== []) {
            foreach ($clashing as $unit) {
                $next[$unit]++;
            }
        }
        $out = [];
        foreach ($options as $unit => $places) {
            $out[$unit] = $places[$next[$unit]] ?? null;
        }
        return $out;
    }

    /**
     * The places a pushed-out unit may fall back to, from the ones it listed.
     * @param array<string,true> $occupied
     * @param list<string> $standoffs
     * @return list<string>
     */
    private function usable(int $unit, string $origin, array $occupied, array $standoffs): array
    {
        if ($this->rules->dislodged !== 'retreat') {
            return [];
        }
        $here = $this->board->units[$unit];
        $next = $this->board->adjacent[$here['place']] ?? [];
        $listed = array_slice($this->orders[$unit]->retreat, 0, $this->rules->retreatChoices);
        return array_values(array_filter($listed, fn(string $place): bool => in_array($place, $next, true)
            && $this->board->enters($here['type'], $place) && !isset($occupied[$place]) && $place !== $origin
            && !in_array($place, $standoffs, true)));
    }

    /**
     * The units whose current choice is also the current choice of another.
     * @param array<int,list<string>> $options
     * @param array<int,int> $next unit => the index of the choice it is on
     * @return list<int>
     */
    private function clashing(array $options, array $next): array
    {
        $by = [];
        foreach ($options as $unit => $places) {
            if (isset($places[$next[$unit]])) {
                $by[$places[$next[$unit]]][] = $unit;
            }
        }
        $out = [];
        foreach ($by as $units) {
            if (count($units) > 1) {
                $out = [...$out, ...$units];
            }
        }
        return $out;
    }
}
