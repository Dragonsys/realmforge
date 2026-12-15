<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a ruleset lets one module do: its entry in the ruleset's `modules` section (docs/RULESETS.md), read once. A
 * module with no entry gets no host rights, so of() returns null for it and every host entry refuses with `module_off`.
 *
 * The section's keys (RulesetSchema checks them):
 * - `resource`: the resource the module stakes and settles in;
 * - `max_stake` and `max_stake_share`: the most one move may stake, as a number and as a share of the player's balance
 *   of `resource` (the cap is the lower of the two; with neither there is no cap beyond the balance);
 * - `daily`: moves a day (a UTC day) per player;
 * - `turns`: the default turn cost of a move, a number or a range [lowest, highest];
 * - `allow`: what the module may change besides its stake's resource: resource keys, meter keys, round pools as
 *   `pool.<key>`, and for the change a module makes from a hook (EmpireChange) timed effects as `effect.<modifier>` and
 *   `notice`. allows() is the one check for it, shared by Play::pool() and EmpireChange.
 */
final readonly class ModuleLimits
{
    /** The keys of an entry. */
    public const KEYS = ['resource', 'max_stake', 'max_stake_share', 'daily', 'turns', 'allow'];

    /**
     * @param int|array{0:int,1:int}|null $turns
     * @param list<string> $allow
     */
    public function __construct(
        public string $module,
        public ?string $resource = null,
        public ?int $maxStake = null,
        public ?float $maxShare = null,
        public ?int $daily = null,
        public int|array|null $turns = null,
        public array $allow = [],
    ) {}

    /**
     * The module's limits from the ruleset's `modules` section, or null when the ruleset has no entry for it.
     * @param mixed $section the whole section, as `RulesetInterface::feature('modules')` gives it
     */
    public static function of(string $module, mixed $section): ?self
    {
        $def = is_array($section) ? ($section[$module] ?? null) : null;
        if (!is_array($def)) {
            return null;
        }
        $turns = $def['turns'] ?? null;
        return new self(
            $module,
            isset($def['resource']) ? (string)$def['resource'] : null,
            isset($def['max_stake']) ? (int)$def['max_stake'] : null,
            isset($def['max_stake_share']) ? (float)$def['max_stake_share'] : null,
            isset($def['daily']) ? (int)$def['daily'] : null,
            is_array($turns) ? [(int)$turns[0], (int)$turns[1]] : ($turns === null ? null : (int)$turns),
            array_values(array_map('strval', (array)($def['allow'] ?? []))),
        );
    }

    /**
     * The most one move may stake against a balance: the lower of `max_stake` and `max_stake_share` of the balance
     * (rounded down), or null when the entry sets neither.
     */
    public function cap(int $balance): ?int
    {
        $caps = [];
        if ($this->maxStake !== null) {
            $caps[] = $this->maxStake;
        }
        if ($this->maxShare !== null) {
            $caps[] = (int)floor($this->maxShare * max(0, $balance) + 1e-9);
        }
        return $caps === [] ? null : min($caps);
    }

    /** Whether `allow` names a resource or meter (by its key), a pool (`pool.<key>`), an effect (`effect.<modifier>`) or `notice`. */
    public function allows(string $key): bool
    {
        return in_array($key, $this->allow, true);
    }

    /** Whether `allow` names the round pool. */
    public function allowsPool(string $pool): bool
    {
        return $this->allows("pool.$pool");
    }
}
