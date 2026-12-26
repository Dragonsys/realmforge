<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\RulesetAssets;
use RealmForge\Core\Sections;
use RealmForge\Core\View;
use RealmForge\Engine\RoundInfo;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Page sections and the layout (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 3, #75 and #100): the list of keys against the
 * views, how the sections are placed in columns and in what order, the schema's refusals, and the files a package
 * serves. Needs no database; the pages over HTTP are in LayoutPageTest and GamePagesTest.
 */
final class SectionsTest extends TestCase
{
    private const VIEWS = __DIR__ . '/../../src/Views';

    /** @return list<string> the player views and partials: everything under src/Views except admin/ and the installer */
    private static function playerViews(): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::VIEWS, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $path = str_replace('\\', '/', (string)$file);
            if ($file instanceof \SplFileInfo && str_ends_with($path, '.php') && !str_contains($path, '/Views/admin/')
                && !str_ends_with($path, '/Views/setup.php')) {
                $out[] = $path;
            }
        }
        sort($out);
        return $out;
    }

    /** A page's sections, written in the order given, as a view would write them. */
    private function page(Sections $ui, array $keys): void
    {
        foreach ($keys as $key) {
            $ui->open($key);
            echo "<p>$key</p>";
            $ui->close();
        }
    }

    /** The data-section keys of some HTML, in order. @return list<string> */
    private static function keysIn(string $html): array
    {
        preg_match_all('/data-section="([a-z_.]+)"/', $html, $m);
        return $m[1];
    }

    /** The keys in each column of placed HTML. @return array<string,list<string>> */
    private static function columns(string $html): array
    {
        $out = [];
        foreach (preg_split('/<div class="column /', $html, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $i => $part) {
            if ($i === 0) {
                continue;
            }
            preg_match('/^(\w+)"/', $part, $name);
            $out[$name[1]] = self::keysIn($part);
        }
        return $out;
    }

    // ------------------------------------------------------------------ the keys and the views

    public function testTheKeyListMatchesTheViews(): void
    {
        $found = [];
        foreach (self::playerViews() as $file) {
            $text = (string)file_get_contents($file);
            $this->assertFalse(str_contains($text, 'data-section'), basename($file) . ' writes data-section itself: use $ui->open()');
            preg_match_all('/\$ui->open\(\'([a-z_]+\.[a-z_]+)\'/', $text, $m);
            foreach ($m[1] as $key) {
                $found[$key] = $file;
            }
            preg_match_all('/\$sectionKey\s*(?:\?\?)?=\s*\'([a-z_]+\.[a-z_]+)\'/', $text, $m);
            foreach ($m[1] as $key) {
                $found[$key] = $file;
            }
            if (preg_match('/\$ui->open\(\'round\.\' \. /', $text) === 1) {
                foreach (RoundInfo::SECTION_KEYS as $key) {
                    $found["round.$key"] = $file;
                }
            }
        }
        $all = Sections::all();
        $this->assertSame([], array_values(array_diff(array_keys($found), $all)), 'a view opens a key Sections::KEYS lacks');
        $this->assertSame([], array_values(array_diff($all, array_keys($found))), 'Sections::KEYS lists a key no view opens');
        $this->assertSame(count($all), count(array_unique($all)), 'a key is listed twice');
        foreach (Sections::KEYS as $page => $keys) {
            foreach ($keys as $key) {
                $this->assertTrue(str_starts_with($key, $page . '.'), "$key is not a section of $page");
                $this->assertSame($page, Sections::pageOf($key));
            }
        }
        $this->assertSame([], array_values(array_diff(Sections::PANELS, $all)), 'a panel that is no section');
        $this->assertSame(array_map(static fn(string $k): string => "round.$k", RoundInfo::SECTION_KEYS), Sections::KEYS['round'],
            'the Round page\'s sections are the ones RoundInfo builds');
    }

    public function testEveryPageViewPlacesItsSections(): void
    {
        // a view that opens a page's sections prints them with $ui->place(<page>)
        $placed = [];
        foreach (self::playerViews() as $file) {
            preg_match_all('/\$ui->place\(\'([a-z_]+)\'\)/', (string)file_get_contents($file), $m);
            foreach ($m[1] as $page) {
                $placed[$page] = true;
            }
        }
        $this->assertSame(array_keys(Sections::KEYS), array_values(array_intersect(array_keys(Sections::KEYS), array_keys($placed))),
            'a page whose sections no view places');
        $this->assertSame([], array_values(array_diff(array_keys($placed), array_keys(Sections::KEYS))), 'a view places an unknown page');
    }

    public function testNoViewWritesAStyleAttribute(): void
    {
        foreach (self::playerViews() as $file) {
            $this->assertFalse(preg_match('/<[a-z][^>]*\sstyle\s*=/i', (string)file_get_contents($file)) === 1,
                basename($file) . ' has an inline style, which the Content-Security-Policy forbids');
        }
        $this->assertFalse(preg_match('/<[a-z][^>]*\sstyle\s*=/i', (string)file_get_contents(self::VIEWS . '/layout.php')) === 1);
    }

    // ------------------------------------------------------------------ placing

    public function testWithNoLayoutTheSectionsComeInTheOrderTheViewWroteThem(): void
    {
        $ui = new Sections();
        $keys = ['empire.overview', 'empire.stores', 'empire.pools', 'empire.land', 'empire.news'];
        $this->page($ui, $keys);
        $html = $ui->place('empire');
        $this->assertSame($keys, self::keysIn($html));
        $this->assertContains('<div class="sections">', $html);
        $this->assertNotContains('class="columns', $html);
        $this->assertContains('<section class="card panel" data-section="empire.stores"><p>empire.stores</p></section>', $html);
        $this->assertSame('', $ui->place('empire'), 'placed sections are not kept');
        $this->assertSame('', $ui->place('war'), 'a page with none prints nothing');
        $this->assertContains('<section class="card panel" data-section="empire.land">', $this->one('empire.land', 'card'), 'a panel key adds panel');
        $this->assertContains('<section class="card report" data-section="empire.since">', $this->one('empire.since', 'card report'), 'a class stays');
        $this->assertContains('<section data-section="actions.list">', $this->one('actions.list', ''), 'no class, no class attribute');
    }

    private function one(string $key, string $class): string
    {
        $ui = new Sections();
        $ui->open($key, $class);
        $ui->close();
        return $ui->place((string)Sections::pageOf($key));
    }

    public function testASectionCanBeNamedByIdAndTwoOfTheSameKeyOrAnUnknownKeyIsRefused(): void
    {
        $ui = new Sections();
        $ui->open('round.pace', 'card', 'round-pace');
        $ui->close();
        $this->assertContains('<section class="card panel" id="round-pace" data-section="round.pace">', $ui->place('round'));
        $ui->open('empire.stores');
        $ui->close();
        $this->assertThrows(\LogicException::class, function () use ($ui): void {
            $ui->open('empire.stores');
        }, 'the same key twice');
        $this->assertThrows(\LogicException::class, function () use ($ui): void {
            $ui->open('empire.nothing');
        }, 'an unknown key');
        $this->assertThrows(\LogicException::class, function () use ($ui): void {
            $ui->close();
        }, 'nothing is open');
        $ui->open('empire.land');
        $this->assertThrows(\LogicException::class, function () use ($ui): void {
            $ui->open('empire.news');
        }, 'a section inside another');
        $ui->reset();
        $this->assertSame('', $ui->place('empire'), 'reset forgets what was kept and closes the open section');
    }

    public function testColumnsPlaceSectionsAndTheRestStayInTheMainColumnInTheEnginesOrder(): void
    {
        $layout = ['width' => 'wide', 'pages' => ['empire' => ['columns' => 2, 'proportion' => '2:1',
            'place' => ['main' => ['empire.land', '*'], 'side' => ['empire.pools', 'empire.stores']]]]];
        $ui = new Sections($layout);
        $this->page($ui, ['empire.since', 'empire.overview', 'empire.stores', 'empire.pools', 'empire.land', 'empire.buildings', 'empire.news']);
        $html = $ui->place('empire');
        $this->assertContains('<div class="columns cols-2 p-2-1">', $html);
        $this->assertSame(['main' => ['empire.land', 'empire.since', 'empire.overview', 'empire.buildings', 'empire.news'],
            'side' => ['empire.pools', 'empire.stores']], self::columns($html), 'listed sections first, the rest where * stands');
        $this->assertNotContains('style=', $html);
        $this->assertSame('wide', $ui->width());
    }

    public function testWithNoStarTheUnnamedSectionsFollowTheNamedOnes(): void
    {
        $ui = new Sections(['pages' => ['empire' => ['columns' => 2, 'proportion' => null,
            'place' => ['main' => ['empire.stores', 'empire.overview'], 'side' => ['empire.news']]]]]);
        $this->page($ui, ['empire.overview', 'empire.settings', 'empire.stores', 'empire.news', 'empire.abdicate']);
        $html = $ui->place('empire');
        $this->assertContains('<div class="columns cols-2">', $html, 'no proportion: equal columns');
        $this->assertSame(['main' => ['empire.stores', 'empire.overview', 'empire.settings', 'empire.abdicate'],
            'side' => ['empire.news']], self::columns($html));
    }

    public function testASectionTheLayoutNeverNamedKeepsAPlaceAndOnesThatAreNotOnThePageAreSkipped(): void
    {
        // the layout is written for an engine that has not got empire.debt yet, and names empire.pools, which is not on this page
        $layout = ['pages' => ['empire' => ['columns' => 2, 'proportion' => '1:1',
            'place' => ['main' => ['empire.overview'], 'side' => ['empire.pools', 'empire.stores']]]]];
        $ui = new Sections($layout);
        $this->page($ui, ['empire.overview', 'empire.stores', 'empire.debt']);
        $html = $ui->place('empire');
        $this->assertSame(['main' => ['empire.overview', 'empire.debt'], 'side' => ['empire.stores']], self::columns($html));
        // every section of the page is printed once, however the layout is written
        $this->assertSame(['empire.overview', 'empire.debt', 'empire.stores'], self::keysIn($html));
    }

    public function testAnEmptyColumnIsLeftOutAndTheRestFillTheWidth(): void
    {
        $layout = ['pages' => ['empire' => ['columns' => 2, 'proportion' => '2:1', 'place' => ['side' => ['empire.pools']]]]];
        $ui = new Sections($layout);
        $this->page($ui, ['empire.overview', 'empire.stores']);
        $html = $ui->place('empire');
        $this->assertContains('<div class="columns cols-1">', $html);
        $this->assertSame(['main' => ['empire.overview', 'empire.stores']], self::columns($html));
    }

    public function testASingleColumnStacksAndOnlyTheNamedPageIsChanged(): void
    {
        $layout = ['pages' => ['empire' => ['columns' => 1, 'proportion' => null, 'place' => ['main' => ['empire.news', '*']]]]];
        $ui = new Sections($layout);
        $this->page($ui, ['empire.overview', 'empire.news', 'war.targets']);
        $this->assertSame(['main' => ['empire.news', 'empire.overview']], self::columns($ui->place('empire')));
        $this->assertContains('<div class="sections">', $ui->place('war'), 'a page the layout does not name keeps the grid');
    }

    public function testThreeColumnsAndTheProportionClass(): void
    {
        $layout = ['pages' => ['war' => ['columns' => 3, 'proportion' => '1:2:1',
            'place' => ['main' => ['war.attack'], 'side' => ['war.targets'], 'extra' => ['war.recent']]]]];
        $ui = new Sections($layout);
        $this->page($ui, ['war.recent', 'war.targets', 'war.attack']);
        $html = $ui->place('war');
        $this->assertContains('<div class="columns cols-3 p-1-2-1">', $html);
        $this->assertSame(['main' => ['war.attack'], 'side' => ['war.targets'], 'extra' => ['war.recent']], self::columns($html));
    }

    public function testSectionsNobodyPlacedStillPrintAtTheEndOfThePage(): void
    {
        $ui = new Sections();
        $this->page($ui, ['bank.accounts', 'empire.stores']);
        $this->assertSame(['bank.accounts', 'empire.stores'], self::keysIn($ui->rest()), 'a ruleset view that leaves out place()');
        $this->assertSame('', $ui->rest());
    }

    public function testAnExceptionInASectionClosesIt(): void
    {
        $dir = sys_get_temp_dir() . '/rf_sections_' . bin2hex(random_bytes(4));
        mkdir($dir . '/views', 0777, true);
        file_put_contents($dir . '/views/boom.php', "<?php \$ui->open('empire.stores'); echo 'x'; throw new \\RuntimeException('boom');");
        $view = new View([], $dir . '/views');
        $before = ob_get_level();
        $this->assertThrows(\RuntimeException::class, fn() => $view->render('boom'));
        $this->assertSame($before, ob_get_level(), 'no output buffer is left open');
        @unlink($dir . '/views/boom.php');
        @rmdir($dir . '/views');
        @rmdir($dir);
    }

    // ------------------------------------------------------------------ the schema

    private static function testConfig(): array
    {
        return require __DIR__ . '/../rulesets/test.php';
    }

    /** @return list<string> */
    private function problems(array $layout): array
    {
        $c = self::testConfig();
        $c['layout'] = $layout;
        return (new RulesetSchema())->validate($c);
    }

    private function assertLayoutProblem(string $path, array $layout): void
    {
        $problems = $this->problems($layout);
        $this->assertTrue($problems !== [], "expected a problem at $path");
        $this->assertContains($path . ' ', implode("\n", $problems) . ' ');
    }

    public function testTheSchemaTakesAGoodLayout(): void
    {
        $this->assertSame([], $this->problems([]));
        $this->assertSame([], $this->problems(['width' => 'narrow']));
        foreach (Sections::WIDTHS as $w) {
            $this->assertSame([], $this->problems(['width' => $w]), $w);
        }
        $this->assertSame([], $this->problems(['width' => 'full', 'pages' => ['empire' => ['columns' => 2, 'proportion' => '3:1',
            'place' => ['main' => ['empire.overview', '*', 'empire.news'], 'side' => ['empire.stores']]], 'war' => ['columns' => 1]]]));
        foreach (Sections::PROPORTIONS as $n => $list) {
            foreach ($list as $p) {
                $this->assertSame([], $this->problems(['pages' => ['empire' => ['columns' => $n, 'proportion' => $p]]]), "$n columns $p");
            }
        }
        $this->assertSame([], (new RulesetSchema())->validate(self::testConfig()), 'a ruleset that sets nothing is valid');
    }

    public function testTheSchemaRefusesABadLayout(): void
    {
        $this->assertLayoutProblem('layout', ['width']);
        $this->assertLayoutProblem('layout.colour', ['colour' => 'red']);
        $this->assertLayoutProblem('layout.width', ['width' => 'huge']);
        $this->assertLayoutProblem('layout.width', ['width' => 'Wide']);
        $this->assertLayoutProblem('layout.width', ['width' => 70]);
        $this->assertLayoutProblem('layout.pages', ['pages' => ['empire']]);
        $this->assertLayoutProblem('layout.pages.dungeon', ['pages' => ['dungeon' => ['columns' => 2]]]);
        $this->assertLayoutProblem('layout.pages.empire', ['pages' => ['empire' => 'two']]);
        $this->assertLayoutProblem('layout.pages.empire.rows', ['pages' => ['empire' => ['rows' => 2]]]);
        $this->assertLayoutProblem('layout.pages.empire.columns', ['pages' => ['empire' => ['columns' => 0]]]);
        $this->assertLayoutProblem('layout.pages.empire.columns', ['pages' => ['empire' => ['columns' => 4]]]);
        $this->assertLayoutProblem('layout.pages.empire.columns', ['pages' => ['empire' => ['columns' => '2']]]);
        $this->assertLayoutProblem('layout.pages.empire.proportion', ['pages' => ['empire' => ['columns' => 2, 'proportion' => '5:1']]]);
        $this->assertLayoutProblem('layout.pages.empire.proportion', ['pages' => ['empire' => ['columns' => 2, 'proportion' => '2:1:1']]]);
        $this->assertLayoutProblem('layout.pages.empire.proportion', ['pages' => ['empire' => ['proportion' => '2:1']]]);
        $this->assertLayoutProblem('layout.pages.empire.place', ['pages' => ['empire' => ['place' => ['empire.stores']]]]);
        $this->assertLayoutProblem('layout.pages.empire.place.side', ['pages' => ['empire' => ['columns' => 1, 'place' => ['side' => []]]]]);
        $this->assertLayoutProblem('layout.pages.empire.place.left', ['pages' => ['empire' => ['columns' => 2, 'place' => ['left' => []]]]]);
        $this->assertLayoutProblem('layout.pages.empire.place.side', ['pages' => ['empire' => ['columns' => 2, 'place' => ['side' => 'empire.stores']]]]);
        $this->assertLayoutProblem('layout.pages.empire.place.side', ['pages' => ['empire' => ['columns' => 2,
            'place' => ['side' => ['empire.moat']]]]]);
        $this->assertLayoutProblem('layout.pages.empire.place.main', ['pages' => ['empire' => ['place' => ['main' => ['war.targets']]]]]);
        $this->assertLayoutProblem('layout.pages.empire.place.side', ['pages' => ['empire' => ['columns' => 2,
            'place' => ['main' => ['empire.stores'], 'side' => ['empire.stores']]]]]);
        $this->assertLayoutProblem('layout.pages.empire.place.side', ['pages' => ['empire' => ['columns' => 2, 'place' => ['side' => ['*']]]]]);
        $this->assertLayoutProblem('layout.pages.empire.place.main', ['pages' => ['empire' => ['place' => ['main' => ['*', '*']]]]]);
        $this->assertContains('empire.moat', implode("\n", $this->problems(['pages' => ['empire' => ['place' => ['main' => ['empire.moat']]]]])),
            'the message names the unknown section');
    }

    public function testTheLayoutIsFilledInWithItsDefaults(): void
    {
        $c = self::testConfig();
        $this->assertSame(['width' => null, 'pages' => []], (new ConfigRuleset($c))->layout());
        $c['layout'] = ['width' => 'wide', 'pages' => ['empire' => ['columns' => 2, 'place' => ['side' => ['empire.stores']]], 'war' => []]];
        $this->assertSame(['width' => 'wide', 'pages' => [
            'empire' => ['columns' => 2, 'proportion' => null, 'place' => ['side' => ['empire.stores']]],
            'war' => ['columns' => 1, 'proportion' => null, 'place' => []],
        ]], (new ConfigRuleset($c))->layout());
    }

    // ------------------------------------------------------------------ a package's files

    public function testOnlyCssFilesOfThePackageAreServed(): void
    {
        $root = sys_get_temp_dir() . '/rf_assets_' . bin2hex(random_bytes(4));
        mkdir($root . '/pack/assets/sub', 0777, true);
        file_put_contents($root . '/pack/ruleset.json', '{}');
        file_put_contents($root . '/pack/assets/style.css', 'body { margin: 0; }');
        file_put_contents($root . '/pack/assets/note.txt', 'text');
        file_put_contents($root . '/pack/assets/sub/deep.css', 'a {}');
        file_put_contents($root . '/pack/secret.css', 'secret');
        file_put_contents($root . '/pack/config.php', '<?php return [];');
        $linked = @symlink($root . '/pack/secret.css', $root . '/pack/assets/link.css');
        try {
            $this->assertSame(realpath($root . '/pack/assets/style.css'), RulesetAssets::path('pack', 'style.css', $root));
            $this->assertSame('text/css; charset=utf-8', RulesetAssets::type('style.css'));
            foreach (['note.txt', 'sub/deep.css', 'deep.css', '../secret.css', '..%2Fsecret.css', '../ruleset.json', '../config.php', 'config.php',
                '.hidden.css', 'a..css', 'style.css/', 'style', '.css', '', 'style.php', 'style.css.php', "style.css\0", 'sty le.css'] as $name) {
                $this->assertNull(RulesetAssets::path('pack', $name, $root), 'not served: ' . json_encode($name));
            }
            if ($linked) {
                $this->assertNull(RulesetAssets::path('pack', 'link.css', $root), 'a link out of the folder');
            }
            $this->assertNull(RulesetAssets::path('other', 'style.css', $root), 'a ruleset with no package');
            $this->assertNull(RulesetAssets::path('test', 'style.css'), 'the test ruleset has no package');
            $this->assertNull(RulesetAssets::path('../pack', 'style.css', $root), 'a key is not a path');

            $url = (string)RulesetAssets::url('pack', 'style.css', $root);
            $this->assertSame(1, preg_match('#^/ruleset/assets/style\.css\?v=[0-9a-f]{12}$#', $url), $url);
            file_put_contents($root . '/pack/assets/style.css', 'body { margin: 1px; }');
            $this->assertTrue($url !== RulesetAssets::url('pack', 'style.css', $root), 'a changed file has another version');
            $this->assertNull(RulesetAssets::url('pack', 'missing.css', $root));
            $this->assertNull(RulesetAssets::url('other', 'style.css', $root));
        } finally {
            foreach (['/pack/assets/link.css', '/pack/assets/style.css', '/pack/assets/note.txt', '/pack/assets/sub/deep.css',
                '/pack/secret.css', '/pack/config.php', '/pack/ruleset.json'] as $f) {
                @unlink($root . $f);
            }
            @rmdir($root . '/pack/assets/sub');
            @rmdir($root . '/pack/assets');
            @rmdir($root . '/pack');
            @rmdir($root);
        }
    }

    public function testTheDemoPackageShipsItsStylesheet(): void
    {
        $css = (string)file_get_contents(__DIR__ . '/../../rulesets/hearthvale/assets/style.css');
        $this->assertTrue($css !== '');
        $this->assertNotContains('@import', $css);
        $this->assertNotContains('url(', $css, 'no files outside the package');
        $this->assertTrue(RulesetAssets::path('hearthvale', 'style.css') !== null);
        $this->assertSame(array_keys(\RealmForge\Core\Modules::hashes(__DIR__ . '/../../rulesets/hearthvale')),
            array_keys(\RealmForge\Core\Rulesets::tested()['hearthvale'][(string)\RealmForge\Core\Rulesets::all()['hearthvale']['version']]),
            'config/rulesets.php hashes every file of the package, assets included');
    }
}
