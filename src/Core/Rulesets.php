<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Version;

/**
 * The ruleset add-ons in rulesets/<key>/ (docs/RULESETS.md). Each is a package: a ruleset.json manifest, a config.php
 * with the game's rules, and optionally lang/, views/, src/ and migrations/. A server runs exactly one, chosen at
 * install or switched in the admin panel (config game.ruleset). Its family turns the config into a running game
 * (GameFamily::start()).
 *
 * all() lists the packages whose manifest is sound, whose family this engine has and whose engine range takes this
 * version; problems() names what is wrong with the others. Whether a package's files are a tested version is a
 * separate check (fileProblems()), made where a server takes a ruleset on: the installer and the admin's switch.
 *
 * The made-up `test` ruleset (tests/rulesets/test.php) is no package and is never listed, but a test server may run it
 * by setting game.ruleset to "test" (or REALMFORGE_RULESET=test). The Orders family's `orderstest` is the same kind of thing.
 * The admin dashboard's family switch (switchable()) offers a family's test ruleset only while that family has no package.
 */
final class Rulesets
{
    /** Ruleset keys are short lowercase words; they also name the ruleset's folder and its tables' prefix. */
    public const KEY_PATTERN = '/^[a-z][a-z0-9]{1,19}$/';

    /**
     * Keys a ruleset may not take: the first word of an engine table (and mod_ for modules, schema_ for the migration
     * records), because a ruleset's tables are named <key>_... and the switch drops them all.
     */
    public const RESERVED = ['admin', 'aid', 'alliance', 'alliances', 'announcements', 'api', 'attacks', 'backup',
        'bank', 'computer', 'empire', 'empires', 'group', 'hall', 'land', 'map', 'maps', 'market', 'messages', 'military', 'mod', 'module',
        'modules', 'news', 'offer', 'ord', 'owner', 'player', 'privacy', 'raider', 'rate', 'round', 'rounds', 'scheduler',
        'schema', 'settings', 'spy', 'title', 'trade', 'treaties', 'treaty', 'tribute', 'users', 'wars', 'world'];

    /** The ruleset only tests and test servers run. */
    public const TEST = 'test';

    /** The Orders family's counterpart of it (tests/rulesets/orders.php), under the same rules. */
    public const TEST_ORDERS = 'orderstest';

    /** The family of a ruleset whose manifest does not name one. */
    public const DEFAULT_FAMILY = 'empire';

    /**
     * Each family's made-up test ruleset (family key => ruleset key). A family with no offered package of its own can still
     * be switched to through it, so an admin can watch the family run before a real game of it exists.
     */
    public const TEST_RULESETS = ['empire' => self::TEST, 'orders' => self::TEST_ORDERS];

    /**
     * Each family's engine demo, the ruleset a server starts with when it switches to the family (family key => ruleset key).
     * Orders has none yet (it runs on its test ruleset until its demo exists), so it is not listed.
     */
    public const FAMILY_DEMOS = ['empire' => 'hearthvale'];

    /**
     * Old key => current key. The Empire demo was called `demo` until 0.7.0, and a server may still say so where no migration
     * reaches it: the REALMFORGE_RULESET variable, `game.ruleset` in config/local.php, or a caller that passes the key itself.
     * canonical() turns such a key into today's, wherever one enters the engine. A package can never take an old key
     * (read() refuses it), so nothing shadows the game it stands for. This list is the only place the old name stays in code.
     */
    public const LEGACY_KEYS = ['demo' => 'hearthvale'];

    /** The current key for $key: an old key (LEGACY_KEYS) becomes its successor, any other key stays as it is. */
    public static function canonical(string $key): string
    {
        return self::LEGACY_KEYS[$key] ?? $key;
    }

    private const VERSION_PATTERN = '/^\d{1,4}\.\d{1,4}\.\d{1,4}(-[0-9A-Za-z.-]{1,32})?$/';
    private const RANGE_PATTERN = '/^\^(\d{1,4})\.(\d{1,4})(?:\.(\d{1,4}))?$/';
    /** The most ranges an engine setting may join with "||". */
    public const MAX_RANGES = 8;

    /** @var array<string,array<string,array{0:?array<string,mixed>,1:list<string>}>> root => folder => [config, problems] */
    private static array $cache = [];

    /** The folder holding the packages. */
    public static function root(?string $dir = null): string
    {
        return $dir ?? dirname(__DIR__, 2) . '/rulesets';
    }

    /** @return array<string,array<string,mixed>> key => config of every usable package, in key order */
    public static function all(?string $dir = null): array
    {
        $out = [];
        foreach (self::scan($dir) as $key => [$config, $problems]) {
            if ($config !== null && $problems === []) {
                $out[$key] = $config;
            }
        }
        return $out;
    }

    /** @return array<string,list<string>> folder => what is wrong, for every package that cannot be used */
    public static function problems(?string $dir = null): array
    {
        $out = [];
        foreach (self::scan($dir) as $key => [, $problems]) {
            if ($problems !== []) {
                $out[$key] = $problems;
            }
        }
        return $out;
    }

    public static function exists(string $key, ?string $dir = null): bool
    {
        $key = self::canonical($key);
        return preg_match(self::KEY_PATTERN, $key) === 1 && isset(self::all($dir)[$key]);
    }

    /**
     * The ruleset's config, with its manifest's identity (key, name, tagline, family, version, class) on top.
     * @return array<string,mixed>
     */
    public static function load(string $key, ?string $dir = null): array
    {
        $key = self::canonical($key);
        $all = self::all($dir);
        if (isset($all[$key])) {
            return $all[$key];
        }
        if ($dir === null && ($test = self::testConfig($key)) !== null) {
            return $test;
        }
        $why = self::problems($dir)[$key] ?? [];
        throw new \RuntimeException("Unknown ruleset: $key" . ($why === [] ? '' : ' (' . implode('; ', $why) . ')'));
    }

    /** The config of a made-up test ruleset (`test`, `orderstest`); null for any other key. @return ?array<string,mixed> */
    private static function testConfig(string $key): ?array
    {
        $tests = dirname(__DIR__, 2) . '/tests/rulesets';
        if ($key === self::TEST) {
            $data = require "$tests/test.php";
            return $data + ['key' => $key, 'name' => $key, 'family' => self::DEFAULT_FAMILY];
        }
        return $key === self::TEST_ORDERS ? require "$tests/orders.php" : null;
    }

    /** A ruleset's name, for labels such as a past round's; its key when this server no longer has that ruleset. */
    public static function name(string $key, ?string $dir = null): string
    {
        $key = self::canonical($key);
        try {
            return (string)self::load($key, $dir)['name'];
        } catch (\RuntimeException) {
            return $key;
        }
    }

    /** The key of the ruleset's family. */
    public static function family(string $key, ?string $dir = null): string
    {
        return (string)self::load($key, $dir)['family'];
    }

    /** The package's folder, or null for the test ruleset and unknown keys. */
    public static function path(string $key, ?string $dir = null): ?string
    {
        $key = self::canonical($key);
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return null;
        }
        $path = self::root($dir) . '/' . $key;
        return is_file("$path/ruleset.json") ? $path : null;
    }

    /** Forget what was read, after packages change on disk (tests, the switch). */
    public static function forget(): void
    {
        self::$cache = [];
    }

    /**
     * What a server may take on (the installer, the admin's switch): the usable packages whose files are a tested
     * version, and what is wrong with every other package.
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     * @return array{0:array<string,array<string,mixed>>,1:array<string,list<string>>}
     */
    public static function offered(bool $verify = true, ?array $tested = null, ?string $dir = null): array
    {
        $ok = [];
        $problems = self::problems($dir);
        foreach (self::all($dir) as $key => $config) {
            $files = self::fileProblems($key, $verify, $tested, $dir);
            if ($files === []) {
                $ok[$key] = $config;
            } else {
                $problems[$key] = $files;
            }
        }
        ksort($problems);
        return [$ok, $problems];
    }

    /**
     * What a server could switch to, family by family (the admin dashboard's switch): for every engine family, the rulesets the
     * Ruleset page would offer (offered()). A family with none offers its made-up test ruleset instead (TEST_RULESETS), marked
     * `test => true` so it can be labelled as one; a family that has a package never shows it.
     *
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     * @return array<string,array<string,array<string,mixed>>> family key => ruleset key => config
     */
    public static function switchable(bool $verify = true, ?array $tested = null, ?string $dir = null): array
    {
        $out = [];
        foreach (array_keys(GameFamilies::all()) as $family) {
            $out[(string)$family] = [];
        }
        foreach (self::offered($verify, $tested, $dir)[0] as $key => $config) {
            $out[(string)$config['family']][(string)$key] = $config;
        }
        foreach ($out as $family => $rulesets) {
            $test = self::TEST_RULESETS[$family] ?? null;
            if ($rulesets === [] && $test !== null && ($config = self::testConfig($test)) !== null) {
                $out[$family][$test] = $config + ['test' => true];
            }
        }
        return $out;
    }

    /**
     * The game a server starts with when it switches to a family: the family's demo (FAMILY_DEMOS) when it is offered, else
     * the family's made-up test ruleset (which switchable() offers only while the family has no package), else null: the
     * family has nothing to start with and cannot be switched to.
     *
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     * @return ?array<string,mixed> the ruleset's config (`test => true` for a test ruleset)
     */
    public static function starting(string $family, bool $verify = true, ?array $tested = null, ?string $dir = null): ?array
    {
        $games = self::switchable($verify, $tested, $dir)[$family] ?? [];
        $demo = self::FAMILY_DEMOS[$family] ?? null;
        if ($demo !== null && isset($games[$demo]) && empty($games[$demo]['test'])) {
            return $games[$demo];
        }
        foreach ($games as $game) {
            if (!empty($game['test'])) {
                return $game;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ tested versions

    /** @return array<string,array<string,array<string,string>>> key => version => file => SHA-256 (config/rulesets.php) */
    public static function tested(?string $file = null): array
    {
        $list = require $file ?? dirname(__DIR__, 2) . '/config/rulesets.php';
        return is_array($list) ? $list : [];
    }

    /**
     * What is wrong with a package's files against its tested version (none when they match, or when $verify is off).
     * The test ruleset is no package and has nothing to check.
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     * @return list<string>
     */
    public static function fileProblems(string $key, bool $verify = true, ?array $tested = null, ?string $dir = null): array
    {
        $key = self::canonical($key);
        $path = self::path($key, $dir);
        if (!$verify || $path === null) {
            return [];
        }
        $version = (string)(self::all($dir)[$key]['version'] ?? '');
        $expected = ($tested ?? self::tested())[$key][$version] ?? null;
        if ($expected === null) {
            return ["$key $version is not on the list of tested rulesets (config/rulesets.php)"];
        }
        $actual = Modules::hashes($path);
        $problems = [];
        foreach ($expected as $file => $sum) {
            if (!isset($actual[$file])) {
                $problems[] = "$file is missing";
            } elseif (!hash_equals($sum, $actual[$file])) {
                $problems[] = "$file has been changed";
            }
        }
        foreach (array_diff_key($actual, $expected) as $file => $_) {
            $problems[] = "$file is not part of the tested version";
        }
        return $problems;
    }

    /**
     * The ranges in a manifest's engine setting: one caret range (^MAJOR.MINOR or ^MAJOR.MINOR.PATCH, as in Composer) or
     * up to MAX_RANGES of them joined by "||", for a package tested on several engine versions. Null when it is malformed.
     *
     * @return list<string>|null
     */
    public static function engineRanges(string $engine): ?array
    {
        $ranges = array_map('trim', explode('||', $engine));
        if (count($ranges) > self::MAX_RANGES) {
            return null;
        }
        foreach ($ranges as $range) {
            if (preg_match(self::RANGE_PATTERN, $range) !== 1) {
                return null;
            }
        }
        return $ranges;
    }

    /** Does the engine setting take this engine version? With several ranges, any one of them is enough. */
    public static function engineFits(string $engine, string $version = Version::VERSION): bool
    {
        foreach (self::engineRanges($engine) ?? [] as $range) {
            if (self::rangeFits($range, $version)) {
                return true;
            }
        }
        return false;
    }

    /** Does one caret range take this engine version? Before 1.0 a minor release may break, so ^0.1 takes only 0.1.x. */
    private static function rangeFits(string $range, string $version): bool
    {
        if (preg_match(self::RANGE_PATTERN, $range, $r) !== 1
            || preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $v) !== 1) {
            return false;
        }
        [$major, $minor, $patch] = [(int)$r[1], (int)$r[2], (int)($r[3] ?? 0)];
        [$vMajor, $vMinor, $vPatch] = [(int)$v[1], (int)$v[2], (int)$v[3]];
        if ($vMajor !== $major) {
            return false;
        }
        if ($major === 0) {
            return $vMinor === $minor && $vPatch >= $patch;
        }
        return $vMinor > $minor || ($vMinor === $minor && $vPatch >= $patch);
    }

    // ------------------------------------------------------------------ reading packages

    /** @return array<string,array{0:?array<string,mixed>,1:list<string>}> folder => [config or null, problems] */
    private static function scan(?string $dir): array
    {
        $root = self::root($dir);
        if (isset(self::$cache[$root])) {
            return self::$cache[$root];
        }
        $out = [];
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $out[basename($folder)] = self::read(basename($folder), $folder);
        }
        ksort($out);
        return self::$cache[$root] = $out;
    }

    /** @return array{0:?array<string,mixed>,1:list<string>} the package's config, and what is wrong with it */
    private static function read(string $key, string $folder): array
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return [null, ['the folder name must be 2 to 20 lower-case letters or digits, starting with a letter']];
        }
        if (isset(self::LEGACY_KEYS[$key])) {
            return [null, ["$key is the old key of " . self::LEGACY_KEYS[$key] . ", which servers may still say, so a ruleset cannot use it"]];
        }
        if (in_array($key, self::RESERVED, true)) {
            return [null, ["$key is the name of engine tables, so a ruleset cannot use it"]];
        }
        $m = is_file("$folder/ruleset.json") ? json_decode((string)file_get_contents("$folder/ruleset.json"), true) : null;
        if (!is_array($m)) {
            return [null, ['ruleset.json is missing or is not a JSON object']];
        }
        $problems = [];
        $text = static fn(string $k, int $max): bool => is_string($m[$k] ?? null) && $m[$k] !== '' && mb_strlen($m[$k]) <= $max;
        if (($m['key'] ?? null) !== $key) {
            $problems[] = "key must be \"$key\", the folder's name";
        }
        foreach (['name' => 64, 'tagline' => 200, 'author' => 100, 'license' => 64] as $k => $max) {
            if (!$text($k, $max)) {
                $problems[] = "$k must be 1 to $max characters";
            }
        }
        if (!is_string($m['version'] ?? null) || preg_match(self::VERSION_PATTERN, $m['version']) !== 1) {
            $problems[] = 'version must look like 1.2.3';
        }
        $family = $m['family'] ?? self::DEFAULT_FAMILY;
        if (!is_string($family) || !isset(GameFamilies::all()[$family])) {
            $problems[] = 'family must be one this engine has (' . implode(', ', array_keys(GameFamilies::all())) . ')';
        }
        if (!is_string($m['engine'] ?? null) || self::engineRanges($m['engine']) === null) {
            $problems[] = 'engine must be a version range such as ^' . preg_replace('/^(\d+\.\d+).*/', '$1', Version::VERSION)
                . ', or up to ' . self::MAX_RANGES . ' of them joined by ||';
        } elseif (!self::engineFits($m['engine'])) {
            $problems[] = "it needs engine {$m['engine']}, and this engine is " . Version::VERSION;
        }
        if (isset($m['class']) && (!is_string($m['class']) || preg_match('/^[A-Z][A-Za-z0-9]{0,63}$/', $m['class']) !== 1)) {
            $problems[] = 'class must name a class in the package\'s src/ folder';
        } elseif (isset($m['class']) && !is_file("$folder/src/{$m['class']}.php")) {
            $problems[] = "src/{$m['class']}.php is missing";
        }
        // in a closure of its own, so a variable the config file sets (a loop over $key, say) cannot change this one
        $config = is_file("$folder/config.php") ? (static function (string $file): mixed { return require $file; })("$folder/config.php") : null;
        if (!is_array($config)) {
            $problems[] = 'config.php is missing or does not return an array';
        } else {
            foreach (Themes::files($config) as $file) {
                if (!RulesetAssets::validName($file)) {
                    $problems[] = "the theme file name \"$file\" is not usable (letters, digits, dots, dashes and underscores, one of "
                        . implode(', ', array_keys(RulesetAssets::TYPES)) . ')';
                } elseif (!is_file("$folder/assets/$file")) {
                    $problems[] = "assets/$file is missing (a theme uses it)";
                }
            }
        }
        if ($problems !== []) {
            return [null, $problems];
        }
        $identity = ['key' => $key, 'name' => $m['name'], 'family' => $family, 'version' => $m['version'],
            'tagline' => $m['tagline'], 'class' => $m['class'] ?? null];
        return [array_merge($config, $identity), []];
    }
}
