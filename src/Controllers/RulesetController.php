<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\BackupService;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Images;
use RealmForge\Core\RoundHooks;
use RealmForge\Core\Rulesets;
use RealmForge\Core\RulesetSwitch;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/** The admin panel's ruleset page: which ruleset the server runs, the others it could run, and the switch. */
final class RulesetController extends AdminPage
{
    private string $current;

    /**
     * @param array<string,mixed> $config the server settings
     * @param array<string,mixed> $ruleset the running ruleset's config
     */
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private RulesetSwitch $switch,
        private BackupService $backups,
        private array $config,
        private array $ruleset,
        private ?RoundHooks $game,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
        $this->current = (string)$ruleset['key'];
    }

    public function index(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        [$offered, $problems] = Rulesets::offered((bool)($this->config['rulesets']['verify'] ?? true));
        $others = array_diff_key($offered, [$this->current => true]);
        $blocked = $others === [] ? [] : $this->switch->problems($this->current, (string)array_key_first($others));
        return $this->view->render('admin/ruleset', [
            'title' => 'Ruleset',
            'flash' => $this->session->takeFlash(),
            'current' => $this->current,
            'running' => $this->ruleset,
            'others' => $others,
            'problems' => array_diff_key($problems, [$this->current => true]),
            'ownProblems' => $problems[$this->current] ?? [],
            'imageWarnings' => Images::warnings($this->current, $this->ruleset['images'] ?? null),
            'roundRunning' => $blocked !== [] && str_starts_with($blocked[0], 'the round'),
            'lastBackup' => $this->backups->list()[0] ?? null,
        ]);
    }

    public function switch(): string
    {
        if (($back = $this->guardPost('/admin/ruleset')) !== null) {
            return $back;
        }
        // only a key from the installed packages is used: the form's text never reaches a folder path
        $to = $this->switch->installedKey((string)($_POST['ruleset'] ?? ''));
        if ($to === null) {
            $this->session->flash('The server cannot switch because there is no ruleset package with that key.', 'error');
            return $this->redirect('/admin/ruleset');
        }
        if (($_POST['confirm'] ?? '') !== '1') {
            $this->session->flash('Tick the box to confirm that the game world will be recreated.', 'error');
            return $this->redirect('/admin/ruleset');
        }
        try {
            $done = $this->switch->run($this->current, $to, $this->game);
        } catch (GameError $e) {
            $this->session->flash('The server cannot switch: ' . (string)($e->params['reason'] ?? $e->key) . '.', 'error');
            return $this->redirect('/admin/ruleset');
        } catch (\RuntimeException $e) {
            $this->session->flash($e->getMessage(), 'error');
            return $this->redirect('/admin/ruleset');
        }
        $name = (string)(Rulesets::all()[$to]['name'] ?? $to);
        $this->session->flash("The server now runs $name. " . count($done['applied']) . ' migration(s) applied'
            . ($done['modules_off'] === [] ? '' : ', and these modules were switched off: ' . implode(', ', $done['modules_off']))
            . '. Start a round when you are ready.');
        return $this->redirect('/admin');
    }
}
