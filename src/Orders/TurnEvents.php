<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * Cuts the events of a turn from what the resolver decided (docs/ORDERS_PLAN.md#the-turn-report). It is pure: the Outcome goes in, a
 * list of Event comes out, always in the same order (by kind, then by unit or place), so the same turn always gives the same record.
 *
 * Every unit that moved gives a `move`; every move that was stopped gives a `bounce` against the unit that ended on the place it
 * aimed at, or joins the `standoff` of that place when it ended empty after a tie; a support that was cut gives a `cut` and one that
 * backed nothing a `void`; a unit that was pushed out gives a `dislodge`, followed by a `retreat` or, when it had nowhere to go,
 * a `destroy`.
 */
final class TurnEvents
{
    /** @return list<Event> */
    public static function cut(Outcome $outcome): array
    {
        $units = $outcome->units;
        $endsAt = [];
        foreach ($units as $id => $r) {
            if ($r->end !== null) {
                $endsAt[$r->end] = $id;
            }
        }
        $by = array_fill_keys(Event::KINDS, []);
        $standoffs = [];
        foreach ($units as $id => $r) {
            $came = $r->dislodged() ? (string)($r->detail['before'] ?? '') : $r->outcome;
            $support = $r->detail['support'] ?? null;
            $cutter = $r->detail['cut_by'] ?? null;
            $attacker = $r->detail['dislodged_by'] ?? null;
            if ($r->applied['type'] === 'move') {
                if ($came === UnitResult::MOVED) {
                    $by[Event::MOVE][] = self::event($units, Event::MOVE, $r->start, $r->end, [$id]);
                } elseif ($came === UnitResult::BOUNCED) {
                    $target = $r->applied['to'] ?? '';
                    if (($r->detail['standoff'] ?? false) === true) {
                        $standoffs[$target][] = $id;
                    } else {
                        $blocker = $endsAt[$target] ?? null;
                        $by[Event::BOUNCE][] = self::event($units, Event::BOUNCE, $r->start, $target,
                            $blocker === null || $blocker === $id ? [$id] : [$id, $blocker]);
                    }
                }
            } elseif ($support === 'cut' && is_int($cutter) && isset($units[$cutter])) {
                $by[Event::CUT][] = self::event($units, Event::CUT, $r->start, $units[$cutter]->start, [$id, $cutter]);
            } elseif ($support === 'void') {
                $by[Event::VOID][] = self::event($units, Event::VOID, $r->start, null, [$id]);
            }
            if (is_int($attacker) && isset($units[$attacker])) {
                $by[Event::DISLODGE][] = self::event($units, Event::DISLODGE, $r->start, $units[$attacker]->start, [$id, $attacker]);
                if ($r->end === null) {
                    $by[Event::DESTROY][] = self::event($units, Event::DESTROY, $r->start, null, [$id, $attacker]);
                } else {
                    $by[Event::RETREAT][] = self::event($units, Event::RETREAT, $r->start, $r->end, [$id]);
                }
            }
        }
        ksort($standoffs, SORT_STRING);
        foreach ($standoffs as $place => $movers) {
            sort($movers);
            $by[Event::STANDOFF][] = self::event($units, Event::STANDOFF, (string)$place, null, $movers);
        }
        return array_merge(...array_values($by));
    }

    /**
     * @param array<int,UnitResult> $results
     * @param list<int> $units
     */
    private static function event(array $results, string $kind, ?string $a, ?string $b, array $units): Event
    {
        $sides = array_values(array_unique(array_map(static fn(int $u): int => $results[$u]->side, $units)));
        sort($sides);
        return new Event($kind, $a, $b, $units, $sides);
    }
}
