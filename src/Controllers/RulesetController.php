<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\BackupService;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\GameFamilies;
use RealmForge\Core\Images;
use RealmForge\Core\Lang;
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

    /** The family's readable name (family.<key> in lang/engine/en.php), or its key when the language file has none. */
    private function familyName(string $family): string
    {
        $lang = new Lang($this->current);
        return $lang->has("family.$family") ? $lang->t("family.$family") : $family;
    }

    public function index(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        // only the games of the family the server runs: another family is the Game family card's switch
        $family = (string)($this->ruleset['family'] ?? Rulesets::DEFAULT_FAMILY);
        [, $problems] = Rulesets::offered((bool)($this->config['rulesets']['verify'] ?? true));
        $others = array_diff_key(Rulesets::switchable((bool)($this->config['rulesets']['verify'] ?? true))[$family] ?? [], [$this->current => true]);
        $blocked = $others === [] ? [] : $this->switch->problems($this->current, (string)array_key_first($others));
        return $this->view->render('admin/ruleset', [
            'title' => 'Ruleset',
            'flash' => $this->session->takeFlash(),
            'current' => $this->current,
            'running' => $this->ruleset,
            'familyName' => $this->familyName($family),
            'others' => $others,
            'problems' => array_diff_key($problems, [$this->current => true]),
            'ownProblems' => $problems[$this->current] ?? [],
            'imageWarnings' => Images::warnings($this->current, $this->ruleset['images'] ?? null),
            'roundRunning' => $blocked !== [] && str_starts_with($blocked[0], 'the round'),
            'lastBackup' => $this->backups->list()[0] ?? null,
        ]);
    }

    /**
     * Switch the server: to another game of the family it runs (the Ruleset page's `ruleset`), or to another family (the Game
     * family card's `family`, which the server turns into that family's starting game). The form's own words never reach a folder
     * path: only a key the server offers is used, and a ruleset of another family is refused.
     */
    public function switch(): string
    {
        // the dashboard's family switch posts here too, and wants its answer back on the dashboard
        $asksFamily = (string)($_POST['family'] ?? '') !== '';
        $page = $asksFamily || ($_POST['from'] ?? '') === 'dashboard' ? '/admin' : '/admin/ruleset';
        if (($back = $this->guardPost($page)) !== null) {
            return $back;
        }
        $to = $asksFamily ? $this->startingGame((string)$_POST['family']) : $this->askedGame((string)($_POST['ruleset'] ?? ''));
        if (is_array($to)) {
            $this->session->flash($to[0], 'error');
            return $this->redirect($page);
        }
        if (($_POST['confirm'] ?? '') !== '1') {
            $this->session->flash('Tick the box to confirm that the game world will be recreated.', 'error');
            return $this->redirect($page);
        }
        try {
            $done = $this->switch->run($this->current, $to, $this->game);
        } catch (GameError $e) {
            $this->session->flash('The server cannot switch: ' . (string)($e->params['reason'] ?? $e->key) . '.', 'error');
            return $this->redirect($page);
        } catch (\RuntimeException $e) {
            $this->session->flash($e->getMessage(), 'error');
            return $this->redirect($page);
        }
        $name = (string)($this->switch->targets()[$to]['name'] ?? $to);
        $this->session->flash("The server now runs $name. " . count($done['applied']) . ' migration(s) applied'
            . ($done['modules_off'] === [] ? '' : ', and these modules were switched off: ' . implode(', ', $done['modules_off']))
            . '. Start a round when you are ready.');
        return $this->redirect('/admin');
    }

    /**
     * The key of the game the Ruleset page's form asks for: a package the server has (or a family's offered test ruleset) of the
     * family it runs. A one-item list holds the refusal instead.
     * @return string|list<string>
     */
    private function askedGame(string $asked): string|array
    {
        $asked = Rulesets::canonical($asked);
        $to = $this->switch->installedKey($asked) ?? $this->switch->targetKey($asked);
        if ($to === null) {
            return ['The server cannot switch because there is no ruleset package with that key.'];
        }
        $other = $this->switch->otherFamily($this->current, $to);
        if ($other !== null) {
            return ['The server cannot switch to ' . $to . ': it belongs to the ' . $this->familyName($other[1]) . ' family, and the server runs a game of the '
                . $this->familyName($other[0]) . ' family. Change the game family in the Game family card on the Admin page instead.'];
        }
        return $to;
    }

    /**
     * The key of the game a switch to $family starts with, worked out here again from the family alone. A one-item list holds the
     * refusal when the family is unknown, is the one that runs already, or has nothing to start with.
     * @return string|list<string>
     */
    private function startingGame(string $family): string|array
    {
        if (!isset(GameFamilies::all()[$family])) {
            return ['The server cannot switch because there is no game family with that key.'];
        }
        if ($family === (string)($this->ruleset['family'] ?? Rulesets::DEFAULT_FAMILY)) {
            return ['The server already runs a game of the ' . $this->familyName($family) . ' family. Pick another game of it on the Ruleset page.'];
        }
        return $this->switch->startingKey($family)
            ?? ['The ' . $this->familyName($family) . ' family has no game to start with yet, so the server cannot switch to it.'];
    }
}
