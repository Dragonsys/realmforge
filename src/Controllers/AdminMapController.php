<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\AdminLog;
use RealmForge\Core\Csrf;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\Lang;
use RealmForge\Core\MapDrawing;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/**
 * The admin's Map page (/admin/map): the whole round's map, and a button that makes it again. Regenerating works only while
 * the round has no empire (a POST with the form token); after that the game refuses it, since an empire stands somewhere. Making it again
 * is written in the admin log (`map.regenerate`), in the transaction that makes it, when the page is given the log.
 */
final class AdminMapController extends AdminPage
{
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private FamilyGame $game,
        private GameMap $map,
        private Lang $lang,
        private ?AdminLog $log = null,
        /** @var array<string,mixed> the server settings */
        private array $config = [],
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    public function index(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $round = $this->game->rounds()->current();
        $page = ['title' => 'Map', 'flash' => $this->session->takeFlash(), 'round' => $round, 'view' => null, 'drawing' => null,
            'canRegenerate' => false, 'kind' => (string)$this->map->spec()['kind']];
        if ($round === null) {
            return $this->view->render('admin/map', $page);
        }
        $view = $this->map->read($round['round_id'], null, null, true)['map'];   // the admin sees everything, fog or not
        return $this->view->render('admin/map', ['view' => $view, 'drawing' => MapDrawing::draw($view),
            'canRegenerate' => !$this->map->locked($round['round_id'])] + $page);
    }

    public function regenerate(): string
    {
        if (($guard = $this->guardPost('/admin/map')) !== null) {
            return $guard;
        }
        $round = $this->game->rounds()->current();
        if ($round === null) {
            $this->session->flash('No round is running, so there is no map to make again.', 'error');
            return $this->redirect('/admin/map');
        }
        try {
            $this->map->regenerate($round['round_id'], $this->log === null ? null : fn() => $this->log->record(0, 'map.regenerate',
                ['round_id' => $round['round_id']], '', AdminController::clientAddress($this->config, $_SERVER), $this->auth->userId()));
            $this->session->flash('The map was made again.');
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect('/admin/map');
    }
}
