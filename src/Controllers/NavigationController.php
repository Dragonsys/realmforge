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
 * The admin's Navigation page (/admin/navigation): which links of the top bar are shown and in what order, and the same for
 * the links modules add to the footer (`footer.links`), in a list of their own. What is saved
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
     * @param list<string> $footerModules the modules that add links through `footer.links`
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
        private array $footerModules = [],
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
            'footerRows' => $nav->footerCatalog($this->footerModules),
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
        $nav = $this->current();
        [$hide, $order] = self::choices(array_column($nav->catalog($this->lang, $this->modules), 'key'), $_POST['show'] ?? null, $_POST['position'] ?? null);
        [$footerHide, $footerOrder] = self::choices(array_column($nav->footerCatalog($this->footerModules), 'key'),
            $_POST['footer_show'] ?? null, $_POST['footer_position'] ?? null);
        if (!isset($_POST['show']) || !is_array($_POST['show']) || !isset($_POST['show'][Navigation::PRIVACY])) {
            $hide[] = Navigation::PRIVACY;
        }
        $this->settings->save($hide, $order, $footerHide, $footerOrder);
        $this->session->flash($this->footerModules === [] ? 'The top bar is saved.' : 'The navigation is saved.');
        return $this->redirect('/admin/navigation');
    }

    /**
     * What a list of the form's rows gives: the keys to hide (no Show box ticked) and the keys in order (by the position given,
     * then the order they were listed). Only the keys the page lists count.
     * @param list<string> $keys @return array{0:list<string>, 1:list<string>}
     */
    private static function choices(array $keys, mixed $shown, mixed $position): array
    {
        $shown = is_array($shown) ? $shown : [];
        $position = is_array($position) ? $position : [];
        $hide = [];
        $order = [];
        foreach ($keys as $i => $key) {
            if (!isset($shown[$key])) {
                $hide[] = $key;
            }
            $p = $position[$key] ?? null;
            $order[$key] = [is_string($p) && preg_match('/^\d{1,3}$/', $p) === 1 ? min((int)$p, self::MAX_POSITION) : self::MAX_POSITION + 1, $i];
        }
        uasort($order, static fn(array $a, array $b): int => $a <=> $b);
        return [$hide, array_keys($order)];
    }

    /** The navigation as it is now: the ruleset's choices with the admin's laid over them. */
    private function current(): Navigation
    {
        return new Navigation($this->section, $this->settings->get(), $this->pagesOff, $this->hasMap);
    }
}
