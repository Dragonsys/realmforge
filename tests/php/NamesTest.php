<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Lang;
use RealmForge\Core\Rulesets;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Names for things and pages (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 2, #59): `term.*` and `page.*` in the language files,
 * a ruleset's own words over the engine's, the engine's as the fallback, and the scan that keeps the player views from
 * hard-coding one of them. No database needed.
 */
final class NamesTest extends TestCase
{
    /**
     * Literals the view scan lets through, by view file (relative to src/Views): a text that has to say one of the engine's
     * names as it is. None today; add one here, with the reason, only where a term is not a name for the thing the
     * ruleset renames.
     * @var array<string,list<string>>
     */
    private const ALLOWED = [];

    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/rf_names_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/realms');
        copy(dirname(__DIR__, 2) . '/lang/engine/en.php', self::$dir . '/engine/en.php');
        file_put_contents(self::$dir . '/realms/en.php', "<?php return ['term.empire' => 'realm', 'term.empires' => 'realms',"
            . " 'term.alliance' => 'order', 'term.alliances' => 'orders', 'page.war' => 'Marches', 'page.diplomacy' => 'Embassy',"
            . " 'page.hall_of_fame' => 'Roll of honour'];");
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['engine', 'realms'] as $d) {
            @unlink(self::$dir . "/$d/en.php");
            @rmdir(self::$dir . "/$d");
        }
        @rmdir(self::$dir);
    }

    public function testARulesetThatNamesNothingSpeaksInTheEnginesWords(): void
    {
        $lang = new Lang('norename', 'en', self::$dir);
        $this->assertSame(['empire', 'Empire', 'an empire', 'empires', 'alliance', 'treaties'],
            [$lang->term('empire'), $lang->term('empire', true), $lang->aTerm('empire'), $lang->term('empires'), $lang->term('alliance'),
                $lang->term('treaties')]);
        $this->assertSame(['Empire', 'My empire', 'Your empire', 'Found your empire', 'War', 'Day plans', 'Diplomacy', 'Market', 'Bank',
            'Offers', 'Actions', 'Messages', 'Rankings', 'News', 'Round', 'Hall of Fame', 'API tokens', 'Preferences', 'Privacy'],
            array_map($lang->page(...), ['empire', 'my_empire', 'your_empire', 'found', 'war', 'plans', 'diplomacy', 'market', 'bank',
                'offers', 'actions', 'messages', 'rankings', 'news', 'round', 'hall_of_fame', 'tokens', 'preferences', 'privacy']));
        $this->assertSame('You have no empire in this round yet.', $lang->t('error.no_empire'));
        $this->assertSame('You already have an empire in this round.', $lang->t('error.has_empire'));
        $this->assertSame('An empire name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes.', $lang->t('error.bad_empire_name'));
        $this->assertSame('An alliance name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes, and a tag is 2 to 5 letters or digits.',
            $lang->t('error.bad_alliance_name'));
        $this->assertSame('Top empires', $lang->t('hall.empire'));
        $this->assertSame('Ann offers you a Peace treaty. Answer on the Diplomacy page.', $lang->t('news.treaty_offered',
            ['empire' => 'Ann', 'type' => 'peace']));
        $this->assertSame('Past rounds are in the Hall of Fame.', $lang->t('round.past_link'));
    }

    public function testARulesetRenamesThemAndTheEngineFillsTheRest(): void
    {
        $lang = new Lang('realms', 'en', self::$dir);
        $this->assertSame(['realm', 'Realm', 'a realm', 'realms', 'order', 'treaty'],
            [$lang->term('empire'), $lang->term('empire', true), $lang->aTerm('empire'), $lang->term('empires'), $lang->term('alliance'),
                $lang->term('treaty')], 'what it does not name stays the engine\'s');
        $this->assertSame(['Realm', 'My realm', 'Marches', 'Embassy', 'Roll of honour', 'Rankings'],
            array_map($lang->page(...), ['empire', 'my_empire', 'war', 'diplomacy', 'hall_of_fame', 'rankings']),
            'the pages that name a term follow it');
        $this->assertSame('You have no realm in this round yet.', $lang->t('error.no_empire'));
        $this->assertSame('You already have a realm in this round.', $lang->t('error.has_empire'), 'the article follows the word');
        $this->assertSame('A realm name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes.', $lang->t('error.bad_empire_name'));
        $this->assertSame('An order name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes, and a tag is 2 to 5 letters or digits.',
            $lang->t('error.bad_alliance_name'), 'an before a vowel');
        $this->assertSame('Top realms', $lang->t('hall.empire'));
        $this->assertSame('Ann offers you a Peace treaty. Answer on the Embassy page.', $lang->t('news.treaty_offered',
            ['empire' => 'Ann', 'type' => 'peace']), 'a page name in a sentence');
        $this->assertSame('Train some on the Realm page.', substr($lang->t('error.no_agent', ['op' => 'Scout', 'unit' => 'spy']), -29));
        $this->assertSame('Past rounds are in the Roll of honour.', $lang->t('round.past_link'));
        $this->assertSame('a realm reached the goal', $lang->name('goal', 'reason'), 'a name looked up through name() is filled too');
        $this->assertSame('Round settings', $lang->t('round.page_title'));
        $this->assertSame('{term.empire} is back in the game.', $lang->t('news.empire_returned', ['empire' => '{term.empire}']),
            'a name a player typed is never read as a term');
    }

    public function testAnUnknownNameIsTheKeyAndAPageCannotNameItself(): void
    {
        $lang = new Lang('norename', 'en', self::$dir);
        $this->assertSame('day clock', $lang->term('day_clock'));
        $this->assertSame('Day clock', $lang->term('day_clock', true));
        $this->assertSame('Some page', $lang->page('some_page'));
        $loop = sys_get_temp_dir() . '/rf_names_loop_' . bin2hex(random_bytes(4));
        mkdir("$loop/engine", 0777, true);
        file_put_contents("$loop/engine/en.php", "<?php return ['page.a' => 'A {page.b}', 'page.b' => 'B {page.a}'];");
        try {
            $this->assertSame('A B A {page.b}', (new Lang('x', 'en', $loop))->page('a'), 'two pages naming each other stop after two steps');
        } finally {
            @unlink("$loop/engine/en.php");
            @rmdir("$loop/engine");
            @rmdir($loop);
        }
    }

    public function testEveryTermAndPageTheEngineTextsNameExists(): void
    {
        $strings = require dirname(__DIR__, 2) . '/lang/engine/en.php';
        $used = 0;
        foreach ($strings as $key => $text) {
            if (preg_match_all('/\{(?:a_term|A_term|term|Term|page)\.[a-z_]+\}/', (string)$text, $m) > 0) {
                foreach ($m[0] as $token) {
                    $used++;
                    preg_match('/\{(\w+)\.([a-z_]+)\}/', $token, $parts);
                    $want = ($parts[1] === 'page' ? 'page.' : 'term.') . $parts[2];
                    $this->assertTrue(isset($strings[$want]), "$key uses $token, so the engine's language file needs $want");
                }
            }
        }
        $this->assertTrue($used > 100, 'the engine texts use the names (' . $used . ')');
        $this->assertSame(6, count(array_filter(array_keys($strings), static fn(string $k): bool => str_starts_with($k, 'term.'))));
        $this->assertSame(19, count(array_filter(array_keys($strings), static fn(string $k): bool => str_starts_with($k, 'page.'))));
    }

    public function testTheDemoRenamesAFewThingsAndNamesItsLink(): void
    {
        $lang = new Lang('demo');
        $this->assertSame(['realm', 'realms', 'fellowship', 'Realm', 'My realm', 'Marches', 'Embassy', 'Market square', 'Standings', 'Bank'],
            [$lang->term('empire'), $lang->term('empires'), $lang->term('alliance'), $lang->page('empire'), $lang->page('my_empire'),
                $lang->page('war'), $lang->page('diplomacy'), $lang->page('market'), $lang->page('rankings'), $lang->page('bank')]);
        $this->assertSame('Top realms', $lang->t('hall.empire'));
        $this->assertSame('You have no realm in this round yet.', $lang->t('error.no_empire'));
        $this->assertTrue($lang->has('nav.guide'), 'the label of the demo\'s own link is in its lang file');
        $nav = (new ConfigRuleset(Rulesets::load('demo')))->navigation();
        $this->assertSame(['round'], $nav['order']);
        $this->assertSame(['guide'], array_column($nav['links'], 'key'));
        $this->assertSame([], (new RulesetSchema())->validate(Rulesets::load('demo')), 'the demo is still a good ruleset');
    }

    /** Every literal in a player view that names one of the engine's own terms or pages is a violation. */
    public function testNoPlayerViewHardCodesTheEnginesTerms(): void
    {
        $found = self::scanViews();
        $this->assertSame([], $found, "A player view says one of the engine's names as plain text. Use \$lang->term(), ->aTerm() or ->page() "
            . "(see NamesTest::scanViews) or, for a text that must keep it, list it in NamesTest::ALLOWED:\n" . implode("\n", $found));
    }

    /** The scan catches what it should, so a clean result means something. */
    public function testTheScanSeesATermInHtmlAndInAPhpString(): void
    {
        [$terms, $pages] = self::words();
        $this->assertTrue(in_array('empire', $terms, true) && in_array('Hall of Fame', $pages, true) && in_array('War', $pages, true));
        $code = "<h1>Hall of Fame</h1>\n<a href=\"/empire/war\" class=\"empire\">Go</a>\n<p><?= \$x ? 'Choose an empire' : 'None' ?></p>\n"
            . "<?php \$k = 'empire'; \$p = '/empire/war'; \$t = \"Your empires: {\$n}\"; \$w = e(\$lang->page('war')); ?>\n"
            . "<p title=\"The War room\">fine</p><form action=\"/empire/act/\n";
        $texts = array_map(static fn(array $t): string => $t[1], self::texts($code));
        $hits = array_values(array_filter($texts, static fn(string $t): bool => self::mentions($t, $terms, $pages) !== []));
        $this->assertSame(['Hall of Fame', 'Choose an empire', 'Your empires:', 'The War room'], array_map(static fn(string $h): string => trim($h, " '\""), $hits),
            'the heading, the string, the interpolated string and the title attribute; not a path, a class, a key or a lang call');
    }

    // -------------------------------------------------------------------- the scan

    /**
     * The engine's words as the scan knows them: the values of `term.*` (found in any letter case, as whole words) and
     * of `page.*` (found as written, since a page name is a capitalised title; "war" in a sentence is no page name).
     * @return array{0:list<string>, 1:list<string>}
     */
    private static function words(): array
    {
        $lang = new Lang('norename', 'en', self::$dir);
        $strings = require dirname(__DIR__, 2) . '/lang/engine/en.php';
        $terms = [];
        $pages = [];
        foreach (array_keys($strings) as $key) {
            if (str_starts_with($key, 'term.')) {
                $terms[] = $lang->term(substr($key, 5));
            } elseif (str_starts_with($key, 'page.')) {
                $pages[] = $lang->page(substr($key, 5));
            }
        }
        return [array_values(array_unique($terms)), array_values(array_unique($pages))];
    }

    /** The words of the scan that $text mentions as text. @return list<string> */
    private static function mentions(string $text, array $terms, array $pages): array
    {
        $text = trim($text, " \t\r\n'\"");
        // a key, a path, a class name, a query: lower case with no spaces is no sentence
        if ($text === '' || preg_match('#^[a-z0-9_.:/\#?&=%\[\]-]*$#', $text) === 1) {
            return [];
        }
        $hit = [];
        foreach ($terms as $w) {
            if (preg_match('/(?<![\w])' . preg_quote($w, '/') . '(?![\w])/i', $text) === 1) {
                $hit[] = $w;
            }
        }
        foreach ($pages as $w) {
            if (preg_match('/(?<![\w])' . preg_quote($w, '/') . '(?![\w])/', $text) === 1) {
                $hit[] = $w;
            }
        }
        return $hit;
    }

    /**
     * What a view prints as text: the text between tags and the title, aria-label, placeholder and alt attributes, and the
     * string literals of its PHP, never its comments, variable names, paths or lang keys.
     * @return list<array{0:int, 1:string}> line and text
     */
    private static function texts(string $code): array
    {
        $out = [];
        $strip = static function (string $html): string {
            $html = (string)preg_replace('/<!--.*?-->/s', ' ', $html);
            $html = (string)preg_replace('/<[^<>]*>/s', ' ', $html);   // whole tags
            $html = (string)preg_replace('/<[^<>]*$/s', ' ', $html);   // a tag that goes on in PHP
            return (string)preg_replace('/^[^<>]*>/s', ' ', $html);    // the end of a tag that began in PHP
        };
        foreach (token_get_all($code) as $t) {
            if (!is_array($t)) {
                continue;
            }
            [$id, $text, $line] = $t;
            if ($id === T_INLINE_HTML) {
                preg_match_all('/\b(?:title|aria-label|placeholder|alt)="([^"]*)"/', $text, $m);
                foreach ($m[1] as $v) {
                    $out[] = [$line, $v];
                }
                foreach (preg_split('/\R/', $strip($text)) ?: [] as $i => $l) {
                    $out[] = [$line + $i, $l];
                }
            } elseif ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                $out[] = [$line, $strip($text)];
            }
        }
        return $out;
    }

    /**
     * Every player view (src/Views, but not admin/ or the installer, which keep the engine's own names) with a text that
     * says one of the engine's terms or pages.
     * @return list<string> "file:line [words] text"
     */
    private static function scanViews(): array
    {
        [$terms, $pages] = self::words();
        $root = dirname(__DIR__, 2) . '/src/Views';
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $rel = str_replace('\\', '/', substr((string)$file, strlen($root) + 1));
            if (!str_ends_with($rel, '.php') || str_starts_with($rel, 'admin/') || $rel === 'setup.php') {
                continue;
            }
            foreach (self::texts((string)file_get_contents((string)$file)) as [$line, $text]) {
                $hit = self::mentions($text, $terms, $pages);
                if ($hit !== [] && !in_array(trim($text, " \t\r\n'\""), self::ALLOWED[$rel] ?? [], true)) {
                    $found[] = "$rel:$line [" . implode(', ', $hit) . '] ' . substr((string)preg_replace('/\s+/', ' ', trim($text)), 0, 90);
                }
            }
        }
        sort($found);
        return $found;
    }
}
