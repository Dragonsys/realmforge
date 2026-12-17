<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\Navigation;
use RealmForge\Core\NavigationSettings;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/**
 * The admin's Navigation page (/admin/navigation): which links of the top bar are shown and in what order. What is saved
 * is a server setting (NavigationSettings) that wins over the ruleset's own `navigation` section; one button goes back
 * to the ruleset's choices. The ruleset's own links can be hidden or moved here, not added or edited.
 */
final class NavigationController extends AdminPage
{
    /** The most a position may be (an order is a list of keys, so only the sorting matters). */
    private const MAX_POSITION = 999;

    /**
     * @param array<string,mixed> $section the ruleset's `navigation` section
     * @param list<string> $pagesOff paths of the pages the ruleset does not use
     * @param list<string> $modules the modules that add links through `nav.links`
     * @param bool $hasMap whether the ruleset has a map (the Map link exists only then)
     */
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private NavigationSettings $settings,
        private Lang $lang,
        private array $section,
        private array $pagesOff,
        private array $modules,
        private bool $hasMap = false,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    public function form(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $nav = $this->current();
        $rows = $nav->catalog($this->lang, $this->modules);
        return $this->view->render('admin/navigation', [
            'title' => 'Navigation',
            'flash' => $this->session->takeFlash(),
            'rows' => $rows,
            'overridden' => $nav->overridden(),
            'privacyShown' => $nav->showsPrivacy(),
            'pagesOff' => $this->pagesOff,
        ]);
    }

    public function save(): string
    {
        if (($guard = $this->guardPost('/admin/navigation')) !== null) {
            return $guard;
        }
        if (isset($_POST['reset'])) {
            $this->settings->clear();
            $this->session->flash("The top bar follows the ruleset's choices again.");
            return $this->redirect('/admin/navigation');
        }
        $keys = array_column($this->current()->catalog($this->lang, $this->modules), 'key');
        $shown = is_array($_POST['show'] ?? null) ? $_POST['show'] : [];
        $position = is_array($_POST['position'] ?? null) ? $_POST['position'] : [];
        $hide = [];
        $order = [];
        foreach ($keys as $i => $key) {
            if (!isset($shown[$key])) {
                $hide[] = $key;
            }
            $p = $position[$key] ?? null;
            $order[$key] = [is_string($p) && preg_match('/^\d{1,3}$/', $p) === 1 ? min((int)$p, self::MAX_POSITION) : self::MAX_POSITION + 1, $i];
        }
        if (!isset($shown[Navigation::PRIVACY])) {
            $hide[] = Navigation::PRIVACY;
        }
        uasort($order, static fn(array $a, array $b): int => $a <=> $b);
        $this->settings->save($hide, array_keys($order));
        $this->session->flash('The top bar is saved.');
        return $this->redirect('/admin/navigation');
    }

    /** The navigation as it is now: the ruleset's choices with the admin's laid over them. */
    private function current(): Navigation
    {
        return new Navigation($this->section, $this->settings->get(), $this->pagesOff, $this->hasMap);
    }
}
