<?php

declare(strict_types=1);

namespace Realmforge\Controllers;

use Realmforge\Core\View;
use Realmforge\Engine\Game;

/** The public pages: the front page, the rankings and the news feed. */
class HomeController
{
    /** @param ?Game $game null while the server's ruleset is not a whole game yet */
    public function __construct(private View $view, private ?Game $game = null) {}

    public function index(): string
    {
        $round = $this->game?->rounds->current();
        return $this->view->render('home', [
            'playable' => $this->game !== null,
            'round' => $round,
            'top' => $round === null ? [] : $this->game->store->rankings($round['round_id'], 10),
        ]);
    }

    public function rankings(): string
    {
        $round = $this->game?->rounds->current();
        return $this->view->render('rankings', [
            'title' => 'Rankings',
            'round' => $round,
            'rows' => $round === null ? [] : $this->game->store->rankings($round['round_id'], 500),
        ]);
    }

    public function news(): string
    {
        $round = $this->game?->rounds->current();
        return $this->view->render('news', [
            'title' => 'News',
            'round' => $round,
            'items' => $round === null ? [] : $this->game->news->feed($round['round_id'], 100),
        ]);
    }
}
