<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\Lang;
use RealmForge\Core\MapDrawing;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\View;

/**
 * The public Map page (/map), for a ruleset with a `map` section: the round's map drawn as an inline SVG, every place a link,
 * and a plain list of the places below it as the text version. `?place=<key>` opens a place's details on the same page, with no
 * script. It reads the map through GameMap::read(), the view the API's GET /api/v1/map reads too, for the signed-in player's own
 * empire (so it can be marked) or for anyone.
 */
final class MapController
{
    public function __construct(
        private View $view,
        private FamilyGame $game,
        private GameMap $map,
        private Lang $lang,
        private PlayerAuth $auth,
    ) {}

    public function show(): string
    {
        $round = $this->game->rounds()->current();
        $page = ['title' => $this->lang->page('map'), 'round' => $round, 'view' => null, 'detail' => null, 'drawing' => null, 'selected' => null];
        if ($round === null) {
            return $this->view->render('map', $page);
        }
        $player = $this->auth->player();
        try {
            $read = $this->map->read($round['round_id'], $player === null ? null : $this->game->mapSubject((int)$player['user_id']),
                (string)($_GET['place'] ?? ''));
        } catch (GameError $e) {
            http_response_code(404);
            return $this->view->render('error', ['title' => 'Not found', 'message' => $this->lang->t('error.' . $e->key, $e->params)]);
        }
        $selected = $read['place']['place']['key'] ?? null;
        return $this->view->render('map', ['view' => $read['map'], 'detail' => $read['place'], 'selected' => $selected,
            'drawing' => MapDrawing::draw($read['map'], $selected)] + $page);
    }
}
