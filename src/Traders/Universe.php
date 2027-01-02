<?php

declare(strict_types=1);

namespace RealmForge\Traders;

/**
 * A round's universe as plain data, before it is stored: the numbered sectors with their place in the disc and their zone, and the
 * two-way warp links between them. The ruleset's makeUniverse() returns one, and UniverseService puts it on the core's map and into
 * the family's own sector table.
 *
 * Sectors are numbered 1 to N without gaps, sector 1 stands at the centre, and every link joins two different sectors once, as
 * [a, b] with a below b.
 */
final readonly class Universe
{
    /**
     * @param list<array{no:int, x:int, y:int, zone:string}> $sectors in order of number
     * @param list<array{0:int, 1:int}> $links each pair once, the lower number first, in order
     */
    public function __construct(public array $sectors, public array $links) {}

    public function count(): int
    {
        return count($this->sectors);
    }

    /**
     * How many sectors each zone has.
     * @return array<string,int> zone key => sectors, every zone listed
     */
    public function zoneCounts(): array
    {
        $out = array_fill_keys(Zone::keys(), 0);
        foreach ($this->sectors as $s) {
            $out[$s['zone']] = ($out[$s['zone']] ?? 0) + 1;
        }
        return $out;
    }

    /**
     * What is wrong with the universe, for a ruleset class that makes its own: numbers that are not 1 to N, a zone that does not
     * exist, a link that is not a pair of two sectors, and a sector that cannot be reached from sector 1. Empty when it is good.
     * @return list<string>
     */
    public function problems(): array
    {
        $n = count($this->sectors);
        $out = [];
        $zones = Zone::keys();
        foreach ($this->sectors as $i => $s) {
            if ($s['no'] !== $i + 1) {
                $out[] = 'sectors must be numbered 1 to N in order';
                break;
            }
            if (!in_array($s['zone'], $zones, true)) {
                $out[] = "sector {$s['no']} is in a zone that does not exist ({$s['zone']})";
                break;
            }
        }
        $near = array_fill(1, max(0, $n), []);
        $seen = [];
        foreach ($this->links as $l) {
            [$a, $b] = $l;
            if ($a < 1 || $b > $n || $a >= $b) {
                $out[] = 'a link must join two different sectors, the lower number first';
                break;
            }
            if (isset($seen[$a . '-' . $b])) {
                $out[] = "sectors $a and $b are linked twice";
                break;
            }
            $seen[$a . '-' . $b] = true;
            $near[$a][] = $b;
            $near[$b][] = $a;
        }
        if ($out === [] && $n > 0 && count($this->reachable($near)) !== $n) {
            $out[] = 'every sector must be reachable from sector 1';
        }
        return $out;
    }

    /**
     * The sectors that can be reached from sector 1, by the links.
     * @param array<int,list<int>> $near
     * @return array<int,true>
     */
    private function reachable(array $near): array
    {
        $seen = [1 => true];
        $queue = [1];
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($near[$queue[$i]] as $next) {
                if (!isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = $next;
                }
            }
        }
        return $seen;
    }
}
