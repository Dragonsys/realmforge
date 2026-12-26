<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Modules;
use RealmForge\Core\NavigationSettings;
use RealmForge\Services\Migrator;

require_once __DIR__ . '/ModuleImagesTest.php'; // copy() and remove() for a folder

/**
 * The footer's module links over HTTP (docs/MODULES.md, #188), on a server running the `hearthvale` ruleset with the fixtures
 * tests/modules/footera and footerb: the links on a visitor's, a player's, an error and an admin page (escaped, after Privacy),
 * who the context's player is, and the admin's Navigation page, which hides and orders the footer's links apart from the
 * bar's, keeps its choices as footer_hide and footer_order, and drops the list of a module that is switched off. A site with no
 * footer links looks as it did. Needs the test database server.
 */
final class FooterLinksPageTest extends TestCase
{
    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static ?Database $db = null;
    private static string $dir = '';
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
        $result = (new Migrator(self::$db, 'hearthvale'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$dir = sys_get_temp_dir() . '/rf_footpage_' . bin2hex(random_bytes(4));
        foreach (['footera', 'footerb'] as $module) {
            ModuleImagesTest::copy(__DIR__ . "/../modules/$module", self::$dir . "/$module");
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_footpage_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'hearthvale'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
            'modules' => ['dir' => self::$dir, 'verify' => false],
        ]));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$dbName !== null) {
            DbTestCase::dropDatabase(self::$dbName);
            self::$dbName = null;
        }
        @unlink(self::$localConfig);
        ModuleImagesTest::remove(self::$dir);
    }

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $s;
    }

    private function modules(): Modules
    {
        return new Modules(self::$db ?? throw new \LogicException('no database'), new Clock(),
            ['modules' => ['dir' => self::$dir, 'verify' => false]], 'empire', 'hearthvale');
    }

    /** Post a form from $page with its CSRF token; returns the page the redirect leads to. @param array<string,mixed> $fields */
    private function submit(HttpServer $http, string $page, string $action, array $fields): array
    {
        $csrf = HttpServer::csrf($http->request('GET', $page)['body']);
        $posted = $http->request('POST', $action, ['csrf_token' => $csrf] + $fields);
        $this->assertSame(303, $posted['status'], "POST $action redirects");
        return $http->request('GET', $posted['headers']['location'] ?? '/');
    }

    private function adminSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
    }

    /** The footer's text on a page as one line. */
    private function footer(string $html): string
    {
        $this->assertSame(1, preg_match('#<footer class="site-footer">(.*?)</footer>#s', $html, $m), 'the footer');
        return trim((string)preg_replace('/\s+/', ' ', $m[1]));
    }

    /** The footer's links only: their text, in order. @return list<string> */
    private function labels(string $html): array
    {
        preg_match_all('#<a [^>]*>([^<]*)</a>#', $this->footer($html), $m);
        return array_map(html_entity_decode(...), $m[1]);
    }

    /** The top bar's links: their text, in order. @return list<string> */
    private function bar(string $html): array
    {
        $this->assertSame(1, preg_match('#<header class="site-header">.*?<nav>(.*?)</nav>#s', $html, $m), 'the top bar');
        preg_match_all('#<a [^>]*>([^<]*)</a>#', $m[1], $all);
        return array_map(html_entity_decode(...), $all[1]);
    }

    public function testModulesFooterLinksAreOnEveryPageAndTheContextIsThePlayer(): void
    {
        $visitor = $this->server();
        $ann = $this->server();
        $admin = $this->server();
        try {
            // no module: the footer is the one it always was, with no list on the admin's form
            $before = $this->footer($visitor->request('GET', '/')['body']);
            $this->assertSame(['Privacy'], array_slice($this->labels($visitor->request('GET', '/')['body']), -1));
            $this->assertNotContains('/m/foot', $before);
            $this->adminSignIn($admin);
            $this->assertNotContains('Footer links', $admin->request('GET', '/admin/navigation')['body']);

            foreach (['footera', 'footerb'] as $name) {
                $this->modules()->install($name);
                $this->modules()->enable($name);
            }
            $home = $visitor->request('GET', '/')['body'];
            $this->assertSame(['Privacy', 'Rules & <terms>', 'Visitor', 'Second'], array_slice($this->labels($home), -4),
                'after Privacy, in the order the modules gave');
            $this->assertContains('<a href="/privacy">Privacy</a> <span class="bar" aria-hidden="true">|</span> '
                . '<a href="/m/footera">Rules &amp; &lt;terms&gt;</a> <span class="bar" aria-hidden="true">|</span> '
                . '<a href="/m/footera/visitor">Visitor</a> <span class="bar" aria-hidden="true">|</span> <a href="/m/footerb">Second</a> </p>',
                $this->footer($home), 'separated like the other items, and escaped');
            $this->assertNotContains('<terms>', $home);

            // a visitor's pages and an error page
            foreach (['/rankings', '/news', '/login', '/privacy', '/no-such-page'] as $path) {
                $this->assertSame(['Rules & <terms>', 'Visitor', 'Second'], array_slice($this->labels($visitor->request('GET', $path)['body']), -3), $path);
            }

            // a signed-in player: the context carries the player
            $this->submit($ann, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test', 'password' => 'password-123',
                'password_confirm' => 'password-123']);
            foreach (['/', '/rankings', '/account/preferences', '/account/tokens'] as $path) {
                $this->assertSame(['Rules & <terms>', 'Player ann', 'Second'], array_slice($this->labels($ann->request('GET', $path)['body']), -3), $path);
            }

            // the admin's pages share the footer
            foreach (['/admin', '/admin/navigation', '/admin/modules'] as $path) {
                $this->assertSame(['Rules & <terms>', 'Visitor', 'Second'], array_slice($this->labels($admin->request('GET', $path)['body']), -3), $path);
            }

            // the bar did not change, but for the module's own link
            $this->assertSame(1, count(array_keys($this->bar($home), 'Menu A')));
            $this->assertFalse(in_array('Second', $this->bar($home), true), 'a module with no bar link has none there');
        } finally {
            $visitor->stop();
            $ann->stop();
            $admin->stop();
        }
    }

    public function testTheAdminHidesAndOrdersFooterLinksApartFromTheBar(): void
    {
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $this->modules()->install('footera');
            $this->modules()->enable('footera');
            $this->modules()->install('footerb');
            $this->modules()->enable('footerb');
            $this->adminSignIn($admin);
            $settings = new NavigationSettings(self::$db ?? throw new \LogicException('no database'), new Clock());
            $settings->clear();
            $barAtFirst = $this->bar($visitor->request('GET', '/')['body']);

            $form = $admin->request('GET', '/admin/navigation')['body'];
            $this->assertContains('<h2>Footer links</h2>', $form);
            $this->assertContains('name="footer_show[module:footera]" value="1" checked', $form);
            $this->assertContains('name="footer_show[module:footerb]" value="1" checked', $form);
            $this->assertContains('name="footer_position[module:footera]" value="1"', $form);
            $this->assertContains('name="footer_position[module:footerb]" value="2"', $form);
            $this->assertContains('name="show[module:footera]" value="1" checked', $form, 'the bar has its own row for the same key');
            $this->assertNotContains('name="show[module:footerb]"', $form, 'a module with no link in the bar has none there');

            // put footerb first
            $saved = $this->submit($admin, '/admin/navigation', '/admin/navigation', ['show' => $this->barShown($form), 'position' => $this->barPositions($form),
                'footer_show' => ['module:footera' => '1', 'module:footerb' => '1'], 'footer_position' => ['module:footera' => '2', 'module:footerb' => '1']]);
            $this->assertContains('The navigation is saved.', $saved['body']);
            $this->assertSame(['Second', 'Rules & <terms>', 'Visitor'], array_slice($this->labels($visitor->request('GET', '/')['body']), -3));
            $stored = $settings->get() ?? [];
            $this->assertSame([], $stored['footer_hide'] ?? null);
            $this->assertSame(['module:footerb', 'module:footera'], $stored['footer_order'] ?? null);
            $this->assertSame($barAtFirst, $this->bar($visitor->request('GET', '/')['body']), 'the bar is as it was');
            $this->assertContains('name="footer_position[module:footerb]" value="1"', $saved['body'], 'the form shows the new order');

            // hide footera's links: the bar keeps its own
            $this->submit($admin, '/admin/navigation', '/admin/navigation', ['show' => $this->barShown($form), 'position' => $this->barPositions($form),
                'footer_show' => ['module:footerb' => '1'], 'footer_position' => ['module:footera' => '2', 'module:footerb' => '1']]);
            $home = $visitor->request('GET', '/')['body'];
            $this->assertSame(['Privacy', 'Second'], array_slice($this->labels($home), -2));
            $this->assertNotContains('/m/footera/visitor', $home);
            $this->assertSame($barAtFirst, $this->bar($home), 'hiding footera in the footer leaves its link in the bar');
            $stored = $settings->get() ?? [];
            $this->assertSame(['module:footera'], $stored['footer_hide'] ?? null);
            $this->assertSame(['module:footerb', 'module:footera'], $stored['footer_order'] ?? null);

            // only the keys the page lists are kept
            $this->submit($admin, '/admin/navigation', '/admin/navigation', ['show' => $this->barShown($form), 'position' => $this->barPositions($form),
                'footer_show' => ['module:footera' => '1', 'module:nothing' => '1'], 'footer_position' => ['module:nothing' => '1']]);
            $stored = $settings->get() ?? [];
            $this->assertSame(['module:footerb'], $stored['footer_hide'] ?? null);
            $this->assertSame(['module:footerb', 'module:footera'], $stored['footer_order'] ?? null, 'links given no position stay in the order they had');

            // the bar's own choices do not touch the footer
            $this->submit($admin, '/admin/navigation', '/admin/navigation', ['show' => ['rankings' => '1', 'privacy' => '1'], 'position' => [],
                'footer_show' => ['module:footera' => '1', 'module:footerb' => '1'], 'footer_position' => []]);
            $home = $visitor->request('GET', '/')['body'];
            $this->assertSame(['Privacy', 'Second', 'Rules & <terms>', 'Visitor'], array_slice($this->labels($home), -4), 'both shown, the order kept');
            $this->assertFalse(in_array('Menu A', $this->bar($home), true), 'the bar hid the module\'s link');

            // back to the ruleset's choices: the footer's too
            $reset = $this->submit($admin, '/admin/navigation', '/admin/navigation', ['reset' => '1']);
            $this->assertContains('follows the ruleset', $reset['body']);
            $this->assertNull($settings->get());
            $this->assertSame(['Privacy', 'Rules & <terms>', 'Visitor', 'Second'], array_slice($this->labels($visitor->request('GET', '/')['body']), -4));
            $this->assertSame($barAtFirst, $this->bar($visitor->request('GET', '/')['body']));

            // a module switched off: its link and its row are gone
            $this->modules()->disable('footerb');
            $this->assertSame(['Privacy', 'Rules & <terms>', 'Visitor'], array_slice($this->labels($visitor->request('GET', '/')['body']), -3));
            $form = $admin->request('GET', '/admin/navigation')['body'];
            $this->assertNotContains('module:footerb', $form);
            $this->assertContains('footer_show[module:footera]', $form);
            $this->modules()->disable('footera');
            $form = $admin->request('GET', '/admin/navigation')['body'];
            $this->assertNotContains('Footer links', $form);
            $this->assertNotContains('/m/foot', $visitor->request('GET', '/')['body']);

            // with no footer list on the form, a save is the same as it always was
            $saved = $this->submit($admin, '/admin/navigation', '/admin/navigation', ['show' => ['rankings' => '1', 'privacy' => '1']]);
            $this->assertContains('The top bar is saved.', $saved['body']);
            $stored = $settings->get() ?? [];
            $this->assertSame([[], []], [$stored['footer_hide'] ?? null, $stored['footer_order'] ?? null]);
        } finally {
            $admin->stop();
            $visitor->stop();
        }
    }

    /** The Show boxes of the bar's rows on the form, all ticked. @return array<string,string> */
    private function barShown(string $form): array
    {
        preg_match_all('#name="show\[([^\]]+)\]"#', $form, $m);
        return array_fill_keys($m[1], '1');
    }

    /** The positions of the bar's rows as the form has them. @return array<string,string> */
    private function barPositions(string $form): array
    {
        preg_match_all('#name="position\[([^\]]+)\]" value="(\d+)"#', $form, $m);
        return array_combine($m[1], $m[2]);
    }
}
