<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Controllers\OrdersPagesController;
use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\GamePaths;
use RealmForge\Core\Hooks;
use RealmForge\Core\Lang;
use RealmForge\Core\MapHooks;
use RealmForge\Core\ModuleHost;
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
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * The Orders family's services for one ruleset, built once per request (or test): what the core's pages, the scheduler and the JSON
 * API reach through FamilyGame (docs/ORDERS_PLAN.md#architecture). Phase 1 gives the family its place in the core: rounds with their
 * map and their turns, the rankings, news and the map, and the task that settles each turn at the fixed hour. Joining, orders and
 * reports come in the phases after it.
 */
final class Game implements FamilyGame, RoundHooks
{
    /** The family's hook points, besides the core's (Hooks::CORE). Both listen, and both came in module API 2. */
    public const HOOKS = [
        'orders.set' => 'listen',        // {round_id, turn_no, side_id, unit_id, order}: a side wrote or changed an order
        'orders.resolved' => 'listen',   // {round_id, turn_no}: a turn was settled
    ];

    public readonly Hooks $hooks;
    public readonly NewsService $news;
    public readonly Players $players;
    public readonly RoundService $rounds;
    public readonly SideStore $sides;
    public readonly TurnService $turns;
    public readonly GameMap $map;
    private readonly RoundRules $rules;
    private readonly GamePaths $paths;
    private readonly Lang $lang;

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
        $this->sides = new SideStore($db);
        $this->turns = new TurnService($db, $clock, TurnClock::fromTurns($ruleset->turns()), $this->news, $this->hooks, $ruleset->key(), $this->sides);
        $this->map = new GameMap($db, $clock, $this->random, $ruleset->map(), $this->lang, new MapHooks(describe: $this->describeUnits(...)));
        $this->rules = new RoundRules($this->map, $this->turns, $this->sides, max(1, (int)($config['rounds']['hall_of_fame'] ?? 10)));
        $this->rounds = new RoundService($db, $ruleset->key(), $clock, $this, $this->news, (array)($config['rounds'] ?? []), $this->hooks,
            null, $ruleset->roundNames(), $this->random);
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

    public function computers(): null
    {
        return null;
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
            ['key' => 'turn_length', 'label' => $this->lang->t('round.row.turn_length'),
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

    // ------------------------------------------------------------------ the task

    /**
     * - turns: settles the turns that have reached their deadline, each in its own transaction (it keeps its own progress, so it
     *   runs outside the clock's transaction), and opens the next. Checked every minute, since it compares a stored deadline and not
     *   a count of intervals: running more often, less often, or twice at once changes nothing.
     */
    public function schedule(Scheduler $scheduler): void
    {
        $scheduler->register('turns', fn(): string => 'settled ' . $this->turns->run() . ' turn(s)', 1, true);
    }

    // ------------------------------------------------------------------ the API

    public function apiState(int $userId): array
    {
        $round = $this->rounds->current();
        $side = $round === null ? null : $this->sides->forPlayer($round['round_id'], $userId);
        return ['side' => $side === null ? null : $side + ['units' => count($this->sides->unitIds($side['side_id']))],
            'turn' => $round === null ? null : $this->turns->open($round['round_id'])];
    }

    public function apiActions(): array
    {
        return [];
    }

    /** GET /api/v1/turn: the open turn, or null. */
    public function apiLists(): array
    {
        return ['turn' => function (int $userId, array $query): array {
            $round = $this->rounds->current();
            return ['turn' => $round === null ? null : $this->turns->open($round['round_id'])];
        }];
    }

    // ------------------------------------------------------------------ pages

    public function routes(Router $router, Web $web): void
    {
        $pages = new OrdersPagesController($web->view, $this, $web->players, $web->lang);
        $router->get($this->paths->url('/orders'), [$pages, 'show']);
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
