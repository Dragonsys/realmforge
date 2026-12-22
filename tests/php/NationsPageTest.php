<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\EmpirePagesController;
use RealmForge\Core\Clock;
use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The Diplomacy page of a game with nations (#228): the leader under the ruleset's title, the open election with its
 * candidates, votes and buttons, the motion of no confidence, and the alliance's wars and treaties with the forms only its
 * leader gets. Rendered in-process, signed in through a CLI session, on the `test` ruleset.
 */
final class NationsPageTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Game $game;
    private Session $session;
    private Csrf $csrf;
    private View $view;
    private Lang $lang;
    private PlayerAuth $auth;
    private Clock $clock;
    /** @var array<string,array{user:int, empire:int}> */
    private array $who = [];

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $_SESSION = [];
        $_POST = [];
        $this->clock = new Clock(self::T0);
    }

    /** @param array<string,mixed> $nations */
    private function play(array $nations): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['diplomacy']['nations'] = $nations;
        $this->game = new Game($this->db(), new ConfigRuleset($c), static::$config, $this->clock);
        $round = $this->game->rounds->start('Round 1', 30);
        $this->session = new Session();
        $this->auth = new PlayerAuth($this->session, $this->game->players);
        $this->csrf = new Csrf($this->session);
        $this->lang = new Lang('test');
        $this->view = new View(['config' => static::$config, 'csrf' => $this->csrf, 'ruleset' => $c, 'gameName' => 'Test',
            'admin' => false, 'lang' => $this->lang, 'player' => null, 'gameOpen' => true, 'announcements' => [],
            'moduleLinks' => [], 'adminLinks' => []]);
        foreach (['ann', 'bob', 'cat', 'dan'] as $name) {
            $user = $this->game->players->register($name, "$name@example.test", 'password-123');
            $e = $this->game->empires->create($round, $user, ucfirst($name) . 'ria', ['race' => 'human']);
            $this->who[$name] = ['user' => $user, 'empire' => $e->id];
        }
        $this->auth->signIn($this->who['ann']['user']);
        $iron = $this->game->alliances->create($this->who['ann']['empire'], 'Iron Pact', 'IRON');
        foreach (['bob', 'cat'] as $name) {
            $this->game->alliances->invite($this->who['ann']['empire'], $this->who[$name]['empire']);
            $this->game->alliances->join($this->who[$name]['empire'], $iron);
        }
        $this->game->alliances->create($this->who['dan']['empire'], 'Oak Pact', 'OAK');
    }

    private function pages(): EmpirePagesController
    {
        return new EmpirePagesController($this->view, $this->game, $this->auth, $this->csrf, $this->session, $this->lang);
    }

    /** Post an action as the signed-in player and read the notice it left. */
    private function act(string $action, array $fields = []): string
    {
        $_POST = ['csrf_token' => $this->csrf->token(), 'back' => '/empire/diplomacy'] + $fields;
        $this->pages()->act($action);
        return (string)($this->session->takeFlash()['message'] ?? '');
    }

    private function signIn(string $name): void
    {
        $this->auth->signIn($this->who[$name]['user']);
    }

    public function testTheLeaderIsNamedByTheRulesetsTitleAndTheElectionCanBeVotedIn(): void
    {
        $this->play(['enabled' => true, 'leader_title' => 'steward', 'election' => 'vote', 'term_hours' => 48, 'vote_hours' => 12, 'no_confidence' => 0.5]);
        $page = $this->pages()->diplomacy();
        $this->assertContains('and you are its steward', $page);
        $this->assertContains('Annria (steward)', $page);
        $this->assertContains('Choosing the steward', $page);
        $this->assertContains('the next election is called on', $page);
        $this->assertContains('Relations with other alliances', $page);

        $this->clock->advance(48 * 3600);
        $this->game->nations->run();
        $page = $this->pages()->diplomacy();
        $this->assertContains('An election is open until', $page);
        $this->assertContains('0 of 3 members have voted', $page);
        $this->assertContains('action="/empire/act/vote_leader"', $page);
        $this->assertNotContains('Stand for steward', $page, 'the leader stands already');
        $this->assertSame('You voted for Annria.', $this->act('vote_leader', ['empire' => (string)$this->who['ann']['empire']]));
        $this->assertContains('Annria (your vote)', $this->pages()->diplomacy());

        $this->signIn('bob');
        $page = $this->pages()->diplomacy();
        $this->assertContains('Stand for steward', $page);
        $this->assertNotContains('action="/empire/act/declare_alliance_war"', $page, 'only the steward deals with other alliances');
        $this->assertContains('Only the steward sets these', $page);
        $this->assertSame('You are standing for steward of your alliance.', $this->act('stand_for_leader'));
        $this->assertSame('You voted for Bobria.', $this->act('vote_leader', ['empire' => (string)$this->who['bob']['empire']]));
        $this->assertContains('Bobria (your vote)', $this->pages()->diplomacy());
        $this->assertSame('You are standing already.', $this->act('stand_for_leader'), 'a second time is refused');

        $this->clock->advance(12 * 3600);
        $this->game->nations->run();   // 1 vote each: the steward keeps the lead
        $page = $this->pages()->diplomacy();
        $this->assertContains('Annria (steward)', $page);
        $this->assertContains('0 of the 2 motions of no confidence', $page);
        $this->assertSame('Your motion of no confidence is filed: 1 of the 2 needed to call an election.', $this->act('no_confidence'));
        $this->assertContains('1 of the 2 motions of no confidence', $this->pages()->diplomacy());
        $this->assertNotContains('File a motion of no confidence', $this->pages()->diplomacy(), 'once');
    }

    public function testTheLeaderSetsRelationsAndTheOtherLeaderAnswers(): void
    {
        $this->play(['enabled' => true, 'election' => 'vote']);
        $oak = (int)$this->db()->fetchValue("SELECT alliance_id FROM alliances WHERE tag = 'OAK'");
        $page = $this->pages()->diplomacy();
        $this->assertContains('action="/empire/act/declare_alliance_war"', $page);
        $this->assertContains('action="/empire/act/propose_alliance_treaty"', $page);
        $this->assertContains('Oak Pact [OAK]', $page);
        $this->assertContains('and you are its leader', $page, 'no title: the language\'s word');
        $this->assertSame('You offered Oak Pact a Peace.', $this->act('propose_alliance_treaty', ['alliance' => (string)$oak, 'type' => 'peace']));
        $this->assertContains('offered, waiting for their answer', $this->pages()->diplomacy());

        $this->signIn('dan');
        $page = $this->pages()->diplomacy();
        $this->assertContains('Your alliance is offered a Peace by', $page);
        $this->assertContains('action="/empire/act/accept_alliance_treaty"', $page);
        $relation = (int)$this->db()->fetchValue('SELECT relation_id FROM alliance_relations');
        $this->assertSame('Your alliance signed the treaty.', $this->act('accept_alliance_treaty', ['relation' => (string)$relation]));
        $this->assertContains('in force', $this->pages()->diplomacy());
        $this->assertContains('action="/empire/act/end_alliance_treaty"', $this->pages()->diplomacy());

        $this->assertSame('peace', $this->game->diplomacy->treatyBetween($this->who['bob']['empire'], $this->who['dan']['empire']), 'it covers every member');
    }

    public function testAWarShowsOnBothSides(): void
    {
        $this->play(['enabled' => true, 'election' => 'founder']);
        $oak = (int)$this->db()->fetchValue("SELECT alliance_id FROM alliances WHERE tag = 'OAK'");
        $this->assertSame('Your alliance is at war with Oak Pact.', $this->act('declare_alliance_war', ['alliance' => (string)$oak]));
        $page = $this->pages()->diplomacy();
        $this->assertContains('you declared it', $page);
        $this->assertContains('action="/empire/act/end_alliance_war"', $page);
        $this->assertNotContains('Choosing the', $page, 'a founder rule has no election');
        $this->signIn('dan');
        $page = $this->pages()->diplomacy();
        $this->assertContains('they declared it', $page);
        $this->assertNotContains('action="/empire/act/end_alliance_war"', $page, 'only the declarer calls it off');
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM news WHERE event = 'alliance_war_on_you' AND subject_id = :e", ['e' => $this->who['dan']['empire']]), 'the other leader is told');
    }

    public function testAGameWithoutNationsLooksAsBefore(): void
    {
        $this->play(['enabled' => false]);
        $page = $this->pages()->diplomacy();
        $this->assertContains('and you lead it', $page);
        $this->assertContains('Annria (leader)', $page);
        $this->assertNotContains('Choosing the', $page);
        $this->assertNotContains('Relations with other', $page);
        $this->assertNotContains('declare_alliance_war', $page);
        $this->assertTrue(in_array('declare_alliance_war', $this->game->actionsOff(), true), 'the web has no form for it and refuses a post');
    }
}
