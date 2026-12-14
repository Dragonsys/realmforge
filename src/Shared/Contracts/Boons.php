<?php

declare(strict_types=1);

namespace RealmForge\Shared\Contracts;

/**
 * Timed modifiers an owner holds from a feature, kept by source ("title:richest"), so the feature can move them from
 * one owner to another. Modifier names are the family's own.
 */
interface Boons
{
    /**
     * Give the owner these modifiers until $until (a Unix time), in place of any it holds from the same source.
     * @param array<string,float> $modifiers modifier => multiplier
     */
    public function grant(Owner $owner, string $source, array $modifiers, int $until): void;

    /** Take away the modifiers the owner holds from a source. */
    public function revoke(Owner $owner, string $source): void;
}
