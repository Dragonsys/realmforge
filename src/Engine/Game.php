<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Controllers\EmpirePagesController;
use RealmForge\Controllers\GameController;
use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\Hooks;
use RealmForge\Core\Messages;
use RealmForge\Core\Lang;
use RealmForge\Core\NewsService;
use RealmForge\Core\Players;
use RealmForge\Core\Random;
use RealmForge\Core\RoundHooks;
use RealmForge\Core\RoundService;
use RealmForge\Core\Router;
use RealmForge\Core\Scheduler;
use RealmForge\Core\SystemRandom;
use RealmForge\Core\Web;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * The empire family's services for one ruleset, built once per request (or test) and shared by the pages, the timed
 * tasks and, later, the JSON API.
 */
final class Game implements FamilyGame, RoundHooks
{
    public readonly EmpireStore $store;
    public readonly NewsService $news;
    public readonly Players $players;
    public readonly RoundService $rounds;
    public readonly Protection $protection;
    public readonly EmpireService $empires;
    public readonly MilitaryService $military;
    public readonly LandService $land;
    public readonly TurnService $turns;
    public readonly OrderService $orders;
    public readonly CalendarService $calendar;
    public readonly CombatService $combat;
    public readonly OpService $ops;
    public readonly AllianceService $alliances;
    public readonly DiplomacyService $diplomacy;
    public readonly Messages $messages;
    public readonly MarketService $market;
    public readonly TradeService $trade;
    public readonly Hooks $hooks;
    private int $hallOfFameSize;

    /** @param array<string,mixed> $config the server settings (security.password_min_length, ...) */
    public function __construct(
        public readonly Database $db,
        public readonly RulesetInterface $ruleset,
        array $config = [],
        public readonly Clock $clock = new Clock(),
        ?Random $random = null,
    ) {
        $this->hooks = new Hooks();
        $this->hooks->declare(self::HOOKS);
        $this->store = new EmpireStore($db, $clock, $ruleset);
        $this->news = new NewsService($db, $clock, $this->hooks);
        $this->players = new Players($db, $clock,
            (int)($config['security']['password_min_length'] ?? 8), (int)($config['security']['password_max_length'] ?? 72));
        $this->protection = new Protection($ruleset, $clock);
        $this->empires = new EmpireService($db, $ruleset, $this->store, $this->news, $clock, $this->hooks);
        $this->military = new MilitaryService($ruleset, $this->empires);
        $this->land = new LandService($db, $ruleset, $this->empires, $this->protection);
        $random ??= new SystemRandom();
        $this->turns = new TurnService($db, $ruleset, $this->empires, $this->news, $this->protection, $clock, $this->hooks,
            $random);
        $this->orders = new OrderService($db, $ruleset, $this->empires, $this->turns, $this->news, $clock);
        $this->messages = new Messages($db, $clock, (int)($config['messages']['per_hour'] ?? 20));
        $this->alliances = new AllianceService($db, $ruleset, $this->store, $this->news, $clock);
        $this->diplomacy = new DiplomacyService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->alliances,
            $this->news, $clock);
        $this->combat = new CombatService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->protection,
            $this->news, $clock, $random, $this->diplomacy, $this->hooks);
        $this->ops = new OpService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->protection,
            $this->news, $clock, $random, $this->diplomacy);
        $this->calendar = new CalendarService($db, $ruleset, $this->empires, $this->orders, $this->combat, $this->ops,
            $this->turns, $this->news, $clock);
        $this->market = new MarketService($db, $ruleset, $this->empires, $this->news, $clock);
        $this->trade = new TradeService($db, $ruleset, $this->store, $this->empires, $this->news, $clock);
        $this->rounds = new RoundService($db, $ruleset->key(), $clock, $this, $this->news, (array)($config['rounds'] ?? []),
            $this->hooks);
        $this->hallOfFameSize = max(1, (int)($config['rounds']['hall_of_fame'] ?? 10));
        $this->hooks->add('news.posted', new Notices($db, $this->messages, new Lang($ruleset->key())), 10, 'engine');
    }

    /** A new round: the land market's and the world market's opening stock. */
    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        $this->land->roundStarted($db, $roundId, $now);
        $this->market->roundStarted($db, $roundId, $now);
    }

    /**
     * The empire family's hook points, besides the core's (Hooks::CORE). All listen.
     */
    public const HOOKS = [
        'empire.founded' => 'listen',          // {round_id, empire_id, user_id, name}
        'empire.turns_spent' => 'listen',      // {empire_id, action, turns, events}
        'empire.attack_resolved' => 'listen',  // {attack_id, attacker_id, defender_id, type, won, report}
    ];

    public function hooks(): Hooks
    {
        return $this->hooks;
    }

    public function players(): Players
    {
        return $this->players;
    }

    public function rounds(): RoundService
    {
        return $this->rounds;
    }

    public function news(): NewsService
    {
        return $this->news;
    }

    public function rankings(int $roundId, int $limit): array
    {
        return $this->store->rankings($roundId, $limit);
    }

    /** Every empire's final place, with its player, land, population, race and alliance tag. */
    public function finalStandings(Database $db, int $roundId): array
    {
        $rows = $db->fetchAll(
            'SELECT e.empire_id, e.name, e.score, e.population, e.race, u.username, a.tag,
                    (SELECT COALESCE(SUM(l.amount), 0) FROM empire_land l WHERE l.empire_id = e.empire_id) AS land
             FROM empires e JOIN users u ON u.user_id = e.user_id
             LEFT JOIN alliance_members m ON m.empire_id = e.empire_id LEFT JOIN alliances a ON a.alliance_id = m.alliance_id
             WHERE e.round_id = :r ORDER BY e.score DESC, e.empire_id',
            ['r' => $roundId]
        );
        return array_map(static fn(array $r): array => ['subject_id' => (int)$r['empire_id'], 'name' => (string)$r['name'],
            'player' => (string)$r['username'], 'score' => (int)$r['score'],
            'details' => ['land' => (int)$r['land'], 'population' => (int)$r['population'], 'race' => $r['race'],
                'alliance' => $r['tag']]], $rows);
    }

    /**
     * The top empires and alliances by score (rounds.hall_of_fame places each), and the empire with the most of each
     * of the ruleset's honours (ties to the higher score, then the older empire; none when nobody has any).
     */
    public function hallOfFame(Database $db, int $roundId): array
    {
        $out = [];
        $standings = $this->finalStandings($db, $roundId);
        foreach (array_slice($standings, 0, $this->hallOfFameSize) as $s) {
            $out[] = ['category' => 'empire', 'name' => $s['name'], 'player' => $s['player'], 'value' => $s['score'],
                'details' => $s['details']];
        }
        foreach ($this->alliances->rankings($roundId, $this->hallOfFameSize) as $a) {
            $out[] = ['category' => 'alliance', 'name' => $a['name'], 'player' => null, 'value' => $a['score'],
                'details' => ['tag' => $a['tag'], 'members' => $a['members']]];
        }
        foreach ($this->ruleset->honours() as $key => $measure) {
            $best = null;
            $bestValue = 0;
            foreach ($standings as $s) {
                $e = $this->store->load($s['subject_id']);
                $value = $e === null ? 0 : $this->measure($e->state, $measure);
                if ($value > $bestValue) {
                    [$best, $bestValue] = [$s, $value];
                }
            }
            if ($best !== null) {
                $out[] = ['category' => "honour.$key", 'name' => $best['name'], 'player' => $best['player'],
                    'value' => $bestValue, 'details' => ['measure' => $measure]];
            }
        }
        return $out;
    }

    /** Every empire of the round goes, with all it owned (the tables cascade), and so do its alliances and markets. */
    public function roundPurge(Database $db, int $roundId): void
    {
        foreach (['empires', 'alliances', 'land_market', 'world_market'] as $table) {
            $db->execute("DELETE FROM $table WHERE round_id = :r", ['r' => $roundId]);
        }
    }

    /**
     * The daily reset for the active round: each empire's +turns bonus, the ruleset's dailyReset() news, and the
     * resources it gives.
     * @return int news posted
     */
    public function daily(): int
    {
        $this->turns->dailyBonus();
        $round = $this->rounds->current();
        if ($round === null) {
            return 0;
        }
        $scores = [];
        foreach ($this->db->fetchAll('SELECT empire_id, score FROM empires WHERE round_id = :r', ['r' => $round['round_id']]) as $r) {
            $scores[(int)$r['empire_id']] = (int)$r['score'];
        }
        $posted = 0;
        foreach ($this->ruleset->dailyReset($scores) as $item) {
            $empire = $item['empire'];
            if ($empire !== null && ($item['resources'] ?? []) !== []) {
                $this->empires->change($empire, static function (Empire $e) use ($item): void {
                    $e->state = Costs::receive($e->state, $item['resources']);
                });
            }
            $name = $empire === null ? null : $this->store->load($empire)?->name;
            $this->news->post($round['round_id'], $empire, $item['event'], $item['params'], $empire === null, $name);
            $posted++;
        }
        return $posted;
    }

    /** How much of a Hall of Fame measure the state has (see RulesetInterface::honours()). */
    private function measure(EmpireState $s, string $measure): int
    {
        [$kind, $item] = array_pad(explode('.', $measure, 2), 2, '');
        return match ($kind) {
            'land' => $s->totalLand(),
            'population' => $s->population,
            'military' => array_sum(array_filter($s->units, fn(int $n, string $u): bool =>
                ($this->ruleset->units()[$u]['role'] ?? 'military') === 'military', ARRAY_FILTER_USE_BOTH)),
            'resource' => $s->resources[$item] ?? 0,
            'unit' => $s->units[$item] ?? 0,
            'building' => $s->buildings[$item] ?? 0,
            default => 0,
        };
    }

    public function apiState(int $userId): array
    {
        return (new EmpireApi($this))->state($userId);
    }

    public function apiActions(): array
    {
        return (new EmpireApi($this))->actions();
    }

    public function homePath(): string
    {
        return '/empire';
    }

    /**
     * - turns (DailyTurns and ContinuousWithActions): one turn (or action turn) for every empire each day / turns per
     *   day, up to the cap.
     * - economy (ContinuousWithActions): ticks every empire that is due; checked every minute, in batches.
     * - world_day (WorldCalendar): applies finished in-game days; checked every minute, in batches.
     * - orders (rulesets with orders): resolves the orders that have arrived; every minute, in batches.
     * - attacks (rulesets with attack types): fights the attacks that have arrived; every minute, in batches.
     * - ops (rulesets with ops): resolves planned ops that are due and drops expired effects; every minute.
     * - land_market (rulesets with a land market): the hourly refill.
     * - daily (every ruleset): the ruleset's daily reset, such as a daily prize; once a day.
     * - market (rulesets with a world market or trade): the hourly refill, and closing expired listings and deals.
     */
    public function schedule(Scheduler $scheduler): void
    {
        if ($this->turns->accrues()) {
            $scheduler->register('turns', fn(int $cycles): string =>
                'gave ' . $cycles . ' turn(s) to ' . $this->turns->accrue($cycles) . ' empire(s)', $this->turns->accrualMinutes());
        }
        if ($this->ruleset->turnModel() === TurnModel::ContinuousWithActions) {
            $scheduler->register('economy', fn(): string => 'ticked ' . $this->turns->economy() . ' empire(s)', 1, true);
        }
        if ($this->calendar->enabled()) {
            $scheduler->register('world_day', fn(): string => 'advanced ' . $this->calendar->advance() . ' empire(s)', 1, true);
        }
        if ($this->orders->enabled()) {
            $scheduler->register('orders', fn(): string => 'resolved ' . $this->orders->resolve() . ' order(s)', 1, true);
        }
        if ($this->combat->enabled()) {
            $scheduler->register('attacks', fn(): string => 'fought ' . $this->combat->resolve() . ' attack(s)', 1, true);
        }
        if ($this->ops->enabled()) {
            $scheduler->register('ops', fn(): string => 'resolved ' . $this->ops->resolve() . ' op(s)', 1, true);
        }
        if ($this->land->enabled()) {
            $scheduler->register('land_market', fn(int $cycles): string =>
                'refilled the land market in ' . $this->land->refill($cycles, $this->clock->now()) . ' round(s)', 60);
        }
        $scheduler->register('daily', fn(): string => 'posted ' . $this->daily() . ' daily item(s)', 1440);
        if ($this->market->enabled()) {
            $scheduler->register('market', fn(int $cycles): string =>
                'refilled ' . $this->market->refill($cycles, $this->clock->now()) . ' good(s), closed '
                . $this->market->expire() . ' listing(s) and ' . $this->trade->expire() . ' deal(s)', 60);
        }
    }

    public function routes(Router $router, Web $web): void
    {
        $pages = new EmpirePagesController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang);
        $play = new GameController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang, $pages);
        $router->get('/empire', [$play, 'show']);
        $router->post('/empire/new', [$play, 'create']);
        $router->post('/empire/turns', [$play, 'turns']);
        $router->post('/empire/build', [$play, 'build']);
        $router->post('/empire/train', [$play, 'train']);
        $router->post('/empire/release', [$play, 'release']);
        $router->post('/empire/land', [$play, 'buyLand']);
        $router->post('/empire/tax', [$play, 'tax']);
        $router->get('/empire/war', [$pages, 'war']);
        $router->get('/empire/plans', [$pages, 'plans']);
        $router->get('/empire/diplomacy', [$pages, 'diplomacy']);
        $router->get('/empire/market', [$pages, 'market']);
        $router->get('/messages', [$pages, 'messages']);
        $router->get('/messages/{id}', [$pages, 'message']);
        $router->post('/empire/act/{action}', [$pages, 'act']);
    }
}
