<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Rulesets;
use RealmForge\Saga\Game;
use RealmForge\Saga\SagaFamily;
use RealmForge\Services\Migrator;

require_once __DIR__ . '/CombatTest.php';

/**
 * A Saga game over HTTP, on a server running the `sagatest` ruleset (docs/SAGA_PLAN.md): the core's pages answer for a game of
 * another family, a player makes a character on the character page, reads its sheet, spends the points of a level, and walks between
 * the places, and every form's refusal is shown in the notice. Needs the test database server.
 */
final class SagaPagesTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static ?Database $db = null;
    private static string $localConfig = '';
    private static int $round = 0;
    private static ?Game $game = null;

    public function skipReason(): ?string
    {
        return self::$skip;
    }

    public static function setUpBeforeClass(): void
    {
        self::$skip = null;
        $name = DbTestCase::createDatabase();
        if (is_array($name)) {
            self::$skip = $name['skip'];
            return;
        }
        self::$dbName = $name;
        $settings = DbTestCase::serverSettings() + ['database' => $name];
        $config = Config::load();
        $config['database'] = $settings + ['configured' => true];
        self::$db = new Database($config);
        $result = (new Migrator(self::$db, 'sagatest'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_sagapage_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'sagatest'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
        ]));
        self::$game = new Game(self::$db, SagaFamily::playable(Rulesets::load('sagatest')) ?? throw new \LogicException('sagatest is a game'), $config, new Clock(), new FixedRandom());
        self::$round = self::$game->rounds->start('Round 1', 10);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$dbName !== null) {
            DbTestCase::dropDatabase(self::$dbName);
            self::$dbName = null;
        }
        @unlink(self::$localConfig);
    }

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig, 'REALMFORGE_RULESET' => 'sagatest']);
        $s->start();
        return $s;
    }

    private function signUp(HttpServer $http, string $name): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/signup')['body']);
        $posted = $http->request('POST', '/signup', ['csrf_token' => $csrf, 'username' => $name, 'email' => "$name@example.test",
            'password' => 'password-123', 'password_confirm' => 'password-123']);
        $this->assertSame(303, $posted['status'], 'signing up redirects');
    }

    /**
     * Post a form of the game from the page that has its token, and read the page it sends the player back to.
     * @param array<string,mixed> $fields
     */
    private function submit(HttpServer $http, string $from, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $from)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action: " . substr(strip_tags($posted['body']), 0, 200));
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    private function characterId(string $username): int
    {
        return (int)self::$db?->fetchValue('SELECT c.character_id FROM saga_characters c JOIN users u ON u.user_id = c.user_id WHERE u.username = :n', ['n' => $username]);
    }

    public function testTheCorePagesAnswerForASagaGame(): void
    {
        $http = $this->server();
        try {
            foreach (['/', '/rankings', '/news', '/round', '/hall-of-fame'] as $path) {
                $r = $http->request('GET', $path);
                $this->assertSame(200, $r['status'], "GET $path: " . substr(strip_tags($r['body']), 0, 200));
            }
            $round = $http->request('GET', '/round')['body'];
            $this->assertContains('A new day begins at', $round);
            $this->assertContains('04:00 UTC', $round);
            $this->assertContains('A day lasts', $round);
            $this->assertNotContains('This realm is being forged', $http->request('GET', '/')['body']);
        } finally {
            $http->stop();
        }
    }

    public function testAVisitorIsSentToSignIn(): void
    {
        $http = $this->server();
        try {
            foreach (['/character', '/place'] as $path) {
                $r = $http->request('GET', $path);
                $this->assertSame([303, '/login'], [$r['status'], $r['headers']['location'] ?? ''], $path);
            }
            $r = $http->request('POST', '/character/create', ['name' => 'Nobody']);
            $this->assertTrue($r['status'] === 303 || $r['status'] === 403, 'a visitor cannot make a character');
            $this->assertSame(0, (int)self::$db?->fetchValue("SELECT COUNT(*) FROM saga_characters WHERE name = 'Nobody'"));
        } finally {
            $http->stop();
        }
    }

    public function testAPlayerMakesACharacterAndReadsItsSheet(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'ann');
            $page = $http->request('GET', '/character');
            $this->assertSame(200, $page['status']);
            $this->assertContains('You have no character in this round yet', $page['body']);
            $this->assertContains('name="choice[class]" value="fighter"', $page['body']);
            $this->assertContains('name="choice[folk]" value="marsh"', $page['body']);
            $this->assertContains('+2 Strength, +1 Vitality', $page['body'], 'what a calling adds is shown');
            $this->assertSame([303, '/character'], [$http->request('GET', '/place')['status'], $http->request('GET', '/place')['headers']['location'] ?? ''], 'no place before a character');

            $refused = $this->submit($http, '/character', '/character/create', ['name' => 'Ayla', 'choice' => ['class' => 'fighter']]);
            $this->assertContains('That is not one of the choices.', $refused['body']);
            $this->assertSame(0, $this->characterId('ann'));

            $sheet = $this->submit($http, '/character', '/character/create', ['name' => 'Ayla', 'choice' => ['class' => 'fighter', 'folk' => 'hills']]);
            $this->assertContains('Welcome, Ayla. Your character is ready.', $sheet['body']);
            $this->assertContains('<h1>Ayla</h1>', $sheet['body']);
            $this->assertContains('35 / 35', $sheet['body']);
            $this->assertContains('The next new day begins on', $sheet['body']);
            $this->assertContains('has set out on the road', $sheet['body'], 'its own news');
            $this->assertNotContains('points to spend', $sheet['body']);

            $again = $this->submit($http, '/character', '/character/create', ['name' => 'Second', 'choice' => ['class' => 'fighter', 'folk' => 'hills']]);
            $this->assertNotContains('The form expired', $again['body']);
            $this->assertContains('<h1>Ayla</h1>', $again['body'], 'the sheet is shown, not the form');
        } finally {
            $http->stop();
        }
    }

    public function testThePointsOfALevelAreSpentOnThePage(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'bea');
            $this->submit($http, '/character', '/character/create', ['name' => 'Bea', 'choice' => ['class' => 'scout', 'folk' => 'marsh']]);
            self::$game?->characters->award($this->characterId('bea'), 100);
            $page = $http->request('GET', '/character');
            $this->assertContains('You have 2 points to spend', $page['body']);
            $this->assertContains('name="points[strength]"', $page['body']);
            $refused = $this->submit($http, '/character', '/character/points', ['points' => ['strength' => '3', 'agility' => '', 'vitality' => '']]);
            $this->assertContains('You only have 2 points to spend, and you asked for 3.', $refused['body']);
            $done = $this->submit($http, '/character', '/character/points', ['points' => ['strength' => '1', 'agility' => '1', 'vitality' => '']]);
            $this->assertContains('The points are spent.', $done['body']);
            $this->assertNotContains('points to spend', $done['body']);
            $none = $this->submit($http, '/character', '/character/points', ['points' => ['strength' => '', 'agility' => '', 'vitality' => '']]);
            $this->assertContains('missing or has the wrong type', $none['body']);
        } finally {
            $http->stop();
        }
    }

    public function testAPlayerWalksBetweenThePlaces(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'cal');
            $this->submit($http, '/character', '/character/create', ['name' => 'Cal', 'choice' => ['class' => 'fighter', 'folk' => 'marsh']]);
            $place = $http->request('GET', '/place');
            $this->assertSame(200, $place['status']);
            $this->assertContains('<h1>Camp</h1>', $place['body']);
            $this->assertContains('Where you can go from here', $place['body']);
            $this->assertContains('Only the fallen may go there.', $place['body'], 'the shrine says who it is for');
            $this->assertContains('value="thicket"', $place['body']);
            $moved = $this->submit($http, '/place', '/place/move', ['to' => 'thicket']);
            $this->assertContains('You walk to Thicket.', $moved['body']);
            $this->assertContains('<h1>Thicket</h1>', $moved['body']);
            $this->assertContains('Moves: 19', $moved['body']);
            $refused = $this->submit($http, '/place', '/place/move', ['to' => 'shrine']);
            $this->assertContains('You cannot get there from here.', $refused['body']);
            $this->assertContains('<a href="/place">Thicket</a>', $http->request('GET', '/character')['body']);

            self::$game?->characters->defeat($this->characterId('cal'));
            $fallen = $http->request('GET', '/character');
            $this->assertContains('You have fallen.', $fallen['body']);
            $this->assertContains('<h1>Shrine</h1>', $http->request('GET', '/place')['body']);
            $stuck = $this->submit($http, '/place', '/place/move', ['to' => 'camp']);
            $this->assertContains('The fallen cannot go there.', $stuck['body']);
        } finally {
            $http->stop();
        }
    }

    public function testTheCoreLinksLandOnTheCharacter(): void
    {
        $http = $this->server();
        try {
            $this->signUp($http, 'dee');
            $this->submit($http, '/character', '/character/create', ['name' => 'Dee', 'choice' => ['class' => 'scout', 'folk' => 'hills']]);
            $mine = $http->request('GET', '/empire');
            $this->assertSame([301, '/character'], [$mine['status'], $mine['headers']['location'] ?? ''], 'the core\'s own links to /empire land on the character page');
            $home = $http->request('GET', '/')['body'];
            $this->assertContains('Go to your character', $home);
            $this->assertContains('href="/character"', $home);
            $this->assertNotContains('My empire', $home);
            $this->assertNotContains('Top empires', $home);
            $rankings = $http->request('GET', '/rankings')['body'];
            $this->assertContains('<th>Character</th>', $rankings);
            $this->assertContains('Level', $rankings);
            $this->assertContains('Dee', $rankings);
        } finally {
            $http->stop();
        }
    }

    /** Runs last: it ends the round the other tests share. */
    public function testAnEndedRoundIsListedWithItsCharacters(): void
    {
        self::$game?->rounds->end(self::$round);
        $http = $this->server();
        try {
            $this->signUp($http, 'eli');
            $page = $http->request('GET', '/character');
            $this->assertContains('No round is running right now.', $page['body']);
            $this->assertNotContains('name="choice[class]"', $page['body'], 'no character can be made');
            $past = $http->request('GET', '/hall-of-fame/' . self::$round);
            $this->assertSame(200, $past['status']);
            $this->assertContains('Dee', $past['body']);
            $this->assertContains('<h3>Top characters</h3>', $http->request('GET', '/hall-of-fame')['body']);
        } finally {
            $http->stop();
        }
    }
}
