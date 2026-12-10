<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * An engine family: Empire today, Saga and Traders later (docs/REALMFORGE_PLAN.md#game-families). Every ruleset
 * belongs to one family, named by its config's `family` key. config/families.php lists the families this checkout
 * ships, so the core never names one in code.
 */
interface GameFamily
{
    /** The family's key, for example "empire". It also names its migration folder, database/migrations/<key>/. */
    public function key(): string;

    /**
     * The running game for a ruleset of this family, or null while the ruleset's config is only an identity (key,
     * name, tagline, turn model) and not a whole game yet.
     *
     * @param array<string,mixed> $ruleset the ruleset's config (Rulesets::load())
     * @param array<string,mixed> $config the server settings
     */
    public function start(Database $db, array $ruleset, array $config, ?Clock $clock = null): ?FamilyGame;

    /** Folder of templates that override src/Views/ for this ruleset, or null when it has none. */
    public function viewDir(string $ruleset): ?string;
}
