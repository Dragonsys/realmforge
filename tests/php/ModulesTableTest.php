<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\ModuleList;
use RealmForge\Core\Modules;
use RealmForge\Core\View;

/**
 * The admin Modules page as a table (#179): the summary line, one row per module with each column, the status of a module
 * that is active, inactive, off for this ruleset, not installed or whose folder is gone, family and engine support,
 * sorting on the server in both directions, grouping by category, and the manifest's new optional fields.
 */
final class ModulesTableTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const SHIPPED = __DIR__ . '/../../modules';

    private string $dir = '';

    public function setUp(): void
    {
        $db = $this->db();
        foreach (['rounds', 'users', 'modules'] as $table) {
            $db->execute("DELETE FROM $table");
        }
        $this->dir = sys_get_temp_dir() . '/rf_modtable_' . bin2hex(random_bytes(4));
    }

    public function tearDown(): void
    {
        self::remove($this->dir);
    }

    private function modules(string $family = 'empire'): Modules
    {
        return new Modules($this->db(), new Clock(self::T0), ['modules' => ['dir' => $this->dir, 'verify' => false]], $family, 'test');
    }

    /** A module folder: the shipped chronicle without its tables, with these manifest changes. @param array<string,mixed> $change */
    private function make(string $name, array $change = []): void
    {
        self::copy(self::SHIPPED . '/chronicle', "$this->dir/$name");
        self::remove("$this->dir/$name/migrations");
        $man = json_decode((string)file_get_contents("$this->dir/$name/module.json"), true);
        $man = array_merge($man, ['name' => $name, 'title' => ucfirst($name)], $change);
        foreach ($man as $k => $v) {
            if ($v === null) {
                unset($man[$k]);
            }
        }
        file_put_contents("$this->dir/$name/module.json", json_encode($man, JSON_PRETTY_PRINT));
    }

    /** Record a module as installed, as install() does. */
    private function record(string $name, string $version, bool $enabled, int $at = self::T0): void
    {
        $this->db()->execute('INSERT INTO modules (name, version, enabled, installed_at) VALUES (:n, :v, :e, :t)',
            ['n' => $name, 'v' => $version, 'e' => $enabled ? 1 : 0, 't' => $at]);
    }

    /** The folders: one of each kind. */
    private function fixture(): void
    {
        $this->make('chronicle', ['description' => 'The battles page.']);
        $this->make('dormant', ['author' => 'Zed', 'description' => 'Installed, switched off.']);
        $this->make('foreign', ['families' => ['saga'], 'author' => 'Amy']);
        $this->make('fresh', ['api' => 1, 'images' => null, 'author' => 'Bo']);
        $this->make('toonew', ['api' => 99, 'description' => null, 'author' => null]);
        $this->record('chronicle', '1.1.0', true, self::T0);
        $this->record('dormant', '1.1.0', false, self::T0 + 3600);
        $this->record('foreign', '1.1.0', true, self::T0 + 7200);
        $this->record('ghost', '0.9.0', true, self::T0 + 10800);
    }

    /** @return array<string,mixed> the table's rows by module name */
    private function rows(?string $sort = null, string $dir = 'asc'): array
    {
        $table = $this->table($sort, $dir);
        return array_column($table['rows'], null, 'name');
    }

    /** @return array<string,mixed> */
    private function table(?string $sort = null, string $dir = 'asc'): array
    {
        $m = $this->modules();
        $orphans = array_diff_key($m->installed(), array_flip(array_column($m->available(), 'name')));
        $at = $m->installedAt();
        foreach ($orphans as $name => $o) {
            $orphans[$name] = $o + ['installed_at' => $at[$name] ?? null];
        }
        return ModuleList::build($m->available(), $orphans, $sort ?? 'title', $dir);
    }

    /** @return list<string> */
    private function order(?string $sort, string $dir): array
    {
        return array_column($this->table($sort, $dir)['rows'], 'name');
    }

    private function page(?string $sort = null, string $dir = 'asc'): string
    {
        $csrf = new class {
            public function field(): string
            {
                return '<input type="hidden" name="csrf_token" value="t">';
            }
        };
        $m = $this->modules();
        $orphans = array_diff_key($m->installed(), array_flip(array_column($m->available(), 'name')));
        return (new View(['config' => ['modules' => ['verify' => false]], 'csrf' => $csrf]))
            ->render('admin/modules', ['title' => 'Modules', 'modules' => $m->available(), 'orphans' => $orphans,
                'sort' => $sort ?? 'title', 'dir' => $dir], null);
    }

    public function testTheSummaryCountsInstalledActiveAndInactive(): void
    {
        $this->fixture();
        // chronicle is active; dormant is inactive; foreign is off for this ruleset; ghost's folder is gone;
        // fresh and toonew are in the folder, not installed
        $this->assertSame('4 modules are installed: 1 active, 1 inactive, 1 off for this ruleset, 1 with the folder missing. '
            . '2 more are in the modules folder, not installed.', $this->table()['summary']);
        $this->assertContains('4 modules are installed: 1 active, 1 inactive', $this->page());

        $this->assertSame('No modules are installed.', ModuleList::build([], [])['summary']);
        $this->db()->execute('DELETE FROM modules');
        self::remove($this->dir);
        $this->make('chronicle');
        $this->assertSame('No modules are installed. 1 more is in the modules folder, not installed.', $this->table()['summary']);
        $this->record('chronicle', '1.1.0', true);
        $this->assertSame('1 module is installed: 1 active, 0 inactive.', $this->table()['summary']);
    }

    public function testOneRowPerModuleWithEachColumn(): void
    {
        $this->fixture();
        $page = $this->page();
        $rows = $this->rows();
        $this->assertSame(['chronicle', 'dormant', 'foreign', 'fresh', 'ghost', 'toonew'], array_keys($rows));
        $this->assertSame(6, preg_match_all('#<th scope="row" class="module-title">#', $page), 'a row for each folder and the missing one');

        // title, with the version and name under it
        $this->assertSame('Chronicle', $rows['chronicle']['title']);
        $this->assertContains('<strong>Chronicle</strong>', $page);
        $this->assertContains('1.1.0, chronicle', $page);
        $this->assertSame('The battles page.', $rows['chronicle']['description']);
        $this->assertContains('The battles page.', $page);
        $this->assertSame('Zed', $rows['dormant']['author']);
        $this->assertContains('<td>Zed</td>', $page);
        $this->assertContains('Not given', $page, 'a manifest that names no author (toonew has none valid) shows so');

        // installed: when, and the version
        $this->assertContains(gmdate('Y-m-d H:i', self::T0 + 3600) . ' UTC', $page);
        $this->assertContains('version 1.1.0', $page);
        $this->assertContains('Not installed.', $page);
        $this->assertSame(self::T0 + 3600, $rows['dormant']['installed_at']);
        $this->assertNull($rows['fresh']['installed_at']);
        $this->assertSame(self::T0 + 10800, $rows['ghost']['installed_at'], 'a module whose folder is gone still says when');

        // the status, each with its word and its own class
        $this->assertSame('active', $rows['chronicle']['status']);
        $this->assertSame('inactive', $rows['dormant']['status']);
        $this->assertSame('off', $rows['foreign']['status']);
        $this->assertSame('new', $rows['fresh']['status']);
        $this->assertSame('gone', $rows['ghost']['status']);
        $this->assertContains('<span class="status status-active">Active</span>', $page);
        $this->assertContains('<span class="status status-inactive">Inactive</span>', $page);
        $this->assertContains('<span class="status status-off">Off for this ruleset</span>', $page);
        $this->assertContains('it does not support this family (empire)', $page);
    }

    public function testTheStatusOfAModuleThatIsSwitchedOnButNotRunning(): void
    {
        $this->fixture();
        $this->assertSame('switched off', $this->rows()['dormant']['status_note']);
        $this->make('dormant', ['version' => '1.2.0']);
        $this->db()->execute('UPDATE modules SET enabled = 1 WHERE name = :n', ['n' => 'dormant']);
        $row = $this->rows()['dormant'];
        $this->assertSame('inactive', $row['status'], 'its files are not the installed version');
        $this->assertContains('its files are version 1.2.0 and 1.1.0 is installed, so upgrade it', (string)$row['status_note']);
        $this->assertContains('Upgrade to 1.2.0', $this->page());
    }

    public function testFamilyAndEngineSupport(): void
    {
        $this->fixture();
        $rows = $this->rows();
        $this->assertTrue($rows['chronicle']['family']['ok']);
        $this->assertSame('the empire family', $rows['chronicle']['family']['note']);
        $this->assertFalse($rows['foreign']['family']['ok']);
        $this->assertSame('it is for saga, and this server runs empire', $rows['foreign']['family']['note']);
        $this->assertTrue($rows['chronicle']['engine']['ok']);
        $this->assertSame('module API 2; this engine offers up to 2', $rows['chronicle']['engine']['note']);
        $this->assertTrue($rows['fresh']['engine']['ok']);
        $this->assertSame('module API 1; this engine offers up to 2', $rows['fresh']['engine']['note']);
        $this->assertFalse($rows['toonew']['engine']['ok']);
        $this->assertSame('it needs module API 99, and this engine offers up to 2', $rows['toonew']['engine']['note']);

        $page = $this->page();
        $this->assertContains('<span class="yes">Yes</span>', $page);
        $this->assertContains('<span class="no">No</span>', $page, 'a no is a word, not only a colour');
        $this->assertContains('it needs module API 99, and this engine offers up to 2', $page);
        $this->assertContains('api must be a module API version from 1 to 2', $page);

        // another family
        $saga = array_column((new Modules($this->db(), new Clock(self::T0), ['modules' => ['dir' => $this->dir, 'verify' => false]],
            'saga', 'test'))->available(), null, 'name');
        $this->assertFalse($saga['chronicle']['family_support']['ok']);
        $this->assertTrue($saga['foreign']['family_support']['ok']);

        // a manifest that cannot be read supports nothing
        file_put_contents("$this->dir/chronicle/module.json", 'not json');
        $broken = $this->rows()['chronicle'];
        $this->assertFalse($broken['family']['ok']);
        $this->assertSame('module.json cannot be read', $broken['engine']['note']);
        $this->assertSame('chronicle', $broken['title'], 'it is listed by its folder name');
    }

    public function testSortingOnTheServerInBothDirections(): void
    {
        $this->fixture();
        $this->assertSame(['chronicle', 'dormant', 'foreign', 'fresh', 'ghost', 'toonew'], $this->order(null, 'asc'), 'by title');
        $this->assertSame(['toonew', 'ghost', 'fresh', 'foreign', 'dormant', 'chronicle'], $this->order('title', 'desc'));
        // active, off, inactive, not installed, folder missing
        $this->assertSame(['chronicle', 'foreign', 'dormant', 'fresh', 'toonew', 'ghost'], $this->order('status', 'asc'));
        $this->assertSame(['ghost', 'fresh', 'toonew', 'dormant', 'foreign', 'chronicle'], $this->order('status', 'desc'));
        // installed time: the ones never installed first
        $this->assertSame(['fresh', 'toonew', 'chronicle', 'dormant', 'foreign', 'ghost'], $this->order('installed', 'asc'));
        $this->assertSame(['ghost', 'foreign', 'dormant', 'chronicle', 'fresh', 'toonew'], $this->order('installed', 'desc'));
        // author: Amy, Bo, Dragonsys, Zed, and the one without an author (ghost) first
        $this->assertSame('ghost', $this->order('author', 'asc')[0]);
        $this->assertSame('dormant', $this->order('author', 'desc')[0]);
        // engine: the ones that support it first, then those that do not (ghost, toonew)
        $this->assertSame(['ghost', 'toonew'], array_slice($this->order('engine', 'asc'), -2));
        // family: the ones that do not support the family (foreign, ghost) last
        $this->assertSame(['foreign', 'ghost'], array_slice($this->order('family', 'asc'), -2));
        $this->assertSame(['foreign', 'ghost'], array_slice($this->order('family', 'desc'), 0, 2));
        // a column that does not sort, or a direction that is not one, falls back
        $this->assertSame($this->order('title', 'asc'), $this->order('description', 'sideways'));

        // the headings link to the opposite direction of the column in force, and say so with aria-sort
        $page = $this->page('status', 'asc');
        $this->assertContains('<th scope="col" aria-sort="ascending">', $page);
        $this->assertContains('href="/admin/modules?sort=status&amp;dir=desc"', $page);
        $this->assertContains('href="/admin/modules?sort=title&amp;dir=asc"', $page);
        $page = $this->page('status', 'desc');
        $this->assertContains('<th scope="col" aria-sort="descending">', $page);
        $this->assertContains('href="/admin/modules?sort=status&amp;dir=asc"', $page);
        foreach (['title', 'status', 'family', 'engine', 'author', 'installed'] as $column) {
            $this->assertContains("sort=$column&amp;dir=", $page);
        }
    }

    public function testRowsGroupByCategory(): void
    {
        $this->fixture();
        $none = $this->table();
        $this->assertCount(1, $none['groups'], 'no category: one group');
        $this->assertNull($none['groups'][0]['label']);
        $this->assertNotContains('<tr class="group">', $this->page());

        $this->make('dormant', ['category' => 'Tools', 'author' => 'Zed']);
        $this->make('fresh', ['category' => 'Games', 'api' => 1, 'images' => null]);
        $this->make('foreign', ['category' => 'Tools', 'families' => ['saga']]);
        $table = $this->table();
        $this->assertSame(['Games', 'Tools', ModuleList::NO_CATEGORY], array_column($table['groups'], 'label'));
        $this->assertSame([['fresh'], ['dormant', 'foreign'], ['chronicle', 'ghost', 'toonew']],
            array_map(static fn(array $g): array => array_column($g['rows'], 'name'), $table['groups']));
        $page = $this->page();
        $this->assertContains('<tr class="group"><th scope="rowgroup" colspan="8">Games</th></tr>', $page);
        $this->assertContains('<th scope="rowgroup" colspan="8">No category</th>', $page);

        // sorting applies inside each group
        $desc = $this->table('title', 'desc');
        $this->assertSame(['foreign', 'dormant'], array_column($desc['groups'][1]['rows'], 'name'));
    }

    public function testTheNewManifestFieldsAreChecked(): void
    {
        $this->make('chronicle', ['description' => 'Short.', 'category' => 'Information']);
        $this->assertSame([], $this->modules()->manifest('chronicle')[1]);
        $this->make('chronicle', ['description' => null, 'category' => null]);
        $this->assertSame([], $this->modules()->manifest('chronicle')[1], 'both are optional');

        $this->make('chronicle', ['description' => str_repeat('x', 301), 'category' => str_repeat('y', 33)]);
        $this->assertSame(['description, when given, must be 1 to 300 characters', 'category, when given, must be 1 to 32 characters'],
            $this->modules()->manifest('chronicle')[1]);
        $this->make('chronicle', ['description' => str_repeat('x', 300), 'category' => str_repeat('y', 32)]);
        $this->assertSame([], $this->modules()->manifest('chronicle')[1], 'the limits are included');
        $this->make('chronicle', ['description' => '', 'category' => 7]);
        $this->assertSame(2, count($this->modules()->manifest('chronicle')[1]));
        $this->assertThrows(\RealmForge\Core\ModuleError::class, fn() => $this->modules()->install('chronicle'), 'a problem stops the install');
    }

    public function testTheActionsAreStillOnEachRow(): void
    {
        $this->fixture();
        $page = $this->page();
        $this->assertContains('action="/admin/modules/fresh/install"', $page);
        $this->assertContains('>Install</button>', $page);
        $this->assertContains('action="/admin/modules/chronicle/disable"', $page);
        $this->assertContains('>Switch off</button>', $page);
        $this->assertContains('action="/admin/modules/dormant/enable"', $page);
        $this->assertContains('>Switch on</button>', $page);
        $this->assertContains('href="/admin/modules/chronicle">Settings</a>', $page);
        $this->assertNotContains('href="/admin/modules/fresh">Settings', $page, 'settings only once installed');
        $this->assertContains('action="/admin/modules/chronicle/uninstall"', $page);
        $this->assertContains('action="/admin/modules/ghost/uninstall"', $page, 'a missing folder can still be removed');
        $this->assertNotContains('action="/admin/modules/fresh/uninstall"', $page);
        $this->assertContains('name="csrf_token"', $page);
        $this->assertNotContains(' style=', $page, 'no inline style: the Content-Security-Policy forbids it');
        $this->assertNotContains('<script', $page);
    }

    private static function copy(string $from, string $to): void
    {
        @mkdir($to, 0777, true);
        foreach (scandir($from) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("$from/$f") ? self::copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    }

    private static function remove(string $dir): void
    {
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
            if ($f !== '.' && $f !== '..') {
                is_dir("$dir/$f") ? self::remove("$dir/$f") : unlink("$dir/$f");
            }
        }
        @rmdir($dir);
    }
}
