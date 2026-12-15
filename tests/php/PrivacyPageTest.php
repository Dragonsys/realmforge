<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\PrivacyController;
use RealmForge\Core\AdminAuth;
use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Csrf;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\PrivacyPolicy;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Services\Migrator;

/**
 * The Privacy Policy (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 1) over HTTP, on a server running the `test` ruleset:
 * the page is public, shows the engine's default until the admin writes one, shows the admin's edit as plain
 * escaped text, goes back to the default when the text is emptied, and is linked from the footer and the sign-up form.
 * The per-language fallback is checked in the process. Needs the test database server (see DbTestCase).
 */
final class PrivacyPageTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static ?Database $db = null;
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
        self::$db = new Database($config);
        $result = (new Migrator(self::$db, 'test'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_privacy_' . bin2hex(random_bytes(4)) . '.php';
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

    private function adminSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
    }

    /** Post a form from $page with its CSRF token; returns the page the redirect leads to. */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    public function testTheDefaultPageIsPublicAndTheFooterAndSignUpLinkToIt(): void
    {
        $http = $this->server();
        try {
            // signed out, with no round running
            $page = $http->request('GET', '/privacy');
            $this->assertSame(200, $page['status']);
            $this->assertContains('<h1>Privacy Policy</h1>', $page['body']);
            $this->assertContains('This page says what Test Realm keeps about you', $page['body'], 'the default names the game');
            foreach (['your email address', 'last signed in', 'realmforge_session', 'internet address', 'API token', 'Your messages'] as $topic) {
                $this->assertContains($topic, $page['body'], "the default covers: $topic");
            }
            $this->assertNotContains('Last updated', $page['body'], 'the default has no date');
            $this->assertNotContains('style=', $page['body'], 'no inline styles');

            // the footer: one small line with the version, the year, the source, the licence and the privacy link
            $this->assertSame(1, preg_match('#<footer class="site-footer">(.*?)</footer>#s', $page['body'], $m));
            $line = trim((string)preg_replace('/\s+/', ' ', strip_tags($m[1])));
            $this->assertSame('RealmForge ' . \RealmForge\Version::VERSION . ' | © ' . gmdate('Y') . ' | Source code (CC BY-NC-SA 4.0) | Privacy', $line);
            $this->assertContains('<a href="/privacy">Privacy</a>', $m[1]);
            $this->assertContains('href="https://github.com/Dragonsys/realmforge"', $m[1]);
            $this->assertContains('href="https://creativecommons.org/licenses/by-nc-sa/4.0/"', $m[1]);

            // every other page has it too, and the sign-up form links to the page
            $this->assertContains('<a href="/privacy">Privacy</a>', $http->request('GET', '/')['body']);
            $signup = $http->request('GET', '/signup')['body'];
            $this->assertContains('<a href="/privacy">Read the Privacy Policy', $signup);

            // a signed-in player reads it too
            $this->submit($http, '/signup', '/signup', ['username' => 'pia', 'email' => 'pia@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $this->assertContains('<h1>Privacy Policy</h1>', $http->request('GET', '/privacy')['body']);
        } finally {
            $http->stop();
        }
    }

    public function testOnlyTheAdminReachesThePrivacyEditor(): void
    {
        $http = $this->server();
        try {
            $this->assertSame(303, $http->request('GET', '/admin/privacy')['status'], 'signed out: sent to the sign-in');
            $csrf = HttpServer::csrf($http->request('GET', '/signup')['body']);
            $post = $http->request('POST', '/admin/privacy/en', ['csrf_token' => $csrf, 'body' => 'Mine']);
            $this->assertSame('/admin/login', $post['headers']['location'] ?? '');
            $this->submit($http, '/signup', '/signup', ['username' => 'quin', 'email' => 'quin@example.test',
                'password' => 'password-123', 'password_confirm' => 'password-123']);
            $this->assertSame(303, $http->request('GET', '/admin/privacy')['status'], 'a player is not the admin');
            $csrf = HttpServer::csrf($http->request('GET', '/privacy')['body']);
            $this->assertSame('/admin/login', $http->request('POST', '/admin/privacy/en', ['csrf_token' => $csrf, 'body' => 'Mine'])['headers']['location'] ?? '');
            $this->assertNotContains('Mine', $http->request('GET', '/privacy')['body'], 'nothing was saved');
        } finally {
            $http->stop();
        }
    }

    public function testTheAdminsTextShowsEscapedInParagraphsAndAnEmptySaveRestoresTheDefault(): void
    {
        $http = $this->server();
        try {
            $this->adminSignIn($http);
            $edit = $http->request('GET', '/admin/privacy');
            $this->assertSame(200, $edit['status']);
            $this->assertContains('<a href="/admin/privacy" aria-current="page">Privacy</a>', $edit['body'], 'a menu entry');
            $this->assertContains('name="csrf_token"', $edit['body'], 'the form has its token');
            $this->assertContains('No text of your own: the default shows.', $edit['body']);
            $this->assertContains('This page says what Test Realm keeps about you', $edit['body'], 'the default is there to copy');

            // a form without its token changes nothing
            $http->request('POST', '/admin/privacy/en', ['body' => 'No token']);
            $this->assertNotContains('No token', $http->request('GET', '/privacy')['body']);

            $text = "We keep your <script>alert(1)</script> & \"name\".\n\nSecond paragraph,\nsecond line.\n\n<b>Contact</b>: me@example.test";
            $saved = $this->submit($http, '/admin/privacy', '/admin/privacy/en', ['body' => $text]);
            $this->assertContains("The Privacy Policy (en) is saved.", $saved['body']);
            $page = $http->request('GET', '/privacy')['body'];
            $this->assertContains('<p>We keep your &lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;name&quot;.</p>', $page);
            $this->assertContains("<p>Second paragraph,<br>\nsecond line.</p>", $page);
            $this->assertContains('<p>&lt;b&gt;Contact&lt;/b&gt;: me@example.test</p>', $page);
            $this->assertNotContains('<script>alert', $page, 'no markup gets through');
            $this->assertNotContains('<b>', $page);
            $this->assertNotContains('This page says what Test Realm keeps', $page, 'the edit replaces the default');
            $this->assertContains('Last updated ' . gmdate('Y-m-d') . ' (UTC).', $page);
            $this->assertContains('<a href="/privacy">Privacy</a>', $page, 'the footer still links');
            $form = $http->request('GET', '/admin/privacy')['body'];
            $this->assertContains('&lt;script&gt;alert(1)&lt;/script&gt;', $form, 'the form shows the stored text, escaped');
            $this->assertContains('Your text, saved ' . gmdate('Y-m-d'), $form);

            // an unknown language is refused and a too long text saves nothing
            $this->submit($http, '/admin/privacy', '/admin/privacy/de', ['body' => 'Hallo']);
            $this->assertNotContains('Hallo', $http->request('GET', '/privacy')['body']);
            $long = $this->submit($http, '/admin/privacy', '/admin/privacy/en', ['body' => str_repeat('x', PrivacyPolicy::MAX_BYTES + 1)]);
            $this->assertContains('at most ' . PrivacyPolicy::MAX_BYTES . ' bytes', $long['body']);
            $this->assertContains('Second paragraph', $http->request('GET', '/privacy')['body'], 'the earlier text stays');

            // an empty save goes back to the default
            $cleared = $this->submit($http, '/admin/privacy', '/admin/privacy/en', ['body' => "  \r\n  "]);
            $this->assertContains('the default Privacy Policy shows again', $cleared['body']);
            $page = $http->request('GET', '/privacy')['body'];
            $this->assertContains('This page says what Test Realm keeps about you', $page);
            $this->assertNotContains('Second paragraph', $page);
            $this->assertNull((new PrivacyPolicy(self::$db, new Clock()))->get('en'), 'the row is gone');
        } finally {
            $http->stop();
        }
    }

    public function testALanguageWithNoTextOfItsOwnShowsTheDefault(): void
    {
        $dir = sys_get_temp_dir() . '/rf_privacy_lang_' . bin2hex(random_bytes(4));
        mkdir("$dir/engine", 0777, true);
        file_put_contents("$dir/engine/de.php", "<?php return ['privacy.title' => 'Datenschutz', 'privacy.updated' => 'Stand {date}.',"
            . " 'privacy.default' => 'Standardtext von {name}.', 'footer.privacy' => 'Datenschutz'];");
        $db = self::$db;
        $clock = new Clock(1_800_000_000);
        $policy = new PrivacyPolicy($db, $clock);
        $csrf = new Csrf(new Session());
        $session = new Session();
        $show = function (string $locale) use ($db, $dir, $policy, $csrf, $session): string {
            $lang = new Lang('test', $locale, $dir);
            $view = new View(['gameName' => 'Test Realm', 'admin' => false, 'csrf' => $csrf, 'lang' => $lang, 'privacyPage' => true]);
            $controller = new PrivacyController($view, new AdminAuth($session, [], null), $csrf, $session, $policy, $lang, 'test', 'Test Realm');
            return $controller->show();
        };
        try {
            $policy->save('en', 'Only the English text.');
            $this->assertContains('Standardtext von Test Realm.', $show('de'), 'German has no text of its own: the default');
            $this->assertNotContains('Only the English text.', $show('de'));
            $this->assertContains('Only the English text.', $show('en'));

            $policy->save('de', "Eigener Text\n\nZweiter Absatz");
            $de = $show('de');
            $this->assertContains('<p>Eigener Text</p>', $de);
            $this->assertContains('Stand 2027-01-15.', $de);
            $this->assertNotContains('Standardtext', $de);
            $this->assertContains('Only the English text.', $show('en'), 'English keeps its own');

            $this->assertFalse($policy->save('de', ''), 'an empty text goes back to the default');
            $this->assertContains('Standardtext von Test Realm.', $show('de'));
            $this->assertThrows(GameError::class, fn() => $policy->save('English', 'x'));
            $this->assertThrows(GameError::class, fn() => $policy->save('en', "bad \xB1 bytes"));
        } finally {
            $policy->save('en', '');
            $policy->save('de', '');
            @unlink("$dir/engine/de.php");
            @rmdir("$dir/engine");
            @rmdir($dir);
        }
    }
}
