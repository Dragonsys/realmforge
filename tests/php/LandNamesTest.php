<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\EmpirePagesController;
use RealmForge\Controllers\GameController;
use RealmForge\Core\Clock;
use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Engine\RoundInfo;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The land and the acre are names a ruleset sets (#171: `term.land`, `term.acre`, `term.acres`), like the empire and the
 * alliance. Renders the empire page and the War page in-process, signed in through a CLI session, on the `test` ruleset,
 * once with the engine's words (which must read as they always did) and once with a ruleset that calls its land planets:
 * the headings and labels, the market, the refusals, the news, the turn report and the flash, with one and with several.
 */
final class LandNamesTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private static string $dir = '';

    private Game $game;
    private Session $session;
    private PlayerAuth $auth;
    private Csrf $csrf;
    private View $view;
    private Lang $lang;
    private Empire $ann;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/rf_landnames_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/planets');
        copy(dirname(__DIR__, 2) . '/lang/engine/en.php', self::$dir . '/engine/en.php');
        file_put_contents(self::$dir . '/planets/en.php', "<?php return ['term.land' => 'planets', 'term.acre' => 'planet', 'term.acres' => 'planets'];");
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dir . '/engine/en.php');
        @unlink(self::$dir . '/planets/en.php');
        @rmdir(self::$dir . '/engine');
        @rmdir(self::$dir . '/planets');
        @rmdir(self::$dir);
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $_SESSION = [];
        $_POST = [];
    }

    /**
     * Start a round with two empires, ann (signed in) and bob, speaking the ruleset language $ruleset ('norename' names nothing).
     * @param array<string,mixed> $changes changes to the test ruleset @param ?array<string,mixed> $goal the round's goal
     */
    private function play(string $ruleset, array $changes = [], ?array $goal = null): void
    {
        $config = $changes + require __DIR__ . '/../rulesets/test.php';
        $config['land']['types']['hills']['release'] = true;   // so the page has a form to release land
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $_SESSION = [];
        $this->game = new Game($this->db(), new ConfigRuleset($config), static::$config, new Clock(self::T0));
        $round = $this->game->rounds->start('Round 1', 30, [], $goal);
        $this->session = new Session();
        $this->auth = new PlayerAuth($this->session, $this->game->players);
        $this->csrf = new Csrf($this->session);
        $this->lang = new Lang($ruleset, 'en', self::$dir);
        $this->view = new View(['config' => static::$config, 'csrf' => $this->csrf, 'ruleset' => $config, 'gameName' => 'Test',
            'admin' => false, 'lang' => $this->lang, 'player' => null, 'gameOpen' => true, 'announcements' => [],
            'moduleLinks' => [], 'adminLinks' => []]);
        $users = [];
        foreach (['ann', 'bob'] as $name) {
            $users[$name] = $this->game->players->register($name, "$name@example.test", 'password-123');
            $empire = $this->game->empires->create($round, $users[$name], ucfirst($name) . 'ria', ['race' => 'human']);
            if ($name === 'ann') {
                $this->ann = $empire;
            }
        }
        $this->auth->signIn($users['ann']);
    }

    private function pages(): EmpirePagesController
    {
        return new EmpirePagesController($this->view, $this->game, $this->auth, $this->csrf, $this->session, $this->lang);
    }

    private function controller(): GameController
    {
        return new GameController($this->view, $this->game, $this->auth, $this->csrf, $this->session, $this->lang, $this->pages());
    }

    private function empirePage(): string
    {
        return $this->controller()->show();
    }

    /** Give the empire unsettled land: settleable land waiting for a type. */
    private function unsettled(int $acres): void
    {
        $this->game->empires->change($this->ann->id, static function (Empire $e) use ($acres): void {
            $e->state = $e->state->with(['unsettled' => $acres]);
        });
    }

    /** @param array<string,string> $form */
    private function post(array $form): void
    {
        $_POST = ['csrf_token' => $this->csrf->token()] + $form;
    }

    public function testTheEnginesWordsReadAsTheyAlwaysDid(): void
    {
        $this->play('norename');
        $page = $this->empirePage();
        $this->assertContains('<dt>Land</dt><dd>60 acres</dd>', $page);
        $this->assertContains('<h2>Land</h2>', $page);
        $this->assertContains('<th>Type</th><th class="num">Acres</th>', $page);
        $this->assertContains('<h3>Land market</h3>', $page);
        $this->assertContains('100 acres for sale at 110', $page);
        $this->assertContains('and 20 starter acres even when none are for sale', $page);
        $this->assertContains('<label for="acres">Acres</label>', $page);
        $this->assertContains('<h3>Release land</h3>', $page);
        $this->assertContains('<label for="release_acres">Acres</label>', $page);

        $this->unsettled(5);
        $page = $this->empirePage();
        $this->assertContains('<h2>Land to settle</h2>', $page);
        $this->assertContains('5 acres wait for you to give them a type.', $page);
        $this->unsettled(1);
        $this->assertContains('1 acre waits for you to give it a type.', $this->empirePage());

        $war = $this->pages()->war();
        $this->assertContains('<option value="land">Land</option>', $war);
        $this->assertContains('<th>Score</th><th>Land</th>', $war);
    }

    public function testARulesetThatCallsTheLandPlanetsChangesTheEmpirePageAndTheWarPage(): void
    {
        $this->play('planets');
        $page = $this->empirePage();
        $this->assertContains('<dt>Planets</dt><dd>60 planets</dd>', $page);
        $this->assertContains('<h2>Planets</h2>', $page);
        $this->assertContains('<th>Type</th><th class="num">Planets</th>', $page);
        $this->assertContains('<h3>Planets market</h3>', $page);
        $this->assertContains('100 planets for sale at 110', $page);
        $this->assertContains('and 20 starter planets even when none are for sale', $page);
        $this->assertContains('<label for="acres">Planets</label>', $page, 'the field name stays acres: it is the form and the API');
        $this->assertContains('<h3>Release planets</h3>', $page);
        $this->assertContains('<label for="release_acres">Planets</label>', $page);
        $this->assertContains('name="acres"', $page);
        foreach (['Land', 'land market', 'acres', 'Acres', 'acre '] as $old) {
            $this->assertNotContains($old, preg_replace('/ [\w-]+="[^"]*"/', '', $page) ?? '', "no \"$old\" left on the page");
        }

        $this->unsettled(5);
        $page = $this->empirePage();
        $this->assertContains('<h2>Planets to settle</h2>', $page);
        $this->assertContains('5 planets wait for you to give them a type.', $page);
        $this->unsettled(1);
        $this->assertContains('1 planet waits for you to give it a type.', $this->empirePage());

        $war = $this->pages()->war();
        $this->assertContains('<option value="land">Planets</option>', $war, 'the sort choice');
        $this->assertContains('<th>Score</th><th>Planets</th>', $war, 'the target list');
        $this->assertNotContains('>Land<', $war);
    }

    public function testARefusalAndTheFlashUseTheRulesetsWords(): void
    {
        $this->play('planets');
        $this->post(['land_type' => 'hills', 'acres' => '11']);
        $this->controller()->buyLand();
        $this->assertContains('You may buy only 10 more planets before your next turn.', $this->empirePage(), 'a refusal, for several');
        $this->game->empires->change($this->ann->id, static function (Empire $e): void {
            $e->state = $e->state->with(['resources' => ['gold' => 9000] + $e->state->resources]);
        });

        $this->post(['land_type' => 'hills', 'acres' => '1']);
        $this->controller()->buyLand();
        $page = $this->empirePage();
        $this->assertContains('Bought 1 planet of Hills.', $page, 'the flash, for one');
        $this->assertContains('61 planets', $page);
        $this->assertContains('99 planets for sale', $page);

        $this->post(['land_type' => 'plains', 'acres' => '3']);
        $this->controller()->buyLand();
        $this->assertContains('Bought 3 planets of Plains.', $this->empirePage(), 'the flash, for several');

        $this->post(['land_type' => 'hills', 'acres' => '5']);
        $this->controller()->buyLand();
        $this->post(['land_type' => 'hills', 'acres' => '2']);
        $this->controller()->buyLand();
        $this->assertContains('You may buy only 1 more planet before your next turn.', $this->empirePage(), 'a refusal, for one');
    }

    public function testTheSameRefusalAndFlashReadAsTheyAlwaysDidWithoutRenames(): void
    {
        $this->play('norename');
        $this->post(['land_type' => 'hills', 'acres' => '11']);
        $this->controller()->buyLand();
        $this->assertContains('You may buy only 10 more acres before your next turn.', $this->empirePage());
        $this->post(['land_type' => 'hills', 'acres' => '2']);
        $this->controller()->buyLand();
        $this->assertContains('Bought 2 acres of Hills.', $this->empirePage());
        $this->post(['land_type' => 'hills', 'acres' => '1']);
        $this->controller()->buyLand();
        $this->assertContains('Bought 1 acre of Hills.', $this->empirePage());
    }

    public function testNewsAndTheTurnReportUseTheRulesetsWords(): void
    {
        $this->play('planets');
        $this->game->news->post($this->ann->roundId, $this->ann->id, 'order_back', ['order' => 'expedition', 'acres' => 1, 'lost' => 0]);
        $this->game->news->post($this->ann->roundId, $this->ann->id, 'order_back', ['order' => 'expedition', 'acres' => 4, 'lost' => 1]);
        $page = $this->empirePage();
        $this->assertContains('Your Expedition returned: 1 planet claimed, 0 units lost.', $page, 'a news line, for one');
        $this->assertContains('Your Expedition returned: 4 planets claimed, 1 units lost.', $page, 'a news line, for several');

        $this->post(['action' => 'explore', 'times' => '1']);
        $this->controller()->turns();
        $this->assertContains('Your scouts claimed 5 planets of Plains.', $this->empirePage(), 'a line of the turn report');
    }

    public function testNewsAndTheTurnReportReadAsTheyAlwaysDidWithoutRenames(): void
    {
        $this->play('norename');
        $this->game->news->post($this->ann->roundId, $this->ann->id, 'order_back', ['order' => 'expedition', 'acres' => 1, 'lost' => 0]);
        $this->game->news->post($this->ann->roundId, $this->ann->id, 'order_back', ['order' => 'expedition', 'acres' => 4, 'lost' => 1]);
        $page = $this->empirePage();
        $this->assertContains('Your Expedition returned: 1 acre claimed, 0 units lost.', $page);
        $this->assertContains('Your Expedition returned: 4 acres claimed, 1 units lost.', $page);
        $this->post(['action' => 'explore', 'times' => '1']);
        $this->controller()->turns();
        $this->assertContains('Your scouts claimed 5 acres of Plains.', $this->empirePage());
    }

    public function testTheRoundPageFollowsTheRulesetsWordForLand(): void
    {
        $changes = ['defeat' => ['when' => [['measure' => 'land', 'at_most' => 0]]]];
        $goal = ['key' => 'first_land', 'measure' => 'land', 'kind' => 'first_to', 'target' => 300];
        foreach (['norename' => ['Land market', 'It runs out of land.', 'First to the land: The first empire to hold the number of acres you set',
            'reaches 300 land, and'], 'planets' => ['Planets market', 'It runs out of planets.',
            'First to the planets: The first empire to hold the number of planets you set', 'reaches 300 planets, and']] as $ruleset => $want) {
            $this->play($ruleset, $changes, $goal);
            $info = new RoundInfo($this->db(), $this->game->ruleset, new Clock(self::T0), $this->lang, $this->game->rounds,
                $this->game->roundEnd, $this->game->roster);
            $text = [];
            foreach ($info->sections($this->ann->roundId) as $section) {
                foreach ($section['rows'] as $row) {
                    $text[] = $row['label'] . ': ' . $row['value'];
                }
            }
            $page = implode("\n", $text);
            foreach ($want as $part) {
                $this->assertContains($part, $page, "$ruleset: $part");
            }
        }
    }
}
