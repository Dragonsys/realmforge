<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GameError;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * A Saga game's characters (docs/SAGA_PLAN.md, phase 2): how one is made from the ruleset's choices, what gains experience does to it,
 * how its player spends the points of a new level, and what a fall costs. Every change is one transaction, so a refusal leaves the
 * character exactly as it was.
 */
final class SagaCharacterTest extends SagaGameCase
{
    private function refused(callable $do, string $key): GameError
    {
        $e = $this->assertThrows(GameError::class, $do);
        $this->assertSame($key, $e->key);
        return $e;
    }

    public function testACharacterIsMadeFromTheChoices(): void
    {
        $c = $this->hero('Ayla', 'fighter', 'hills');
        $s = $c->state;
        $this->assertSame('Ayla', $c->name);
        $this->assertSame(1, $s->level);
        $this->assertSame(['agility' => 4, 'strength' => 7, 'vitality' => 5], $s->stats);
        $this->assertSame(35, $s->hp, 'it starts at full health');
        $this->assertSame(50, $s->gold);
        $this->assertSame('camp', $s->place);
        $this->assertTrue($s->alive);
        $this->assertSame(11, $s->budgets['fights'], 'the hills add a fight to the day');
        $this->assertSame(20, $s->budgets['moves']);
        $this->assertSame(['class' => 'fighter', 'folk' => 'hills'], $s->choices);
        $this->assertSame($this->game->ruleset->score($s), $c->score, 'it is scored the moment it is made');
        $this->assertSame($this->game->days->clock()->index($this->clock->now()), $c->dayIdx, 'it has begun the game day it was made in');
        $this->assertTrue($this->game->hasEmpire($c->userId));
        $this->assertSame(1, $this->game->playerCount($this->round));
        $scout = $this->hero('Bram', 'scout', 'marsh');
        $this->assertSame(25, $scout->state->budgets['moves'], 'a scout walks further');
        $this->assertSame(29, $scout->state->hp);
    }

    public function testMakingOneIsToldInThePublicNews(): void
    {
        $c = $this->hero('Ayla');
        $feed = $this->game->news->feed($this->round, 10);
        $this->assertSame('saga_created', $feed[0]['event']);
        $this->assertSame('Ayla', $feed[0]['params']['name']);
        $mine = $this->game->news->forSubject($this->round, $c->id, 10);
        $this->assertSame(1, count($mine));
    }

    public function testAPlayerHasOneCharacterAndNamesAreOnlyUsedOnce(): void
    {
        $player = $this->user('solo');
        $choices = ['class' => 'scout', 'folk' => 'marsh'];
        $this->game->characters->create($this->round, $player, 'First', $choices);
        $this->refused(fn() => $this->game->characters->create($this->round, $player, 'Second', $choices), 'already_created');
        $this->refused(fn() => $this->game->characters->create($this->round, $this->user('other'), 'first', $choices), 'character_name_taken');
        $this->assertSame(1, $this->game->playerCount($this->round));
    }

    public function testNamesAndChoicesAreChecked(): void
    {
        $good = ['class' => 'scout', 'folk' => 'marsh'];
        foreach (['', 'ab', 'x<script>', str_repeat('n', 33), 'two  spaces', '-dash'] as $name) {
            $this->refused(fn() => $this->game->characters->create($this->round, $this->user('n'), $name, $good), 'bad_character_name');
        }
        $this->refused(fn() => $this->game->characters->create($this->round, $this->user('n'), 'Fine', ['class' => 'scout']), 'bad_choice');
        $this->refused(fn() => $this->game->characters->create($this->round, $this->user('n'), 'Fine', ['class' => 'wizard', 'folk' => 'marsh']), 'bad_choice');
        $this->refused(fn() => $this->game->characters->create($this->round, $this->user('n'), 'Fine', ['class' => ['scout'], 'folk' => 'marsh']), 'bad_choice');
        $this->assertSame(0, $this->game->playerCount($this->round), 'nothing was made');
        $made = $this->game->characters->create($this->round, $this->user('n'), "  O'Neil-Smith Jr.  ", $good);
        $this->assertSame("O'Neil-Smith Jr.", $made['name'], 'the name is trimmed');
    }

    public function testNoCharacterIsMadeWhenTheRoundIsOverOrMissing(): void
    {
        $choices = ['class' => 'scout', 'folk' => 'marsh'];
        $this->refused(fn() => $this->game->characters->create($this->round + 99, $this->user('n'), 'Nobody', $choices), 'no_round');
        $this->db()->execute("UPDATE rounds SET status = 'ended' WHERE round_id = :r", ['r' => $this->round]);
        $this->refused(fn() => $this->game->characters->create($this->round, $this->user('n'), 'Late', $choices), 'create_closed');
        $this->assertFalse($this->game->signupOpen());
    }

    public function testExperienceBringsLevelsAndPointsToSpend(): void
    {
        $c = $this->hero();
        $after = $this->game->characters->award($c->id, 99);
        $this->assertSame([1, 99, 0], [$after->state->level, $after->state->xp, $after->state->points]);
        $after = $this->game->characters->award($c->id, 1);
        $this->assertSame([2, 100, 2], [$after->state->level, $after->state->xp, $after->state->points], 'level 2 is at 100, with two points');
        $this->assertSame(41, $after->state->hp, 'six more hit points come with the level');
        $this->assertSame($this->game->ruleset->score($after->state), $after->score);
        $this->assertSame('saga_level', $this->game->news->feed($this->round, 1)[0]['event']);
        $after = $this->game->characters->award($c->id, 400);
        $this->assertSame([4, 500, 6], [$after->state->level, $after->state->xp, $after->state->points], 'two levels in one go give both sets of points');
        $top = $this->game->characters->award($c->id, 100000);
        $this->assertSame(6, $top->state->level, 'the ruleset has six levels');
        $this->assertSame(10, $top->state->points);
        $this->refused(fn() => $this->game->characters->award($c->id + 100, 5), 'no_character');
    }

    public function testThePointsOfALevelAreSpentOnStats(): void
    {
        $c = $this->hero();
        $this->game->characters->award($c->id, 100);
        $after = $this->game->characters->spend($c->id, ['strength' => 1, 'vitality' => 1]);
        $this->assertSame(['agility' => 4, 'strength' => 8, 'vitality' => 6], $after->state->stats);
        $this->assertSame(0, $after->state->points);
        $this->assertSame(44, $after->state->hp, 'the point in vitality is felt at once: three hit points');
        $this->assertTrue($after->actedAt !== null, 'it counts as the player playing');
    }

    public function testSpendingIsRefusedWholeAndChangesNothing(): void
    {
        $c = $this->hero();
        $this->refused(fn() => $this->game->characters->spend($c->id, ['strength' => 1]), 'not_enough_points');
        $this->game->characters->award($c->id, 100);
        $before = $this->reload($c);
        $this->refused(fn() => $this->game->characters->spend($c->id, ['strength' => 3]), 'not_enough_points');
        $this->refused(fn() => $this->game->characters->spend($c->id, ['luck' => 1]), 'bad_stat');
        $this->refused(fn() => $this->game->characters->spend($c->id, []), 'bad_param');
        $this->refused(fn() => $this->game->characters->spend($c->id, ['strength' => -1, 'agility' => 2]), 'bad_param');
        $this->refused(fn() => $this->game->characters->spend($c->id, ['strength' => '1']), 'bad_param');
        $this->assertTrue($before->state == $this->reload($c)->state, 'every refusal left the character as it was');
        $this->set($c, ['stats' => ['strength' => 49, 'agility' => 4, 'vitality' => 5], 'points' => 5]);
        $e = $this->refused(fn() => $this->game->characters->spend($c->id, ['agility' => 1, 'strength' => 2]), 'stat_maxed');
        $this->assertSame(50, $e->params['max']);
        $this->assertSame(4, $this->reload($c)->state->stats['agility'], 'the valid part of a refused spend is not kept');
        $this->assertSame(5, $this->reload($c)->state->points);
    }

    public function testAFallCostsAndMovesTheCharacterToWhereTheDeadGo(): void
    {
        $c = $this->hero();
        $c = $this->set($c, ['gold' => 80, 'bank' => 500, 'xp' => 150, 'level' => 2]);
        $fell = $this->game->characters->defeat($c->id);
        $this->assertFalse($fell->state->alive);
        $this->assertSame(0, $fell->state->hp);
        $this->assertSame(0, $fell->state->gold, 'sagatest takes all the gold in hand');
        $this->assertSame(500, $fell->state->bank, 'the bank is safe');
        $this->assertSame(135, $fell->state->xp, 'a tenth of the experience');
        $this->assertSame('shrine', $fell->state->place, 'the first place for the dead alone');
        $this->assertSame('saga_fell', $this->game->news->feed($this->round, 1)[0]['event']);
        $again = $this->game->characters->defeat($c->id);
        $this->assertSame(135, $again->state->xp, 'a character that has fallen cannot fall again');
        $this->assertSame(1, count(array_filter($this->game->news->feed($this->round, 20), static fn(array $n): bool => $n['event'] === 'saga_fell')));
    }

    public function testTheRankingsListCharactersByScoreAndLevel(): void
    {
        $a = $this->hero('Ayla');
        $b = $this->hero('Bram', 'scout', 'marsh');
        $this->game->characters->award($b->id, 250);
        $this->set($a, ['gold' => 9000]);
        $rows = $this->game->rankings($this->round, 10);
        $this->assertSame(['Ayla', 'Bram'], array_column($rows, 'name'), 'thirty gold counts for a point: 9000 gold is worth three levels');
        $this->assertSame([1, 2], array_column($rows, 'rank'));
        $this->assertSame(3, $rows[1]['columns']['level']);
        $byLevel = $this->game->rankings($this->round, 10, 'level');
        $this->assertSame('Bram', $byLevel[0]['name']);
    }

    public function testTheRoundsStandingsAndHallOfFameComeFromTheCharacters(): void
    {
        $a = $this->hero('Ayla');
        $this->game->characters->award($a->id, 100);
        $this->hero('Bram', 'scout', 'marsh');
        $standings = $this->game->finalStandings($this->db(), $this->round);
        $this->assertSame(['Ayla', 'Bram'], array_column($standings, 'name'));
        $this->assertSame(2, $standings[0]['details']['level']);
        $fame = $this->game->hallOfFame($this->db(), $this->round);
        $this->assertSame('character', $fame[0]['category']);
        $this->assertSame(2, $this->game->inPlay($this->db(), $this->round));
        $this->game->roundPurge($this->db(), $this->round);
        $this->assertSame(0, $this->game->playerCount($this->round));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_stats'), 'the stats go with their characters');
    }

    public function testRoundsWithModifiersGoalsOrSeasonsAreRefused(): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $e = $this->assertThrows(GameError::class, fn() => $this->game->rounds->start('Odd', 5, ['double_xp']));
        $this->assertSame('bad_round_modifiers', $e->key);
        $e = $this->assertThrows(GameError::class, fn() => $this->game->rounds->start('Odd', 5, [], ['key' => 'score', 'target' => 100]));
        $this->assertSame('bad_round_goal', $e->key);
    }
}
