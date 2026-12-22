<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * How a computer player plays (docs/CORE_SPEC.md#computer-players). The service asks for moves, plays them one at a time
 * through the game's own action entry point (FamilyGame::apiActions(), the one the pages and the JSON API use), reads the
 * player's state again and asks once more, until the strategy has no more moves, the turn budget is spent or the session's
 * caps are reached. A strategy never changes game state itself: it only names moves.
 *
 * A ruleset may supply its own strategy class (the `computer.strategy` setting); a family's built-in one reads the
 * ruleset's config and plays any ruleset.
 */
interface ComputerStrategy
{
    /**
     * The next moves in the order to try, given the player's state. A move the game refuses is skipped (and listed in the
     * next call's `refused`); an empty list ends the session.
     * @return list<ComputerMove>
     */
    public function decide(ComputerContext $context): array;
}
