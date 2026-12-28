<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Version;

/**
 * The modules in modules/<name>/ (docs/MODULES.md): reading and checking their manifests, installing, switching them on
 * and off, removing them, their settings and players' preferences, and loading the switched-on ones into a game. Whether a
 * module suits this server is the module's own say: its manifest names the engine it runs on, the module API it needs, its families and its rulesets.
 *
 * The manifest's `engine` range (the same caret ranges as a ruleset's, EngineRange) says which engine versions the module runs on,
 * and `api` which module API it uses; both must fit.
 *
 * A module's migrations (modules/<name>/migrations/*.sql) may only create, change and fill its own tables, named
 * mod_<name>_...; they are recorded in schema_migrations as module/<name>/<file>.
 */
final class Modules
{
    /**
     * The module API this core offers; a manifest's "api" must be between 1 and this. Version 1 modules still load and see
     * what they always saw; version 2 adds the host (ModuleHost, Play) and the points Hooks::SINCE lists.
     */
    public const API = 2;
    /** Where a module's pictures are served: /module/assets/{module}/{file} (assetPath()). */
    public const ASSET_ROUTE = '/module/assets/';
    public const NAME_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/';
    private const VERSION_PATTERN = '/^\d{1,4}\.\d{1,4}\.\d{1,4}(-[0-9A-Za-z.-]{1,32})?$/';

    private string $dir;
    /** The game boot() last loaded modules into: offReason() asks it whether the ruleset has an entry for a module. */
    private ?FamilyGame $game = null;

    /**
     * @param array<string,mixed> $config the server settings (modules.dir)
     */
    public function __construct(
        private Database $db,
        private Clock $clock,
        array $config,
        private string $family,
        private string $ruleset,
    ) {
        $root = dirname(__DIR__, 2);
        $dir = (string)($config['modules']['dir'] ?? '');
        $this->dir = rtrim($dir === '' ? "$root/modules" : $dir, '/\\');
    }

    // ------------------------------------------------------------------ reading

    /**
     * Every module folder, with its manifest (null when it cannot be read), its problems, and whether it is
     * installed, switched on (`enabled`, as the admin set it) and running (`active`: switched on and not off for this
     * server). `off_reason` says in plain words why a module that works elsewhere is off here (offReason()), or is null.
     * `warnings` say what is wrong with its pictures (a missing file, a limit passed: ModuleImages::warnings()); they do not
     * stop it. `details` is the manifest as written when it can be read, even with problems (the admin page lists a broken
     * module by its title and author), `installed_at` is when it was installed (a Unix time), and `family_support` and
     * `engine_support` say whether the module supports this server's family and this core's module API, with the reason
     * in words (support()). `fit` lists, in words, every way the module does not fit the running game (misfits()); it is
     * empty when the module fits.
     * @return list<array{name:string, manifest:?array<string,mixed>, details:?array<string,mixed>, problems:list<string>,
     *     installed:?string, installed_at:?int, enabled:bool, active:bool, off_reason:?string,
     *     warnings:list<string>, family_support:array{ok:bool, note:string}, engine_support:array{ok:bool, note:string},
     *     fit:list<string>}>
     */
    public function available(): array
    {
        $installed = $this->installed();
        $at = $this->installedAt();
        $out = [];
        foreach (is_dir($this->dir) ? (scandir($this->dir) ?: []) : [] as $name) {
            if ($name[0] === '.' || !is_dir("$this->dir/$name")) {
                continue;
            }
            [$details, $problems] = $this->inspect($name);
            $manifest = $details !== null && $problems === [] ? $details : null;
            $off = $this->offReason($name);
            $enabled = $installed[$name]['enabled'] ?? false;
            [$family, $engine] = $this->support($details);
            $out[] = ['name' => $name, 'manifest' => $manifest, 'details' => $details, 'problems' => $problems,
                'installed' => $installed[$name]['version'] ?? null, 'installed_at' => $at[$name] ?? null, 'enabled' => $enabled,
                'active' => $enabled && $off === null && $manifest !== null && $manifest['version'] === $installed[$name]['version'],
                'off_reason' => $off,
                'warnings' => $manifest === null ? [] : ModuleImages::warnings("$this->dir/$name", $manifest['images'] ?? null),
                'family_support' => $family, 'engine_support' => $engine, 'fit' => $this->misfits($name, $details)];
        }
        return $out;
    }

    /**
     * Every way a module does not fit the running game, in words, for the Modules page, which hides a module that does not
     * fit (docs/CORE_SPEC.md, "Modules page"): it is not for this server's family ("Needs the saga family"), it needs a newer
     * module API than this engine offers ("Needs engine module API 3"), or it is off for the running ruleset ("Off for this
     * ruleset: works with baronies, shires", or that the ruleset gives it no entry under modules). All that apply are listed,
     * in that order. A manifest that cannot be read, or whose lists are not valid, says nothing here: its problems say what
     * is wrong.
     * @param ?array<string,mixed> $m the manifest as written
     * @return list<string>
     */
    public function misfits(string $name, ?array $m): array
    {
        if ($m === null) {
            return [];
        }
        $list = static fn(mixed $v): ?array => is_array($v) && $v !== [] && array_is_list($v) && array_filter($v, 'is_string') === $v ? $v : null;
        $out = [];
        $families = $list($m['families'] ?? null);
        if ($families !== null && !in_array('*', $families, true) && !in_array($this->family, $families, true)) {
            $out[] = 'Needs the ' . implode(' or ', $families) . ' family';
        }
        if (is_int($m['api'] ?? null) && $m['api'] > self::API) {
            $out[] = 'Needs engine module API ' . $m['api'];
        }
        $rulesets = $list($m['rulesets'] ?? null);
        $rulesets = $rulesets === null ? null : array_map(Rulesets::canonical(...), $rulesets);
        if ($rulesets !== null && !in_array('*', $rulesets, true) && !in_array($this->ruleset, $rulesets, true)) {
            $out[] = ModuleList::OFF_LABEL . ': works with ' . implode(', ', $rulesets);
        } elseif ($rulesets !== null && ($m['needs_ruleset_entry'] ?? false) === true && $this->game !== null
            && $this->game->moduleLimits($name) === null) {
            $out[] = ModuleList::OFF_LABEL . ': this ruleset gives it no entry under modules';
        }
        return $out;
    }

    /**
     * When each installed module was installed (a Unix time), by name; none before the modules table exists.
     * @return array<string,int>
     */
    public function installedAt(): array
    {
        try {
            $rows = $this->db->fetchAll('SELECT name, installed_at FROM modules');
        } catch (\PDOException) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string)$r['name']] = (int)$r['installed_at'];
        }
        return $out;
    }

    /**
     * Whether a module supports this server's family and this engine (its module API and its `engine` range), each with the reason
     * in plain words. A manifest that cannot be read, or has a wrong `families`, `api` or `engine`, does not support them.
     * @param ?array<string,mixed> $m the manifest as written
     * @return array{0:array{ok:bool, note:string}, 1:array{ok:bool, note:string}} the family, then the engine
     */
    private function support(?array $m): array
    {
        $families = $m['families'] ?? null;
        if (!is_array($families) || $families === [] || !array_is_list($families) || array_filter($families, 'is_string') !== $families) {
            $family = ['ok' => false, 'note' => $m === null ? 'module.json cannot be read' : 'its families list is not valid'];
        } elseif (in_array('*', $families, true)) {
            $family = ['ok' => true, 'note' => 'all families'];
        } elseif (in_array($this->family, $families, true)) {
            $family = ['ok' => true, 'note' => "the $this->family family"];
        } else {
            $family = ['ok' => false, 'note' => 'it is for ' . implode(', ', $families) . ", and this server runs $this->family"];
        }
        $api = $m['api'] ?? null;
        if (!is_int($api) || $api < 1) {
            $engine = ['ok' => false, 'note' => $m === null ? 'module.json cannot be read' : 'it names no valid module API version'];
        } elseif ($api > self::API) {
            $engine = ['ok' => false, 'note' => "it needs module API $api, and this engine offers up to " . self::API];
        } elseif (!is_array($m) || !array_key_exists('engine', $m)) {
            $engine = ['ok' => false, 'note' => 'it names no engine range'];
        } elseif (($why = EngineRange::problem($m['engine'])) !== null) {
            $engine = ['ok' => false, 'note' => $why];
        } else {
            $engine = ['ok' => true, 'note' => "module API $api; this engine offers up to " . self::API];
        }
        return [$family, $engine];
    }

    /**
     * The installed modules; none before the modules table exists.
     * @return array<string,array{version:string, enabled:bool}>
     */
    public function installed(): array
    {
        try {
            $rows = $this->db->fetchAll('SELECT name, version, enabled FROM modules ORDER BY name');
        } catch (\PDOException) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string)$r['name']] = ['version' => (string)$r['version'], 'enabled' => (int)$r['enabled'] === 1];
        }
        return $out;
    }

    /**
     * A module's manifest, checked, and what is wrong with it or with running it on this server.
     * @return array{0:?array<string,mixed>, 1:list<string>}
     */
    public function manifest(string $name): array
    {
        [$m, $problems] = $this->inspect($name);
        return [$m !== null && $problems === [] ? $m : null, $problems];
    }

    /**
     * Why a module that is fine in itself is off for this server, in plain words, or null: its manifest does not list this
     * server's family or ruleset, or it has "needs_ruleset_entry" and the running ruleset has no entry for it under
     * `modules` (an empty entry counts). A module with a broken manifest has problems instead, and the entry is known only
     * once boot() has been given the game. The module's switch stays as the admin set it, so the module runs again by
     * itself on a ruleset that supports it.
     */
    public function offReason(string $name): ?string
    {
        [$m, , $broken, $unsupported] = $this->inspect($name);
        if ($m === null || $broken !== []) {
            return null;
        }
        if ($unsupported !== []) {
            return implode('; ', $unsupported);
        }
        if (($m['needs_ruleset_entry'] ?? false) === true && $this->game !== null && $this->game->moduleLimits($name) === null) {
            return 'this ruleset gives it no entry under modules';
        }
        return null;
    }

    /**
     * Read and check a manifest.
     * @return array{0:?array<string,mixed>, 1:list<string>, 2:list<string>, 3:list<string>} the manifest as written (null
     *     when there is none), every problem, the problems that are not about the family or ruleset, and the reasons (in
     *     plain words) that it does not support this server's family or ruleset
     */
    private function inspect(string $name): array
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            $problems = ['the folder name must be 2 to 32 lower-case letters, digits or _, starting with a letter'];
            return [null, $problems, $problems, []];
        }
        $file = "$this->dir/$name/module.json";
        $m = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!is_array($m)) {
            $problems = ['module.json is missing or is not a JSON object'];
            return [null, $problems, $problems, []];
        }
        $problems = [];
        $support = [];
        $unsupported = [];
        $text = static fn(string $k, int $max): bool => is_string($m[$k] ?? null) && $m[$k] !== '' && mb_strlen($m[$k]) <= $max;
        if (($m['name'] ?? null) !== $name) {
            $problems[] = "name must be \"$name\", the folder's name";
        }
        foreach (['title' => 64, 'author' => 100, 'license' => 64] as $k => $max) {
            if (!$text($k, $max)) {
                $problems[] = "$k must be 1 to $max characters";
            }
        }
        foreach (['description' => 300, 'category' => 32] as $k => $max) {
            if (array_key_exists($k, $m) && !$text($k, $max)) {
                $problems[] = "$k, when given, must be 1 to $max characters";
            }
        }
        if (!is_string($m['version'] ?? null) || preg_match(self::VERSION_PATTERN, $m['version']) !== 1) {
            $problems[] = 'version must look like 1.2.3';
        }
        if (!is_int($m['api'] ?? null) || $m['api'] < 1 || $m['api'] > self::API) {
            $problems[] = 'api must be a module API version from 1 to ' . self::API;
        }
        if (!array_key_exists('engine', $m)) {
            $problems[] = 'module.json has no engine range, such as "engine": "^' . preg_replace('/^(\d+\.\d+).*/', '$1', Version::VERSION) . '"';
        } elseif (($engine = EngineRange::problem($m['engine'])) !== null) {
            $problems[] = $engine;
        }
        if (!is_string($m['class'] ?? null) || preg_match('/^[A-Z][A-Za-z0-9]{0,63}$/', $m['class']) !== 1) {
            $problems[] = 'class must name the module\'s class';
        } elseif (!is_file("$this->dir/$name/{$m['class']}.php")) {
            $problems[] = "{$m['class']}.php is missing";
        }
        foreach (['families' => $this->family, 'rulesets' => $this->ruleset] as $k => $here) {
            $list = $m[$k] ?? null;
            if (!is_array($list) || $list === [] || !array_is_list($list) || array_filter($list, 'is_string') !== $list) {
                $problems[] = "$k must be a list of names, or [\"*\"] for all";
            } elseif (!in_array('*', $list, true) && !in_array($here, $k === 'rulesets' ? array_map(Rulesets::canonical(...), $list) : $list, true)) {
                $of = $k === 'families' ? "family ($here)" : "ruleset ($here)";
                $problems[] = $support[] = "it does not support this server's $of";
                $unsupported[] = "it does not support this $of";
            }
        }
        if (array_key_exists('needs_ruleset_entry', $m)) {
            if (!is_bool($m['needs_ruleset_entry'])) {
                $problems[] = 'needs_ruleset_entry must be true or false';
            } elseif ($m['needs_ruleset_entry'] && (!is_int($m['api'] ?? null) || $m['api'] < 2)) {
                $problems[] = 'needs_ruleset_entry needs "api": 2, because the ruleset\'s modules section came in module API 2';
            }
        }
        $problems = [...$problems, ...$this->hookProblems($m['hooks'] ?? [], is_int($m['api'] ?? null) ? $m['api'] : 1),
            ...ModuleImages::problems($m['images'] ?? null, is_int($m['api'] ?? null) ? $m['api'] : 1, array_key_exists('images', $m)),
            ...self::fieldProblems($m, 'settings'),
            ...self::fieldProblems($m, 'preferences')];
        return [$m, $problems, array_values(array_diff($problems, $support)), $unsupported];
    }

    // ------------------------------------------------------------------ installing

    /**
     * Install a module, or upgrade an installed one to the version in its folder: check it, apply its new
     * migrations, and record it. A new install starts switched off.
     * @throws ModuleError
     */
    public function install(string $name): string
    {
        [$manifest, $problems] = $this->manifest($name);
        if ($manifest === null) {
            throw new ModuleError("$name cannot be installed: " . implode('; ', $problems) . '.');
        }
        $version = (string)$manifest['version'];
        $this->migrate($name);
        $this->db->execute(
            'INSERT INTO modules (name, version, enabled, installed_at) VALUES (:n, :v, 0, :now)
             ON DUPLICATE KEY UPDATE version = :v2',
            ['n' => $name, 'v' => $version, 'now' => $this->clock->now(), 'v2' => $version]
        );
        return $version;
    }

    /** @throws ModuleError */
    public function enable(string $name): void
    {
        $installed = $this->installed()[$name] ?? throw new ModuleError("$name is not installed.");
        [$manifest, $problems] = $this->manifest($name);
        if ($manifest === null) {
            throw new ModuleError("$name cannot be switched on: " . implode('; ', $problems) . '.');
        }
        if ($manifest['version'] !== $installed['version']) {
            throw new ModuleError("$name's files are version {$manifest['version']} but {$installed['version']} is installed. Install it again to upgrade.");
        }
        $this->db->execute('UPDATE modules SET enabled = 1 WHERE name = :n', ['n' => $name]);
    }

    public function disable(string $name): void
    {
        $this->db->execute('UPDATE modules SET enabled = 0 WHERE name = :n', ['n' => $name]);
    }

    /**
     * Remove a module: its record, settings and preferences go. With $keepData its tables and the state it kept through
     * the host (module_state) stay, and installing it again finds them; otherwise both are dropped.
     */
    public function uninstall(string $name, bool $keepData): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return;
        }
        $this->db->execute('DELETE FROM modules WHERE name = :n', ['n' => $name]);
        if ($keepData) {
            return;
        }
        ModuleState::purgeModule($this->db, $name);
        $tables = $this->db->fetchAll(
            "SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE :p",
            ['p' => 'mod\\_' . str_replace('_', '\\_', $name) . '\\_%']
        );
        $pdo = $this->db->connection();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $t) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string)$t['t']) . '`');
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
        $this->db->execute('DELETE FROM schema_migrations WHERE name LIKE :p',
            ['p' => 'module/' . str_replace('_', '\\_', $name) . '/%']);
    }

    // ------------------------------------------------------------------ pictures

    /**
     * The path of a picture in a module's `assets/` folder, or null unless the module may serve it: a valid image file name
     * that is in the folder (AssetFiles::path()), and a module that is installed, switched on, whose files are the installed
     * version's and not off for this server (offReason()). Only images are served; a module has no stylesheet route.
     */
    public function assetPath(string $name, string $file): ?string
    {
        $row = $this->installed()[$name] ?? null;
        if ($row === null || !$row['enabled'] || !AssetFiles::isImage($file)) {
            return null;
        }
        [$manifest] = $this->manifest($name);
        if ($manifest === null || $manifest['version'] !== $row['version'] || $this->offReason($name) !== null) {
            return null;
        }
        return AssetFiles::path("$this->dir/$name", $file);
    }

    /** The URL of a picture with its content version (/module/assets/chronicle/banner.webp?v=...), or null when assetPath() has none. */
    public function assetUrl(string $name, string $file): ?string
    {
        return $this->assetPath($name, $file) === null ? null : AssetFiles::url(self::ASSET_ROUTE . $name . '/', "$this->dir/$name", $file);
    }

    /** A module's pictures (its manifest's `images`), as tags; none for a module with no readable manifest. */
    public function images(string $name): ModuleImages
    {
        [$manifest] = $this->manifest($name);
        return $manifest === null ? ModuleImages::none()
            : new ModuleImages($name, ModuleImages::normalize($manifest['images'] ?? null), $this, (string)$manifest['title']);
    }

    // ------------------------------------------------------------------ settings and preferences

    /** A module's settings: stored values over the manifest's defaults. @return array<string,bool|int|string> */
    public function settings(string $name): array
    {
        return $this->values($name, 'settings', 'SELECT name, value FROM module_settings WHERE module = :m', ['m' => $name]);
    }

    /**
     * Store a module's settings from a form; nothing is stored unless every value is good.
     * @param array<string,mixed> $input @return array<string,string> problems by setting
     */
    public function saveSettings(string $name, array $input): array
    {
        return $this->save($name, 'settings', $input, function (Database $db, string $key, string $json) use ($name): void {
            $db->execute('INSERT INTO module_settings (module, name, value) VALUES (:m, :k, :v) ON DUPLICATE KEY UPDATE value = :v2',
                ['m' => $name, 'k' => $key, 'v' => $json, 'v2' => $json]);
        });
    }

    /** A player's preferences for a module, over the manifest's defaults. @return array<string,bool|int|string> */
    public function preferences(string $name, int $userId): array
    {
        return $this->values($name, 'preferences', 'SELECT name, value FROM module_preferences WHERE module = :m AND user_id = :u',
            ['m' => $name, 'u' => $userId]);
    }

    /** @param array<string,mixed> $input @return array<string,string> problems by preference */
    public function savePreferences(string $name, int $userId, array $input): array
    {
        return $this->save($name, 'preferences', $input, function (Database $db, string $key, string $json) use ($name, $userId): void {
            $db->execute('INSERT INTO module_preferences (module, user_id, name, value) VALUES (:m, :u, :k, :v)
                          ON DUPLICATE KEY UPDATE value = :v2',
                ['m' => $name, 'u' => $userId, 'k' => $key, 'v' => $json, 'v2' => $json]);
        });
    }

    // ------------------------------------------------------------------ loading

    /**
     * Load every switched-on module into the game: build its class and add its hook handlers. A module that is off for
     * this server (offReason(): it does not support the family or ruleset, or it needs a ruleset entry and has none) is
     * left out quietly and stays switched on in the database. A module whose files no longer load is logged and left out.
     * @return array<string,Module> the loaded modules by name
     */
    public function boot(FamilyGame $game): array
    {
        $this->game = $game;
        $loaded = [];
        foreach ($this->installed() as $name => $row) {
            if (!$row['enabled'] || $this->offReason($name) !== null) {
                continue;
            }
            try {
                $loaded[$name] = $this->load($name, $row['version'], $game);
            } catch (\Throwable $e) {
                error_log("RealmForge: module $name is not loaded: " . $e->getMessage());
            }
        }
        return $loaded;
    }

    /**
     * Add the loaded modules' pages, each under /m/<name>/.
     * @param array<string,Module> $loaded
     */
    public function routes(array $loaded, Router $router, Web $web): void
    {
        foreach ($loaded as $name => $module) {
            $views = dirname((string)(new \ReflectionClass($module))->getFileName()) . '/views';
            // the module's templates get its own pictures as $modImg (View::withModuleImages()); $img stays the ruleset's
            $module->routes(new ModuleRoutes($router, $name), new Web($web->view->withDir($views)->withModuleImages($this->images($name)),
                $web->csrf, $web->session, $web->lang, $web->players, $web->config));
        }
    }

    // ------------------------------------------------------------------ helpers

    private function load(string $name, string $version, FamilyGame $game): Module
    {
        [$manifest, $problems] = $this->manifest($name);
        if ($manifest === null) {
            throw new ModuleError(implode('; ', $problems));
        }
        if ($manifest['version'] !== $version) {
            throw new ModuleError("its files are version {$manifest['version']}, but $version is installed");
        }
        foreach ($manifest['hooks'] ?? [] as $h) {
            if (!isset($game->hooks()->points()[$h['hook']])) {
                throw new ModuleError("this game has no hook point {$h['hook']}");
            }
        }
        require_once "$this->dir/$name/{$manifest['class']}.php";
        $class = 'RealmForge\\Modules\\' . str_replace('_', '', ucwords($name, '_')) . '\\' . $manifest['class'];
        if (!is_a($class, Module::class, true)) {
            throw new ModuleError("$class is not a Module");
        }
        $module = new $class(new ModuleContext($name, $manifest, $this->db, $this->clock, $game, $this));
        foreach ($manifest['hooks'] ?? [] as $h) {
            $handler = [$module, $h['method']];
            if (!is_callable($handler)) {
                throw new ModuleError("$class has no public method {$h['method']}");
            }
            $game->hooks()->add($h['hook'], $handler, (int)($h['priority'] ?? 10), $name);
        }
        return $module;
    }

    /** Apply the module's migrations not yet applied, each checked first. @throws ModuleError */
    private function migrate(string $name): void
    {
        $files = glob("$this->dir/$name/migrations/*.sql") ?: [];
        sort($files);
        foreach ($files as $file) {
            $key = "module/$name/" . basename($file, '.sql');
            if ($this->db->fetchValue('SELECT 1 FROM schema_migrations WHERE name = :n', ['n' => $key]) !== null) {
                continue;
            }
            $statements = \RealmForge\Services\Migrator::statements((string)file_get_contents($file));
            foreach ($statements as $sql) {
                $problem = self::statementProblem($name, $sql);
                if ($problem !== null) {
                    throw new ModuleError(basename($file) . ": $problem");
                }
            }
            foreach ($statements as $sql) {
                $this->db->connection()->exec($sql);
            }
            $this->db->execute('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (:n, :c, UTC_TIMESTAMP())',
                ['n' => $key, 'c' => (string)sha1_file($file)]);
        }
    }

    /** Why a module's migration statement is not allowed, or null: it may only touch the module's own tables. */
    public static function statementProblem(string $name, string $sql): ?string
    {
        $prefix = "mod_{$name}_";
        $ok = preg_match('/^\s*(CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|'
            . 'CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?\w+`?\s+ON|INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?(\w+)`?\s*(.?)/is', $sql, $m);
        if ($ok !== 1) {
            return 'a module migration may only create, change, fill or drop its own tables';
        }
        if (!str_starts_with(strtolower($m[2]), $prefix) || $m[3] === ',') {
            return "it touches {$m[2]}, but a module's tables are named {$prefix}...";
        }
        if (preg_match('/^\s*ALTER\b/i', $sql) === 1 && preg_match('/\bRENAME\b/i', $sql) === 1) {
            return 'a module migration may not rename tables';
        }
        return null;
    }

    /** @return list<string> */
    private function hookProblems(mixed $hooks, int $api): array
    {
        if (!is_array($hooks) || !array_is_list($hooks)) {
            return ['hooks must be a list of {"hook", "method", "priority"}'];
        }
        $problems = [];
        foreach ($hooks as $i => $h) {
            if (!is_array($h) || !is_string($h['hook'] ?? null) || preg_match('/^[a-z_]+\.[a-z_]+$/', $h['hook']) !== 1
                || !is_string($h['method'] ?? null) || preg_match('/^[a-z][A-Za-z0-9]{0,63}$/', $h['method']) !== 1
                || (isset($h['priority']) && !is_int($h['priority']))) {
                $problems[] = "hooks[$i] needs a hook point, a method name and maybe a whole-number priority";
            } elseif (Hooks::since($h['hook']) > $api) {
                $since = Hooks::since($h['hook']);
                $problems[] = "hooks[$i]: {$h['hook']} came in module API $since, so the module must say \"api\": $since to use it";
            }
        }
        return $problems;
    }

    /** @param array<string,mixed> $m @return list<string> */
    private static function fieldProblems(array $m, string $section): array
    {
        $fields = $m[$section] ?? [];
        if (!is_array($fields) || ($fields !== [] && array_is_list($fields))) {
            return ["$section must be an object of fields"];
        }
        $api = is_int($m['api'] ?? null) ? $m['api'] : 1;
        $problems = [];
        foreach ($fields as $key => $f) {
            $problem = self::fieldProblem("$section.$key", (string)$key, $f, $api);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }
        return $problems;
    }

    /** What is wrong with one declared field ($where names it), or null. */
    private static function fieldProblem(string $where, string $key, mixed $f, int $api): ?string
    {
        $type = is_array($f) ? ($f['type'] ?? null) : null;
        $generic = "$where needs a type (bool, int, string or choice), a label and a default that fits";
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1 || !in_array($type, Field::TYPES, true)
            || !is_string($f['label'] ?? null)) {
            return $generic;
        }
        if ($type !== 'choice') {
            $max = (int)($f['max'] ?? ($type === 'int' ? PHP_INT_MAX : 255));
            if (array_key_exists('options', $f)) {
                return "$where has options, which only a choice has";
            }
            return Field::fits($type, (int)($f['min'] ?? 0), $max, $f['default'] ?? null) ? null : $generic;
        }
        if ($api < 2) {
            return "$where is a choice, which came in module API 2, so the module must say \"api\": 2 to use it";
        }
        $problem = Field::optionsProblem($f['options'] ?? null);
        if ($problem !== null) {
            return "$where: $problem";
        }
        return Field::fits('choice', 0, 0, $f['default'] ?? null, $f['options'])
            ? null : "$where: the default must be the key of one of the options";
    }

    /** @return array<string,array{0:string, 1:int, 2:int, 3:mixed, 4:array<string,string>}> key => [type, min, max, default, options] */
    private function fields(string $name, string $section): array
    {
        [$manifest] = $this->manifest($name);
        $out = [];
        foreach ((array)($manifest[$section] ?? []) as $key => $f) {
            $out[$key] = [(string)$f['type'], (int)($f['min'] ?? 0), (int)($f['max'] ?? ($f['type'] === 'int' ? PHP_INT_MAX : 255)),
                $f['default'], (array)($f['options'] ?? [])];
        }
        return $out;
    }

    /** @return array<string,bool|int|string> */
    private function values(string $name, string $section, string $sql, array $params): array
    {
        $fields = $this->fields($name, $section);
        $values = array_map(static fn(array $f): mixed => $f[3], $fields);
        try {
            foreach ($this->db->fetchAll($sql, $params) as $r) {
                $key = (string)$r['name'];
                $value = json_decode((string)$r['value'], true);
                if (isset($fields[$key]) && Field::fits($fields[$key][0], $fields[$key][1], $fields[$key][2], $value, $fields[$key][4])) {
                    $values[$key] = $value;
                }
            }
        } catch (\PDOException) {
            // before the modules migration: the defaults
        }
        return $values;
    }

    /** @param array<string,mixed> $input @return array<string,string> */
    private function save(string $name, string $section, array $input, callable $store): array
    {
        if (!isset($this->installed()[$name])) {
            return ['' => "$name is not installed"];
        }
        $values = [];
        $problems = [];
        foreach ($this->fields($name, $section) as $key => [$type, $min, $max, , $options]) {
            [$value, $problem] = Field::parse($type, $min, $max, $input[$key] ?? null, $options);
            if ($problem !== null) {
                $problems[$key] = $problem;
            } else {
                $values[$key] = $value;
            }
        }
        if ($problems === []) {
            $this->db->transaction(function (Database $db) use ($values, $store): void {
                foreach ($values as $key => $value) {
                    $store($db, $key, (string)json_encode($value));
                }
            });
        }
        return $problems;
    }
}
