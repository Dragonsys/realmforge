<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\AdminLog;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Traders\Game;

/**
 * The admin's Universe page of a Traders game (/admin/universe): what the running round's universe is (its sectors, links and zones),
 * a button that makes it when the round has none, and one that makes it again. Making it again works only while no ship stands in it (a
 * POST with the form token). Each is one transaction, and each is written in the admin log (`universe.create`, `universe.regenerate`)
 * in that same transaction. The map itself, with every sector drawn, is the core's /admin/map.
 */
final class AdminUniverseController extends AdminPage
{
    /** @param array<string,mixed> $config the server settings */
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private Game $game,
        private Lang $lang,
        private AdminLog $log,
        private array $config,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    public function index(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $round = $this->game->rounds()->current();
        $universe = $round === null ? null : $this->game->universe->summary($round['round_id']);
        return $this->view->render('admin/universe', ['title' => 'Universe', 'flash' => $this->session->takeFlash(), 'round' => $round,
            'summary' => $universe, 'canRegenerate' => $round !== null && $universe !== null && !$this->game->universe->locked($round['round_id'])]);
    }

    /** Make the universe of a round that has none. */
    public function create(): string
    {
        if (($guard = $this->guardPost('/admin/universe')) !== null) {
            return $guard;
        }
        $round = $this->game->rounds()->current();
        try {
            if ($round === null) {
                throw new GameError('no_round');
            }
            $made = $this->game->universe->create($round['round_id'], fn(array $after) => $this->log->record(0, 'universe.create',
                ['round_id' => $round['round_id'], 'sectors' => $after['sectors'], 'links' => $after['links']], '', $this->address(), $this->auth->userId()));
            $this->session->flash('The universe was made: ' . $made['sectors'] . ' sectors and ' . $made['links'] . ' warp links.');
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect('/admin/universe');
    }

    /** Make the universe again, before any ship has joined. */
    public function regenerate(): string
    {
        if (($guard = $this->guardPost('/admin/universe')) !== null) {
            return $guard;
        }
        $round = $this->game->rounds()->current();
        try {
            if ($round === null) {
                throw new GameError('no_round');
            }
            $made = $this->game->universe->regenerate($round['round_id'], fn(array $before, array $after) => $this->log->record(0, 'universe.regenerate',
                ['round_id' => $round['round_id'], 'sectors' => ['from' => $before['sectors'], 'to' => $after['sectors']],
                    'links' => ['from' => $before['links'], 'to' => $after['links']]], '', $this->address(), $this->auth->userId()));
            $this->session->flash('The universe was made again: ' . $made['sectors'] . ' sectors and ' . $made['links'] . ' warp links.');
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect('/admin/universe');
    }

    private function address(): string
    {
        return AdminController::clientAddress($this->config, $_SERVER);
    }
}
