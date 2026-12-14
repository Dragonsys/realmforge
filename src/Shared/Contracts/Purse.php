<?php

declare(strict_types=1);

namespace RealmForge\Shared\Contracts;

/**
 * An owner's amounts per resource key, as its family stores them. A shared feature changes them only through
 * change(), which the family runs in one transaction with the owner's row locked, so an action stays one transaction.
 * Inside it, a feature may lock its own rows too: always the owner first, then the feature's rows.
 */
interface Purse
{
    /**
     * Run $change on the owner's wallet and save what it leaves; returns what $change returns. A GameError thrown
     * inside keeps nothing.
     * @template T
     * @param callable(Wallet): T $change
     * @return T
     */
    public function change(Owner $owner, callable $change): mixed;

    /** @return list<Owner> the round's owners holding more than none of a resource (for timed tasks such as interest) */
    public function owners(int $roundId, string $resource): array;

    /** @return list<string> the resource keys this family's owners hold */
    public function resources(): array;
}
