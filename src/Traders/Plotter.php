<?php

declare(strict_types=1);

namespace RealmForge\Traders;

/**
 * The course plotter's arithmetic (docs/TRADERS_PARITY.md row U-21) on a universe read as a plain list of who is linked to whom: the shortest
 * route between two sectors by the number of jumps, and every sector within some jumps of one. It reads and writes nothing. Each sector's
 * list of links is in order of number, and where two routes are equally short the search takes the first it meets, so a course is the same
 * every time it is plotted.
 */
final class Plotter
{
    /**
     * The shortest route from one sector to another, as the sectors to pass through, not counting the one it starts in (so a route of three
     * jumps lists three sectors, the last of them the destination). Null when there is no route of at most $maxJumps jumps.
     * @param array<int,list<int>> $near sector => the sectors it is linked to, each list in order of number
     * @return ?list<int>
     */
    public static function route(array $near, int $from, int $to, int $maxJumps): ?array
    {
        if ($from === $to) {
            return [];
        }
        $came = [$from => 0];
        $layer = [$from];
        for ($jumps = 1; $jumps <= $maxJumps && $layer !== []; $jumps++) {
            $next = [];
            foreach ($layer as $sector) {
                foreach ($near[$sector] ?? [] as $other) {
                    if (!isset($came[$other])) {
                        $came[$other] = $sector;
                        $next[] = $other;
                    }
                }
            }
            if (isset($came[$to])) {
                $route = [];
                for ($at = $to; $at !== $from; $at = $came[$at]) {
                    array_unshift($route, $at);
                }
                return $route;
            }
            $layer = $next;
        }
        return null;
    }

    /**
     * The sectors within $reach jumps of one, nearest first and by number within the same distance, not counting the sector itself, and at
     * most $limit of them.
     * @param array<int,list<int>> $near
     * @return list<array{sector:int, jumps:int}>
     */
    public static function within(array $near, int $from, int $reach, int $limit): array
    {
        $seen = [$from => true];
        $layer = [$from];
        $out = [];
        for ($jumps = 1; $jumps <= $reach && $layer !== []; $jumps++) {
            $next = [];
            foreach ($layer as $sector) {
                foreach ($near[$sector] ?? [] as $other) {
                    if (!isset($seen[$other])) {
                        $seen[$other] = true;
                        $next[] = $other;
                    }
                }
            }
            sort($next);
            foreach ($next as $sector) {
                $out[] = ['sector' => $sector, 'jumps' => $jumps];
            }
            $layer = $next;
        }
        return array_slice($out, 0, $limit);
    }
}
