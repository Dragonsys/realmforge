<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Services\Migrator;

/**
 * The Round settings page (/round) and GET /api/v1/round over HTTP, on a server running the `test` ruleset
 * (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 2): the page is public, says so when no round runs, and shows the same
 * sections and numbers as the API. Needs the test database server (see DbTestCase).
 */
final class RoundPageTest extends TestCase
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
        self::$localConfig = sys_get_temp_dir() . '/rf_round_' . bin2hex(random_bytes(4)) . '.php';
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

    /** Post a form from $page with its CSRF token; returns the page the redirect leads to. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    /** @return array{status:int, json:mixed} */
    private function api(HttpServer $http, string $path, string $token): array
    {
        $r = $http->request('GET', '/api/v1' . $path, [], $token === '' ? [] : ['Authorization' => "Bearer $token"]);
        return ['status' => $r['status'], 'json' => json_decode($r['body'], true)];
    }

    public function testThePageAndTheApiShowTheRoundsSettings(): void
    {
        $http = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $http->start();
        $admin = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $admin->start();
        try {
            // no round yet: the page is public and says so; the menu has the link
            $page = $http->request('GET', '/round');
            $this->assertSame(200, $page['status'], 'no sign-in needed');
            $this->assertContains('<h1>Round settings</h1>', $page['body']);
            $this->assertContains('No round is running right now', $page['body']);
            $this->assertContains('<a href="/round">Round</a>', $page['body'], 'a menu link');
            $this->assertNotContains('<dl class="facts">', $page['body']);
            $this->assertNotContains('style=', $page['body'], 'no inline styles');

            $this->submit($http, '/signup', '/signup', ['username' => 'rita', 'email' => 'rita@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $made = $this->submit($http, '/account/tokens', '/account/tokens', ['name' => 'reader']);
            $this->assertSame(1, preg_match('/rf_[0-9a-f]{40}/', $made['body'], $m));
            $token = $m[0];
            $this->assertSame(401, $this->api($http, '/round', '')['status'], 'the API needs a token');
            $none = $this->api($http, '/round', $token);
            $this->assertSame([200, null, []], [$none['status'], $none['json']['round'], $none['json']['sections']]);

            // an admin starts a round
            $csrf = HttpServer::csrf($admin->request('GET', '/admin/login')['body']);
            $admin->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Settings Round', 'days' => '14']);

            $page = $http->request('GET', '/round')['body'];
            $this->assertNotContains('No round is running', $page);
            foreach (['The round', 'Pace', 'Limits', 'What is switched on'] as $title) {
                $this->assertContains("<h2>$title</h2>", $page);
            }
            foreach (['Join', 'How it ends', 'Falling'] as $title) {
                $this->assertNotContains("<h2>$title", $page, 'the test ruleset has no ' . $title . ' rules');
            }
            $this->assertContains('<dt>Name</dt><dd>Settings Round</dd>', $page);
            $this->assertContains('<dt>Turns a day</dt><dd>24 a day</dd>', $page);
            $this->assertContains('<dt>Attack types</dt><dd>Raid, Volley</dd>', $page);
            $this->assertContains('<dt>Score a target needs</dt><dd>At least 25% of your score</dd>', $page);
            $this->assertContains('<dt>Bank</dt><dd>Off</dd>', $page);
            $this->assertNotContains('style=', $page);
            $this->assertNotContains('<script>', $page);

            // the API gives the same sections, rows and numbers
            $api = $this->api($http, '/round', $token);
            $this->assertSame(200, $api['status']);
            $this->assertSame('Settings Round', $api['json']['round']['name']);
            $sections = $api['json']['sections'];
            $this->assertSame(['round', 'pace', 'limits', 'features'], array_column($sections, 'key'));
            $this->assertSame('Pace', $sections[1]['title']);
            $rows = [];
            foreach ($sections[1]['rows'] as $row) {
                $this->assertSame(['key', 'label', 'value', 'data'], array_keys($row));
                $rows[$row['key']] = $row;
            }
            $this->assertSame(['24 a day', 24, 'Turns a day'], [$rows['turns_per_day']['value'], $rows['turns_per_day']['data'], $rows['turns_per_day']['label']]);
            foreach ($sections as $section) {
                foreach ($section['rows'] as $row) {
                    if ($row['key'] === 'ends') {
                        continue; // a countdown: the page and the API are read a moment apart, so it may tick between them
                    }
                    $this->assertContains('<dt>' . htmlspecialchars($row['label'], ENT_QUOTES) . '</dt><dd>'
                        . htmlspecialchars($row['value'], ENT_QUOTES) . '</dd>', $page, 'the page shows ' . $section['key'] . '/' . $row['key']);
                }
            }
        } finally {
            $http->stop();
            $admin->stop();
        }
    }
}
