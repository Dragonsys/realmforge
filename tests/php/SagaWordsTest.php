<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Lang;
use RealmForge\Saga\FightStory;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * The words of a Saga game: every refusal the family can give, every notice and every news line has its text, every key a page or
 * a service names is in the language file, and a fight reads right from the side of either fighter.
 */
final class SagaWordsTest extends SagaGameCase
{
    /** @return list<string> every file of the Saga family's code, controllers and pages */
    private static function sources(): array
    {
        $root = dirname(__DIR__, 2);
        return array_merge(glob("$root/src/Saga/*.php") ?: [], glob("$root/src/Controllers/Saga*.php") ?: [], glob("$root/src/Views/saga/*.php") ?: []);
    }

    public function testEveryRefusalTheFamilyGivesHasItsText(): void
    {
        $lang = new Lang('sagatest');
        $keys = [];
        foreach (self::sources() as $file) {
            preg_match_all("/new GameError\\('([a-z_]+)'/", (string)file_get_contents($file), $found);
            array_push($keys, ...$found[1]);
        }
        // the ones a service picks between at run time
        array_push($keys, 'item_worn', 'not_carried', 'not_enough_gold', 'not_enough_bank', 'place_dead_only', 'place_living_only');
        $keys = array_unique($keys);
        $this->assertTrue(count($keys) > 40);
        foreach ($keys as $key) {
            $this->assertTrue($lang->has("error.$key"), "error.$key has a text");
        }
    }

    public function testEveryKeyAPageOrServiceNamesIsInTheLanguageFile(): void
    {
        $lang = new Lang('sagatest');
        $seen = 0;
        foreach (self::sources() as $file) {
            preg_match_all("/'((?:saga|fight|news|page)\\.[a-z_]+)'/", (string)file_get_contents($file), $found);
            foreach ($found[1] as $key) {
                if (str_ends_with($key, '_') || $key === 'news.' || str_starts_with($key, 'saga.done.')) {
                    continue;
                }
                $seen++;
                $this->assertTrue($lang->has($key) || $lang->has('page.' . substr($key, 5)), "$key has a text");
            }
        }
        $this->assertTrue($seen > 60);
        foreach (['why_fallen', 'why_not_enough_budget', 'why_item_level', 'why_not_enough_gold', 'why_too_many_of_item', 'why_pack_full', 'why_duel_self',
            'why_target_elsewhere', 'why_duel_level_low', 'why_duel_level_range', 'why_target_protected'] as $why) {
            $this->assertTrue($lang->has("saga.$why"), "saga.$why has a text");
        }
    }

    public function testEveryActionHasTheNoticeOfItsSuccess(): void
    {
        $lang = new Lang('sagatest');
        $done = ['create_character', 'spend_points', 'move', 'buy', 'sell', 'deposit', 'withdraw', 'equip', 'unequip', 'use_item', 'fight', 'attack',
            'attack_won', 'attack_lost', 'flee_away', 'flee_failed', 'duel_won', 'duel_lost', 'duel_drawn'];
        foreach (array_keys($this->game->apiActions()) as $action) {
            $this->assertTrue(in_array($action, $done, true) || $action === 'flee' || $action === 'pvp', "the notice of $action is checked");
        }
        foreach ($done as $key) {
            $this->assertTrue($lang->has("saga.done.$key"), "saga.done.$key has a text");
        }
        foreach (['saga_created', 'saga_level', 'saga_fell', 'saga_slain', 'saga_duel_won', 'saga_duel_lost', 'saga_duel_draw'] as $event) {
            $this->assertTrue($lang->has("news.$event"), "news.$event has a text");
        }
        $this->assertSame('You buy Club for 30 gold.', $lang->t('saga.done.buy', ['item' => 'club', 'spent' => 30]));
    }

    public function testAFightIsToldFromEachSide(): void
    {
        $lang = new Lang('sagatest');
        $fight = ['kind' => 'duel', 'foe' => 'Brin', 'character_name' => 'Ayla', 'status' => 'won', 'foe_level' => 1,
            'outcome' => ['gold' => 5, 'xp' => 3, 'levels' => 1, 'foe_gold' => 50, 'foe_xp' => 7],
            'log' => [['round' => 1, 'by' => 'hero', 'kind' => 'attack', 'hit' => true, 'damage' => 4, 'hp' => 25],
                ['round' => 1, 'by' => 'foe', 'kind' => 'attack', 'hit' => false, 'damage' => 0, 'hp' => 35],
                ['round' => 2, 'by' => 'hero', 'kind' => 'regen', 'hit' => true, 'damage' => 2, 'hp' => 37],
                ['round' => 2, 'by' => 'foe', 'kind' => 'flee', 'hit' => false, 'damage' => 0, 'hp' => 5]]];
        $mine = array_column(FightStory::tell($lang, $fight, false), 'text');
        $this->assertSame(['You hit Brin for 4.', 'Brin swings at you and misses.', 'You recover 2 health.', 'Brin tries to run and cannot.'], $mine);
        $theirs = array_column(FightStory::tell($lang, $fight, true), 'text');
        $this->assertSame(['Ayla hits you for 4.', 'You swing at Ayla and miss.', 'Ayla recovers 2 health.', 'You try to run, but there is no getting away.'], $theirs);
        $this->assertSame(['You hit Brin for 4.', 'Brin swings at you and misses.'], array_column(FightStory::tell($lang, $fight, false, 1), 'text'), 'one round');
        $this->assertSame('It brought 3 experience and 5 gold. That brought you up a level.', FightStory::outcome($lang, $fight, false));
        $this->assertSame('It cost 7 experience and 50 gold.', FightStory::outcome($lang, $fight, true));
        $this->assertSame('It cost 5 experience and 9 gold.', FightStory::outcome($lang, ['status' => 'lost', 'outcome' => ['gold' => 9, 'xp' => 5]] + $fight, false));
        $this->assertSame('Neither of you could finish it, so nothing changed hands.', FightStory::outcome($lang, ['status' => 'drawn'] + $fight, true));
        $this->assertSame('You got away with nothing gained and nothing lost.', FightStory::outcome($lang, ['status' => 'fled'] + $fight, false));
    }

    public function testAMonsterIsNamedByTheRulesetsWords(): void
    {
        $lang = new Lang('brackenmoor');
        $fight = ['kind' => 'monster', 'foe' => 'bog_rat', 'character_name' => 'Ayla', 'log' => [
            ['round' => 1, 'by' => 'hero', 'kind' => 'attack', 'hit' => true, 'damage' => 5, 'hp' => 5],
            ['round' => 1, 'by' => 'foe', 'kind' => 'attack', 'hit' => true, 'damage' => 1, 'hp' => 34]]];
        $this->assertSame(['You hit the bog rat for 5.', 'The bog rat hits you for 1.'], array_column(FightStory::tell($lang, $fight, false), 'text'));
    }
}
