<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GameError;
use RealmForge\Core\ClosedModuleHost;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * A Saga game's storage and its JSON API (docs/API.md): the tables the family's migrations make and what the database itself holds to,
 * and the actions and lists a player's client reaches (create_character, spend_points, move and the rest of what phase 3 added; character, place and the others). Each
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
        foreach (['saga_characters', 'saga_stats', 'saga_budgets', 'saga_days', 'saga_inventory', 'saga_fights'] as $table) {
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

    public function testTheDatabaseHoldsToOneOpenFightAndKeepsTheLogWhenTheFoeGoes(): void
    {
        $a = $this->put($this->hero('Ayla'), 'thicket');
        $b = $this->put($this->hero('Brin', 'scout', 'marsh'), 'thicket');
        $this->game->fighting->start($a->id, 'rat');
        $this->assertThrows(\PDOException::class, fn() => $this->db()->execute(
            "INSERT INTO saga_fights (round_id, kind, character_id, foe, foe_level, status, open, hp_start, foe_hp, foe_max_hp, log, outcome, started_at)
            VALUES (:r, 'monster', :c, 'rat', 1, 'active', 1, 1, 1, 1, '[]', '[]', 0)", ['r' => $this->round, 'c' => $a->id]));
        $this->game->fighting->act($a->id, 'flee');
        $duel = $this->game->duels->challenge($a->id, $b->id);
        $this->db()->execute('DELETE FROM users WHERE user_id = :u', ['u' => $b->userId]);
        $this->assertSame($a->id, $this->game->fightStore->find($duel['fight_id'])['character_id'], 'the winner keeps its record');
        $this->assertSame(null, $this->game->fightStore->find($duel['fight_id'])['foe_character_id']);
        $this->db()->execute("INSERT INTO saga_inventory (character_id, item, slot, quantity) VALUES (:c, 'club', '', 1)", ['c' => $a->id]);
        $this->db()->execute('DELETE FROM users WHERE user_id = :u', ['u' => $a->userId]);
        $this->assertSame([0, 0], [(int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_inventory'), (int)$this->db()->fetchValue('SELECT COUNT(*) FROM saga_fights')]);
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

    public function testTheShopAndTheGearAreActionsToo(): void
    {
        $user = $this->user('a');
        $this->act($user, 'create_character', ['name' => 'Ayla', 'choices' => ['class' => 'fighter', 'folk' => 'hills']]);
        $bought = $this->act($user, 'buy', ['item' => 'club']);
        $this->assertSame([30, 20], [$bought['spent'], $bought['character']['gold']]);
        $this->refused(fn() => $this->act($user, 'buy', []), 'bad_param');
        $this->refused(fn() => $this->act($user, 'buy', ['item' => 'tonic', 'quantity' => 'many']), 'bad_param');
        $this->refused(fn() => $this->act($user, 'buy', ['item' => 'tonic', 'quantity' => 3]), 'not_enough_gold');
        $this->assertSame('hand', $this->act($user, 'equip', ['item' => 'club'])['slot']);
        $this->assertSame(['hand' => 'club'], $this->game->apiState($user)['character']['equipment']);
        $this->assertSame(['strength' => 2], $this->game->apiState($user)['character']['gear']);
        $inventory = $this->game->apiLists()['inventory']($user, []);
        $this->assertSame(['club'], array_column($inventory['worn'], 'item'));
        $this->assertSame('club', $this->act($user, 'unequip', ['slot' => 'hand'])['item']);
        $sold = $this->act($user, 'sell', ['item' => 'club', 'quantity' => 1]);
        $this->assertSame([12, 32], [$sold['earned'], $sold['character']['gold']]);
        $put = $this->act($user, 'deposit', ['amount' => 12]);
        $this->assertSame([12, 20], [$put['bank'], $put['gold']]);
        $taken = $this->act($user, 'withdraw', ['amount' => 12]);
        $this->assertSame([0, 32], [$taken['bank'], $taken['gold']]);
        $this->refused(fn() => $this->act($user, 'withdraw', ['amount' => 1]), 'not_enough_bank');
        $this->refused(fn() => $this->act($user, 'use_item', ['item' => 'tonic']), 'not_carried');
    }

    public function testFightsAreActionsAndReadsToo(): void
    {
        $user = $this->user('a');
        $other = $this->user('b');
        $this->act($user, 'create_character', ['name' => 'Ayla', 'choices' => ['class' => 'fighter', 'folk' => 'hills']]);
        $this->act($other, 'create_character', ['name' => 'Brin', 'choices' => ['class' => 'scout', 'folk' => 'marsh']]);
        $this->act($user, 'move', ['to' => 'thicket']);
        $this->act($other, 'move', ['to' => 'thicket']);
        $lists = $this->game->apiLists();
        $this->assertSame(['fight' => null], $lists['fight']($user, []));
        $this->refused(fn() => $this->act($user, 'attack', []), 'no_fight');
        $started = $this->act($user, 'fight', ['monster' => 'rat']);
        $this->assertSame(['active', 'rat'], [$started['fight']['status'], $started['fight']['foe']]);
        $this->assertSame($started['fight']['fight_id'], $lists['fight']($user, [])['fight']['fight_id']);
        $this->refused(fn() => $this->act($user, 'pvp', ['target' => $this->game->characterOf($other)->id]), 'in_fight');
        $round = $this->act($user, 'attack', []);
        $this->assertSame([null, 3, 34], [$round['ended'], $round['fight']['foe_hp'], $round['character']['hp']]);
        $this->assertSame('won', $this->act($user, 'attack', [])['ended']);
        $this->act($user, 'fight', ['monster' => 'rat']);
        $this->assertSame('fled', $this->act($user, 'flee', [])['ended']);
        $duel = $this->act($user, 'pvp', ['target' => $this->game->characterOf($other)->id]);
        $this->assertSame(['duel', 'won'], [$duel['fight']['kind'], $duel['fight']['status']]);
        $this->refused(fn() => $this->act($user, 'pvp', []), 'bad_param');
        $list = $lists['fights']($user, [])['fights'];
        $this->assertSame(['duel', 'monster', 'monster'], array_column($list, 'kind'), 'newest first');
        $shown = $lists['fights/{id}']($user, [], (string)$duel['fight']['fight_id'])['fight'];
        $this->assertSame($duel['fight']['fight_id'], $shown['fight_id']);
        $this->assertTrue($shown['log'] !== []);
        $this->assertSame($shown['fight_id'], $lists['fights/{id}']($other, [], (string)$duel['fight']['fight_id'])['fight']['fight_id'], 'the other side reads it too');
        $this->refused(fn() => $lists['fights/{id}']($user, [], 'abc'), 'no_such_fight');
        $this->refused(fn() => $lists['fights/{id}']($user, [], '99999'), 'no_such_fight');
        $third = $this->user('c');
        $this->act($third, 'create_character', ['name' => 'Cade', 'choices' => ['class' => 'scout', 'folk' => 'hills']]);
        $this->refused(fn() => $lists['fights/{id}']($third, [], (string)$duel['fight']['fight_id']), 'no_such_fight');
        $scene = $lists['place']($user, []);
        $this->assertSame(['thicket', 'rat'], [$scene['here']['place'], $scene['fight']['monsters'][0]['monster']]);
        $this->assertSame([], $scene['duel']['challengers'], 'the fallen are not offered');
    }

    public function testTheListsAreTheCallersOwnCharacterAndPlace(): void
    {
        $user = $this->user('a');
        $lists = $this->game->apiLists();
        $this->assertSame(['character', 'place', 'inventory', 'fight', 'fights', 'fights/{id}'], array_keys($lists));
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
