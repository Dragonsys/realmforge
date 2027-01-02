<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\View;
use RealmForge\Traders\Game;
use RealmForge\Traders\Zone;

/**
 * The player's pages of a Traders game. Part 1 of phase 2 has one: the galaxy page (/galaxy), where a signed-in player sees how big the
 * round's universe is and how its zones divide it, with the way to the galaxy map. Ships, and with them the captain's own page, come with
 * part 2, when this page becomes the captain's starting point.
 */
final class TradersPagesController
{
    public function __construct(
        private View $view,
        private Game $game,
        private PlayerAuth $auth,
        private Lang $lang,
    ) {}

    /** The round's universe: its size and its zones. */
    public function galaxy(): string
    {
        if ($this->auth->player() === null) {
            header('Location: ' . $this->game->paths()->url('/login'), true, 303);
            return '';
        }
        $round = $this->game->rounds()->current();
        $summary = $round === null ? null : $this->game->universe->summary($round['round_id']);
        return $this->view->render('traders/galaxy', ['title' => $this->lang->page('galaxy'), 'round' => $round, 'summary' => $summary,
            'zones' => Zone::cases()]);
    }
}
