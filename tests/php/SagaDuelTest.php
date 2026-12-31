<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Rulesets;
use RealmForge\Saga\StoredCharacter;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * Duels between characters of a Saga game (docs/SAGA_PLAN.md, phase 3): a challenge is played out at once against the other
 * character's saved stats, gear and most hit points, whether its player is there or not. The fighter from the hills (Ayla, 35 hit
 * points, hits for 4) challenges a scout from the marshes (Brin, 29 hit points, hits for 2): with every die at its lowest she wins in
 * eight rounds with 21 hit points left.
 */
final class SagaDuelTest extends SagaGameCase
{
    /** @return array{StoredCharacter, StoredCharacter} the fighter and the scout, both in the thicket */
    private function pair(): array
    {
        $a = $this->put($this->hero('Ayla'), 'thicket');
        $b = $this->put($this->hero('Brin', 'scout', 'marsh'), 'thicket');
        return [$a, $b];
    }

    /**
     * The duel lines among some news.
     * @param list<array<string,mixed>> $news
     * @return list<array<string,mixed>>
     */
    private function duelNews(array $news): array
    {
        return array_values(array_filter($news, static fn(array $n): bool => str_starts_with((string)$n['event'], 'saga_duel')));
    }

    /** Duels that end in a draw after two rounds. */
    private function shortDuels(): void
    {
        $this->start(['pvp' => ['max_rounds' => 2] + Rulesets::load('sagatest')['pvp']]);
    }

    public function testTheChallengerWinsAndTakesAShareOfWhatTheOtherHolds(): void
    {
        [$a, $b] = $this->pair();
        $fight = $this->game->duels->challenge($a->id, $b->id);
        $this->assertSame(['duel', 'Brin', $b->id, 'won', 8, 1, 'thicket'], [$fight['kind'], $fight['foe'], $fight['foe_character_id'], $fight['status'],
            $fight['rounds'], $fight['foe_level'], $fight['place']]);
        $this->assertSame(['gold' => 5, 'xp' => 0, 'levels' => 0, 'foe_gold' => 50, 'foe_xp' => 0], $fight['outcome'], 'a tenth of 50 gold is the prize, and the fall costs the rest');
        $this->assertCount(8 + 7, $fight['log'], 'eight blows of the challenger and seven answers');
        $sa = $this->reload($a)->state;
        $sb = $this->reload($b)->state;
        $this->assertSame([55, 21, 10], [$sa->gold, $sa->hp, $sa->budgets['fights']]);
        $this->assertSame([false, 0, 0, 29], [$sb->alive, $sb->gold, $sb->hp, $this->game->ruleset->maxHp($sb)], 'the loser falls with the ruleset\'s costs');
        $this->assertSame($this->game->ruleset->score($sa), $this->reload($a)->score);
        $this->assertSame($this->game->ruleset->score($sb), $this->reload($b)->score);
    }

    public function testTheOtherCharacterFightsWithItsGearAtFullHealth(): void
    {
        [$a, $b] = $this->pair();
        $this->db()->execute("INSERT INTO saga_inventory (character_id, item, slot, quantity) VALUES (:c, 'club', 'hand', 1)", ['c' => $b->id]);
        $this->set($b, ['hp' => 1, 'buffs' => ['ward' => ['rounds' => 5]]]);
        $fight = $this->game->duels->challenge($a->id, $b->id);
        $foeBlows = array_values(array_filter($fight['log'], static fn(array $x): bool => $x['by'] === 'foe'));
        $this->assertSame(3, $foeBlows[0]['damage'], 'strength 5 and the club\'s 2: 5.6 less the 2 that vitality guards');
        $first = $fight['log'][0];
        $this->assertSame([4, 25], [$first['damage'], $first['hp']], 'and 29 hit points, whatever it had left, and no buffs');
        $this->assertSame(29, $fight['foe_max_hp']);
    }

    public function testTheChallengerCanLoseAndIsThenTheOneWhoFalls(): void
    {
        [$a, $b] = $this->pair();
        $this->set($a, ['hp' => 2]);
        $fight = $this->game->duels->challenge($a->id, $b->id);
        $this->assertSame(['lost', 1], [$fight['status'], $fight['rounds']]);
        $this->assertSame(['gold' => 50, 'xp' => 0, 'levels' => 0, 'foe_gold' => 5, 'foe_xp' => 0], $fight['outcome']);
        $sa = $this->reload($a)->state;
        $sb = $this->reload($b)->state;
        $this->assertSame([false, 0, 0], [$sa->alive, $sa->hp, $sa->gold]);
        $this->assertSame([true, 55, 29], [$sb->alive, $sb->gold, $sb->hp], 'the winner is paid, and its health is not touched');
    }

    public function testADuelThatIsNotFinishedIsADrawAndCostsOnlyTheFight(): void
    {
        $this->shortDuels();
        [$a, $b] = $this->pair();
        $fight = $this->game->duels->challenge($a->id, $b->id);
        $this->assertSame(['drawn', 2, []], [$fight['status'], $fight['rounds'], $fight['outcome']]);
        $sa = $this->reload($a)->state;
        $sb = $this->reload($b)->state;
        $this->assertSame([31, 50, 10], [$sa->hp, $sa->gold, $sa->budgets['fights']]);
        $this->assertSame([29, 50, true], [$sb->hp, $sb->gold, $sb->alive], 'the other character is not hurt: the duel is played on saved stats');
    }

    public function testBothSidesHearOfIt(): void
    {
        [$a, $b] = $this->pair();
        $this->game->duels->challenge($a->id, $b->id);
        $public = $this->duelNews($this->game->news->feed($this->round, 20));
        $this->assertSame(['saga_duel_won'], array_column($public, 'event'));
        $this->assertSame(['Ayla', 'Brin'], [$public[0]['params']['name'], $public[0]['params']['other']]);
        $lost = array_values(array_filter($this->game->news->forSubject($this->round, $b->id, 10), static fn(array $n): bool => $n['event'] === 'saga_duel_lost'));
        $this->assertCount(1, $lost);
        $this->assertSame(['Brin', 'Ayla', 50, 0], [$lost[0]['params']['name'], $lost[0]['params']['other'], $lost[0]['params']['gold'], $lost[0]['params']['xp']]);
        $this->assertSame(0, count(array_filter($this->game->news->feed($this->round, 20), static fn(array $n): bool => $n['event'] === 'saga_duel_lost')), 'the loss is private');
    }

    public function testADrawIsToldToBothInPrivate(): void
    {
        $this->shortDuels();
        [$a, $b] = $this->pair();
        $this->game->duels->challenge($a->id, $b->id);
        foreach ([[$a, 'Brin'], [$b, 'Ayla']] as [$c, $other]) {
            $draws = array_values(array_filter($this->game->news->forSubject($this->round, $c->id, 10), static fn(array $n): bool => $n['event'] === 'saga_duel_draw'));
            $this->assertSame([1, $other], [count($draws), $draws[0]['params']['other']]);
        }
        $this->assertSame([], $this->duelNews($this->game->news->feed($this->round, 20)), 'a draw is nobody\'s news');
    }

    public function testTheFightIsInBothLogs(): void
    {
        [$a, $b] = $this->pair();
        $fight = $this->game->duels->challenge($a->id, $b->id);
        $this->assertSame([$fight['fight_id']], array_column($this->game->fighting->recent($a->id), 'fight_id'));
        $this->assertSame([$fight['fight_id']], array_column($this->game->fighting->recent($b->id), 'fight_id'));
        $this->assertSame('Ayla', $this->game->fighting->show($b->id, $fight['fight_id'])['character_name']);
        $this->assertRefused(fn() => $this->game->fighting->show($this->hero('Cade')->id, $fight['fight_id']), 'no_such_fight');
    }

    public function testWhoCanBeChallengedIsBoundByPlaceLevelAndHealth(): void
    {
        [$a, $b] = $this->pair();
        $far = $this->hero('Cade');
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $far->id), 'target_elsewhere');
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $a->id), 'duel_self');
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, 9999), 'no_such_character');
        $this->set($b, ['level' => 4]);
        $e = $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'duel_level_range');
        $this->assertSame(['range' => 2], $e->params);
        $this->set($b, ['level' => 3]);
        $this->assertSame('won', $this->game->duels->challenge($a->id, $b->id)['status'], 'two levels apart is still allowed');
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'target_elsewhere');
    }

    public function testTheLowestLevelThatMayDuelIsTheRulesets(): void
    {
        $this->start(['pvp' => ['min_level' => 2] + Rulesets::load('sagatest')['pvp']]);
        [$a, $b] = $this->pair();
        $e = $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'duel_level_low');
        $this->assertSame(['level' => 2], $e->params);
        $this->set($a, ['level' => 2]);
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'duel_level_low');
        $this->set($b, ['level' => 2]);
        $this->assertSame('won', $this->game->duels->challenge($a->id, $b->id)['status']);
    }

    public function testACharacterThatWasChallengedIsLeftAloneForAWhile(): void
    {
        $this->shortDuels();
        [$a, $b] = $this->pair();
        $c = $this->put($this->hero('Cade'), 'thicket');
        $this->game->duels->challenge($a->id, $b->id);
        $e = $this->assertRefused(fn() => $this->game->duels->challenge($c->id, $b->id), 'target_protected');
        $this->assertSame(['until' => $this->clock->now() + 60], $e->params);
        $this->clock->advance(61);
        $this->assertSame('drawn', $this->game->duels->challenge($c->id, $b->id)['status']);
    }

    public function testAChallengeCostsWhatTheRulesetSaysAndNeedsIt(): void
    {
        [$a, $b] = $this->pair();
        $this->set($a, ['budgets' => ['fights' => 0, 'moves' => 3]]);
        $e = $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'not_enough_budget');
        $this->assertSame(['budget' => 'fights', 'need' => 1, 'have' => 0], $e->params);
        $this->assertTrue($this->reload($b)->state->alive);
        $this->set($a, ['budgets' => ['fights' => 1, 'moves' => 3], 'alive' => false, 'hp' => 0]);
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'fallen');
    }

    public function testDuelsHappenOnlyWhereTheRulesetAllowsThem(): void
    {
        [$a, $b] = $this->pair();
        $this->put($a, 'camp');
        $this->put($b, 'camp');
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'no_duel_here');
        $places = Rulesets::load('sagatest')['places'];
        $places['thicket']['actions'] = ['fight'];
        $this->start(['pvp' => null, 'places' => $places]);
        [$a, $b] = $this->pair();
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'no_duels');
        $this->assertSame([], $this->game->duels->challengers($a, $this->clock->now()));
    }

    public function testNoDuelDuringAFightOrAfterTheRound(): void
    {
        [$a, $b] = $this->pair();
        $this->game->fighting->start($a->id, 'rat');
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'in_fight');
        $this->assertTrue($this->reload($b)->state->alive);
        $this->game->fighting->act($a->id, 'flee');
        $this->endRound();
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $b->id), 'round_closed');
    }

    public function testADuelIsOneTransactionForBothCharacters(): void
    {
        [$a, $b] = $this->pair();
        $this->assertThrows(\RuntimeException::class, function () use ($a, $b): void {
            $this->db()->transaction(function () use ($a, $b): void {
                $this->game->duels->challenge($a->id, $b->id);
                throw new \RuntimeException('a later step failed');
            });
        });
        $this->assertTrue($this->reload($b)->state->alive);
        $this->assertSame([50, 11], [$this->reload($a)->state->gold, $this->reload($a)->state->budgets['fights']]);
        $this->assertSame([], $this->game->fighting->recent($a->id));
        $this->assertSame([], $this->duelNews($this->game->news->feed($this->round, 20)));
    }

    public function testThePlaceListsWhoIsThereAndWhyNot(): void
    {
        [$a, $b] = $this->pair();
        $this->set($this->put($this->hero('Cade'), 'thicket'), ['level' => 5]);
        $this->put($this->hero('Dara'), 'camp');
        $duel = $this->game->scene($this->ownerOf($a))['duel'];
        $this->assertSame(['fights' => 1], $duel['cost']);
        $this->assertSame([['Cade', 5, 'duel_level_range'], ['Brin', 1, null]], array_map(static fn(array $r): array => [$r['name'], $r['level'], $r['why']], $duel['challengers']));
        $this->set($b, ['alive' => false, 'hp' => 0]);
        $this->assertSame(['Cade'], array_column($this->game->scene($this->ownerOf($a))['duel']['challengers'], 'name'), 'the fallen are not listed');
        $this->assertNull($this->game->scene($this->ownerOf($this->put($a, 'camp')))['duel']);
    }
}
