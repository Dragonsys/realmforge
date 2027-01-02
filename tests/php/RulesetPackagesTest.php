<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\EngineRange;
use RealmForge\Core\Lang;
use RealmForge\Core\Rulesets;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Version;

/**
 * Ruleset add-ons (docs/RULESETS.md): reading packages and naming what is wrong with them, the engine-version range,
 * the packages a server may take on (any whose own manifest fits), the keys a ruleset may not take, the package's own
 * wording and classes, and the demo ruleset that ships with the engine.
 */
final class RulesetPackagesTest extends TestCase
{
    /**
     * Write a ruleset package into a new folder of packages; returns that folder. A null manifest value leaves the
     * field out.
     * @param array<string,mixed> $manifest over a sound manifest
     * @param ?array<string,mixed> $config config.php's array (null: no config.php)
     * @param array<string,string> $files more files, by path inside the package
     */
    public static function package(string $key, array $manifest = [], ?array $config = [], array $files = []): string
    {
        $dir = sys_get_temp_dir() . '/rf_rulesets_' . bin2hex(random_bytes(4));
        mkdir("$dir/$key", 0777, true);
        $m = array_filter($manifest + ['key' => $key, 'name' => ucfirst($key) . ' Realm', 'tagline' => 'A realm for the tests.', 'version' => '1.0.0',
            'family' => 'empire', 'engine' => '^' . preg_replace('/^(\d+\.\d+).*/', '$1', Version::VERSION),
            'author' => 'Dragonsys', 'license' => 'CC BY-NC-SA 4.0'], static fn($v): bool => $v !== null);
        file_put_contents("$dir/$key/ruleset.json", (string)json_encode($m));
        if ($config !== null) {
            file_put_contents("$dir/$key/config.php", '<?php return ' . var_export($config, true) . ";\n");
        }
        foreach ($files as $path => $text) {
            @mkdir(dirname("$dir/$key/$path"), 0777, true);
            file_put_contents("$dir/$key/$path", $text);
        }
        Rulesets::forget();
        return $dir;
    }

    /** Delete a folder made by package(). */
    public static function remove(string $dir): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
        Rulesets::forget();
    }

    /** The problems of one package written with package(). @return list<string> */
    private function problemsOf(string $key, array $manifest = [], ?array $config = [], array $files = []): array
    {
        $dir = self::package($key, $manifest, $config, $files);
        try {
            $this->assertSame([], Rulesets::all($dir), 'a package with problems is not offered');
            return Rulesets::problems($dir)[$key] ?? [];
        } finally {
            self::remove($dir);
        }
    }

    public function testASoundPackageIsReadWithItsManifestOnTop(): void
    {
        $dir = self::package('plain', ['tagline' => 'Flat and quiet.'], ['name' => 'Overruled', 'turn_model' => 'DailyTurns']);
        try {
            $config = Rulesets::all($dir)['plain'];
            $this->assertSame('Plain Realm', $config['name'], 'the manifest names the ruleset');
            $this->assertSame('Flat and quiet.', $config['tagline']);
            $this->assertSame('1.0.0', $config['version']);
            $this->assertSame('DailyTurns', $config['turn_model']);
            $this->assertTrue(Rulesets::exists('plain', $dir));
            $this->assertSame("$dir/plain", Rulesets::path('plain', $dir));
            $this->assertSame([], Rulesets::problems($dir));
        } finally {
            self::remove($dir);
        }
    }

    public function testAConfigFileCannotChangeTheVariablesOfTheLoader(): void
    {
        $dir = self::package('plain');
        try {
            file_put_contents("$dir/plain/config.php", "<?php\n\$out = ['turn_model' => 'DailyTurns'];\nforeach (['mage'] as \$key) {}\n\$folder = 'elsewhere';\nreturn \$out;\n");
            $config = Rulesets::all($dir)['plain'] ?? null;
            $this->assertTrue($config !== null, 'the package is still offered');
            $this->assertSame('plain', $config['key'] ?? null, 'a loop over $key in the config does not rename the ruleset');
            $this->assertSame([], Rulesets::problems($dir));
        } finally {
            self::remove($dir);
        }
    }

    public function testEveryManifestProblemIsNamed(): void
    {
        $this->assertContains('key must be "plain"', implode('|', $this->problemsOf('plain', ['key' => 'other'])));
        $this->assertContains('name must be 1 to 64', implode('|', $this->problemsOf('plain', ['name' => ''])));
        $this->assertContains('tagline must be 1 to 200', implode('|', $this->problemsOf('plain', ['tagline' => null])));
        $this->assertContains('author must be', implode('|', $this->problemsOf('plain', ['author' => null])));
        $this->assertContains('version must look like 1.2.3', implode('|', $this->problemsOf('plain', ['version' => 'one'])));
        $this->assertContains('family must be one this engine has (empire', implode('|', $this->problemsOf('plain', ['family' => 'gladiators'])));
        $this->assertContains('engine must be a version range', implode('|', $this->problemsOf('plain', ['engine' => '>=0.1'])));
        $this->assertContains('it needs engine ^9.0, and this engine is ' . Version::VERSION,
            implode('|', $this->problemsOf('plain', ['engine' => '^9.0'])));
        $this->assertContains('src/PlainRuleset.php is missing', implode('|', $this->problemsOf('plain', ['class' => 'PlainRuleset'])));
        $this->assertContains('config.php is missing', implode('|', $this->problemsOf('plain', [], null)));
        $this->assertContains('engine tables', implode('|', $this->problemsOf('api')), 'api_tokens is an engine table');
        $this->assertContains('2 to 20 lower-case', implode('|', $this->problemsOf('Bad')));
    }

    public function testTheEngineRangeWorksLikeComposersCaret(): void
    {
        $this->assertTrue(EngineRange::fits('^0.1', '0.1.0'));
        $this->assertTrue(EngineRange::fits('^0.1', '0.1.7-dev'));
        $this->assertFalse(EngineRange::fits('^0.1', '0.2.0'), 'before 1.0 a minor release may break');
        $this->assertFalse(EngineRange::fits('^0.1.2', '0.1.1'));
        $this->assertTrue(EngineRange::fits('^1.2', '1.9.0'));
        $this->assertFalse(EngineRange::fits('^1.2', '1.1.9'));
        $this->assertFalse(EngineRange::fits('^1.2', '2.0.0'));
        $this->assertFalse(EngineRange::fits('1.2', '1.2.0'));
    }

    public function testAManifestMayNameSeveralEngineRanges(): void
    {
        $this->assertTrue(EngineRange::fits('^0.1 || ^0.2', '0.1.4'));
        $this->assertTrue(EngineRange::fits('^0.1 || ^0.2', '0.2.0-dev'), 'any one range is enough');
        $this->assertTrue(EngineRange::fits('^0.1||^0.2', '0.2.3'), 'spaces are optional');
        $this->assertFalse(EngineRange::fits('^0.1 || ^0.2', '0.3.0'));
        $this->assertTrue(EngineRange::fits('^0.9 || ^1.0', '1.4.0'));
        $this->assertSame(['^0.1', '^0.2'], EngineRange::ranges(' ^0.1 || ^0.2 '));
        foreach (['^0.1 ||', '|| ^0.1', '^0.1 | ^0.2', '^0.1 || >=0.2', '^0.1 or ^0.2', ''] as $bad) {
            $this->assertNull(EngineRange::ranges($bad), $bad);
            $this->assertFalse(EngineRange::fits($bad, '0.1.0'), $bad);
        }
        $this->assertNull(EngineRange::ranges(implode(' || ', array_fill(0, EngineRange::MAX_RANGES + 1, '^0.1'))));
        $dir = self::package('plain', ['engine' => '^0.1 || ^' . preg_replace('/^(\d+\.\d+).*/', '$1', Version::VERSION)]);
        try {
            $this->assertSame([], Rulesets::problems($dir));
            $this->assertTrue(isset(Rulesets::all($dir)['plain']), 'a package with several ranges is offered');
        } finally {
            self::remove($dir);
        }
        $this->assertContains('joined by ||', implode('|', $this->problemsOf('plain', ['engine' => '^0.1 || x'])));
        $this->assertContains('it needs engine ^8.0 || ^9.0, and this engine is ' . Version::VERSION,
            implode('|', $this->problemsOf('plain', ['engine' => '^8.0 || ^9.0'])));
    }

    public function testAPackageTheEngineHasNeverHeardOfIsOfferedWhenItsRangeFits(): void
    {
        $dir = self::package('homebrew', ['name' => 'Homebrew Realm'], ['turn_model' => 'DailyTurns']);
        try {
            [$ok, $why] = Rulesets::offered($dir);
            $this->assertSame(['homebrew'], array_keys($ok), 'no list of approved rulesets stands in its way');
            $this->assertSame([], $why);
            $this->assertSame(['homebrew'], array_keys(Rulesets::switchable($dir)['empire']));

            // what is in the folder is the package's own business: changing a file does not make the engine refuse it
            file_put_contents("$dir/homebrew/config.php", "<?php return ['turn_model' => 'WorldCalendar'];\n");
            file_put_contents("$dir/homebrew/notes.txt", "mine\n");
            Rulesets::forget();
            $this->assertSame(['homebrew'], array_keys(Rulesets::offered($dir)[0]));
        } finally {
            self::remove($dir);
        }
    }

    public function testAPackageWhoseEngineRangeDoesNotFitIsRefusedWithItsReason(): void
    {
        $dir = self::package('homebrew', ['engine' => '^9.0']);
        try {
            [$ok, $why] = Rulesets::offered($dir);
            $this->assertSame([], $ok);
            $this->assertContains('it needs engine ^9.0, and this engine is ' . Version::VERSION, implode('|', $why['homebrew']));
            $this->assertFalse(isset(Rulesets::switchable($dir)['empire']['homebrew']), 'a package that does not fit is not a switch target');
        } finally {
            self::remove($dir);
        }
    }

    public function testNoRulesetKeyCanNameAnEngineTable(): void
    {
        $tables = [];
        foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*/*.sql') ?: [] as $file) {
            preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)/', (string)file_get_contents($file), $m);
            foreach ($m[1] as $table) {
                $tables[] = explode('_', $table)[0];
            }
        }
        $this->assertTrue(count($tables) > 20);
        foreach (array_unique([...$tables, 'mod', 'schema', 'saga']) as $word) {
            $this->assertTrue(in_array($word, Rulesets::RESERVED, true), "$word is reserved");
        }
    }

    public function testAPackageBringsItsWordingAndItsClass(): void
    {
        $lang = new Lang('hearthvale');
        $this->assertSame('Silver', $lang->name('gold', 'resource'));
        $this->assertSame('Work the fields', $lang->name('farm', 'action'));
        $this->assertSame('Farmstead', $lang->name('farm', 'building'));
        $this->assertSame('Hearthvale', Rulesets::load('hearthvale')['name']);

        $class = 'Glade' . bin2hex(random_bytes(3));
        $dir = self::package('glade', ['class' => $class], array_diff_key(require dirname(__DIR__) . '/rulesets/test.php',
            ['key' => 1, 'name' => 1, 'family' => 1]), ["src/$class.php" => "<?php\nnamespace RealmForge\\Rulesets\\Glade;\n"
            . "final class $class extends \\RealmForge\\Rulesets\\ConfigRuleset\n{\n    public function name(): string { return 'Own class'; }\n}\n"]);
        try {
            $ruleset = EmpireFamily::ruleset('glade', $dir);
            $this->assertSame("RealmForge\\Rulesets\\Glade\\$class", $ruleset::class);
            $this->assertSame('Own class', $ruleset->name());
            $this->assertSame('glade', $ruleset->key());
        } finally {
            self::remove($dir);
        }
    }

    public function testTheDemoRulesetIsAWholeGame(): void
    {
        $this->assertSame(['brackenmoor', 'emberwake', 'hearthvale', 'reedmere'], array_keys(Rulesets::offered()[0]), 'the engine ships one demo for each of its families');
        $demo = EmpireFamily::ruleset('hearthvale');
        $this->assertSame('Hearthvale', $demo->name());
        $this->assertTrue($demo->units() !== [] && $demo->ops() !== [] && $demo->treaties() !== []);
        $this->assertNull(Rulesets::path('test'), 'the test ruleset is no package');
    }
}
