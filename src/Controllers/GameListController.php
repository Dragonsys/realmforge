<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameListing;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/**
 * The admin's Game list page (/admin/game-list, docs/GAME_LIST.md): the opt-in, the description, whether the player count is
 * public and the list's address (GameListSettings), and, while the game is listed, the listing as it will be published with the
 * Join and Leave links. The links are plain navigation to the list: the game sends nothing there itself.
 */
final class GameListController extends AdminPage
{
    /** @param ?string $baseUrl the game's address (GameListing::baseUrl()), or null when it is not known */
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private GameListSettings $settings,
        private GameListing $listing,
        private ?string $baseUrl,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    public function form(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        return $this->render($this->settings->get(), []);
    }

    public function save(): string
    {
        if (($guard = $this->guardPost('/admin/game-list')) !== null) {
            return $guard;
        }
        $problems = $this->settings->save($_POST);
        if ($problems === []) {
            $this->session->flash($this->settings->listed() ? 'The game list settings are saved. Use the Join link to add the game to the list.'
                : 'The game list settings are saved. The game is not listed.');
            return $this->redirect('/admin/game-list');
        }
        http_response_code(422);
        return $this->render([
            'enabled' => isset($_POST['enabled']),
            'description' => is_string($_POST['description'] ?? null) ? $_POST['description'] : '',
            'show_players' => isset($_POST['show_players']),
            'address' => is_string($_POST['address'] ?? null) ? $_POST['address'] : '',
        ], $problems);
    }

    /**
     * @param array{enabled:bool, description:string, show_players:bool, address:string} $values what the form shows
     * @param array<string,string> $problems
     */
    private function render(array $values, array $problems): string
    {
        $stored = $this->settings->get();
        $list = $problems === [] && $this->settings->listed($stored) && $this->baseUrl !== null;
        return $this->view->render('admin/game_list', [
            'title' => 'Game list',
            'flash' => $this->session->takeFlash(),
            'values' => $values,
            'problems' => $problems,
            'max' => GameListSettings::DESCRIPTION_MAX,
            'defaultAddress' => GameListSettings::DEFAULT_ADDRESS,
            'gameUrl' => $this->baseUrl,
            'listed' => $this->settings->listed($stored),
            'json' => $list ? $this->listing->json(true) : null,
            'joinUrl' => $list ? GameListing::link($stored['address'], 'join', (string)$this->baseUrl) : null,
            'leaveUrl' => $this->baseUrl === null ? null : GameListing::link($stored['address'], 'leave', $this->baseUrl),
        ]);
    }
}
