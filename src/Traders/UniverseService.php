<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\Lang;
use RealmForge\Core\MapHooks;
use RealmForge\Core\MapStore;
use RealmForge\Core\Random;
use RealmForge\Traders\Rulesets\TradersRulesetInterface;

/**
 * A round's universe: makes it, makes it again, and reports on it (docs/TRADERS_PLAN.md, build phase 2). The sectors are the places of the
 * core's graph map, so the family builds no second map store: this service owns the round's GameMap and hands it two hooks. The one
 * that generates asks the ruleset for the universe (TradersRulesetInterface::makeUniverse(), on the game's dice, so a test that seeds
 * the dice gets the same universe every time) and gives the core the places and links of it; the one that populates runs right after the
 * core has stored them and writes the family's own rows (the zone of each sector). Both run inside one transaction, so a universe is
 * made whole or not at all, whether it is made as a round starts, lazily for a round that has none, or by the admin.
 *
 * A universe can be made again only while no ship stands in it (GameMap::locked()): the ships that join a round stand somewhere. The core
 * map knows only the ships it has been told stand on it (a galaxy map with a fog), so the game hands it two more hooks: $locked, whether the
 * round has a ship at all, and $describe, the names of the ships the map shows.
 */
final class UniverseService
{
    /** The core's map of the round: the pages, the API and the admin's map page read the universe through it. */
    public readonly GameMap $map;
    private ?Universe $made = null;

    public function __construct(
        private Database $db,
        Clock $clock,
        Random $random,
        private TradersRulesetInterface $ruleset,
        Lang $lang,
        private UniverseStore $store,
        ?\Closure $locked = null,
        ?\Closure $describe = null,
    ) {
        $this->map = new GameMap($db, $clock, $random, $ruleset->map(), $lang,
            new MapHooks(generate: $this->generate(...), populate: $this->populate(...), describe: $describe, locked: $locked));
    }

    /** The round has a universe. */
    public function exists(int $roundId): bool
    {
        return $this->map->exists($roundId);
    }

    /** Whether the universe can no longer be made again, because a ship stands in it. */
    public function locked(int $roundId): bool
    {
        return $this->map->locked($roundId);
    }

    /**
     * Make the universe of a round that has none, in one transaction. $inTransaction runs in the same transaction once it is made, with
     * the summary, so what must be recorded with it (the admin log) stands or falls with it.
     * @param ?callable(array<string,mixed>):mixed $inTransaction
     * @return array{sectors:int, links:int, zones:array<string,int>, radius:int}
     * @throws GameError no_such_round, universe_exists
     */
    public function create(int $roundId, ?callable $inTransaction = null): array
    {
        return $this->db->transaction(function () use ($roundId, $inTransaction): array {
            $this->requireRound($roundId);
            if ($this->exists($roundId)) {
                throw new GameError('universe_exists');
            }
            $this->map->ensure($roundId);
            $after = $this->made($roundId);
            if ($inTransaction !== null) {
                $inTransaction($after);
            }
            return $after;
        });
    }

    /**
     * Make the universe of a round again, in one transaction, before any ship stands in it. $inTransaction runs in the same transaction
     * with what it was and what it is now.
     * @param ?callable(array<string,mixed>, array<string,mixed>):mixed $inTransaction
     * @return array{sectors:int, links:int, zones:array<string,int>, radius:int} the new universe
     * @throws GameError no_such_round, no_universe, map_locked
     */
    public function regenerate(int $roundId, ?callable $inTransaction = null): array
    {
        return $this->db->transaction(function () use ($roundId, $inTransaction): array {
            $this->requireRound($roundId);
            $before = $this->summary($roundId) ?? throw new GameError('no_universe');
            $this->map->regenerate($roundId);
            $after = $this->made($roundId);
            if ($inTransaction !== null) {
                $inTransaction($before, $after);
            }
            return $after;
        });
    }

    /**
     * What the round's universe is: how many sectors and links it has, and how many sectors each zone has. Null when the round has none.
     * @return ?array{sectors:int, links:int, zones:array<string,int>, radius:int}
     */
    public function summary(int $roundId): ?array
    {
        if (!$this->exists($roundId)) {
            return null;
        }
        // every link is stored both ways, so one way is each link once
        $links = (int)$this->db->fetchValue('SELECT COUNT(*) FROM map_links WHERE round_id = :r AND place_a < place_b', ['r' => $roundId]);
        return ['sectors' => $this->store->count($roundId), 'links' => $links, 'zones' => $this->store->zoneCounts($roundId),
            'radius' => $this->ruleset->universe()['radius']];
    }

    /**
     * The universe a round has just been given.
     * @return array{sectors:int, links:int, zones:array<string,int>, radius:int}
     */
    private function made(int $roundId): array
    {
        $summary = $this->summary($roundId);
        if ($summary === null) {
            throw new \LogicException('The universe was just made');
        }
        return $summary;
    }

    /** The round's universe goes with the round's play data. */
    public function purge(int $roundId): void
    {
        $this->store->purge($roundId);
        MapStore::purgeRound($this->db, $roundId);
    }

    /** @throws GameError no_such_round */
    private function requireRound(int $roundId): void
    {
        if ($this->db->fetchValue('SELECT 1 FROM rounds WHERE round_id = :r', ['r' => $roundId]) === null) {
            throw new GameError('no_such_round');
        }
    }

    // ------------------------------------------------------------------ the map's hooks

    /**
     * The map's generate hook: the ruleset's universe as the core's layout (places keyed by sector number, one terrain to each zone,
     * every link one jump). It is kept for the populate hook, which runs in the same call of GameMap.
     * @param array<string,mixed> $spec the normalized map section
     * @return array{places:list<array{key:string, x:int, y:int, terrain:string}>, links:list<array{0:string,1:string,2:int}>}
     */
    private function generate(array $spec, Random $random): array
    {
        $universe = $this->ruleset->makeUniverse($random);
        $problems = $universe->problems();
        if ($universe->count() !== $spec['count']) {
            $problems[] = "it has {$universe->count()} sectors, and the ruleset's universe section says {$spec['count']}";
        }
        if ($problems !== []) {
            throw new \LogicException("The ruleset's own universe is not one this game can hold: " . implode('; ', $problems));
        }
        $this->made = $universe;
        return [
            'places' => array_map(static fn(array $s): array => ['key' => (string)$s['no'], 'x' => $s['x'], 'y' => $s['y'], 'terrain' => $s['zone']],
                $universe->sectors),
            'links' => array_map(static fn(array $l): array => [(string)$l[0], (string)$l[1], 1], $universe->links),
        ];
    }

    /** The map's populate hook: the family's rows of the universe that was just generated, for the round the map was made for. */
    private function populate(int $roundId): void
    {
        $this->store->replace($roundId, $this->made ?? throw new \LogicException('The map was made without the universe'));
        $this->made = null;
    }
}
