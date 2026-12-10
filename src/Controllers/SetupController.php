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
 * The web installer, served from its own folder (public/setup/) so it can be removed once the game is installed.
 *
 * It asks for the database connection (unless DB_* environment variables give it), the ruleset this server will run
 * and the admin password. It tests the connection, applies the engine's and the ruleset's migrations to the empty
 * database, saves the settings (and a new cron key) in config/local.php, signs the admin in and deletes its own
 * folder. It refuses a database that already has tables, so it cannot damage a running game even if the folder is put
 * back.
 */
class SetupController
{
    public function __construct(
        private array $config,
        private Session $session,
        private Csrf $csrf,
        private string $setupDir,
        private ?string $rulesetDir = null
    ) {}

    public function handle(string $method): string
    {
        $state = $this->state();
        if ($state['state'] === 'installed') {
            return $this->render(['state' => 'installed', 'removal' => $this->removeSetupFolder()], $method === 'POST' ? 409 : 200);
        }
        if ($method !== 'POST') {
            return $this->render($state, $state['state'] === 'error' ? 503 : 200);
        }
        if ($state['state'] === 'error') {
            return $this->render($state, 503);
        }
        if (!$this->csrf->validRequest()) {
            return $this->render(['state' => 'form', 'error' => 'The form expired. Please try again.', 'old' => $_POST], 400);
        }
        return $this->install($_POST);
    }

    /** Apply the migrations to a new, empty database and save this server's settings. */
    private function install(array $post): string
    {
        $fail = fn(string $error, int $status = 422): string
            => $this->render(['state' => 'form', 'error' => $error, 'old' => $post], $status);

        $db = $this->dbFromEnvironment() ? $this->dbSettings() : self::postedDbSettings($post, LocalConfig::load());
        if (is_string($db)) {
            return $fail($db);
        }
        $ruleset = (string)($post['ruleset'] ?? '');
        if (!Rulesets::exists($ruleset, $this->rulesetDir)) {
            return $fail('Choose the game this server will run.');
        }
        $password = (string)($post['password'] ?? '');
        if (($error = $this->checkNewPassword($password, (string)($post['password_confirm'] ?? ''))) !== null) {
            return $fail($error);
        }

        $database = new Database(['database' => $db]);
        try {
            $serverVersion = $database->serverVersion();
        } catch (\Throwable $e) {
            return $fail('Could not connect to the database: ' . self::clean($e->getMessage()));
        }
        if (($unsupported = Database::unsupportedServer($serverVersion)) !== null) {
            return $fail($unsupported);
        }
        $migrator = new Migrator($database, $ruleset, null, (string)Rulesets::load($ruleset, $this->rulesetDir)['family']);
        if ($migrator->schemaInstalled()) {
            return $fail('That database already has tables, so setup will not install into it. Use an empty database, '
                . 'or, to upgrade an existing game, sign in and use the Admin page instead.');
        }

        $save = [
            'game' => ['ruleset' => $ruleset],
            'security' => ['admin_password' => password_hash($password, PASSWORD_DEFAULT)],
            'scheduler' => ['cron_key' => bin2hex(random_bytes(16))],
        ];
        if (!$this->dbFromEnvironment()) {
            $save['database'] = $db;
        }
        if (!LocalConfig::writable()) {
            // Nothing installed yet: the admin creates the file by hand and runs setup again.
            return $this->render(['state' => 'manual', 'path' => LocalConfig::path(),
                'contents' => LocalConfig::render(array_replace(LocalConfig::load(), $save))], 422);
        }

        $result = $migrator->migrate();
        if (!$result['success']) {
            return $fail('Installing the database failed: ' . self::clean((string)($result['error'] ?? '')), 500);
        }
        $saved = LocalConfig::save($save);
        if ($saved['ok']) {
            (new AdminAuth($this->session, $this->config))->signIn();
        }
        return $this->render([
            'state' => 'done',
            'applied' => $result['applied'],
            'saved' => $saved,
            'path' => LocalConfig::path(),
            'cronKey' => $save['scheduler']['cron_key'],
            'rulesetName' => Rulesets::load($ruleset, $this->rulesetDir)['name'],
            'removal' => $saved['ok'] ? $this->removeSetupFolder() : 'kept',
        ]);
    }

    /**
     * form (ready to install), installed (refuse), or error (environment variables name a database that cannot be
     * reached: the form cannot fix that).
     * @return array<string,mixed>
     */
    private function state(): array
    {
        if (!($this->config['database']['configured'] ?? false)) {
            return ['state' => 'form'];
        }
        try {
            $installed = (new Migrator(new Database($this->config), 'engine'))->schemaInstalled();
        } catch (\Throwable $e) {
            return $this->dbFromEnvironment()
                ? ['state' => 'error', 'connectError' => self::clean($e->getMessage())]
                : ['state' => 'form', 'connectError' => self::clean($e->getMessage())];
        }
        return ['state' => $installed ? 'installed' : 'form'];
    }

    /** True when any DB_* environment variable is set: those win over the installer, so its fields are hidden. */
    public function dbFromEnvironment(): bool
    {
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $name) {
            if (getenv($name) !== false) {
                return true;
            }
        }
        return false;
    }

    /** @return array{host:string, port:int, database:string, username:string, password:string} */
    private function dbSettings(): array
    {
        $c = $this->config['database'];
        return ['host' => (string)$c['host'], 'port' => (int)$c['port'], 'database' => (string)$c['database'],
            'username' => (string)$c['username'], 'password' => (string)$c['password']];
    }

    /**
     * @param array<string,mixed> $saved config/local.php, for a password left blank
     * @return array{host:string, port:int, database:string, username:string, password:string}|string the settings or an error
     */
    public static function postedDbSettings(array $post, array $saved = []): array|string
    {
        $host = trim((string)($post['db_host'] ?? ''));
        $port = trim((string)($post['db_port'] ?? ''));
        $name = trim((string)($post['db_name'] ?? ''));
        $user = trim((string)($post['db_user'] ?? ''));
        $pass = (string)($post['db_pass'] ?? '');
        if ($pass === '' && isset($saved['database']['password'])) {
            $pass = (string)$saved['database']['password'];
        }
        if ($host === '' || $name === '' || $user === '') {
            return 'Enter the database host, name and user.';
        }
        if (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
            return 'The database port must be a number from 1 to 65535 (MySQL and MariaDB use 3306; Synology\'s MariaDB package uses 3307).';
        }
        if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $name)) {
            return 'The database name may hold only letters, digits, _, $ and -.';
        }
        return ['host' => $host, 'port' => (int)$port, 'database' => $name, 'username' => $user, 'password' => $pass];
    }

    private function checkNewPassword(string $password, string $confirm): ?string
    {
        $min = (int)($this->config['security']['password_min_length'] ?? 8);
        $max = (int)($this->config['security']['password_max_length'] ?? 72);
        if (strlen($password) < $min || strlen($password) > $max) {
            return "The admin password must be $min to $max characters.";
        }
        if (!hash_equals($password, $confirm)) {
            return 'The two admin passwords do not match.';
        }
        return null;
    }

    /**
     * Delete the installer's folder: removed, kept (REALMFORGE_SETUP_KEEP is set, for development checkouts) or
     * failed (the web server may not delete it: the page asks the admin to).
     */
    public function removeSetupFolder(): string
    {
        if (filter_var(getenv('REALMFORGE_SETUP_KEEP') ?: 'false', FILTER_VALIDATE_BOOLEAN)) {
            return 'kept';
        }
        return self::removeDirectory($this->setupDir) ? 'removed' : 'failed';
    }

    /** Remove an installer folder and everything in it. Only a folder named "setup" holding index.php is touched. */
    public static function removeDirectory(string $dir): bool
    {
        if (!is_dir($dir)) {
            return true;
        }
        if (basename($dir) !== 'setup' || !is_file($dir . '/index.php')) {
            return false;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
        clearstatcache();
        return !is_dir($dir);
    }

    private function render(array $data, int $status = 200): string
    {
        http_response_code($status);
        $view = new View(['csrf' => $this->csrf, 'config' => $this->config, 'gameName' => 'RealmForge', 'admin' => false]);
        return $view->render('setup', $data + [
            'title' => 'Install RealmForge',
            'rulesets' => Rulesets::all($this->rulesetDir),
            'dbFromEnvironment' => $this->dbFromEnvironment(),
            'db' => $this->dbSettings(),
            'error' => null,
            'old' => [],
            'connectError' => null,
        ]);
    }

    /** One line, without the SQLSTATE noise. */
    private static function clean(string $message): string
    {
        $message = (string)preg_replace('/^(Database connection failed: )?SQLSTATE\[[^\]]*\]\s*(\[[^\]]*\]\s*)*/', '', $message);
        return trim((string)preg_replace('/\s+/', ' ', $message));
    }
}
