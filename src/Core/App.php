<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Controllers\AdminController;
use RealmForge\Controllers\AdminComputerController;
use RealmForge\Controllers\AdminMapController;
use RealmForge\Controllers\AdminPlayerController;
use RealmForge\Controllers\AdminToolsController;
use RealmForge\Controllers\ApiController;
use RealmForge\Controllers\CronController;
use RealmForge\Controllers\GameListController;
use RealmForge\Controllers\HomeController;
use RealmForge\Controllers\MapController;
use RealmForge\Controllers\ModuleAssetsController;
use RealmForge\Controllers\ModulesController;
use RealmForge\Controllers\NavigationController;
use RealmForge\Controllers\PlayerController;
use RealmForge\Controllers\PreferencesController;
use RealmForge\Controllers\PrivacyController;
use RealmForge\Controllers\RestoreController;
use RealmForge\Controllers\RulesetController;
use RealmForge\Controllers\RulesetAssetsController;
use RealmForge\Controllers\ThemeController;
use RealmForge\Controllers\TokenController;
use RealmForge\Services\Migrator;

/**
 * Handles one web request (public/index.php calls it):
 *
 * 0. while a restore runs (RestoreJob), answers only its progress page and the cron URL, which advances it (whileRestoring);
 * 1. sends a server with no database settings, or an empty database, to the installer at /setup/;
 * 2. lays the settings stored from the admin panel over the config, and builds the shared objects;
 * 3. while migrations are waiting (the code is newer than the database), answers only the admin sign-in and dashboard,
 *    so the admin can apply them; game pages, the API and /webcron.php say the game is being updated (whileMigrating);
 * 4. answers /webcron.php;
 * 5. runs due scheduler tasks on page loads when that is on;
 * 6. answers the JSON API under /api/ (no session, no cookies);
 * 7. answers the game list's listing at /.well-known/game-listing.json (no session, no cookies; 404 unless the admin listed the game);
 * 8. registers the routes and dispatches. The game pages are only there while the ruleset is a whole game; the
 *    ruleset's family (GameFamily) builds the game and adds its own pages.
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
        if (RestoreJob::active(BackupService::directory((array)($this->config['backups'] ?? [])))) {
            $this->whileRestoring($method, $uri, $path);
            return;
        }
        $db = new Database($this->config);
        try {
            $this->config['game']['ruleset'] = Settings::serverRuleset($db, $this->config);
            $ruleset = Rulesets::load((string)$this->config['game']['ruleset']);
            $family = GameFamilies::forRuleset($ruleset);
            $migrator = new Migrator($db, $ruleset['key'], null, $family->key());
            if (!$migrator->schemaInstalled()) {
                $this->toSetup();
                return;
            }
            $waiting = $migrator->hasPending();
        } catch (\Throwable $e) {
            $this->unavailable($e);
            return;
        }

        $clock = new Clock();
        $this->config = (new Settings($db, $clock))->apply($this->config);
        if ($waiting) {
            $this->whileMigrating($db, $ruleset, $family, $migrator, $method, $uri, $path);
            return;
        }
        $game = $family->start($db, $ruleset, $this->config);
        $gameList = GameListRegistrar::forServer($db, $clock, $this->config);
        if ($game !== null) {
            $gameList->watch($game); // a round that starts, ends or is renamed updates the game list at once
        }
        $modules = GameFamilies::modules($db, $this->config, $ruleset, $family, $clock);
        $loaded = $game === null ? [] : $modules->boot($game);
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
            // Due tasks run once the page has been sent, so no visitor waits for them; failures are logged.
            register_shutdown_function(static function () use ($scheduler): void {
                self::finishResponse();
                $scheduler->run();
            });
        }

        if (str_starts_with($path, '/api/') || $path === '/api') {
            $this->api($db, $clock, $game, (string)$ruleset['key'], $method, $uri);
            return;
        }

        if ($path === GameListing::PATH) {
            $this->gameListing($db, $clock, $game, $ruleset, $method);
            return;
        }

        $session = Session::fromConfig($this->config);
        $csrf = new Csrf($session);
        $limiter = new RateLimiter($db);
        $playerAuth = $game === null ? null : new PlayerAuth($session, $game->players(), $limiter);
        $auth = new AdminAuth($session, $this->config, $limiter, $playerAuth, $game?->players());
        $lang = new Lang($ruleset['key']);
        $view = new View([
            'config' => $this->config,
            'csrf' => $csrf,
            'ruleset' => $ruleset,
            'gameName' => (string)$ruleset['name'],
            'admin' => $auth->isAuthenticated(),
            'adminWho' => $auth->describe(),
            'adminCan' => $auth->canOpen(...),
            'adminCandidate' => !$auth->isAuthenticated() && $auth->candidate() !== null,
            'lang' => $lang,
            'player' => $playerAuth?->player(),
            'gameOpen' => $game !== null,
            'announcements' => (new Announcements($db, $clock))->active(),
            'footerClock' => $clock,
            'privacyPage' => true,
        ], $family->viewDir($ruleset['key']));
        $view->useLayout($game?->layout() ?? [], RulesetAssets::url((string)$ruleset['key']));
        $images = $game === null ? Images::none() : new Images($game->images(), (string)$ruleset['key'], $lang, (string)$ruleset['name']);
        $view->useImages($images);
        $view->useFavicon($images->favicon());
        $themes = $game === null ? null : new Themes($game->theme(), (string)$ruleset['key'], $this->config);
        $playerSettings = new PlayerSettings($db);
        if ($themes !== null) {
            // the player's saved theme (it follows the account to every device); a visitor not signed in, or a choice that is
            // gone or no longer offered, gets the server's default
            $me = $playerAuth->player();
            $chosen = $me === null ? null : $playerSettings->get((int)$me['user_id'], Themes::SETTING);
            $links = $themes->links($themes->resolve($chosen));
            $view->useTheme($links['style'], $links['sheet']);
        }
        $navSettings = new NavigationSettings($db, $clock);
        $view->share('navigation', $game === null ? new Navigation() : new Navigation($game->navigation(), $navSettings->get(),
            $game->pagesOff(), $game->map() !== null, $game->paths()));
        $view->share('hasMap', $game?->map() !== null);
        $computerPlayers = $game?->computers();
        $view->share('hasComputers', $computerPlayers !== null);
        // the disclosure line for the front page and the Round page: null when the game has none or the admin turned it off
        $view->share('computerNote', static fn(): ?string => $computerPlayers !== null && $computerPlayers->disclosed()
            ? $lang->t($family->key() === 'orders' ? 'computer.disclosure_orders' : 'computer.disclosure') : null);
        $view->share('paths', $game?->paths() ?? GamePaths::none());
        $view->share('hasEmpire', static fn(): bool => $game !== null && $playerAuth->player() !== null
            && $game->hasEmpire((int)$playerAuth->player()['user_id']));
        $view->share('moduleLinks', $game === null ? [] : self::moduleLinks($game->hooks()->applyOwned('nav.links', [],
            ['player' => $playerAuth->player()])));
        $view->share('footerLinks', $game === null ? [] : self::moduleLinks($game->hooks()->applyOwned('footer.links', [],
            ['player' => $playerAuth->player()])));
        $view->share('playerNotes', $game === null || $playerAuth->player() === null ? [] : self::notes($game, (int)$playerAuth->player()['user_id']));
        $gameListSettings = new GameListSettings($db, $clock);
        $baseUrl = GameListing::baseUrl($this->config, $_SERVER);
        $view->share('gameListUrl', $game === null ? null : $gameListSettings->footerUrl());
        $view->share('adminLinks', $game === null ? [] : self::links([...($game instanceof FamilyAdminPages ? $game->adminLinks() : []),
            ...(array)$game->hooks()->apply('admin.menu', [])]));

        $home = new HomeController($view, $game, $lang);
        $admin = new AdminController($view, $auth, $csrf, $session, $migrator, $scheduler, $this->config, $game, new AdminLog($db, $clock));
        $backups = new BackupService($db, $clock, (array)($this->config['backups'] ?? []), (string)$ruleset['key']);
        $tools = new AdminToolsController($view, $auth, $csrf, $session, new Settings($db, $clock),
            new Announcements($db, $clock), $backups, $this->config, $game?->players(), $game);

        $router = new Router();
        $router->get('/', [$home, 'index']);
        $privacy = new PrivacyController($view, $auth, $csrf, $session, new PrivacyPolicy($db, $clock), $lang,
            (string)$ruleset['key'], (string)$ruleset['name']);
        $router->get('/privacy', [$privacy, 'show']);
        $router->get(RulesetAssets::ROUTE . '{file}', [new RulesetAssetsController((string)$ruleset['key']), 'show']);
        if ($themes !== null) {
            $router->get(Themes::ROUTE, [new ThemeController($themes), 'show']);
        }
        if ($game !== null) {
            $players = new PlayerController($view, $playerAuth, $game->players(), $csrf, $session, $lang, $this->config,
                $game->homePath(), $game->hooks());
            $router->get('/rankings', [$home, 'rankings']);
            $router->get('/news', [$home, 'news']);
            $router->get('/round', [$home, 'round']);
            $router->get('/hall-of-fame', [$home, 'hallOfFame']);
            $router->get('/hall-of-fame/{id}', [$home, 'pastRound']);
            $tokens = new TokenController($view, $playerAuth, new ApiTokens($db, $clock), $csrf, $session, $lang);
            $router->get('/account/tokens', [$tokens, 'index']);
            $router->post('/account/tokens', [$tokens, 'create']);
            $router->post('/account/tokens/{id}/delete', [$tokens, 'delete']);
            $router->get('/signup', [$players, 'signupForm']);
            $router->post('/signup', [$players, 'signup']);
            $router->get('/login', [$players, 'loginForm']);
            $router->post('/login', [$players, 'login']);
            $router->post('/logout', [$players, 'logout']);
            $web = new Web($view, $csrf, $session, $lang, $playerAuth, $this->config);
            $game->routes($router, $web);
            if ($game->map() !== null) {
                $router->get('/map', [new MapController($view, $game, $game->map(), $lang, $playerAuth), 'show']);
            }
            $prefs = new PreferencesController($view, $playerAuth, $modules, $csrf, $session, $lang, $themes, $playerSettings);
            $router->get('/account/preferences', [$prefs, 'index']);
            $router->post('/account/theme', [$prefs, 'saveTheme']);
            $router->post('/account/preferences/{name}', [$prefs, 'save']);
            $router->get(Modules::ASSET_ROUTE . '{module}/{file}', [new ModuleAssetsController($modules), 'show']);
            $modules->routes($loaded, $router, $web);
        }
        $router->get('/admin/login', [$admin, 'loginForm']);
        $router->post('/admin/login', [$admin, 'login']);
        $router->post('/admin/logout', [$admin, 'logout']);
        $router->get('/admin', [$admin, 'dashboard']);
        $router->post('/admin/migrate', [$admin, 'migrate']);
        $router->post('/admin/tasks/{name}/run', [$admin, 'runTask']);
        $router->post('/admin/rounds', [$admin, 'startRound']);
        $router->post('/admin/rounds/{id}/end', [$admin, 'endRound']);
        $router->post('/admin/rounds/{id}/rename', [$admin, 'renameRound']);
        $router->post('/admin/rounds/next-name', [$admin, 'nextRoundName']);
        $router->get('/admin/players', [$tools, 'players']);

        $router->get('/admin/announcements', [$tools, 'announcements']);
        $router->post('/admin/announcements', [$tools, 'postAnnouncement']);
        $router->post('/admin/announcements/{id}/delete', [$tools, 'deleteAnnouncement']);
        $router->get('/admin/privacy', [$privacy, 'form']);
        if ($game !== null) {
            $playerLog = new AdminLog($db, $clock);
            $editor = new AdminPlayerController($view, $auth, $csrf, $session, $game->players(),
                new PlayerAdmin($db, $game->players(), new ApiTokens($db, $clock), $playerLog, $game->playerEditor()), $playerLog,
                $lang, $this->config);
            $router->get('/admin/players/{id}', [$editor, 'show']);
            $router->post('/admin/players/{id}', [$editor, 'save']);
            $router->post('/admin/players/{id}/ban', [$editor, 'ban']);
            $router->post('/admin/players/{id}/unban', [$editor, 'unban']);
            $navPage = new NavigationController($view, $auth, $csrf, $session, $navSettings, $lang, $game->navigation(),
                $game->pagesOff(), $game->hooks()->owners('nav.links'), $game->hooks()->owners('footer.links'), $game->map() !== null);
            $router->get('/admin/navigation', [$navPage, 'form']);
            $router->post('/admin/navigation', [$navPage, 'save']);
            $gameListPage = new GameListController($view, $auth, $csrf, $session, $gameListSettings,
                new GameListing($gameListSettings, $game, $ruleset, $lang, $images, $clock, $baseUrl), $gameList, $baseUrl, (string)$ruleset['key']);
            $router->get('/admin/game-list', [$gameListPage, 'form']);
            $router->post('/admin/game-list', [$gameListPage, 'save']);
            $router->post('/admin/game-list/register', [$gameListPage, 'register']);
            if ($computerPlayers !== null) {
                $adminComputers = new AdminComputerController($view, $auth, $csrf, $session, $computerPlayers, $playerLog, $lang, $this->config,
                    $family->key() === 'orders' ? 'side' : 'empire');
                $router->get('/admin/computer-players', [$adminComputers, 'index']);
                $router->post('/admin/computer-players/add', [$adminComputers, 'add']);
                $router->post('/admin/computer-players/settings', [$adminComputers, 'saveSettings']);
                $router->post('/admin/computer-players/llm', [$adminComputers, 'saveLlm']);
                $router->get('/admin/computer-players/{id}/calls', [$adminComputers, 'calls']);
                $router->post('/admin/computer-players/{id}/llm', [$adminComputers, 'playerLlm']);
                $router->post('/admin/computer-players/{id}/remove', [$adminComputers, 'remove']);
                $router->post('/admin/computer-players/{id}/wake', [$adminComputers, 'wake']);
            }
            if ($game instanceof FamilyAdminPages) {
                $game->adminRoutes($router, new AdminWeb($view, $auth, $csrf, $session, $lang, $playerLog, $this->config));
            }
            if ($game->map() !== null) {
                $adminMap = new AdminMapController($view, $auth, $csrf, $session, $game, $game->map(), $lang, $playerLog, $this->config);
                $router->get('/admin/map', [$adminMap, 'index']);
                $router->post('/admin/map/regenerate', [$adminMap, 'regenerate']);
            }
        }
        $router->post('/admin/privacy/{code}', [$privacy, 'save']);
        $router->get('/admin/settings', [$tools, 'settingsForm']);
        $router->post('/admin/settings', [$tools, 'saveSettings']);
        $router->get('/admin/backups', [$tools, 'backups']);
        $router->post('/admin/backups', [$tools, 'startBackup']);
        $router->get('/admin/backups/{name}', [$tools, 'download']);
        $router->post('/admin/backups/{name}/delete', [$tools, 'deleteBackup']);
        $restore = new RestoreController($view, $auth, $csrf, $session, new RestoreService($db, $clock, $backups,
            (array)($this->config['backups'] ?? []), (string)$ruleset['key']), $this->config);
        $router->get('/admin/restore', [$restore, 'progress']);
        $router->get('/admin/restore/file/{name}', [$restore, 'confirmListed']);
        $router->get('/admin/restore/upload/{id}', [$restore, 'confirmUpload']);
        $router->post('/admin/restore/upload', [$restore, 'upload']);
        $router->post('/admin/restore/upload/{id}/discard', [$restore, 'discard']);
        $router->post('/admin/restore/start', [$restore, 'start']);
        $mods = new ModulesController($view, $auth, $csrf, $session, $modules);
        $router->get('/admin/modules', [$mods, 'index']);
        $router->post('/admin/modules/{name}/install', [$mods, 'install']);
        $router->post('/admin/modules/{name}/enable', [$mods, 'enable']);
        $router->post('/admin/modules/{name}/disable', [$mods, 'disable']);
        $router->post('/admin/modules/{name}/uninstall', [$mods, 'uninstall']);
        $router->get('/admin/modules/{name}', [$mods, 'settingsForm']);
        $router->post('/admin/modules/{name}', [$mods, 'saveSettings']);
        $rulesetPage = new RulesetController($view, $auth, $csrf, $session, new RulesetSwitch($db, $clock, $this->config, gameList: $gameList),
            $backups, $ruleset,
            $game instanceof RoundHooks ? $game : null);
        $router->get('/admin/ruleset', [$rulesetPage, 'index']);
        $router->post('/admin/ruleset', [$rulesetPage, 'switch']);

        // every form runs once, however often it is sent (OnceForms)
        (new OnceForms($session, $lang))->handle($method, static fn() => $router->dispatch($method, $uri,
            fn(int $status): string => $view->render('error', [
                'title' => $status === 405 ? 'Not allowed' : 'Not found',
                'message' => $status === 405 ? 'That page does not take this kind of request.' : 'There is no page at this address.',
            ])));
    }

    /** How long (seconds) visitors are told to wait while migrations are applied. */
    private const UPDATING_RETRY = 300;

    /**
     * A request while migrations are waiting: the code is newer than the database, so the game's own queries could
     * fail. The game is not started, no module boots and no scheduled task runs. The admin sign-in, the dashboard
     * and "apply waiting migrations" work; every other page, the API and the cron URL answer 503 "being updated".
     */
    private function whileMigrating(Database $db, array $ruleset, GameFamily $family, Migrator $migrator, string $method,
        string $uri, string $path): void
    {
        $lang = new Lang($ruleset['key']);
        header('Retry-After: ' . self::UPDATING_RETRY);
        if ($path === '/webcron.php' || $path === '/cron') {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo "No tasks ran: migrations are waiting. Apply them in the admin panel.\n";
            return;
        }
        if ($path === '/api' || str_starts_with($path, '/api/')) {
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'updating', 'message' => $lang->t('updating.message')]);
            return;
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
            'adminWho' => $auth->describe(),
            'adminCan' => $auth->canOpen(...),
            'adminCandidate' => !$auth->isAuthenticated() && $auth->candidate() !== null,
            'lang' => $lang,
            'player' => null,
            'gameOpen' => false,
            'announcements' => [],
            'migrating' => true,
        ], $family->viewDir($ruleset['key']));
        $admin = new AdminController($view, $auth, $csrf, $session, $migrator, new Scheduler($db), $this->config);
        $router = new Router();
        $router->get('/admin/login', [$admin, 'loginForm']);
        $router->post('/admin/login', [$admin, 'login']);
        $router->post('/admin/logout', [$admin, 'logout']);
        $router->get('/admin', [$admin, 'dashboard']);
        $router->post('/admin/migrate', [$admin, 'migrate']);
        (new OnceForms($session, $lang))->handle($method, static fn() => $router->dispatch($method, $uri,
            static function () use ($view, $lang): string {
                http_response_code(503);
                return $view->render('updating', ['title' => $lang->t('updating.title'), 'message' => $lang->t('updating.message')]);
            }));
    }

    /**
     * The family's notes for the signed-in player; none when the game's tables are not ready yet (before migrations).
     * @return list<string>
     */
    private static function notes(FamilyGame $game, int $userId): array
    {
        try {
            return $game->notes($userId);
        } catch (\PDOException) {
            return [];
        }
    }

    /**
     * The links modules added to the top bar or the footer (Hooks::applyOwned()), kept only when they are [local path, label] pairs, each
     * with the name of the module that added it.
     * @param list<array{0:mixed,1:string}> $owned
     * @return list<array{0:string,1:string,2:string}>
     */
    private static function moduleLinks(array $owned): array
    {
        $out = [];
        foreach ($owned as [$link, $owner]) {
            foreach (self::links([$link]) as [$href, $label]) {
                $out[] = [$href, $label, $owner];
            }
        }
        return $out;
    }

    /**
     * The links a filter returned, kept only when they are [local path, label] pairs.
     * @return list<array{0:string,1:string}>
     */
    private static function links(mixed $links): array
    {
        $out = [];
        foreach (is_array($links) ? $links : [] as $l) {
            if (is_array($l) && is_string($l[0] ?? null) && is_string($l[1] ?? null) && preg_match('#^/[^/\\\\]#', $l[0]) === 1) {
                $out[] = [$l[0], $l[1]];
            }
        }
        return $out;
    }

    /**
     * A request while a restore runs (RestoreService): the game is in maintenance. The database is whole at every moment (the
     * restore switches its tables in with one statement), but the game is not started. The restore's own pages work for the admin
     * who started it and for the server-password admin; the cron URL, with its key, advances the restore a step; every other
     * page, the API and the game list's listing answer 503 "being updated".
     */
    private function whileRestoring(string $method, string $uri, string $path): void
    {
        header('Retry-After: ' . self::UPDATING_RETRY);
        header('Cache-Control: no-store');
        $dir = BackupService::directory((array)($this->config['backups'] ?? []));
        $state = (new RestoreJob($dir))->read();
        try {
            $db = new Database($this->config);
            $ruleset = Rulesets::load((string)($state['ruleset'] ?? Settings::serverRuleset($db, $this->config)));
            $family = GameFamilies::forRuleset($ruleset);
            $clock = new Clock();
            $this->config = (new Settings($db, $clock))->apply($this->config);
            $service = RestoreService::forServer($db, $clock, $this->config, (string)$ruleset['key']);
        } catch (\Throwable $e) {
            $this->unavailable($e);
            return;
        }
        $lang = new Lang($ruleset['key']);
        if ($path === '/webcron.php' || $path === '/cron') {
            $refused = CronController::refusal($this->config, $_GET, $_SERVER);
            $answer = $refused ?? ['status' => 200, 'body' => 'Restore: ' . $service->step()['state'] . "\n"];
            http_response_code($answer['status']);
            header('Content-Type: text/plain; charset=utf-8');
            echo $answer['body'];
            return;
        }
        if ($path === '/api' || str_starts_with($path, '/api/') || $path === GameListing::PATH) {
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'updating', 'message' => $lang->t('updating.message')]);
            return;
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
            'adminWho' => $auth->describe(),
            'adminCan' => $auth->canOpen(...),
            'adminCandidate' => false,
            'lang' => $lang,
            'player' => null,
            'gameOpen' => false,
            'announcements' => [],
            'migrating' => true,
        ], $family->viewDir($ruleset['key']));
        $admin = new AdminController($view, $auth, $csrf, $session, new Migrator($db, $ruleset['key'], null, $family->key()),
            new Scheduler($db), $this->config);
        $restore = new RestoreController($view, $auth, $csrf, $session, $service, $this->config);
        $router = new Router();
        $router->get('/admin/login', [$admin, 'loginForm']);
        $router->post('/admin/login', [$admin, 'login']);
        $router->post('/admin/logout', [$admin, 'logout']);
        $router->get('/admin', static function (): string {
            header('Location: /admin/restore', true, 303);
            return '';
        });
        $router->get('/admin/restore', [$restore, 'progress']);
        $router->post('/admin/restore/retry', [$restore, 'retry']);
        $router->post('/admin/restore/cancel', [$restore, 'cancel']);
        $router->post('/admin/restore/leave', [$restore, 'leave']);
        (new OnceForms($session, $lang))->handle($method, static fn() => $router->dispatch($method, $uri,
            static function () use ($view, $lang): string {
                http_response_code(503);
                return $view->render('updating', ['title' => $lang->t('updating.title'), 'message' => $lang->t('updating.message')]);
            }));
    }

    /**
     * The game list's listing (GameListing): JSON for anyone to read while the admin has the game listed, otherwise a plain 404
     * that says nothing. Never a session, a cookie or a redirect, and the page's own 404 (which has the layout) is not used.
     */
    private function gameListing(Database $db, Clock $clock, ?FamilyGame $game, array $ruleset, string $method): void
    {
        $json = null;
        if ($game !== null && in_array($method, ['GET', 'HEAD'], true)) {
            $lang = new Lang($ruleset['key']);
            $json = (new GameListing(new GameListSettings($db, $clock), $game, $ruleset, $lang,
                new Images($game->images(), (string)$ruleset['key'], $lang, (string)$ruleset['name']), $clock,
                GameListing::baseUrl($this->config, $_SERVER)))->json();
        }
        header('Content-Type: ' . ($json === null ? 'text/plain' : 'application/json') . '; charset=utf-8');
        if ($json === null) {
            http_response_code(404);
            echo "Not found\n";
            return;
        }
        // Anyone may read the listing from a browser (docs/GAME_LIST.md): it is public, and the endpoint sends no cookie,
        // starts no session and accepts no credentials, so a wildcard origin exposes nothing.
        header('Access-Control-Allow-Origin: *'); // NOSONAR php:S5122
        header('Cache-Control: public, max-age=300');
        echo $json;
    }

    /** The JSON API (ApiController); there is none while the ruleset is not a whole game. */
    private function api(Database $db, Clock $clock, ?FamilyGame $game, string $ruleset, string $method, string $uri): void
    {
        if ($game === null) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'no_game', 'message' => 'This server has no game running yet.']);
            return;
        }
        $api = new ApiController($game, new ApiTokens($db, $clock), new RateLimiter($db), new Lang($ruleset), $this->config,
            new ApiIdempotency($db, $clock));
        $router = new Router();
        $api->routes($router);
        $router->dispatch($method, $uri, [$api, 'notFound']);
    }

    /**
     * Send the page to the visitor and let the request go on without them: PHP-FPM ends the response; elsewhere the
     * output is flushed. The session is saved first, so its lock does not wait for the work that follows.
     */
    private static function finishResponse(): void
    {
        ignore_user_abort(true);
        @set_time_limit(300);   // as long as a cron run gets: a round end or a backup batch must not stop halfway
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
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
        error_log('RealmForge: ' . $e->getMessage());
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
        error_log('RealmForge: ' . $e);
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
