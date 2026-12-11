<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\Csrf;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/** What every admin page shares: the sign-in check, the form-token check, and redirects. */
abstract class AdminPage
{
    public function __construct(
        protected View $view,
        protected AdminAuth $auth,
        protected Csrf $csrf,
        protected Session $session,
    ) {}

    /** A redirect to the sign-in page when the admin is not signed in, otherwise null. */
    protected function guard(): ?string
    {
        return $this->auth->isAuthenticated() ? null : $this->redirect('/admin/login');
    }

    /** As guard(), and for a form post also a valid form token; on failure it goes back to $back. */
    protected function guardPost(string $back = '/admin'): ?string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash('The form expired. Please try again.', 'error');
            return $this->redirect($back);
        }
        return null;
    }

    protected function redirect(string $to): string
    {
        header('Location: ' . $to, true, 303);
        return '';
    }
}
