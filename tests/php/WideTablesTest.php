<?php

declare(strict_types=1);

namespace RealmForge\Tests;

/**
 * Every table on a page sits in a box that scrolls on its own (#367), so a table wider than a phone never pushes the page
 * sideways. Most use `.table-wrap`; the Map page's list (`.map-places`) and two admin tables (`.table-scroll`) have boxes of
 * their own.
 */
final class WideTablesTest extends TestCase
{
    private const BOX = '<div class="(?:table-wrap|table-scroll|map-places)"[^>]*>';

    /** @return list<string> every view of the engine and its bundled modules that writes a table */
    private static function views(): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        foreach (['src/Views', 'modules'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php' && preg_match('/<table[\s>]/', (string)file_get_contents($file->getPathname())) === 1) {
                    $out[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($out);
        return $out;
    }

    public function testEveryTableScrollsInItsOwnBox(): void
    {
        $views = self::views();
        $this->assertTrue(count($views) > 20, 'the views with tables are found');
        $root = dirname(__DIR__, 2);
        foreach ($views as $view) {
            $source = (string)file_get_contents("$root/$view");
            $tables = preg_match_all('/<table[\s>]/', $source);
            $this->assertSame($tables, preg_match_all('#' . self::BOX . '\s*<table[\s>]#', $source), "$view: every table sits in a scrolling box");
            $this->assertSame($tables, preg_match_all('#</table>\s*</div>#', $source), "$view: every box closes after its table");
        }
    }

    public function testTheBoxScrollsSideways(): void
    {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/site.css');
        $this->assertContains('.table-wrap { overflow-x: auto; max-width: 100%; }', $css);
    }

    /**
     * A grid column sized to its content (`max-content`) never shrinks, so a long label pushed a form or a list of facts past a
     * phone's width, as the trade offer form did in a monospaced theme (#379). Every such column may give way to 0 and wrap.
     */
    public function testAContentSizedGridColumnMayShrink(): void
    {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/site.css');
        $this->assertSame(1, preg_match('/grid-template-columns:[^;]*max-content/', $css), 'the check finds the content-sized columns');
        $this->assertSame(0, preg_match_all('/(?<!minmax\(0, )max-content/', $css), 'every content-sized column is minmax(0, max-content)');
    }
}
