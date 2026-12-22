<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameListing;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\Settings;

/**
 * The game list's settings (docs/GAME_LIST.md, #72) in the process: the defaults (off, the player count shown, the default
 * list), what a form may save and what it may not, how the choices are stored, and that the Settings reset leaves them alone.
 * The address rules and the game's own address need no database. Needs the test database server (see DbTestCase).
 */
final class GameListSettingsTest extends DbTestCase
{
    private function settings(?Clock $clock = null): GameListSettings
    {
        return new GameListSettings($this->db(), $clock ?? new Clock(1_800_000_000));
    }

    public function testTheDefaultsAreOffWithBothCountsShownAndTheDefaultList(): void
    {
        $this->db()->execute('DELETE FROM settings WHERE name = :n', ['n' => GameListSettings::NAME]);
        $s = $this->settings();
        $this->assertSame(['enabled' => false, 'description' => '', 'show_players' => true, 'show_active_players' => true,
            'address' => 'https://games.dragonsys.org'], $s->get());
        $this->assertFalse($s->listed());
        $this->assertNull($s->footerUrl());
        $this->assertNull($s->updatedAt());
    }

    public function testASavedFormIsStoredAndNormalised(): void
    {
        $s = $this->settings();
        $problems = $s->save(['enabled' => '1', 'description' => "  Line one\r\nLine two \r\n", 'show_players' => '1',
            'show_active_players' => '1', 'address' => 'https://lists.example.org/']);
        $this->assertSame([], $problems);
        $this->assertSame(['enabled' => true, 'description' => "Line one\nLine two", 'show_players' => true,
            'show_active_players' => true, 'address' => 'https://lists.example.org'], $s->get(), 'trimmed, one kind of line break, no closing slash');
        $this->assertTrue($s->listed());
        $this->assertSame('https://lists.example.org/realmforge', $s->footerUrl());
        $this->assertSame(1_800_000_000, $s->updatedAt());

        // unticked boxes are off; an empty address is the default list; off needs no description
        $this->assertSame([], $s->save(['description' => '', 'address' => '']));
        $this->assertSame(['enabled' => false, 'description' => '', 'show_players' => false,
            'show_active_players' => false, 'address' => 'https://games.dragonsys.org'], $s->get());
        $this->assertNull($s->footerUrl());

        // 500 characters are fine, the whole text kept
        $long = str_repeat('é', 500);
        $this->assertSame([], $s->save(['enabled' => '1', 'description' => $long]));
        $this->assertSame($long, $s->get()['description']);
    }

    public function testABadFormStoresNothing(): void
    {
        $s = $this->settings();
        $s->save(['enabled' => '1', 'description' => 'Kept', 'show_players' => '1']);
        $before = $s->get();

        $this->assertSame(['description' => 'is needed while the game is listed (1 to 500 characters)'],
            $s->save(['enabled' => '1', 'description' => "  \n "]), 'listed with no description');
        $this->assertSame(['description' => 'must be at most 500 characters'], $s->save(['enabled' => '1', 'description' => str_repeat('a', 501)]));
        $this->assertSame(['description' => 'must be at most 500 characters'], $s->save(['description' => str_repeat('é', 501)]), 'characters, not bytes');
        $this->assertSame(['description' => 'must be plain text: no control characters'], $s->save(['description' => "a\x07b"]));
        $this->assertSame(['description' => 'must be plain text: no control characters'], $s->save(['description' => "tab\there"]));
        $this->assertSame(['description' => 'must be plain text: no control characters'], $s->save(['description' => "bad \xC3\x28 bytes"]));
        foreach (['http://games.dragonsys.org', 'games.dragonsys.org', 'https://games.dragonsys.org/list', 'https://games.dragonsys.org?x=1',
            'https://games.dragonsys.org#top', 'https://user:pw@games.dragonsys.org', 'https://', 'ftp://games.dragonsys.org',
            'https://games dragonsys.org', 'javascript:alert(1)', 'https://' . str_repeat('a', 260) . '.org'] as $bad) {
            $got = $s->save(['description' => 'x', 'address' => $bad]);
            $this->assertSame(['address'], array_keys($got), "refused: $bad");
        }
        $both = $s->save(['enabled' => '1', 'description' => '', 'address' => 'nope']);
        $this->assertSame(['description', 'address'], array_keys($both));
        $this->assertSame($before, $s->get(), 'nothing was stored');
    }

    public function testEachCountHasItsOwnSwitch(): void
    {
        $s = $this->settings();
        foreach ([[true, true], [true, false], [false, true], [false, false]] as [$players, $active]) {
            $this->assertSame([], $s->save(['enabled' => '1', 'description' => 'D'] + ($players ? ['show_players' => '1'] : [])
                + ($active ? ['show_active_players' => '1'] : [])));
            $got = $s->get();
            $this->assertSame($players, $got['show_players'], 'the player count switch');
            $this->assertSame($active, $got['show_active_players'], 'the active player count switch');
        }
    }

    public function testASettingStoredBeforeTheTwoSwitchesCarriesOverToBoth(): void
    {
        $store = function (string $json): void {
            $this->db()->execute('INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, 5) ON DUPLICATE KEY UPDATE value = :v2, updated_at = 5',
                ['n' => GameListSettings::NAME, 'v' => $json, 'v2' => $json]);
        };
        $old = '{"enabled":true,"description":"D","show_players":%s,"address":"https://lists.example.org"}';
        $store(sprintf($old, 'true'));
        $got = $this->settings()->get();
        $this->assertTrue($got['show_players'] && $got['show_active_players'], 'the old switch on: both counts on');
        $store(sprintf($old, 'false'));
        $got = $this->settings()->get();
        $this->assertFalse($got['show_players'] || $got['show_active_players'], 'the old switch off: both counts off');
        $this->assertTrue($this->settings()->listed(), 'nothing else changed');
        $this->assertSame('https://lists.example.org', $got['address']);

        // a setting with both keys keeps each as stored (the old key then means the player count alone)
        $store('{"enabled":true,"description":"D","show_players":false,"show_active_players":true,"address":"https://lists.example.org"}');
        $got = $this->settings()->get();
        $this->assertFalse($got['show_players']);
        $this->assertTrue($got['show_active_players']);

        // and what is saved keeps the old key, so an older engine reads the player count's switch
        $this->settings()->save(['enabled' => '1', 'description' => 'D', 'show_active_players' => '1']);
        $stored = json_decode((string)$this->db()->fetchValue('SELECT value FROM settings WHERE name = :n', ['n' => GameListSettings::NAME]), true);
        $this->assertSame(false, $stored['show_players']);
        $this->assertSame(true, $stored['show_active_players']);
    }

    public function testTheAddressRules(): void
    {
        foreach (['https://games.dragonsys.org', 'https://games.dragonsys.org/', 'https://list.example.org:8443', 'https://127.0.0.1:8080/'] as $good) {
            $this->assertNull(GameListSettings::addressProblem($good), "allowed: $good");
        }
        $this->assertSame('https://games.dragonsys.org', GameListSettings::normalizeAddress('https://games.dragonsys.org/'));
        $this->assertContains('https://', (string)GameListSettings::addressProblem('http://x.org'));
    }

    public function testAPlainHttpListIsAllowedOnlyOnThisComputer(): void
    {
        foreach (['http://127.0.0.1:8080', 'http://localhost', 'http://localhost:3000/', 'http://lists.localhost', 'http://games.test', 'http://127.1.2.3'] as $local) {
            $this->assertNull(GameListSettings::addressProblem($local, true), "a local list: $local");
            $this->assertContains('https://', (string)GameListSettings::addressProblem($local), "the game's own address stays https: $local");
        }
        foreach (['http://games.dragonsys.org', 'http://192.168.1.5:8080', 'http://127.0.0.1.example.org', 'http://localhost.example.org', 'http://[::1]:8080',
            'http://user@localhost', 'http://localhost/list', 'http://localhost?x=1'] as $other) {
            $this->assertContains('https://', (string)GameListSettings::addressProblem($other, true), "refused: $other");
        }
        $s = $this->settings();
        $this->assertSame([], $s->save(['enabled' => '1', 'description' => 'Local', 'address' => 'http://127.0.0.1:8080/']));
        $this->assertSame('http://127.0.0.1:8080', $s->get()['address']);
        $this->assertSame('http://127.0.0.1:8080/realmforge', $s->footerUrl());
        $this->assertSame(['address'], array_keys($s->save(['description' => 'x', 'address' => 'http://games.dragonsys.org'])));
        $this->assertSame('http://127.0.0.1:8080', $s->get()['address'], 'nothing was stored');
    }

    public function testAStoredValueThatIsNotWholeReadsAsTheDefaults(): void
    {
        $this->db()->execute('INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, 5) ON DUPLICATE KEY UPDATE value = :v2, updated_at = 5',
            ['n' => GameListSettings::NAME, 'v' => '{"enabled":"yes","description":7,"address":"http://nope"}',
                'v2' => '{"enabled":"yes","description":7,"address":"http://nope"}']);
        $this->assertSame(['enabled' => false, 'description' => '', 'show_players' => true, 'show_active_players' => true,
            'address' => 'https://games.dragonsys.org'], $this->settings()->get());
        $this->db()->execute('UPDATE settings SET value = :v WHERE name = :n', ['n' => GameListSettings::NAME, 'v' => 'not json']);
        $this->assertFalse($this->settings()->listed());
    }

    public function testResettingTheSettingsKeepsTheListing(): void
    {
        $s = $this->settings();
        $s->save(['enabled' => '1', 'description' => 'Still here']);
        (new Settings($this->db(), new Clock(1_800_000_000)))->reset();
        $this->assertTrue($s->listed(), 'the opt-in is not a config key');
    }

    public function testTheGamesOwnAddress(): void
    {
        $https = ['HTTP_HOST' => 'Rf.Dragonroost.org', 'HTTPS' => 'on'];
        $this->assertSame('https://rf.dragonroost.org', GameListing::baseUrl(['app' => ['url' => '']], $https), 'lower case, no closing slash');
        $this->assertSame('https://rf.dragonroost.org', GameListing::baseUrl([], ['HTTP_HOST' => 'rf.dragonroost.org', 'HTTP_X_FORWARDED_PROTO' => 'https']));
        $this->assertSame('http://127.0.0.1:8080', GameListing::baseUrl([], ['HTTP_HOST' => '127.0.0.1:8080', 'HTTPS' => 'off']));
        $this->assertSame('https://play.example.org', GameListing::baseUrl(['app' => ['url' => 'https://play.example.org/']], $https), 'the setting wins');
        $this->assertNull(GameListing::baseUrl(['app' => ['url' => 'http://play.example.org']], $https), 'a bad setting is not guessed around');
        foreach (['', 'bad host', 'a.org/x', 'a.org?x', "a.org\r\nX: y", '-a.org', 'a.org:99999999', '[::1]'] as $host) {
            $this->assertNull(GameListing::baseUrl([], ['HTTP_HOST' => $host, 'HTTPS' => 'on']), "not a host: $host");
        }
        $this->assertNull(GameListing::baseUrl([], []));
    }

    public function testTheJoinAndLeaveLinksEncodeTheGameAddress(): void
    {
        $this->assertSame('https://games.dragonsys.org/join?url=https%3A%2F%2Frf.dragonroost.org',
            GameListing::link('https://games.dragonsys.org', 'join', 'https://rf.dragonroost.org'));
        $this->assertSame('https://l.example.org:8443/leave?url=https%3A%2F%2Fa.org%3A8443%26x%3D1',
            GameListing::link('https://l.example.org:8443', 'leave', 'https://a.org:8443&x=1'));
    }
}
