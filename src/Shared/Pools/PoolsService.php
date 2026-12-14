<?php

declare(strict_types=1);

namespace RealmForge\Shared\Pools;

use RealmForge\Core\Database;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Wallet;

/**
 * The round pools of a ruleset's `pools` section (PoolsFeature), stored in round_pools. A round's pools are made
 * with their start amounts the first time they are read or changed. Paying out never takes more than a pool holds.
 *
 * Locking: a family that pays in or out while it holds an owner's lock locks the owner first and the pool after, and
 * payOut() does the same through the Purse, so two payments can't wait on each other.
 */
final class PoolsService
{
    /** @param array<string,array{resource:string, start?:int, collects?:array<string,int|float>}> $pools */
    public function __construct(private Database $db, private array $pools, private ?Purse $purse = null) {}

    /** @return array<string,array{resource:string, start?:int, collects?:array<string,int|float>}> */
    public function pools(): array
    {
        return $this->pools;
    }

    /** The resource a pool holds. */
    public function resource(string $pool): string
    {
        return $this->def($pool)['resource'];
    }

    /** The share of a family's payments of the pool's resource that goes in by itself, for a source such as `upkeep`. */
    public function collects(string $pool, string $source): float
    {
        return (float)($this->def($pool)['collects'][$source] ?? 0);
    }

    /** @return array<string,int> pool => amount, in the ruleset's order */
    public function amounts(int $roundId): array
    {
        $this->ensure($roundId);
        $have = [];
        foreach ($this->db->fetchAll('SELECT pool_key, amount FROM round_pools WHERE round_id = :r', ['r' => $roundId]) as $row) {
            $have[(string)$row['pool_key']] = (int)$row['amount'];
        }
        $out = [];
        foreach (array_keys($this->pools) as $key) {
            $out[$key] = $have[$key] ?? 0;
        }
        return $out;
    }

    public function amount(int $roundId, string $pool): int
    {
        return $this->amounts($roundId)[$pool] ?? throw new \InvalidArgumentException("No pool '$pool'");
    }

    /** Pay $n into a pool. */
    public function add(int $roundId, string $pool, int $n): void
    {
        $this->def($pool);
        if ($n < 0) {
            throw new \InvalidArgumentException('Pay a positive amount in; take() takes');
        }
        if ($n === 0) {
            return;
        }
        $this->ensure($roundId);
        $this->db->execute('UPDATE round_pools SET amount = amount + :n WHERE round_id = :r AND pool_key = :k',
            ['n' => $n, 'r' => $roundId, 'k' => $pool]);
    }

    /** Take up to $n out of a pool; returns how much it gave. */
    public function take(int $roundId, string $pool, int $n): int
    {
        $this->def($pool);
        if ($n < 0) {
            throw new \InvalidArgumentException('Take a positive amount; add() pays in');
        }
        $this->ensure($roundId);
        return $this->db->transaction(function (Database $db) use ($roundId, $pool, $n): int {
            $have = (int)$db->fetchValue('SELECT amount FROM round_pools WHERE round_id = :r AND pool_key = :k FOR UPDATE',
                ['r' => $roundId, 'k' => $pool]);
            $taken = max(0, min($n, $have));
            if ($taken > 0) {
                $db->execute('UPDATE round_pools SET amount = amount - :n WHERE round_id = :r AND pool_key = :k',
                    ['n' => $taken, 'r' => $roundId, 'k' => $pool]);
            }
            return $taken;
        });
    }

    /** Pay up to $n out of a pool to an owner, through the family's Purse; returns how much it paid. */
    public function payOut(Owner $owner, string $pool, int $n): int
    {
        $purse = $this->purse ?? throw new \LogicException('Paying out of a pool needs the family\'s Purse');
        return $purse->change($owner, function (Wallet $w) use ($owner, $pool, $n): int {
            $paid = $this->take($owner->roundId, $pool, $n);
            if ($paid > 0) {
                $w->add($this->resource($pool), $paid);
            }
            return $paid;
        });
    }

    /** Make the round's missing pools with their start amounts. */
    private function ensure(int $roundId): void
    {
        foreach ($this->pools as $key => $def) {
            $this->db->execute('INSERT IGNORE INTO round_pools (round_id, pool_key, amount) VALUES (:r, :k, :n)',
                ['r' => $roundId, 'k' => $key, 'n' => (int)($def['start'] ?? 0)]);
        }
    }

    /** @return array{resource:string, start?:int, collects?:array<string,int|float>} */
    private function def(string $pool): array
    {
        return $this->pools[$pool] ?? throw new \InvalidArgumentException("No pool '$pool'");
    }
}
