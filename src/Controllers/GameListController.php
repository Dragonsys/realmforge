<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameListing;
use RealmForge\Core\GameListRegistrar;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/**
 * The admin's Game list page (/admin/game-list, docs/GAME_LIST.md): the opt-in, the description, whether the player count and the
 * active player count are public (a switch each) and the list's address (GameListSettings), and, while the game is listed, the listing as it will be published, how the
 * game's registration with the list went (GameListRegistrar: it registers when the listing is turned on or saved while on,
 * unregisters when it is turned off, can register again on the admin's click, and updates the list by itself when a round
 * starts, ends or is renamed or the ruleset is switched) and the manual Join and Leave links.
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
        private GameListRegistrar $registrar,
        private ?string $baseUrl,
        private string $rulesetKey,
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
        $before = $this->settings->get();
        $problems = $this->settings->save($_POST);
        if ($problems === []) {
            // the save has committed; what the list says never undoes it
            $result = $this->registrar->afterSave($before, $this->settings->get());
            $saved = 'The game list settings are saved.';
            if ($result === null) {
                $this->session->flash($saved . ' The game is not listed.');
            } else {
                $this->session->flash($saved . ' ' . GameListRegistrar::describe($result), $result['ok'] ? 'ok' : 'error');
            }
            return $this->redirect('/admin/game-list');
        }
        http_response_code(422);
        return $this->render([
            'enabled' => isset($_POST['enabled']),
            'description' => is_string($_POST['description'] ?? null) ? $_POST['description'] : '',
            'show_players' => isset($_POST['show_players']),
            'show_active_players' => isset($_POST['show_active_players']),
            'address' => is_string($_POST['address'] ?? null) ? $_POST['address'] : '',
        ], $problems);
    }

    /** Tell the list about the game again (the "Register again" button), for a game that is listed. */
    public function register(): string
    {
        if (($guard = $this->guardPost('/admin/game-list')) !== null) {
            return $guard;
        }
        $stored = $this->settings->get();
        if (!$this->settings->listed($stored)) {
            $this->session->flash('The game is not listed, so there is nothing to register. Turn the listing on and save it first.', 'error');
            return $this->redirect('/admin/game-list');
        }
        $result = $this->registrar->register($stored['address']);
        $this->session->flash(GameListRegistrar::describe($result), $result['ok'] ? 'ok' : 'error');
        return $this->redirect('/admin/game-list');
    }

    /**
     * @param array{enabled:bool, description:string, show_players:bool, show_active_players:bool, address:string} $values what the form shows
     * @param array<string,string> $problems
     */
    private function render(array $values, array $problems): string
    {
        $stored = $this->settings->get();
        $list = $problems === [] && $this->settings->listed($stored) && $this->baseUrl !== null;
        $last = $this->registrar->last();
        return $this->view->render('admin/game_list', [
            'title' => 'Game list',
            'flash' => $this->session->takeFlash(),
            'values' => $values,
            'problems' => $problems,
            'max' => GameListSettings::DESCRIPTION_MAX,
            'defaultAddress' => GameListSettings::DEFAULT_ADDRESS,
            'gameUrl' => $this->baseUrl,
            'listed' => $this->settings->listed($stored),
            'skipReason' => $this->registrar->skipReason(),
            'result' => $last === null ? null : ['ok' => $last['ok'], 'text' => GameListRegistrar::describe($last)],
            'onListUrl' => $last !== null && $last['ok'] && $last['action'] === 'register' && $last['list'] === $stored['address']
                && $this->settings->listed($stored) ? $stored['address'] . '/' . GameListing::ENGINE_KEY . '/' . $this->rulesetKey : null,
            'json' => $list ? $this->listing->json(true) : null,
            'joinUrl' => $list ? GameListing::link($stored['address'], 'join', (string)$this->baseUrl) : null,
            'leaveUrl' => $this->baseUrl === null ? null : GameListing::link($stored['address'], 'leave', $this->baseUrl),
        ]);
    }
}
