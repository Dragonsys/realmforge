<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Rulesets;
use RealmForge\Saga\Game;
use RealmForge\Saga\StoredCharacter;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * Brackenmoor, the Saga demo, played through the services (docs/SAGA_PLAN.md, phase 3): a character can buy and wear gear at the
 * hamlet, use a remedy, meet monsters on the tracks and duel on them, and the numbers in its config.php make a game worth playing:
 * a first-level character beats a bog rat nearly every time and has a real fight against a gaunt hound.
 */
final class SagaBrackenmoorTest extends SagaGameCase
{
    protected const RULESET = 'brackenmoor';

    /** The demo is played with dice that are really random, from a seed so that a failure can be repeated. */
    protected function start(array $changes = []): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->game = new Game($this->db(), $this->ruleset(Rulesets::load('brackenmoor')), static::$config, $this->clock, new SeededRandom(2024));
        $this->round = $this->game->rounds->start('Round 1', 10);
    }

    /** A moorguard from the hamlet: might 7, cunning 4, grit 4 (34 hit points), 40 gold and 11 fights. */
    private function moorguard(string $name): StoredCharacter
    {
        $made = $this->game->characters->create($this->round, $this->user('p'), $name, ['class' => 'moorguard', 'kin' => 'townborn']);
        return $this->game->store->find($made['character_id']) ?? throw new \LogicException('the character was just made');
    }

    /** Fight a monster to the end with the strike button only: how it ended. */
    private function fightOut(int $id, string $monster): string
    {
        $this->game->fighting->start($id, $monster);
        do {
            $round = $this->game->fighting->act($id, 'attack');
        } while ($round['ended'] === null);
        return $round['ended'];
    }

    /**
     * Forty fights against a monster for a fresh moorguard with nothing but its own two hands, each from full health.
     * @return array{won:int, hp_lost:float} how many it won and how many hit points a fight cost it on average
     */
    private function forty(string $monster): array
    {
        $c = $this->put($this->moorguard('Ayla'), 'reed_track');
        $won = 0;
        $lost = 0;
        for ($i = 0; $i < 40; $i++) {
            $this->set($c, ['hp' => 34, 'alive' => true, 'gold' => 40, 'xp' => 0, 'level' => 1, 'budgets' => ['fights' => 5, 'moves' => 20]]);
            $won += $this->fightOut($c->id, $monster) === 'won' ? 1 : 0;
            $lost += 34 - $this->reload($c)->state->hp;
        }
        return ['won' => $won, 'hp_lost' => $lost / 40];
    }

    public function testACharacterBuysGearWearsItAndUsesARemedy(): void
    {
        $c = $this->moorguard('Ayla');
        $this->assertSame([40, 7, 34, 11], [$c->state->gold, $c->state->stats['might'], $this->game->ruleset->maxHp($c->state), $c->state->budgets['fights']]);
        $this->game->economy->buy($c->id, 'ash_cudgel');
        $this->game->economy->buy($c->id, 'moss_poultice');
        $this->game->inventory->equip($c->id, 'ash_cudgel');
        $s = $this->reload($c)->state;
        $this->assertSame([7, 8], [$s->gold, $this->game->ruleset->combatant($s)->stats['might']]);
        $this->set($c, ['hp' => 10]);
        $used = $this->game->inventory->use($c->id, 'moss_poultice');
        $this->assertSame([15, 25, 'mended'], [$used['healed'], $used['hp'], $used['buff']]);
        $this->assertSame(['mended' => ['rounds' => 6]], $this->reload($c)->state->buffs);
    }

    public function testABogRatIsNoMatchForAFirstLevelCharacter(): void
    {
        $rat = $this->forty('bog_rat');
        $this->assertTrue($rat['won'] >= 38, 'a bog rat is the first thing to fight');
        $this->assertTrue($rat['hp_lost'] < 4, 'and hardly costs anything');
    }

    public function testAGauntHoundIsARealFightForAFirstLevelCharacter(): void
    {
        $hound = $this->forty('gaunt_hound');
        $this->assertTrue($hound['won'] >= 30, 'a first-level character can beat one');
        $this->assertTrue($hound['hp_lost'] >= 8 && $hound['hp_lost'] <= 26, 'but it costs a good part of its 34 hit points: ' . $hound['hp_lost']);
    }

    public function testTwoCharactersCanDuelOnTheTrack(): void
    {
        $a = $this->set($this->put($this->moorguard('Ayla'), 'reed_track'), ['level' => 2]);
        $b = $this->set($this->put($this->moorguard('Bram'), 'reed_track'), ['level' => 2]);
        $duel = $this->game->duels->challenge($a->id, $b->id);
        $this->assertTrue(in_array($duel['status'], ['won', 'lost', 'drawn'], true));
        $this->assertSame(1, $this->reload($a)->state->budgets['duels'], 'one of the two duels of the day is used');
        $this->assertSame(['reed_track', 'heathrise'], array_keys(array_filter($this->game->ruleset->places(), static fn(array $p): bool => in_array('pvp', $p['actions'], true))));
        $this->assertRefused(fn() => $this->game->duels->challenge($a->id, $this->moorguard('Cade')->id), 'target_elsewhere');
    }
}
