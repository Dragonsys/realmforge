<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\Csrf;
use RealmForge\Core\ModuleError;
use RealmForge\Core\ModuleList;
use RealmForge\Core\Modules;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/** The admin panel's modules page: install, switch on and off, remove, and each module's settings. */
final class ModulesController extends AdminPage
{
    public function __construct(View $view, AdminAuth $auth, Csrf $csrf, Session $session, private Modules $modules)
    {
        parent::__construct($view, $auth, $csrf, $session);
    }

    public function index(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $available = $this->modules->available();
        $at = $this->modules->installedAt();
        $orphans = [];
        foreach (array_diff_key($this->modules->installed(), array_flip(array_column($available, 'name'))) as $name => $row) {
            $orphans[$name] = $row + ['installed_at' => $at[$name] ?? null];
        }
        return $this->view->render('admin/modules', [
            'title' => 'Modules',
            'flash' => $this->session->takeFlash(),
            'modules' => $available,
            'orphans' => $orphans,
            'sort' => is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'title',
            'dir' => is_string($_GET['dir'] ?? null) ? $_GET['dir'] : 'asc',
            'show_all' => ($_GET['show'] ?? null) === ModuleList::SHOW_ALL,
        ]);
    }

    public function install(string $name): string
    {
        return $this->act(function () use ($name): string {
            $was = $this->modules->installed()[$name]['version'] ?? null;
            $version = $this->modules->install($name);
            return $was === null ? "Installed $name $version. Switch it on when you are ready."
                : "Installed $name $version (was $was).";
        });
    }

    public function enable(string $name): string
    {
        return $this->act(function () use ($name): string {
            $this->modules->enable($name);
            return "$name is on.";
        });
    }

    public function disable(string $name): string
    {
        return $this->act(function () use ($name): string {
            $this->modules->disable($name);
            return "$name is off.";
        });
    }

    public function uninstall(string $name): string
    {
        if (($back = $this->guardPost('/admin/modules')) !== null) {
            return $back;
        }
        $keep = ($_POST['data'] ?? '') !== 'drop';
        if (!$keep && ($_POST['confirm'] ?? '') !== '1') {
            $this->session->flash("Tick the box to confirm that $name's tables should be dropped.", 'error');
            return $this->redirect('/admin/modules');
        }
        $this->modules->uninstall($name, $keep);
        $this->session->flash($keep ? "Removed $name, and its tables were kept." : "Removed $name and dropped its tables.");
        return $this->redirect('/admin/modules');
    }

    public function settingsForm(string $name): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        return $this->settingsPage($name, $this->modules->settings($name), [], 200);
    }

    public function saveSettings(string $name): string
    {
        if (($back = $this->guardPost("/admin/modules/$name")) !== null) {
            return $back;
        }
        $problems = $this->modules->saveSettings($name, $_POST);
        if ($problems === []) {
            $this->session->flash("Saved $name's settings.");
            return $this->redirect("/admin/modules/$name");
        }
        return $this->settingsPage($name, array_intersect_key($_POST, $this->modules->settings($name))
            + $this->modules->settings($name), $problems, 422);
    }

    /** @param array<string,mixed> $values @param array<string,string> $problems */
    private function settingsPage(string $name, array $values, array $problems, int $status): string
    {
        [$manifest] = $this->modules->manifest($name);
        if ($manifest === null || !isset($this->modules->installed()[$name])) {
            http_response_code(404);
            return $this->view->render('error', ['title' => 'Not found', 'message' => 'That module is not installed.']);
        }
        http_response_code($status);
        return $this->view->render('admin/module_settings', [
            'title' => 'Modules',
            'flash' => $this->session->takeFlash(),
            'manifest' => $manifest,
            'fields' => (array)($manifest['settings'] ?? []),
            'values' => $values,
            'problems' => $problems,
        ]);
    }

    /** Run an admin action on a module and go back to the list with what happened. @param callable():string $action */
    private function act(callable $action): string
    {
        if (($back = $this->guardPost('/admin/modules')) !== null) {
            return $back;
        }
        try {
            $this->session->flash($action());
        } catch (ModuleError $e) {
            $this->session->flash($e->getMessage(), 'error');
        } catch (\Throwable $e) {
            error_log('RealmForge: module action failed: ' . $e->getMessage());
            $this->session->flash('That did not work: ' . $e->getMessage(), 'error');
        }
        return $this->redirect('/admin/modules');
    }
}
