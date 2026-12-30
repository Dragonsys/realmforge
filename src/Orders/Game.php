<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Controllers\OrdersPagesController;
use RealmForge\Controllers\ReportsPagesController;
use RealmForge\Controllers\AdminTurnController;
use RealmForge\Core\AdminWeb;
use RealmForge\Core\Clock;
use RealmForge\Core\ComputerChat;
use RealmForge\Core\ComputerLlm;
use RealmForge\Core\ComputerLlmLog;
use RealmForge\Core\ComputerLlmSettings;
use RealmForge\Core\ComputerPlayers;
use RealmForge\Core\ComputerSettings;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyAdminPages;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\GamePaths;
use RealmForge\Core\Hooks;
use RealmForge\Core\Lang;
use RealmForge\Core\LlmPrompts;
use RealmForge\Core\MapHooks;
use RealmForge\Core\ModuleHost;
use RealmForge\Core\Messages;
use RealmForge\Core\ModuleLimits;
use RealmForge\Core\NewsService;
use RealmForge\Core\PlayerEditor;
use RealmForge\Core\Players;
use RealmForge\Core\Random;
use RealmForge\Core\RoundHooks;
use RealmForge\Core\RoundService;
use RealmForge\Core\Router;
use RealmForge\Core\Scheduler;
use RealmForge\Core\SystemRandom;
use RealmForge\Core\Web;
use RealmForge\Orders\Computer\LastCall;
use RealmForge\Orders\Computer\OrdersHost;
use RealmForge\Orders\Computer\OrdersStrategy;
use RealmForge\Orders\Rulesets\ConfigOrdersRuleset;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * The Orders family's services for one ruleset, built once per request (or test): what the core's pages, the scheduler and the JSON
 * API reach through FamilyGame (docs/ORDERS_PLAN.md#architecture). Phase 1 gave the family its place in the core: rounds with their
 * map and their turns, the rankings, news and the map, and the task that settles each turn at the fixed hour. Phase 2 adds the
 * sides and their units (joining), the sealed orders of the open turn (OrderBook), the order page and the API calls for them. Phase 3 is
 * the settlement itself: the Resolver and what the task does with its answer (Settlement). Phase 4 adds the turn report each side gets (ReportService),
 * its pages and API calls, and the turn tools of the admin.
 */
final class Game implements FamilyGame, FamilyAdminPages, RoundHooks
{
    /** The family's hook points, besides the core's (Hooks::CORE). Both listen, and both came in module API 2. */
    public const HOOKS = [
        // {round_id, turn_no, side_id, units, slots, cleared}: a side wrote or changed (cleared false) or took back (cleared true) the orders of
        // these units and the orders it gave as a whole in these slots (`slots`; it holds no unit). It carries no order: a module that listens learns that a side acted, never what it ordered (orders are sealed).
        'orders.set' => 'listen',
        'orders.resolved' => 'listen',   // {round_id, turn_no}: a turn was settled
    ];

    public readonly Hooks $hooks;
    public readonly NewsService $news;
    public readonly Players $players;
    public readonly RoundService $rounds;
    public readonly SideStore $sides;
    public readonly TurnService $turns;
    public readonly RoundMap $facts;
    public readonly UnitService $units;
    public readonly OrderBook $book;
    public readonly ReportService $reports;
    public readonly SideService $joiner;
    public readonly GameMap $map;
    private readonly RoundRules $rules;
    private ?PlaceOwners $owners = null;
    private readonly GamePaths $paths;
    private readonly Lang $lang;
    private readonly OrdersApi $api;
    private readonly ComputerPlayers $computers;
    private readonly LastCall $lastCall;

    /** @param array<string,mixed> $config the server settings (security.password_min_length, rounds, ...) */
    public function __construct(
        public readonly Database $db,
        public readonly OrdersRulesetInterface $ruleset,
        private array $config = [],
        public readonly Clock $clock = new Clock(),
        private ?Random $random = null,
    ) {
        $this->random ??= new SystemRandom();
        $this->paths = new GamePaths($ruleset->paths());
        $this->lang = new Lang($ruleset->key());
        $this->hooks = new Hooks();
        $this->hooks->declare(self::HOOKS);
        $this->news = new NewsService($db, $clock, $this->hooks);
        $this->players = new Players($db, $clock,
            (int)($config['security']['password_min_length'] ?? 8), (int)($config['security']['password_max_length'] ?? 72));
        $this->sides = new SideStore($db, $ruleset->rankings()['tiebreak']);
        $this->map = new GameMap($db, $clock, $this->random, $ruleset->map(), $this->lang,
            new MapHooks(describe: $this->describeUnits(...), holders: $this->ownsPlaces() ? $this->holders(...) : null,
                // the map is the round's once a side has joined: its units and holdings stand on the places
                locked: fn(int $roundId): bool => $this->sides->countAll($roundId) > 0));
        $this->facts = new RoundMap($db);
        $this->units = new UnitService($db, $this->map, $ruleset, $this->facts);
        $this->rounds = new RoundService($db, $ruleset->key(), $clock, $this, $this->news, (array)($config['rounds'] ?? []), $this->hooks,
            null, $ruleset->roundNames(), $this->random);
        $turnClock = TurnClock::fromTurns($ruleset->turns());
        $this->book = new OrderBook($db, $clock, $turnClock, $ruleset, $this->facts, $this->units, $this->sides, $this->hooks, $this->map);
        $this->reports = new ReportService($db, $ruleset, $this->book, $this->sides, $this->news);
        $scorer = new SideScorer($db, $ruleset, $this->sides);
        $settlement = new Settlement($db, $ruleset, $this->facts, $this->map, $this->news, $this->reports, $this->sides, $this->units, $scorer);
        $this->owners = new PlaceOwners($ruleset, $settlement, $this->sides);
        $this->turns = new TurnService($db, $clock, $turnClock, $this->news, $this->hooks, $ruleset->key(), $this->sides, $settlement,
            $this->rounds, $ruleset->idle());
        $this->joiner = new SideService($db, $clock, $ruleset, $this->sides, $this->units, $this->news, $this->lang, $scorer);
        $this->api = new OrdersApi($this);
        $this->rules = new RoundRules($this->map, $this->turns, $this->sides, $scorer, max(1, (int)($config['rounds']['hall_of_fame'] ?? 10)));
        $this->startComputers($db, $clock);
    }

    // ------------------------------------------------------------------ the core's services

    public function players(): Players
    {
        return $this->players;
    }

    public function hooks(): Hooks
    {
        return $this->hooks;
    }

    public function moduleHost(string $module): ModuleHost
    {
        return new OrdersModuleHost($module);
    }

    public function random(): Random
    {
        return $this->random ?? throw new \LogicException('The game has its dice from the constructor on');
    }

    public function moduleLimits(string $module): ?ModuleLimits
    {
        return ModuleLimits::of($module, $this->ruleset->modules());
    }

    public function rounds(): RoundService
    {
        return $this->rounds;
    }

    public function news(): NewsService
    {
        return $this->news;
    }

    // ------------------------------------------------------------------ rankings and players

    public function rankings(int $roundId, int $limit, string $sort = 'score'): array
    {
        return $this->sides->rankings($roundId, $limit, $sort);
    }

    /** A side that is out of play is left out of the rankings; the family lists none of them as fallen yet (phase 2 keeps when a side went out). */
    public function fallen(int $roundId): array
    {
        return [];
    }

    public function titles(int $roundId): array
    {
        return [];
    }

    public function playerCount(int $roundId): int
    {
        return $this->sides->countInPlay($roundId);
    }

    public function activePlayerCount(int $roundId, int $since): int
    {
        return $this->sides->countInPlay($roundId, $since);
    }

    public function signupOpen(): bool
    {
        $round = $this->rounds->current();
        return $round !== null && ($this->rounds->isOpen($round) || $this->rounds->signingUp($round));
    }

    public function hasEmpire(int $userId): bool
    {
        $round = $this->rounds->current();
        return $round !== null && $this->sides->forPlayer($round['round_id'], $userId) !== null;
    }

    public function notes(int $userId): array
    {
        return [];
    }

    public function playerEditor(): ?PlayerEditor
    {
        return null;
    }

    public function computers(): ComputerPlayers
    {
        return $this->computers;
    }

    /**
     * The computer players service (docs/CORE_SPEC.md#computer-players): the core's, with this family's host (OrdersHost) and strategy
     * (OrdersStrategy). Orders have no inbox, so the chat part of the service has no messages to answer, and the model, when it is switched on,
     * is given the Orders wording of its prompts.
     */
    private function startComputers(Database $db, Clock $clock): void
    {
        $host = new OrdersHost($this, $this->lang, $this->random());
        $messages = new Messages($db, $clock);
        $messages->allowPlayers(false);
        $llm = new ComputerLlm($db, $clock, new ComputerLlmSettings($db, $clock, $this->config), new ComputerLlmLog($db, $clock));
        $prompts = new LlmPrompts(null, 'orders', OrdersStrategy::LLM_PERSONALITIES, 'side');
        $this->computers = new ComputerPlayers($db, $clock, $this->players, new ComputerSettings($db, $clock, $this->config), $this, $host,
            $this->random(), $llm, new ComputerChat($db, $clock, $messages, $llm, $host, $prompts, $this->random(), $this->lang), $prompts);
        $this->lastCall = new LastCall($this, $this->computers, $clock);
    }

    // ------------------------------------------------------------------ the round

    /** The round's settings for the Round page: how a turn runs. */
    public function roundInfo(int $roundId): array
    {
        if ($this->rounds->details($roundId) === null) {
            return [];
        }
        $turns = $this->ruleset->turns();
        return [['key' => 'pace', 'title' => $this->lang->t('round.section.pace'), 'note' => null, 'rows' => [
            ['key' => 'turn_hour', 'label' => $this->lang->t('round.row.turn_hour'),
                'value' => $this->lang->t('round.row.turn_hour_value', ['hour' => sprintf('%02d', $turns['hour'])]), 'data' => $turns['hour']],
            ['key' => 'turn_length', 'label' => $this->lang->t('round.row.orders_turn_length'),
                'value' => $this->lang->duration($turns['length_hours'] * 3600), 'data' => $turns['length_hours']],
        ]]];
    }

    public function roundModifiers(): array
    {
        return [];
    }

    public function roundModifiersOf(int $roundId): array
    {
        return [];
    }

    public function roundGoals(): array
    {
        return [];
    }

    public function roundGoalOf(int $roundId): ?array
    {
        return null;
    }

    public function roundSeasons(): array
    {
        return [];
    }

    public function roundSeasonOf(int $roundId): ?array
    {
        return null;
    }

    // RoundHooks: the core calls these through RoundService; RoundRules does the work.

    public function chooseModifiers(array $keys): array
    {
        return $this->rules->chooseModifiers($keys);
    }

    public function chooseGoal(string $key, mixed $target): array
    {
        return $this->rules->chooseGoal($key, $target);
    }

    public function chooseSeason(string $key): array
    {
        return $this->rules->chooseSeason($key);
    }

    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        $this->rules->roundStarted($db, $roundId, $now);
    }

    public function finalStandings(Database $db, int $roundId): array
    {
        return $this->rules->finalStandings($db, $roundId);
    }

    public function hallOfFame(Database $db, int $roundId): array
    {
        return $this->rules->hallOfFame($db, $roundId);
    }

    public function inPlay(Database $db, int $roundId): int
    {
        return $this->rules->inPlay($db, $roundId);
    }

    public function roundPurge(Database $db, int $roundId): void
    {
        $this->rules->roundPurge($db, $roundId);
    }

    // ------------------------------------------------------------------ how the game looks

    public function homePath(): string
    {
        return $this->paths->url('/orders');
    }

    public function paths(): GamePaths
    {
        return $this->paths;
    }

    /**
     * The ruleset's navigation with the family's own link: the bar's "My empire" link goes to the core's /empire, which an Orders game
     * does not have as a page, so it is hidden and an Orders link takes its place (/empire still answers, with a redirect to the
     * Orders page, for the core's own links to it).
     */
    public function navigation(): array
    {
        $nav = $this->ruleset->navigation();
        $nav['hide'] = array_values(array_unique([...$nav['hide'], 'empire']));
        if (!in_array('orders', array_column($nav['links'], 'key'), true)) {
            array_unshift($nav['links'], ['key' => 'orders', 'label' => 'page.orders', 'path' => '/orders', 'audience' => 'players']);
        }
        if (!in_array('reports', array_column($nav['links'], 'key'), true)) {
            $at = array_search('orders', array_column($nav['links'], 'key'), true);
            array_splice($nav['links'], $at === false ? count($nav['links']) : $at + 1, 0,
                [['key' => 'reports', 'label' => 'page.reports', 'path' => '/reports', 'audience' => 'players']]);
        }
        return $nav;
    }

    /** The engine columns of the rankings table an Orders game has no use for (it has no land, people or net worth), and the ruleset's own. */
    public function rankingsHide(): array
    {
        return array_values(array_unique([...['land', 'population', 'networth', 'title_points'], ...$this->ruleset->rankingsHide()]));
    }

    public function layout(): array
    {
        return $this->ruleset->layout();
    }

    public function theme(): array
    {
        return $this->ruleset->theme();
    }

    public function images(): array
    {
        return $this->ruleset->images();
    }

    public function pagesOff(): array
    {
        return [];
    }

    // ------------------------------------------------------------------ the map

    public function map(): GameMap
    {
        return $this->map;
    }

    /**
     * The player's side as the map knows it: a viewer made of the side (kind `side`, which is where its explored places are kept) and
     * all its units still in play (kind `unit`), so what the side sees is what any of its units sees, and every one of them is its own
     * on the map. Null for a player with no side in the running round.
     */
    public function mapSubject(int $userId): ?array
    {
        $round = $this->rounds->current();
        $side = $round === null ? null : $this->sides->forPlayer($round['round_id'], $userId);
        if ($side === null) {
            return null;
        }
        return ['kind' => 'side', 'ref' => $side['side_id'],
            'things' => array_map(static fn(int $id): array => ['kind' => 'unit', 'ref' => $id], $this->sides->unitIds($side['side_id']))];
    }

    /**
     * The names of the units on the map: the unit's own name, or its type's. @param list<array{kind:string, ref:int}> $things
     * @return array<string,string> "unit:<id>" => name
     */
    private function describeUnits(int $roundId, array $things): array
    {
        $ids = array_values(array_map(static fn(array $t): int => $t['ref'], array_filter($things, static fn(array $t): bool => $t['kind'] === 'unit')));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAll('SELECT unit_id, type, name FROM ord_units WHERE round_id = ? AND unit_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            [$roundId, ...$ids]);
        $out = [];
        foreach ($rows as $r) {
            $out['unit:' . $r['unit_id']] = $r['name'] !== null && $r['name'] !== '' ? (string)$r['name'] : $this->lang->name((string)$r['type'], 'unit');
        }
        return $out;
    }

    /** Whether the ruleset's class has a `placeOwners()` of its own: the map asks the hook only then, so a game without one pays nothing for it. */
    private function ownsPlaces(): bool
    {
        return (new \ReflectionMethod($this->ruleset, 'placeOwners'))->getDeclaringClass()->getName() !== ConfigOrdersRuleset::class;
    }

    /**
     * Who holds each place of the round, for the map (MapHooks::holders): the ruleset's `placeOwners()`, checked.
     * @return array<string,array{kind:string, ref:int, name:string}>
     */
    private function holders(int $roundId): array
    {
        return $this->owners?->of($roundId) ?? [];
    }

    /**
     * The places the ruleset narrows an order to for a side, for the orders page and the computer players' view: each order type that may
     * name any place of the map (a unit's with `place` `any`, and a side's own that takes a place) the ruleset's `orderPlaces()` hook gave a
     * list for, with that list. A type missing from the answer may name every place. A ruleset with no hook of its own is never asked.
     * @return array<string,list<string>> order type => the places it may name
     */
    public function orderPlaces(int $roundId, int $sideId): array
    {
        if ((new \ReflectionMethod($this->ruleset, 'orderPlaces'))->getDeclaringClass()->getName() === ConfigOrdersRuleset::class) {
            return [];
        }
        $types = [];
        foreach ($this->ruleset->unitOrders() as $type => $rule) {
            if ($rule['place'] === 'any') {
                $types[] = (string)$type;
            }
        }
        foreach ($this->ruleset->sideOrders() as $type => $rule) {
            if ($rule['place'] !== 'none') {
                $types[] = (string)$type;
            }
        }
        return $types === [] ? [] : $this->book->narrowedPlaces($roundId, $sideId, $types);
    }

    // ------------------------------------------------------------------ the task

    /**
     * - turns: settles the turns that have reached their deadline, each in its own transaction (it keeps its own progress, so it
     *   runs outside the clock's transaction), and opens the next. Checked every minute, since it compares a stored deadline and not
     *   a count of intervals: running more often, less often, or twice at once changes nothing.
     * - computer_orders: in the last stretch before the orders lock, calls each computer player that has orders left to write (LastCall).
     * - computer_players: the computer players' own rhythm, as for the empire games (ComputerPlayers::run()): tops the round up to the target
     *   and wakes those that are due.
     */
    public function schedule(Scheduler $scheduler): void
    {
        $scheduler->register('turns', fn(): string => 'settled ' . $this->turns->run() . ' turn(s)', 1, true);
        $scheduler->register('computer_orders', fn(): string => $this->lastCall->run(), 1, true);
        $scheduler->register('computer_players', fn(): string => $this->computers->run(PHP_SAPI === 'cli' ? ComputerPlayers::sleeper() : null), 1, true);
    }

    // ------------------------------------------------------------------ the API

    public function apiState(int $userId): array
    {
        return $this->api->state($userId);
    }

    /** join, set_order, set_orders, clear_order, clear_orders, set_side_order, clear_side_order and rename_unit (OrdersApi). */
    public function apiActions(): array
    {
        return $this->api->actions();
    }

    /**
     * GET /api/v1/turn (the open turn, or null), GET /api/v1/orders (the caller's own orders for it, those of its units and those it gave as a whole), GET /api/v1/reports (the caller's
     * reports, newest first) and GET /api/v1/reports/{turn} (one of them).
     */
    public function apiLists(): array
    {
        return $this->api->lists();
    }

    /**
     * What the player sees of the running round, for the API and the order page: the `round` (null with none), the open `turn` (null
     * when none is open) with, for a player who has a side, how many of its units have an order (`ordered`) of how many it has
     * (`units`), and the player's own `side` (null before joining) with its `rank`, its `units` (see UnitService::forSide()) and its
     * own `orders` for the open turn and the `side_orders` it gave as a whole (no unit carries them). Nothing here is about another side.
     * @return array{round:?array<string,mixed>, turn:?array<string,mixed>, side:?array<string,mixed>}
     */
    public function overview(int $userId): array
    {
        $round = $this->rounds->current();
        if ($round === null) {
            return ['round' => null, 'turn' => null, 'side' => null];
        }
        $roundId = $round['round_id'];
        $side = $this->sides->forPlayer($roundId, $userId);
        $turn = $this->turns->open($roundId);
        if ($side === null) {
            return ['round' => $round, 'turn' => $turn === null ? null : $turn + ['ordered' => null, 'units' => null], 'side' => null];
        }
        $units = $side['status'] === 'out' ? [] : $this->units->forSide($roundId, $side['side_id']);
        $orders = $turn === null ? [] : $this->book->ofSide($roundId, $turn['turn_no'], $side['side_id']);
        $gave = $turn === null ? [] : $this->book->sideOrdersOf($roundId, $turn['turn_no'], $side['side_id']);
        return ['round' => $round,
            'turn' => $turn === null ? null : $turn + ['ordered' => count($orders), 'units' => count($units)],
            'side' => $side + ['rank' => $this->sides->rank($roundId, $side['side_id']), 'units' => $units, 'orders' => $orders, 'side_orders' => $gave]];
    }

    /**
     * The running round and the player's side in it, for an action.
     * @return array{0:int, 1:int} the round's id and the side's
     * @throws GameError no_round, no_side
     */
    public function sideOf(int $userId): array
    {
        $round = $this->rounds->current() ?? throw new GameError('no_round');
        $side = $this->sides->forPlayer($round['round_id'], $userId) ?? throw new GameError('no_side');
        return [$round['round_id'], $side['side_id']];
    }

    /**
     * The player's reports of settled turns, newest first (ReportService::list()). Only the player's own side is ever asked for.
     * @return list<array{turn_no:int, resolved_at:int, summary:array<string,int>}>
     * @throws GameError no_round, no_side
     */
    public function reportList(int $userId): array
    {
        [$round, $side] = $this->sideOf($userId);
        return $this->reports->list($round, $side);
    }

    /**
     * One report of the player's side.
     * @return array<string,mixed> see ReportBuilder
     * @throws GameError no_round, no_side, no_such_turn when the side has no report for that turn
     */
    public function report(int $userId, int $turnNo): array
    {
        [$round, $side] = $this->sideOf($userId);
        return $this->reports->one($round, $side, $turnNo) ?? throw new GameError('no_such_turn');
    }

    /**
     * How far the sides are with a turn, for the admin: how many are in play, how many have written an order and the names of those
     * that have not (OrderBook::progress()). It is all an admin is shown of the open turn's orders.
     * @return array{sides:int, written:int, waiting:list<string>}
     */
    public function turnProgress(int $roundId, int $turnNo): array
    {
        return $this->book->progress($roundId, $turnNo);
    }

    // ------------------------------------------------------------------ the admin's pages

    /** The admin's Turn page. */
    public function adminLinks(): array
    {
        return [['/admin/turn', 'Turn']];
    }

    public function adminRoutes(Router $router, AdminWeb $web): void
    {
        $page = new AdminTurnController($web->view, $web->auth, $web->csrf, $web->session, $this, $web->lang, $web->log, $web->config);
        $router->get('/admin/turn', [$page, 'index']);
        $router->post('/admin/turn/deadline', [$page, 'deadline']);
    }

    // ------------------------------------------------------------------ pages

    public function routes(Router $router, Web $web): void
    {
        $pages = new OrdersPagesController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang);
        $router->get($this->paths->url('/orders'), [$pages, 'show']);
        $router->post($this->paths->url('/orders/join'), [$pages, 'join']);
        $router->post($this->paths->url('/orders/order'), [$pages, 'order']);
        $router->post($this->paths->url('/orders/side-order'), [$pages, 'sideOrder']);
        $router->post($this->paths->url('/orders/rename'), [$pages, 'rename']);
        $reports = new ReportsPagesController($web->view, $this, $web->players, $web->lang);
        $router->get($this->paths->url('/reports'), [$reports, 'index']);
        $router->get($this->paths->url('/reports/{turn}'), [$reports, 'show']);
        if ($this->paths->url('/orders') !== '/orders') {
            $router->get('/orders', $this->redirect(...));
        }
        // the core's own links to the player's game page name /empire
        if ($this->paths->url('/orders') !== '/empire') {
            $router->get('/empire', $this->redirect(...));
        }
    }

    /** A 301 to the Orders page at the ruleset's address, with the query string kept. */
    private function redirect(): string
    {
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        if (!headers_sent()) {
            header('Location: ' . $this->homePath() . ($query === '' ? '' : '?' . $query), true, 301);
        }
        return '';
    }
}
