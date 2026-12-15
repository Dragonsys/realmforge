<?php

declare(strict_types=1);

namespace RealmForge\Shared\Contracts;

/**
 * An owner's numbers by category, as its family ranks them (score, land, net worth, a ranking column...), for
 * features such as daily titles.
 */
interface Ranked
{
    /** @return list<string> the categories this family ranks owners by */
    public function categories(): array;

    /**
     * The round's leader in a category and its number, or null when the round has no owners. Ties go the way the
     * family's own rankings break them.
     * @return ?array{owner:Owner, value:int|float}
     */
    public function leader(int $roundId, string $category): ?array;

    /**
     * The round's owners from the top of a category (or from the bottom), as many as asked for, in that order: the
     * leader first, or the last one first. Ties go the way the family's own rankings break them. A family that cannot
     * list more than a number of owners lists that many.
     * @return list<Owner>
     */
    public function standings(int $roundId, string $category, int $count, bool $lowest = false): array;
}
