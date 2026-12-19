<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\EmpirePagesController;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * The game pages over HTTP, with two players on the `test` ruleset: war (attacks, covert ops and spells, expeditions),
 * diplomacy and alliances, the markets and trade deals, and messages. Every form runs an API action through
 * /empire/act/{action}, so this checks the form fields reach the action and its refusals come back as messages.
 * Needs the test database server (see DbTestCase).
 */
final class GamePagesTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static string $localConfig = '';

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
        $result = (new Migrator(new Database($config), 'test'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_pages_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'test'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
        ]));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$dbName !== null) {
            DbTestCase::dropDatabase(self::$dbName);
            self::$dbName = null;
        }
        @unlink(self::$localConfig);
    }

    public function testFormFieldsBecomeParameters(): void
    {
        $params = EmpirePagesController::params(['target', 'type', 'units', 'note'], [
            'target' => ' 7 ', 'type' => 'raid', 'units' => ['soldier' => '5', 'archer' => '', 'spy' => '0', 'mage' => ' 2 '],
            'note' => '', 'back' => '/empire/war', 'csrf_token' => 'x',
        ]);
        $this->assertSame(['target' => '7', 'type' => 'raid', 'units' => ['soldier' => '5', 'mage' => '2']], $params);
    }

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $s;
    }

    /** Post a form from $page with its CSRF token; returns the page the redirect leads to. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    /** A player signs up, founds an empire, trains forces and plays out of protection. */
    private function player(HttpServer $http, string $name, string $realm): void
    {
        $this->submit($http, '/signup', '/signup', ['username' => $name, 'email' => "$name@example.test",
            'password' => 'password-123', 'password_confirm' => 'password-123']);
        $this->submit($http, '/empire', '/empire/new', ['name' => $realm, 'race' => 'human']);
        $this->submit($http, '/empire', '/empire/train', ['unit' => 'soldier', 'count' => '8']);
        $this->submit($http, '/empire', '/empire/train', ['unit' => 'spy', 'count' => '5']);
        $page = $this->submit($http, '/empire', '/empire/turns', ['action' => '', 'times' => '20']);
        $this->assertContains('You spent 20 turns', $page['body']);
        $this->assertContains('<li>No focus (20 turns).</li>', $page['body']);
    }

    /** The id of the empire named $name, from a page's empire choices. */
    private static function empireId(string $html, string $name): string
    {
        preg_match('/<option value="(\d+)">' . preg_quote($name, '/') . '<\/option>/', $html, $m);
        return $m[1] ?? '';
    }

    public function testTheGamePages(): void
    {
        $admin = $this->server();
        $ann = $this->server();
        $bob = $this->server();
        try {
            $csrf = HttpServer::csrf($admin->request('GET', '/admin/login')['body']);
            $admin->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Page Round', 'days' => '14']);

            $this->assertSame(303, $ann->request('GET', '/empire/war')['status'], 'the pages need a sign-in');
            $this->player($ann, 'ann', 'Annwood');
            $this->player($bob, 'bob', 'Bobshire');

            // The tabs, and the turn form a DailyTurns game keeps.
            $empire = $ann->request('GET', '/empire')['body'];
            // a ruleset that sets no layout or stylesheet: a full-width page, the sections in a grid in the engine's order
            $this->assertContains('<main class="page w-full">', $empire);
            $this->assertNotContains('/ruleset/assets/', $empire, 'the test ruleset has no package to serve a stylesheet');
            foreach (['empire' => '/empire', 'war' => '/empire/war', 'diplomacy' => '/empire/diplomacy', 'market' => '/empire/market',
                'messages' => '/messages'] as $page => $url) {
                $html = $ann->request('GET', $url)['body'];
                $this->assertContains('<div class="sections">', $html, $url);
                $this->assertNotContains('class="columns', $html);
                $this->assertNotContains('style=', $html, "$url has no inline style");
                $this->assertNotContains('<img', str_replace(\RealmForge\Core\Images::engineLogo(), '', $html), "$url shows no picture: the test ruleset sets none");
                preg_match_all('/data-section="([a-z_.]+)"/', $html, $keys);
                $at = array_map(static fn(string $k): int|false => array_search($k, \RealmForge\Core\Sections::KEYS[$page], true), $keys[1]);
                $this->assertTrue($at !== [] && !in_array(false, $at, true), "$url has sections of its page");
                $sorted = $at;
                sort($sorted);
                $this->assertSame($sorted, $at, "$url: the engine's order");
            }
            $this->assertContains('data-section="empire.overview"', $empire);
            $this->assertContains('data-section="empire.buildings"', $empire);
            foreach (['/empire/war', '/empire/diplomacy', '/empire/market', '/messages'] as $tab) {
                $this->assertContains('href="' . $tab . '"', $empire);
            }
            $this->assertNotContains('/empire/plans', $empire, 'no day plans outside a calendar game');
            $this->assertContains('Spend turns', $empire);
            $this->assertContains('Bonuses in force', $empire);
            $this->assertContains('data-fill="count"', $empire, 'an up-to button beside the build and train amounts');
            $this->assertTrue(preg_match('~<script src="/assets/js/site\.js\?v=\d+" defer></script>~', $empire) === 1, 'the versioned script');
            // a form sent twice (a double click, a reload) runs once and shows the first result again
            preg_match('/name="_once" value="([0-9a-f]{32})"/', $empire, $once);
            $turns = static fn(string $html): int => preg_match('#<dt>Turns</dt><dd>(\d+) of#', $html, $t) === 1 ? (int)$t[1] : -1;
            $form = ['csrf_token' => HttpServer::csrf($empire), '_once' => $once[1] ?? '', 'action' => '', 'times' => '1'];
            $firstPost = $ann->request('POST', '/empire/turns', $form);
            $secondPost = $ann->request('POST', '/empire/turns', $form);
            $this->assertSame([303, 303], [$firstPost['status'], $secondPost['status']]);
            $this->assertSame($firstPost['headers']['location'] ?? 'a', $secondPost['headers']['location'] ?? 'b');
            $page = $ann->request('GET', '/empire')['body'];
            $this->assertContains('Already done: that form was sent twice, and it ran only once. You spent 1 turn.', $page);
            $this->assertSame($turns($empire) - 1, $turns($page), 'one turn spent, not two');
            $this->assertContains('Full in ', $empire, 'the time until the stored turns are full');
            $page = $this->submit($ann, '/empire', '/empire/act/turns_reminder', ['back' => '/empire', 'on' => '1']);
            $this->assertContains('Saved your turns reminder.', $page['body']);
            $this->assertContains('Stop the inbox reminder', $page['body']);

            // War: an attack, with its battle report.
            $war = $ann->request('GET', '/empire/war');
            $this->assertSame(200, $war['status']);
            $bobId = self::empireId($war['body'], 'Bobshire');
            $this->assertTrue($bobId !== '', 'the other empire is a target');
            $this->assertSame('', self::empireId($war['body'], 'Annwood'), 'your own empire is not');
            $page = $this->submit($ann, '/empire/war', '/empire/act/attack',
                ['back' => '/empire/war', 'target' => $bobId, 'type' => 'raid', 'units' => ['soldier' => '4', 'spy' => '']]);
            $this->assertContains('The battle with Bobshire is over', $page['body']);
            $this->assertContains('Battle report <span class="age">just now</span>', $page['body']);
            $this->assertNotContains('Battle report', $ann->request('GET', '/empire/war')['body'], 'the report shows once');
            $page = $this->submit($ann, '/empire/war', '/empire/act/attack',
                ['back' => '/empire/war', 'target' => $bobId, 'type' => 'raid', 'units' => ['soldier' => '999']]);
            $this->assertContains('class="notice error"', $page['body'], 'a refusal comes back as an error');
            $page = $this->submit($ann, '/empire/war', '/empire/act/attack', ['back' => '/empire/war', 'type' => 'raid']);
            $this->assertContains('class="notice error"', $page['body'], 'a missing target is refused');

            // A covert op, and a spell on yourself with no target.
            $page = $this->submit($ann, '/empire/war', '/empire/act/cast', ['back' => '/empire/war', 'op' => 'scout', 'target' => $bobId]);
            $this->assertContains('You used Scout', $page['body']);
            $this->assertContains('Bobshire', $page['body']);
            // ... and both reports stay on the page, with their age
            $this->assertContains('<h2>Your reports</h2>', $page['body']);
            $this->assertContains('Scout on Bobshire', $page['body']);
            $this->assertContains('Raid on Bobshire', $page['body']);
            $this->assertContains('<span class="age">just now</span></summary>', $page['body']);
            $page = $this->submit($ann, '/empire/war', '/empire/act/cast', ['back' => '/empire/war', 'op' => 'bless', 'target' => '']);
            $this->assertContains('class="notice error"', $page['body'], 'no mages, so the spell is refused');

            // An expedition, and one with the wrong units, refused with the reason.
            $page = $this->submit($ann, '/empire/war', '/empire/act/send_order',
                ['back' => '/empire/war', 'order' => 'expedition', 'units' => ['spy' => '1']]);
            $this->assertContains('Spy cannot go on the Expedition: only Soldier can.', $page['body']);
            $page = $this->submit($ann, '/empire/war', '/empire/act/send_order',
                ['back' => '/empire/war', 'order' => 'expedition', 'units' => ['soldier' => '2']]);
            $this->assertContains('has set out', $page['body']);
            $this->assertContains('On their way', $page['body']);

            // Diplomacy: an invitation declined (the leader is told), then another accepted.
            $page = $this->submit($ann, '/empire/diplomacy', '/empire/act/create_alliance',
                ['back' => '/empire/diplomacy', 'name' => 'North Pact', 'tag' => 'NP']);
            $this->assertContains('You founded North Pact [NP]', $page['body']);
            $page = $this->submit($ann, '/empire/diplomacy', '/empire/act/invite', ['back' => '/empire/diplomacy', 'empire' => $bobId]);
            $this->assertContains('You invited Bobshire', $page['body']);
            $this->assertContains('Invited, waiting for an answer: Bobshire.', $page['body']);
            $this->assertNotContains('id="invite-empire"', $page['body'], 'no one else to invite');
            $bobPage = $bob->request('GET', '/empire/diplomacy')['body'];
            $this->assertContains('Waiting for your answer', $bobPage);
            $this->assertContains('title="1 invitations and treaty offers waiting for your answer">1<', $bobPage, 'the tab counts it');
            preg_match('/name="alliance" value="(\d+)"/', $bobPage, $m);
            $allianceId = $m[1] ?? '';
            $page = $this->submit($bob, '/empire/diplomacy', '/empire/act/decline_invite', ['back' => '/empire/diplomacy', 'alliance' => $allianceId]);
            $this->assertContains('You turned down the invitation', $page['body']);
            $this->assertNotContains('Waiting for your answer', $page['body']);
            $annPage = $ann->request('GET', '/empire/diplomacy')['body'];
            $this->assertContains('Bobshire turned down your invitation to join North Pact.', $annPage, 'shown under Lately');
            $this->assertContains('title="1 unread messages"', $annPage, 'and sent as a notice');
            $this->submit($ann, '/empire/diplomacy', '/empire/act/invite', ['back' => '/empire/diplomacy', 'empire' => $bobId]);
            $page = $this->submit($bob, '/empire/diplomacy', '/empire/act/join_alliance', ['back' => '/empire/diplomacy', 'alliance' => $allianceId]);
            $this->assertContains('You joined the alliance', $page['body']);
            $this->assertContains('North Pact', $page['body']);

            // ... an ally is no longer a target, and the page says why.
            $war = $ann->request('GET', '/empire/war')['body'];
            $this->assertContains('No empire can be attacked right now.', $war);
            $this->assertContains('ally or treaty partner', $war, 'the target list marks the ally');
            $page = $this->submit($ann, '/empire/war', '/empire/act/target_filters',
                ['back' => '/empire/war', 'hide' => ['friends'], 'sort' => 'land']);
            $this->assertContains('Saved your target filters.', $page['body']);
            $this->assertContains('Your filters hide every empire.', $page['body']);
            $this->assertContains('1 empire is hidden by your filters.', $page['body']);
            $this->assertContains('value="friends" checked', $page['body'], 'the page remembers the filters');
            $this->submit($ann, '/empire/war', '/empire/act/target_filters', ['back' => '/empire/war', 'sort' => 'rank']);
            $this->assertContains('Bobshire is in your alliance, and allies cannot act against each other.', $war);
            $diplomacy = $ann->request('GET', '/empire/diplomacy')['body'];
            $this->assertNotContains('id="war-target"', $diplomacy, 'no war on an ally');
            $this->assertContains('No empire can receive aid from you yet', $diplomacy, 'aid needs a treaty');

            // ... a treaty offered and accepted, after which aid can go.
            $page = $this->submit($ann, '/empire/diplomacy', '/empire/act/propose_treaty',
                ['back' => '/empire/diplomacy', 'target' => $bobId, 'type' => 'peace']);
            $this->assertContains('You offered Bobshire a Peace.', $page['body']);
            $this->assertContains('offered, waiting for their answer', $page['body']);
            $this->assertNotContains('id="treaty-target"', $page['body'], 'no second offer to the same empire');
            $bobPage = $bob->request('GET', '/empire/diplomacy')['body'];
            $this->assertContains('<strong>Annwood</strong> offers you a Peace', $bobPage);
            preg_match('/action="\/empire\/act\/accept_treaty".*?name="treaty" value="(\d+)"/s', $bobPage, $m);
            $page = $this->submit($bob, '/empire/diplomacy', '/empire/act/accept_treaty', ['back' => '/empire/diplomacy', 'treaty' => $m[1] ?? '']);
            $this->assertContains('The treaty is in force', $page['body']);
            $this->assertContains('Bobshire accepted your Peace;', $ann->request('GET', '/empire/diplomacy')['body']);
            $page = $this->submit($ann, '/empire/diplomacy', '/empire/act/send_aid',
                ['back' => '/empire/diplomacy', 'target' => $bobId, 'resources' => ['gold' => '10', 'food' => '']]);
            $this->assertContains('Your aid is on its way to Bobshire', $page['body']);
            $this->assertContains('Annwood sent you aid: 10 Gold.', $bob->request('GET', '/empire/diplomacy')['body']);

            // Market: buy from the world market, list goods, and offer a deal.
            $market = $ann->request('GET', '/empire/market');
            $this->assertSame(200, $market['status']);
            $this->assertContains('World market', $market['body']);
            $page = $this->submit($ann, '/empire/market', '/empire/act/market_buy', ['back' => '/empire/market', 'resource' => 'food', 'amount' => '5']);
            $this->assertContains('You bought 5 Food', $page['body']);
            $page = $this->submit($ann, '/empire/market', '/empire/act/list_goods',
                ['back' => '/empire/market', 'resource' => 'food', 'amount' => '3', 'price' => '4']);
            $this->assertContains('up for sale', $page['body']);
            $bobMarket = $bob->request('GET', '/empire/market')['body'];
            preg_match('/name="order" value="(\d+)"/', $bobMarket, $m);
            $page = $this->submit($bob, '/empire/market', '/empire/act/buy_listing',
                ['back' => '/empire/market', 'order' => $m[1] ?? '', 'amount' => '3']);
            $this->assertContains('You bought 3', $page['body']);
            $page = $this->submit($ann, '/empire/market', '/empire/act/offer_deal',
                ['back' => '/empire/market', 'target' => $bobId, 'gives' => ['gold' => '20'], 'wants' => ['food' => '10']]);
            $this->assertContains('You offered Bobshire a deal', $page['body']);
            $this->assertContains('waiting for their answer', $page['body']);
            $bobMarket = $bob->request('GET', '/empire/market')['body'];
            $this->assertContains('title="1 trade deals waiting for your answer">1<', $bobMarket);
            $this->assertContains('<strong>Annwood</strong> offers 20 Gold for your', $bobMarket);
            preg_match('/action="\/empire\/act\/decline_deal".*?name="deal" value="(\d+)"/s', $bobMarket, $m);
            $page = $this->submit($bob, '/empire/market', '/empire/act/decline_deal', ['back' => '/empire/market', 'deal' => $m[1] ?? '']);
            $this->assertContains('You declined the deal', $page['body']);
            $this->assertContains('Bobshire turned down your trade deal', $ann->request('GET', '/empire/market')['body']);

            // Messages: a thread of a message and its reply, the notices thread, and deleting.
            $mail = $ann->request('GET', '/messages')['body'];
            $this->assertContains('rows="12"', $mail, 'a roomy message box');
            $this->assertContains('>Notices</a>', $mail);
            preg_match('/<option value="(\d+)">Bobshire<\/option>/', $mail, $m);
            $page = $this->submit($ann, '/messages', '/empire/act/send_message',
                ['back' => '/messages', 'to' => $m[1] ?? '', 'subject' => 'Hello', 'body' => "Well met.\nTruce?"]);
            $this->assertContains('Your message to Bobshire is sent', $page['body']);
            $mail = $bob->request('GET', '/messages')['body'];
            preg_match('/href="\/messages\/(\d+)">Hello</', $mail, $m);
            $thread = $m[1] ?? '0';
            $this->assertContains('Annwood (ann)', $mail);
            $read = $bob->request('GET', '/messages/' . $thread);
            $this->assertSame(200, $read['status']);
            $this->assertContains('Well met.<br />', $read['body']);
            $page = $this->submit($bob, '/messages/' . $thread, '/empire/act/reply_message',
                ['back' => '/messages/' . $thread, 'thread' => $thread, 'body' => 'Agreed.']);
            $this->assertContains('Your reply is sent', $page['body']);
            $this->assertTrue(strpos($page['body'], 'Well met.') < strpos($page['body'], 'Agreed.'), 'oldest first');
            $this->assertSame(404, $ann->request('GET', '/messages/99999')['status']);
            $page = $this->submit($bob, '/messages/' . $thread, '/empire/act/delete_thread', ['back' => '/messages', 'thread' => $thread]);
            $this->assertContains('The conversation is deleted', $page['body']);
            $this->assertNotContains('>Hello<', $page['body']);

            // Guards: an unknown or read-only action, a stale form, and a page outside the list to go back to.
            $csrf = HttpServer::csrf($ann->request('GET', '/empire/war')['body']);
            $this->assertSame(404, $ann->request('POST', '/empire/act/nope', ['csrf_token' => $csrf])['status']);
            $this->assertSame(404, $ann->request('POST', '/empire/act/inbox', ['csrf_token' => $csrf])['status']);
            $stale = $ann->request('POST', '/empire/act/declare_war', ['csrf_token' => 'bad', 'target' => $bobId, 'back' => '/empire/war']);
            $this->assertSame('/empire/war', $stale['headers']['location'] ?? '');
            $this->assertContains('The form expired', $ann->request('GET', '/empire/war')['body']);
            $away = $ann->request('POST', '/empire/act/end_war', ['csrf_token' => $csrf, 'target' => $bobId, 'back' => 'https://example.test/']);
            $this->assertSame('/empire', $away['headers']['location'] ?? '');
        } finally {
            $admin->stop();
            $ann->stop();
            $bob->stop();
        }
    }
}
