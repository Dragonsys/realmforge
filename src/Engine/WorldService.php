<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Database;
use RealmForge\Shared\Pools\PoolsService;

/**
 * Works out a round's World: a few summing queries, kept for the rest of the request (or the scheduler run), so a
 * batch of ticks or a run of actions asks the database once. Numbers that changed since are not seen until forget().
 */
final class WorldService
{
    /** @var array<int,World> round id => snapshot */
    private array $cache = [];

    /** The round pools, when the ruleset has them (set by Game). */
    public ?PoolsService $pools = null;

    public function __construct(private Database $db) {}

    public function of(int $roundId): World
    {
        return $this->cache[$roundId] ??= $this->snapshot($roundId);
    }

    public function forget(): void
    {
        $this->cache = [];
    }

    private function snapshot(int $roundId): World
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n, COALESCE(SUM(population), 0) AS people, COALESCE(SUM(score), 0) AS score,
                    COALESCE(SUM(networth), 0) AS networth
             FROM empires WHERE round_id = :r AND status = \'active\'',
            ['r' => $roundId]
        ) ?? [];
        $totals = [];
        foreach (EmpireStore::TABLES as $field => $table) {
            $totals[$field] = [];
            foreach ($this->db->fetchAll(
                "SELECT t.item_key, SUM(t.amount) AS total FROM $table t JOIN empires e ON e.empire_id = t.empire_id
                 WHERE e.round_id = :r AND e.status = 'active' GROUP BY t.item_key ORDER BY t.item_key",
                ['r' => $roundId]
            ) as $r) {
                $totals[$field][(string)$r['item_key']] = (int)$r['total'];
            }
        }
        return new World(
            empires: (int)($row['n'] ?? 0),
            land: $totals['land'],
            units: $totals['units'],
            workers: $totals['workers'],
            resources: $totals['resources'],
            population: (int)($row['people'] ?? 0),
            totalScore: (int)($row['score'] ?? 0),
            totalNetworth: (int)($row['networth'] ?? 0),
            pools: $this->pools?->amounts($roundId) ?? [],
            sharedTaxRate: ($rate = $this->db->fetchValue('SELECT rate FROM round_shared_tax WHERE round_id = :r', ['r' => $roundId])) === null
                ? null : (float)$rate,
        );
    }
}
