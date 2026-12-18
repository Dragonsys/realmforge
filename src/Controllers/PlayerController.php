<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Hooks;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Players;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/** Player accounts: sign-up, sign-in and sign-out. */
class PlayerController
{
    public function __construct(
        private View $view,
        private PlayerAuth $auth,
        private Players $players,
        private Csrf $csrf,
        private Session $session,
        private Lang $lang,
        private array $config,
        private string $home = '/',
        private ?Hooks $hooks = null,
    ) {}

    public function signupForm(): string
    {
        if ($this->auth->player() !== null) {
            return $this->redirect($this->home);
        }
        return $this->view->render('player/signup', ['title' => 'Sign up', 'error' => null, 'old' => []]);
    }

    public function signup(): string
    {
        $old = ['username' => (string)($_POST['username'] ?? ''), 'email' => (string)($_POST['email'] ?? '')];
        if (!$this->csrf->validRequest()) {
            return $this->signupError($this->lang->t('error.form_expired'), $old, 400);
        }
        $client = AdminController::clientAddress($this->config, $_SERVER);
        if (!$this->auth->maySignUp($client)) {
            return $this->signupError($this->lang->t('error.throttled'), $old, 429);
        }
        $password = (string)($_POST['password'] ?? '');
        if ($password !== (string)($_POST['password_confirm'] ?? '')) {
            return $this->signupError('The two passwords do not match.', $old, 422);
        }
        try {
            $id = $this->players->register($old['username'], $old['email'], $password);
        } catch (GameError $e) {
            return $this->signupError($this->lang->t('error.' . $e->key, $e->params), $old, 422);
        }
        $this->auth->countSignUp($client);
        $this->auth->signIn($id);
        $this->hooks?->fire('player.signup', ['user_id' => $id, 'username' => $old['username']]);
        $this->session->flash('Welcome! Your account is ready.');
        return $this->redirect($this->home);
    }

    public function loginForm(): string
    {
        if ($this->auth->player() !== null) {
            return $this->redirect($this->home);
        }
        return $this->view->render('player/login', ['title' => 'Sign in', 'error' => null, 'old' => '']);
    }

    public function login(): string
    {
        $login = (string)($_POST['login'] ?? '');
        if (!$this->csrf->validRequest()) {
            return $this->loginError($this->lang->t('error.form_expired'), $login, 400);
        }
        $outcome = $this->auth->attempt($login, (string)($_POST['password'] ?? ''), AdminController::clientAddress($this->config, $_SERVER));
        if ($outcome === 'ok') {
            $this->hooks?->fire('player.login', ['user_id' => (int)$this->auth->id()]);
        }
        return match ($outcome) {
            'ok' => $this->redirect($this->home),
            'throttled' => $this->loginError($this->lang->t('error.throttled'), $login, 429),
            'locked' => $this->loginError($this->lang->t('error.account_locked', ['until' => (int)$this->auth->lockedUntil()]), $login, 403),
            default => $this->loginError($this->lang->t('error.bad_login'), $login, 401),
        };
    }

    public function logout(): string
    {
        if ($this->csrf->validRequest()) {
            $this->auth->signOut();
        }
        return $this->redirect('/');
    }

    private function signupError(string $error, array $old, int $status): string
    {
        http_response_code($status);
        return $this->view->render('player/signup', ['title' => 'Sign up', 'error' => $error, 'old' => $old]);
    }

    private function loginError(string $error, string $login, int $status): string
    {
        http_response_code($status);
        return $this->view->render('player/login', ['title' => 'Sign in', 'error' => $error, 'old' => $login]);
    }

    private function redirect(string $to): string
    {
        header('Location: ' . $to, true, 303);
        return '';
    }
}
