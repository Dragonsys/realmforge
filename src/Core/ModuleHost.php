<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a module on API 2 may do to a player's game: play a move that stakes, pays, takes turns and keeps state
 * (docs/MODULES.md#the-host). A module reaches it as `$this->module->host()`, already bound to the module's name, so the
 * ruleset's limits for that module (its `modules` section) are the ones that apply. Each game family writes its own
 * (the empire family's is Engine\EmpireModuleHost).
 */
interface ModuleHost
{
    /**
     * Run `$move(Play $play)` for the player in one transaction, after checking that a round is running and open, the
     * player's character (empire) exists and is in play, and the ruleset allows the module. A move that throws, or a
     * refusal, rolls back the stake, the turn cost, the daily count, the state and everything else together.
     *
     * Options: `stake` (a whole number of at least 1 of the module's resource, checked against the cap and the balance)
     * and `turns` (the turn cost: a whole number, or a range [lowest, highest] rolled once with the game's dice; it
     * overrides the ruleset's default for the module, and a game that does not count turns ignores it).
     *
     * @param callable(Play):(array<string,mixed>|null) $move what the move did, as plain data, or null for nothing
     * @param array<string,mixed> $options `stake` (int) and `turns` (int, or a list of two ints)
     * @return array{kind:string, stake:int, resource:?string, net:int, balance:?int, turns:int, result:array<string,mixed>}
     *     what the move returned (`result`), the net of its settle() calls, and the balance of the resource afterwards
     * @throws GameError no_round, round_closed, no_empire, empire_out, module_off, daily_limit, bad_stake,
     *     stake_too_high, not_enough, no_turns, and whatever the move itself refuses with
     */
    public function play(int $userId, string $kind, callable $move, array $options = []): array;

    /**
     * Change one character in its own transaction, for a module that works on the round rather than for a player: the
     * draw of a lottery on `round.daily`, say. `$change(EmpireChange $change)` says what to change; the engine applies it
     * when the callable returns, with the character locked, clamped by the ruleset's `modules.<name>.allow` (what
     * `allow` does not list is left out). Whatever the callable throws rolls this character's change back and is thrown
     * again; other characters, already changed or still to come, are not affected. The round must be running and open,
     * and the character in it and in play.
     *
     * It cannot run inside another change (a listener of `empire.turn_ended` uses the `EmpireChange` its event carries).
     *
     * @param callable(EmpireChange):void $change
     * @throws GameError no_round, round_closed, no_empire, empire_out, module_off
     * @throws ModuleError when called inside another change's transaction
     */
    public function forEmpire(int $empireId, callable $change): void;
}
