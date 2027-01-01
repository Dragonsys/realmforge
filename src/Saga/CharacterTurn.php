<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * The frame every action of a player's character runs in: one transaction, the character's row taken first so two actions on it never
 * overlap, the round checked to be open, and, unless the action is part of a fight, the character checked not to be in the middle of one
 * (a fight in progress is finished or fled before the character walks off, shops or changes its gear). What the action itself decides is
 * left to the callback, which is given the character as it is and the time.
 */
final class CharacterTurn
{
    public function __construct(
        private Database $db,
        private Clock $clock,
        private SagaRulesetInterface $ruleset,
        private CharacterStore $characters,
        private FightStore $fights,
    ) {}

    /**
     * Run $do on the character in a transaction.
     * @template T
     * @param callable(StoredCharacter,int):T $do the character and the time
     * @param bool $duringFight true for the rounds of a fight, which are for a character that is in one and so are not turned away for it;
     *     everything else, beginning a fight and challenging someone included, is refused (`in_fight`) while one is open
     * @param list<int> $alsoLock other characters the action changes, taken with this one in the order of their ids so that two actions
     *     that name each other cannot wait on each other for ever
     * @return T
     * @throws GameError no_character, round_closed, in_fight
     */
    public function run(int $characterId, callable $do, bool $duringFight = false, array $alsoLock = []): mixed
    {
        return $this->db->transaction(function () use ($characterId, $do, $duringFight, $alsoLock): mixed {
            if ($alsoLock !== []) {
                $this->characters->lock([$characterId, ...$alsoLock]);
            }
            $c = $this->characters->find($characterId, true) ?? throw new GameError('no_character');
            $now = $this->clock->now();
            if ($this->characters->roundOpen($c->roundId, $now) !== true) {
                throw new GameError('round_closed');
            }
            if (!$duringFight && $this->fights->open($c->id) !== null) {
                throw new GameError('in_fight');
            }
            return $do($c, $now);
        });
    }

    /** Store what the character became by the player's own doing: with the score it has now, and counted as played at $now. */
    public function save(StoredCharacter $c, CharacterState $state, int $now): void
    {
        $this->characters->save($c->id, $state, $this->ruleset->score($state), null, $now);
    }
}
