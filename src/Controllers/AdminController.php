<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\AdminLog;
use RealmForge\Core\Csrf;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameFamilies;
use RealmForge\Core\GameError;
use RealmForge\Core\RoundNames;
use RealmForge\Core\RoundService;
use RealmForge\Core\Scheduler;
use RealmForge\Core\Rulesets;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Services\Migrator;
use RealmForge\Version;

/**
 * The admin panel: sign-in, and a dashboard with the round (start one, name it or the next one, end it early), the
 * database migrations and the scheduler. AdminToolsController has the other admin pages.
 */
class AdminController extends AdminPage
{
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private Migrator $migrator,
        private Scheduler $scheduler,
        private array $config,
        private ?FamilyGame $game = null,
        private ?AdminLog $log = null,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    public function loginForm(): string
    {
        if ($this->auth->isAuthenticated()) {
            return $this->redirect('/admin');
        }
        return $this->loginPage(null);
    }

    /**
     * Sign in with the server password, or (the form's `mode` is `player`) as the player signed in to the game, who holds an
     * admin role and types their own password again.
     */
    public function login(): string
    {
        if (!$this->csrf->validRequest()) {
            return $this->loginError('The form expired. Please try again.', 400);
        }
        if (($_POST['mode'] ?? '') === 'player') {
            return $this->loginAsPlayer();
        }
        $outcome = $this->auth->attempt((string)($_POST['password'] ?? ''), self::clientAddress($this->config, $_SERVER));
        return match ($outcome) {
            'ok' => $this->redirect('/admin'),
            'throttled' => $this->loginError('Too many failed attempts. Wait 15 minutes and try again.', 429),
            default => $this->loginError($this->auth->isConfigured()
                ? 'That is not the admin password.'
                : 'No admin password is set. Run php scripts/set_admin_password.php on the server.', 401),
        };
    }

    public function logout(): string
    {
        if ($this->csrf->validRequest()) {
            $this->auth->logout();
        }
        return $this->redirect('/admin/login');
    }

    public function dashboard(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $dbVersion = $this->migrator->serverVersion();
        $round = $this->game?->rounds()->current();
        return $this->view->render('admin/dashboard', [
            'title' => 'Admin',
            'flash' => $this->session->takeFlash(),
            'version' => Version::VERSION,
            'migrations' => $this->migrator->status(),
            'tasks' => $this->scheduler->status(),
            'cronAge' => $this->scheduler->cronAge(),
            'log' => $this->scheduler->recentLog(15),
            'phpVersion' => PHP_VERSION,
            'dbVersion' => $dbVersion,
            'dbUnsupported' => Database::unsupportedServer($dbVersion),
            'playable' => $this->game !== null,
            // every engine family with the game a switch to it starts with (null: none, so it cannot be switched to)
            'families' => $this->familyStarts(),
            'round' => $round,
            'plannedEnd' => $this->game?->rounds()->plannedEnd(),
            // the round modifiers to pick from while no round runs, and the ones the running round was started with
            'modifiers' => $this->game !== null && $round === null ? $this->game->roundModifiers() : [],
            'roundModifiers' => $this->game !== null && $round !== null ? $this->game->roundModifiersOf($round['round_id']) : [],
            // the goals and seasons to pick from while no round runs, and the running round's own
            'goals' => $this->game !== null && $round === null ? $this->game->roundGoals() : [],
            'seasons' => $this->game !== null && $round === null ? $this->game->roundSeasons() : [],
            'roundGoal' => $this->game !== null && $round !== null ? $this->game->roundGoalOf($round['round_id']) : null,
            'roundSeason' => $this->game !== null && $round !== null ? $this->game->roundSeasonOf($round['round_id']) : null,
            'now' => time(),
            // the name a round started by hand is offered, and the one the admin set for the next round (null: none)
            'suggestedName' => $this->game !== null && $round === null ? $this->game->rounds()->nextName() : '',
            'nextName' => $this->game?->rounds()->nextNameSet(),
            'past' => array_map(static fn(array $r): array => $r + ['ruleset_name' => Rulesets::name($r['ruleset'])],
                $this->game?->rounds()->past(20) ?? []),
        ]);
    }

    /** @return array<string,?array<string,mixed>> each engine family's key => the config of the game a switch to it starts with, or null */
    private function familyStarts(): array
    {
        $verify = (bool)($this->config['rulesets']['verify'] ?? true);
        $out = [];
        foreach (array_keys(GameFamilies::all()) as $family) {
            $out[(string)$family] = Rulesets::starting((string)$family, $verify);
        }
        return $out;
    }

    public function migrate(): string
    {
        if (($guard = $this->guardPost()) !== null) {
            return $guard;
        }
        $result = $this->migrator->migrate();
        $count = count($result['applied']);
        $this->session->flash(
            $result['success']
                ? ($count === 0 ? 'Nothing to apply: the database is up to date.' : "Applied $count migration(s): " . implode(', ', $result['applied']) . '.')
                : 'Migration failed: ' . ($result['error'] ?? 'unknown error'),
            $result['success'] ? 'ok' : 'error'
        );
        return $this->redirect('/admin');
    }

    /**
     * Start a round now: name, length in days (the end date, when the ruleset names a set end day), the round modifiers
     * ticked and a goal with its number, which the game checks as a whole before the round begins. A season picked
     * replaces the length, modifiers and goal (and a tournament's sign-up window comes first).
     */
    public function startRound(): string
    {
        if (($guard = $this->guardPost()) !== null) {
            return $guard;
        }
        if ($this->game === null) {
            $this->session->flash('This ruleset is not a whole game yet, so no round can start.', 'error');
            return $this->redirect('/admin');
        }
        try {
            $goal = RoundService::parseGoal($_POST['goal'] ?? '');
            if ($goal !== null) {
                $goal['target'] = $_POST['goal_target'] ?? null;
            }
            $season = trim((string)($_POST['season'] ?? ''));
            $id = $this->game->rounds()->start((string)($_POST['name'] ?? ''), isset($_POST['days']) ? (int)$_POST['days'] : null,
                RoundService::keys(is_array($_POST['modifiers'] ?? null) ? $_POST['modifiers'] : []), $goal, $season === '' ? null : $season);
            $this->session->flash($this->game->rounds()->tournament($id)
                ? 'The tournament is open for sign-up. It starts ' . gmdate('Y-m-d H:i', (int)($this->game->rounds()->details($id)['starts_at'] ?? 0)) . ' UTC.'
                : 'The round has started.');
        } catch (GameError $e) {
            $this->session->flash(match ($e->key) {
                'round_active' => 'A round is already running.',
                'bad_round_name' => 'A round name is 1 to ' . RoundNames::MAX . ' characters.',
                'bad_round_modifiers' => 'The round was not started: those round modifiers do not work here (' . (string)($e->params['detail'] ?? '') . ').',
                'bad_round_goal' => 'The round was not started: that goal does not work here (' . (string)($e->params['detail'] ?? '') . ').',
                'bad_round_season' => 'The round was not started: that season does not work here (' . (string)($e->params['detail'] ?? '') . ').',
                default => 'A round lasts 1 to 365 days.',
            }, 'error');
        }
        return $this->redirect('/admin');
    }

    /**
     * Rename a round, the running one or a past one (the form's `name`). A name another round has takes this round's number.
     * The change goes in the admin log. Needs the admin role.
     */
    public function renameRound(string $id): string
    {
        if (($guard = $this->guardPost()) !== null) {
            return $guard;
        }
        try {
            if ($this->game === null || preg_match('/^\d{1,9}$/', $id) !== 1) {
                throw new GameError('no_such_round');
            }
            $change = $this->game->rounds()->rename((int)$id, (string)($_POST['name'] ?? ''),
                fn(Database $db, int $roundId, string $from, string $to) => $this->log?->record(0, 'round.rename',
                    ['round_id' => $roundId, 'name' => ['from' => $from, 'to' => $to]], '', self::clientAddress($this->config, $_SERVER), $this->auth->userId()));
            $this->session->flash($change['from'] === $change['to'] ? 'The round keeps its name.' : 'The round is now called ' . $change['to'] . '.');
        } catch (GameError $e) {
            $this->session->flash($e->key === 'bad_round_name' ? 'A round name is 1 to ' . RoundNames::MAX . ' characters.' : 'There is no such round.', 'error');
        }
        return $this->redirect('/admin');
    }

    /**
     * Name the round that starts next (the form's `name`; empty clears it). The next round, started by hand or on its own,
     * takes the name and clears it. The change goes in the admin log. Needs the admin role.
     */
    public function nextRoundName(): string
    {
        if (($guard = $this->guardPost()) !== null) {
            return $guard;
        }
        if ($this->game === null) {
            $this->session->flash('This ruleset is not a whole game yet, so no round can start.', 'error');
            return $this->redirect('/admin');
        }
        try {
            $rounds = $this->game->rounds();
            $before = $rounds->nextNameSet();
            $after = $rounds->setNextName((string)($_POST['name'] ?? ''));
            if ($before !== $after) {
                $this->log?->record(0, 'round.next_name', ['name' => ['from' => $before, 'to' => $after]], '',
                    self::clientAddress($this->config, $_SERVER), $this->auth->userId());
            }
            $this->session->flash($after === null ? 'The next round will be named from the lists, or by the pattern.' : 'The next round will be called ' . $after . '.');
        } catch (GameError) {
            $this->session->flash('A round name is 1 to ' . RoundNames::MAX . ' characters.', 'error');
        }
        return $this->redirect('/admin');
    }

    /** End the running round now: its standings and Hall of Fame are kept, its play data cleared. */
    public function endRound(string $id): string
    {
        if (($guard = $this->guardPost()) !== null) {
            return $guard;
        }
        $ended = $this->game !== null && preg_match('/^\d{1,9}$/', $id) === 1 && $this->game->rounds()->end((int)$id);
        $this->session->flash($ended ? 'The round has ended. Its results are in the Hall of Fame.' : 'That round is not running.',
            $ended ? 'ok' : 'error');
        return $this->redirect('/admin');
    }

    public function runTask(string $name): string
    {
        if (($guard = $this->guardPost()) !== null) {
            return $guard;
        }
        $result = $this->scheduler->forceRun($name);
        $this->session->flash(
            $result['status'] === 'success'
                ? "Ran $name: " . (is_scalar($result['result']) ? (string)$result['result'] : json_encode($result['result']))
                : "Could not run $name: " . ($result['error'] ?? $result['reason'] ?? $result['status']),
            $result['status'] === 'success' ? 'ok' : 'error'
        );
        return $this->redirect('/admin');
    }

    // ------------------------------------------------------------------ helpers

    private function loginAsPlayer(): string
    {
        $outcome = $this->auth->attemptAsPlayer((string)($_POST['own_password'] ?? ''), self::clientAddress($this->config, $_SERVER));
        return match ($outcome) {
            'ok' => $this->redirect('/admin'),
            'throttled' => $this->loginError('Too many failed attempts. Wait 15 minutes and try again.', 429),
            'no_player' => $this->loginError('Sign in to the game first, then come back here.', 403),
            'no_role' => $this->loginError('This player is not an admin.', 403),
            default => $this->loginError('That is not your password.', 401),
        };
    }

    private function loginError(string $error, int $status): string
    {
        http_response_code($status);
        return $this->loginPage($error);
    }

    /** The sign-in page: the server password always, and the player admin's form while a player with a role is signed in to the game. */
    private function loginPage(?string $error): string
    {
        return $this->view->render('admin/login', ['title' => 'Admin sign-in', 'error' => $error, 'candidate' => $this->auth->candidate()]);
    }

    /**
     * The client's address. Behind a proxy such as Cloudflare, security.client_ip_header names the header holding the
     * real one (HTTP_CF_CONNECTING_IP); it is off by default, because anyone can send that header to a server that
     * is not behind the proxy.
     */
    public static function clientAddress(array $config, array $server): string
    {
        $header = (string)($config['security']['client_ip_header'] ?? '');
        if ($header !== '') {
            $forwarded = trim((string)($server[$header] ?? ''));
            if (filter_var($forwarded, FILTER_VALIDATE_IP) !== false) {
                return $forwarded;
            }
        }
        return (string)($server['REMOTE_ADDR'] ?? 'unknown');
    }
}
