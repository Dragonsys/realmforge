<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Controllers\HomeController;
use RealmForge\Core\Lang;
use RealmForge\Core\Rulesets;
use RealmForge\Core\View;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * The rankings table's columns (#209) without a database: `rankings.hide` drops engine columns from the front page's Top list
 * and from /rankings (heading, cell and sort link), a sort on a hidden column falls back to the default order, the headings
 * are language keys a ruleset words itself, and a ruleset that sets nothing prints the table it always did.
 */
final class RankingsColumnsTest extends TestCase
{
    private const ROWS = [
        ['rank' => 1, 'empire_id' => 1, 'name' => 'Aldoria', 'score' => 900, 'networth' => 5000, 'population' => 1234, 'land' => 567,
            'race' => null, 'columns' => ['gold' => 42], 'titles' => [], 'title_points' => 3],
        ['rank' => 2, 'empire_id' => 2, 'name' => 'Brenmark', 'score' => 800, 'networth' => 4000, 'population' => 999, 'land' => 321,
            'race' => null, 'columns' => ['gold' => 7], 'titles' => [], 'title_points' => 1],
    ];

    private const FALLEN = [['name' => 'Cindra', 'status' => 'dead', 'reason' => 'defeated', 'at' => 1_800_000_000, 'score' => 77]];

    /** The Lang with engine words and, when given, a ruleset's own lines on top. */
    private function lang(array $own = []): Lang
    {
        $dir = sys_get_temp_dir() . '/rf_rankcols_' . bin2hex(random_bytes(4));
        mkdir("$dir/engine", 0777, true);
        mkdir("$dir/own", 0777, true);
        copy(__DIR__ . '/../../lang/engine/en.php', "$dir/engine/en.php");
        file_put_contents("$dir/own/en.php", '<?php return ' . var_export($own, true) . ';');
        $lang = new Lang('own', 'en', $dir);
        unlink("$dir/engine/en.php");
        unlink("$dir/own/en.php");
        rmdir("$dir/engine");
        rmdir("$dir/own");
        rmdir($dir);
        return $lang;
    }

    /** The table partial, as the front page and the rankings page include it. */
    private function table(array $hide = [], ?string $sort = null, ?Lang $lang = null): string
    {
        return (new View(['lang' => $lang ?? $this->lang()]))->render('partials/ranking_table',
            ['rows' => self::ROWS, 'sort' => $sort, 'hideColumns' => $hide], null);
    }

    private function rankingsPage(array $hide = [], string $sort = '', ?Lang $lang = null): string
    {
        return (new View(['lang' => $lang ?? $this->lang(), 'gameName' => 'Test']))->render('rankings', [
            'round' => ['name' => 'Round 1'], 'rows' => self::ROWS, 'fallen' => self::FALLEN, 'sort' => $sort, 'titles' => [],
            'hideColumns' => $hide], null);
    }

    /** The table headings in order, without links and sort marks. */
    private function headings(string $html): array
    {
        preg_match_all('#<th[^>]*>(.*?)</th>#s', (string)explode('</thead>', $html)[0], $m);
        return array_map(static fn(string $h): string => trim(html_entity_decode(strip_tags($h))), $m[1]);
    }

    /** The cells of the first row of the first table. */
    private function firstRow(string $html): array
    {
        preg_match('#<tbody>\s*<tr>(.*?)</tr>#s', $html, $row);
        preg_match_all('#<td[^>]*>(.*?)</td>#s', $row[1], $m);
        return array_map(static fn(string $c): string => trim(strip_tags($c)), $m[1]);
    }

    public function testADefaultRulesetPrintsTheTableAsItAlwaysDid(): void
    {
        $html = $this->table();
        $this->assertSame(['#', 'Empire', 'Land', 'Population', 'Gold', 'Net worth', 'Title points', 'Score'], $this->headings($html));
        $this->assertSame(['1', 'Aldoria', '567', '1,234', '42', '5,000', '3', '900'], $this->firstRow($html));
        $this->assertNotContains('<a ', $html, 'no sort links on the front page');

        $page = $this->rankingsPage();
        $this->assertSame(['#', 'Empire', 'Land', 'Population', 'Gold', 'Net worth', 'Title points', 'Score'], $this->headings($page));
        foreach (['land', 'population', 'gold', 'networth', 'points', 'score'] as $key) {
            $this->assertContains('href="/rankings?sort=' . $key . '"', $page);
        }
        $this->assertContains('<th>Fate</th><th>Cause</th><th>When</th><th class="num">Score</th>', $page);

        $demo = new ConfigRuleset(Rulesets::load('hearthvale'));
        $this->assertSame([], $demo->rankingsHide(), 'a ruleset that sets nothing hides nothing');
        $this->assertSame([], (new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'))->rankingsHide());
    }

    public function testHiddenColumnsAreGoneFromTheFrontPageTable(): void
    {
        $html = $this->table(['land', 'population']);
        $this->assertSame(['#', 'Empire', 'Gold', 'Net worth', 'Title points', 'Score'], $this->headings($html));
        $this->assertSame(['1', 'Aldoria', '42', '5,000', '3', '900'], $this->firstRow($html));
        $this->assertNotContains('1,234', $html);
        $this->assertNotContains('567', $html);

        $all = $this->table(['land', 'population', 'networth', 'title_points']);
        $this->assertSame(['#', 'Empire', 'Gold', 'Score'], $this->headings($all));
        $this->assertSame(['1', 'Aldoria', '42', '900'], $this->firstRow($all));
        $this->assertNotContains('5,000', $all);
        $this->assertSame(['#', 'Empire', 'Land', 'Population', 'Gold', 'Score'], $this->headings($this->table(['networth', 'title_points'])));
    }

    public function testHiddenColumnsAreGoneFromTheRankingsPageAndItsSortLinks(): void
    {
        $page = $this->rankingsPage(['land', 'networth', 'title_points']);
        $this->assertSame(['#', 'Empire', 'Population', 'Gold', 'Score'], $this->headings($page));
        $this->assertSame(['1', 'Aldoria', '1,234', '42', '900'], $this->firstRow($page));
        foreach (['land', 'networth', 'points'] as $key) {
            $this->assertNotContains('sort=' . $key . '"', $page, "no link to sort by $key");
        }
        foreach (['population', 'gold', 'score'] as $key) {
            $this->assertContains('href="/rankings?sort=' . $key . '"', $page);
        }
        $this->assertContains('<th>Fate</th><th>Cause</th><th>When</th><th class="num">Score</th>', $page, 'score stays');
    }

    public function testASortOnAHiddenColumnFallsBackToTheDefaultOrder(): void
    {
        $this->assertSame('', HomeController::sortFor('land', ['land']));
        $this->assertSame('', HomeController::sortFor('population', ['land', 'population']));
        $this->assertSame('', HomeController::sortFor('networth', ['networth']));
        $this->assertSame('', HomeController::sortFor('points', ['title_points']), 'the title points are sorted as points');
        $this->assertSame('', HomeController::sortFor('title_points', ['title_points']));
        $this->assertSame('land', HomeController::sortFor('land', ['population']), 'a column that shows keeps its sort');
        $this->assertSame('population', HomeController::sortFor('population', []));
        $this->assertSame('points', HomeController::sortFor('points', ['land']));
        $this->assertSame('gold', HomeController::sortFor('gold', ['land', 'population', 'networth', 'title_points']), 'a ranking column is never hidden');
        $this->assertSame('score', HomeController::sortFor('score', ['land']));
        $this->assertSame('', HomeController::sortFor('', ['land']));

        // the page given the fallback marks no column as the sort and still links every column that shows
        $page = $this->rankingsPage(['land'], HomeController::sortFor('land', ['land']));
        $this->assertNotContains('aria-sort', $page);
        $this->assertContains('href="/rankings?sort=population"', $page);
    }

    public function testALanguageFileWordsTheHeadings(): void
    {
        $own = ['term.land' => 'acreage', 'ranking.score' => 'Followers', 'ranking.population' => 'People', 'ranking.networth' => 'Wealth',
            'ranking.title_points' => 'Honours', 'ranking.fallen.fate' => 'Outcome', 'ranking.fallen.cause' => 'Why', 'ranking.fallen.when' => 'Date'];
        $lang = $this->lang($own);
        $this->assertSame(['#', 'Empire', 'Acreage', 'People', 'Gold', 'Wealth', 'Honours', 'Followers'], $this->headings($this->table([], null, $lang)));
        $page = $this->rankingsPage([], '', $lang);
        $this->assertContains('<th>Outcome</th><th>Why</th><th>Date</th><th class="num">Followers</th>', $page);
        $this->assertNotContains('Fate', $page);
        $this->assertNotContains('>Score<', $page);

        $this->assertSame('Score', $this->lang()->name('score', 'ranking'));
        $this->assertSame('Net worth', $this->lang()->name('networth', 'ranking'));
        $this->assertSame('Title points', $this->lang()->name('title_points', 'ranking'));
        $this->assertSame('Population', $this->lang()->name('population', 'ranking'));
    }

    public function testTheSchemaTakesTheHideListAndRefusesAnythingElse(): void
    {
        $problems = static function (mixed $rankings): array {
            $c = require __DIR__ . '/../rulesets/test.php';
            $c['rankings'] = $rankings;
            return (new RulesetSchema())->validate($c);
        };
        $refused = function (string $path, mixed $rankings) use ($problems): void {
            $found = implode("\n", $problems($rankings)) . "\n";
            $this->assertContains($path . ' ', $found, "expected a problem at $path");
        };
        $this->assertSame([], $problems(null));
        $this->assertSame([], $problems([]));
        $this->assertSame([], $problems(['hide' => []]));
        $this->assertSame([], $problems(['hide' => ['land', 'population', 'networth', 'title_points']]));

        $refused('rankings', 'land');
        $refused('rankings', ['land']);
        $refused('rankings.show', ['show' => ['land']]);
        $refused('rankings.hide', ['hide' => 'land']);
        $refused('rankings.hide', ['hide' => ['score']]);
        $refused('rankings.hide', ['hide' => ['land', 'gold']]);
        $refused('rankings.hide', ['hide' => ['land', 'land']]);
        $refused('rankings.hide', ['hide' => [7]]);
        $refused('rankings.hide', ['hide' => ['a' => 'land']]);

        $set = new ConfigRuleset(['rankings' => ['hide' => ['land', 'population']]] + (require __DIR__ . '/../rulesets/test.php'));
        $this->assertSame(['land', 'population'], $set->rankingsHide(), 'the columns the config names');
    }
}
