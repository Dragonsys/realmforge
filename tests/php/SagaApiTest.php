<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GameError;
use RealmForge\Core\ClosedModuleHost;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * A Saga game's storage and its JSON API (docs/API.md): the tables the family's migrations make and what the database itself holds to,
 * and the three actions and two lists a player's client reaches (create_character, spend_points and move; character and place). Each
 * action is one service call, so it is one transaction and has the services' own refusals.
 */
final class SagaApiTest extends SagaGameCase
{
    /** @param array<string,mixed> $params */
    private function act(int $user, string $action, array $params): mixed
    {
        return ($this->game->apiActions()[$action]['run'])($user, $params);
    }

    private function refused(callable $do, string $key): GameError
    {
        $e = $this->assertThrows(GameError::class, $do);
        $this->assertSame($key, $e->key);
        return $e;
    }

    // ------------------------------------------------------------------ the tables

    public function testTheFamilysMigrationsMakeTheCharacterTables(): void
    {
        foreach (['saga_characters', 'saga_stats', 'saga_budgets', 'saga_days'] as $table) {
            $this->assertSame($table, $this->db()->fetchValue("SHOW TABLES LIKE '$table'"));
        }
        $this->assertSame('ruleset', $this->db()->fetchValue("SHOW COLUMNS FROM rounds LIKE 'ruleset'") === null ? '' : 'ruleset', 'the core tables are there too');
    }

    public function testTheDatabaseHoldsToOneCharacterAndOneNamePerRound(): void
    {
        $a = $this->hero('Ayla');
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute(
            "INSERT INTO saga_characters (round_id, user_id, name, hp, place, created_at) VALUES (:r, :u, 'Other', 1, 'camp', 0)", ['r' => $this->round, 'u' => $a->userId]));
        $other = $this->user('x');
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute(
            "INSERT INTO saga_characters (round_id, user_id, name, hp, place, created_at) VALUES (:r, :u, 'Ayla', 1, 'camp', 0)", ['r' => $this->round, 'u' => $other]));
    }

    public function testACharacterIsStoredWithItsStatsBudgetsAndDay(): void
    {
        $c = $this->hero();
        $this->assertSame(3, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_stats WHERE character_id = :c', ['c' => $c->id]));
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_budgets WHERE character_id = :c', ['c' => $c->id]));
        $this->game->days->clock();
        $this->clock->set(self::at(1, 4, 1));
        $this->game->days->run();
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_days WHERE character_id = :c', ['c' => $c->id]));
        $this->game->days->run();
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_days'), 'one row of notes for the last day, not one for every day');
    }

    public function testEverythingOfACharacterGoesWithItsRoundAndItsPlayer(): void
    {
        $a = $this->hero('Ayla');
        $this->hero('Bram');
        $this->db()->execute('DELETE FROM users WHERE user_id = :u', ['u' => $a->userId]);
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_characters'));
        $this->assertSame(3, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_stats'), 'the stats of the one that went went too');
        $this->db()->execute('DELETE FROM rounds');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_characters'));
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_budgets'));
    }

    // ------------------------------------------------------------------ the API

    public function testTheStateShowsNothingBeforeACharacterAndTheCharacterAfter(): void
    {
        $user = $this->user('a');
        $state = $this->game->apiState($user);
        $this->assertSame($this->round, $state['round']['round_id']);
        $this->assertTrue($state['open']);
        $this->assertTrue($state['character'] === null);
        $made = $this->act($user, 'create_character', ['name' => 'Ayla', 'choices' => ['class' => 'fighter', 'folk' => 'hills']]);
        $this->assertSame('Ayla', $made['name']);
        $c = $this->game->apiState($user)['character'];
        $this->assertSame('Ayla', $c['name']);
        $this->assertSame([1, 35, 35, 50], [$c['level'], $c['hp'], $c['max_hp'], $c['gold']]);
        $this->assertSame(['value' => 7, 'max' => 50], $c['stats']['strength']);
        $this->assertSame(['left' => 20, 'carry' => true, 'max' => 40], $c['budgets']['moves']);
        $this->assertSame(100, $c['xp_next']);
        $this->assertSame(1, $c['rank']);
        $this->assertSame('camp', $c['here']['place']);
        $this->assertTrue($c['last_day'] === null);
        $this->assertSame(self::at(1, 4), $c['next_day_at']);
        $this->assertSame('saga_created', $c['news'][0]['event']);
        $this->assertFalse($c['top_level']);
    }

    public function testTheActionsAreTheServicesWithTheirParametersChecked(): void
    {
        $user = $this->user('a');
        $this->refused(fn() => $this->act($user, 'create_character', ['name' => 'Ayla']), 'bad_choice');
        $this->refused(fn() => $this->act($user, 'create_character', ['name' => 'Ayla', 'choices' => 'fighter']), 'bad_param');
        $this->refused(fn() => $this->act($user, 'create_character', ['name' => 'Ayla', 'choices' => ['class' => 'fighter']]), 'bad_choice');
        $this->refused(fn() => $this->act($user, 'move', ['to' => 'thicket']), 'no_character');
        $this->act($user, 'create_character', ['name' => 'Ayla', 'choices' => ['class' => 'fighter', 'folk' => 'hills']]);
        $this->refused(fn() => $this->act($user, 'move', []), 'bad_param');
        $this->refused(fn() => $this->act($user, 'move', ['to' => 'barrow']), 'no_path');
        $moved = $this->act($user, 'move', ['to' => 'thicket']);
        $this->assertSame('thicket', $moved['place']);
        $this->assertSame(['moves' => 1], $moved['spent']);
        $this->assertSame('thicket', $moved['here']['place']);
        $this->refused(fn() => $this->act($user, 'spend_points', ['points' => ['strength' => 1]]), 'not_enough_points');
        $id = $this->game->characterOf($user)->id;
        $this->game->characters->award($id, 100);
        $spent = $this->act($user, 'spend_points', ['points' => ['strength' => 2]]);
        $this->assertSame(9, $spent['character']['stats']['strength']['value']);
        $this->assertSame(0, $spent['character']['points']);
    }

    public function testTheListsAreTheCallersOwnCharacterAndPlace(): void
    {
        $user = $this->user('a');
        $lists = $this->game->apiLists();
        $this->assertSame(['character', 'place'], array_keys($lists));
        $this->refused(fn() => $lists['character']($user, []), 'no_character');
        $this->act($user, 'create_character', ['name' => 'Ayla', 'choices' => ['class' => 'scout', 'folk' => 'marsh']]);
        $this->assertSame('Ayla', $lists['character']($user, [])['character']['name']);
        $this->assertSame('camp', $lists['place']($user, [])['here']['place']);
        $this->hero('Other');
        $this->assertSame('Ayla', $lists['character']($user, [])['character']['name'], 'it is found from the account, never from a parameter');
    }

    public function testNoGameModulesRunInASagaGameYet(): void
    {
        $host = $this->game->moduleHost('anything');
        $this->assertTrue($host instanceof ClosedModuleHost);
        $this->assertSame([], $this->game->fallen($this->round));
        $this->assertTrue($this->game->map() === null);
        $this->assertTrue($this->game->computers() === null);
        $this->assertSame(['land', 'population', 'networth', 'title_points'], $this->game->rankingsHide());
        $nav = $this->game->navigation();
        $this->assertTrue(in_array('empire', $nav['hide'], true));
        $this->assertSame(['character', 'place'], array_slice(array_column($nav['links'], 'key'), 0, 2));
        $this->assertSame('/character', $this->game->paths()->url('/empire'), 'the core\'s own links to /empire land on the character');
    }
}
