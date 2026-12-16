<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * The switches for alliances, aid and messages between players (docs/ENGINE_PLAN.md 0.4.0 part 6) over HTTP, on a server
 * running the `test` ruleset, which keeps all three on. The admin starts a round with the round modifiers `no_alliances`,
 * `no_aid` and `no_messages`, which turn them off: the Round page says so, the Diplomacy page loses the alliance and aid
 * sections (and keeps treaties and wars), a post for any of their forms is a 404, the Messages page keeps the game's
 * notices read only, and the API refuses the actions and leaves the alliance out of `me`. Needs the test database server.
 */
final class FeatureSwitchesPageTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_switches_' . bin2hex(random_bytes(4)) . '.php';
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

    /** @param array<string,mixed>|null $params @return array{status:int, json:mixed} */
    private function api(HttpServer $http, string $method, string $path, string $token, ?array $params = null): array
    {
        $r = $http->request($method, '/api/v1' . $path, $params === null ? [] : (string)json_encode($params), ['Authorization' => "Bearer $token"]);
        return ['status' => $r['status'], 'json' => json_decode($r['body'], true)];
    }

    private function player(HttpServer $http, string $name, string $realm): void
    {
        $this->submit($http, '/signup', '/signup', ['username' => $name, 'email' => "$name@example.test",
            'password' => 'password-123', 'password_confirm' => 'password-123']);
        $this->submit($http, '/empire', '/empire/new', ['name' => $realm, 'race' => 'human']);
    }

    private static function empireId(string $html, string $name): string
    {
        preg_match('/<option value="(\d+)">' . preg_quote($name, '/') . '<\/option>/', $html, $m);
        return $m[1] ?? '';
    }

    public function testTheRoundModifiersSwitchThemOff(): void
    {
        $admin = $this->server();
        $ann = $this->server();
        $bob = $this->server();
        try {
            $csrf = HttpServer::csrf($admin->request('GET', '/admin/login')['body']);
            $admin->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);

            // the start form offers them, with words
            $form = $admin->request('GET', '/admin')['body'];
            foreach (['no_alliances' => ['No alliances', 'Empires cannot form alliances.'],
                'no_aid' => ['No aid', 'Partners cannot send each other aid.'],
                'no_messages' => ['No messages', 'Players cannot write to each other;']] as $key => [$name, $text]) {
                $this->assertContains('<input id="round-mod-' . $key . '" type="checkbox" name="modifiers[]" value="' . $key . '">', $form);
                $this->assertContains($name, $form);
                $this->assertContains($text, $form);
            }
            $started = $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Quiet Round', 'days' => '14',
                'modifiers' => ['no_alliances', 'no_aid', 'no_messages']]);
            $this->assertContains('The round has started', $started['body']);
            $this->assertContains('<li><strong>No alliances</strong>: Empires cannot form alliances.</li>', $started['body']);
            $this->assertContains('<li><strong>No aid</strong>: Partners cannot send each other aid.</li>', $started['body']);
            $this->assertContains('<li><strong>No messages</strong>: ', $started['body']);

            // the Round page and the API's round list it
            $round = $ann->request('GET', '/round')['body'];
            $this->assertContains('<dt>Alliances</dt><dd>Off</dd>', $round);
            $this->assertContains('<dt>Aid between partners</dt><dd>Off</dd>', $round);
            $this->assertContains('<dt>Messages between players</dt><dd>Off</dd>', $round);
            $this->assertContains('<dt>Treaties</dt><dd>On</dd>', $round, 'the rest of diplomacy stays');
            $this->assertNotContains('<dt>Alliance size</dt>', $round, 'the size of an alliance is ignored without alliances');

            $this->player($ann, 'ann', 'Annwood');
            $this->player($bob, 'bob', 'Bobshire');

            // Diplomacy: no alliance and no aid, but treaties and wars
            $page = $ann->request('GET', '/empire/diplomacy');
            $this->assertSame(200, $page['status']);
            foreach (['<h2>Treaties</h2>', '<h2>Wars</h2>'] as $part) {
                $this->assertContains($part, $page['body']);
            }
            foreach (['<h2>Alliance</h2>', 'create_alliance', 'join_alliance', 'Send aid', 'send_aid', 'Found an alliance'] as $gone) {
                $this->assertNotContains($gone, $page['body'], "$gone is gone");
            }
            $empire = $ann->request('GET', '/empire')['body'];
            $this->assertContains('href="/empire/diplomacy"', $empire, 'the tab stays: there are treaties and wars');
            $this->assertContains('href="/messages"', $empire, 'and the inbox');
            $bobId = self::empireId($page['body'], 'Bobshire');
            $this->assertTrue($bobId !== '');

            // a post for any of the forms is a 404, with nothing done
            $token = HttpServer::csrf($ann->request('GET', '/empire/diplomacy')['body']);
            foreach (['create_alliance' => ['name' => 'Iron Pact', 'tag' => 'IRON'], 'invite' => ['empire' => $bobId],
                'join_alliance' => ['alliance' => '1'], 'decline_invite' => ['alliance' => '1'], 'leave_alliance' => [],
                'remove_member' => ['empire' => $bobId], 'send_aid' => ['target' => $bobId, 'resources' => ['gold' => '10']],
                'send_message' => ['to' => '2', 'subject' => 'Hi', 'body' => 'Hello'], 'reply_message' => ['thread' => '1', 'body' => 'Hello']] as $action => $fields) {
                $r = $ann->request('POST', "/empire/act/$action", ['csrf_token' => $token, 'back' => '/empire/diplomacy'] + $fields);
                $this->assertSame(404, $r['status'], "$action is a 404");
                $this->assertContains('There is no such action.', $r['body']);
            }
            // an action that stays still works from the same page
            $offered = $this->submit($ann, '/empire/diplomacy', '/empire/act/propose_treaty', ['back' => '/empire/diplomacy', 'target' => $bobId, 'type' => 'peace']);
            $this->assertContains('offered, waiting for their answer', $offered['body']);

            // Messages: the inbox stays for the game's notices, with nothing to write or answer
            $inbox = $bob->request('GET', '/messages');
            $this->assertSame(200, $inbox['status']);
            $this->assertContains('Notices', $inbox['body'], 'the treaty offer came as a notice');
            $this->assertNotContains('New message', $inbox['body']);
            $this->assertNotContains('send_message', $inbox['body']);
            $this->assertContains('Players cannot write to each other in this game', $inbox['body']);
            $this->assertContains('class="badge"', $inbox['body'], 'the unread count stays');
            preg_match('#href="/messages/(\d+)"#', $inbox['body'], $m);
            $thread = $bob->request('GET', '/messages/' . ($m[1] ?? '0'));
            $this->assertSame(200, $thread['status']);
            $this->assertContains('Annwood offers you a', $thread['body']);
            $this->assertNotContains('reply_message', $thread['body']);
            $this->assertContains('delete_thread', $thread['body'], 'it can still be deleted');

            // the API
            $made = $this->submit($ann, '/account/tokens', '/account/tokens', ['name' => 'writer']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $made['body'], $t));
            $me = $this->api($ann, 'GET', '/me', $t[0]);
            $this->assertSame(200, $me['status']);
            $this->assertFalse(array_key_exists('alliance', $me['json']), 'me has no alliance');
            $this->assertTrue(array_key_exists('treaties', $me['json']) && array_key_exists('unread_messages', $me['json']));
            foreach (['create_alliance' => ['name' => 'Iron Pact', 'tag' => 'IRON', 'error' => 'alliances_off'],
                'leave_alliance' => ['error' => 'alliances_off'],
                'send_aid' => ['target' => (int)$bobId, 'resources' => ['gold' => 10], 'error' => 'aid_off'],
                'send_message' => ['to' => 2, 'subject' => 'Hi', 'body' => 'Hello', 'error' => 'messages_off'],
                'reply_message' => ['thread' => 1, 'body' => 'Hello', 'error' => 'messages_off']] as $action => $params) {
                $error = $params['error'];
                unset($params['error']);
                $r = $this->api($ann, 'POST', "/actions/$action", $t[0], $params);
                $this->assertSame([422, $error], [$r['status'], $r['json']['error'] ?? null], "$action refused with $error");
            }
            $this->assertSame(200, $this->api($ann, 'GET', '/round', $t[0])['status']);
            $this->assertSame(200, $this->api($ann, 'POST', '/actions/inbox', $t[0], [])['status'], 'the inbox is still read');
        } finally {
            $admin->stop();
            $ann->stop();
            $bob->stop();
        }
    }
}
