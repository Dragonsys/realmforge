<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Controllers\GameController;
use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\Messages;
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

    /** @param array<string,mixed> $config the server settings (security.password_min_length, ...) */
    public function __construct(
        public readonly Database $db,
        public readonly RulesetInterface $ruleset,
        array $config = [],
        public readonly Clock $clock = new Clock(),
        ?Random $random = null,
    ) {
        $this->store = new EmpireStore($db, $clock, $ruleset);
        $this->news = new NewsService($db, $clock);
        $this->players = new Players($db, $clock,
            (int)($config['security']['password_min_length'] ?? 8), (int)($config['security']['password_max_length'] ?? 72));
        $this->protection = new Protection($ruleset, $clock);
        $this->empires = new EmpireService($db, $ruleset, $this->store, $this->news, $clock);
        $this->military = new MilitaryService($ruleset, $this->empires);
        $this->land = new LandService($db, $ruleset, $this->empires, $this->protection);
        $this->turns = new TurnService($db, $ruleset, $this->empires, $this->news, $this->protection, $clock);
        $this->orders = new OrderService($db, $ruleset, $this->empires, $this->turns, $this->news, $clock);
        $this->messages = new Messages($db, $clock, (int)($config['messages']['per_hour'] ?? 20));
        $this->alliances = new AllianceService($db, $ruleset, $this->store, $this->news, $clock);
        $this->diplomacy = new DiplomacyService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->alliances,
            $this->news, $clock);
        $random ??= new SystemRandom();
        $this->combat = new CombatService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->protection,
            $this->news, $clock, $random, $this->diplomacy);
        $this->ops = new OpService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->protection,
            $this->news, $clock, $random, $this->diplomacy);
        $this->calendar = new CalendarService($db, $ruleset, $this->empires, $this->orders, $this->combat, $this->ops,
            $this->turns, $this->protection, $this->news, $clock);
        $this->market = new MarketService($db, $ruleset, $this->store, $this->empires, $this->news, $clock);
        $this->trade = new TradeService($db, $ruleset, $this->store, $this->empires, $this->news, $clock);
        $this->rounds = new RoundService($db, $ruleset->key(), $clock, $this);
    }

    /** A new round: the land market's and the world market's opening stock. */
    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        $this->land->roundStarted($db, $roundId, $now);
        $this->market->roundStarted($db, $roundId, $now);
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
        if ($this->market->enabled()) {
            $scheduler->register('market', fn(int $cycles): string =>
                'refilled ' . $this->market->refill($cycles, $this->clock->now()) . ' good(s), closed '
                . $this->market->expire() . ' listing(s) and ' . $this->trade->expire() . ' deal(s)', 60);
        }
    }

    public function routes(Router $router, Web $web): void
    {
        $play = new GameController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang);
        $router->get('/empire', [$play, 'show']);
        $router->post('/empire/new', [$play, 'create']);
        $router->post('/empire/turns', [$play, 'turns']);
        $router->post('/empire/build', [$play, 'build']);
        $router->post('/empire/train', [$play, 'train']);
        $router->post('/empire/release', [$play, 'release']);
        $router->post('/empire/land', [$play, 'buyLand']);
        $router->post('/empire/tax', [$play, 'tax']);
    }
}
