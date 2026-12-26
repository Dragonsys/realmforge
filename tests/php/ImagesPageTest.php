<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Config;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\RulesetAssets;
use RealmForge\Services\Migrator;

/**
 * Images for rulesets over HTTP (docs/ENGINE_PLAN.md 0.5.0 part 2, batch 1, #70), on a server running the `hearthvale` ruleset,
 * which sets a logo, a banner and pictures for its races, land types, buildings, units, ops, attack types and resources:
 * the pages show them beside the text, the asset route serves an image with its type and an immutable cache header and
 * refuses what is not a served file, the Content-Security-Policy is unchanged and no page has an inline style, and admin
 * pages show none. Needs the test database server.
 */
final class ImagesPageTest extends TestCase
{
    private const POLICY = "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'self'; "
        . "form-action 'self'; base-uri 'self'";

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
        $result = (new Migrator(new Database($config), 'hearthvale'))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException('Migrations failed: ' . ($result['error'] ?? ''));
        }
        self::$localConfig = sys_get_temp_dir() . '/rf_imagespage_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents(self::$localConfig, LocalConfig::render([
            'database' => $settings,
            'game' => ['ruleset' => 'hearthvale'],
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

    private function adminSignIn(HttpServer $http): void
    {
        $csrf = HttpServer::csrf($http->request('GET', '/admin/login')['body']);
        $http->request('POST', '/admin/login', ['csrf_token' => $csrf, 'password' => 'admin-pass-123']);
    }

    /** The URL of a demo picture as a page links it, with its version. */
    private static function url(string $file): string
    {
        return (string)RulesetAssets::url('hearthvale', $file);
    }

    private function assertShows(string $html, string $file, string $where): void
    {
        $this->assertContains('src="' . self::url($file) . '"', $html, "$where shows $file");
    }

    /** Every picture on a page is one of the demo's, and no page has an inline style. */
    private function assertTidy(string $html, string $where): void
    {
        $this->assertNotContains('style=', $html, "$where has no style attribute");
        $this->assertNotContains('<style', $html, "$where has no style element");
        preg_match_all('/<img [^>]*>/', $html, $tags);
        foreach ($tags[0] as $tag) {
            $this->assertSame(1, preg_match('/^<img class="img-(icon|card|banner)" src="\/ruleset\/assets\/[A-Za-z0-9._-]+\.webp\?v=[0-9a-f]{12}" '
                . 'width="\d+" height="\d+" alt="[^"]*" loading="lazy">$/', $tag) | preg_match('/^<img class="img-logo" src="\/ruleset\/assets\/[A-Za-z0-9._-]+\.webp\?v=[0-9a-f]{12}" '
                . 'width="\d+" height="\d+" alt="[^"]*">$/', $tag), "$where: $tag is a well-formed tag");
        }
    }

    public function testThePagesShowThePicturesBesideTheText(): void
    {
        $admin = $this->server();
        $ann = $this->server();
        $visitor = $this->server();
        try {
            $this->adminSignIn($admin);
            $this->submit($admin, '/admin', '/admin/rounds', ['name' => 'Picture Round', 'days' => '14']);

            // the front page and the Round page, for a visitor: the logo in the header and the banner, whose alt text is the game's name
            foreach (['/' => 'the front page', '/round' => 'the Round page'] as $url => $where) {
                $html = $visitor->request('GET', $url)['body'];
                $this->assertContains('<a class="brand" href="/"><img class="img-logo" src="' . self::url('logo.webp') . '"', $html, "$where: the logo");
                $this->assertContains('alt="">Hearthvale</a>', $html, "$where: the name stays beside the logo");
                $this->assertContains('<img class="img-banner" src="' . self::url('banner.webp') . '"', $html, "$where: the banner");
                $this->assertContains('alt="Hearthvale" loading="lazy">', $html, "$where: the banner's alt text is the game's name");
                $this->assertTidy($html, $where);
            }
            $this->assertContains('<h1>Hearthvale</h1>', $visitor->request('GET', '/')['body'], 'the front page keeps its heading');

            // the founding form: a picture beside each race
            $this->submit($ann, '/signup', '/signup', ['username' => 'ann', 'email' => 'ann@example.test', 'password' => 'password-123',
                'password_confirm' => 'password-123']);
            $form = $ann->request('GET', '/empire')['body'];
            foreach (['human' => 'Valefolk', 'elf' => 'Woodkin', 'dwarf' => 'Hillkin'] as $race => $named) {
                $this->assertShows($form, "race-$race.webp", 'the founding form');
                $this->assertContains($named, $form, "$race is still named");
            }
            $this->assertTidy($form, 'the founding form');
            $this->submit($ann, '/empire', '/empire/new', ['name' => 'Annwood', 'race' => 'elf']);

            // the empire page: race, land, buildings, forces, stores
            $empire = $ann->request('GET', '/empire')['body'];
            $this->assertContains('<dt>Race</dt><dd><img class="img-icon" src="' . self::url('race-elf.webp') . '"', $empire);
            foreach (['land-plains.webp', 'land-hills.webp', 'land-marsh.webp', 'building-house.webp', 'building-farm.webp', 'building-watchtower.webp',
                'unit-soldier.webp', 'unit-archer.webp', 'resource-gold.webp', 'resource-food.webp', 'resource-ore.webp', 'resource-deposits.webp'] as $file) {
                $this->assertShows($empire, $file, 'the empire page');
            }
            $this->assertContains('Spearman', $empire, 'the text stays beside the picture');
            $this->assertSame(1, preg_match('/<td><img [^>]*land-plains\.webp[^>]*>[A-Za-z ]+<\/td>/', $empire), 'a land type is its picture and its name');
            $this->assertTidy($empire, 'the empire page');

            // the pictures sit inside the sections: the stores hold the resources', the forces the units'
            preg_match('#<section[^>]*data-section="empire\.stores".*?</section>#s', $empire, $stores);
            $this->assertShows($stores[0] ?? '', 'resource-gold.webp', 'the stores');
            preg_match('#<section[^>]*data-section="empire\.forces".*?</section>#s', $empire, $forces);
            $this->assertShows($forces[0] ?? '', 'unit-soldier.webp', 'the forces');
            $this->assertNotContains('resource-gold.webp', $forces[0] ?? '', 'and only theirs');
            preg_match('#<section[^>]*data-section="empire\.pools".*?</section>#s', $empire, $pools);
            $this->assertShows($pools[0] ?? '', 'resource-gold.webp', 'the round pools');

            // the War page: the unit picker, the ops' books, and the market's goods
            $war = $ann->request('GET', '/empire/war')['body'];
            $this->assertShows($war, 'unit-soldier.webp', 'the War page\'s unit picker');
            $this->assertShows($war, 'op-bless.webp', 'the books');
            $this->assertShows($war, 'op-blight.webp', 'the books');
            $this->assertContains('Forces to send', $war);
            $this->assertTidy($war, 'the War page');
            $market = $ann->request('GET', '/empire/market')['body'];
            $this->assertShows($market, 'resource-food.webp', 'the market');
            $this->assertTidy($market, 'the market');
            foreach (['/empire/diplomacy', '/empire/bank', '/empire/offers', '/messages', '/rankings', '/news', '/hall-of-fame', '/account/preferences'] as $url) {
                $this->assertTidy($ann->request('GET', $url)['body'], $url);
            }
        } finally {
            $admin->stop();
            $ann->stop();
            $visitor->stop();
        }
    }

    public function testAdminPagesShowNone(): void
    {
        $admin = $this->server();
        try {
            $login = $admin->request('GET', '/admin/login')['body'];
            $this->assertNotContains('<img', str_replace(\RealmForge\Core\Images::engineLogo(), '', $login));
            $this->adminSignIn($admin);
            foreach (['/admin', '/admin/players', '/admin/ruleset', '/admin/settings', '/admin/navigation', '/admin/modules', '/admin/backups',
                '/admin/privacy', '/admin/announcements'] as $url) {
                $page = $admin->request('GET', $url);
                $this->assertSame(200, $page['status'], $url);
                $this->assertNotContains('<img', str_replace(\RealmForge\Core\Images::engineLogo(), '', $page['body']), "$url shows no picture of the ruleset (the engine's logo is there)");
                $this->assertNotContains('/ruleset/assets/logo.webp', $page['body'], "$url has no logo");
                $this->assertNotContains('style=', $page['body']);
            }
            $ruleset = $admin->request('GET', '/admin/ruleset')['body'];
            $this->assertNotContains('Its pictures', $ruleset, 'the demo\'s pictures are all in order, so there is no warning');
        } finally {
            $admin->stop();
        }
    }

    public function testEveryPageLinksTheRulesetsFaviconAndTheEngineAnswersForFaviconIco(): void
    {
        $admin = $this->server();
        $visitor = $this->server();
        try {
            $icon = self::url('favicon.png');
            $link = '<link rel="icon" type="image/png" href="' . $icon . '">';
            $touch = '<link rel="apple-touch-icon" href="' . $icon . '">';
            $this->assertSame(1, preg_match('#^/ruleset/assets/favicon\.png\?v=[0-9a-f]{12}$#', $icon), 'the versioned asset URL');
            foreach (['/', '/round', '/rankings', '/news', '/login', '/signup', '/privacy', '/hall-of-fame', '/nothing-here'] as $url) {
                $page = $visitor->request('GET', $url);
                $this->assertContains($link, $page['body'], "$url links the demo's favicon");
                $this->assertContains($touch, $page['body'], "$url links the touch icon");
                $this->assertSame(1, substr_count($page['body'], 'rel="icon"'), "$url has one icon link");
                $this->assertSame(self::POLICY, $page['headers']['content-security-policy'] ?? '', "$url: the policy holds");
            }
            // admin pages show no pictures, but the tab still has the game's icon
            $this->assertContains($link, $admin->request('GET', '/admin/login')['body'], 'the admin sign-in page');
            $this->adminSignIn($admin);
            foreach (['/admin', '/admin/players', '/admin/ruleset', '/admin/settings'] as $url) {
                $this->assertContains($link, $admin->request('GET', $url)['body'], "$url links the demo's favicon");
            }
            // the icon itself is served as a PNG, with the year-long cache every image has
            $png = $visitor->request('GET', $icon);
            $this->assertSame(200, $png['status']);
            $this->assertSame('image/png', $png['headers']['content-type'] ?? '');
            $this->assertSame('public, max-age=31536000, immutable', $png['headers']['cache-control'] ?? '');
            $this->assertSame((string)file_get_contents(__DIR__ . '/../../rulesets/hearthvale/assets/favicon.png'), $png['body']);
            // a browser or tool that asks for /favicon.ico gets the engine's own icon: a real file in public/, never a 404
            $ico = $visitor->request('GET', '/favicon.ico');
            $this->assertSame(200, $ico['status'], '/favicon.ico');
            $this->assertContains('image/', $ico['headers']['content-type'] ?? '', '/favicon.ico is an image');
            $file = (string)file_get_contents(__DIR__ . '/../../public/favicon.ico');
            $this->assertSame($file, $ico['body'], 'the file in public/');
            $this->assertSame("\0\0\1\0\3\0", substr($file, 0, 6), 'an ICO file with three images (16, 32 and 48 pixels)');
            // the engine's own icon is served from public/ too
            $own = $visitor->request('GET', '/assets/favicon.png');
            $this->assertSame(200, $own['status']);
            $this->assertSame('image/png', $own['headers']['content-type'] ?? '');
        } finally {
            $admin->stop();
            $visitor->stop();
        }
    }
    public function testTheRouteServesAnImageWithItsTypeAndAnImmutableCache(): void
    {
        $visitor = $this->server();
        try {
            $home = $visitor->request('GET', '/');
            $this->assertSame(self::POLICY, $home['headers']['content-security-policy'] ?? '', 'the policy is as it was');
            $this->assertNotContains('unsafe-inline', $home['headers']['content-security-policy'] ?? '');
            $file = __DIR__ . '/../../rulesets/hearthvale/assets/race-elf.webp';
            $image = $visitor->request('GET', self::url('race-elf.webp'));
            $this->assertSame(200, $image['status']);
            $this->assertSame('image/webp', $image['headers']['content-type'] ?? '');
            $this->assertSame('public, max-age=31536000, immutable', $image['headers']['cache-control'] ?? '');
            $this->assertSame((string)filesize($file), $image['headers']['content-length'] ?? '');
            $this->assertSame((string)file_get_contents($file), $image['body'], 'the file as it is');
            $this->assertSame('nosniff', $image['headers']['x-content-type-options'] ?? '');
            $this->assertSame(200, $visitor->request('GET', '/ruleset/assets/race-elf.webp')['status'], 'with no version too');
            $banner = $visitor->request('GET', '/ruleset/assets/banner.webp');
            $this->assertSame('public, max-age=31536000, immutable', $banner['headers']['cache-control'] ?? '');
            // a stylesheet keeps its day, and a theme's background image is an image like the others
            $css = $visitor->request('GET', '/ruleset/assets/style.css');
            $this->assertSame('public, max-age=86400', $css['headers']['cache-control'] ?? '');
            $this->assertContains('text/css', $css['headers']['content-type'] ?? '');
            $this->assertSame('public, max-age=31536000, immutable', $visitor->request('GET', '/ruleset/assets/moonlit.webp')['headers']['cache-control'] ?? '');
            // what is not a served file of the package
            foreach (['nothing.png', 'race-elf.webp/x', 'race-elf.PNG.php', 'logo.svg', 'logo.svg%00.png', 'config.php', 'ruleset.json', '..%2Fconfig.php',
                '%2e%2e%2fruleset.json', '..%2F..%2Fconfig%2Flocal.php', 'sub%2Frace-elf.webp', 'race-elf', '.png', 'race-elf.webp%00.php'] as $name) {
                $r = $visitor->request('GET', '/ruleset/assets/' . $name);
                $this->assertSame(404, $r['status'], "/ruleset/assets/$name is refused");
                $this->assertNotContains('<?php', $r['body']);
                $this->assertNotContains('immutable', $r['headers']['cache-control'] ?? '', "$name is not cached");
            }
        } finally {
            $visitor->stop();
        }
    }
}
