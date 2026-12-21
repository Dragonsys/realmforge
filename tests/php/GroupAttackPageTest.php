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
 * The War page of a game with group attacks (#229): the open groups of the player's alliance with who is in, the strength and the
 * time left, and the forms to open, join, leave, launch and call one off. Rendered in-process, signed in through a CLI session, on the
 * `test` ruleset; a game without group attacks shows none of it.
 */
final class GroupAttackPageTest extends DbTestCase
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

    private function play(bool $on = true): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        if ($on) {
            $c['combat']['group'] = ['enabled' => true, 'window_minutes' => 30, 'min_members' => 2, 'max_members' => 3, 'share' => 0.8];
        }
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
            $this->db()->execute('UPDATE empires SET turns_used = 20 WHERE empire_id = :e', ['e' => $e->id]);
            $this->who[$name] = ['user' => $user, 'empire' => $e->id];
        }
        $this->auth->signIn($this->who['ann']['user']);
        $iron = $this->game->alliances->create($this->who['ann']['empire'], 'Iron Pact', 'IRON');
        foreach (['bob', 'cat'] as $name) {
            $this->game->alliances->invite($this->who['ann']['empire'], $this->who[$name]['empire']);
            $this->game->alliances->join($this->who[$name]['empire'], $iron);
        }
    }

    private function pages(): EmpirePagesController
    {
        return new EmpirePagesController($this->view, $this->game, $this->auth, $this->csrf, $this->session, $this->lang);
    }

    /** Post an action as the signed-in player and read the notice it left. */
    private function act(string $action, array $fields = []): string
    {
        $_POST = ['csrf_token' => $this->csrf->token(), 'back' => '/empire/war'] + $fields;
        $this->pages()->act($action);
        $flash = $this->session->takeFlash();
        return (string)($flash['message'] ?? '');
    }

    private function signIn(string $name): void
    {
        $this->auth->signIn($this->who[$name]['user']);
    }

    private function dan(): int
    {
        return $this->who['dan']['empire'];
    }

    public function testAGameWithoutGroupAttacksShowsNone(): void
    {
        $this->play(false);
        $page = $this->pages()->war();
        $this->assertNotContains('Group attacks', $page);
        $this->assertNotContains('open_group_attack', $page);
        $this->assertContains('action="/empire/act/attack"', $page, 'the ordinary attack stays');
    }

    public function testThePageOpensAGroupAndShowsItToTheAlliesWhoJoinAndLeaveIt(): void
    {
        $this->play();
        $page = $this->pages()->war();
        $this->assertContains('Group attacks', $page);
        $this->assertContains('No group attack is open for you to join.', $page);
        $this->assertContains('action="/empire/act/open_group_attack"', $page);
        $this->assertContains('each member gets 80%', $page);

        $this->assertSame('You opened a group attack. Your alliance may join until the time shown.',
            $this->act('open_group_attack', ['target' => (string)$this->dan(), 'type' => 'raid', 'units' => ['soldier' => '6']]));
        $page = $this->pages()->war();
        $this->assertContains('Dan', $page);
        $this->assertContains('Opened by', $page);
        $this->assertContains('Annria: 6 Soldier', $page);
        $this->assertContains('(in 30 min)', $page);
        $this->assertNotContains('action="/empire/act/open_group_attack"', $page, 'one group at a time');
        $this->assertContains('action="/empire/act/cancel_group_attack"', $page);
        $this->assertNotContains('action="/empire/act/launch_group_attack"', $page, 'not before two are in');

        $this->signIn('bob');
        $page = $this->pages()->war();
        $this->assertContains('action="/empire/act/join_group_attack"', $page);
        $this->assertNotContains('action="/empire/act/cancel_group_attack"', $page, 'only the opener calls it off');
        $this->assertSame('You joined the group attack.', $this->act('join_group_attack', ['group' => (string)$this->game->groups->groupOf($this->who['ann']['empire']),
            'units' => ['soldier' => '4']]));
        $page = $this->pages()->war();
        $this->assertContains('Bobria: 4 Soldier', $page);
        $this->assertContains('action="/empire/act/leave_group_attack"', $page);
        $this->assertSame('You left the group attack; your forces are home.',
            $this->act('leave_group_attack', ['group' => (string)$this->game->groups->groupOf($this->who['ann']['empire'])]));
        $this->assertNotContains('Bobria: 4 Soldier', $this->pages()->war());

        $this->signIn('dan');
        $this->assertNotContains('Opened by', $this->pages()->war(), 'a stranger sees no group');
    }

    public function testTheOpenerLaunchesAndSeesTheBattleReportAndAMateIsToldWhyItCannotJoin(): void
    {
        $this->play();
        $this->act('open_group_attack', ['target' => (string)$this->dan(), 'type' => 'raid', 'units' => ['soldier' => '6']]);
        $id = (string)$this->game->groups->groupOf($this->who['ann']['empire']);
        $this->signIn('bob');
        $this->act('join_group_attack', ['group' => $id, 'units' => ['soldier' => '4']]);
        $this->signIn('ann');
        $page = $this->pages()->war();
        $this->assertContains('action="/empire/act/launch_group_attack"', $page);
        $this->assertSame('The group attack is over: the report is below.', $this->act('launch_group_attack', ['group' => $id]));
        $page = $this->pages()->war();
        $this->assertContains('No group attack is open for you to join.', $page);
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM group_attacks WHERE status = 'resolved'"));
    }

    public function testAnOpenGroupAWarMayNotBeJoinedGivesItsReason(): void
    {
        $this->play();
        $this->act('open_group_attack', ['target' => (string)$this->dan(), 'type' => 'raid', 'units' => ['soldier' => '6']]);
        $this->signIn('bob');
        $this->act('open_group_attack', ['target' => (string)$this->dan(), 'type' => 'raid', 'units' => ['soldier' => '2']]);
        $page = $this->pages()->war();
        $this->assertContains('You cannot join it: You are already in a group attack. Leave it first.', $page);
    }
}
