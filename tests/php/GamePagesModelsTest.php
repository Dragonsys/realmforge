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
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The game pages under the turn models the `test` ruleset doesn't use: a WorldCalendar game plans attacks, ops and
 * expeditions on the day plans page instead of the war page's forms, and neither it nor a ContinuousWithActions game
 * offers to spend turns on the empire page. Renders the pages in-process, signed in through a CLI session.
 */
final class GamePagesModelsTest extends DbTestCase
{
    private const T0 = 1_800_000_000;

    private Game $game;
    private Session $session;
    private PlayerAuth $auth;
    private Csrf $csrf;
    private View $view;
    private Lang $lang;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $_SESSION = [];
        $_POST = [];
    }

    /** @param array<string,mixed> $changes the test ruleset with these changes */
    private function play(array $changes): void
    {
        $c = $changes + require __DIR__ . '/../rulesets/test.php';
        $this->game = new Game($this->db(), new ConfigRuleset($c), static::$config, new Clock(self::T0));
        $round = $this->game->rounds->start('Round 1', 30);
        $this->session = new Session();
        $this->auth = new PlayerAuth($this->session, $this->game->players);
        $this->csrf = new Csrf($this->session);
        $this->lang = new Lang('test');
        $this->view = new View(['config' => static::$config, 'csrf' => $this->csrf, 'ruleset' => $c, 'gameName' => 'Test',
            'admin' => false, 'lang' => $this->lang, 'player' => null, 'gameOpen' => true, 'announcements' => [],
            'moduleLinks' => [], 'adminLinks' => []]);
        $users = [];
        foreach (['ann', 'bob'] as $name) {
            $users[$name] = $this->game->players->register($name, "$name@example.test", 'password-123');
            $this->game->empires->create($round, $users[$name], ucfirst($name) . 'ria', ['race' => 'human']);
        }
        $this->auth->signIn($users['ann']);
    }

    private function pages(): EmpirePagesController
    {
        return new EmpirePagesController($this->view, $this->game, $this->auth, $this->csrf, $this->session, $this->lang);
    }

    private function empirePage(): string
    {
        return (new GameController($this->view, $this->game, $this->auth, $this->csrf, $this->session, $this->lang, $this->pages()))->show();
    }

    public function testACalendarGamePlansItsActions(): void
    {
        $this->play(['key' => 'days', 'turn_model' => 'WorldCalendar',
            'pace' => ['day_minutes' => 120, 'actions_per_day' => 2, 'queue_days' => 3, 'protection_days' => 0]]);
        $empire = $this->empirePage();
        $this->assertContains('href="/empire/plans"', $empire, 'a calendar game has the day plans tab');
        $this->assertNotContains('Spend turns', $empire);
        $this->assertContains('Your days', $empire);

        $war = $this->pages()->war();
        $this->assertContains('planned as one of your day', $war);
        $this->assertNotContains('action="/empire/act/attack"', $war, 'no attack form outside the plans');
        $this->assertNotContains('action="/empire/act/cast"', $war);

        $plans = $this->pages()->plans();
        $this->assertContains('<option value="raid">Raid</option>', $plans);
        $this->assertContains('<option value="scout">Scout</option>', $plans);
        $this->assertContains('<option value="expedition">Expedition</option>', $plans);
        $this->assertContains('<option value="1">2</option>', $plans, 'two slots a day');
        $this->assertContains('Nothing is planned yet', $plans);

        // Plan a raid on Bobria from the form, then cancel it.
        preg_match('/<option value="(\d+)">Bobria<\/option>/', $plans, $m);
        $_POST = ['csrf_token' => $this->csrf->token(), 'back' => '/empire/plans', 'day' => '0', 'slot' => '1',
            'action' => 'raid', 'target' => $m[1] ?? '', 'units' => ['soldier' => '3', 'spy' => '']];
        $this->pages()->act('plan');
        $plans = $this->pages()->plans();
        $this->assertContains('Planned for day 1', $plans);
        $this->assertContains('<td>Raid</td>', $plans);
        $this->assertContains('<td>Bobria</td>', $plans);
        $_POST = ['csrf_token' => $this->csrf->token(), 'back' => '/empire/plans', 'day' => '0', 'slot' => '1'];
        $this->pages()->act('cancel_plan');
        $plans = $this->pages()->plans();
        $this->assertContains('The plan is cancelled', $plans);
        $this->assertContains('Nothing is planned yet', $plans);

        // An attack sent straight from a form is refused with the reason.
        $_POST = ['csrf_token' => $this->csrf->token(), 'back' => '/empire/war', 'target' => $m[1] ?? '', 'type' => 'raid',
            'units' => ['soldier' => '1']];
        $this->pages()->act('attack');
        $this->assertContains('planned as one of your day', $this->pages()->war());
    }

    public function testAContinuousGameHasNoTurnsToSpend(): void
    {
        $this->play(['key' => 'flow', 'turn_model' => 'ContinuousWithActions',
            'pace' => ['tick_minutes' => 10, 'turn_minutes' => 60, 'action_turns_per_day' => 24, 'max_action_turns' => 10,
                'start_action_turns' => 5, 'protection_hours' => 0]]);
        $empire = $this->empirePage();
        $this->assertNotContains('Spend turns', $empire);
        $this->assertContains('Your economy runs on its own', $empire);
        $this->assertNotContains('/empire/plans', $empire);
        $this->assertContains('action="/empire/act/attack"', $this->pages()->war());
        $this->assertSame('', $this->pages()->plans(), 'no day plans page: it sends the player back');
    }

    public function testAClockGameShowsItsClockAndSpendsNothingOnItsOwn(): void
    {
        $this->play(['actions' => [], 'autoplay' => []] + require __DIR__ . '/../rulesets/clock.php');
        $empire = $this->empirePage();
        $this->assertContains('9 h left today of 9 h', $empire, '540 minutes, shown as hours');
        $this->assertContains('A new day in', $empire);
        $this->assertContains('(05:00 UTC)', $empire);
        $this->assertContains('In the story it is 5:00 PM.', $empire);
        $this->assertNotContains('Spend turns', $empire);
        $this->assertNotContains('action="/empire/turns"', $empire, 'no tick, no form');
        $this->assertContains('runs at the nightly run (05:00', $empire);
        $this->assertNotContains('Remind me in my inbox', $empire, 'nothing is stored');

        $war = $this->pages()->war();
        $this->assertContains('costs 1 h - 2 h', $war, 'a raid costs 60 to 120 minutes');
        $this->assertContains('An attack costs 1 h 30 min unless its type says otherwise', $war);
    }


    public function testTheBankHasItsOwnPage(): void
    {
        $this->play([]);
        $this->assertNotContains('/empire/bank', $this->empirePage(), 'no bank, no tab');
        $this->assertSame('', $this->pages()->bank(), 'no bank page: it sends the player back');

        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $c = require __DIR__ . '/../rulesets/test.php';
        $this->play(['resources' => $c['resources'] + ['deposits' => ['start' => 0, 'safe' => true]],
            'bank' => ['accounts' => ['savings' => ['from' => 'gold', 'to' => 'deposits']],
                'interest' => ['deposits' => ['rate' => 0.01, 'every' => 24]],
                'holdings' => ['bond' => ['resource' => 'gold', 'term' => 2, 'rate' => 0.1]]]]);
        $empire = $this->empirePage();
        $this->assertContains('href="/empire/bank"', $empire, 'the bank has a tab');
        $this->assertNotContains('action="/empire/act/deposit"', $empire, 'and is not on the empire page');
        $bank = $this->pages()->bank();
        $this->assertContains('<h1>Bank</h1>', $bank);
        $this->assertContains('action="/empire/act/deposit"', $bank);
        $this->assertContains('action="/empire/act/invest"', $bank);
        $this->assertContains('value="/empire/bank"', $bank, 'forms come back to the bank');
        $this->assertContains('You hold nothing yet', $bank);
        $_POST = ['csrf_token' => $this->csrf->token(), 'back' => '/empire/bank', 'holding' => 'bond', 'amount' => '10'];
        $this->pages()->act('invest');
        $bank = $this->pages()->bank();
        $this->assertContains('Cash in early (no interest)', $bank);
    }

    public function testTheWarPageListsRaiderCamps(): void
    {
        $this->play(['raiders' => ['camps' => ['ridge' => ['units' => ['soldier' => 2], 'loot' => ['gold' => 100]]]],
            'attack_types' => ['sack' => ['target' => 'raiders', 'attackers' => 'all', 'defenders' => 'all', 'takes' => 'loot', 'share' => 0.5, 'in_protection' => true]],
            'ops' => ['spy_camp' => ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 1, 'target' => 'raiders',
                'effect' => 'reveal']]]);
        $war = $this->pages()->war();
        $this->assertContains('Raider camps', $war);
        $this->assertContains('Not scouted yet', $war);
        $this->assertContains('action="/empire/act/raid"', $war);
        $this->assertContains('action="/empire/act/scout"', $war);
        $this->assertNotContains('action="/empire/act/attack"', $war, 'sack is the only attack type, and it raids camps');
        $_POST = ['csrf_token' => $this->csrf->token(), 'back' => '/empire/war', 'camp' => 'ridge', 'type' => 'sack',
            'units' => ['soldier' => '10']];
        $this->pages()->act('raid');
        $war = $this->pages()->war();
        $this->assertContains('Raid report', $war);
        $this->assertContains('(raid)', $war, 'the camp as the raid left it');
    }

    public function testAPeacePartnerCanBeOfferedTheTreatyThatRequiresPeace(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $this->play(['treaties' => $c['treaties'] + ['league' => ['requires' => 'peace', 'defend' => 0.5]]]);
        [$ann, $bob] = array_map(fn(array $r): int => (int)$r['empire_id'],
            $this->db()->fetchAll('SELECT empire_id FROM empires ORDER BY empire_id'));
        $this->game->diplomacy->accept($bob, $this->game->diplomacy->propose($ann, $bob, 'pact'));
        $page = $this->pages()->diplomacy();
        $this->assertNotContains('treaty-target', $page, 'a pact is no step towards anything');
        $this->assertNotContains('Offer a League', $page);

        $this->db()->execute("UPDATE treaties SET treaty_type = 'peace'");
        $page = $this->pages()->diplomacy();
        $this->assertContains('Offer a League', $page, 'the peace row offers the upgrade');
        $this->assertContains('treaty-target', $page, 'and bob stays in the offer form');
        $_POST = ['csrf_token' => $this->csrf->token(), 'back' => '/empire/diplomacy', 'target' => (string)$bob, 'type' => 'league'];
        $this->pages()->act('propose_treaty');
        $this->assertSame('pending', (string)$this->db()->fetchValue("SELECT status FROM treaties WHERE treaty_type = 'league'"));
    }

    public function testACustomTreatyIsOfferedWithItsTerms(): void
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $this->play(['treaties' => $c['treaties'] + ['charter' => ['custom' => ['defend' => [0, 0.5], 'binding_hours' => [0, 72]]]]]);
        $page = $this->pages()->diplomacy();
        $this->assertContains('name="terms[defend]"', $page);
        $this->assertContains('name="terms[binding_hours]"', $page);
        $bob = (int)$this->db()->fetchValue('SELECT MAX(empire_id) FROM empires');
        $_POST = ['csrf_token' => $this->csrf->token(), 'back' => '/empire/diplomacy', 'target' => (string)$bob,
            'type' => 'charter', 'terms' => ['defend' => '0.4', 'binding_hours' => '']];
        $this->pages()->act('propose_treaty');
        $this->assertSame('{"defend":0.4,"binding_hours":0}', (string)$this->db()->fetchValue('SELECT terms FROM treaties'));
        $this->assertContains('40% of the army defends, binding 0 hours', $this->pages()->diplomacy());
    }
}
