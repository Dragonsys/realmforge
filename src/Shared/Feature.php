<?php

declare(strict_types=1);

namespace RealmForge\Shared;

/**
 * A shared feature (docs/REALMFORGE_PLAN.md#shared-features): written once against family-neutral contracts, allowed
 * per family in config/features.php, and switched on by a ruleset's config section named after its key.
 */
interface Feature
{
    /** The feature's key, which is also the name of the ruleset config section that switches it on. */
    public function key(): string;

    /**
     * The contracts (interfaces in RealmForge\Shared\Contracts) a family must supply an adapter for.
     * @return list<class-string>
     */
    public function needs(): array;

    /**
     * Problems in the ruleset's section for this feature, each "<path> <message>" with the path starting at the key.
     * @param list<string> $resources the resource keys the family's Purse holds
     * @param array<string,mixed> $config the whole ruleset config, for references to other sections (a pool)
     * @return list<string>
     */
    public function check(mixed $section, array $resources, array $config = []): array;
}
