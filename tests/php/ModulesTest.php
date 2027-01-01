<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Hooks;
use RealmForge\Core\ModuleError;
use RealmForge\Core\Modules;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Version;

/**
 * The module system (docs/MODULES.md): hook points, manifests, any module whose own manifest fits being installable,
 * module migrations kept to their own tables, settings and preferences, and the example module (chronicle) running inside a game.
 */
final class ModulesTest extends DbTestCase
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
        $this->dir = sys_get_temp_dir() . '/rf_modules_' . bin2hex(random_bytes(4));
        self::copy(self::SHIPPED . '/chronicle', $this->dir . '/chronicle');
    }

    public function tearDown(): void
    {
        self::remove($this->dir);
    }

    /** Modules in the temporary folder. */
    private function modules(string $family = 'empire'): Modules
    {
        return new Modules($this->db(), $this->clock, ['modules' => ['dir' => $this->dir]], $family, 'test');
    }

    private function game(): Game
    {
        $ruleset = new ConfigRuleset(require __DIR__ . '/../rulesets/test.php');
        return new Game($this->db(), $ruleset, static::$config, $this->clock, new FixedRandom());
    }

    private function writeManifest(string $name, callable $change): void
    {
        $file = "$this->dir/$name/module.json";
        $m = json_decode((string)file_get_contents($file), true);
        file_put_contents($file, json_encode($change($m), JSON_PRETTY_PRINT));
    }

    public function testHooksRunByPriorityAndABrokenHandlerIsSkipped(): void
    {
        $hooks = new Hooks();
        $seen = [];
        $hooks->add('player.login', function (array $e) use (&$seen): void { $seen[] = "late {$e['user_id']}"; }, 20);
        $hooks->add('player.login', function (array $e) use (&$seen): void { $seen[] = "early {$e['user_id']}"; }, 5);
        $hooks->add('player.login', function (): void { throw new \RuntimeException('broken'); }, 10, 'broken');
        $old = ini_set('error_log', '/dev/null');
        $hooks->fire('player.login', ['user_id' => 7]);
        $this->assertSame(['early 7', 'late 7'], $seen, 'lowest priority first; the broken one is logged and skipped');

        $hooks->add('nav.links', fn(array $l): array => [...$l, ['/a', 'A']]);
        $hooks->add('nav.links', function (): never { throw new \RuntimeException('broken'); });
        $hooks->add('nav.links', fn(array $l, array $c): array => [...$l, ['/b', $c['who']]]);
        $this->assertSame([['/a', 'A'], ['/b', 'me']], $hooks->apply('nav.links', [], ['who' => 'me']));
        ini_set('error_log', (string)$old);

        $this->assertThrows(\InvalidArgumentException::class, fn() => $hooks->add('no.such_point', fn() => null));
        $this->assertFalse($hooks->has('admin.menu'));
        $hooks->declare(['empire.founded' => 'listen']);
        $hooks->add('empire.founded', fn() => null);
        $this->assertTrue($hooks->has('empire.founded'));
    }

    public function testManifestsAreChecked(): void
    {
        [$manifest, $problems] = $this->modules()->manifest('chronicle');
        $this->assertSame([], $problems);
        $this->assertSame('1.3.1', $manifest['version']);

        $this->assertSame(["it does not support this server's family (saga)"],
            $this->modules(family: 'saga')->manifest('chronicle')[1]);
        $this->writeManifest('chronicle', fn(array $m): array => ['api' => 99, 'class' => 'Missing',
            'settings' => ['shown' => ['type' => 'int', 'label' => 'x', 'min' => 5, 'max' => 9, 'default' => 50]],
            'hooks' => [['hook' => 'nav.links']]] + $m);
        $this->assertSame(['api must be a module API version from 1 to 2', 'Missing.php is missing',
            'hooks[0] needs a hook point, a method name and maybe a whole-number priority',
            'settings.shown needs a type (bool, int, string or choice), a label and a default that fits'],
            $this->modules()->manifest('chronicle')[1]);
        $this->assertSame(['the folder name must be 2 to 32 lower-case letters, digits or _, starting with a letter'],
            $this->modules()->manifest('../etc')[1]);
        $this->assertSame(['module.json is missing or is not a JSON object'], $this->modules()->manifest('nothing')[1]);
    }

    /** Write a small module of my own into the folder: a manifest that fits unless $manifest changes it, and a class that does nothing. */
    private function homebrew(array $manifest = []): void
    {
        @mkdir("$this->dir/homebrew", 0777, true);
        file_put_contents("$this->dir/homebrew/module.json", json_encode($manifest + ['name' => 'homebrew', 'title' => 'Homebrew', 'version' => '0.1.0',
            'author' => 'A server owner', 'license' => 'CC BY-NC-SA 4.0', 'engine' => '^' . preg_replace('/^(\d+\.\d+).*/', '$1', Version::VERSION),
            'api' => 2, 'class' => 'Homebrew', 'families' => ['*'], 'rulesets' => ['*'], 'hooks' => []], JSON_PRETTY_PRINT));
        file_put_contents("$this->dir/homebrew/Homebrew.php", "<?php\n\ndeclare(strict_types=1);\n\nnamespace RealmForge\\Modules\\Homebrew;\n\n"
            . "use RealmForge\\Core\\Module;\n\nfinal class Homebrew extends Module\n{\n}\n");
    }

    public function testAModuleTheEngineHasNeverHeardOfIsInstalledWhenItsManifestFits(): void
    {
        $this->homebrew();
        $this->assertSame('0.1.0', $this->modules()->install('homebrew'), 'no list of approved modules stands in its way');
        $this->modules()->enable('homebrew');
        $this->assertSame(['homebrew' => ['version' => '0.1.0', 'enabled' => true]], $this->modules()->installed());

        // what a module's files hold is the module's own business: the shipped chronicle, changed, installs just the same
        file_put_contents("$this->dir/chronicle/views/chronicle.php", "<?php echo 'changed';\n", FILE_APPEND);
        file_put_contents("$this->dir/chronicle/extra.txt", "mine\n");
        $this->assertSame('1.3.1', $this->modules()->install('chronicle'));
        $this->modules()->enable('chronicle');
        $this->assertSame(['chronicle' => ['version' => '1.3.1', 'enabled' => true], 'homebrew' => ['version' => '0.1.0', 'enabled' => true]],
            $this->modules()->installed());
    }

    public function testAModuleMustNameTheEngineItRunsOn(): void
    {
        $this->homebrew();
        $file = "$this->dir/homebrew/module.json";
        $manifest = json_decode((string)file_get_contents($file), true);
        unset($manifest['engine']);
        file_put_contents($file, json_encode($manifest));
        $why = $this->modules()->manifest('homebrew')[1];
        $this->assertSame(['module.json has no engine range, such as "engine": "^' . preg_replace('/^(\d+\.\d+).*/', '$1', Version::VERSION) . '"'], $why);
        $e = $this->assertThrows(ModuleError::class, fn() => $this->modules()->install('homebrew'));
        $this->assertContains('module.json has no engine range', $e->getMessage());
        $found = array_values(array_filter($this->modules()->available(), static fn(array $m): bool => $m['name'] === 'homebrew'));
        $this->assertSame(['ok' => false, 'note' => 'it names no engine range'], $found[0]['engine_support']);
        $this->assertSame([], $this->modules()->installed());
    }

    public function testAMalformedEngineRangeIsRefused(): void
    {
        foreach ([['>=0.7'], ['0.7'], ['^0.7 ||'], [''], [7], [null], [['^0.7']], ['^0.7 || x']] as [$bad]) {
            $this->homebrew(['engine' => $bad]);
            $why = implode('|', $this->modules()->manifest('homebrew')[1]);
            $this->assertContains('engine must be a version range such as ^', $why, json_encode($bad));
            $this->assertContains('or up to 8 of them joined by ||', $why, json_encode($bad));
        }
        $this->homebrew(['engine' => implode(' || ', array_fill(0, 9, '^0.7'))]);
        $this->assertContains('engine must be a version range', implode('|', $this->modules()->manifest('homebrew')[1]), 'nine ranges are too many');
    }

    public function testAnEngineRangeThatDoesNotTakeThisEngineIsRefusedWithTheRulesetsWording(): void
    {
        $this->homebrew(['engine' => '^9.0']);
        $this->assertSame(['it needs engine ^9.0, and this engine is ' . Version::VERSION], $this->modules()->manifest('homebrew')[1]);
        $found = array_values(array_filter($this->modules()->available(), static fn(array $m): bool => $m['name'] === 'homebrew'));
        $this->assertFalse($found[0]['engine_support']['ok'], 'the Modules page says so in its Engine column');
        $this->assertSame('it needs engine ^9.0, and this engine is ' . Version::VERSION, $found[0]['engine_support']['note']);
        $e = $this->assertThrows(ModuleError::class, fn() => $this->modules()->install('homebrew'));
        $this->assertContains('it needs engine ^9.0, and this engine is ' . Version::VERSION, $e->getMessage());
        $this->homebrew(['engine' => '^0.1']);
        $this->assertTrue($this->modules()->manifest('homebrew')[0] === null, 'an older engine range does not take this engine either');
        $this->assertSame([], $this->modules()->installed());
    }

    public function testAnEngineRangeThatTakesThisEngineIsAccepted(): void
    {
        $now = preg_replace('/^(\d+\.\d+).*/', '$1', Version::VERSION);
        foreach (["^$now", "^$now.0", "^0.1 || ^$now", "^0.1||^$now || ^9.0"] as $engine) {
            $this->homebrew(['engine' => $engine]);
            $this->assertSame([], $this->modules()->manifest('homebrew')[1], $engine);
        }
        $this->assertSame('0.1.0', $this->modules()->install('homebrew'));
    }

    public function testAModuleThatNeedsANewerModuleApiIsRefusedWithItsReason(): void
    {
        $this->homebrew(['api' => 3]);
        $e = $this->assertThrows(ModuleError::class, fn() => $this->modules()->install('homebrew'));
        $this->assertContains('api must be a module API version from 1 to 2', $e->getMessage());
        $this->assertSame([], $this->modules()->installed());
        $found = array_values(array_filter($this->modules()->available(), static fn(array $m): bool => $m['name'] === 'homebrew'));
        $this->assertFalse($found[0]['engine_support']['ok']);
        $this->assertContains('needs module API 3, and this engine offers up to 2', $found[0]['engine_support']['note']);
    }

    public function testAModuleForAnotherFamilyOrRulesetIsRefused(): void
    {
        $this->homebrew(['families' => ['saga']]);
        $e = $this->assertThrows(ModuleError::class, fn() => $this->modules()->install('homebrew'));
        $this->assertContains("it does not support this server's family (empire)", $e->getMessage());
        $this->homebrew(['rulesets' => ['somethingelse']]);
        $e = $this->assertThrows(ModuleError::class, fn() => $this->modules()->install('homebrew'));
        $this->assertContains("it does not support this server's ruleset (test)", $e->getMessage());
    }

    public function testAModuleMigrationMayOnlyTouchItsOwnTables(): void
    {
        foreach (['CREATE TABLE IF NOT EXISTS mod_chronicle_x (id INT)', 'ALTER TABLE `mod_chronicle_x` ADD y INT',
            'INSERT INTO mod_chronicle_x (id) VALUES (1)', 'DROP TABLE IF EXISTS mod_chronicle_x',
            'CREATE INDEX i ON mod_chronicle_x (id)', 'UPDATE mod_chronicle_x SET id = 2', 'DELETE FROM mod_chronicle_x'] as $ok) {
            $this->assertNull(Modules::statementProblem('chronicle', $ok), $ok);
        }
        foreach (['CREATE TABLE users2 (id INT)', 'DROP TABLE users', 'DROP TABLE mod_chronicle_x, users',
            'INSERT INTO users (user_id) VALUES (1)', 'UPDATE empires SET land = 1', 'ALTER TABLE mod_chronicle_x RENAME TO users',
            'GRANT ALL ON *.* TO x', 'DROP TABLE mod_other_x', 'TRUNCATE users', 'SET FOREIGN_KEY_CHECKS = 0'] as $bad) {
            $this->assertTrue(Modules::statementProblem('chronicle', $bad) !== null, $bad);
        }

        file_put_contents("$this->dir/chronicle/migrations/0002_evil.sql", "DELETE FROM users;\n");
        $e = $this->assertThrows(ModuleError::class, fn() => $this->modules()->install('chronicle'));
        $this->assertContains('0002_evil.sql: it touches users', $e->getMessage());
        $this->assertSame([], $this->modules()->installed(), 'nothing is recorded');
    }

    public function testSettingsAndPreferencesAreTypedAndFallBackToTheDefaults(): void
    {
        $m = $this->modules();
        $this->assertSame(['' => 'chronicle is not installed'], $m->saveSettings('chronicle', []));
        $m->install('chronicle');
        $this->assertSame(['title' => 'War chronicle', 'shown' => 25, 'in_menu' => true], $m->settings('chronicle'));

        $this->assertSame(['title' => 'must be 1 to 40 characters', 'shown' => 'must be a whole number from 5 to 200'],
            $m->saveSettings('chronicle', ['title' => '  ', 'shown' => '1000', 'in_menu' => '1']));
        $this->assertSame(25, $m->settings('chronicle')['shown'], 'nothing is stored when one value is bad');
        $this->assertSame([], $m->saveSettings('chronicle', ['title' => 'Battles', 'shown' => '10']));
        $this->assertSame(['title' => 'Battles', 'shown' => 10, 'in_menu' => false], $m->settings('chronicle'),
            'an unticked box is off');

        $user = $this->game()->players->register('alice', 'alice@example.test', 'password-123');
        $this->assertSame(['mine_only' => false], $m->preferences('chronicle', $user));
        $this->assertSame([], $m->savePreferences('chronicle', $user, ['mine_only' => 'on', 'other' => 'x']));
        $this->assertSame(['mine_only' => true], $m->preferences('chronicle', $user));
    }

    /** Chronicle with one more field, $field, in $section (settings or preferences). */
    private function withField(string $section, array $field, int $api = 2): void
    {
        $this->writeManifest('chronicle', function (array $m) use ($section, $field, $api): array {
            $m['api'] = $api;
            if ($api < 2) {
                unset($m['images']);
            }
            $m[$section]['where'] = $field;
            return $m;
        });
    }

    public function testAChoiceFieldIsCheckedWhenTheModuleIsRead(): void
    {
        $choice = ['type' => 'choice', 'label' => 'Link in', 'default' => 'header',
            'options' => ['header' => 'Top bar', 'footer' => 'Footer']];
        $cases = [
            'a good choice' => [$choice, 2, []],
            'a good choice in preferences' => [$choice, 2, []],
            'no options' => [array_diff_key($choice, ['options' => 1]), 2,
                ['settings.where: options must be an object of at least two "key": "label" pairs']],
            'empty options' => [['options' => []] + $choice, 2,
                ['settings.where: options must be an object of at least two "key": "label" pairs']],
            'one option' => [['options' => ['header' => 'Top bar']] + $choice, 2,
                ['settings.where: options must be an object of at least two "key": "label" pairs']],
            'a list of options' => [['options' => ['Top bar', 'Footer']] + $choice, 2,
                ['settings.where: options must be an object of at least two "key": "label" pairs']],
            'a bad key' => [['options' => ['Header' => 'Top bar', 'footer' => 'Footer']] + $choice, 2,
                ['settings.where: option "Header" is not a key of lower-case letters, digits and _, starting with a letter']],
            'a bad label' => [['options' => ['header' => 'Top bar', 'footer' => ' ']] + $choice, 2,
                ['settings.where: the label of option "footer" must be text']],
            'a default that is not a key' => [['default' => 'side'] + $choice, 2,
                ['settings.where: the default must be the key of one of the options']],
            'a default that is a label' => [['default' => 'Footer'] + $choice, 2,
                ['settings.where: the default must be the key of one of the options']],
            'options on a string' => [['type' => 'string', 'default' => 'x'] + $choice, 2,
                ['settings.where has options, which only a choice has']],
            'API 1' => [$choice, 1,
                ['settings.where is a choice, which came in module API 2, so the module must say "api": 2 to use it']],
        ];
        $original = (string)file_get_contents("$this->dir/chronicle/module.json");
        foreach ($cases as $what => [$field, $api, $expected]) {
            file_put_contents("$this->dir/chronicle/module.json", $original);
            $section = $what === 'a good choice in preferences' ? 'preferences' : 'settings';
            $this->withField($section, $field, $api);
            $expected = array_map(static fn(string $p): string => str_replace('settings.', "$section.", $p), $expected);
            $this->assertSame($expected, $this->modules()->manifest('chronicle')[1], $what);
        }
    }

    public function testAChoiceIsASelectAndOnlyAListedValueIsSaved(): void
    {
        $choice = ['type' => 'choice', 'label' => 'Link in', 'default' => 'header',
            'options' => ['header' => 'Top bar', 'footer' => 'Foot & <end>']];
        $this->withField('settings', $choice);
        $this->withField('preferences', $choice);
        $m = $this->modules();
        $m->install('chronicle');
        $this->assertSame('header', $m->settings('chronicle')['where']);

        $page = $this->fieldsHtml(['where' => $choice], $m->settings('chronicle'));
        $this->assertSame(1, preg_match('#<label for="set-where">Link in</label>\s*<select id="set-where" name="where">(.*?)</select>#s',
            $page, $found), 'a labelled select');
        $this->assertSame(['<option value="header" selected>Top bar</option>',
            '<option value="footer">Foot &amp; &lt;end&gt;</option>'],
            array_map('trim', array_values(array_filter(explode("\n", $found[1]), 'trim'))));
        $this->assertNotContains(' style=', $page);

        $this->assertSame([], $m->saveSettings('chronicle', ['title' => 'War', 'shown' => '10', 'where' => 'footer']));
        $this->assertSame('footer', $m->settings('chronicle')['where'], 'the module reads the key');
        $this->assertContains('<option value="footer" selected>',
            $this->fieldsHtml(['where' => $choice], $m->settings('chronicle')));

        foreach (['side', 'Footer', '', 'footer ,header'] as $bad) {
            $this->assertSame(['where' => 'must be one of the listed choices'],
                $m->saveSettings('chronicle', ['title' => 'Other', 'shown' => '20', 'where' => $bad]), "refused: '$bad'");
        }
        $this->assertSame(['where' => 'must be one of the listed choices'],
            $m->saveSettings('chronicle', ['title' => 'Other', 'shown' => '20']), 'a missing value is refused too');
        $this->assertSame('War', $m->settings('chronicle')['title'], 'nothing else was saved');
        $this->assertSame('footer', $m->settings('chronicle')['where']);

        $user = $this->game()->players->register('alice', 'alice@example.test', 'password-123');
        $this->assertSame('header', $m->preferences('chronicle', $user)['where']);
        $this->assertSame(['where' => 'must be one of the listed choices'],
            $m->savePreferences('chronicle', $user, ['where' => 'side']));
        $this->assertSame([], $m->savePreferences('chronicle', $user, ['where' => 'footer']));
        $this->assertSame('footer', $m->preferences('chronicle', $user)['where']);

        // after an upgrade drops the option, the stored value falls back to the default
        $this->withField('settings', ['options' => ['header' => 'Top bar', 'side' => 'Side']] + $choice);
        $this->assertSame('header', $m->settings('chronicle')['where']);
    }

    /** The module field inputs (the admin's settings page and the Preferences page share this partial). */
    private function fieldsHtml(array $fields, array $values): string
    {
        $prefix = 'set';
        $problems = [];
        ob_start();
        include __DIR__ . '/../../src/Views/partials/module_fields.php';
        return (string)ob_get_clean();
    }

    public function testTheExampleModuleRecordsBattlesAndAddsItsMenuLink(): void
    {
        $m = $this->modules();
        $m->install('chronicle');
        $game = $this->game();
        $this->assertSame([], $m->boot($game), 'installed modules start switched off');

        $m->enable('chronicle');
        $game = $this->game();
        $this->assertSame(['chronicle'], array_keys($m->boot($game)));
        $this->assertSame([['/m/chronicle', 'War chronicle']], $game->hooks()->apply('nav.links', [], ['player' => null]));

        $round = $game->rounds->start('Round 1', 30);
        $ids = [];
        foreach (['alice', 'bob'] as $name) {
            $user = $game->players->register($name, "$name@example.test", 'password-123');
            $ids[$name] = $game->empires->create($round, $user, ucfirst($name) . 'ria', ['race' => 'human'])->id;
        }
        $this->db()->execute('UPDATE empires SET turns_used = 20');
        $game->combat->attack($ids['alice'], $ids['bob'], 'raid', ['soldier' => 10]);
        $this->assertSame([['round_id' => $round, 'attacker' => 'Aliceria', 'defender' => 'Bobria', 'kind' => 'raid', 'won' => 1]],
            $this->db()->fetchAll('SELECT round_id, attacker, defender, kind, won FROM mod_chronicle_battles'));

        $m->saveSettings('chronicle', ['title' => 'Battles', 'shown' => '25']);
        $this->assertSame([], $game->hooks()->apply('nav.links', []), 'the menu link follows the setting');

        $this->writeManifest('chronicle', fn(array $man): array => ['version' => '9.9.9'] + $man);
        $old = ini_set('error_log', '/dev/null');
        $this->assertSame([], $this->modules()->boot($this->game()), 'new files wait for an upgrade');
        ini_set('error_log', (string)$old);
    }

    public function testRemovingKeepsOrDropsTheModulesTables(): void
    {
        $m = $this->modules();
        $m->install('chronicle');
        $m->saveSettings('chronicle', ['title' => 'Battles', 'shown' => '10']);
        $this->db()->execute("INSERT INTO mod_chronicle_battles (round_id, attacker_id, attacker, defender_id, defender, kind, won, fought_at)
            VALUES (1, 1, 'A', 2, 'B', 'raid', 1, 0)");

        $m->uninstall('chronicle', true);
        $this->assertSame([], $m->installed());
        $m->install('chronicle');
        $this->assertSame(1, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM mod_chronicle_battles'), 'the kept table is found again');
        $this->assertSame(25, $m->settings('chronicle')['shown'], 'but the settings went');

        $m->uninstall('chronicle', false);
        $this->assertNull($this->db()->fetchValue("SELECT 1 FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = 'mod_chronicle_battles'"));
        $this->assertNull($this->db()->fetchValue("SELECT 1 FROM schema_migrations WHERE name LIKE 'module/chronicle/%'"));
        $m->install('chronicle');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM mod_chronicle_battles'), 'made afresh');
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
