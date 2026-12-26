<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\AssetFiles;
use RealmForge\Core\Csrf;
use RealmForge\Core\Images;
use RealmForge\Core\Lang;
use RealmForge\Core\Modules;
use RealmForge\Core\RulesetAssets;
use RealmForge\Core\Rulesets;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Images for rulesets (docs/ENGINE_PLAN.md 0.5.0 part 2, batch 1, #70): the `images` section and what the schema
 * refuses, its defaults, the tag (versioned URL, size class, width and height, alt text, no inline style), the fallback to
 * text, the package check's warnings, the shared file rules, and the demo's pictures in the tested-version list.
 * Needs no database; the pages over HTTP are in ImagesPageTest.
 */
final class ImagesTest extends TestCase
{
    /** A valid PNG of the given size, written by hand so the tests need no image library. */
    public static function png(int $w, int $h, string $fill = "\x20\x40\x60\xff"): string
    {
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $raw = str_repeat("\0" . str_repeat($fill, $w), $h);
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0)) . $chunk('IDAT', (string)gzcompress($raw))
            . $chunk('IEND', '');
    }

    /**
     * A package `pack` with the given files in assets/; returns the folder of packages.
     * @param array<string,string> $assets file name => bytes
     */
    private static function pack(array $assets, array $config = []): string
    {
        $files = [];
        foreach ($assets as $name => $bytes) {
            $files["assets/$name"] = $bytes;
        }
        return RulesetPackagesTest::package('pack', [], $config, $files);
    }

    private static function testConfig(): array
    {
        return require __DIR__ . '/../rulesets/test.php';
    }

    /** The problems with the test ruleset given an `images` section. @return list<string> */
    private function problems(mixed $images): array
    {
        $c = self::testConfig();
        $c['images'] = $images;
        return (new RulesetSchema())->validate($c);
    }

    private function assertProblem(string $path, mixed $images): void
    {
        $problems = $this->problems($images);
        $this->assertTrue($problems !== [], "expected a problem at $path");
        $this->assertContains($path . ' ', implode("\n", $problems) . ' ');
    }

    // ------------------------------------------------------------------ the schema

    public function testTheSchemaAcceptsGoodImages(): void
    {
        $this->assertSame([], $this->problems([
            'logo' => 'logo.png', 'banner' => 'banner.webp', 'favicon' => 'favicon.png', 'logo_has_name' => true,
            'races' => ['human' => 'h.png', 'elf' => 'e.JPG'],
            'units' => ['soldier' => 's.gif', 'archer' => 'a.jpeg'],
            'buildings' => ['house' => 'house.png'],
            'land_types' => ['plains' => 'plains.png', 'hills' => 'hills.png'],
            'ops' => ['scout' => 'scout.png'],
            'attack_types' => ['raid' => 'raid.png'],
            'resources' => ['gold' => 'gold.png', 'ore' => 'ore.png'],
            'terrain' => ['forest' => 'forest.png', 'sea_1' => 'sea.png'],
        ]), 'every kind');
        $this->assertSame([], $this->problems([]), 'an empty section is fine');
        $this->assertSame([], $this->problems(['races' => []]), 'so is an empty kind');
        $c = self::testConfig();
        $this->assertSame([], (new RulesetSchema())->validate($c), 'and no section at all');
    }

    public function testTheSchemaRefusesWhatIsWrong(): void
    {
        $this->assertProblem('images', 'logo.png');
        $this->assertProblem('images', ['logo.png', 'banner.png']);
        $this->assertProblem('images.flags', ['flags' => ['a' => 'a.png']]);
        // logo_has_name is true or false and nothing else
        foreach (['yes', 1, 0, '1', null, [], ['logo.png']] as $bad) {
            $this->assertProblem('images.logo_has_name', ['logo' => 'l.png', 'logo_has_name' => $bad]);
        }
        $this->assertSame([], $this->problems(['logo_has_name' => false]), 'false is fine, with or without a logo');
        $this->assertProblem('images.races', ['races' => 'human.png']);
        $this->assertProblem('images.races', ['races' => ['human.png']]);
        // a key the matching section does not have
        $this->assertProblem('images.races.orc', ['races' => ['orc' => 'orc.png']]);
        $this->assertProblem('images.units.dragon', ['units' => ['dragon' => 'd.png']]);
        $this->assertProblem('images.buildings.castle', ['buildings' => ['castle' => 'c.png']]);
        $this->assertProblem('images.land_types.lava', ['land_types' => ['lava' => 'l.png']]);
        $this->assertProblem('images.ops.curse', ['ops' => ['curse' => 'c.png']]);
        $this->assertProblem('images.attack_types.siege', ['attack_types' => ['siege' => 's.png']]);
        $this->assertProblem('images.resources.mana', ['resources' => ['mana' => 'm.png']]);
        $this->assertProblem('images.terrain.Bad Key', ['terrain' => ['Bad Key' => 't.png']]);
        // a name that is not a plain file name of an image type
        foreach (['../logo.png', 'sub/logo.png', 'a b.png', 'logo', 'logo.exe', 'logo.php', 'logo.png.php', '.png', 'logo.css',
            str_repeat('a', 70) . '.png', '..png', 'a..b.png', '', ' logo.png'] as $bad) {
            $this->assertProblem('images.logo', ['logo' => $bad]);
            $this->assertProblem('images.races.human', ['races' => ['human' => $bad]]);
        }
        $this->assertProblem('images.logo', ['logo' => 7]);
        $this->assertProblem('images.favicon', ['favicon' => 7]);
        $this->assertProblem('images.favicon', ['favicon' => ['favicon.png']]);
        $this->assertProblem('images.banner', ['banner' => ['banner.png']]);
        $this->assertProblem('images.units.soldier', ['units' => ['soldier' => null]]);
        // SVG can carry script and is refused everywhere
        foreach (['logo.svg', 'logo.SVG', 'logo.svgz'] as $svg) {
            $this->assertProblem('images.logo', ['logo' => $svg]);
            $this->assertProblem('images.banner', ['banner' => $svg]);
            $this->assertProblem('images.favicon', ['favicon' => $svg]);
            $this->assertProblem('images.units.soldier', ['units' => ['soldier' => $svg]]);
        }
        $this->assertContains('SVG is not accepted', implode("\n", $this->problems(['logo' => 'logo.svg'])));
        $this->assertContains('SVG is not accepted', implode("\n", $this->problems(['favicon' => 'icon.svg'])));
    }

    public function testTheFaviconMustBeAPngByName(): void
    {
        $this->assertSame([], $this->problems(['favicon' => 'icon.png']));
        $this->assertSame([], $this->problems(['favicon' => 'ICON.PNG']));
        foreach (['icon.jpg', 'icon.jpeg', 'icon.webp', 'icon.gif'] as $other) {
            $this->assertProblem('images.favicon', ['favicon' => $other]);
            $this->assertContains('must be a PNG', implode("\n", $this->problems(['favicon' => $other])));
            $this->assertSame([], $this->problems(['logo' => $other]), 'the logo may be any image type');
        }
    }

    public function testTheLimitsAreNotTheSchemasConcern(): void
    {
        // 301 terrain pictures and files that are not there are still a valid config: the package check warns, nothing refuses
        $many = [];
        for ($i = 1; $i <= 301; $i++) {
            $many["t$i"] = "t$i.png";
        }
        $this->assertSame([], $this->problems(['terrain' => $many]));
    }

    public function testTheRulesetGivesTheSectionWithItsDefaults(): void
    {
        $none = (new ConfigRuleset(self::testConfig()))->images();
        $this->assertSame(['logo' => null, 'banner' => null, 'favicon' => null, 'logo_has_name' => false, 'races' => [], 'units' => [], 'buildings' => [],
            'land_types' => [], 'ops' => [], 'attack_types' => [], 'resources' => [], 'terrain' => []], $none, 'a ruleset that sets nothing has no pictures');
        $c = self::testConfig();
        $c['images'] = ['logo' => 'l.png', 'units' => ['soldier' => 's.png'], 'ops' => []];
        $set = (new ConfigRuleset($c))->images();
        $this->assertSame('l.png', $set['logo']);
        $this->assertNull($set['banner']);
        $this->assertSame(['soldier' => 's.png'], $set['units']);
        $this->assertSame([], $set['ops']);
        $this->assertSame(array_keys($none), array_keys($set));
        $this->assertSame(array_keys($none), array_merge(Images::SINGLE, ['logo_has_name'], array_keys(Images::KEYED)), 'the kinds are the constants\'');
        $c['images'] = ['logo' => 'l.png', 'logo_has_name' => true];
        $this->assertTrue((new ConfigRuleset($c))->images()['logo_has_name']);
        // what does not have the right shape is dropped, not fatal
        $this->assertSame(['logo' => null, 'banner' => null, 'favicon' => null, 'logo_has_name' => false] + array_fill_keys(array_keys(Images::KEYED), []),
            Images::normalize(['logo' => 5, 'logo_has_name' => 'yes', 'races' => 'x', 'units' => ['a' => 3]]));
    }

    // ------------------------------------------------------------------ the tag

    public function testATagCarriesTheVersionTheSizeAndNoInlineStyle(): void
    {
        $png = self::png(5, 7);
        $dir = self::pack(['elf.png' => $png, 'wide.png' => self::png(40, 10)]);
        try {
            $images = ['logo' => null, 'banner' => 'wide.png', 'favicon' => null, 'logo_has_name' => false, 'races' => ['elf' => 'elf.png'], 'units' => [], 'buildings' => [],
                'land_types' => [], 'ops' => [], 'attack_types' => [], 'resources' => [], 'terrain' => []];
            $img = new Images($images, 'pack', new Lang('pack'), 'Pack Realm', $dir);
            $version = substr(hash('sha256', $png), 0, 12);
            $tag = $img->tag('races', 'elf', 'icon');
            $this->assertSame('<img class="img-icon" src="/ruleset/assets/elf.png?v=' . $version . '" width="5" height="7" alt="" loading="lazy">', $tag);
            $this->assertSame(RulesetAssets::url('pack', 'elf.png', $dir), html_entity_decode((string)preg_replace('/^.*src="([^"]+)".*$/', '$1', $tag)));
            foreach (['icon' => 'img-icon', 'card' => 'img-card', 'banner' => 'img-banner', 'img-card' => 'img-card', 'huge' => 'img-icon'] as $size => $class) {
                $this->assertContains("class=\"$class\"", $img->tag('races', 'elf', $size), "size $size");
            }
            $this->assertNotContains('style', $tag);
            $this->assertContains('width="40" height="10"', $img->tag('banner', null, 'banner'), 'the file\'s own size');
            // a changed file has a new address
            $before = $img->tag('races', 'elf');
            file_put_contents("$dir/pack/assets/elf.png", self::png(5, 7, "\x01\x02\x03\xff"));
            $this->assertTrue($img->tag('races', 'elf') !== $before, 'the version follows the content');
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testTheAltTextIsTheNameOrEmptyWhereTheNameIsPrinted(): void
    {
        $dir = self::pack(['a.png' => self::png(2, 2), 'b.png' => self::png(2, 2), 'l.png' => self::png(2, 2)]);
        try {
            $images = Images::normalize(['logo' => 'l.png', 'banner' => 'b.png', 'races' => ['dwarf' => 'a.png'], 'resources' => ['gold' => 'a.png'],
                'units' => ['soldier' => 'a.png'], 'ops' => ['bless' => 'a.png'], 'attack_types' => ['fire_arrows' => 'a.png'],
                'land_types' => ['marsh' => 'a.png'], 'buildings' => ['house' => 'a.png']]);
            $img = new Images($images, 'pack', new Lang('pack'), 'Pack & "Realm"', $dir);
            $this->assertContains('alt=""', $img->tag('races', 'dwarf'), 'a name printed beside it');
            $this->assertContains('alt=""', $img->tag('races', 'dwarf', 'icon', true));
            $this->assertContains('alt="Dwarf"', $img->tag('races', 'dwarf', 'icon', false), 'the name, when it is not');
            $this->assertContains('alt="Fire arrows"', $img->tag('attack_types', 'fire_arrows', 'icon', false));
            $this->assertContains('alt="Marsh"', $img->tag('land_types', 'marsh', 'icon', false));
            foreach (['units' => 'soldier', 'ops' => 'bless', 'buildings' => 'house', 'resources' => 'gold'] as $kind => $key) {
                $this->assertContains('alt="' . ucfirst($key) . '"', $img->tag($kind, $key, 'icon', false), $kind);
            }
            // the banner's is the game's name, escaped, even where the name is printed
            $this->assertContains('alt="Pack &amp; &quot;Realm&quot;"', $img->tag('banner', null, 'banner'));
            $this->assertContains('alt="Pack &amp; &quot;Realm&quot;"', $img->tag('banner', null, 'banner', true));
            $this->assertContains('alt=""', $img->tag('logo'), 'the logo sits beside the game\'s name');
            $this->assertContains('alt="Pack &amp; &quot;Realm&quot;"', $img->tag('logo', null, 'icon', false));
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testAThingWithNoPictureAMissingFileOrAnUnreadableOneGivesNothing(): void
    {
        $dir = self::pack(['ok.png' => self::png(2, 2), 'text.png' => 'not an image at all']);
        try {
            $images = Images::normalize(['logo' => 'gone.png', 'races' => ['elf' => 'ok.png', 'dwarf' => 'gone.png', 'human' => 'text.png']]);
            $img = new Images($images, 'pack', new Lang('pack'), 'Pack', $dir);
            $this->assertContains('<img ', $img->tag('races', 'elf'));
            $this->assertSame('', $img->tag('races', 'dwarf'), 'a file that is missing');
            $this->assertSame('', $img->tag('races', 'human'), 'a file that is not an image');
            $this->assertSame('', $img->tag('races', 'orc'), 'a key with no entry');
            $this->assertSame('', $img->tag('races'), 'no key');
            $this->assertSame('', $img->tag('units', 'soldier'), 'a kind with no entries');
            $this->assertSame('', $img->tag('logo'), 'a logo that is missing');
            $this->assertSame('', $img->tag('banner'), 'no banner');
            $this->assertSame('', $img->tag('flags', 'a'), 'a kind that does not exist');
            $this->assertSame('', Images::none()->tag('races', 'elf'));
            $this->assertSame('', (new Images($images, 'nosuchpackage', null, '', $dir))->tag('races', 'elf'), 'no such package');
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testViewsGetThePicturesAsImgAndAdminTemplatesGetNone(): void
    {
        $dir = self::pack(['a.png' => self::png(3, 3)]);
        $views = sys_get_temp_dir() . '/rf_imgviews_' . bin2hex(random_bytes(4));
        mkdir("$views/admin", 0777, true);
        file_put_contents("$views/shows.php", '<p><?= $img->tag(\'races\', \'elf\') ?></p>');
        file_put_contents("$views/admin/shows.php", '<p><?= $img->tag(\'races\', \'elf\') ?></p>');
        try {
            $view = new View([], $views);
            $this->assertSame('<p></p>', $view->render('shows', [], null), 'a view with no pictures set gets none');
            $view->useImages(new Images(Images::normalize(['races' => ['elf' => 'a.png']]), 'pack', null, 'Pack', $dir));
            $this->assertContains('<img class="img-icon"', $view->render('shows', [], null));
            $this->assertSame('<p></p>', $view->render('admin/shows', [], null), 'admin pages show none');
            $this->assertContains('<img class="img-icon"', $view->withDir($views)->render('shows', [], null), 'a copy keeps them');
        } finally {
            RulesetPackagesTest::remove($dir);
            unlink("$views/shows.php");
            unlink("$views/admin/shows.php");
            rmdir("$views/admin");
            rmdir($views);
        }
    }

    // ------------------------------------------------------------------ the package check

    public function testTheWarningsNameWhatIsAmissAndAGoodPackageHasNone(): void
    {
        $dir = self::pack([
            'ok.png' => self::png(32, 32),
            'big.png' => self::png(5, 5) . random_bytes(600 * 1024),
            'tall.png' => self::png(1, 1025),
            'wide.png' => self::png(2401, 1),
            'banner.png' => self::png(2000, 100),
            'shared.png' => self::png(1500, 100),
            'text.png' => 'not an image at all',
        ]);
        try {
            $this->assertSame([], Images::warnings('pack', null, $dir), 'no section');
            $this->assertSame([], Images::warnings('pack', ['logo' => 'ok.png', 'banner' => 'banner.png', 'races' => ['elf' => 'ok.png']], $dir),
                'a banner may be 2400 wide');
            $w = implode("\n", Images::warnings('pack', ['races' => ['elf' => 'gone.png']], $dir));
            $this->assertContains('assets/gone.png is missing (races.elf)', $w);
            $this->assertContains('so its text is shown without the picture', $w);
            $this->assertContains('assets/big.png is', implode("\n", Images::warnings('pack', ['logo' => 'big.png'], $dir)));
            $this->assertContains('KB, over the 512 KB limit', implode("\n", Images::warnings('pack', ['logo' => 'big.png'], $dir)));
            $this->assertContains('assets/tall.png is 1 x 1025 pixels, over the 1024 a side', implode("\n", Images::warnings('pack', ['units' => ['soldier' => 'tall.png']], $dir)));
            $this->assertContains('over the 2400 a side', implode("\n", Images::warnings('pack', ['banner' => 'wide.png'], $dir)));
            $this->assertContains('assets/text.png is not an image', implode("\n", Images::warnings('pack', ['logo' => 'text.png'], $dir)));
            // the banner's room is for a file used only as the banner or the logo (a wordmark is wide, #211)
            $this->assertSame([], Images::warnings('pack', ['banner' => 'shared.png'], $dir));
            $this->assertSame([], Images::warnings('pack', ['logo' => 'shared.png'], $dir), 'a wordmark logo of 1500 x 100');
            $this->assertSame([], Images::warnings('pack', ['banner' => 'shared.png', 'logo' => 'shared.png'], $dir));
            $this->assertSame([], Images::warnings('pack', ['logo' => 'banner.png', 'logo_has_name' => true], $dir), 'the flag is not a file');
            $this->assertContains('assets/wide.png is 2401 x 1 pixels, over the 2400 a side', implode("\n", Images::warnings('pack', ['logo' => 'wide.png'], $dir)));
            $this->assertContains('assets/shared.png is 1500 x 100 pixels, over the 1024 a side',
                implode("\n", Images::warnings('pack', ['logo' => 'shared.png', 'units' => ['soldier' => 'shared.png']], $dir)), 'a file used for something else too');
            // a file used twice is checked once
            $this->assertCount(1, Images::warnings('pack', ['units' => ['soldier' => 'tall.png', 'spy' => 'tall.png'], 'logo' => 'tall.png'], $dir));
            // more than 300 files
            $many = [];
            for ($i = 1; $i <= 301; $i++) {
                $many["t$i"] = "t$i.png";
            }
            $this->assertContains('lists 301 images, over the 300', implode("\n", Images::warnings('pack', ['terrain' => $many], $dir)));
            $this->assertNotContains('lists', implode("\n", Images::warnings('pack', ['terrain' => array_slice($many, 0, 300)], $dir)));
            $this->assertSame(300, Images::MAX_IMAGES);
            $this->assertSame(512 * 1024, Images::MAX_BYTES);
            $this->assertSame([1024, 2400], [Images::MAX_SIDE, Images::MAX_BANNER_SIDE]);
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testTheFaviconWarningsAndTheUrl(): void
    {
        $dir = self::pack([
            'icon.png' => self::png(64, 64),
            'tiny.png' => self::png(8, 8),
            'huge.png' => self::png(600, 600),
            'edge16.png' => self::png(16, 16),
            'edge512.png' => self::png(512, 512),
            'flat.png' => self::png(64, 32),
            'text.png' => 'not an image at all',
        ]);
        $warn = static fn(string $file): string => implode("\n", Images::warnings('pack', ['favicon' => $file], $dir));
        try {
            $this->assertSame([], Images::warnings('pack', ['favicon' => 'icon.png'], $dir), 'a square PNG is fine');
            $this->assertSame('', $warn('edge16.png'), '16 pixels is the smallest');
            $this->assertSame('', $warn('edge512.png'), '512 pixels is the largest');
            $this->assertContains('assets/flat.png is the favicon and is 64 x 32 pixels, which is not square', $warn('flat.png'));
            $this->assertContains('assets/tiny.png is the favicon and is 8 pixels a side, outside 16 to 512', $warn('tiny.png'));
            $this->assertContains('assets/huge.png is the favicon and is 600 pixels a side, outside 16 to 512', $warn('huge.png'));
            $this->assertContains('assets/text.png is not an image', $warn('text.png'));
            $this->assertNotContains('favicon', $warn('text.png'), 'an unreadable file is reported once');
            $this->assertContains('assets/gone.png is missing (favicon)', implode("\n", Images::warnings('pack', ['favicon' => 'gone.png'], $dir)));
            // only the favicon is held to this: the same file as the logo is not
            $this->assertSame([], Images::warnings('pack', ['logo' => 'flat.png'], $dir));
            $this->assertContains('not square', implode("\n", Images::warnings('pack', ['logo' => 'flat.png', 'favicon' => 'flat.png'], $dir)),
                'a file shared with another kind is still checked as the favicon');

            // the URL a page links: the versioned asset, or null so the page falls back to the engine's icon
            $img = static fn(?string $file): Images => new Images(Images::normalize($file === null ? [] : ['favicon' => $file]), 'pack', null, 'Pack', $dir);
            $this->assertSame(RulesetAssets::url('pack', 'icon.png', $dir), $img('icon.png')->favicon());
            $this->assertSame(1, preg_match('#^/ruleset/assets/icon\.png\?v=[0-9a-f]{12}$#', (string)$img('icon.png')->favicon()));
            $this->assertNull($img(null)->favicon(), 'none set');
            $this->assertNull($img('gone.png')->favicon(), 'a file that is missing');
            $this->assertNull($img('text.png')->favicon(), 'a file that is not an image');
            $this->assertNull(Images::none()->favicon());
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testAPageLinksTheFaviconItIsGivenOrTheEnginesOwn(): void
    {
        $views = sys_get_temp_dir() . '/rf_favviews_' . bin2hex(random_bytes(4));
        mkdir("$views/admin", 0777, true);
        file_put_contents("$views/plain.php", '<p>plain</p>');
        file_put_contents("$views/admin/plain.php", '<p>admin</p>');
        $icon = '/ruleset/assets/icon.png?v=0123456789ab';
        $link = static fn(string $url): string => '<link rel="icon" type="image/png" href="' . $url . '">';
        try {
            foreach (['plain' => 'a player page', 'admin/plain' => 'an admin page'] as $template => $where) {
                $view = new View(['gameName' => 'Pack', 'admin' => false, 'csrf' => new Csrf(new Session())], $views);
                $own = $view->render($template);
                $this->assertContains($link(asset('/assets/favicon.png')), $own, "$where without a favicon links the engine's");
                $this->assertContains('<link rel="apple-touch-icon" href="' . asset('/assets/apple-touch-icon.png') . '">', $own, "$where: the engine's touch icon");
                $this->assertSame(1, substr_count($own, 'rel="icon"'), "$where: one icon link");
                $view->useFavicon($icon);
                $html = $view->render($template);
                $this->assertContains($link($icon), $html, "$where links the ruleset's favicon");
                $this->assertContains('<link rel="apple-touch-icon" href="' . $icon . '">', $html, "$where: the touch icon is the same");
                $this->assertNotContains('/assets/favicon.png', $html, "$where: not the engine's");
                $this->assertTrue(strpos($html, 'rel="icon"') < strpos($html, '<link rel="stylesheet"'), "$where: in the head, before the sheets");
                $view->useFavicon(null);
                $this->assertContains($link(asset('/assets/favicon.png')), $view->render($template), "$where: null is the engine's again");
            }
            $this->assertTrue(is_file(__DIR__ . '/../../public/assets/favicon.png'), "the engine's own icon is in the web root");
        } finally {
            unlink("$views/plain.php");
            unlink("$views/admin/plain.php");
            rmdir("$views/admin");
            rmdir($views);
        }
    }

    public function testTheAdminRulesetPageShowsTheWarningsAsAWarningNotARefusal(): void
    {
        $view = new View([], null);
        $data = ['title' => 'Ruleset', 'flash' => null, 'current' => 'hearthvale', 'familyName' => 'Empire', 'running' => ['name' => 'Hearthvale', 'version' => '1.20.0'],
            'others' => [], 'problems' => [], 'ownProblems' => [], 'roundRunning' => false, 'lastBackup' => null, 'config' => [],
            'csrf' => new \RealmForge\Core\Csrf(new \RealmForge\Core\Session()), 'adminPage' => true, 'adminLinks' => []];
        $clean = $view->render('admin/ruleset', $data + ['imageWarnings' => []], null);
        $this->assertNotContains('Its pictures', $clean);
        $warned = $view->render('admin/ruleset', $data + ['imageWarnings' => ['assets/x.png is missing (logo)', 'assets/y.png is 9 KB']], null);
        $this->assertContains('<p class="notice warn" role="status">Its pictures: assets/x.png is missing (logo); assets/y.png is 9 KB.', $warned);
        $this->assertContains('The game runs anyway', $warned);
        $this->assertNotContains('notice error', $warned, 'it is not a refusal');
    }

    // ------------------------------------------------------------------ the shared file rules

    public function testTheFileRulesAreTheSameForEveryPackage(): void
    {
        $this->assertSame(RulesetAssets::TYPES, AssetFiles::TYPES);
        $this->assertSame(RulesetAssets::IMAGES, AssetFiles::IMAGES);
        $this->assertFalse(isset(AssetFiles::TYPES['svg']));
        foreach (['a.png', 'a-b_c.2.JPG', 'a.webp', 'a.gif', 'a.css'] as $ok) {
            $this->assertTrue(AssetFiles::validName($ok) && RulesetAssets::validName($ok), $ok);
        }
        foreach (['a.svg', '../a.png', 'a/b.png', 'a..png', '.png', 'a.php', 'a b.png', '', 'a.png%00.php'] as $bad) {
            $this->assertFalse(AssetFiles::validName($bad) || RulesetAssets::validName($bad), $bad);
        }
        $this->assertSame('image/png', AssetFiles::type('a.png'));
        $this->assertSame('image/jpeg', AssetFiles::type('a.JPEG'));
        $this->assertSame('text/css; charset=utf-8', AssetFiles::type('a.css'));
        $this->assertSame('public, max-age=31536000, immutable', AssetFiles::cacheControl('a.png'));
        $this->assertSame('public, max-age=31536000, immutable', AssetFiles::cacheControl('a.webp'));
        $this->assertSame('public, max-age=86400', AssetFiles::cacheControl('a.css'), 'a stylesheet keeps its day');
        $this->assertTrue(AssetFiles::isImage('a.png') && !AssetFiles::isImage('a.css') && AssetFiles::isStylesheet('a.css'));
    }

    public function testThePathStaysInsideTheAssetsFolder(): void
    {
        $dir = self::pack(['a.png' => self::png(1, 1)], []);
        file_put_contents("$dir/pack/secret.png", 'x');
        try {
            $pack = "$dir/pack";
            $this->assertTrue(AssetFiles::path($pack, 'a.png') !== null);
            $this->assertNull(AssetFiles::path($pack, 'secret.png'), 'a file beside the folder');
            $this->assertNull(AssetFiles::path($pack, '../secret.png'));
            $this->assertNull(AssetFiles::path($pack, 'nothing.png'));
            $this->assertNull(AssetFiles::path($pack . '/nowhere', 'a.png'));
            $this->assertSame('/ruleset/assets/a.png?v=' . substr(hash('sha256', self::png(1, 1)), 0, 12), AssetFiles::url('/ruleset/assets/', $pack, 'a.png'));
            $this->assertNull(AssetFiles::url('/x/', $pack, 'nothing.png'));
            if (function_exists('symlink') && @symlink("$dir/pack/secret.png", "$dir/pack/assets/link.png")) {
                $this->assertNull(AssetFiles::path($pack, 'link.png'), 'a link out of the folder');
                unlink("$dir/pack/assets/link.png");
            }
        } finally {
            unlink("$dir/pack/secret.png");
            RulesetPackagesTest::remove($dir);
        }
    }

    // ------------------------------------------------------------------ the demo's pictures

    public function testTheDemoPicturesAreAllThereAndInsideTheLimits(): void
    {
        $demo = Rulesets::load('hearthvale');
        $this->assertSame([], (new RulesetSchema())->validate($demo));
        $this->assertSame([], Images::warnings('hearthvale', $demo['images']), 'every file is there, readable and small');
        $images = (new ConfigRuleset($demo))->images();
        $this->assertSame('logo.webp', $images['logo']);
        $this->assertSame('banner.webp', $images['banner']);
        foreach (['races' => 3, 'land_types' => 3, 'buildings' => 7, 'units' => 4, 'ops' => 10, 'attack_types' => 5, 'terrain' => 5, 'resources' => 4] as $kind => $n) {
            $this->assertCount($n, $images[$kind], $kind);
        }
        // each race, land type and unit has a picture, so the demo shows every part
        $rules = new ConfigRuleset($demo);
        $this->assertSame(array_keys($rules->races()), array_keys($images['races']));
        $this->assertSame(array_keys($rules->landTypes()), array_keys($images['land_types']));
        $this->assertSame(array_keys($rules->units()), array_keys($images['units']));
        $this->assertSame(array_keys($rules->buildings()), array_keys($images['buildings']));
        foreach (array_merge(glob(__DIR__ . '/../../rulesets/hearthvale/assets/*.webp') ?: [], glob(__DIR__ . '/../../rulesets/hearthvale/assets/*.png') ?: []) as $file) {
            $this->assertTrue(filesize($file) < Images::MAX_BYTES, basename($file) . ' is inside the size limit');
        }
        // every op and every attack type of the demo has a picture of its own
        $this->assertSame(array_keys($demo['ops']), array_keys($images['ops']));
        $this->assertSame(array_keys($demo['attack_types']), array_keys($images['attack_types']));
    }

    public function testARoundModifierThatTakesAwayOpsAndAttackTypesTakesTheirPicturesToo(): void
    {
        $demo = Rulesets::load('hearthvale');
        $peaceful = \RealmForge\Rulesets\RoundModifiers::apply($demo, ['peaceful']);
        $this->assertSame([], (new RulesetSchema())->validate($peaceful), 'the schema still passes');
        $this->assertFalse(isset($peaceful['images']['ops']) || isset($peaceful['images']['attack_types']));
        $this->assertSame($demo['images']['units'], $peaceful['images']['units'], 'the other pictures stay');
        $this->assertSame('logo.webp', $peaceful['images']['logo']);
    }

    public function testTheDemoHashListCoversTheImagesAndAChangedImageFailsVerification(): void
    {
        $demo = Rulesets::load('hearthvale');
        $version = (string)$demo['version'];
        $real = dirname(__DIR__, 2) . '/rulesets/hearthvale';
        $listed = Rulesets::tested()['hearthvale'][$version] ?? [];
        $this->assertSame(Modules::hashes($real), $listed, 'config/rulesets.php lists every file of the package as it is');
        $files = [];
        array_walk_recursive($demo['images'], static function (string $file) use (&$files): void {
            $files[] = $file;
        });
        $this->assertTrue(count($files) >= 28, 'the demo names its pictures');
        foreach ($files as $file) {
            $this->assertTrue(isset($listed["assets/$file"]), "assets/$file is in the hash list");
        }
        // a package with one image changed is not taken
        $dir = sys_get_temp_dir() . '/rf_demo_' . bin2hex(random_bytes(4));
        mkdir("$dir/hearthvale/assets", 0777, true);
        mkdir("$dir/hearthvale/lang", 0777, true);
        foreach (array_keys($listed) as $file) {
            copy("$real/$file", "$dir/hearthvale/$file");
        }
        try {
            $tested = ['hearthvale' => [$version => $listed]];
            Rulesets::forget();
            $this->assertSame([], Rulesets::fileProblems('hearthvale', true, $tested, $dir), 'the copy matches');
            file_put_contents("$dir/hearthvale/assets/logo.webp", self::png(2, 2));
            Rulesets::forget();
            $problems = implode('|', Rulesets::fileProblems('hearthvale', true, $tested, $dir));
            $this->assertContains('assets/logo.webp', $problems, 'a changed image fails verification');
            $this->assertSame([], Rulesets::fileProblems('hearthvale', false, $tested, $dir), 'unless the check is off');
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }
}
