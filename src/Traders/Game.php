<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Controllers\AdminUniverseController;
use RealmForge\Controllers\TradersPagesController;
use RealmForge\Controllers\TradersTravelPagesController;
use RealmForge\Core\AdminWeb;
use RealmForge\Core\Clock;
use RealmForge\Core\ComputerPlayers;
use RealmForge\Core\Database;
use RealmForge\Core\DelegatesRoundHooks;
use RealmForge\Core\FamilyAdminPages;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\FamilyGameBasics;
use RealmForge\Core\FamilyGameLook;
use RealmForge\Core\FamilyGameServices;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\GamePaths;
use RealmForge\Core\Hooks;
use RealmForge\Core\Lang;
use RealmForge\Core\Messages;
use RealmForge\Core\NewsService;
use RealmForge\Core\PlayerSettings;
use RealmForge\Core\Players;
use RealmForge\Core\Random;
use RealmForge\Core\RoundHooks;
use RealmForge\Core\RoundService;
use RealmForge\Core\Router;
use RealmForge\Core\Scheduler;
use RealmForge\Core\SystemRandom;
use RealmForge\Core\Web;
use RealmForge\Traders\Rulesets\TradersRulesetInterface;

/**
 * The Traders family's services for one ruleset, built once per request (or test): what the core's pages, the scheduler and the JSON API
 * reach through FamilyGame (docs/TRADERS_PLAN.md#architecture). Part 1 of phase 2 was the universe: a round's sectors, their warp links and
 * zones (UniverseService), drawn by the core's map page and API, with the admin's pages to make it or make it again. Part 2 puts captains in
 * it: a round's players each sign up with one ship in sector 1 (ShipService), which earns turns as time passes (Turns), travels by warp jump,
 * free flight, the course plotter and the autopilot (TravelService), scans the space around it (ScanService), remembers the sectors it has
 * explored (Exploration) and is ranked by how many they are. The game keeps its own calendar, the galactic date. Ship classes, cargo, ports and
 * trade come with phase 3.
 */
final class Game implements FamilyGame, FamilyAdminPages, RoundHooks
{
    use DelegatesRoundHooks;
    use FamilyGameBasics;
    use FamilyGameLook;
    use FamilyGameServices;

    public readonly Hooks $hooks;
    public readonly NewsService $news;
    public readonly Players $players;
    public readonly RoundService $rounds;
    public readonly UniverseService $universe;
    public readonly ShipStore $store;
    public readonly ExploredStore $explored;
    public readonly ShipService $ships;
    public readonly TravelService $travel;
    public readonly ScanService $scans;
    private readonly RoundRules $rules;
    private readonly Overview $overview;
    private readonly GamePaths $paths;
    private readonly Lang $lang;
    private readonly TradersApi $api;
    private readonly bool $fog;

    /** @param array<string,mixed> $config the server settings (security.password_min_length, rounds, ...) */
    public function __construct(
        public readonly Database $db,
        public readonly TradersRulesetInterface $ruleset,
        private array $config = [],
        public readonly Clock $clock = new Clock(),
        private ?Random $random = null,
    ) {
        $this->random ??= new SystemRandom();
        $galaxy = $ruleset->paths()['galaxy'] ?? 'galaxy';
        // the core's own links to the player's game page name /empire: they land on the galaxy page
        $this->paths = new GamePaths($ruleset->paths() + ['empire' => $galaxy]);
        $this->lang = new Lang($ruleset->key());
        $this->hooks = new Hooks();
        $this->news = new NewsService($db, $clock, $this->hooks);
        $this->players = new Players($db, $clock,
            (int)($config['security']['password_min_length'] ?? 8), (int)($config['security']['password_max_length'] ?? 72));
        $this->store = new ShipStore($db);
        $this->explored = new ExploredStore($db);
        $this->fog = $ruleset->travel()['fog'] === 'explored';
        $sectors = new SectorMap($db, $universeStore = new UniverseStore($db), $ruleset->universe()['name'], $this->fog);
        $this->universe = new UniverseService($db, $clock, $this->random, $ruleset, $this->lang, $universeStore, $this->store->any(...),
            fn(int $roundId, array $things): array => $this->shipNames($things));
        $this->rules = new RoundRules($this->universe, $this->store, max(1, (int)($config['rounds']['hall_of_fame'] ?? 10)));
        $this->rounds = new RoundService($db, $ruleset->key(), $clock, $this->rules, $this->news, (array)($config['rounds'] ?? []), $this->hooks,
            null, $ruleset->roundNames(), $this->random);
        $turns = new Turns($ruleset->turns());
        $turn = new ShipTurn($db, $clock, $this->store, $turns);
        $exploration = new Exploration($this->explored, $sectors);
        $this->ships = new ShipService($db, $clock, $ruleset, $this->store, $this->explored, $sectors, $this->news, new PlayerSettings($db),
            new Messages($db, $clock), $this->lang, $turns);
        $this->travel = new TravelService($turn, $sectors, $exploration, $ruleset, AutopilotStops::standard());
        $this->scans = new ScanService($turn, $sectors, $exploration, $ruleset, $this->store);
        $this->overview = new Overview($clock, $this->lang, $ruleset, $this->rounds, $this->store, $turn, $this->explored, $sectors, $this->ships, $turns);
        $this->api = new TradersApi($this);
    }

    // ------------------------------------------------------------------ rankings and players

    /** The round's ships, best first: by the sectors each has explored, or (`turns_used`) by the turns it has spent. */
    public function rankings(int $roundId, int $limit, string $sort = 'score'): array
    {
        return $this->store->rankings($roundId, $limit, $sort);
    }

    public function playerCount(int $roundId): int
    {
        return $this->store->count($roundId);
    }

    public function activePlayerCount(int $roundId, int $since): int
    {
        return $this->store->countActive($roundId, $since);
    }

    /** A player can join the running round once it is open and has a universe to put the ship in. */
    public function signupOpen(): bool
    {
        $round = $this->rounds->current();
        return $round !== null && $this->rounds->isOpen($round) && $this->universe->exists($round['round_id']);
    }

    public function hasEmpire(int $userId): bool
    {
        $round = $this->rounds->current();
        return $round !== null && $this->store->forPlayer($round['round_id'], $userId) !== null;
    }

    public function computers(): ?ComputerPlayers
    {
        return null;
    }

    // ------------------------------------------------------------------ the round

    /**
     * The round's settings for the Round page: how big the universe is and how its sectors are linked and zoned, and how ships earn turns
     * and travel. They come from the ruleset, so the page reads the same before and after the universe is made.
     */
    public function roundInfo(int $roundId): array
    {
        if ($this->rounds->details($roundId) === null) {
            return [];
        }
        $u = $this->ruleset->universe();
        $z = $this->ruleset->zones();
        $row = fn(string $key, string $label, string $value, mixed $data): array => ['key' => $key, 'label' => $this->lang->t("round.row.$label"),
            'value' => $value, 'data' => $data];
        $freePort = UniverseGenerator::zoneSize($u['sectors'], $z['free_port']);
        $conflict = UniverseGenerator::zoneSize($u['sectors'], $z['conflict']);
        return [['key' => 'round', 'title' => $this->lang->t('round.section.universe'), 'note' => null, 'rows' => [
            $row('sectors', 'sectors', $this->lang->number($u['sectors']), $u['sectors']),
            $row('radius', 'radius', $this->lang->t('traders.light_years', ['n' => $this->lang->number($u['radius'])]), $u['radius']),
            $row('layout', 'layout', $this->lang->t('traders.layout.' . $u['layout']), $u['layout']),
            $row('extra_links', 'extra_links', $this->lang->t('traders.range', $u['extra_links']), $u['extra_links']),
            $row('max_links', 'max_links', $this->lang->number($u['max_links']), $u['max_links']),
            $row('concord', 'concord', $this->lang->t('traders.concord_is'), true),
            $row('free_port', 'free_port', $this->lang->t('traders.sectors', ['n' => $this->lang->number($freePort)]), $freePort),
            $row('conflict', 'conflict', $this->lang->t('traders.sectors', ['n' => $this->lang->number($conflict)]), $conflict),
        ]], $this->travelInfo($row)];
    }

    /**
     * The Round page's section on turns and travel. It takes the core's `pace` place, the one the Round page keeps for how fast a game runs.
     * @param callable(string,string,string,mixed):array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function travelInfo(callable $row): array
    {
        $t = $this->ruleset->turns();
        $start = $this->ruleset->ship()['start_turns'];
        $travel = $this->ruleset->travel();
        $switch = fn(bool $on): string => $this->lang->t($on ? 'traders.on' : 'traders.off');
        return ['key' => 'pace', 'title' => $this->lang->t('round.section.travel'), 'note' => null, 'rows' => [
            $row('turns', 'turns', $this->lang->t('traders.turns_rate', ['turns' => $t['per_tick'], 'minutes' => $t['tick_minutes']]), $t),
            $row('turn_cap', 'turn_cap', $this->lang->number($t['cap']), $t['cap']),
            $row('start_turns', 'start_turns', $this->lang->number($start), $start),
            $row('max_jumps', 'max_jumps', $this->lang->number($travel['max_jumps']), $travel['max_jumps']),
            $row('free_flight', 'free_flight', $switch($travel['free_flight']['enabled']), $travel['free_flight']['enabled']),
            $row('long_range_scan', 'long_range_scan', $switch($travel['long_range_scan']['enabled']), $travel['long_range_scan']['enabled']),
            $row('fog', 'fog', $this->lang->t('traders.fog.' . $travel['fog']), $travel['fog']),
        ]];
    }

    // ------------------------------------------------------------------ how the game looks

    public function homePath(): string
    {
        return $this->paths->url('/galaxy');
    }

    /**
     * The ruleset's navigation with the family's own links: the bar's "My empire" link goes to the core's /empire, which a Traders game
     * answers with the galaxy page, so it is hidden and the Galaxy, Ship and Navigation links take its place.
     */
    public function navigation(): array
    {
        $nav = $this->navigationWithoutEmpire();
        $own = [['key' => 'galaxy', 'label' => 'page.galaxy', 'path' => '/galaxy', 'audience' => 'players'],
            ['key' => 'ship', 'label' => 'page.ship', 'path' => '/ship', 'audience' => 'players'],
            ['key' => 'navigate', 'label' => 'page.navigate', 'path' => '/navigate', 'audience' => 'players']];
        foreach (array_reverse($own) as $link) {
            if (!in_array($link['key'], array_column($nav['links'], 'key'), true)) {
                array_unshift($nav['links'], $link);
            }
        }
        return $nav;
    }

    /** The round's universe, on the core's graph map. */
    public function map(): GameMap
    {
        return $this->universe->map;
    }

    /**
     * The player's ship as the galaxy map knows it, when the ruleset's fog asks the map to (`travel.fog`: `explored`): the map then shows
     * the player only what the ship has explored, and the ships in its own sector. With no fog the ships are not on the map, so a map that
     * shows every sector to everyone does not show where everyone is.
     */
    public function mapSubject(int $userId): ?array
    {
        $round = $this->fog ? $this->rounds->current() : null;
        $ship = $round === null ? null : $this->store->forPlayer($round['round_id'], $userId);
        return $ship === null ? null : ['kind' => 'empire', 'ref' => $ship->id];
    }

    /**
     * What the map calls the ships on it: their names.
     * @param list<array{kind:string, ref:int}> $things
     * @return array<string,string> "empire:<ship id>" => the ship's name
     */
    private function shipNames(array $things): array
    {
        $ids = array_map(static fn(array $t): int => $t['ref'], array_filter($things, static fn(array $t): bool => $t['kind'] === 'empire'));
        $out = [];
        foreach ($this->store->names(array_values($ids)) as $id => $name) {
            $out["empire:$id"] = $name;
        }
        return $out;
    }

    /** A note under every page's header when the ship's turns are nearly or completely full. */
    public function notes(int $userId): array
    {
        $note = $this->overview->note($userId);
        return $note === null ? [] : [$note];
    }

    // ------------------------------------------------------------------ the task

    /**
     * - traders_reminders: tells the captains who switched it on that their ship's turns are full, once each time it fills. Turns themselves
     *   are not handed out by a task: each ship is paid what it is owed whenever it is next seen. Checked every five minutes; running it more
     *   often, less often or twice at once changes nothing but how soon a reminder comes.
     */
    public function schedule(Scheduler $scheduler): void
    {
        $scheduler->register('traders_reminders', fn(): string => 'sent ' . $this->ships->remind() . ' reminder(s)', 5);
    }

    // ------------------------------------------------------------------ the API

    /**
     * What GET /api/v1/me adds to the player's account: the running round's universe (its sectors, links and zones), the round, whether it
     * is open, the galactic date and the player's ship.
     * @return array<string,mixed>
     */
    public function apiState(int $userId): array
    {
        return $this->api->state($userId);
    }

    /** create_ship, move, free_flight, autopilot, local_scan, long_range_scan and turns_reminder (TradersApi). */
    public function apiActions(): array
    {
        return $this->api->actions();
    }

    /** GET /api/v1/ship, plot and explored (TradersApi). */
    public function apiLists(): array
    {
        return $this->api->lists();
    }

    /**
     * What the player sees of the running round: the `round` (null with none), whether it is `open`, the galactic date and the player's own
     * `ship` (null before it is made), described in full (Overview::describe()).
     * @return array{round:?array{round_id:int, name:string, number:int}, open:bool, gsd:?array{day:int, hundredths:int, text:string}, ship:?array<string,mixed>}
     */
    public function overview(int $userId): array
    {
        return $this->overview->of($userId);
    }

    /**
     * The player's own ship, described, for the API's lists.
     * @return array<string,mixed>
     * @throws GameError no_round, no_ship
     */
    public function mine(int $userId): array
    {
        return $this->overview->describe($this->shipOf($userId));
    }

    /**
     * The player's ship in the running round.
     * @throws GameError no_round, no_ship
     */
    public function shipOf(int $userId): Ship
    {
        $round = $this->rounds->current() ?? throw new GameError('no_round');
        return $this->store->forPlayer($round['round_id'], $userId) ?? throw new GameError('no_ship');
    }

    // ------------------------------------------------------------------ the admin's pages

    /** The admin's Universe page. */
    public function adminLinks(): array
    {
        return [['/admin/universe', 'Universe']];
    }

    public function adminRoutes(Router $router, AdminWeb $web): void
    {
        $page = new AdminUniverseController($web->view, $web->auth, $web->csrf, $web->session, $this, $web->lang, $web->log, $web->config);
        $router->get('/admin/universe', [$page, 'index']);
        $router->post('/admin/universe/create', [$page, 'create']);
        $router->post('/admin/universe/regenerate', [$page, 'regenerate']);
    }

    // ------------------------------------------------------------------ pages

    public function routes(Router $router, Web $web): void
    {
        $pages = new TradersPagesController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang);
        $router->get($this->paths->url('/galaxy'), [$pages, 'galaxy']);
        $router->post($this->paths->url('/galaxy/join'), [$pages, 'join']);
        $router->get($this->paths->url('/ship'), [$pages, 'ship']);
        $router->post($this->paths->url('/ship/reminder'), [$pages, 'reminder']);
        $travel = new TradersTravelPagesController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang);
        $router->get($this->paths->url('/navigate'), [$travel, 'show']);
        foreach (['move', 'fly', 'autopilot', 'scan', 'longscan'] as $action) {
            $router->post($this->paths->url('/navigate/' . $action), [$travel, $action]);
        }
        // the core's own links to the player's game page name /empire
        if ($this->paths->url('/galaxy') !== '/empire') {
            $router->get('/empire', $this->redirectHome(...));
        }
    }
}
