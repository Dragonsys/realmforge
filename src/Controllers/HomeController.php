<?php

declare(strict_types=1);

namespace Realmforge\Controllers;

use Realmforge\Core\View;

/** The front page. Until the engine core (phase 3) it only names the game this server runs. */
class HomeController
{
    public function __construct(private View $view) {}

    public function index(): string
    {
        return $this->view->render('home');
    }
}
