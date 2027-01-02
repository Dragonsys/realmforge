<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Traders\Game;

/**
 * What the player's pages of a Traders game share: the page's view, the game and the player, and FormActions with the family's `traders`
 * prefix, which runs a posted form as the JSON API runs the same action.
 */
abstract class TradersController
{
    protected readonly FormActions $forms;

    public function __construct(
        protected View $view,
        protected Game $game,
        protected PlayerAuth $auth,
        Csrf $csrf,
        protected Session $session,
        protected Lang $lang,
    ) {
        $this->forms = new FormActions($auth, $csrf, $session, $lang, $game->paths(), 'traders');
    }
}
