<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What one module asks to change in one character's (empire's) game from a hook, bound to that module so the ruleset's
 * limits for it apply (docs/MODULES.md#changing-an-empire-from-a-hook). A module gets it from
 * `ModuleContext::change($event)` in a listener of `empire.turn_ended`, and as the argument of the callable it gives
 * `ModuleHost::forEmpire()` (from `round.daily`, say).
 *
 * Nothing happens while the module asks: the engine applies everything after the listeners have run (or, for
 * forEmpire(), after the callable returns), in the same transaction, in the order asked, and clamps it: a resource
 * never goes below nothing and a meter stays between its lowest and highest value. What the ruleset's `modules.<name>.allow`
 * does not list is left out: a mutator answers false for it, and the module is not told more (it is no error). A module
 * with no entry in the ruleset changes nothing. Each mutator answers whether the change will be applied.
 *
 * `allow` names what may change as `<resource>`, `<meter>`, `effect.<modifier>` (a timed effect) and `notice`.
 */
interface EmpireChange
{
    /** The character this change is for. */
    public function empireId(): int;

    /**
     * The character's balance of a resource as the change started, before anything asked for here. Read only, and not
     * subject to `allow`.
     * @throws \InvalidArgumentException for a resource the ruleset does not have
     */
    public function balance(string $resource): int;

    /**
     * A meter's value as the change started. Read only.
     * @throws \InvalidArgumentException for a meter the ruleset does not have
     */
    public function meterValue(string $meter): float;

    /**
     * Give the character an amount of a resource.
     * @throws \InvalidArgumentException for an unknown resource or an amount below 1
     */
    public function add(string $resource, int $amount): bool;

    /**
     * Take an amount of a resource from the character, at most what it holds (it never goes below nothing).
     * @throws \InvalidArgumentException for an unknown resource or an amount below 1
     */
    public function take(string $resource, int $amount): bool;

    /**
     * Move a meter by a number, up or down, kept between the meter's lowest and highest value.
     * @throws \InvalidArgumentException for an unknown meter or a number that is not finite
     */
    public function moveMeter(string $meter, float $by): bool;

    /**
     * Set a timed effect (docs/RULESETS.md, modifiers) for a number of minutes from now: a multiplier above 0 (1.1 is
     * +10%), or for a `+` name a bonus to add. It replaces this module's earlier effect on the same modifier.
     * @param int $minutes 1 to 43200
     * @throws \InvalidArgumentException for a bad modifier name, value or number of minutes
     */
    public function setEffect(string $modifier, float $value, int $minutes): bool;

    /**
     * Add a notice: news for the character, `module.<name>.<event>`, worded by the ruleset as
     * `news.module.<name>.<event>` with `$params`. It is not mailed.
     * @param string $event a lower-case word of up to 24 characters (letters, digits and `_`)
     * @param array<string,mixed> $params
     * @param bool $public also show it on the public feed
     * @throws \InvalidArgumentException for a bad event name
     */
    public function notice(string $event, array $params = [], bool $public = false): bool;
}
