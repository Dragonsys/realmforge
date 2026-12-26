<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\RulesetAssets;
use RealmForge\Core\Rulesets;
use RealmForge\Core\Themes;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * A ruleset's colours and the themes players choose from (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 4, #58 and #74): the
 * schema's refusals, what the generated stylesheet holds, which theme a visitor gets (a saved choice, the admin's limits
 * and default, a stale choice), what a package must hold, and the image types its route serves. Needs no database; the
 * pages over HTTP are in ThemesPageTest.
 */
final class ThemesTest extends TestCase
{
    private const GOOD = ['colors' => ['bg' => '#102030', 'panel' => '#1A2B3C', 'accent' => '#fa0'], 'font' => 'serif'];

    private static function testConfig(): array
    {
        return require __DIR__ . '/../rulesets/test.php';
    }

    /** @return list<string> */
    private function problems(array $set): array
    {
        return (new RulesetSchema())->validate($set + self::testConfig());
    }

    private function assertProblem(string $path, array $set): void
    {
        $problems = $this->problems($set);
        $this->assertTrue($problems !== [], "expected a problem at $path");
        $this->assertContains($path . ' ', implode("\n", $problems) . ' ');
    }

    /** A ruleset's theme() for a config. */
    private function theme(array $set): array
    {
        return (new ConfigRuleset($set + self::testConfig()))->theme();
    }

    private function themes(array $set, array $config = [], string $ruleset = '', ?string $dir = null): Themes
    {
        return new Themes($this->theme($set), $ruleset, $config, $dir);
    }

    private const TWO = ['themes' => [
        'dusk' => ['colors' => ['bg' => '#101820', 'accent' => '#88aaff']],
        'dawn' => ['colors' => ['bg' => '#f8f0e0', 'text' => '#222222', 'accent' => '#aa4400'], 'font' => 'mono'],
        'noon' => ['colors' => ['bg' => '#ffffff']],
    ], 'default_theme' => 'dawn'];

    // ------------------------------------------------------------------ the schema

    public function testTheSchemaTakesGoodThemes(): void
    {
        $this->assertSame([], $this->problems([]), 'a ruleset that sets nothing is valid');
        $this->assertSame([], $this->problems(['theme' => self::GOOD]));
        $this->assertSame([], $this->problems(['theme' => []]));
        $this->assertSame([], $this->problems(['theme' => ['colors' => array_fill_keys(Themes::COLORS, '#abcdef')]]));
        $this->assertSame([], $this->problems(self::TWO));
        $this->assertSame([], $this->problems(['themes' => ['one' => self::GOOD + ['stylesheet' => 'one.css', 'background' => 'one.webp']]]));
        foreach (array_keys(Themes::FONTS) as $font) {
            $this->assertSame([], $this->problems(['theme' => ['font' => $font]]), $font);
        }
        foreach (['a.png', 'a.JPG', 'a.jpeg', 'a.webp', 'a.gif'] as $image) {
            $this->assertSame([], $this->problems(['theme' => ['background' => $image]]), $image);
        }
    }

    public function testTheSchemaRefusesABadColour(): void
    {
        foreach (['red', '#12', '#1234', '#12345', '#1234567', '#ggg', '#gggggg', '123456', 'rgb(1,2,3)', '#fff;}body{display:none', '', ' #fff',
            "#fff\n", 'url(x)', '#12345g'] as $bad) {
            $this->assertProblem('theme.colors.bg', ['theme' => ['colors' => ['bg' => $bad]]]);
            $this->assertProblem('themes.night.colors.text', ['themes' => ['night' => ['colors' => ['text' => $bad]]]]);
        }
        $this->assertProblem('theme.colors.bg', ['theme' => ['colors' => ['bg' => 123456]]]);
        $this->assertProblem('theme.colors.bg', ['theme' => ['colors' => ['bg' => ['#fff']]]]);
        $this->assertContains('hex colour', implode("\n", $this->problems(['theme' => ['colors' => ['bg' => 'red']]])), 'the message says what is wanted');
    }

    public function testTheSchemaRefusesUnknownKeysAFontAndFiles(): void
    {
        $this->assertProblem('theme.colors.background', ['theme' => ['colors' => ['background' => '#fff']]]);
        $this->assertProblem('theme.colors.Bg', ['theme' => ['colors' => ['Bg' => '#fff']]]);
        $this->assertProblem('theme.colors', ['theme' => ['colors' => ['#fff']]]);
        $this->assertProblem('theme.colors', ['theme' => ['colors' => '#fff']]);
        $this->assertProblem('theme.size', ['theme' => ['size' => 'big']]);
        $this->assertProblem('theme', ['theme' => '#fff']);
        $this->assertProblem('theme', ['theme' => ['#fff']]);
        $this->assertProblem('theme.font', ['theme' => ['font' => 'comic']]);
        $this->assertProblem('theme.font', ['theme' => ['font' => 'Serif']]);
        $this->assertProblem('theme.font', ['theme' => ['font' => 'Georgia, serif']]);
        $this->assertProblem('theme.font', ['theme' => ['font' => 12]]);
        $this->assertContains('system, humanist, serif, mono', implode("\n", $this->problems(['theme' => ['font' => 'x']])));
        foreach (['../a.css', 'sub/a.css', 'a.php', 'a.txt', 'a.png', 'a', '.css', 'a b.css', 'a..css', 'style.css', '', 12, ['a.css']] as $bad) {
            $this->assertProblem('theme.stylesheet', ['theme' => ['stylesheet' => $bad]]);
        }
        foreach (['../a.png', 'sub/a.png', 'a.svg', 'a.SVG', 'a.svgz', 'a.html', 'a.php', 'a.css', 'a.ico', 'a.bmp', 'a.avif', 'a', '.png', 'a..png', 'a b.png',
            'a.png.php', '', 12] as $bad) {
            $this->assertProblem('theme.background', ['theme' => ['background' => $bad]]);
            $this->assertProblem('themes.night.background', ['themes' => ['night' => ['background' => $bad]]]);
        }
    }

    public function testTheSchemaRefusesBadThemesAndDefaults(): void
    {
        $this->assertProblem('themes', ['themes' => ['a', 'b']]);
        $this->assertProblem('themes', ['themes' => 'dark']);
        $this->assertProblem('themes.Dark', ['themes' => ['Dark' => ['colors' => []]]]);
        $this->assertProblem('themes.1st', ['themes' => ['1st' => ['colors' => []]]]);
        $this->assertProblem('themes.' . str_repeat('a', 33), ['themes' => [str_repeat('a', 33) => []]]);
        $this->assertProblem('themes.dark', ['themes' => ['dark' => 'black']]);
        $this->assertProblem('themes.dark.size', ['themes' => ['dark' => ['size' => 1]]]);
        $many = [];
        for ($i = 0; $i <= Themes::MAX_THEMES; $i++) {
            $many["t$i"] = [];
        }
        $this->assertProblem('themes', ['themes' => $many]);
        $this->assertProblem('default_theme', ['themes' => ['dark' => []], 'default_theme' => 'light']);
        $this->assertProblem('default_theme', ['themes' => ['dark' => []], 'default_theme' => 3]);
        $this->assertProblem('default_theme', ['default_theme' => 'dark']);
        $this->assertProblem('default_theme', ['theme' => self::GOOD, 'default_theme' => 'default']);
        $this->assertContains('dusk, dawn, noon', implode("\n", $this->problems(['default_theme' => 'x'] + self::TWO)), 'the message names the themes');
        $this->assertSame([], $this->problems(['themes' => ['dark' => []], 'default_theme' => 'dark']));
    }

    public function testTheRulesetFillsInItsThemes(): void
    {
        $this->assertSame(['base' => ['colors' => [], 'font' => null, 'stylesheet' => null, 'background' => null], 'themes' => [], 'default' => null],
            $this->theme([]));
        $t = $this->theme(['theme' => ['colors' => ['bg' => '#ABC123'], 'font' => 'mono'], 'themes' => ['one' => ['background' => 'a.png'], 'two' => []],
            'default_theme' => 'two']);
        $this->assertSame(['bg' => '#abc123'], $t['base']['colors'], 'colours are kept in lower case');
        $this->assertSame('mono', $t['base']['font']);
        $this->assertSame(['one', 'two'], array_keys($t['themes']));
        $this->assertSame('a.png', $t['themes']['one']['background']);
        $this->assertSame('two', $t['default']);
    }

    // ------------------------------------------------------------------ the generated stylesheet

    public function testAThemesColoursAndFontReachTheStylesheet(): void
    {
        $themes = $this->themes(['theme' => self::GOOD]);
        $this->assertSame([Themes::SINGLE], $themes->keys());
        $css = (string)$themes->css(Themes::SINGLE);
        $this->assertContains("--bg: #102030;", $css);
        $this->assertContains("--panel: #1a2b3c;", $css, 'in lower case');
        $this->assertContains("--accent: #fa0;", $css);
        $this->assertContains('--font: ' . Themes::FONTS['serif'] . ';', $css);
        $this->assertContains('color-scheme: dark;', $css, 'a dark background');
        $this->assertContains('--on-accent: #1a1a1a;', $css, 'dark text on a light accent');
        $this->assertNotContains('--text', $css, 'a colour the theme leaves out is not written');
        $this->assertNotContains('swatch', $css, 'one theme: nothing to choose');
        $this->assertNotContains('style=', $css);
        $this->assertNotContains('@import', $css);
        $this->assertNotContains('url(', $css);

        $links = $themes->links(Themes::SINGLE);
        $this->assertSame(1, preg_match('#^/theme\.css\?t=default&v=[0-9a-f]{12}$#', (string)$links['style']), (string)$links['style']);
        $this->assertSame(substr(hash('sha256', $css), 0, 12), substr((string)$links['style'], -12), 'the version is a hash of the text');
        $this->assertNull($links['sheet']);
        $this->assertFalse($themes->hasChoice(), 'one theme has no choice');
        $this->assertSame(Themes::SINGLE, $themes->resolve(null));
        $this->assertSame(Themes::SINGLE, $themes->resolve('gone'));

        $light = (string)$this->themes(['theme' => ['colors' => ['bg' => '#fff', 'accent' => '#124']]])->css(Themes::SINGLE);
        $this->assertContains('color-scheme: light;', $light);
        $this->assertContains('--on-accent: #ffffff;', $light, 'white text on a dark accent');
    }

    public function testARulesetThatSetsNothingKeepsTheEnginesColours(): void
    {
        $themes = $this->themes([]);
        $this->assertSame([], $themes->keys());
        $this->assertSame([], $themes->offered());
        $this->assertSame('', $themes->defaultKey());
        $this->assertFalse($themes->hasChoice());
        $this->assertSame('', $themes->resolve('anything'));
        $this->assertNull($themes->css('default'));
        $this->assertSame(['style' => null, 'sheet' => null], $themes->links(''), 'nothing to link');
        // a theme that sets nothing the engine does not already have links nothing either
        $this->assertSame(['style' => null, 'sheet' => null], $this->themes(['theme' => []])->links(Themes::SINGLE));
        $this->assertSame(['style' => null, 'sheet' => null], $this->themes(['themes' => ['plain' => []]])->links('plain'));
    }

    public function testTheBaseThemeLiesUnderEveryTheme(): void
    {
        $themes = $this->themes(['theme' => ['colors' => ['bg' => '#111111', 'ok' => '#00aa00'], 'font' => 'mono'],
            'themes' => ['a' => ['colors' => ['bg' => '#222222']], 'b' => ['font' => 'serif']]]);
        $a = (string)$themes->css('a');
        $this->assertContains('--bg: #222222;', $a, 'the theme wins');
        $this->assertContains('--ok: #00aa00;', $a, 'the base fills the rest');
        $this->assertContains('--font: ' . Themes::FONTS['mono'], $a);
        $b = (string)$themes->css('b');
        $this->assertContains('--bg: #111111;', $b);
        $this->assertContains('--font: ' . Themes::FONTS['serif'], $b);
        $this->assertNull($themes->css(Themes::SINGLE), 'with themes, the base is no theme of its own');
    }

    public function testEveryThemeHasASwatchInTheStylesheetAndNoStyleAttribute(): void
    {
        $themes = $this->themes(self::TWO);
        $this->assertSame(['dusk', 'dawn', 'noon'], $themes->keys());
        foreach ($themes->keys() as $key) {
            $css = (string)$themes->css($key);
            foreach ($themes->keys() as $other) {
                $this->assertContains(".swatch-$other {", $css, "$key's sheet holds the swatch of $other");
            }
            $this->assertNotContains('<', $css);
            $this->assertNotContains('style=', $css);
        }
        $dusk = (string)$themes->css('dusk');
        $this->assertContains('.swatch-dusk {', $dusk);
        $this->assertContains('#101820 0 34%', $dusk, 'the swatch shows the background');
        $this->assertContains('#88aaff 67% 100%', $dusk, 'and the accent');
        $this->assertContains('#333842', $dusk, 'a colour the theme does not set is the engine\'s, so the swatch is true');
        $this->assertContains('--bg: #101820;', $dusk);
        $this->assertNotContains('--bg: #f8f0e0', $dusk, 'only the theme\'s own colours are variables');
    }

    public function testTheLinkVersionFollowsTheContent(): void
    {
        $a = $this->themes(self::TWO)->links('dusk')['style'];
        $this->assertSame($a, $this->themes(self::TWO)->links('dusk')['style'], 'the same theme, the same address');
        $this->assertTrue($a !== $this->themes(self::TWO)->links('dawn')['style'], 'another theme, another address');
        $changed = self::TWO;
        $changed['themes']['dusk']['colors']['bg'] = '#101821';
        $this->assertTrue($a !== $this->themes($changed)->links('dusk')['style'], 'a changed colour, a new version');
        $this->assertNull($this->themes(self::TWO)->css('midnight'), 'not a theme');
    }

    public function testNothingButColoursAFontAndFileNamesCanReachTheStylesheet(): void
    {
        // a ruleset class that skips the schema still cannot put its own text into the stylesheet
        $hostile = ['base' => [], 'themes' => ['evil' => ['colors' => ['bg' => '#fff;}body{display:none}', 'text' => "#000\n}", 'x' => '#123456',
            'accent' => 'url(http://example.test/x)', 'ok' => '#abc'], 'font' => 'x;}a{color:red', 'stylesheet' => '../../config/local.php',
            'background' => 'x.svg'], 'fine' => []], 'default' => 'evil;}'];
        $themes = new Themes($hostile, 'hearthvale');
        $css = (string)$themes->css('evil');
        $this->assertContains('--ok: #abc;', $css, 'the good colour is kept');
        foreach (['display', 'http', 'body', '}a{', 'url(', 'local.php', '#123456', '--x', 'svg'] as $bad) {
            $this->assertNotContains($bad, $css, $bad);
        }
        $this->assertNull($themes->links('evil')['sheet']);
        $this->assertSame('evil', $themes->defaultKey(), 'a default that is no theme is ignored: the first one');
        $this->assertSame(['ok'], (new Themes(['base' => [], 'themes' => ['Bad Key' => ['font' => 'mono'], 'ok' => []], 'default' => null]))->keys(),
            'a key that is no class name is dropped');
    }

    public function testEngineColoursAndFontMatchTheEnginesStylesheet(): void
    {
        $css = (string)file_get_contents(__DIR__ . '/../../public/assets/css/site.css');
        $this->assertSame(1, preg_match('/:root\s*\{([^}]*)\}/', $css, $m));
        foreach (Themes::ENGINE_COLORS as $name => $hex) {
            $this->assertContains("--$name: $hex;", $m[1], "--$name");
        }
        $this->assertSame(Themes::COLORS, array_keys(Themes::ENGINE_COLORS));
        $this->assertContains('--font: ' . Themes::FONTS['system'] . ';', $m[1], 'the engine\'s own font is the `system` stack');
        $this->assertContains('font: 16px/1.5 var(--font);', $css, 'the page reads the font from the variable');
        $this->assertContains('--on-accent', $m[1]);
    }

    // ------------------------------------------------------------------ which theme a visitor gets

    public function testTheDefaultAChoiceAndAStaleChoice(): void
    {
        $themes = $this->themes(self::TWO);
        $this->assertSame(['dusk', 'dawn', 'noon'], $themes->offered());
        $this->assertTrue($themes->hasChoice());
        $this->assertSame('dawn', $themes->defaultKey(), 'the ruleset\'s default_theme');
        $this->assertSame('dawn', $themes->resolve(null), 'a visitor not signed in sees the default');
        $this->assertSame('noon', $themes->resolve('noon'), 'a saved choice is used');
        foreach (['gone', '', 'DUSK', 3, ['dusk'], true] as $stale) {
            $this->assertSame('dawn', $themes->resolve($stale), 'a stale or bad choice falls back to the default: ' . json_encode($stale));
        }
        $first = $this->themes(['themes' => self::TWO['themes']]);
        $this->assertSame('dusk', $first->defaultKey(), 'with no default_theme, the first');
    }

    public function testTheAdminLimitsTheThemesAndChangesTheDefault(): void
    {
        $limited = $this->themes(self::TWO, ['themes' => ['offered' => 'dusk, noon']]);
        $this->assertSame(['dusk', 'noon'], $limited->offered());
        $this->assertSame(['dusk', 'noon'], $this->themes(self::TWO, ['themes' => ['offered' => 'noon,dusk']])->offered(), 'in the ruleset\'s order');
        $this->assertSame('dusk', $limited->defaultKey(), 'the ruleset\'s default is not offered: the first that is');
        $this->assertSame('dusk', $limited->resolve('dawn'), 'a saved choice that is no longer offered falls back');
        $this->assertSame('noon', $limited->resolve('noon'));
        $this->assertTrue($limited->hasChoice());

        $one = $this->themes(self::TWO, ['themes' => ['offered' => 'noon']]);
        $this->assertSame(['noon'], $one->offered());
        $this->assertFalse($one->hasChoice(), 'one theme offered: the choice is hidden');
        $this->assertSame('noon', $one->resolve('dusk'));

        $default = $this->themes(self::TWO, ['themes' => ['default' => 'noon']]);
        $this->assertSame('noon', $default->defaultKey(), 'the admin\'s default beats the ruleset\'s');
        $this->assertSame('noon', $default->resolve(null));
        $this->assertSame('dusk', $default->resolve('dusk'), 'a player\'s choice beats the default');
        $this->assertSame('dawn', $this->themes(self::TWO, ['themes' => ['default' => 'midnight']])->defaultKey(), 'a default that is no theme is ignored');
        $both = $this->themes(self::TWO, ['themes' => ['offered' => 'dusk,dawn', 'default' => 'noon']]);
        $this->assertSame('dawn', $both->defaultKey(), 'a default that is not offered is ignored');

        foreach (['', 'midnight', ',,', ' '] as $none) {
            $all = $this->themes(self::TWO, ['themes' => ['offered' => $none]]);
            $this->assertSame(['dusk', 'dawn', 'noon'], $all->offered(), 'nothing usable in the list: every theme is offered: ' . json_encode($none));
        }
        $this->assertSame(['a', 'b'], Themes::keyList("a, b ,a\nb"));
        $this->assertSame([], Themes::keyList(null));
        $this->assertSame([], Themes::keyList(['a']));
    }

    // ------------------------------------------------------------------ the package's files

    private static function png(): string
    {
        return (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    }

    public function testABackgroundAndAStylesheetComeFromThePackage(): void
    {
        $dir = RulesetPackagesTest::package('skin', [], ['themes' => ['night' => ['background' => 'night.png', 'stylesheet' => 'night.css'], 'day' => []]],
            ['assets/night.png' => self::png(), 'assets/night.css' => '.card { margin: 0; }']);
        try {
            $themes = new Themes((new ConfigRuleset(['themes' => ['night' => ['background' => 'night.png', 'stylesheet' => 'night.css'], 'day' => []]]
                + self::testConfig()))->theme(), 'skin', [], $dir);
            $css = (string)$themes->css('night');
            $this->assertSame(1, preg_match('#body \{\s+background-image: url\("(/ruleset/assets/night\.png\?v=[0-9a-f]{12})"\);#', $css, $m), $css);
            $this->assertSame(RulesetAssets::url('skin', 'night.png', $dir), $m[1], 'the background is served by the asset route, with a version');
            $this->assertContains('background-size: cover;', $css);
            $this->assertNotContains('background-image', (string)$themes->css('day'), 'only the theme that names it');
            $this->assertSame(RulesetAssets::url('skin', 'night.css', $dir), $themes->links('night')['sheet']);
            $this->assertNull($themes->links('day')['sheet']);
            $this->assertNotContains('style=', $css);
        } finally {
            RulesetPackagesTest::remove($dir);
        }
    }

    public function testAPackageMustHoldTheFilesItsThemesName(): void
    {
        $config = ['themes' => ['night' => ['background' => 'night.png', 'stylesheet' => 'night.css']]];
        $dir = RulesetPackagesTest::package('skin', [], $config, ['assets/night.css' => 'a {}']);
        try {
            $this->assertSame([], Rulesets::all($dir), 'a package with a missing file is not offered');
            $this->assertSame(['assets/night.png is missing (a theme uses it)'], Rulesets::problems($dir)['skin']);
        } finally {
            RulesetPackagesTest::remove($dir);
        }
        $dir = RulesetPackagesTest::package('skin', [], $config, ['assets/night.css' => 'a {}', 'assets/night.png' => self::png()]);
        try {
            $this->assertSame([], Rulesets::problems($dir));
            $this->assertTrue(isset(Rulesets::all($dir)['skin']));
        } finally {
            RulesetPackagesTest::remove($dir);
        }
        foreach (['../config.php', 'sub/a.png', 'a.svg', 'a.php'] as $bad) {
            $dir = RulesetPackagesTest::package('skin', [], ['theme' => ['background' => $bad]], ['assets/a.png' => self::png()]);
            try {
                $problems = Rulesets::problems($dir)['skin'] ?? [];
                $this->assertCount(1, $problems, "$bad is refused");
                $this->assertContains('is not usable', $problems[0]);
            } finally {
                RulesetPackagesTest::remove($dir);
            }
        }
        $this->assertSame(['a.png', 'b.css'], Themes::files(['theme' => ['background' => 'a.png'], 'themes' => ['x' => ['stylesheet' => 'b.css', 'background' => 'a.png']]]));
        $this->assertSame([], Themes::files([]));
    }

    public function testTheAssetRouteServesTheImageTypesWithTheirOwnContentTypeAndNothingElse(): void
    {
        $root = sys_get_temp_dir() . '/rf_assets_' . bin2hex(random_bytes(4));
        mkdir($root . '/pack/assets', 0777, true);
        file_put_contents($root . '/pack/ruleset.json', '{}');
        $served = ['a.png' => 'image/png', 'a.jpg' => 'image/jpeg', 'a.JPEG' => 'image/jpeg', 'a.webp' => 'image/webp', 'a.gif' => 'image/gif',
            'a.css' => 'text/css; charset=utf-8'];
        $refused = ['a.svg', 'a.svgz', 'a.html', 'a.htm', 'a.js', 'a.php', 'a.ico', 'a.bmp', 'a.avif', 'a.txt', 'a.json', 'a.png.php'];
        foreach ($served as $name => $_) {
            file_put_contents($root . '/pack/assets/' . $name, 'x');
        }
        foreach ($refused as $name) {
            file_put_contents($root . '/pack/assets/' . $name, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        }
        try {
            foreach ($served as $name => $type) {
                $this->assertTrue(RulesetAssets::path('pack', $name, $root) !== null, "$name is served");
                $this->assertSame($type, RulesetAssets::type($name), "$name's content type");
            }
            foreach ($refused as $name) {
                $this->assertNull(RulesetAssets::path('pack', $name, $root), "$name is refused");
                $this->assertNull(RulesetAssets::url('pack', $name, $root));
            }
            $this->assertTrue(RulesetAssets::isImage('a.png') && RulesetAssets::isImage('a.WEBP') && !RulesetAssets::isImage('a.css'));
            $this->assertTrue(RulesetAssets::isStylesheet('a.css') && !RulesetAssets::isStylesheet('a.png') && !RulesetAssets::isStylesheet('../a.css'));
            $this->assertFalse(isset(RulesetAssets::TYPES['svg']), 'SVG can carry script and is not a type');
            $this->assertSame(array_keys(RulesetAssets::TYPES), array_merge(['css'], RulesetAssets::IMAGES));
        } finally {
            foreach (glob($root . '/pack/assets/*') ?: [] as $f) {
                unlink($f);
            }
            @unlink($root . '/pack/ruleset.json');
            @rmdir($root . '/pack/assets');
            @rmdir($root . '/pack');
            @rmdir($root);
        }
    }

    public function testTheDemoOffersThreeThemesFromItsPackage(): void
    {
        $demo = Rulesets::load('hearthvale');
        $this->assertSame([], (new RulesetSchema())->validate($demo));
        $themes = new Themes((new ConfigRuleset($demo))->theme(), 'hearthvale');
        $this->assertSame(['hearth', 'moonlit', 'parchment'], $themes->keys());
        $this->assertSame('hearth', $themes->defaultKey());
        $this->assertTrue($themes->hasChoice());
        $this->assertContains('--font: ' . Themes::FONTS['humanist'], (string)$themes->css('hearth'), 'the base font');
        $this->assertContains('--font: ' . Themes::FONTS['serif'], (string)$themes->css('parchment'), 'Parchment\'s own');
        $this->assertContains('color-scheme: light;', (string)$themes->css('parchment'));
        $this->assertContains('/ruleset/assets/moonlit.webp?v=', (string)$themes->css('moonlit'));
        $this->assertNull($themes->links('hearth')['sheet']);
        $this->assertContains('/ruleset/assets/parchment.css?v=', (string)$themes->links('parchment')['sheet']);
        $lang = new \RealmForge\Core\Lang('hearthvale');
        foreach ($themes->keys() as $key) {
            $this->assertTrue($lang->has("theme.$key"), "the demo words theme $key");
        }
        foreach (Themes::files($demo) as $file) {
            $this->assertTrue(RulesetAssets::path('hearthvale', $file) !== null, "$file is served");
        }
        $this->assertSame(array_keys(\RealmForge\Core\Modules::hashes(__DIR__ . '/../../rulesets/hearthvale')),
            array_keys(Rulesets::tested()['hearthvale'][(string)$demo['version']]), 'config/rulesets.php hashes every file, the image included');
    }
}
