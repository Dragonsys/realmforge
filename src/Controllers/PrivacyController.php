<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\PrivacyPolicy;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/**
 * The Privacy Policy: the public page (/privacy, for anyone, signed in or not, whether or not a round runs) and the
 * admin's page to write it (/admin/privacy), one text per language the game offers. A language with no text of its
 * own shows the engine's default from the language file.
 */
final class PrivacyController extends AdminPage
{
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private PrivacyPolicy $policy,
        private Lang $lang,
        private string $ruleset,
        private string $gameName,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    /** The public page: the admin's text for the visitor's language, or the engine's default. */
    public function show(): string
    {
        $stored = $this->policy->get($this->lang->locale());
        return $this->view->render('privacy', [
            'title' => $this->lang->t('privacy.title'),
            'paragraphs' => PrivacyPolicy::paragraphs($stored['body'] ?? $this->defaultText()),
            'updated' => $stored === null ? null : gmdate('Y-m-d', $stored['updated_at']),
        ]);
    }

    public function form(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $texts = [];
        foreach (Lang::available($this->ruleset) as $code) {
            $stored = $this->policy->get($code);
            $texts[$code] = ['body' => $stored['body'] ?? '', 'edited' => $stored !== null,
                'updated' => $stored === null ? null : gmdate('Y-m-d H:i', $stored['updated_at']),
                'default' => $this->defaultText($code)];
        }
        return $this->view->render('admin/privacy', [
            'title' => 'Privacy',
            'flash' => $this->session->takeFlash(),
            'texts' => $texts,
            'maxBytes' => PrivacyPolicy::MAX_BYTES,
        ]);
    }

    public function save(string $code): string
    {
        if (($guard = $this->guardPost('/admin/privacy')) !== null) {
            return $guard;
        }
        if (!in_array($code, Lang::available($this->ruleset), true)) {
            $this->session->flash('The game has no such language.', 'error');
            return $this->redirect('/admin/privacy');
        }
        try {
            $this->session->flash($this->policy->save($code, (string)($_POST['body'] ?? ''))
                ? "The Privacy Policy ($code) is saved."
                : "The text for $code is cleared, so the default Privacy Policy shows again.");
        } catch (GameError) {
            $this->session->flash('The text must be valid UTF-8 and at most ' . PrivacyPolicy::MAX_BYTES . ' bytes.', 'error');
        }
        return $this->redirect('/admin/privacy');
    }

    /** The engine's default text, in a language (the visitor's by default), naming this game. */
    private function defaultText(?string $code = null): string
    {
        $lang = $code === null || $code === $this->lang->locale() ? $this->lang : new Lang($this->ruleset, $code);
        return $lang->t('privacy.default', ['name' => $this->gameName]);
    }
}
