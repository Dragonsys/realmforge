<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\View;
use RealmForge\Orders\Game;

/**
 * The player's page of an Orders game (/orders): the round's open turn and when it is settled, and the player's side. Phase 1 only
 * shows this; the order forms and reports come with the phases after it (docs/ORDERS_PLAN.md).
 */
final class OrdersPagesController
{
    public function __construct(private View $view, private Game $game, private PlayerAuth $auth, private Lang $lang) {}

    public function show(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            header('Location: ' . $this->game->paths()->url('/login'), true, 303);
            return '';
        }
        $round = $this->game->rounds->current();
        $side = $round === null ? null : $this->game->sides->forPlayer($round['round_id'], (int)$player['user_id']);
        return $this->view->render('orders/home', [
            'title' => $this->lang->page('orders'),
            'round' => $round,
            'open' => $round === null ? false : $this->game->rounds->isOpen($round),
            'turn' => $round === null ? null : $this->game->turns->open($round['round_id']),
            'side' => $side === null ? null : $side + ['units' => count($this->game->sides->unitIds($side['side_id']))],
        ]);
    }
}
