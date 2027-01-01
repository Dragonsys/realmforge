<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * A character as the ruleset's hooks read it: plain values and nothing else, so a hook can be tried on a made-up character with no
 * database (docs/SAGA_PLAN.md#sagarulesetinterface). The service that stores characters (phase 2) maps these values onto its tables;
 * who the character is (its name, its player, its round) is the service's business and never the ruleset's.
 *
 * The values are shaped so that one ruleset can hold much more than another needs:
 * - `choices` holds what the player picked when the character began, one entry per choice group (`class`, and any `origins` group such
 *   as a race or a specialty): group key => option key.
 * - `buffs` holds timed effects, buff key => `rounds` left (-1 until removed) and whatever else the ruleset's own class keeps there.
 * - `points` is how many stat points the character has gained and not spent yet.
 * - `equipment` is what the character wears or wields, slot => item key (the ruleset's `item_types` name the slots). It is read from the
 *   inventory when the character is loaded and is never written with the character, so the hooks can count what the gear adds (maxHp(),
 *   combatant()) without a database; the inventory service is what changes it.
 * - `legacy` holds what survives a restart of the character (`restart()`): how many cycles it finished, points to spend, and any permanent
 *   bonuses a ruleset class adds. It is never cleared by the engine.
 */
final readonly class CharacterState
{
    /**
     * @param array<string,int> $stats stat key => value
     * @param array<string,int> $budgets budget key => what is left today
     * @param array<string,string> $choices choice group => option, as picked when the character began
     * @param array<string,array<string,mixed>> $buffs buff key => its values (`rounds` at least)
     * @param array<string,int> $legacy what a restart keeps
     * @param array<string,mixed> $flags the ruleset's own values
     * @param array<string,string> $equipment slot => the item key worn or wielded there
     */
    public function __construct(
        public int $level,
        public int $xp,
        public array $stats,
        public int $hp,
        public int $gold,
        public int $bank = 0,
        public ?string $place = null,
        public array $budgets = [],
        public array $choices = [],
        public array $buffs = [],
        public array $legacy = [],
        public bool $alive = true,
        public array $flags = [],
        public int $points = 0,
        public array $equipment = [],
    ) {}

    /**
     * A copy with some values changed.
     * @param array<string,mixed> $changes property name => new value
     */
    public function with(array $changes): self
    {
        return new self(...array_replace(get_object_vars($this), $changes));
    }
}
