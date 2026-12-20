<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\Lang;
use RealmForge\Core\MapHooks;
use RealmForge\Core\Random;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetInterface;

/**
 * The empire family's side of the map (docs/CORE_SPEC.md#the-map): it builds the core's GameMap for the ruleset's `map`
 * section and tells it what the family keeps. The map stores places and occupants and never an empire; here an empire is an
 * occupant of kind `empire` with its id, and a raider camp one of kind `camp`.
 *
 * - **Placed:** an empire when it is founded, starts again or is brought back (EmpireService, Defeat), and each raider camp when
 *   the map is made. An empire that falls leaves the map, so its place is free for a newcomer.
 * - **Named:** an empire by its name, a camp by the ruleset's wording for it.
 * - **Made late:** a running round that has no map yet (a ruleset that gained one, or an update) gets it the first time anything
 *   needs it, with the empires already playing placed on it.
 */
final class EmpireMap
{
    public function __construct(private Database $db, private RulesetInterface $ruleset, private Lang $lang, private RaiderService $raiders) {}

    /** The ruleset's map, or null when it has none. */
    public function build(Clock $clock, Random $random): ?GameMap
    {
        $spec = $this->ruleset->map();
        if ($spec === null) {
            return null;
        }
        $map = null;
        $map = new GameMap($this->db, $clock, $random, $spec, $this->lang, new MapHooks(
            $this->ruleset->mapLayout(...),
            $this->ruleset->mapPlace(...),
            function (int $roundId) use (&$map): void {
                $this->populate($map, $roundId);
            },
            $this->labels(...),
            fn(int $roundId): bool => $this->db->fetchValue('SELECT 1 FROM empires WHERE round_id = :r LIMIT 1', ['r' => $roundId]) !== null,
            $this->own('mayReach'),
            $this->own('travelMinutes'),
            $this->own('sight'),
        ));
        return $map;
    }

    /**
     * A hook of the ruleset's class as a closure, or null when the class leaves it as ConfigRuleset has it (it always answers
     * null): the map then skips the question, and a game with no class pays nothing for it.
     */
    private function own(string $method): ?\Closure
    {
        return (new \ReflectionMethod($this->ruleset, $method))->getDeclaringClass()->getName() === ConfigRuleset::class
            ? null : $this->ruleset->$method(...);
    }

    /**
     * A new map gets the round's camps and the empires already playing (none at a round's start). A camp or an empire with no
     * place left to take stays off the map: it plays on, and the map shows who is on it.
     */
    private function populate(GameMap $map, int $roundId): void
    {
        $things = $this->raiders->enabled() ? array_map(static fn(array $c): array => ['camp', $c['camp_id']], $this->raiders->camps($roundId)) : [];
        foreach ($this->db->fetchAll("SELECT empire_id FROM empires WHERE round_id = :r AND status = 'active' ORDER BY empire_id", ['r' => $roundId]) as $e) {
            $things[] = ['empire', (int)$e['empire_id']];
        }
        foreach ($things as [$kind, $ref]) {
            try {
                $map->place($roundId, $kind, $ref);
            } catch (GameError) {
                // map_full: nothing more fits
            }
        }
    }

    /**
     * What stands on the map, by name.
     * @param list<array{kind:string, ref:int}> $things
     * @return array<string,string> "kind:ref" => name
     */
    private function labels(int $roundId, array $things): array
    {
        $out = [];
        foreach ([['empire', 'empires', 'empire_id', 'name'], ['camp', 'raider_camps', 'camp_id', 'camp_key']] as [$kind, $table, $id, $column]) {
            $ids = array_values(array_unique(array_map(static fn(array $t): int => $t['ref'],
                array_filter($things, static fn(array $t): bool => $t['kind'] === $kind))));
            if ($ids === []) {
                continue;
            }
            foreach ($this->db->fetchAll("SELECT $id AS id, $column AS label FROM $table WHERE round_id = ? AND $id IN ("
                . implode(', ', array_fill(0, count($ids), '?')) . ')', [$roundId, ...$ids]) as $row) {
                $out["$kind:{$row['id']}"] = $kind === 'camp' ? $this->lang->name((string)$row['label'], 'camp') : (string)$row['label'];
            }
        }
        return $out;
    }
}
