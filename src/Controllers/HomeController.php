<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\FamilyGame;
use RealmForge\Core\View;

/** The public pages: the front page, the rankings and the news feed. */
class HomeController
{
    /** @param ?FamilyGame $game null while the server's ruleset is not a whole game yet */
    public function __construct(private View $view, private ?FamilyGame $game = null) {}

    public function index(): string
    {
        $round = $this->game?->rounds()->current();
        return $this->view->render('home', [
            'playable' => $this->game !== null,
            'round' => $round,
            'top' => $round === null ? [] : $this->game->rankings($round['round_id'], 10),
        ]);
    }

    public function rankings(): string
    {
        $round = $this->game?->rounds()->current();
        return $this->view->render('rankings', [
            'title' => 'Rankings',
            'round' => $round,
            'rows' => $round === null ? [] : $this->game->rankings($round['round_id'], 500),
        ]);
    }

    public function news(): string
    {
        $round = $this->game?->rounds()->current();
        return $this->view->render('news', [
            'title' => 'News',
            'round' => $round,
            'items' => $round === null ? [] : $this->game->news()->feed($round['round_id'], 100),
        ]);
    }
}
