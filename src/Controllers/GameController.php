<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Engine\Empire;
use RealmForge\Engine\Game;
use RealmForge\Engine\Limits;
use RealmForge\Engine\TurnService;

/**
 * The player's empire: founding it, the overview page, and every action on it. Each POST checks the form token, the
 * sign-in, the round and the empire, runs one engine service call (one transaction), and redirects back to /empire
 * with the outcome, so a reload never repeats an action.
 */
class GameController
{
    public function __construct(
        private View $view,
        private Game $game,
        private PlayerAuth $auth,
        private Csrf $csrf,
        private Session $session,
        private Lang $lang,
        private ?EmpirePagesController $pages = null,
    ) {}

    public function show(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        $round = $this->game->rounds->current();
        $now = $this->game->clock->now();
        // a tournament's sign-up window: empires are founded, and nothing else is open yet
        $signup = $round !== null && $this->game->rounds->signingUp($round);
        if ($round === null || (!$signup && !$this->game->rounds->isOpen($round))) {
            return $this->view->render('empire/closed', ['title' => $this->lang->page('your_empire'), 'round' => $round, 'now' => $now]);
        }
        $empire = $this->game->store->forPlayer($round['round_id'], $player['user_id']);
        $flash = $this->session->takeFlash();
        if ($signup && $empire !== null) {
            return $this->view->render('empire/waiting', ['title' => $empire->name, 'flash' => $flash, 'round' => $round, 'empire' => $empire,
                'now' => $now]);
        }
        if ($empire !== null && !$empire->inPlay()) {
            return $this->view->render('empire/out', [
                'title' => $empire->name,
                'flash' => $flash,
                'round' => $round,
                'empire' => $empire,
                'restart' => $this->game->defeat->restartInfo($empire),
                'choices' => $this->game->ruleset->newEmpireChoices(),
                'now' => $this->game->clock->now(),
            ] + ($this->pages?->tabs() ?? []));
        }
        if ($empire === null) {
            $closed = $this->game->roundEnd->joinClosed($round['round_id']);
            return $this->view->render('empire/new', [
                'title' => $this->lang->page('found'),
                'flash' => $flash,
                'round' => $round,
                'choices' => $this->game->ruleset->newEmpireChoices(),
                'closed' => $closed === null ? null : $this->lang->t('error.join_closed', $closed),
                'signup' => $signup,
            ]);
        }
        $report = $this->session->get('_report');
        $this->session->remove('_report');
        $money = (string)$this->game->ruleset->resourceWithRole('money');
        $night = [];
        foreach ($this->game->nightly->enabled() ? $this->game->nightly->unseen($empire->id) : [] as $r) {
            foreach ($r['events'] as $ev) {
                $night[] = $this->lang->t('event.' . $ev['event'], (array)$ev['params'] + ['resource' => $money]);
            }
        }
        return $this->view->render('empire/show', $this->overview($empire) + [
            'title' => $empire->name,
            'flash' => $flash,
            'report' => is_array($report) ? $report : [],
            'night' => $night,
            'round' => $round,
        ] + ($this->pages?->tabs() ?? []));
    }

    public function create(): string
    {
        return $this->act(function (array $round, int $userId): void {
            $choices = [];
            foreach (array_keys($this->game->ruleset->newEmpireChoices()) as $choice) {
                $choices[$choice] = (string)($_POST[$choice] ?? '');
            }
            $e = $this->game->empires->create($round['round_id'], $userId, (string)($_POST['name'] ?? ''), $choices);
            $this->session->flash("The realm of {$e->name} is founded. Spend your turns well.");
        }, false, true);
    }

    /** An empire that fell starts again as a new one (defeat.restart). */
    public function restart(): string
    {
        return $this->act(function (array $round, int $userId, Empire $e): void {
            $choices = [];
            foreach (array_keys($this->game->ruleset->newEmpireChoices()) as $choice) {
                $choices[$choice] = (string)($_POST[$choice] ?? '');
            }
            $this->game->defeat->restart($e->id, $choices);
            $this->session->flash($this->lang->t('done.restart'));
        });
    }

    /** The player gives the empire up (defeat.abdicate); the form has a box to confirm. */
    public function abdicate(): string
    {
        return $this->act(function (array $round, int $userId, Empire $e): void {
            $this->game->defeat->abdicate($e->id, (string)($_POST['confirm'] ?? '') === '1');
            $this->session->flash($this->lang->t('done.abdicate'));
        });
    }

    public function turns(): string
    {
        return $this->act(function (array $round, int $userId, Empire $e): void {
            $action = (string)($_POST['action'] ?? '');
            $times = self::count('times');
            $events = $this->game->turns->spend($e->id, $action === '' ? null : $action, $times);
            // Tick events name their items; the money resource is added for the ones that leave it implicit (taxes).
            $money = (string)$this->game->ruleset->resourceWithRole('money');
            $lines = array_map(fn(array $ev): string => $this->lang->t('event.' . $ev['event'], $ev['params'] + ['resource' => $money]), $events);
            $turns = $times * $this->game->turns->cost($action === '' ? null : $action);
            // The report opens with the focus the turns were spent on.
            array_unshift($lines, $action === '' ? $this->lang->t('report.no_focus', ['turns' => $turns])
                : $this->lang->t('report.focus', ['action' => $action, 'turns' => $turns]));
            $this->session->set('_report', $lines);
            $this->session->flash("You spent $turns turn" . ($turns === 1 ? '' : 's') . '.');
        });
    }

    public function build(): string
    {
        return $this->act(function (array $round, int $userId, Empire $e): void {
            $building = (string)($_POST['building'] ?? '');
            $count = self::count('count');
            $after = $this->game->empires->build($e->id, $building, $count);
            $started = count($after->state->queue) > count($e->state->queue);
            $this->session->flash(($started ? 'Started building ' : 'Built ') . $this->lang->number($count) . ' '
                . $this->lang->name($building, 'building') . '.');
        });
    }

    public function train(): string
    {
        return $this->act(function (array $round, int $userId, Empire $e): void {
            $unit = (string)($_POST['unit'] ?? '');
            $count = self::count('count');
            $this->game->military->train($e->id, $unit, $count);
            $this->session->flash('Trained ' . $this->lang->number($count) . ' ' . $this->lang->name($unit, 'unit') . '.');
        });
    }

    public function release(): string
    {
        return $this->act(function (array $round, int $userId, Empire $e): void {
            $unit = (string)($_POST['unit'] ?? '');
            $count = self::count('count');
            $this->game->military->release($e->id, $unit, $count);
            $this->session->flash('Released ' . $this->lang->number($count) . ' ' . $this->lang->name($unit, 'unit') . '.');
        });
    }

    public function buyLand(): string
    {
        return $this->act(function (array $round, int $userId, Empire $e): void {
            $type = (string)($_POST['land_type'] ?? '');
            $acres = self::count('acres');
            $this->game->land->buy($e->id, $type, $acres);
            $this->session->flash('Bought ' . $this->lang->counted($acres, 'acre') . ' of ' . $this->lang->name($type, 'land_type') . '.');
        });
    }

    public function tax(): string
    {
        return $this->act(function (array $round, int $userId, Empire $e): void {
            $rate = self::count('rate', 0);
            $this->game->empires->setTaxRate($e->id, $rate);
            $this->session->flash("The tax rate is now $rate%.");
        });
    }

    // ------------------------------------------------------------------ helpers

    /** Everything the empire page shows. @return array<string,mixed> */
    private function overview(Empire $e): array
    {
        $r = $this->game->ruleset;
        $land = $this->game->land;
        $buildable = [];
        foreach (array_keys($r->buildings()) as $k) {
            $buildable[$k] = $r->cannotBuild($e->state, $k);
        }
        $trainable = [];
        foreach (array_keys($r->units()) as $k) {
            $trainable[$k] = $this->game->military->buyable($k) && $r->mayTrain($e->state, $k);
        }
        return [
            'empire' => $e,
            'rules' => $r,
            'turnsCap' => $this->game->turnsWarning->status($e->turns),
            'clock' => $this->game->turns->clockStatus($e->turns),
            'banks' => $this->game->turns->banks(),
            'ticks' => $this->game->turns->ticks(),
            'reminder' => $this->game->turnsWarning->reminderOn($e->userId),
            'protected' => $this->game->protection->remaining($e),
            'buildable' => $buildable,
            'trainable' => $trainable,
            'supply' => array_filter(array_map(fn(string $k): ?int => $this->game->military->supplyLeft($e->roundId, $k),
                array_combine(array_keys($r->units()), array_keys($r->units()))), static fn(?int $v): bool => $v !== null),
            'turnCosts' => array_map(fn(string $a): int => $this->game->turns->cost($a), array_combine(array_keys($r->actions()), array_keys($r->actions()))),
            'releasable' => array_keys(array_filter($r->landTypes(), static fn(array $t): bool => (bool)($t['release'] ?? false))),
            'maxAtOnce' => TurnService::MAX_AT_ONCE,
            'market' => $land->enabled() ? [
                'price' => $land->price($e),
                'stock' => $land->stock($e->roundId),
                'allowance' => $land->allowance($e),
                'resets' => $land->resetsAt(),
                'starter' => $land->starterLeft($e),
            ] : null,
            'news' => $this->game->news->forSubject($e->roundId, $e->id, 15),
            'money' => $r->resourceWithRole('money'),
            'freeLand' => Limits::usesAcres($r) ? Limits::free($r, $e->state) : null,
            'pools' => $this->game->pools?->amounts($e->roundId),
            'poolDefs' => $this->game->pools?->pools() ?? [],
            'afford' => ['buildings' => $this->game->afford->buildings($e), 'units' => $this->game->afford->units($e),
                'land' => $this->game->afford->land($e)],
            'bonuses' => $this->game->bonuses->of($e),
            'now' => $this->game->clock->now(),
        ];
    }

    /**
     * Check the form, the player, the round and (unless founding) the empire, then run $work; a GameError becomes
     * an error message on the empire page. Founding (with $signup) also works in a tournament's sign-up window.
     */
    private function act(callable $work, bool $needEmpire = true, bool $signup = false): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash($this->lang->t('error.form_expired'), 'error');
            return $this->redirect('/empire');
        }
        try {
            $round = $this->game->rounds->current() ?? throw new GameError('no_round');
            if (!$this->game->rounds->isOpen($round) && !($signup && $this->game->rounds->signingUp($round))) {
                throw new GameError('round_closed');
            }
            if ($needEmpire) {
                $e = $this->game->store->forPlayer($round['round_id'], $player['user_id']) ?? throw new GameError('no_empire');
                $work($round, $player['user_id'], $e);
            } else {
                $work($round, $player['user_id']);
            }
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect('/empire');
    }

    /** A whole number from the form (blank or junk counts as 0, which the services refuse). */
    private static function count(string $field, int $default = 0): int
    {
        $v = trim((string)($_POST[$field] ?? ''));
        return preg_match('/^\d{1,9}$/', $v) === 1 ? (int)$v : $default;
    }

    /** Send the visitor to $to, an engine path such as /empire: the ruleset's own path for it is the one used. */
    private function redirect(string $to): string
    {
        header('Location: ' . $this->game->paths()->url($to), true, 303);
        return '';
    }
}
