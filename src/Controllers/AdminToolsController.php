<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\Announcements;
use RealmForge\Core\BackupService;
use RealmForge\Core\Csrf;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameError;
use RealmForge\Core\Players;
use RealmForge\Core\RoundNames;
use RealmForge\Core\RoundService;
use RealmForge\Core\Session;
use RealmForge\Core\Settings;
use RealmForge\Core\Themes;
use RealmForge\Core\View;

/** The admin pages besides the dashboard: players and bans, announcements, settings, and backups. */
final class AdminToolsController extends AdminPage
{
    private const PER_PAGE = 50;

    /** @param array<string,mixed> $config the settings in force (stored settings included) */
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private Settings $settings,
        private Announcements $announcements,
        private BackupService $backups,
        private array $config,
        private ?Players $players = null,
        private ?FamilyGame $game = null,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    // ------------------------------------------------------------------ players

    public function players(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $search = trim((string)($_GET['q'] ?? ''));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $total = $this->players?->count($search) ?? 0;
        return $this->view->render('admin/players', [
            'title' => 'Players',
            'flash' => $this->session->takeFlash(),
            'search' => $search,
            'page' => $page,
            'pages' => max(1, (int)ceil($total / self::PER_PAGE)),
            'total' => $total,
            'rows' => $this->players?->list($search, self::PER_PAGE, ($page - 1) * self::PER_PAGE) ?? [],
            'playable' => $this->players !== null,
        ]);
    }

    // ------------------------------------------------------------------ announcements

    public function announcements(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        return $this->view->render('admin/announcements', [
            'title' => 'Announcements',
            'flash' => $this->session->takeFlash(),
            'rows' => $this->announcements->all(),
            'now' => time(),
        ]);
    }

    public function postAnnouncement(): string
    {
        if (($guard = $this->guardPost('/admin/announcements')) !== null) {
            return $guard;
        }
        $hours = trim((string)($_POST['hours'] ?? ''));
        try {
            $this->announcements->post((string)($_POST['message'] ?? ''),
                $hours === '' ? null : (preg_match('/^\d{1,5}$/', $hours) === 1 ? (int)$hours : 0));
            $this->session->flash('The announcement is up.');
        } catch (GameError $e) {
            $this->session->flash($e->key === 'bad_hours' ? 'Show it for 1 to 8760 hours, or leave the hours blank.'
                : 'An announcement is 1 to 500 characters.', 'error');
        }
        return $this->redirect('/admin/announcements');
    }

    public function deleteAnnouncement(string $id): string
    {
        if (($guard = $this->guardPost('/admin/announcements')) !== null) {
            return $guard;
        }
        $this->announcements->delete(self::id($id));
        $this->session->flash('The announcement is gone.');
        return $this->redirect('/admin/announcements');
    }

    // ------------------------------------------------------------------ settings

    public function settingsForm(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        return $this->renderSettings(Settings::current($this->config), []);
    }

    public function saveSettings(): string
    {
        if (($guard = $this->guardPost('/admin/settings')) !== null) {
            return $guard;
        }
        if (isset($_POST['reset'])) {
            $this->settings->reset();
            $this->session->flash('The stored settings are cleared, so the config files apply again.');
            return $this->redirect('/admin/settings');
        }
        $problems = $this->roundChoiceProblems() + $this->roundNameProblems() + $this->themeChoiceProblems();
        $problems = $problems !== [] ? $problems : $this->settings->save($_POST);
        if ($problems === []) {
            $this->session->flash('Settings saved.');
            return $this->redirect('/admin/settings');
        }
        $values = [];
        foreach (array_keys(Settings::EDITABLE) as $name) {
            $values[$name] = $_POST[str_replace('.', '__', $name)] ?? null;
        }
        http_response_code(422);
        return $this->renderSettings($values, $problems);
    }

    /**
     * The problems with the round choices of rounds that start on their own, when the game cannot start a round with what
     * was typed: rounds.season (one of the ruleset's seasons, which replaces the modifiers and goal), otherwise
     * rounds.modifiers and rounds.goal (a key, or `key:target`). They are checked as a whole now, so a round that
     * starts on its own is not refused later.
     * @return array<string,string>
     */
    private function roundChoiceProblems(): array
    {
        if ($this->game === null) {
            return [];
        }
        $rounds = $this->game->rounds();
        $problems = [];
        $season = trim((string)($_POST['rounds__season'] ?? ''));
        $goal = RoundService::parseGoal($_POST['rounds__goal'] ?? '');
        $check = static function (callable $run) use (&$problems): void {
            try {
                $run();
            } catch (GameError $e) {
                $problems[$e->key === 'bad_round_season' ? 'rounds.season' : ($e->key === 'bad_round_goal' ? 'rounds.goal' : 'rounds.modifiers')]
                    = 'cannot be used here: ' . (string)($e->params['detail'] ?? $e->key);
            }
        };
        if ($season !== '') {
            $check(static fn() => $rounds->checkSeason($season));
            return $problems;
        }
        $keys = RoundService::keys($_POST['rounds__modifiers'] ?? '');
        if ($keys !== []) {
            $check(static fn() => $rounds->checkModifiers($keys));
        }
        if ($goal !== null) {
            $check(static fn() => $rounds->checkGoal($goal['key'], $goal['target']));
        }
        return $problems;
    }

    /**
     * The problems with the names for rounds that start on their own: every line of rounds.names is 1 to 64 characters, and
     * the order is in_order or random (empty is in_order).
     * @return array<string,string>
     */
    private function roundNameProblems(): array
    {
        $problems = [];
        $problem = RoundNames::listProblem((string)($_POST['rounds__names'] ?? ''));
        if ($problem !== null) {
            $problems['rounds.names'] = $problem;
        }
        if (!in_array(trim((string)($_POST['rounds__name_order'] ?? '')), ['', RoundNames::IN_ORDER, RoundNames::RANDOM], true)) {
            $problems['rounds.name_order'] = 'must be in_order or random';
        }
        return $problems;
    }

    /**
     * The problems with the theme settings: every key of themes.offered and themes.default must be one of the ruleset's
     * themes, and the default must be among those offered. A ruleset with no themes takes neither.
     * @return array<string,string>
     */
    private function themeChoiceProblems(): array
    {
        $known = $this->themeKeys();
        $offered = Themes::keyList($_POST['themes__offered'] ?? '');
        $default = trim((string)($_POST['themes__default'] ?? ''));
        $problems = [];
        foreach ($offered as $key) {
            if (!in_array($key, $known, true)) {
                $problems['themes.offered'] = "$key is not a theme of this ruleset" . ($known === [] ? ' (it has none)' : ' (' . implode(', ', $known) . ')');
                break;
            }
        }
        if ($default !== '' && !in_array($default, $known, true)) {
            $problems['themes.default'] = "$default is not a theme of this ruleset" . ($known === [] ? ' (it has none)' : ' (' . implode(', ', $known) . ')');
        } elseif ($default !== '' && $offered !== [] && !in_array($default, $offered, true) && !isset($problems['themes.offered'])) {
            $problems['themes.default'] = "$default is not among the offered themes";
        }
        return $problems;
    }

    /** The keys of the running ruleset's themes. @return list<string> */
    private function themeKeys(): array
    {
        return $this->game === null ? [] : (new Themes($this->game->theme()))->keys();
    }

    /** @param array<string,mixed> $values @param array<string,string> $problems */
    private function renderSettings(array $values, array $problems): string
    {
        return $this->view->render('admin/settings', [
            'title' => 'Settings',
            'flash' => $this->session->takeFlash(),
            'editable' => Settings::EDITABLE,
            'themeKeys' => $this->themeKeys(),
            'values' => $values,
            'stored' => $this->settings->stored(),
            'problems' => $problems,
        ]);
    }

    // ------------------------------------------------------------------ backups

    public function backups(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        return $this->view->render('admin/backups', [
            'title' => 'Backups',
            'flash' => $this->session->takeFlash(),
            'files' => $this->backups->list(),
            'running' => $this->backups->running(),
            'error' => $this->backups->lastError(),
            'enabled' => $this->backups->enabled(),
            'settings' => (array)($this->config['backups'] ?? []),
            'uploadMb' => max(1, (int)(((array)($this->config['backups'] ?? []))['restore_max_mb'] ?? 256)),
        ]);
    }

    /** Start a backup now; the backup task writes it in the background. */
    public function startBackup(): string
    {
        if (($guard = $this->guardPost('/admin/backups')) !== null) {
            return $guard;
        }
        try {
            $this->backups->start();
            $this->session->flash('A backup has started. It is listed here once it is finished.');
        } catch (\RuntimeException $e) {
            $this->session->flash($e->getMessage(), 'error');
        }
        return $this->redirect('/admin/backups');
    }

    public function deleteBackup(string $name): string
    {
        if (($guard = $this->guardPost('/admin/backups')) !== null) {
            return $guard;
        }
        $this->session->flash($this->backups->delete($name) ? 'The backup is deleted.' : 'There is no such backup.',
            'ok');
        return $this->redirect('/admin/backups');
    }

    /** Send a finished backup as a download. */
    public function download(string $name): ?string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $path = $this->backups->path($name);
        if ($path === null) {
            http_response_code(404);
            return $this->view->render('error', ['title' => 'Not found', 'message' => 'There is no such backup.']);
        }
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        return null;
    }

    private static function id(string $id): int
    {
        return preg_match('/^\d{1,9}$/', $id) === 1 ? (int)$id : 0;
    }
}
