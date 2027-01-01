<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Rulesets;
use RealmForge\Saga\Game;
use RealmForge\Saga\StoredCharacter;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * Fights against monsters in a Saga game (docs/SAGA_PLAN.md, phase 3): a fight is begun at a place for the fights it costs, played
 * a round at a time (the player strikes, the monster answers), kept between requests, and settled in the same transaction as its
 * last round. The numbers: the fighter from the hills has 35 hit points and hits a rat (8 hit points, hits 79 times in a hundred)
 * for 5 with the lowest roll, and the rat hits it for 1 (71 in a hundred); with every die at its lowest each blow lands.
 */
final class SagaFightTest extends SagaGameCase
{
    /** A hero in the thicket, with a rat in front of it. */
    private function ratFight(array $changes = []): StoredCharacter
    {
        $c = $this->put($this->hero(), 'thicket');
        $c = $changes === [] ? $c : $this->set($c, $changes);
        $this->game->fighting->start($c->id, 'rat');
        return $c;
    }

    public function testAFightBeginsAtAPlaceForTheFightsItCosts(): void
    {
        $c = $this->put($this->hero(), 'thicket');
        $fight = $this->game->fighting->start($c->id, 'rat');
        $this->assertSame(['monster', 'rat', 1, 'thicket', 'active', 0, 8, 8, 35, []], [$fight['kind'], $fight['foe'], $fight['foe_level'], $fight['place'],
            $fight['status'], $fight['rounds'], $fight['foe_hp'], $fight['foe_max_hp'], $fight['hp_start'], $fight['log']]);
        $this->assertSame($c->id, $fight['character_id']);
        $s = $this->reload($c)->state;
        $this->assertSame(10, $s->budgets['fights']);
        $this->assertSame(10, $this->game->overview($this->ownerOf($c))['character']['budgets']['fights']['left']);
        $this->assertSame($fight['fight_id'], $this->game->overview($this->ownerOf($c))['character']['fight']['fight_id']);
        $this->assertSame($fight['fight_id'], $this->game->scene($this->ownerOf($c))['active']['fight_id']);
    }

    public function testAMonsterIsPickedByTheDiceWhenNoneIsNamed(): void
    {
        $c = $this->put($this->hero(), 'thicket');
        $this->dice->queue(0.0);
        $this->assertSame('rat', $this->game->fighting->start($c->id)['foe']);
        $this->game->fighting->act($c->id, 'flee');
        $this->assertSame('wolf', $this->game->fighting->start($c->id)['foe'], 'the lowest roll is the first of the place\'s monsters, any other is the last');
    }

    public function testAFightIsRefusedWhereAndWhenItCannotBeFought(): void
    {
        $c = $this->hero();
        $this->assertRefused(fn() => $this->game->fighting->start($c->id, 'rat'), 'no_fight_here');
        $this->put($c, 'thicket');
        $e = $this->assertRefused(fn() => $this->game->fighting->start($c->id, 'dragon'), 'bad_monster');
        $this->assertSame(['monster' => 'dragon'], $e->params);
        $this->set($c, ['budgets' => ['fights' => 0, 'moves' => 5]]);
        $e = $this->assertRefused(fn() => $this->game->fighting->start($c->id, 'rat'), 'not_enough_budget');
        $this->assertSame(['budget' => 'fights', 'need' => 1, 'have' => 0], $e->params);
        $this->set($c, ['budgets' => ['fights' => 3, 'moves' => 5], 'alive' => false, 'hp' => 0]);
        $this->assertRefused(fn() => $this->game->fighting->start($c->id, 'rat'), 'fallen');
        $this->assertSame(3, $this->reload($c)->state->budgets['fights'], 'nothing was spent');
        $this->assertNull($this->game->fightStore->open($c->id));
    }

    public function testOnlyOneFightIsOpenAndItBlocksWhatElseThereIsToDo(): void
    {
        $c = $this->ratFight();
        $this->assertRefused(fn() => $this->game->fighting->start($c->id, 'rat'), 'in_fight');
        $this->assertRefused(fn() => $this->game->places->move($c->id, 'camp'), 'in_fight');
        $this->assertRefused(fn() => $this->game->economy->buy($c->id, 'club'), 'in_fight');
        $this->assertRefused(fn() => $this->game->economy->deposit($c->id, 1), 'in_fight');
        $this->assertSame(10, $this->reload($c)->state->budgets['fights']);
    }

    public function testAttackingPlaysARoundAndAVictoryPaysXpAndGold(): void
    {
        $c = $this->ratFight();
        $first = $this->game->fighting->act($c->id, 'attack');
        $this->assertNull($first['ended']);
        $this->assertSame([['round' => 1, 'by' => 'hero', 'kind' => 'attack', 'hit' => true, 'damage' => 5, 'hp' => 3],
            ['round' => 1, 'by' => 'foe', 'kind' => 'attack', 'hit' => true, 'damage' => 1, 'hp' => 34]], $first['blows']);
        $this->assertSame([1, 3], [$first['fight']['rounds'], $first['fight']['foe_hp']]);
        $this->assertSame(34, $this->reload($c)->state->hp);
        $second = $this->game->fighting->act($c->id, 'attack');
        $this->assertSame('won', $second['ended']);
        $this->assertSame([['round' => 2, 'by' => 'hero', 'kind' => 'attack', 'hit' => true, 'damage' => 5, 'hp' => 0]], $second['blows'], 'a beaten monster does not answer');
        $s = $this->reload($c);
        $this->assertSame([10, 51, 34], [$s->state->xp, $s->state->gold, $s->state->hp]);
        $fight = $this->game->fightStore->find($second['fight']['fight_id']);
        $this->assertSame(['won', 2, ['xp' => 10, 'gold' => 1, 'levels' => 0]], [$fight['status'], $fight['rounds'], $fight['outcome']]);
        $this->assertCount(3, $fight['log']);
        $this->assertTrue($fight['ended_at'] !== null);
        $this->assertNull($this->game->fightStore->open($c->id));
        $this->assertSame($this->game->ruleset->score($s->state), $s->score, 'the score follows the prize');
    }

    public function testTheGoldOfAPrizeIsRolledBetweenTheMonstersLimits(): void
    {
        $c = $this->ratFight();
        $this->dice->queue(1, 80, 1, 80, 1, 80, 4.9);
        $this->game->fighting->act($c->id, 'attack');
        $this->game->fighting->act($c->id, 'attack');
        $this->assertSame(54, $this->reload($c)->state->gold, 'a rat drops 1 to 4 gold and this roll is the top');
    }

    public function testAVictoryThatRaisesALevelSaysSo(): void
    {
        $c = $this->ratFight(['xp' => 95]);
        $this->game->fighting->act($c->id, 'attack');
        $won = $this->game->fighting->act($c->id, 'attack');
        $this->assertSame(1, $won['fight']['outcome']['levels']);
        $s = $this->reload($c)->state;
        $this->assertSame([2, 2], [$s->level, $s->points]);
        $this->assertSame('saga_level', $this->game->news->feed($this->round, 1)[0]['event']);
    }

    public function testABlowCanMissOnEitherSide(): void
    {
        $c = $this->ratFight();
        $this->dice->queue(100, 100);
        $round = $this->game->fighting->act($c->id, 'attack');
        $this->assertSame([[false, 0, 8], [false, 0, 35]], array_map(static fn(array $b): array => [$b['hit'], $b['damage'], $b['hp']], $round['blows']));
        $this->assertSame([8, 35], [$round['fight']['foe_hp'], $this->reload($c)->state->hp]);
    }

    public function testWornGearMakesTheBlowsHarder(): void
    {
        $c = $this->ratFight();
        $this->game->fighting->act($c->id, 'flee');
        $this->db()->execute("INSERT INTO saga_inventory (character_id, item, slot, quantity) VALUES (:c, 'club', 'hand', 1)", ['c' => $c->id]);
        $this->game->fighting->start($c->id, 'rat');
        $this->assertSame(6, $this->game->fighting->act($c->id, 'attack')['blows'][0]['damage'], '(7 + 2) * 0.8 less what the rat guards with, instead of 5');
    }

    public function testRunningAwayEndsTheFightAtOnceOrCostsTheRound(): void
    {
        $c = $this->ratFight();
        $away = $this->game->fighting->act($c->id, 'flee');
        $this->assertSame('fled', $away['ended']);
        $this->assertSame([['round' => 1, 'by' => 'hero', 'kind' => 'flee', 'hit' => true, 'damage' => 0, 'hp' => 35]], $away['blows']);
        $s = $this->reload($c)->state;
        $this->assertSame([35, 50, 0, 10], [$s->hp, $s->gold, $s->xp, $s->budgets['fights']], 'nothing won and nothing lost, and the fight stays paid for');
        $this->assertSame('fled', $this->game->fightStore->find($away['fight']['fight_id'])['status']);

        $this->game->fighting->start($c->id, 'rat');
        $this->dice->queue(100);
        $stuck = $this->game->fighting->act($c->id, 'flee');
        $this->assertNull($stuck['ended']);
        $this->assertSame([false, 'foe'], [$stuck['blows'][0]['hit'], $stuck['blows'][1]['by']], 'a failed run is a round lost: the rat strikes');
        $this->assertSame(34, $this->reload($c)->state->hp);
        $this->assertSame('active', $stuck['fight']['status']);
    }

    public function testARulesetWithoutFleeingLetsNoOneRun(): void
    {
        $combat = Rulesets::load('sagatest')['combat'];
        $this->start(['combat' => ['flee' => 0] + $combat]);
        $c = $this->ratFight();
        $this->assertRefused(fn() => $this->game->fighting->act($c->id, 'flee'), 'cannot_flee');
        $this->assertSame('active', $this->game->fightStore->open($c->id)['status']);
    }

    public function testBeingBeatenIsADefeatWithTheRulesetsCosts(): void
    {
        $c = $this->ratFight(['hp' => 1, 'xp' => 40]);
        $lost = $this->game->fighting->act($c->id, 'attack');
        $this->assertSame('lost', $lost['ended']);
        $s = $this->reload($c)->state;
        $this->assertSame([false, 0, 0, 36], [$s->alive, $s->hp, $s->gold, $s->xp], 'all the gold and a tenth of the experience');
        $fight = $this->game->fightStore->find($lost['fight']['fight_id']);
        $this->assertSame(['gold' => 50, 'xp' => 4], $fight['outcome']);
        $news = $this->game->news->feed($this->round, 1)[0];
        $this->assertSame(['saga_slain', 'rat'], [$news['event'], $news['params']['monster']]);
        $this->assertNull($this->game->fightStore->open($c->id));
        $this->assertRefused(fn() => $this->game->fighting->start($c->id, 'rat'), 'fallen');
    }

    public function testABuffChangesTheBlowsAndWearsOffWithTheRounds(): void
    {
        $c = $this->put($this->set($this->hero(), ['buffs' => ['ward' => ['rounds' => 2]]]), 'thicket');
        $this->game->fighting->start($c->id, 'wolf');
        $round = $this->game->fighting->act($c->id, 'attack');
        $this->assertSame(1, $round['blows'][1]['damage'], 'the wolf does 2 to a bare hero and 1 to one under the ward');
        $this->assertSame(['ward' => ['rounds' => 1]], $this->reload($c)->state->buffs);
        $this->game->fighting->act($c->id, 'attack');
        $this->assertSame([], $this->reload($c)->state->buffs, 'the last round of a buff is the one that ends it');
        $this->assertSame(2, $this->game->fighting->act($c->id, 'attack')['blows'][1]['damage']);
    }

    public function testABuffWithoutAnEndStaysAndHealsEveryRound(): void
    {
        $c = $this->put($this->set($this->hero(), ['buffs' => ['vigil' => ['rounds' => -1]], 'hp' => 20]), 'thicket');
        $this->game->fighting->start($c->id, 'rat');
        $round = $this->game->fighting->act($c->id, 'attack');
        $this->assertSame(['regen', 2, 22], [$round['blows'][0]['kind'], $round['blows'][0]['damage'], $round['blows'][0]['hp']]);
        $this->assertSame(21, $this->reload($c)->state->hp, '22 less the rat\'s blow');
        $this->assertSame(['vigil' => ['rounds' => -1]], $this->reload($c)->state->buffs);
        $this->set($c, ['hp' => 35]);
        $this->assertSame('attack', $this->game->fighting->act($c->id, 'attack')['blows'][0]['kind'], 'at full health the buff adds nothing to tell');
    }

    public function testTheFightIsKeptBetweenRequestsAndItsLogIsReadable(): void
    {
        $c = $this->ratFight();
        $this->game->fighting->act($c->id, 'attack');
        $again = new Game($this->db(), $this->ruleset(Rulesets::load('sagatest')), static::$config, $this->clock, $this->dice);
        $open = $again->fightStore->open($c->id);
        $this->assertSame([1, 3], [$open['rounds'], $open['foe_hp']]);
        $this->assertSame('won', $again->fighting->act($c->id, 'attack')['ended']);
        $list = $again->fighting->recent($c->id);
        $this->assertSame(['won'], array_column($list, 'status'));
        $this->assertFalse(array_key_exists('log', $list[0]), 'the list is light: no blows');
        $shown = $again->fighting->show($c->id, $list[0]['fight_id']);
        $this->assertCount(3, $shown['log']);
        $this->assertSame('Hero', $shown['character_name']);
        $other = $this->hero('Other');
        $this->assertRefused(fn() => $again->fighting->show($other->id, $list[0]['fight_id']), 'no_such_fight');
        $this->assertRefused(fn() => $again->fighting->show($c->id, 9999), 'no_such_fight');
    }

    public function testARoundIsOneTransactionWithItsPrize(): void
    {
        $c = $this->ratFight();
        $this->game->fighting->act($c->id, 'attack');
        $this->assertThrows(\RuntimeException::class, function () use ($c): void {
            $this->db()->transaction(function () use ($c): void {
                $this->game->fighting->act($c->id, 'attack');
                throw new \RuntimeException('a later step failed');
            });
        });
        $open = $this->game->fightStore->open($c->id);
        $s = $this->reload($c)->state;
        $this->assertSame([1, 3, 34, 0, 50], [$open['rounds'], $open['foe_hp'], $s->hp, $s->xp, $s->gold], 'the win was not half kept');
    }

    public function testNothingIsPlayedWithoutAFightOrAfterTheRound(): void
    {
        $c = $this->put($this->hero(), 'thicket');
        $this->assertRefused(fn() => $this->game->fighting->act($c->id, 'attack'), 'no_fight');
        $this->game->fighting->start($c->id, 'rat');
        $this->assertRefused(fn() => $this->game->fighting->act($c->id, 'dance'), 'bad_param');
        $this->assertRefused(fn() => $this->game->fighting->act($c->id + 99, 'attack'), 'no_character');
        $this->endRound();
        $this->assertRefused(fn() => $this->game->fighting->act($c->id, 'attack'), 'round_closed');
        $this->assertRefused(fn() => $this->game->fighting->start($c->id, 'rat'), 'round_closed');
    }

    public function testThePlaceOffersItsMonstersWithTheCostAndWhyNot(): void
    {
        $c = $this->put($this->hero(), 'thicket');
        $offer = $this->game->scene($this->ownerOf($c))['fight'];
        $this->assertSame([['monster' => 'rat', 'level' => 1, 'hp' => 8], ['monster' => 'wolf', 'level' => 2, 'hp' => 18]], $offer['monsters']);
        $this->assertSame([['fights' => 1], true, null], [$offer['cost'], $offer['may'], $offer['why']]);
        $this->set($c, ['budgets' => ['fights' => 0, 'moves' => 5]]);
        $offer = $this->game->scene($this->ownerOf($c))['fight'];
        $this->assertSame([false, 'not_enough_budget'], [$offer['may'], $offer['why']]);
        $this->set($c, ['alive' => false, 'hp' => 0]);
        $this->assertSame('fallen', $this->game->scene($this->ownerOf($c))['fight']['why']);
        $this->set($c, ['alive' => true, 'hp' => 5, 'budgets' => ['fights' => 5, 'moves' => 5]]);
        $this->game->fighting->start($c->id, 'rat');
        $scene = $this->game->scene($this->ownerOf($c));
        $this->assertSame([null, null, null, null], [$scene['fight'], $scene['shop'], $scene['bank'], $scene['duel']], 'in a fight only the fight is offered');
    }
}
