<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The sections of the player pages (docs/RULESETS.md#layout). Each page is made of sections with a stable key such as
 * `empire.stores`; a view wraps one in $ui->open('empire.stores') ... $ui->close(), which keeps its HTML aside as
 * <section data-section="empire.stores">, and prints them all with $ui->place('empire'). Without a layout the sections
 * come in the order the view wrote them, in a grid where the small ones sit side by side. A ruleset's `layout` section may
 * set the page's columns and say which column each section goes in and in what order; a section it does not name stays in
 * the main column in the engine's order, after the named ones or where a `*` stands, so one a later engine release adds
 * never goes missing.
 *
 * Everything is decided on the server: the sections are printed in their final order inside column containers, so no
 * inline style and no CSS ordering is needed, and on a phone the columns stack in the same order.
 *
 * KEYS is the list of keys per page; SectionsTest compares it with the views. Admin pages have no sections.
 */
final class Sections
{
    /** @var array<string,list<string>> page => its section keys, in the engine's order */
    public const KEYS = [
        'home' => ['home.hero', 'home.titles', 'home.top'],
        'rankings' => ['rankings.table', 'rankings.fallen', 'rankings.titles'],
        'news' => ['news.list'],
        'round' => ['round.season', 'round.round', 'round.pace', 'round.modifiers', 'round.limits', 'round.features',
            'round.events', 'round.join', 'round.end', 'round.defeat'],
        'hall_of_fame' => ['hall_of_fame.latest', 'hall_of_fame.past'],
        'past_round' => ['past_round.fame', 'past_round.standings'],
        'empire' => ['empire.since', 'empire.report', 'empire.overview', 'empire.settings', 'empire.settle',
            'empire.stores', 'empire.pools', 'empire.turns', 'empire.bonuses', 'empire.land', 'empire.buildings',
            'empire.debt', 'empire.workers', 'empire.forces', 'empire.news', 'empire.abdicate'],
        'war' => ['war.outcome', 'war.recent', 'war.reports', 'war.targets', 'war.calendar', 'war.attack',
            'war.group', 'war.outgoing', 'war.camps', 'war.ops', 'war.books', 'war.expeditions'],
        'diplomacy' => ['diplomacy.waiting', 'diplomacy.recent', 'diplomacy.alliance', 'diplomacy.treaties',
            'diplomacy.wars', 'diplomacy.aid'],
        'market' => ['market.waiting', 'market.recent', 'market.world', 'market.players', 'market.deals'],
        'bank' => ['bank.accounts', 'bank.holdings'],
        'offers' => ['offers.list'],
        'map' => ['map.board', 'map.place', 'map.places'],
        'actions' => ['actions.list', 'actions.waiting'],
        'messages' => ['messages.list', 'messages.new', 'messages.thread', 'messages.reply', 'messages.delete'],
        'plans' => ['plans.planned', 'plans.plan'],
        'tokens' => ['tokens.new', 'tokens.list'],
    ];

    /** Keys that sit side by side with others in the default grid; every other section takes a whole row. */
    public const PANELS = ['home.top', 'round.season', 'round.round', 'round.pace', 'round.modifiers', 'round.limits',
        'round.features', 'round.events', 'round.join', 'round.end', 'round.defeat', 'empire.overview',
        'empire.settings', 'empire.settle', 'empire.stores', 'empire.pools', 'empire.turns', 'empire.bonuses',
        'empire.land', 'empire.debt', 'empire.news', 'empire.abdicate', 'bank.accounts', 'bank.holdings',
        'diplomacy.waiting', 'diplomacy.alliance', 'diplomacy.treaties', 'diplomacy.wars', 'diplomacy.aid',
        'market.waiting', 'war.attack', 'war.ops', 'war.camps', 'war.books', 'war.expeditions', 'plans.plan',
        'messages.new', 'tokens.new'];

    /** The page widths, a class of the engine's stylesheet each (`w-narrow`...); `full` is the default. */
    public const WIDTHS = ['narrow', 'normal', 'wide', 'full'];
    public const DEFAULT_WIDTH = 'full';

    /** The names of a page's columns, in order; a page has one to three. */
    public const COLUMNS = ['main', 'side', 'extra'];

    /** In the main column's list, where the sections the layout does not name go (in the engine's order). */
    public const REST = '*';

    /** @var array<int,list<string>> the proportions a number of columns may take, as the widths' ratio (the first is equal) */
    public const PROPORTIONS = [
        1 => ['1'],
        2 => ['1:1', '2:1', '1:2', '3:1', '1:3'],
        3 => ['1:1:1', '2:1:1', '1:2:1', '1:1:2'],
    ];

    /** @var array<string,string> key => HTML of the sections kept aside since the last place() */
    private array $kept = [];
    /** @var ?array{0:string,1:string,2:?string} the open section: key, class, id */
    private ?array $open = null;
    /** The output buffer level of the open section. */
    private int $openLevel = 0;

    /**
     * @param array{width?:?string, pages?:array<string,array{columns:int, proportion:?string, place:array<string,list<string>>}>} $layout
     *     the ruleset's layout (RulesetInterface::layout()); empty for the engine's own
     */
    public function __construct(private array $layout = [])
    {
    }

    /** @return list<string> every section key */
    public static function all(): array
    {
        return array_merge(...array_values(self::KEYS));
    }

    /** The page a key belongs to, or null for an unknown key. */
    public static function pageOf(string $key): ?string
    {
        foreach (self::KEYS as $page => $keys) {
            if (in_array($key, $keys, true)) {
                return $page;
            }
        }
        return null;
    }

    /** The width class the page takes (`full` unless the ruleset set one). */
    public function width(): string
    {
        $w = $this->layout['width'] ?? null;
        return is_string($w) && in_array($w, self::WIDTHS, true) ? $w : self::DEFAULT_WIDTH;
    }

    /** Start a section: everything the view prints until close() is kept aside under $key. */
    public function open(string $key, string $class = 'card', ?string $id = null): void
    {
        if ($this->open !== null) {
            throw new \LogicException("Section $key opened inside {$this->open[0]}");
        }
        if (self::pageOf($key) === null) {
            throw new \LogicException("Unknown section key $key (Sections::KEYS)");
        }
        if (isset($this->kept[$key])) {
            throw new \LogicException("Section $key is on the page twice");
        }
        $this->open = [$key, $class, $id];
        ob_start();
        $this->openLevel = ob_get_level();
    }

    /** End the section opened last. */
    public function close(): void
    {
        if ($this->open === null) {
            throw new \LogicException('No section is open');
        }
        [$key, $class, $id] = $this->open;
        $this->open = null;
        $inner = (string)ob_get_clean();
        $classes = trim($class . (in_array($key, self::PANELS, true) ? ' panel' : ''));
        $this->kept[$key] = '<section' . ($classes === '' ? '' : ' class="' . e($classes) . '"')
            . ($id === null ? '' : ' id="' . e($id) . '"') . ' data-section="' . e($key) . '">' . $inner . "</section>\n";
    }

    /**
     * Close a section an exception left open (one opened above output buffer level $above), and with level 0, when a page
     * starts, forget what was kept.
     */
    public function reset(int $above = 0): void
    {
        if ($this->open !== null && $this->openLevel > $above) {
            while (ob_get_level() >= $this->openLevel) {
                ob_end_clean();
            }
            $this->open = null;
        }
        if ($above === 0) {
            $this->kept = [];
        }
    }

    /** The HTML of one page's kept sections, in the ruleset's order and columns; they are not kept after it. */
    public function place(string $page): string
    {
        $mine = array_values(array_filter(array_keys($this->kept), static fn(string $k): bool => self::pageOf($k) === $page));
        if ($mine === []) {
            return '';
        }
        $html = $this->arrange($page, $mine);
        foreach ($mine as $key) {
            unset($this->kept[$key]);
        }
        return $html;
    }

    /** What no view placed (a ruleset's view that includes an engine partial but leaves out place()), in the engine's order. */
    public function rest(): string
    {
        $out = '';
        foreach (array_unique(array_map(self::pageOf(...), array_keys($this->kept))) as $page) {
            $out .= $this->place((string)$page);
        }
        return $out;
    }

    /** @param list<string> $keys the page's kept keys, in the order the view wrote them */
    private function arrange(string $page, array $keys): string
    {
        $set = $this->layout['pages'][$page] ?? null;
        if ($set === null) {
            return '<div class="sections">' . "\n" . implode('', array_map(fn(string $k): string => $this->kept[$k], $keys))
                . "</div>\n";
        }
        $names = array_slice(self::COLUMNS, 0, max(1, min(count(self::COLUMNS), (int)$set['columns'])));
        // the sections the layout puts beside the main column, in its order
        $columns = array_fill_keys($names, []);
        $beside = [];
        foreach (array_slice($names, 1) as $name) {
            foreach ($set['place'][$name] ?? [] as $key) {
                if (in_array($key, $keys, true) && !in_array($key, $beside, true)) {
                    $columns[$name][] = $key;
                    $beside[] = $key;
                }
            }
        }
        // the main column: the sections the layout names for it, in its order, and every other section in the engine's
        // order where `*` stands (after the named ones when it has no `*`), so a section it does not name never goes missing
        $named = [];
        $rest = array_values(array_diff($keys, $beside));
        $main = [];
        $restPlaced = false;
        foreach ($set['place'][$names[0]] ?? [] as $key) {
            if ($key === self::REST) {
                $restPlaced = true;
                $main = array_merge($main, array_values(array_filter($rest, static fn(string $k): bool => !in_array($k, $set['place'][$names[0]], true))));
            } elseif (in_array($key, $rest, true) && !in_array($key, $named, true)) {
                $named[] = $key;
                $main[] = $key;
            }
        }
        if (!$restPlaced) {
            $main = array_merge($main, array_values(array_filter($rest, static fn(string $k): bool => !in_array($k, $named, true))));
        }
        $columns[$names[0]] = $main;
        $columns = array_filter($columns, static fn(array $list): bool => $list !== []);
        $proportion = $set['proportion'] ?? null;
        $class = 'columns cols-' . count($columns);
        if ($proportion !== null && count($columns) === count($names) && count($names) > 1) {
            $class .= ' p-' . str_replace(':', '-', $proportion);
        }
        $out = '<div class="' . $class . "\">\n";
        foreach ($columns as $name => $list) {
            $out .= '<div class="column ' . $name . "\">\n" . implode('', array_map(fn(string $k): string => $this->kept[$k], $list))
                . "</div>\n";
        }
        return $out . "</div>\n";
    }
}
