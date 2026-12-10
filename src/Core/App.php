<?php

declare(strict_types=1);

namespace Realmforge\Core;

use Realmforge\Controllers\AdminController;
use Realmforge\Controllers\CronController;
use Realmforge\Controllers\GameController;
use Realmforge\Controllers\HomeController;
use Realmforge\Controllers\PlayerController;
use Realmforge\Engine\Game;
use Realmforge\Services\Migrator;

/**
 * Handles one web request (public/index.php calls it):
 *
 * 1. sends a server with no database settings, or an empty database, to the installer at /setup/;
 * 2. builds the shared objects;
 * 3. answers /webcron.php before anything else;
 * 4. runs due scheduler tasks on page loads when that is on;
 * 5. registers the routes and dispatches. The game pages are only there while the ruleset is a whole game.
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

        $rules = Rulesets::playable($ruleset['key']);
        $game = $rules === null ? null : new Game($db, $rules, $this->config);
        $scheduler = GameSchedule::build($db, $this->config, $game);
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
        $limiter = new RateLimiter($db);
        $auth = new AdminAuth($session, $this->config, $limiter);
        $lang = new Lang($ruleset['key']);
        $playerAuth = $game === null ? null : new PlayerAuth($session, $game->players, $limiter);
        $view = new View([
            'config' => $this->config,
            'csrf' => $csrf,
            'ruleset' => $ruleset,
            'gameName' => (string)$ruleset['name'],
            'admin' => $auth->isAuthenticated(),
            'lang' => $lang,
            'player' => $playerAuth?->player(),
            'gameOpen' => $game !== null,
        ], dirname(__DIR__) . '/Rulesets/' . ucfirst($ruleset['key']) . '/Views');

        $home = new HomeController($view, $game);
        $admin = new AdminController($view, $auth, $csrf, $session, $migrator, $scheduler, $this->config, $game);

        $router = new Router();
        $router->get('/', [$home, 'index']);
        if ($game !== null && $playerAuth !== null) {
            $players = new PlayerController($view, $playerAuth, $game->players, $csrf, $session, $lang, $this->config);
            $play = new GameController($view, $game, $playerAuth, $csrf, $session, $lang);
            $router->get('/rankings', [$home, 'rankings']);
            $router->get('/news', [$home, 'news']);
            $router->get('/signup', [$players, 'signupForm']);
            $router->post('/signup', [$players, 'signup']);
            $router->get('/login', [$players, 'loginForm']);
            $router->post('/login', [$players, 'login']);
            $router->post('/logout', [$players, 'logout']);
            $router->get('/empire', [$play, 'show']);
            $router->post('/empire/new', [$play, 'create']);
            $router->post('/empire/turns', [$play, 'turns']);
            $router->post('/empire/build', [$play, 'build']);
            $router->post('/empire/train', [$play, 'train']);
            $router->post('/empire/release', [$play, 'release']);
            $router->post('/empire/land', [$play, 'buyLand']);
            $router->post('/empire/tax', [$play, 'tax']);
        }
        $router->get('/admin/login', [$admin, 'loginForm']);
        $router->post('/admin/login', [$admin, 'login']);
        $router->post('/admin/logout', [$admin, 'logout']);
        $router->get('/admin', [$admin, 'dashboard']);
        $router->post('/admin/migrate', [$admin, 'migrate']);
        $router->post('/admin/tasks/{name}/run', [$admin, 'runTask']);
        $router->post('/admin/rounds', [$admin, 'startRound']);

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
