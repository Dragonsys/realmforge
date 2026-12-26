<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\AssetFiles;
use RealmForge\Core\Clock;
use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Modules;
use RealmForge\Services\Migrator;

require_once __DIR__ . '/ModuleImagesTest.php'; // the gallery fixture

/**
 * Images for modules over HTTP (docs/ENGINE_PLAN.md 0.5.0 part 2, batch 2, #70), on a server running the `hearthvale` ruleset
 * with the shipped chronicle (on the tested list) and a test module `gallery` (not on it): `/module/assets/{module}/{file}`
 * serves an image with its type, length and immutable cache header under the unchanged Content-Security-Policy, and answers
 * a plain 404 for a module that is not installed, off, off for the ruleset or unverified, a file that has changed, a name
 * that is not a plain image name and every path trick; the chronicle's page shows its banner. Needs the test database server.
 */
final class ModuleImagesPageTest extends TestCase
{
    private const POLICY = "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'self'; "
        . "form-action 'self'; base-uri 'self'";

    private static ?string $skip = null;
    private static ?string $dbName = null;
    private static string $localConfig = '';
    private static string $dir = '';
    /** @var array<string,mixed> */
    private static array $settings = [];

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
        self::$settings = DbTestCase::serverSettings() + ['database' => $name];
        $config = Config::load();
        $config['database'] = self::$settings + ['configured' => true];
        $result = (new Migrator(new Database($config), 'hearthvale'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$dir = sys_get_temp_dir() . '/rf_modimgpage_' . bin2hex(random_bytes(4));
        ModuleImagesTest::copy(__DIR__ . '/../../modules/chronicle', self::$dir . '/chronicle');
        ModuleImagesTest::gallery(self::$dir);
        self::$localConfig = sys_get_temp_dir() . '/rf_modimgpage_' . bin2hex(random_bytes(4)) . '.php';
        self::config(false);
        // both modules are installed and switched on while the tested-version check is off; the tests turn it on
        $modules = new Modules(new Database($config), new Clock(), ['modules' => ['dir' => self::$dir, 'verify' => false]], 'empire', 'hearthvale');
        foreach (['chronicle', 'gallery'] as $module) {
            $modules->install($module);
            $modules->enable($module);
        }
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

    /** Write the server's settings: the modules folder and whether files must match a tested version. */
    private static function config(bool $verify): void
    {
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => self::$settings,
            'game' => ['ruleset' => 'hearthvale'],
            'security' => ['admin_password' => password_hash('admin-pass-123', PASSWORD_BCRYPT)],
            'scheduler' => ['cron_key' => str_repeat('k', 32), 'run_on_page_load' => false],
            'modules' => ['dir' => self::$dir, 'verify' => $verify],
        ]));
    }

    private function server(): HttpServer
    {
        $s = new HttpServer(['REALMFORGE_LOCAL_CONFIG' => self::$localConfig]);
        $s->start();
        return $s;
    }

    private function modules(): Modules
    {
        $config = Config::load();
        $config['database'] = self::$settings + ['configured' => true];
        return new Modules(new Database($config), new Clock(), ['modules' => ['dir' => self::$dir, 'verify' => false]], 'empire', 'hearthvale');
    }

    /** The URL of a module's picture as a page links it. */
    private static function url(string $module, string $file): string
    {
        return Modules::ASSET_ROUTE . "$module/$file?v=" . AssetFiles::version(self::$dir . "/$module/assets/$file");
    }

    private function writeManifest(string $name, callable $change): void
    {
        $file = self::$dir . "/$name/module.json";
        $m = json_decode((string)file_get_contents($file), true);
        file_put_contents($file, json_encode($change($m), JSON_PRETTY_PRINT));
    }

    public function testTheRouteServesAVerifiedModulesPictureWithTheImageHeaders(): void
    {
        self::config(true);
        $http = $this->server();
        try {
            $url = self::url('chronicle', 'banner.webp');
            $r = $http->request('GET', $url);
            $this->assertSame(200, $r['status']);
            $this->assertSame('image/webp', $r['headers']['content-type'] ?? '');
            $this->assertSame('public, max-age=31536000, immutable', $r['headers']['cache-control'] ?? '');
            $this->assertSame('nosniff', $r['headers']['x-content-type-options'] ?? '');
            $this->assertSame(self::POLICY, $r['headers']['content-security-policy'] ?? '', 'the policy is unchanged');
            $file = (string)file_get_contents(self::$dir . '/chronicle/assets/banner.webp');
            $this->assertSame((string)strlen($file), $r['headers']['content-length'] ?? '');
            $this->assertTrue($r['body'] === $file, 'the file itself');
            $this->assertSame(200, $http->request('GET', Modules::ASSET_ROUTE . 'chronicle/banner.webp')['status'], 'the version is only for caches');

            $page = $http->request('GET', '/m/chronicle');
            $this->assertSame(200, $page['status']);
            $this->assertContains('<img class="img-banner" src="' . $url . '" width="2172" height="434" alt="War chronicle" loading="lazy">',
                $page['body']);
            $this->assertSame(1, preg_match('#<img [^>]*>\s*<h1>#', $page['body']), 'above the heading');
            $this->assertNotContains('style=', $page['body']);
            $this->assertNotContains('<style', $page['body']);
            $this->assertSame(self::POLICY, $page['headers']['content-security-policy'] ?? '');
            $this->assertContains('<h1>War chronicle</h1>', $page['body'], 'the text is there beside the picture');
        } finally {
            $http->stop();
        }
    }

    public function testEverythingElseIsAPlain404(): void
    {
        self::config(true);
        $http = $this->server();
        try {
            $root = Modules::ASSET_ROUTE;
            foreach ([
                'a module that is not installed' => $root . 'nothing/banner.png',
                'an unknown file' => $root . 'chronicle/missing.png',
                'a file that is not an image' => $root . 'chronicle/module.json',
                'php' => $root . 'chronicle/Chronicle.php',
                'a view' => $root . 'chronicle/views/chronicle.php',
                'svg' => $root . 'chronicle/banner.svg',
                'a stylesheet name' => $root . 'chronicle/banner.css',
                'a name with a dot dot' => $root . 'chronicle/..banner.webp',
                'a parent, encoded' => $root . 'chronicle/..%2Fmodule.json',
                'a parent, encoded dots' => $root . 'chronicle/%2e%2e%2Fmodule.json',
                'a parent' => $root . 'chronicle/../module.json',
                'a parent module' => $root . '..%2Fchronicle/banner.webp',
                'a module with a slash' => $root . 'chronicle%2Fassets/banner.webp',
                'a deeper path' => $root . 'chronicle/assets/banner.webp',
                'upper case' => $root . 'Chronicle/banner.png',
                'a space' => $root . 'chronicle/ban%20ner.png',
                'a null byte' => $root . 'chronicle/banner.webp%00.php',
                'no file' => $root . 'chronicle/',
                'no module' => $root,
                'the wrong prefix' => '/m/chronicle/assets/banner.webp',
                'a module not on the tested list' => $root . 'gallery/banner.png',
            ] as $what => $path) {
                $r = $http->request('GET', $path);
                $this->assertSame(404, $r['status'], "$what ($path)");
                $this->assertNotContains('image/', $r['headers']['content-type'] ?? '', "$what is no image");
            }
            $r = $http->request('GET', $root . 'chronicle/missing.png');
            $this->assertSame("Not found.\n", $r['body'], 'it says nothing about why');
            $this->assertSame('text/plain; charset=utf-8', $r['headers']['content-type'] ?? '');
            $this->assertSame('nosniff', $r['headers']['x-content-type-options'] ?? '');
            $this->assertSame(200, $http->request('GET', self::url('chronicle', 'banner.webp'))['status'], 'while its own picture is served');
        } finally {
            $http->stop();
        }
    }

    public function testASwitchedOffOffForTheRulesetOrChangedModuleServesNothing(): void
    {
        self::config(true);
        $http = $this->server();
        $url = self::url('chronicle', 'banner.webp');
        $file = self::$dir . '/chronicle/assets/banner.webp';
        $original = (string)file_get_contents($file);
        $m = $this->modules();
        try {
            $this->assertSame(200, $http->request('GET', $url)['status']);

            $m->disable('chronicle');
            $this->assertSame(404, $http->request('GET', $url)['status'], 'switched off');
            $this->assertSame(404, $http->request('GET', '/m/chronicle')['status']);
            $m->enable('chronicle');
            $this->assertSame(200, $http->request('GET', $url)['status'], 'and on again');

            $this->writeManifest('chronicle', fn(array $x): array => ['rulesets' => ['other']] + $x);
            $this->assertSame(404, $http->request('GET', $url)['status'], 'off for this ruleset (the module stays switched on)');
            $this->writeManifest('chronicle', fn(array $x): array => ['rulesets' => ['*']] + $x);
            $this->assertSame(200, $http->request('GET', $url)['status'], 'it runs again by itself');

            file_put_contents($file, ImagesTest::png(960, 120, "\x90\x20\x20\xff"));
            $this->assertSame(404, $http->request('GET', $url)['status'], 'a file changed since it was tested is not served');
            file_put_contents($file, $original);
            $this->assertSame(200, $http->request('GET', $url)['status'], 'the tested file is');

            $m->uninstall('chronicle', true);
            $this->assertSame(404, $http->request('GET', $url)['status'], 'removed');
            $m->install('chronicle');
            $m->enable('chronicle');
            $this->assertSame(200, $http->request('GET', $url)['status'], 'installed again');
        } finally {
            file_put_contents($file, $original);
            $http->stop();
        }
    }

    public function testWithTheCheckOffATestModuleServesItsPicturesAndTheModulesPageWarns(): void
    {
        self::config(false);
        $http = $this->server();
        try {
            $r = $http->request('GET', self::url('gallery', 'icon.png'));
            $this->assertSame(200, $r['status'], 'a module not on the tested list, with the check off');
            $this->assertSame('image/png', $r['headers']['content-type'] ?? '');
            $this->assertSame(404, $http->request('GET', Modules::ASSET_ROUTE . 'gallery/gone.png')['status'], 'a file it names but does not have');
            $this->assertSame(404, $http->request('GET', Modules::ASSET_ROUTE . 'gallery/module.json')['status']);

            $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
            $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
            $page = $http->request('GET', '/admin/modules');
            $this->assertSame(200, $page['status']);
            $this->assertContains('Its pictures: assets/', $page['body']);
            $this->assertContains('assets/gone.png is missing (images.lost)', $page['body']);
            $this->assertContains('over the 512 KB limit', $page['body']);
            $this->assertContains('The module runs anyway', $page['body']);
            $this->assertNotContains('<img', str_replace(\RealmForge\Core\Images::engineLogo(), '', $page['body']), 'admin pages show no pictures');
        } finally {
            $http->stop();
        }
    }
}
