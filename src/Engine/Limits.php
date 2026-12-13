<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Rulesets\RulesetInterface;

/**
 * What an empire's people and land can hold: workers never outnumber the people, and buildings with `acres` never
 * stand on more land than the empire owns. A building with `land` stands on acres of that land type; one without
 * stands on any acres. Free land is land no building uses, finished or under way.
 *
 * EmpireService runs fit() on every empire it saves, so a famine, a lost battle or a lost acre trims workers and
 * buildings at once: workers in proportion, buildings from the last one in the ruleset's list back.
 */
final class Limits
{
    /**
     * Acres under buildings: in all, and per land type for buildings that name one.
     * @return array{total:int, types:array<string,int>}
     */
    public static function used(RulesetInterface $r, EmpireState $s, bool $queued = true): array
    {
        $owned = $s->buildings;
        if ($queued) {
            foreach ($s->queued() as $k => $n) {
                $owned[$k] = ($owned[$k] ?? 0) + $n;
            }
        }
        $total = 0;
        $types = [];
        foreach ($owned as $k => $n) {
            $def = $r->buildings()[$k] ?? [];
            $acres = (int)($def['acres'] ?? 0) * $n;
            if ($acres <= 0) {
                continue;
            }
            $total += $acres;
            if (isset($def['land'])) {
                $types[(string)$def['land']] = ($types[(string)$def['land']] ?? 0) + $acres;
            }
        }
        return ['total' => $total, 'types' => $types];
    }

    /**
     * Free acres: in all, and per land type (no more than the free acres in all).
     * @return array{total:int, types:array<string,int>}
     */
    public static function free(RulesetInterface $r, EmpireState $s): array
    {
        $used = self::used($r, $s);
        $total = max(0, $s->totalLand() - $used['total']);
        $types = [];
        foreach ($s->land as $type => $acres) {
            $types[$type] = max(0, min($total, $acres - ($used['types'][$type] ?? 0)));
        }
        return ['total' => $total, 'types' => $types];
    }

    /** True when the ruleset has buildings that take acres. */
    public static function usesAcres(RulesetInterface $r): bool
    {
        foreach ($r->buildings() as $def) {
            if (($def['acres'] ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }

    /** The state with workers trimmed to the people and buildings trimmed to the land. */
    public static function fit(RulesetInterface $r, EmpireState $s): EmpireState
    {
        return self::fitBuildings($r, self::fitWorkers($r, $s));
    }

    /** Workers cut in proportion when there are more of them than people (rulesets with population only). */
    public static function fitWorkers(RulesetInterface $r, EmpireState $s): EmpireState
    {
        $total = $s->totalWorkers();
        if ($r->population() === [] || $total <= $s->population) {
            return $s;
        }
        $workers = [];
        foreach ($s->workers as $k => $n) {
            $workers[$k] = (int)floor($n * $s->population / $total);
        }
        $workers = array_filter($workers);
        return $s->with(['workers' => $workers, 'skills' => array_intersect_key($s->skills, $workers)]);
    }

    /** Finished buildings lost, last in the ruleset's list first, until they fit the land they stand on. */
    public static function fitBuildings(RulesetInterface $r, EmpireState $s): EmpireState
    {
        if (!self::usesAcres($r)) {
            return $s;
        }
        $defs = array_reverse($r->buildings(), true);
        $buildings = $s->buildings;
        $used = self::used($r, $s, false);
        foreach ($used['types'] as $type => $acres) {
            $over = $acres - ($s->land[$type] ?? 0);
            foreach ($defs as $k => $def) {
                if ($over <= 0) {
                    break;
                }
                if (($def['land'] ?? null) === $type && ($def['acres'] ?? 0) > 0 && ($buildings[$k] ?? 0) > 0) {
                    $lose = min($buildings[$k], (int)ceil($over / $def['acres']));
                    $buildings[$k] -= $lose;
                    $over -= $lose * $def['acres'];
                }
            }
        }
        $s = $s->with(['buildings' => array_filter($buildings)]);
        $over = self::used($r, $s, false)['total'] - $s->totalLand();
        // Buildings on any land go before those on a land type, which already fit their own acres.
        foreach ([false, true] as $typed) {
            foreach ($defs as $k => $def) {
                if ($over <= 0) {
                    break 2;
                }
                if (isset($def['land']) === $typed && ($def['acres'] ?? 0) > 0 && ($buildings[$k] ?? 0) > 0) {
                    $lose = min($buildings[$k], (int)ceil($over / $def['acres']));
                    $buildings[$k] -= $lose;
                    $over -= $lose * $def['acres'];
                }
            }
        }
        return $s->with(['buildings' => array_filter($buildings)]);
    }
}
