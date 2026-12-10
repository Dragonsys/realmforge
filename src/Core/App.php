<?php

declare(strict_types=1);

namespace Realmforge\Core;

use Realmforge\Controllers\AdminController;
use Realmforge\Controllers\CronController;
use Realmforge\Controllers\HomeController;
use Realmforge\Services\Migrator;

/**
 * Handles one web request (public/index.php calls it):
 *
 * 1. sends a server with no database settings, or an empty database, to the installer at /setup/;
 * 2. builds the shared objects;
 * 3. answers /webcron.php before anything else;
 * 4. runs due scheduler tasks on page loads when that is on;
 * 5. registers the routes and dispatches.
 */
final class App
{
    public function __construct(private array $config) {}

    public function handle(string $method, string $uri): void
    {
        $this->securityHeaders();
        $path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');

        if (!($this->config['database']['configured'] ?? false)) {
            $this->toSetup();
            return;
        }
        $db = new Database($this->config);
        try {
            $ruleset = Rulesets::load((string)$this->config['game']['ruleset']);
            $migrator = new Migrator($db, $ruleset['key']);
            if (!$migrator->schemaInstalled()) {
                $this->toSetup();
                return;
            }
        } catch (\Throwable $e) {
            $this->unavailable($e);
            return;
        }

        $scheduler = GameSchedule::build($db, $this->config);
        if ($path === '/webcron.php' || $path === '/cron') {
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex');
            ignore_user_abort(true);
            @set_time_limit(300);
            $answer = (new CronController($scheduler, $this->config))->handle($_GET, $_SERVER);
            http_response_code($answer['status']);
            echo $answer['body'];
            return;
        }
        if (GameSchedule::runOnPageLoad($this->config)) {
            $scheduler->run();   // failures are logged; a page load never shows them
        }

        $session = Session::fromConfig($this->config);
        $csrf = new Csrf($session);
        $auth = new AdminAuth($session, $this->config, new RateLimiter($db));
        $view = new View([
            'config' => $this->config,
            'csrf' => $csrf,
            'ruleset' => $ruleset,
            'gameName' => (string)$ruleset['name'],
            'admin' => $auth->isAuthenticated(),
        ], dirname(__DIR__) . '/Rulesets/' . ucfirst($ruleset['key']) . '/Views');

        $home = new HomeController($view);
        $admin = new AdminController($view, $auth, $csrf, $session, $migrator, $scheduler, $this->config);

        $router = new Router();
        $router->get('/', [$home, 'index']);
        $router->get('/admin/login', [$admin, 'loginForm']);
        $router->post('/admin/login', [$admin, 'login']);
        $router->post('/admin/logout', [$admin, 'logout']);
        $router->get('/admin', [$admin, 'dashboard']);
        $router->post('/admin/migrate', [$admin, 'migrate']);
        $router->post('/admin/tasks/{name}/run', [$admin, 'runTask']);

        $router->dispatch($method, $uri, fn(int $status): string => $view->render('error', [
            'title' => $status === 405 ? 'Not allowed' : 'Not found',
            'message' => $status === 405 ? 'That page does not take this kind of request.' : 'There is no page at this address.',
        ]));
    }

    private function securityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'self'; form-action 'self'; base-uri 'self'");
    }

    private function toSetup(): void
    {
        if (is_file(dirname(__DIR__, 2) . '/public/setup/index.php')) {
            header('Location: /setup/', true, 302);
            return;
        }
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo "This game is not installed, and the installer (public/setup/) is missing. See docs/INSTALL.md.\n";
    }

    private function unavailable(\Throwable $e): void
    {
        error_log('Realmforge: ' . $e->getMessage());
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo "The game is unavailable right now. Please try again shortly.\n";
        if ($this->config['app']['debug'] ?? false) {
            echo "\n" . $e->getMessage() . "\n";
        }
    }

    /** Last-resort handler: log the error and show a plain 500 page (details only in debug mode). */
    public static function fail(\Throwable $e, bool $debug): void
    {
        error_log('Realmforge: ' . $e);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo "Something went wrong. The error has been logged.\n";
        if ($debug) {
            echo "\n" . $e . "\n";
        }
    }
}
