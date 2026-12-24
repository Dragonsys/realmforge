<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\ModuleContext;
use RealmForge\Core\ModuleError;
use RealmForge\Core\ModuleImages;
use RealmForge\Core\Modules;
use RealmForge\Core\View;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom
require_once __DIR__ . '/ImagesTest.php'; // ImagesTest::png()

/**
 * Images for modules (docs/ENGINE_PLAN.md 0.5.0 part 2, batch 2, #70): the `images` section of a manifest and what the
 * check refuses, its warnings on the admin Modules page, what a module may serve (installed, switched on, running here, its
 * file matching the tested version), `ModuleContext::image()`, `$modImg` in a module's views, and the shipped chronicle's
 * banner in the tested-version list. The route's headers and its 404s over HTTP are in ModuleImagesPageTest. No module is
 * booted here, so no module class is loaded: ModulesTest and ModuleHostTest load theirs from their own folders.
 */
final class ModuleImagesTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const SHIPPED = __DIR__ . '/../../modules';

    private Clock $clock;
    private string $dir = '';

    public function setUp(): void
    {
        $db = $this->db();
        foreach (['rounds', 'users', 'modules'] as $table) {
            $db->execute("DELETE FROM $table");
        }
        $db->execute("DELETE FROM schema_migrations WHERE name LIKE 'module/%'");
        $db->connection()->exec('DROP TABLE IF EXISTS mod_chronicle_battles');
        $this->clock = new Clock(self::T0);
        $this->dir = sys_get_temp_dir() . '/rf_modimg_' . bin2hex(random_bytes(4));
        self::gallery($this->dir);
        self::copy(self::SHIPPED . '/chronicle', $this->dir . '/chronicle');
    }

    public function tearDown(): void
    {
        self::remove($this->dir);
    }

    /**
     * A module `gallery` in $dir/gallery: on API 2, with a banner, an icon, a crest that is too wide, a picture that is too
     * heavy, a key whose file is missing and a file that is not an image. Used by ModuleImagesPageTest too.
     * @param array<string,mixed> $manifest changes to the manifest
     */
    public static function gallery(string $dir, array $manifest = []): void
    {
        $folder = "$dir/gallery";
        @mkdir("$folder/assets", 0777, true);
        $m = $manifest + [
            'name' => 'gallery', 'title' => 'Gallery', 'version' => '1.0.0', 'author' => 'Test', 'license' => 'CC BY-NC-SA 4.0',
            'api' => 2, 'class' => 'Gallery', 'families' => ['*'], 'rulesets' => ['*'], 'hooks' => [],
            'images' => ['banner' => 'banner.png', 'icon' => 'icon.png', 'crest' => 'crest.png', 'heavy' => 'heavy.png',
                'lost' => 'gone.png', 'fake' => 'fake.png'],
        ];
        file_put_contents("$folder/module.json", json_encode($m, JSON_PRETTY_PRINT));
        file_put_contents("$folder/Gallery.php", "<?php\n\ndeclare(strict_types=1);\n\nnamespace RealmForge\\Modules\\Gallery;\n\n"
            . "use RealmForge\\Core\\Module;\n\nfinal class Gallery extends Module\n{\n}\n");
        foreach (['banner.png' => ImagesTest::png(960, 120), 'icon.png' => ImagesTest::png(32, 32), 'crest.png' => ImagesTest::png(1500, 40),
            'heavy.png' => ImagesTest::png(5, 5) . random_bytes(600 * 1024), 'fake.png' => 'not an image at all'] as $name => $bytes) {
            file_put_contents("$folder/assets/$name", $bytes);
        }
    }

    /** @param array<string,array<string,array<string,string>>>|null $verified null reads config/modules.php */
    private function modules(bool $verify = false, ?array $verified = null, string $ruleset = 'test'): Modules
    {
        return new Modules($this->db(), $this->clock, ['modules' => ['dir' => $this->dir, 'verify' => $verify]], 'empire', $ruleset, $verified);
    }

    /** The tested-version list for the gallery as it is in the folder now. @return array<string,array<string,array<string,string>>> */
    private function listed(): array
    {
        return ['gallery' => ['1.0.0' => Modules::hashes("$this->dir/gallery")]];
    }

    private function game(): Game
    {
        return new Game($this->db(), new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'), static::$config, $this->clock, new FixedRandom());
    }

    private function writeManifest(string $name, callable $change): void
    {
        $file = "$this->dir/$name/module.json";
        $m = json_decode((string)file_get_contents($file), true);
        file_put_contents($file, json_encode($change($m), JSON_PRETTY_PRINT));
    }

    private function install(string $name = 'gallery'): Modules
    {
        $m = $this->modules();
        $m->install($name);
        $m->enable($name);
        return $m;
    }

    // ------------------------------------------------------------------ the manifest

    public function testTheManifestAcceptsGoodImages(): void
    {
        $m = $this->modules();
        $this->assertSame([], $m->manifest('gallery')[1], 'the fixture, with its missing and odd files: warnings, not problems');
        $this->writeManifest('gallery', fn(array $x): array => ['images' => ['banner' => 'b.webp', 'icon' => 'i.GIF', 'a1_b' => 'x.jpeg',
            'crest' => 'c.jpg']] + $x);
        $this->assertSame([], $m->manifest('gallery')[1]);
        $this->writeManifest('gallery', fn(array $x): array => ['images' => []] + $x);
        $this->assertSame([], $m->manifest('gallery')[1], 'an empty section is fine');
        $this->writeManifest('gallery', function (array $x): array {
            unset($x['images']);
            return $x;
        });
        $this->assertSame([], $m->manifest('gallery')[1], 'so is none');
        $this->assertNull($m->images('gallery')->file('banner'), 'and no pictures');
    }

    public function testTheManifestRefusesWhatIsWrong(): void
    {
        $m = $this->modules();
        $problems = function (mixed $images, int $api = 2) use ($m): string {
            $this->writeManifest('gallery', fn(array $x): array => ['api' => $api, 'images' => $images] + $x);
            [$manifest, $found] = $m->manifest('gallery');
            $this->assertTrue($manifest === null, 'a manifest with a problem is not usable: ' . json_encode($images));
            return implode("\n", $found);
        };
        $this->assertContains('images must be an object of key => file name', $problems('banner.png'));
        $this->assertContains('images must be an object of key => file name', $problems(['a.png', 'b.png']));
        $this->assertContains('images must be an object of key => file name', $problems(null));
        foreach (['Banner', '1icon', 'my-icon', 'icon name', str_repeat('a', 33), ''] as $key) {
            $this->assertContains('a key is a short lower-case word', $problems([$key => 'a.png']), "key '$key'");
        }
        foreach (['logo.svg', 'sheet.css', 'a.php', 'a', '.png', '../a.png', 'dir/a.png', 'a..b.png', 'a b.png', ' a.png', 5, null, ['a.png'],
            str_repeat('a', 70) . '.png'] as $file) {
            $this->assertContains('images.icon must be a plain file name in assets/ ending in .png, .jpg, .jpeg, .webp or .gif',
                $problems(['icon' => $file]), 'file ' . json_encode($file));
        }
        $this->assertContains('images needs "api": 2, because module images came in module API 2', $problems(['icon' => 'a.png'], 1));
        $this->writeManifest('gallery', fn(array $x): array => ['api' => 1, 'images' => []] + $x);   // an API 1 module with none is as before
        $this->assertSame([], $m->manifest('gallery')[1]);
    }

    // ------------------------------------------------------------------ the Modules page

    public function testTheModulesPageWarnsAboutMissingFilesAndLimits(): void
    {
        $m = $this->modules();
        $row = array_values(array_filter($m->available(), static fn(array $a): bool => $a['name'] === 'gallery'))[0];
        $warnings = implode("\n", $row['warnings']);
        $this->assertContains('assets/gone.png is missing (images.lost), so its text is shown without the picture', $warnings);
        $this->assertContains('assets/heavy.png is', $warnings);
        $this->assertContains('KB, over the 512 KB limit', $warnings);
        $this->assertContains('assets/crest.png is 1500 x 40 pixels, over the 1024 a side', $warnings);
        $this->assertContains('assets/fake.png is not an image the server can read', $warnings);
        $this->assertNotContains('assets/banner.png', $warnings, 'the banner may be wide and is fine');
        $this->assertNotContains('assets/icon.png', $warnings);

        $csrf = new class {
            public function field(): string
            {
                return '';
            }
        };
        $page = (new View(['config' => ['modules' => ['verify' => false]], 'csrf' => $csrf]))
            ->render('admin/modules', ['title' => 'Modules', 'modules' => $m->available(), 'orphans' => []], null);
        $this->assertContains('<p class="notice warn" role="status">Its pictures: assets/', $page);
        $this->assertContains('assets/gone.png is missing (images.lost)', $page);
        $this->assertContains('The module runs anyway', $page);
        $this->assertNotContains('<img', $page, 'admin pages show no pictures');

        // a module whose pictures are all fine, and one with none, show no notice
        $this->writeManifest('gallery', fn(array $x): array => ['images' => ['banner' => 'banner.png', 'icon' => 'icon.png']] + $x);
        $this->assertSame([], array_values(array_filter($m->available(), static fn(array $a): bool => $a['name'] === 'gallery'))[0]['warnings']);
        $chronicle = array_values(array_filter($m->available(), static fn(array $a): bool => $a['name'] === 'chronicle'))[0];
        $this->assertSame([], $chronicle['warnings'], 'the shipped banner is within the limits');

        // a limit of 300 files, as for a ruleset
        $many = [];
        for ($i = 1; $i <= 301; $i++) {
            $many["k$i"] = "t$i.png";
        }
        $this->assertContains('it lists 301 images, over the 300 a module should have', implode("\n", ModuleImages::warnings("$this->dir/gallery", $many)));
        $this->assertSame([], ModuleImages::warnings("$this->dir/gallery", null));
    }

    // ------------------------------------------------------------------ what a module may serve

    public function testAModuleServesItsPicturesOnlyWhenItIsInstalledOnAndVerified(): void
    {
        $banner = fn(Modules $m): ?string => $m->assetPath('gallery', 'banner.png');
        $file = realpath("$this->dir/gallery/assets/banner.png");

        $this->assertNull($banner($this->modules()), 'not installed');
        $this->modules()->install('gallery');
        $this->assertNull($banner($this->modules()), 'installed but off');
        $m = $this->install();
        $this->assertSame($file, $banner($m), 'on, and the check is off');
        $this->assertSame(realpath("$this->dir/gallery/assets/icon.png"), $m->assetPath('gallery', 'icon.png'));
        $this->assertSame('/module/assets/gallery/banner.png?v=' . substr(hash_file('sha256', (string)$file), 0, 12), $m->assetUrl('gallery', 'banner.png'));

        // the tested list: a version that is listed and a file that matches serve; anything else does not
        $this->assertSame($file, $banner($this->modules(true, $this->listed())));
        $this->assertNull($banner($this->modules(true, [])), 'not a tested module');
        $this->assertNull($banner($this->modules(true, ['gallery' => ['2.0.0' => []]])), 'not a tested version');
        $list = $this->listed();
        unset($list['gallery']['1.0.0']['assets/banner.png']);
        $this->assertNull($banner($this->modules(true, $list)), 'a file the tested version does not list');
        $this->assertSame($file, $m->assetPath('gallery', 'banner.png'), 'with the check off, the list does not matter');
        $list = $this->listed();
        file_put_contents("$this->dir/gallery/assets/banner.png", ImagesTest::png(960, 121));
        $this->assertNull($banner($this->modules(true, $list)), 'a file that has been changed');
        $this->assertNull($this->modules(true, $list)->assetUrl('gallery', 'banner.png'));
        $this->assertSame($file, $this->modules(true, $this->listed())->assetPath('gallery', 'banner.png'), 'its new hash is a new tested version');
        $this->assertSame(realpath("$this->dir/gallery/assets/icon.png"), $this->modules(true, $list)->assetPath('gallery', 'icon.png'), 'the others still match');

        // switched off, upgraded on disk but not installed, a problem in the manifest, off for this ruleset
        $m->disable('gallery');
        $this->assertNull($banner($m));
        $m->enable('gallery');
        $this->assertSame($file, $banner($m));
        $this->writeManifest('gallery', fn(array $x): array => ['version' => '1.1.0'] + $x);
        $this->assertNull($banner($m), 'the files are a newer version than the installed one');
        $this->writeManifest('gallery', fn(array $x): array => ['version' => '1.0.0'] + $x);
        $this->assertSame($file, $banner($m));
        $this->writeManifest('gallery', fn(array $x): array => ['class' => 'Missing'] + $x);
        $this->assertNull($banner($m), 'a module with a problem');
        $this->writeManifest('gallery', fn(array $x): array => ['class' => 'Gallery', 'rulesets' => ['other']] + $x);
        $this->assertNull($banner($m), 'a module that does not support this ruleset');
        $this->assertSame($file, $banner($this->modules(false, null, 'other')), 'but one that does');
        $this->writeManifest('gallery', fn(array $x): array => ['rulesets' => ['*']] + $x);
        $this->assertSame($file, $banner($m));
        $m->uninstall('gallery', true);
        $this->assertNull($banner($m), 'removed');
    }

    public function testOnlyAPlainImageNameOfARealModuleIsServed(): void
    {
        $m = $this->install();
        foreach (['banner.png', 'icon.png', 'crest.png'] as $ok) {
            $this->assertTrue($m->assetPath('gallery', $ok) !== null, $ok);
        }
        foreach (['gone.png', 'module.json', 'Gallery.php', 'assets', '', '.', '..', '../module.json', '..%2Fmodule.json', 'assets/banner.png',
            'banner.PNG.php', 'banner.svg', 'banner.css', 'banner.png/', 'banner.png%00', "banner.png\0", ' banner.png', 'ban ner.png',
            '..\\module.json', '/etc/passwd', str_repeat('a', 70) . '.png'] as $bad) {
            $this->assertNull($m->assetPath('gallery', $bad), 'file ' . json_encode($bad));
        }
        foreach (['', 'nothing', 'Gallery', '..', 'gallery/..', '../gallery', 'gallery/', 'chronicle'] as $bad) {
            $this->assertNull($m->assetPath($bad, 'banner.png'), 'module ' . json_encode($bad));
        }
        // a link inside assets/ that leads out of it is not served
        if (@symlink("$this->dir/gallery/module.json", "$this->dir/gallery/assets/link.png")) {
            $this->assertNull($m->assetPath('gallery', 'link.png'));
        }
        // a file name that is a folder
        @mkdir("$this->dir/gallery/assets/dir.png");
        $this->assertNull($m->assetPath('gallery', 'dir.png'));
    }

    // ------------------------------------------------------------------ the helper for a module's class

    public function testTheContextGivesATagOrNothing(): void
    {
        $m = $this->modules();
        [$manifest] = $m->manifest('gallery');
        $context = new ModuleContext('gallery', (array)$manifest, $this->db(), $this->clock, $this->game(), $m);

        $this->assertSame('', $context->image('banner', 'banner'), 'not installed: the text stays');
        $m->install('gallery');
        $this->assertSame('', $context->image('banner', 'banner'), 'not switched on');
        $m->enable('gallery');

        $v = substr(hash_file('sha256', "$this->dir/gallery/assets/banner.png"), 0, 12);
        $this->assertSame('<img class="img-banner" src="/module/assets/gallery/banner.png?v=' . $v . '" width="960" height="120" alt="Gallery" '
            . 'loading="lazy">', $context->image('banner', 'banner'), 'the banner: its alt text is the module\'s title');
        $this->assertSame('<img class="img-banner" src="/module/assets/gallery/banner.png?v=' . $v . '" width="960" height="120" alt="The hall" '
            . 'loading="lazy">', $context->image('banner', 'img-banner', 'The hall'));
        $iv = substr(hash_file('sha256', "$this->dir/gallery/assets/icon.png"), 0, 12);
        $this->assertSame('<img class="img-icon" src="/module/assets/gallery/icon.png?v=' . $iv . '" width="32" height="32" alt="" loading="lazy">',
            $context->image('icon'), 'an icon beside text has an empty alt text, and is the default size');
        $this->assertSame('<img class="img-card" src="/module/assets/gallery/icon.png?v=' . $iv . '" width="32" height="32" alt="A &quot;&lt;b&gt;&quot; &amp; co" '
            . 'loading="lazy">', $context->image('icon', 'card', 'A "<b>" & co'), 'the alt text is escaped');
        $this->assertContains('class="img-icon"', $context->image('icon', 'huge'), 'an unknown size is an icon');
        $this->assertNotContains('style=', $context->image('icon', 'card'));

        foreach (['nothing', 'Banner', '', 'lost', 'fake', 'crest_missing'] as $key) {
            $this->assertSame('', $context->image($key), "key '$key': no picture, the text stays");
        }
        $this->assertContains('width="5" height="5"', $context->image('heavy'), 'a heavy file is still shown: it is only warned about');

        $this->assertSame('Gallery', (string)$manifest['title']);
        $this->assertSame('banner.png', $context->images()->file('banner'));
        $this->assertSame($context->images(), $context->images(), 'built once');

        // a file changed after the module was tested is not shown, with the check on
        $verified = new ModuleContext('gallery', (array)$manifest, $this->db(), $this->clock, $this->game(), $this->modules(true, $this->listed()));
        $this->assertContains('/module/assets/gallery/icon.png', $verified->image('icon'));
        file_put_contents("$this->dir/gallery/assets/icon.png", ImagesTest::png(32, 40));
        $this->assertSame('', $verified->image('icon'));
        $this->assertContains('height="40"', $context->image('icon'), 'while the check is off it is');

        // a module on API 1 has no pictures
        $old = new ModuleContext('gallery', ['api' => 1] + (array)$manifest, $this->db(), $this->clock, $this->game(), $m);
        $e = $this->assertThrows(ModuleError::class, fn() => $old->image('icon'));
        $this->assertContains('module API 1', $e->getMessage());
        $this->assertContains('"api": 2', $e->getMessage());
    }

    // ------------------------------------------------------------------ the module's views

    public function testAModulesViewsGetItsOwnPicturesAsModImg(): void
    {
        $m = $this->install();
        @mkdir("$this->dir/gallery/views/admin", 0777, true);
        file_put_contents("$this->dir/gallery/views/probe.php", "<?= \$img->tag('banner') ?>|<?= \$modImg->tag('banner', 'banner') ?>|<?= \$modImg->tag('icon') ?>");
        file_put_contents("$this->dir/gallery/views/admin/probe.php", "<?= \$modImg->tag('banner', 'banner') ?>");
        $view = new View([]);
        $with = $view->withDir("$this->dir/gallery/views")->withModuleImages($m->images('gallery'));

        $page = $with->render('probe', [], null);
        [$ruleset, $banner, $icon] = explode('|', $page);
        $this->assertSame('', $ruleset, '$img is still the ruleset\'s: this one has no pictures');
        $this->assertContains('<img class="img-banner" src="/module/assets/gallery/banner.png?v=', $banner);
        $this->assertContains('<img class="img-icon" src="/module/assets/gallery/icon.png?v=', $icon);
        $this->assertSame('', $with->render('admin/probe', [], null), 'an admin template gets none');
        $this->assertSame('||', $view->withDir("$this->dir/gallery/views")->render('probe', [], null), 'a view that is not a module\'s has none');
        $this->assertSame('||', $with->withDir("$this->dir/gallery/views")->withModuleImages(ModuleImages::none())->render('probe', [], null));
        $this->assertTrue($view->withDir("$this->dir/gallery/views") !== $with, 'the copy leaves the original alone');

        $m->disable('gallery');
        $off = explode('|', $view->withDir("$this->dir/gallery/views")->withModuleImages($m->images('gallery'))->render('probe', [], null));
        $this->assertSame(['', '', ''], $off, 'a module that is off shows nothing');
    }

    public function testTheChroniclePageShowsItsBannerAboveTheHeading(): void
    {
        $m = $this->modules(true);   // the real tested list: the shipped files match it
        $m->install('chronicle');
        $m->enable('chronicle');
        $this->assertSame(2, $m->manifest('chronicle')[0]['api'] ?? null);
        $this->assertSame(['banner' => 'banner.webp'], $m->manifest('chronicle')[0]['images'] ?? null);
        $data = ['title' => 'War chronicle', 'round' => null, 'battles' => [], 'mineOnly' => false];
        $view = (new View([]))->withDir("$this->dir/chronicle/views");

        $page = $view->withModuleImages($m->images('chronicle'))->render('chronicle', $data, null);
        $this->assertSame(1, preg_match('#^<img class="img-banner" src="/module/assets/chronicle/banner\.webp\?v=[0-9a-f]{12}" width="2172" '
            . 'height="434" alt="War chronicle" loading="lazy">\s*<h1>War chronicle</h1>#', $page), 'the banner comes first');
        $this->assertNotContains('style=', $page);

        $m->disable('chronicle');
        $text = $view->withModuleImages($m->images('chronicle'))->render('chronicle', $data, null);
        $this->assertNotContains('<img', $text, 'without the picture it is the page it was');
        $this->assertContains('<h1>War chronicle</h1>', $text);
    }

    public function testTheTestedListCoversTheChroniclesBanner(): void
    {
        $verified = require __DIR__ . '/../../config/modules.php';
        $list = $verified['chronicle']['1.2.0'] ?? [];
        $this->assertTrue(isset($list['assets/banner.webp']), 'the banner is in the list');
        $this->assertSame(hash_file('sha256', self::SHIPPED . '/chronicle/assets/banner.webp'), $list['assets/banner.webp'] ?? null);

        $m = $this->modules(true);
        $this->assertSame([], $m->fileProblems('chronicle', '1.2.0'));
        file_put_contents("$this->dir/chronicle/assets/banner.webp", ImagesTest::png(10, 10));
        $this->assertSame(['assets/banner.webp has been changed'], $m->fileProblems('chronicle', '1.2.0'));
        $e = $this->assertThrows(ModuleError::class, fn() => $m->install('chronicle'));
        $this->assertContains('assets/banner.webp has been changed', $e->getMessage());
        unlink("$this->dir/chronicle/assets/banner.webp");
        $this->assertSame(['assets/banner.webp is missing'], $m->fileProblems('chronicle', '1.2.0'));
        file_put_contents("$this->dir/chronicle/assets/extra.png", ImagesTest::png(10, 10));
        $this->assertContains('assets/extra.png is not part of the tested version', implode("\n", $m->fileProblems('chronicle', '1.2.0')));

        // the banner is a real picture within the limits
        $size = getimagesize(self::SHIPPED . '/chronicle/assets/banner.webp');
        $this->assertSame([2172, 434], [$size[0] ?? 0, $size[1] ?? 0]);
        $this->assertTrue(filesize(self::SHIPPED . '/chronicle/assets/banner.webp') < 512 * 1024, 'under 512 KB');
    }

    // ------------------------------------------------------------------ files

    public static function copy(string $from, string $to): void
    {
        @mkdir($to, 0777, true);
        foreach (scandir($from) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("$from/$f") ? self::copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    }

    public static function remove(string $dir): void
    {
        foreach (is_dir($dir) || is_link($dir) ? (scandir($dir) ?: []) : [] as $f) {
            if ($f !== '.' && $f !== '..') {
                is_dir("$dir/$f") && !is_link("$dir/$f") ? self::remove("$dir/$f") : unlink("$dir/$f");
            }
        }
        @rmdir($dir);
    }
}
