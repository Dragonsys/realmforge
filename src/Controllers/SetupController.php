<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\Csrf;
use RealmForge\Core\Database;
use RealmForge\Core\LocalConfig;
use RealmForge\Core\Rulesets;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Services\Migrator;

/**
 * The web installer (docs/CORE_SPEC.md#web-installer), served from its own folder, public/setup/, so it can go once
 * the game is installed.
 *
 * It asks for the database (unless DB_* environment variables give it), the ruleset and the admin password; checks
 * the server and that the database is empty; applies the migrations; saves the settings with a new cron key in
 * config/local.php; signs the admin in; and deletes its folder. A database that already has tables is refused, so it
 * can't harm a running game even if the folder comes back.
 */
class SetupController
{
    private const DB_VARIABLES = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'];

    public function __construct(
        private array $config,
        private Session $session,
        private Csrf $csrf,
        private string $setupDir,
        private ?string $rulesetDir = null
    ) {}

    public function handle(string $method): string
    {
        $posted = $method === 'POST';
        $state = $this->currentState();
        switch ($state['state']) {
            case 'installed':
                return $this->page(['state' => 'installed', 'removal' => $this->removeSetupFolder()], $posted ? 409 : 200);
            case 'error':
                return $this->page($state, 503);
        }
        if (!$posted) {
            return $this->page($state);
        }
        if (!$this->csrf->validRequest()) {
            return $this->formError($_POST, 'The form expired. Please try again.', 400);
        }
        return $this->install($_POST);
    }

    /** True when any DB_* environment variable is set: they win over the form, so its database fields are hidden. */
    public function dbFromEnvironment(): bool
    {
        foreach (self::DB_VARIABLES as $variable) {
            if (getenv($variable) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * The database settings typed into the form.
     * @param array<string,mixed> $saved config/local.php, whose password is kept when the field is left blank
     * @return array{host:string, port:int, database:string, username:string, password:string}|string or what is wrong
     */
    public static function postedDbSettings(array $post, array $saved = []): array|string
    {
        $field = static fn(string $name): string => trim((string)($post[$name] ?? ''));
        [$host, $port, $name, $user] = [$field('db_host'), $field('db_port'), $field('db_name'), $field('db_user')];
        if ($host === '' || $name === '' || $user === '') {
            return 'Enter the database host, name and user.';
        }
        if (preg_match('/^\d{1,5}$/', $port) !== 1 || (int)$port < 1 || (int)$port > 65535) {
            return 'The database port must be a number from 1 to 65535 (MySQL and MariaDB use 3306; Synology\'s MariaDB package uses 3307).';
        }
        if (preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $name) !== 1) {
            return 'The database name may hold only letters, digits, _, $ and -.';
        }
        $password = (string)($post['db_pass'] ?? '');
        if ($password === '') {
            $password = (string)($saved['database']['password'] ?? '');
        }
        return ['host' => $host, 'port' => (int)$port, 'database' => $name, 'username' => $user, 'password' => $password];
    }

    /** Delete the installer's folder. @return string removed, kept (REALMFORGE_SETUP_KEEP is set) or failed */
    public function removeSetupFolder(): string
    {
        if (filter_var(getenv('REALMFORGE_SETUP_KEEP') ?: '0', FILTER_VALIDATE_BOOLEAN)) {
            return 'kept';
        }
        return self::removeDirectory($this->setupDir) ? 'removed' : 'failed';
    }

    /** Delete an installer folder with everything in it. Refuses any folder not named "setup" or without index.php. */
    public static function removeDirectory(string $dir): bool
    {
        if (!is_dir($dir)) {
            return true;
        }
        if (basename($dir) !== 'setup' || !is_file("$dir/index.php")) {
            return false;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($dir);
        clearstatcache();
        return !is_dir($dir);
    }

    /**
     * form (ready), installed (refuse), or error (DB_* variables name a database that can't be reached).
     * @return array<string,mixed>
     */
    private function currentState(): array
    {
        if (!($this->config['database']['configured'] ?? false)) {
            return ['state' => 'form'];
        }
        try {
            $hasTables = (new Migrator(new Database($this->config), 'core'))->schemaInstalled();
        } catch (\Throwable $e) {
            $message = self::clean($e->getMessage());
            return $this->dbFromEnvironment()
                ? ['state' => 'error', 'connectError' => $message]
                : ['state' => 'form', 'connectError' => $message];
        }
        return ['state' => $hasTables ? 'installed' : 'form'];
    }

    private function install(array $post): string
    {
        $db = $this->dbFromEnvironment() ? $this->configuredDb() : self::postedDbSettings($post, LocalConfig::load());
        if (is_string($db)) {
            return $this->formError($post, $db);
        }
        $ruleset = (string)($post['ruleset'] ?? '');
        if (!isset($this->offered()[0][$ruleset])) {
            return $this->formError($post, 'Choose the game this server will run.');
        }
        $password = (string)($post['password'] ?? '');
        $problem = $this->passwordProblem($password, (string)($post['password_confirm'] ?? ''));
        if ($problem !== null) {
            return $this->formError($post, $problem);
        }

        $database = new Database(['database' => $db]);
        try {
            $problem = Database::unsupportedServer($database->serverVersion());
        } catch (\Throwable $e) {
            return $this->formError($post, 'Could not connect to the database: ' . self::clean($e->getMessage()));
        }
        if ($problem !== null) {
            return $this->formError($post, $problem);
        }
        $info = Rulesets::load($ruleset, $this->rulesetDir);
        $migrator = new Migrator($database, $ruleset, null, (string)$info['family']);
        if ($migrator->schemaInstalled()) {
            return $this->formError($post, 'That database already has tables, so setup will not install into it. '
                . 'Use an empty database, or, to upgrade an existing game, sign in and use the Admin page instead.');
        }

        $settings = [
            'game' => ['ruleset' => $ruleset],
            'security' => ['admin_password' => password_hash($password, PASSWORD_DEFAULT)],
            'scheduler' => ['cron_key' => bin2hex(random_bytes(16))],
        ];
        if (!$this->dbFromEnvironment()) {
            $settings['database'] = $db;
        }
        if (!LocalConfig::writable()) {
            // Nothing is installed yet: the admin creates the file by hand, then sends the form again.
            $contents = LocalConfig::render(array_replace(LocalConfig::load(), $settings));
            return $this->page(['state' => 'manual', 'path' => LocalConfig::path(), 'contents' => $contents], 422);
        }

        $migrated = $migrator->migrate();
        if (!$migrated['success']) {
            return $this->formError($post, 'Installing the database failed: ' . self::clean((string)($migrated['error'] ?? '')), 500);
        }
        $saved = LocalConfig::save($settings);
        if ($saved['ok']) {
            (new AdminAuth($this->session, $this->config))->signIn();
        }
        return $this->page([
            'state' => 'done',
            'applied' => $migrated['applied'],
            'saved' => $saved,
            'path' => LocalConfig::path(),
            'cronKey' => $settings['scheduler']['cron_key'],
            'rulesetName' => $info['name'],
            'removal' => $saved['ok'] ? $this->removeSetupFolder() : 'kept',
        ]);
    }

    /** @return array{host:string, port:int, database:string, username:string, password:string} */
    private function configuredDb(): array
    {
        $db = $this->config['database'];
        return [
            'host' => (string)$db['host'],
            'port' => (int)$db['port'],
            'database' => (string)$db['database'],
            'username' => (string)$db['username'],
            'password' => (string)$db['password'],
        ];
    }

    private function passwordProblem(string $password, string $again): ?string
    {
        $min = (int)($this->config['security']['password_min_length'] ?? 8);
        $max = (int)($this->config['security']['password_max_length'] ?? 72);
        $length = strlen($password);
        if ($length < $min || $length > $max) {
            return "The admin password must be $min to $max characters.";
        }
        return hash_equals($password, $again) ? null : 'The two admin passwords do not match.';
    }

    private function formError(array $post, string $error, int $status = 422): string
    {
        return $this->page(['state' => 'form', 'error' => $error, 'old' => $post], $status);
    }

    private function page(array $data, int $status = 200): string
    {
        http_response_code($status);
        $view = new View(['csrf' => $this->csrf, 'config' => $this->config, 'gameName' => 'RealmForge', 'admin' => false]);
        $defaults = [
            'title' => 'Install RealmForge',
            'rulesets' => $this->offered()[0],
            'rulesetProblems' => $this->offered()[1],
            'dbFromEnvironment' => $this->dbFromEnvironment(),
            'db' => $this->configuredDb(),
            'error' => null,
            'old' => [],
            'connectError' => null,
        ];
        return $view->render('setup', $data + $defaults);
    }

    /**
     * The ruleset packages the installer offers (sound, and a tested version unless rulesets.verify is off), and
     * what is wrong with the others.
     * @return array{0:array<string,array<string,mixed>>,1:array<string,list<string>>}
     */
    private function offered(): array
    {
        return Rulesets::offered((bool)($this->config['rulesets']['verify'] ?? true), null, $this->rulesetDir);
    }

    /** A driver message on one line, without the SQLSTATE prefixes. */
    private static function clean(string $message): string
    {
        $message = (string)preg_replace('/^(Database connection failed: )?SQLSTATE\[[^\]]*\]\s*(\[[^\]]*\]\s*)*/', '', $message);
        return trim((string)preg_replace('/\s+/', ' ', $message));
    }
}
