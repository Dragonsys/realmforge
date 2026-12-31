<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * A character against another character's saved stats (docs/SAGA_PLAN.md#architecture): the one challenged need not be there. The
 * challenger's own hit points and buffs fight against the other's stats with its gear and its most hit points, round after round in one
 * transaction (FightRound again), until one falls or the ruleset's `pvp.max_rounds` call it a draw. The winner takes what the ruleset's
 * duelPrize() says, the loser falls as a defeat does, and both are told in their news. Who may challenge whom, and what it costs, is the
 * ruleset's `pvp` section: refusal() is the one place that checks it, which the place page asks too.
 */
final class DuelService
{
    public const DRAWN = 'drawn';

    public function __construct(
        private SagaRulesetInterface $ruleset,
        private CharacterTurn $turn,
        private CharacterStore $characters,
        private CharacterService $service,
        private FightStore $fights,
        private FightRound $round,
        private NewsService $news,
    ) {}

    /**
     * Why the first character cannot challenge the second now, or null when it can: they are the same character, one has fallen, they are
     * not in the same place, either is under the lowest level, they are too far apart in level, the one challenged was attacked too lately,
     * or the challenger has not the budgets. (That the place allows duels is the caller's check.)
     * @param array{cost:array<string,int>, level_range:int, min_level:int, protect_seconds:int, max_rounds:int, gold_percent:int, xp_percent:int} $pvp
     */
    public function refusal(StoredCharacter $me, StoredCharacter $other, array $pvp, int $now): ?GameError
    {
        $state = $me->state;
        $rival = $other->state;
        if ($me->id === $other->id) {
            return new GameError('duel_self');
        }
        if (!$state->alive) {
            return new GameError('fallen');
        }
        if ($other->roundId !== $me->roundId || !$rival->alive || $rival->place !== $state->place) {
            return new GameError('target_elsewhere');
        }
        if ($state->level < $pvp['min_level'] || $rival->level < $pvp['min_level']) {
            return new GameError('duel_level_low', ['level' => $pvp['min_level']]);
        }
        if (abs($state->level - $rival->level) > $pvp['level_range']) {
            return new GameError('duel_level_range', ['range' => $pvp['level_range']]);
        }
        $last = $this->fights->lastAttacked($other->id);
        if ($last !== null && $last + $pvp['protect_seconds'] > $now) {
            return new GameError('target_protected', ['until' => $last + $pvp['protect_seconds']]);
        }
        $short = Budgets::short($pvp['cost'], $state->budgets);
        return $short === null ? null : new GameError('not_enough_budget', $short);
    }

    /**
     * Who is in the character's place that it could look to challenge, each with the reason it may not (a GameError key), or null.
     * @return list<array{character_id:int, name:string, level:int, why:?string}>
     */
    public function challengers(StoredCharacter $me, int $now): array
    {
        $pvp = $this->ruleset->pvp();
        $here = $this->ruleset->places()[$me->state->place ?? ''] ?? null;
        if ($pvp === null || $here === null || !in_array('pvp', $here['actions'], true) || !$me->state->alive) {
            return [];
        }
        $out = [];
        foreach ($this->characters->standingAt($me->roundId, (string)$me->state->place, $me->id) as $other) {
            $found = $this->characters->find($other['character_id']);
            $why = $found === null ? 'target_elsewhere' : $this->refusal($me, $found, $pvp, $now)?->key;
            $out[] = $other + ['why' => $why];
        }
        return $out;
    }

    /**
     * Challenge another character at the place both stand in. The whole duel is played and settled before this returns.
     * @return array<string,mixed> the fight, as FightStore gives it
     * @throws GameError no_character, round_closed, in_fight, no_duels, no_duel_here, no_such_character, duel_self, fallen, target_elsewhere,
     *     duel_level_low, duel_level_range, target_protected, not_enough_budget
     */
    public function challenge(int $characterId, int $targetId): array
    {
        return $this->turn->run($characterId, function (StoredCharacter $c, int $now) use ($targetId): array {
            $pvp = $this->ruleset->pvp() ?? throw new GameError('no_duels');
            $here = $this->ruleset->places()[$c->state->place ?? ''] ?? null;
            if ($here === null || !in_array('pvp', $here['actions'], true)) {
                throw new GameError('no_duel_here');
            }
            $t = $this->characters->find($targetId) ?? throw new GameError('no_such_character');
            $refused = $this->refusal($c, $t, $pvp, $now);
            if ($refused !== null) {
                throw $refused;
            }

            $hero = $this->ruleset->combatant($c->state);
            $rival = $this->ruleset->combatant($t->state);
            $foeMax = $this->ruleset->maxHp($t->state);
            $foe = new Combatant($rival->stats, $foeMax);
            $heroMax = $this->ruleset->maxHp($c->state);
            $blows = [];
            $end = null;
            $rounds = 0;
            while ($end === null && $rounds < $pvp['max_rounds']) {
                $played = $this->round->play($hero, $foe, ++$rounds, CombatAction::ATTACK, $heroMax);
                [$hero, $foe, $end] = [$played->hero, $played->foe, $played->end];
                array_push($blows, ...$played->blows);
            }
            $end ??= self::DRAWN;

            $mine = $c->state->with(['budgets' => Budgets::spend($pvp['cost'], $c->state->budgets), 'hp' => $hero->hp, 'buffs' => $hero->buffs]);
            $this->turn->save($c, $mine, $now);
            $outcome = $end === self::DRAWN ? [] : $this->settle($c, $t, $end === FightRound::WON, $now);
            $this->post($c, $t, $end, $outcome);

            $id = $this->fights->insert(['round_id' => $c->roundId, 'kind' => 'duel', 'character_id' => $c->id, 'foe_character_id' => $t->id, 'foe' => $t->name,
                'foe_level' => $t->state->level, 'place' => $c->state->place, 'status' => $end, 'rounds' => $rounds, 'hp_start' => $c->state->hp,
                'foe_hp' => $foe->hp, 'foe_max_hp' => $foeMax, 'log' => $blows, 'outcome' => $outcome, 'started_at' => $now, 'ended_at' => $now]);
            return $this->fights->find($id) ?? throw new \LogicException('the fight was just made');
        }, false, [$targetId]);
    }

    /**
     * The end of a duel that was won or lost: the winner takes what the prize says (never more gold than the loser holds) and the loser
     * falls. $won is from the challenger's side.
     * @return array<string,int> `gold` and `xp` the challenger took (a win) or lost (a defeat); `levels` it gained;
     *     `foe_gold` and `foe_xp` what the one it fought lost (when the challenger won) or took (when it lost)
     */
    private function settle(StoredCharacter $c, StoredCharacter $t, bool $won, int $now): array
    {
        [$winnerBefore, $loserBefore] = $won ? [$c, $t] : [$t, $c];
        $prize = $this->ruleset->duelPrize($winnerBefore->state, $loserBefore->state);
        $gold = min(max(0, $loserBefore->state->gold), max(0, $prize['gold']));
        $loser = $this->characters->find($loserBefore->id) ?? throw new GameError('no_such_character');
        $taken = $loser->state->with(['gold' => $loser->state->gold - $gold]);
        $this->characters->save($loser->id, $taken, $this->ruleset->score($taken));
        $fallen = $this->service->defeat($loser->id, null);
        $risen = $this->service->award($winnerBefore->id, $prize['xp'], $gold);
        // $loser is the character before the prize was taken, so what it lost is the prize and the cost of falling together
        $lostGold = $loser->state->gold - $fallen->state->gold;
        $lostXp = $loserBefore->state->xp - $fallen->state->xp;
        $levels = $risen->state->level - $winnerBefore->state->level;
        return $won ? ['gold' => $gold, 'xp' => $prize['xp'], 'levels' => $levels, 'foe_gold' => $lostGold, 'foe_xp' => $lostXp]
            : ['gold' => $lostGold, 'xp' => $lostXp, 'levels' => 0, 'foe_gold' => $gold, 'foe_xp' => $prize['xp']];
    }

    /**
     * What the news says of a duel: a public line for the winner, a private one for the loser with what it cost, or a private line for
     * each when neither won. $end is from the challenger's side.
     * @param array<string,int> $outcome
     */
    private function post(StoredCharacter $c, StoredCharacter $t, string $end, array $outcome): void
    {
        if ($end === self::DRAWN) {
            $this->news->post($c->roundId, $c->id, 'saga_duel_draw', ['name' => $c->name, 'other' => $t->name], false, $c->name);
            $this->news->post($t->roundId, $t->id, 'saga_duel_draw', ['name' => $t->name, 'other' => $c->name], false, $t->name);
            return;
        }
        [$winner, $loser] = $end === FightRound::WON ? [$c, $t] : [$t, $c];
        $this->news->post($c->roundId, $winner->id, 'saga_duel_won', ['name' => $winner->name, 'other' => $loser->name], true, $winner->name);
        $this->news->post($c->roundId, $loser->id, 'saga_duel_lost', ['name' => $loser->name, 'other' => $winner->name,
            'gold' => $end === FightRound::WON ? $outcome['foe_gold'] : $outcome['gold'], 'xp' => $end === FightRound::WON ? $outcome['foe_xp'] : $outcome['xp']], false, $loser->name);
    }
}
