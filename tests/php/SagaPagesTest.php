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
        self::$db?->execute('DELETE FROM rate_limits'); // only a few sign-ups an hour are allowed from one address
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
            foreach (['/character', '/place', '/inventory', '/fight', '/fights', '/fights/1'] as $path) {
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

    /** Sign up, make a fighter from the hills, and walk to a place. */
    private function newHero(HttpServer $http, string $username, string $name, ?string $walkTo = null): void
    {
        $this->signUp($http, $username);
        $this->submit($http, '/character', '/character/create', ['name' => $name, 'choice' => ['class' => 'fighter', 'folk' => 'hills']]);
        if ($walkTo !== null) {
            $this->submit($http, '/place', '/place/move', ['to' => $walkTo]);
        }
    }

    public function testAPlayerShopsAndUsesTheBankOnThePlacePage(): void
    {
        $http = $this->server();
        try {
            $this->newHero($http, 'fay', 'Fay');
            $page = $http->request('GET', '/place')['body'];
            $this->assertContains('The shop', $page);
            $this->assertContains('You have 50 gold in hand.', $page);
            $this->assertContains('name="item" value="club"', $page);
            $this->assertContains('You need to be level 2.', $page, 'what it may not buy says why');
            $bought = $this->submit($http, '/place', '/place/buy', ['item' => 'club']);
            $this->assertContains('You buy Club for 30 gold.', $bought['body']);
            $this->assertContains('You have 20 gold in hand.', $bought['body']);
            $this->assertContains('What you could sell here', $bought['body']);
            $this->assertContains('You cannot afford it.', $bought['body'], 'a second club is shown as out of reach');
            $refused = $this->submit($http, '/place', '/place/buy', ['item' => 'jerkin']);
            $this->assertContains('You need to be level 2 to use Jerkin.', $refused['body']);
            $sold = $this->submit($http, '/place', '/place/sell', ['item' => 'club']);
            $this->assertContains('You sell Club for 12 gold.', $sold['body']);
            $deposit = $this->submit($http, '/place', '/place/deposit', ['amount' => '10']);
            $this->assertContains('You put 10 gold in the bank.', $deposit['body']);
            $this->assertContains('You have 22 gold in hand and 10 in the bank.', $deposit['body']);
            $broke = $this->submit($http, '/place', '/place/withdraw', ['amount' => '50']);
            $this->assertContains('That takes 50 gold and the bank holds 10 for you.', $broke['body']);
            $back = $this->submit($http, '/place', '/place/withdraw', ['amount' => '10']);
            $this->assertContains('You take 10 gold out of the bank.', $back['body']);
        } finally {
            $http->stop();
        }
    }

    public function testAPlayerPutsGearOnAndUsesARemedyOnTheInventoryPage(): void
    {
        $http = $this->server();
        try {
            $this->newHero($http, 'gil', 'Gil');
            $empty = $http->request('GET', '/inventory')['body'];
            $this->assertContains('Your pack is empty.', $empty);
            $this->assertContains('<strong>Hand</strong>', $empty);
            $this->submit($http, '/place', '/place/buy', ['item' => 'club']);
            $this->submit($http, '/place', '/place/buy', ['item' => 'tonic']);
            $pack = $http->request('GET', '/inventory');
            $this->assertContains('name="item" value="club"', $pack['body']);
            $this->assertContains('(Weapon, +2 Strength)', $pack['body']);
            $worn = $this->submit($http, '/inventory', '/inventory/equip', ['item' => 'club']);
            $this->assertContains('You put on Club.', $worn['body']);
            $this->assertContains('9', $worn['body'], 'the strength with the club');
            $healed = $this->submit($http, '/inventory', '/inventory/use', ['item' => 'tonic']);
            $this->assertContains('You are not hurt.', $healed['body']);
            $off = $this->submit($http, '/inventory', '/inventory/unequip', ['slot' => 'hand']);
            $this->assertContains('You take off Club.', $off['body']);
            $again = $this->submit($http, '/inventory', '/inventory/unequip', ['slot' => 'hand']);
            $this->assertContains('You wear nothing in that place.', $again['body']);
        } finally {
            $http->stop();
        }
    }

    public function testAFightIsPlayedOnThePageAndLeavesALog(): void
    {
        $http = $this->server();
        try {
            $this->newHero($http, 'hob', 'Hob', 'thicket');
            $this->assertSame([303, '/place'], [$http->request('GET', '/fight')['status'], $http->request('GET', '/fight')['headers']['location'] ?? ''], 'no fight, nothing to show');
            $place = $http->request('GET', '/place')['body'];
            $this->assertContains('Look for a fight', $place);
            $this->assertContains('level 2, 18 health', $place);
            $begun = $this->submit($http, '/place', '/place/fight', ['monster' => 'rat']);
            $this->assertContains('A fight begins against Rat.', $begun['body']);
            $this->assertContains('You face Rat. Nothing has happened yet.', $begun['body']);
            $this->assertContains('action="/fight/attack"', $begun['body']);
            $this->assertContains('action="/fight/flee"', $begun['body']);
            $busy = $http->request('GET', '/place')['body'];
            $this->assertContains('You are in the middle of a fight', $busy);
            $this->assertContains('Back to the fight', $busy);
            $walk = $this->submit($http, '/place', '/place/move', ['to' => 'camp']);
            $this->assertContains('You are in the middle of a fight. Finish it first.', $walk['body']);

            $page = $begun;
            for ($presses = 0; $presses < 60 && str_contains($page['body'], 'action="/fight/attack"'); $presses++) {
                $page = $this->submit($http, '/fight', '/fight/attack', []);
            }
            $this->assertContains('<h1>Fight against Rat</h1>', $page['body'], 'a fight that is over goes on to its log');
            $this->assertContains('<h3>Round 1</h3>', $page['body']);
            $won = str_contains($page['body'], 'You have won the fight against Rat.');
            $this->assertTrue($won || str_contains($page['body'], 'You have lost the fight against Rat.'));
            $this->assertContains($won ? 'It brought' : 'It cost', $page['body'], 'the log says what the end paid or cost');
            $list = $http->request('GET', '/fights')['body'];
            $this->assertContains('<h1>Fight log</h1>', $list);
            $this->assertContains($won ? 'Won' : 'Lost', $list);
            $this->assertSame([303, '/place'], [$http->request('GET', '/fight')['status'], $http->request('GET', '/fight')['headers']['location'] ?? '']);
        } finally {
            $http->stop();
        }
    }

    public function testACharacterIsChallengedOnThePlacePageAndBothReadTheLog(): void
    {
        $http = $this->server();
        $other = $this->server();
        $stranger = $this->server();
        try {
            $this->newHero($http, 'ivy', 'Ivy', 'thicket');
            $this->newHero($other, 'jax', 'Jax', 'thicket');
            $place = $http->request('GET', '/place')['body'];
            $this->assertContains('Challenge someone', $place);
            $this->assertContains('<strong>Jax</strong>', $place);
            $jax = $this->characterId('jax');
            $log = $this->submit($http, '/place', '/place/duel', ['target' => (string)$jax]);
            $this->assertContains('<h1>Duel with Jax</h1>', $log['body']);
            $this->assertContains('<h3>Round 1</h3>', $log['body']);
            $mine = $http->request('GET', '/fights')['body'];
            $this->assertContains('you challenged it', $mine);
            $theirs = $other->request('GET', '/fights')['body'];
            $this->assertContains('it challenged you', $theirs);
            preg_match('#/fights/(\d+)#', $theirs, $m);
            $seen = $other->request('GET', '/fights/' . ($m[1] ?? '0'));
            $this->assertSame(200, $seen['status']);
            $this->assertContains('<h1>Duel with Ivy</h1>', $seen['body']);
            $this->assertContains('<h3>Round 1</h3>', $seen['body']);

            $this->newHero($stranger, 'kit', 'Kit');
            $closed = $stranger->request('GET', '/fights/' . ($m[1] ?? '0'));
            $this->assertSame(404, $closed['status'], 'a fight is read only by those who were in it');
            $this->assertContains('There is no such fight.', $closed['body']);
            $this->assertSame(404, $http->request('GET', '/fights/x')['status']);
        } finally {
            $http->stop();
            $other->stop();
            $stranger->stop();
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
