<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\Modules;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\PlayerSettings;
use RealmForge\Core\Session;
use RealmForge\Core\Themes;
use RealmForge\Core\View;

/** The player's preferences: the theme to see the game in, and each switched-on module's that has any. */
final class PreferencesController
{
    public function __construct(
        private View $view,
        private PlayerAuth $auth,
        private Modules $modules,
        private Csrf $csrf,
        private Session $session,
        private ?Lang $lang = null,
        private ?Themes $themes = null,
        private ?PlayerSettings $settings = null,
    ) {}

    public function index(): string
    {
        $id = $this->auth->id();
        if ($id === null) {
            return $this->redirect('/login');
        }
        return $this->page($id, [], [], 200);
    }

    /** Save the theme the player chose, when it is one of those offered; it is kept with the account (player setting `ui.theme`). */
    public function saveTheme(): string
    {
        $id = $this->auth->id();
        if ($id === null) {
            return $this->redirect('/login');
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash('The form expired. Please try again.', 'error');
        } elseif ($this->themes === null || $this->settings === null || !$this->themes->hasChoice()
            || !is_string($_POST['theme'] ?? null) || !in_array($_POST['theme'], $this->themes->offered(), true)) {
            $this->session->flash('Pick one of the themes shown.', 'error');
        } else {
            $this->settings->set($id, Themes::SETTING, $_POST['theme']);
            $this->session->flash('Saved your theme.');
        }
        return $this->redirect('/account/preferences');
    }

    public function save(string $name): string
    {
        $id = $this->auth->id();
        if ($id === null) {
            return $this->redirect('/login');
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash('The form expired. Please try again.', 'error');
            return $this->redirect('/account/preferences');
        }
        if (!isset($this->sections($id)[$name])) {
            http_response_code(404);
            return $this->view->render('error', ['title' => 'Not found', 'message' => 'That module has no preferences here.']);
        }
        $problems = $this->modules->savePreferences($name, $id, $_POST);
        if ($problems === []) {
            $this->session->flash('Saved your preferences.');
            return $this->redirect('/account/preferences');
        }
        return $this->page($id, [$name => $problems], [$name => $_POST], 422);
    }

    /**
     * @param array<string,array<string,string>> $problems by module
     * @param array<string,array<string,mixed>> $sent what the form sent, by module
     */
    private function page(int $id, array $problems, array $sent, int $status): string
    {
        $sections = $this->sections($id);
        foreach ($sent as $name => $values) {
            $sections[$name]['values'] = array_intersect_key($values, $sections[$name]['values']) + $sections[$name]['values'];
        }
        http_response_code($status);
        return $this->view->render('player/preferences', [
            'title' => $this->lang?->page('preferences') ?? 'Preferences',
            'flash' => $this->session->takeFlash(),
            'sections' => $sections,
            'problems' => $problems,
            'themes' => $this->themes !== null && $this->themes->hasChoice() ? $this->themes->offered() : [],
            'theme' => $this->themes?->resolve($this->settings?->get($id, Themes::SETTING)),
        ]);
    }

    /** @return array<string,array{title:string, fields:array<string,mixed>, values:array<string,mixed>}> */
    private function sections(int $id): array
    {
        $out = [];
        foreach ($this->modules->installed() as $name => $row) {
            [$manifest] = $this->modules->manifest($name);
            if (!$row['enabled'] || $manifest === null || ($manifest['preferences'] ?? []) === []
                || $this->modules->offReason($name) !== null) {
                continue;
            }
            $out[$name] = ['title' => (string)$manifest['title'], 'fields' => (array)$manifest['preferences'],
                'values' => $this->modules->preferences($name, $id)];
        }
        return $out;
    }

    private function redirect(string $to): string
    {
        header('Location: ' . $to, true, 303);
        return '';
    }
}
