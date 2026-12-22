<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\ApiTokens;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/** The player's API tokens: make one (shown once), see when each was last used, and delete one. */
final class TokenController
{
    public function __construct(
        private View $view,
        private PlayerAuth $auth,
        private ApiTokens $tokens,
        private Csrf $csrf,
        private Session $session,
        private Lang $lang,
    ) {}

    public function index(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        $new = $this->session->get('_new_token');
        $this->session->remove('_new_token');
        return $this->view->render('player/tokens', [
            'title' => $this->lang->page('tokens'),
            'flash' => $this->session->takeFlash(),
            'tokens' => $this->tokens->list($player['user_id']),
            'newToken' => is_string($new) ? $new : null,
            'max' => ApiTokens::MAX_PER_PLAYER,
        ]);
    }

    public function create(): string
    {
        if (($back = $this->check()) !== null) {
            return $back;
        }
        try {
            $made = $this->tokens->create((int)$this->auth->id(), (string)($_POST['name'] ?? ''));
            $this->session->set('_new_token', $made['token']);
            $this->session->flash('Your new token is below. Copy it now, because it will not be shown again.');
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect('/account/tokens');
    }

    public function delete(string $id): string
    {
        if (($back = $this->check()) !== null) {
            return $back;
        }
        $gone = preg_match('/^\d{1,9}$/', $id) === 1 && $this->tokens->revoke((int)$this->auth->id(), (int)$id);
        $this->session->flash($gone ? 'The token is deleted, so programs using it will stop working.' : 'There is no such token.',
            $gone ? 'ok' : 'error');
        return $this->redirect('/account/tokens');
    }

    /** A redirect when the player is signed out or the form expired, otherwise null. */
    private function check(): ?string
    {
        if ($this->auth->player() === null) {
            return $this->redirect('/login');
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash($this->lang->t('error.form_expired'), 'error');
            return $this->redirect('/account/tokens');
        }
        return null;
    }

    private function redirect(string $to): string
    {
        header('Location: ' . $to, true, 303);
        return '';
    }
}
