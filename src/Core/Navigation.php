<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The top navigation bar the layout prints (docs/RULESETS.md#navigation). Every link has a key: the engine's own
 * (`rankings`, `news`, `round`, `map`, `hall_of_fame`, `empire`, `tokens`, `preferences`), `module:<name>` for what a module adds
 * through the `nav.links` hook, and the keys of the links a ruleset adds itself. `privacy` is the footer's link: it can
 * be hidden but has no place in the bar.
 *
 * The ruleset's `navigation` section sets what is hidden (`hide`), what comes first (`order`; the rest follow in the
 * engine's order) and its own `links`. The admin's Navigation page may override `hide` and `order`: that override, kept as
 * a server setting (NavigationSettings), wins over the ruleset's. A link to a page of the game that the ruleset does not
 * use (FamilyGame::pagesOff()) is left out. The sign-in, sign-out and admin controls are not links of the bar: they
 * follow it always.
 *
 * The footer has its own list: the links modules add through the `footer.links` hook, under the same `module:<name>` keys.
 * They sit after the Privacy link, and only the admin's override hides (`footer_hide`) or orders (`footer_order`) them; the
 * ruleset's section has no footer part.
 *
 * `map` is in the bar only for a ruleset that has a map (the fourth constructor argument); without one it is not a link at all.
 *
 * With no section and no override the bar is the one the engine always had.
 */
final class Navigation
{
    /** The engine's links in the order the bar shows them, with their path and who sees them. Module and ruleset links sit
     * between `hall_of_fame` and `empire`. */
    public const ENGINE = [
        'rankings' => ['/rankings', 'all'],
        'news' => ['/news', 'all'],
        'round' => ['/round', 'all'],
        'map' => ['/map', 'all'],
        'hall_of_fame' => ['/hall-of-fame', 'all'],
        'empire' => ['/empire', 'players'],
        'tokens' => ['/account/tokens', 'players'],
        'preferences' => ['/account/preferences', 'players'],
    ];

    /** The language key (`page.<key>`) that names each engine link; the others are named by their key. */
    public const PAGES = ['empire' => 'my_empire'];

    /** The footer's Privacy link: it can be hidden, not ordered. */
    public const PRIVACY = 'privacy';

    /** Who sees a link: everyone, signed-in players, players with an empire in the running round, or the admin. */
    public const AUDIENCES = ['all', 'players', 'empire', 'admin'];

    /** The prefix of a module's key; what follows is the module's name. */
    public const MODULE = 'module:';

    /** The most links a ruleset may add. */
    public const MAX_LINKS = 12;

    /** The engine's links that come after the module's and the ruleset's. */
    private const AFTER = ['empire', 'tokens', 'preferences'];

    /** @var list<string> */
    private array $hide;
    /** @var list<string> */
    private array $order;
    /** @var list<string> */
    private array $footerHide;
    /** @var list<string> */
    private array $footerOrder;
    /** @var list<array{key:string, label:string, path:string, audience:string}> */
    private array $links;

    /**
     * @param array<string,mixed> $section the ruleset's `navigation` section (hide, order, links), as RulesetInterface gives it
     * @param ?array{hide:list<string>, order:list<string>, footer_hide?:list<string>, footer_order?:list<string>} $override the admin's
     *     choices (NavigationSettings), or null
     * @param list<string> $pagesOff paths of the game's own pages its ruleset does not use
     * @param bool $hasMap whether the ruleset has a map, which is what puts the Map link in the bar
     * @param GamePaths $paths the ruleset's names for the game's pages: every link to one is printed with its name, and $pagesOff
     *     still names them by their engine paths
     */
    public function __construct(array $section = [], private ?array $override = null, private array $pagesOff = [], private bool $hasMap = false,
        private GamePaths $paths = new GamePaths())
    {
        $this->hide = self::strings($override['hide'] ?? $section['hide'] ?? []);
        $this->order = self::strings($override['order'] ?? $section['order'] ?? []);
        $this->footerHide = self::strings($override['footer_hide'] ?? []);
        $this->footerOrder = self::strings($override['footer_order'] ?? []);
        $this->links = [];
        foreach (is_array($section['links'] ?? null) ? $section['links'] : [] as $l) {
            if (is_array($l) && is_string($l['key'] ?? null) && is_string($l['path'] ?? null)) {
                $this->links[] = ['key' => $l['key'], 'label' => (string)($l['label'] ?? ''), 'path' => $l['path'],
                    'audience' => in_array($l['audience'] ?? null, self::AUDIENCES, true) ? (string)$l['audience'] : 'all'];
            }
        }
    }

    /**
     * Whether a ruleset link's path is allowed: a path of this site (it starts with one slash) or an https:// address with a
     * host and no sign-in details, with no spaces, quotes or angle brackets, at most 255 bytes.
     */
    public static function validPath(string $path): bool
    {
        if (strlen($path) > 255 || preg_match('/[\s<>"\'\\\\]/', $path) === 1) {
            return false;
        }
        if (str_starts_with($path, '/')) {
            return !str_starts_with($path, '//');
        }
        $url = str_starts_with($path, 'https://') ? parse_url($path) : false;
        return is_array($url) && ($url['host'] ?? '') !== '' && !isset($url['user']) && !isset($url['pass'])
            && filter_var($path, FILTER_VALIDATE_URL) !== false;
    }

    /** True when the admin's override is in force. */
    public function overridden(): bool
    {
        return $this->override !== null;
    }

    /** Whether the footer shows its Privacy link. */
    public function showsPrivacy(): bool
    {
        return !in_array(self::PRIVACY, $this->hide, true);
    }

    /**
     * The links to print for a visitor, in order.
     * @param ?array<string,mixed> $player the signed-in player, or null
     * @param callable():bool $hasEmpire whether the player has an empire in the running round (asked only when a link needs it)
     * @param list<array{0:string,1:string,2?:string}> $moduleLinks what `nav.links` gave: path, label and the module's name
     * @return list<array{key:string, href:string, label:string, external:bool}>
     */
    public function links(Lang $lang, ?array $player, callable $hasEmpire, bool $admin, array $moduleLinks = []): array
    {
        $out = [];
        foreach ($this->sequence($lang, $moduleLinks) as $key => $group) {
            if (in_array($key, $this->hide, true)) {
                continue;
            }
            foreach ($group['links'] as [$href, $label, $audience, $external]) {
                $sees = match ($audience) {
                    'players' => $player !== null,
                    'empire' => $player !== null && $hasEmpire(),
                    'admin' => $admin,
                    default => true,
                };
                if ($sees && ($external || !$this->pageOff($href))) {
                    $out[] = ['key' => $key, 'href' => $external ? $href : $this->paths->url($href), 'label' => $label,
                        'external' => $external];
                }
            }
        }
        return $out;
    }

    /**
     * Every key the bar can have, in the order the bar uses, for the admin's page: each with its name, who sees it,
     * where it comes from (engine, module, ruleset) and whether it is shown now.
     * @param list<string> $moduleNames the modules that add links
     * @return list<array{key:string, label:string, audience:string, source:string, shown:bool}>
     */
    public function catalog(Lang $lang, array $moduleNames): array
    {
        $rows = [];
        foreach ($this->sequence($lang, [], $moduleNames) as $key => $group) {
            $rows[] = ['key' => $key, 'label' => $group['label'], 'audience' => $group['audience'], 'source' => $group['source'],
                'shown' => !in_array($key, $this->hide, true)];
        }
        return $rows;
    }

    /**
     * The module links to print in the footer after Privacy, in order: what `footer.links` gave, without the keys the admin hid
     * and the links to a page the ruleset does not use.
     * @param list<array{0:string,1:string,2?:string}> $moduleLinks path, label and the module's name
     * @return list<array{key:string, href:string, label:string}>
     */
    public function footerLinks(array $moduleLinks): array
    {
        $out = [];
        foreach (self::ordered(self::moduleGroups($moduleLinks, []), $this->footerOrder) as $key => $group) {
            if (in_array($key, $this->footerHide, true)) {
                continue;
            }
            foreach ($group['links'] as [$href, $label]) {
                if (!$this->pageOff($href)) {
                    $out[] = ['key' => $key, 'href' => $this->paths->url($href), 'label' => $label];
                }
            }
        }
        return $out;
    }

    /**
     * Every key the footer can have, in its order, for the admin's page, like catalog().
     * @param list<string> $moduleNames the modules that add footer links
     * @return list<array{key:string, label:string, audience:string, source:string, shown:bool}>
     */
    public function footerCatalog(array $moduleNames): array
    {
        $rows = [];
        foreach (self::ordered(self::moduleGroups([], $moduleNames), $this->footerOrder) as $key => $group) {
            $rows[] = ['key' => $key, 'label' => $group['label'], 'audience' => $group['audience'], 'source' => $group['source'],
                'shown' => !in_array($key, $this->footerHide, true)];
        }
        return $rows;
    }

    /**
     * The groups of links in the order the bar uses: the engine's order with the module's and the ruleset's links between
     * `hall_of_fame` and `empire`, then the keys of `order` first.
     * @param list<array{0:string,1:string,2?:string}> $moduleLinks
     * @param list<string> $moduleNames modules to list even without a link (the admin's page)
     * @return array<string,array{label:string, audience:string, source:string,
     *     links:list<array{0:string,1:string,2:string,3:bool}>}>
     */
    private function sequence(Lang $lang, array $moduleLinks, array $moduleNames = []): array
    {
        $groups = [];
        foreach (self::ENGINE as $key => [$path, $audience]) {
            if (!in_array($key, self::AFTER, true) && ($key !== 'map' || $this->hasMap)) {
                $groups[$key] = $this->engine($lang, $key, $path, $audience);
            }
        }
        $groups += self::moduleGroups($moduleLinks, $moduleNames);
        foreach ($this->links as $l) {
            $label = $l['label'] !== '' && $lang->has($l['label']) ? $lang->t($l['label']) : ucfirst(str_replace('_', ' ', $l['key']));
            $groups[$l['key']] = ['label' => $label, 'audience' => $l['audience'], 'source' => 'ruleset',
                'links' => [[$l['path'], $label, $l['audience'], str_starts_with($l['path'], 'https://')]]];
        }
        foreach (self::AFTER as $key) {
            $groups[$key] = $this->engine($lang, $key, self::ENGINE[$key][0], self::ENGINE[$key][1]);
        }
        return self::ordered($groups, $this->order);
    }

    /**
     * What modules added to a list, one group for each module under its key (`module:<name>`), the modules in $moduleNames first.
     * Used for the bar and the footer alike.
     * @param list<array{0:string,1:string,2?:string}> $moduleLinks
     * @param list<string> $moduleNames modules to list even without a link
     * @return array<string,array{label:string, audience:string, source:string, links:list<array{0:string,1:string,2:string,3:bool}>}>
     */
    private static function moduleGroups(array $moduleLinks, array $moduleNames): array
    {
        $groups = [];
        foreach ($moduleNames as $name) {
            $groups[self::MODULE . $name] = ['label' => 'Links from the ' . $name . ' module', 'audience' => 'all', 'source' => 'module', 'links' => []];
        }
        foreach ($moduleLinks as $l) {
            $key = self::MODULE . ($l[2] ?? '');
            $groups[$key] ??= ['label' => $l[1], 'audience' => 'all', 'source' => 'module', 'links' => []];
            $groups[$key]['links'][] = [$l[0], $l[1], 'all', false];
        }
        return $groups;
    }

    /**
     * $groups with the keys of $order first, in that order, and the rest after them as they were.
     * @template T
     * @param array<string,T> $groups @param list<string> $order
     * @return array<string,T>
     */
    private static function ordered(array $groups, array $order): array
    {
        $first = [];
        foreach ($order as $key) {
            if (isset($groups[$key]) && !isset($first[$key])) {
                $first[$key] = $groups[$key];
            }
        }
        return $first + $groups;
    }

    /** @return array{label:string, audience:string, source:string, links:list<array{0:string,1:string,2:string,3:bool}>} */
    private function engine(Lang $lang, string $key, string $path, string $audience): array
    {
        $label = $lang->page(self::PAGES[$key] ?? $key);
        return ['label' => $label, 'audience' => $audience, 'source' => 'engine', 'links' => [[$path, $label, $audience, false]]];
    }

    /** Whether $path (a path of this site, with maybe a query or a fragment) is a page of the game that is switched off. */
    private function pageOff(string $path): bool
    {
        $path = rtrim((string)strtok((string)strtok($path, '?'), '#'), '/');
        foreach ($this->pagesOff as $off) {
            if ($path === $off || str_starts_with($path, $off . '/')) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private static function strings(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
