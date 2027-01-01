<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\GameError;
use RealmForge\Core\Random;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * Fights against the monsters of the places (docs/SAGA_PLAN.md#architecture): meeting one spends the budgets the ruleset's `combat.cost`
 * names, and then each action of the player is one round (FightRound) in one transaction, until the monster falls, the character falls or
 * the character runs. A fight in progress is kept in `saga_fights` with the monster's hit points, so it is there for the player at the next
 * page, and a character in one can do nothing else (CharacterTurn): it is finished or fled first.
 *
 * A victory pays what the ruleset's reward() says through CharacterService::award() (which levels the character), a defeat is
 * CharacterService::defeat() with its death rules, and every blow of every round is kept in the fight's log for the fight pages.
 */
final class FightService
{
    public function __construct(
        private SagaRulesetInterface $ruleset,
        private CharacterTurn $turn,
        private CharacterService $characters,
        private FightStore $fights,
        private FightRound $round,
        private Random $random,
    ) {}

    /**
     * Meet a monster of the place the character stands in. $monster names one of the place's, or is left out to meet whichever the dice
     * bring. Nothing is struck yet: the player's first action is the first round.
     * @return array<string,mixed> the fight, as FightStore gives it
     * @throws GameError no_character, round_closed, in_fight, fallen, no_fight_here, bad_monster, not_enough_budget
     */
    public function start(int $characterId, ?string $monster = null): array
    {
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($monster): array {
            if (!$c->state->alive) {
                throw new GameError('fallen');
            }
            $here = $this->ruleset->places()[$c->state->place ?? ''] ?? null;
            if ($here === null || !in_array('fight', $here['actions'], true)) {
                throw new GameError('no_fight_here');
            }
            $key = $monster ?? $here['monsters'][min(count($here['monsters']) - 1, (int)floor($this->random->between(0, count($here['monsters']))))];
            if (!in_array($key, $here['monsters'], true)) {
                throw new GameError('bad_monster', ['monster' => $key]);
            }
            $cost = $this->ruleset->combat()['cost'];
            $short = Budgets::short($cost, $c->state->budgets);
            if ($short !== null) {
                throw new GameError('not_enough_budget', $short);
            }
            $def = $this->ruleset->monsters()[$key];
            $this->turn->save($c, $c->state->with(['budgets' => Budgets::spend($cost, $c->state->budgets)]), $now);
            $id = $this->fights->insert(['round_id' => $c->roundId, 'kind' => 'monster', 'character_id' => $c->id, 'foe_character_id' => null, 'foe' => $key,
                'foe_level' => $def['level'], 'place' => $c->state->place, 'status' => FightStore::ACTIVE, 'rounds' => 0, 'hp_start' => $c->state->hp,
                'foe_hp' => $def['hp'], 'foe_max_hp' => $def['hp'], 'log' => [], 'outcome' => [], 'started_at' => $now, 'ended_at' => null]);
            return $this->fights->find($id) ?? throw new \LogicException('the fight was just made');
        });
    }

    /**
     * Play one round of the fight the character is in: it strikes (or tries to run), and the monster answers if it still stands. When the
     * fight ends the victory, the defeat or the flight is settled in the same transaction.
     * @param string $action `attack` or `flee`
     * @return array{fight:array<string,mixed>, blows:list<array<string,mixed>>, ended:?string}
     * @throws GameError no_character, round_closed, bad_param, no_fight, cannot_flee
     */
    public function act(int $characterId, string $action): array
    {
        if (!in_array($action, [CombatAction::ATTACK, FightRound::FLEE], true)) {
            throw new GameError('bad_param', ['param' => 'action']);
        }
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($action): array {
            $fight = $this->fights->open($c->id) ?? throw new GameError('no_fight');
            if ($action === FightRound::FLEE && $this->ruleset->combat()['flee'] <= 0) {
                throw new GameError('cannot_flee');
            }
            $def = $this->ruleset->monsters()[$fight['foe']];
            $played = $this->round->play($this->ruleset->combatant($c->state), new Combatant($def['stats'], $fight['foe_hp']), $fight['rounds'] + 1,
                $action, $this->ruleset->maxHp($c->state));
            $fight['rounds']++;
            $fight['foe_hp'] = $played->foe->hp;
            $fight['log'] = [...$fight['log'], ...$played->blows];
            $state = $c->state->with(['hp' => $played->hero->hp, 'buffs' => $played->hero->buffs]);
            $this->turn->save($c, $state, $now);
            if ($played->end !== null) {
                $fight['status'] = $played->end;
                $fight['ended_at'] = $now;
                $fight['outcome'] = $this->settle($c, $state, $fight, $played->end);
            }
            $this->fights->save($fight);
            return ['fight' => $fight, 'blows' => $played->blows, 'ended' => $played->end];
        }, true);
    }

    /**
     * The end of a fight, paid or charged to the character.
     * @param array<string,mixed> $fight
     * @return array<string,int> a victory's `xp`, `gold` and `levels` gained, a defeat's `gold` and `xp` lost, nothing for a flight
     */
    private function settle(StoredCharacter $c, CharacterState $state, array $fight, string $end): array
    {
        if ($end === FightRound::WON) {
            $prize = $this->ruleset->reward($state, $fight['foe'], $this->random);
            $after = $this->characters->award($c->id, $prize['xp'], $prize['gold']);
            return ['xp' => $prize['xp'], 'gold' => $prize['gold'], 'levels' => $after->state->level - $c->state->level];
        }
        if ($end === FightRound::LOST) {
            $after = $this->characters->defeat($c->id, 'saga_slain', ['monster' => $fight['foe']]);
            return ['gold' => $c->state->gold - $after->state->gold, 'xp' => $c->state->xp - $after->state->xp];
        }
        return [];
    }

    /**
     * A character's latest fights, newest first, as the fighter or as the one a duel was fought against.
     * @return list<array<string,mixed>>
     */
    public function recent(int $characterId, int $limit = 20): array
    {
        return array_map(static function (array $f): array {
            unset($f['log']);
            return $f;
        }, $this->fights->recent($characterId, $limit));
    }

    /**
     * One fight with every blow, for a character that was in it.
     * @return array<string,mixed>
     * @throws GameError no_such_fight
     */
    public function show(int $characterId, int $fightId): array
    {
        $fight = $this->fights->find($fightId);
        if ($fight === null || ($fight['character_id'] !== $characterId && $fight['foe_character_id'] !== $characterId)) {
            throw new GameError('no_such_fight');
        }
        return $fight;
    }
}
