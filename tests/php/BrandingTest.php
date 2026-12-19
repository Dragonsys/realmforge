<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Csrf;
use RealmForge\Core\Images;
use RealmForge\Core\Session;
use RealmForge\Core\View;

require_once __DIR__ . '/ImagesTest.php';
require_once __DIR__ . '/RulesetPackagesTest.php';

/**
 * The engine's own branding (#204): the favicon, apple-touch-icon and web app manifest every page without a ruleset favicon
 * links, the engine's logo in the header where the ruleset has none (and on admin pages), the ruleset's own art winning, and
 * the files themselves: present, the right kind of image and a sensible size. Needs no database.
 */
final class BrandingTest extends TestCase
{
    private const PUBLIC = __DIR__ . '/../../public';

    /** @return array{0:int,1:int,2:string} width, height and mime of an image file */
    private static function info(string $file): array
    {
        $info = getimagesize(self::PUBLIC . $file);
        return $info === false ? [0, 0, ''] : [(int)$info[0], (int)$info[1], (string)$info['mime']];
    }

    public function testTheBrandingFilesExistAreImagesAndStayLight(): void
    {
        // file => [width, height (0 for any), mime, the most bytes]
        $files = [
            '/assets/favicon.png' => [192, 192, 'image/png', 51200],
            '/assets/apple-touch-icon.png' => [180, 180, 'image/png', 51200],
            '/assets/icon-192.png' => [192, 192, 'image/png', 51200],
            '/assets/icon-512.png' => [512, 512, 'image/png', 204800],
            '/assets/logo.png' => [0, 96, 'image/png', 102400],
        ];
        foreach ($files as $file => [$w, $h, $mime, $max]) {
            $this->assertTrue(is_file(self::PUBLIC . $file), "$file exists");
            [$width, $height, $type] = self::info($file);
            $this->assertSame($mime, $type, "$file is an image of the right kind");
            $this->assertTrue($w === 0 || $width === $w, "$file is $w pixels wide, not $width");
            $this->assertSame($h, $height, "$file is $h pixels tall");
            $this->assertTrue((int)filesize(self::PUBLIC . $file) <= $max, "$file is within $max bytes");
        }
        [$lw, $lh] = self::info('/assets/logo.png');
        $this->assertTrue($lw > $lh * 3, 'the logo is a wide wordmark');
        $this->assertTrue(is_file(__DIR__ . '/../../docs/images/realmforge-logo.webp'), 'the README banner exists');
        $this->assertContains('docs/images/realmforge-logo.webp', (string)file_get_contents(__DIR__ . '/../../README.md'), 'the README shows it');
        // the .ico holds a 16, a 32 and a 48 pixel image
        $ico = (string)file_get_contents(self::PUBLIC . '/favicon.ico');
        $this->assertSame("\0\0\1\0\3\0", substr($ico, 0, 6), 'an ICO file with three images');
        $sides = [];
        for ($i = 0; $i < 3; $i++) {
            $sides[] = ord($ico[6 + $i * 16]);
        }
        sort($sides);
        $this->assertSame([16, 32, 48], $sides, 'the ICO sizes');
        $this->assertTrue(strlen($ico) < 20480, 'the ICO is small');
    }

    public function testTheManifestIsValidAndNamesTheAppIcons(): void
    {
        $json = (string)file_get_contents(self::PUBLIC . '/site.webmanifest');
        $m = json_decode($json, true, 8);
        $this->assertTrue(is_array($m), 'valid JSON: ' . json_last_error_msg());
        $this->assertSame('RealmForge', $m['name'] ?? null);
        $this->assertSame('RealmForge', $m['short_name'] ?? null);
        $this->assertSame('/', $m['start_url'] ?? null);
        $this->assertSame('standalone', $m['display'] ?? null);
        $this->assertSame('#14161a', $m['theme_color'] ?? null);
        $this->assertSame('#14161a', $m['background_color'] ?? null);
        $sizes = [];
        $purposes = [];
        foreach ($m['icons'] ?? [] as $icon) {
            $this->assertSame('image/png', $icon['type'] ?? null);
            $this->assertTrue(is_file(self::PUBLIC . $icon['src']), $icon['src'] . ' exists');
            $side = (int)$icon['sizes'];
            $this->assertSame([$side, $side], array_slice(self::info($icon['src']), 0, 2), $icon['src'] . ' is ' . $icon['sizes']);
            $sizes[$side] = true;
            $purposes[$icon['purpose'] ?? ''] = true;
        }
        $this->assertSame([192, 512], array_keys($sizes), 'a 192 and a 512 pixel icon');
        $this->assertTrue(isset($purposes['any'], $purposes['maskable']), 'for any use and maskable');
        $this->assertContains('manifest+json', (string)file_get_contents(self::PUBLIC . '/.htaccess'), 'Apache serves the manifest with its type');
    }

    /** @return array{0:string,1:View} a folder of two tiny views (player and admin) and a View on it */
    private function view(string $name = 'Hearthvale'): array
    {
        $dir = sys_get_temp_dir() . '/rf_brand_' . bin2hex(random_bytes(4));
        mkdir("$dir/admin", 0777, true);
        file_put_contents("$dir/plain.php", '<p>plain</p>');
        file_put_contents("$dir/admin/plain.php", '<p>admin</p>');
        return [$dir, new View(['gameName' => $name, 'admin' => false, 'csrf' => new Csrf(new Session())], $dir)];
    }

    private static function clean(string $dir): void
    {
        unlink("$dir/plain.php");
        unlink("$dir/admin/plain.php");
        rmdir("$dir/admin");
        rmdir($dir);
    }

    public function testThePagesLinkTheEnginesIconsAndManifestUnlessTheRulesetHasItsOwnFavicon(): void
    {
        [$dir, $view] = $this->view();
        try {
            foreach (['plain', 'admin/plain'] as $template) {
                $html = $view->render($template);
                $this->assertContains('<link rel="icon" type="image/png" href="' . asset('/assets/favicon.png') . '">', $html, "$template: favicon");
                $this->assertContains('<link rel="apple-touch-icon" href="' . asset('/assets/apple-touch-icon.png') . '">', $html, "$template: touch icon");
                $this->assertContains('<link rel="manifest" href="' . asset('/site.webmanifest') . '">', $html, "$template: manifest");
                $this->assertTrue(strpos($html, 'rel="manifest"') < strpos($html, '<link rel="stylesheet"'), "$template: in the head");
                $view->useFavicon('/ruleset/assets/icon.png?v=0123456789ab');
                $own = $view->render($template);
                $this->assertContains('<link rel="icon" type="image/png" href="/ruleset/assets/icon.png?v=0123456789ab">', $own, "$template: the ruleset's favicon");
                $this->assertContains('<link rel="apple-touch-icon" href="/ruleset/assets/icon.png?v=0123456789ab">', $own, "$template: the ruleset's touch icon");
                $this->assertNotContains('manifest', $own, "$template: no engine manifest for a ruleset with its own icon");
                $this->assertNotContains('apple-touch-icon.png', $own, "$template: not the engine's touch icon");
                $view->useFavicon(null);
            }
        } finally {
            self::clean($dir);
        }
    }

    public function testTheHeaderShowsTheEnginesLogoWhereTheRulesetHasNoneAndTheRulesetsOwnWhereItHasOne(): void
    {
        $dir = RulesetPackagesTest::package('pack', [], [], ['assets/logo.png' => ImagesTest::png(64, 64)]);
        [$views, $view] = $this->view();
        try {
            $engine = Images::engineLogo();
            $this->assertSame(1, preg_match('#^<img class="img-logo" src="/assets/logo\.png\?v=\d+" width="\d+" height="96" alt="RealmForge">$#', $engine), $engine);
            // no ruleset logo (the default pictures, a ruleset that sets none): the engine's, with the game's name after it
            $html = $view->render('plain');
            $this->assertContains('<a class="brand" href="/">' . $engine . 'Hearthvale</a>', $html, 'no logo of the ruleset');
            $view->useImages(new Images(Images::normalize([]), 'pack', null, 'Hearthvale', $dir));
            $this->assertContains('<a class="brand" href="/">' . $engine . 'Hearthvale</a>', $view->render('plain'), 'a ruleset with an empty images section');
            // a ruleset logo that is missing: the engine's as well
            $view->useImages(new Images(Images::normalize(['logo' => 'gone.png']), 'pack', null, 'Hearthvale', $dir));
            $this->assertContains($engine, $view->render('plain'), 'a logo file that is missing');
            // the ruleset's logo wins on a player page, and the engine's is not shown
            $view->useImages(new Images(Images::normalize(['logo' => 'logo.png']), 'pack', null, 'Hearthvale', $dir));
            $player = $view->render('plain');
            $this->assertContains('<a class="brand" href="/"><img class="img-icon" src="/ruleset/assets/logo.png?v=', $player, 'the ruleset\'s logo');
            $this->assertContains('alt="" loading="lazy">Hearthvale</a>', $player, 'with the name beside it');
            $this->assertNotContains('class="img-logo"', $player, 'not the engine\'s');
            // an admin page never shows the ruleset's pictures: the engine's logo, whatever the ruleset sets
            $admin = $view->render('admin/plain');
            $this->assertContains('<a class="brand" href="/">' . $engine . 'Hearthvale</a>', $admin, 'the admin page');
            $this->assertNotContains('class="img-icon"', $admin);
        } finally {
            RulesetPackagesTest::remove($dir);
            self::clean($views);
        }
    }

    public function testTheInstallersNameIsNotPrintedTwice(): void
    {
        [$dir, $view] = $this->view('RealmForge');
        try {
            $this->assertContains('<a class="brand" href="/">' . Images::engineLogo() . '</a>', $view->render('plain'), 'the wordmark alone');
        } finally {
            self::clean($dir);
        }
    }
}
