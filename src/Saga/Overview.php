<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Clock;
use RealmForge\Core\NewsService;
use RealmForge\Core\RoundService;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * What a player sees of the running round, as plain data for the pages and the JSON API: the round, and the player's own character with
 * its numbers, its place and the way out of it, its news and the notes of its last new day. Nothing here is about another player's
 * character: it reads the one that belongs to the signed-in player.
 */
final class Overview
{
    public function __construct(
        private Clock $clock,
        private SagaRulesetInterface $ruleset,
        private RoundService $rounds,
        private CharacterStore $characters,
        private PlaceService $places,
        private NewsService $news,
        private DayClock $days,
        private FightStore $fights,
    ) {}

    /**
     * @return array{round:?array<string,mixed>, open:bool, character:?array<string,mixed>} the running round (null with none), whether it
     *     is open for play, and the player's character in it (null before it is made)
     */
    public function of(int $userId): array
    {
        $round = $this->rounds->current();
        if ($round === null) {
            return ['round' => null, 'open' => false, 'character' => null];
        }
        $found = $this->characters->forPlayer($round['round_id'], $userId);
        return ['round' => $round, 'open' => $this->rounds->isOpen($round), 'character' => $found === null ? null : $this->describe($found)];
    }

    /**
     * One character in full. `xp_next` is the experience of the next level (null at the top one), `stats` each stat with its largest value,
     * `budgets` what is left of each with whether it carries over, `here` where the character stands and where it can go (PlaceService::around()),
     * `last_day` the notes of its last new day (null before the first), `next_day_at` when the next one begins, `equipment` what it wears
     * (slot => item), `gear` what that adds to each stat, `buffs` the effects on it (buff key => values) and `fight` the fight it is in (null when it is in none; see FightStore for what a fight holds).
     * @return array<string,mixed>
     */
    public function describe(StoredCharacter $c): array
    {
        $s = $c->state;
        $levels = $this->ruleset->levels();
        $stats = [];
        foreach ($this->ruleset->stats() as $key => $def) {
            $stats[$key] = ['value' => $s->stats[$key] ?? 0, 'max' => $def['max']];
        }
        $budgets = [];
        foreach ($this->ruleset->budgets() as $key => $def) {
            $budgets[$key] = ['left' => $s->budgets[$key] ?? 0, 'carry' => $def['carry'], 'max' => $def['max']];
        }
        return ['character_id' => $c->id, 'name' => $c->name, 'level' => $s->level, 'top_level' => $s->level >= $levels['max'], 'xp' => $s->xp,
            'xp_next' => $levels['xp'][$s->level] ?? null, 'hp' => $s->hp, 'max_hp' => $this->ruleset->maxHp($s), 'gold' => $s->gold, 'bank' => $s->bank,
            'alive' => $s->alive, 'points' => $s->points, 'stats' => $stats, 'budgets' => $budgets, 'choices' => $s->choices, 'score' => $c->score,
            'rank' => $this->characters->rank($c->roundId, $c->id), 'here' => $this->places->around($s), 'last_day' => $this->characters->lastDay($c->id),
            'next_day_at' => $this->days->next($this->clock->now()), 'news' => $this->news->forSubject($c->roundId, $c->id, 10),
            'equipment' => $s->equipment, 'gear' => $this->gear($s), 'buffs' => $s->buffs, 'fight' => $this->fights->open($c->id)];
    }

    /**
     * What the worn gear adds to each stat (only the stats it changes).
     * @return array<string,int>
     */
    private function gear(CharacterState $s): array
    {
        $items = $this->ruleset->items();
        $gear = [];
        foreach ($s->equipment as $item) {
            foreach ($items[$item]['bonus'] ?? [] as $stat => $amount) {
                $gear[$stat] = ($gear[$stat] ?? 0) + $amount;
            }
        }
        return $gear;
    }
}
