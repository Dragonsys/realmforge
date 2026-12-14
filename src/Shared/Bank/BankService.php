<?php

declare(strict_types=1);

namespace RealmForge\Shared\Bank;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Wallet;
use RealmForge\Shared\Pools\PoolsService;

/**
 * The bank of a ruleset's `bank` section (BankFeature), for any family through its Purse. Every change to an owner's
 * resources runs inside Purse::change(), so it is one transaction with the owner locked; holdings are locked after.
 */
final class BankService
{
    public const MAX_AMOUNT = 1_000_000_000;
    private const DAY = 86400;
    private const HOUR = 3600;

    /** @param array<string,mixed> $bank the ruleset's `bank` section */
    public function __construct(
        private Database $db,
        private array $bank,
        private Purse $purse,
        private Clock $clock,
        private ?PoolsService $pools = null,
    ) {}

    /** @return array<string,array{from:string, to:string, rate?:int|float, fee?:int|float}> */
    public function accounts(): array
    {
        return $this->bank['accounts'] ?? [];
    }

    /** @return array<string,array{rate:int|float, every:int, cap?:int}> resource => its interest */
    public function interest(): array
    {
        return $this->bank['interest'] ?? [];
    }

    /** @return array<string,array{resource:string, term:int, rate:int|float, floats?:array<string,mixed>}> */
    public function holdingTypes(): array
    {
        return $this->bank['holdings'] ?? [];
    }

    /**
     * Move $amount of an account's `from` resource into its `to` resource, at its rate, less its fee.
     * @return int how much arrived
     * @throws GameError unknown, bad_count, not_enough
     */
    public function deposit(Owner $owner, string $account, int $amount): int
    {
        $a = $this->accounts()[$account] ?? throw new GameError('unknown', ['item' => $account]);
        return $this->move($owner, $a['from'], $a['to'], $amount, (float)($a['rate'] ?? 1), (float)($a['fee'] ?? 0));
    }

    /**
     * Move $amount of an account's `to` resource back into its `from` resource.
     * @return int how much arrived
     * @throws GameError unknown, bad_count, not_enough
     */
    public function withdraw(Owner $owner, string $account, int $amount): int
    {
        $a = $this->accounts()[$account] ?? throw new GameError('unknown', ['item' => $account]);
        return $this->move($owner, $a['to'], $a['from'], $amount, 1 / (float)($a['rate'] ?? 1), (float)($a['fee'] ?? 0));
    }

    /** What a holding pays now, moved by its pool when it `floats`: rate + step for each `per` in the pool. */
    public function holdingRate(int $roundId, string $holding): float
    {
        $h = $this->holdingTypes()[$holding] ?? throw new GameError('unknown', ['item' => $holding]);
        $rate = (float)$h['rate'];
        $f = $h['floats'] ?? null;
        if (is_array($f) && $this->pools !== null) {
            $rate += (float)$f['step'] * intdiv($this->pools->amount($roundId, (string)$f['pool']), (int)$f['per']);
            $rate = min((float)($f['max'] ?? 10), max((float)($f['min'] ?? 0), $rate));
        }
        return round($rate, 6);
    }

    /**
     * Put $amount of a holding's resource in for its term at today's rate.
     * @return int the holding's id
     * @throws GameError unknown, bad_count, not_enough
     */
    public function invest(Owner $owner, string $holding, int $amount): int
    {
        $h = $this->holdingTypes()[$holding] ?? throw new GameError('unknown', ['item' => $holding]);
        self::checkAmount($amount);
        return $this->purse->change($owner, function (Wallet $w) use ($owner, $holding, $h, $amount): int {
            $w->take((string)$h['resource'], $amount);
            $now = $this->clock->now();
            $this->db->execute(
                'INSERT INTO bank_holdings (round_id, owner_key, holding_key, amount, rate, started_at, due_at)
                 VALUES (:r, :o, :k, :n, :rate, :now, :due)',
                ['r' => $owner->roundId, 'o' => $owner->key(), 'k' => $holding, 'n' => $amount,
                    'rate' => $this->holdingRate($owner->roundId, $holding), 'now' => $now, 'due' => $now + (int)$h['term'] * self::DAY]
            );
            return $this->db->lastInsertId();
        });
    }

    /**
     * Cash a holding in: its amount back, with its interest once its term is over (none before).
     * @return array{paid:int, interest:int, resource:string, early:bool}
     * @throws GameError not_held
     */
    public function cashIn(Owner $owner, int $holdingId): array
    {
        return $this->purse->change($owner, function (Wallet $w) use ($owner, $holdingId): array {
            $row = $this->db->fetchOne(
                'SELECT holding_key, amount, rate, due_at FROM bank_holdings
                 WHERE holding_id = :id AND round_id = :r AND owner_key = :o FOR UPDATE',
                ['id' => $holdingId, 'r' => $owner->roundId, 'o' => $owner->key()]
            ) ?? throw new GameError('not_held');
            $resource = (string)($this->holdingTypes()[(string)$row['holding_key']]['resource']
                ?? throw new GameError('unknown', ['item' => (string)$row['holding_key']]));
            $early = $this->clock->now() < (int)$row['due_at'];
            $interest = $early ? 0 : (int)floor((int)$row['amount'] * (float)$row['rate'] + 1e-9);
            $this->db->execute('DELETE FROM bank_holdings WHERE holding_id = :id', ['id' => $holdingId]);
            $w->add($resource, (int)$row['amount'] + $interest);
            return ['paid' => (int)$row['amount'] + $interest, 'interest' => $interest, 'resource' => $resource, 'early' => $early];
        });
    }

    /** @return list<array{id:int, holding:string, resource:string, amount:int, rate:float, started_at:int, due_at:int}> */
    public function holdings(Owner $owner): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT holding_id, holding_key, amount, rate, started_at, due_at FROM bank_holdings
             WHERE round_id = :r AND owner_key = :o ORDER BY due_at, holding_id',
            ['r' => $owner->roundId, 'o' => $owner->key()]
        ) as $row) {
            $key = (string)$row['holding_key'];
            $out[] = ['id' => (int)$row['holding_id'], 'holding' => $key,
                'resource' => (string)($this->holdingTypes()[$key]['resource'] ?? ''), 'amount' => (int)$row['amount'],
                'rate' => (float)$row['rate'], 'started_at' => (int)$row['started_at'], 'due_at' => (int)$row['due_at']];
        }
        return $out;
    }

    /**
     * The bank's timed task: for each resource with interest whose `every` hours have passed in the round, pay each
     * owner holding it its rate of what it holds (at most `cap`). The first run in a round only starts the clock.
     * @return int payments made
     */
    public function payInterest(int $roundId): int
    {
        $paid = 0;
        $now = $this->clock->now();
        foreach ($this->interest() as $resource => $i) {
            $due = $this->db->transaction(function (Database $db) use ($roundId, $resource, $i, $now): bool {
                $last = $db->fetchValue('SELECT paid_at FROM bank_interest_runs WHERE round_id = :r AND resource_key = :k FOR UPDATE',
                    ['r' => $roundId, 'k' => $resource]);
                if ($last !== null && $now - (int)$last < (int)$i['every'] * self::HOUR) {
                    return false;
                }
                $db->execute('INSERT INTO bank_interest_runs (round_id, resource_key, paid_at) VALUES (:r, :k, :now)
                    ON DUPLICATE KEY UPDATE paid_at = :now2', ['r' => $roundId, 'k' => $resource, 'now' => $now, 'now2' => $now]);
                return $last !== null;
            });
            if (!$due) {
                continue;
            }
            foreach ($this->purse->owners($roundId, (string)$resource) as $owner) {
                $this->purse->change($owner, function (Wallet $w) use ($resource, $i, &$paid): void {
                    $n = (int)floor($w->amount((string)$resource) * (float)$i['rate'] + 1e-9);
                    $n = isset($i['cap']) ? min($n, (int)$i['cap']) : $n;
                    if ($n > 0) {
                        $w->add((string)$resource, $n);
                        $paid++;
                    }
                });
            }
        }
        return $paid;
    }

    /** @throws GameError bad_count, not_enough */
    private function move(Owner $owner, string $from, string $to, int $amount, float $rate, float $fee): int
    {
        self::checkAmount($amount);
        return $this->purse->change($owner, function (Wallet $w) use ($from, $to, $amount, $rate, $fee): int {
            $w->take($from, $amount);
            $got = (int)floor($amount * $rate * (1 - $fee) + 1e-9);
            if ($got > 0) {
                $w->add($to, $got);
            }
            return $got;
        });
    }

    /** @throws GameError bad_count */
    private static function checkAmount(int $amount): void
    {
        if ($amount < 1 || $amount > self::MAX_AMOUNT) {
            throw new GameError('bad_count');
        }
    }
}
