<?php

declare(strict_types=1);

namespace RealmForge\Shared\Contracts;

use RealmForge\Core\GameError;

/** An owner's amounts per resource key while a Purse::change() runs. */
final class Wallet
{
    /** @param array<string,int> $amounts */
    public function __construct(private array $amounts) {}

    public function amount(string $resource): int
    {
        return $this->amounts[$resource] ?? 0;
    }

    public function add(string $resource, int $n): void
    {
        if ($n < 0) {
            throw new \InvalidArgumentException('Add a positive amount; take() takes');
        }
        $this->amounts[$resource] = $this->amount($resource) + $n;
    }

    /** @throws GameError not_enough (resource, need, have) */
    public function take(string $resource, int $n): void
    {
        if ($n < 0) {
            throw new \InvalidArgumentException('Take a positive amount; add() adds');
        }
        $have = $this->amount($resource);
        if ($have < $n) {
            throw new GameError('not_enough', ['resource' => $resource, 'need' => $n, 'have' => $have]);
        }
        $this->amounts[$resource] = $have - $n;
    }

    /** @return array<string,int> */
    public function amounts(): array
    {
        return $this->amounts;
    }
}
