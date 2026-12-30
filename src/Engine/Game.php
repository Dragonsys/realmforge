<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Controllers\EmpirePagesController;
use RealmForge\Controllers\GameController;
use RealmForge\Core\Clock;
use RealmForge\Core\ComputerChat;
use RealmForge\Core\ComputerHost;
use RealmForge\Core\ComputerLlm;
use RealmForge\Core\ComputerLlmLog;
use RealmForge\Core\ComputerLlmSettings;
use RealmForge\Core\ComputerNames;
use RealmForge\Core\ComputerPlayers;
use RealmForge\Core\ComputerSettings;
use RealmForge\Core\ComputerStrategy;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameMap;
use RealmForge\Core\GamePaths;
use RealmForge\Core\Hooks;
use RealmForge\Core\Messages;
use RealmForge\Core\ModuleHost;
use RealmForge\Core\ModuleLimits;
use RealmForge\Core\ModuleRoutes;
use RealmForge\Core\Lang;
use RealmForge\Core\LlmPrompts;
use RealmForge\Core\NewsService;
use RealmForge\Core\PlayerEditor;
use RealmForge\Core\PlayerSettings;
use RealmForge\Core\Players;
use RealmForge\Core\Random;
use RealmForge\Core\RoundHooks;
use RealmForge\Core\RoundService;
use RealmForge\Core\Router;
use RealmForge\Core\Scheduler;
use RealmForge\Core\SystemRandom;
use RealmForge\Core\Web;
use RealmForge\Rulesets\InvalidRoundModifiers;
use RealmForge\Rulesets\InvalidRoundSeason;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\RulesetPages;
use RealmForge\Rulesets\RulesetTasks;
use RealmForge\Rulesets\TurnModel;
use RealmForge\Engine\Adapters\EmpireBoons;
use RealmForge\Engine\Computer\EmpireStrategy;
use RealmForge\Engine\Adapters\EmpirePurse;
use RealmForge\Engine\Adapters\EmpireRanked;
use RealmForge\Engine\Adapters\EmpireRoster;
use RealmForge\Engine\Adapters\EmpireStrike;
use RealmForge\Shared\Bank\BankFeature;
use RealmForge\Shared\Bank\BankService;
use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Ranked;
use RealmForge\Shared\Contracts\Roster;
use RealmForge\Shared\Contracts\Strike;
use RealmForge\Shared\Events\EventsFeature;
use RealmForge\Shared\Events\EventsService;
use RealmForge\Shared\Feature;
use RealmForge\Shared\Features;
use RealmForge\Shared\Offers\OffersFeature;
use RealmForge\Shared\Offers\OffersService;
use RealmForge\Shared\Pools\PoolsFeature;
use RealmForge\Shared\Pools\PoolsService;
use RealmForge\Shared\Titles\TitlesFeature;
use RealmForge\Shared\Titles\TitlesService;

/**
 * The empire family's services for one ruleset, built once per request (or test) and shared by the pages, the timed
 * tasks and, later, the JSON API.
 */
final class Game implements ComputerHost, FamilyGame, RoundHooks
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
    public readonly GroupAttackService $groups;
    public readonly OpService $ops;
    public readonly RaiderService $raiders;
    public readonly AllianceService $alliances;
    public readonly NationService $nations;
    public readonly AllianceRelations $relations;
    public readonly DiplomacyService $diplomacy;
    public readonly Messages $messages;
    public readonly MarketService $market;
    public readonly TradeService $trade;
    public readonly WorldService $world;
    public readonly ActionService $actions;
    public readonly NightlyService $nightly;
    public readonly Defeat $defeat;
    /** The computer players: who they are, how they play and when (Core\ComputerPlayers). */
    public readonly ComputerPlayers $computers;
    /** What ends a round from inside the game, and who may still join (the ruleset's `round` section). */
    public readonly RoundEnd $roundEnd;
    /** The round's map, or null when the ruleset has no `map` section. */
    public readonly ?GameMap $map;
    /** Who is in play, and the round's day (shared features read it). */
    public readonly Roster $roster;
    public readonly Hooks $hooks;
    public readonly PlayerSettings $playerSettings;
    public readonly TurnsWarning $turnsWarning;
    public readonly Targets $targets;
    public readonly Afford $afford;
    public readonly Bonuses $bonuses;
    /** Seconds after which a report about another empire is greyed out (reports.stale_minutes). */
    public readonly int $reportsStale;

    /** The round pools, or null when the ruleset has none (shared feature `pools`). */
    public readonly ?PoolsService $pools;

    /** The bank, or null when the ruleset has none (shared feature `bank`). */
    public readonly ?BankService $bank;

    /** The daily titles, or null when the ruleset has none (shared feature `daily_titles`). */
    public readonly ?TitlesService $titles;

    /** The offers, or null when the ruleset has none (shared feature `offers`). */
    public readonly ?OffersService $offers;

    /** The round-wide events, or null when the ruleset has none (shared feature `events`). */
    public readonly ?EventsService $events;

    /** @var array<string,Feature> the shared features the ruleset switches on */
    public readonly array $features;
    private int $hallOfFameSize;

    /** The rows of the Round settings page. */
    private RoundInfo $info;

    /** rounds.rank_by is `points` and the ruleset has daily titles: a round ends ranked by title points. */
    private bool $byPoints = false;

    /** rounds.hide_points: title days and points stay hidden until the round ends. */
    private bool $hidePoints = false;

    /** @var array<string,mixed> the server settings, kept to build the same game on a modified ruleset (roundStarted()) */
    private array $settings;

    private Random $random;

    private ?EmpireEditor $editor = null;

    /** The web paths of the game's pages as the ruleset names them (its `paths` section). */
    private GamePaths $paths;

    /** @param array<string,mixed> $config the server settings (security.password_min_length, ...) */
    public function __construct(
        public readonly Database $db,
        public readonly RulesetInterface $ruleset,
        array $config = [],
        public readonly Clock $clock = new Clock(),
        ?Random $random = null,
    ) {
        $this->settings = $config;
        $this->paths = new GamePaths($ruleset->paths());
        $this->hooks = new Hooks();
        $this->hooks->declare(self::HOOKS);
        $this->store = new EmpireStore($db, $clock, $ruleset);
        $this->news = new NewsService($db, $clock, $this->hooks);
        $this->players = new Players($db, $clock,
            (int)($config['security']['password_min_length'] ?? 8), (int)($config['security']['password_max_length'] ?? 72));
        $this->protection = new Protection($ruleset, $clock);
        $this->empires = new EmpireService($db, $ruleset, $this->store, $this->news, $clock, $this->hooks);
        $this->land = new LandService($db, $ruleset, $this->empires, $this->protection, $clock);
        $random ??= new SystemRandom();
        $this->random = $random;
        $this->world = new WorldService($db);
        $this->turns = new TurnService($db, $ruleset, $this->empires, $this->news, $this->protection, $clock, $this->hooks,
            $random, $this->world);
        $management = new Management($ruleset, $this->turns);
        $this->empires->useManagement($management);
        $this->military = new MilitaryService($ruleset, $this->empires, $db, $clock, $management);
        $this->orders = new OrderService($db, $ruleset, $this->empires, $this->turns, $this->news, $clock);
        $this->messages = new Messages($db, $clock, (int)($config['messages']['per_hour'] ?? 20));
        $this->messages->allowPlayers($ruleset->messages()['players']);
        $this->alliances = new AllianceService($db, $ruleset, $this->store, $this->news, $clock);
        $this->nations = new NationService($db, $ruleset, $this->store, $this->news, $clock, $this->alliances);
        $this->relations = new AllianceRelations($db, $ruleset, $this->alliances, $this->store, $this->news, $clock);
        $this->alliances->useNations($this->nations, $this->relations);
        $this->diplomacy = new DiplomacyService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->alliances,
            $this->news, $clock, $this->protection, $management, $this->relations);
        $this->combat = new CombatService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->protection,
            $this->news, $clock, $random, $this->diplomacy, $this->hooks);
        $this->groups = new GroupAttackService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->combat, $this->alliances,
            $this->diplomacy, $this->news, $clock, $this->hooks);
        $this->ops = new OpService($db, $ruleset, $this->store, $this->empires, $this->turns, $this->protection,
            $this->news, $clock, $random, $this->diplomacy);
        $this->market = new MarketService($db, $ruleset, $this->empires, $this->news, $clock, $this->protection, $management);
        $this->trade = new TradeService($db, $ruleset, $this->store, $this->empires, $this->news, $clock, $this->protection,
            $management);
        $this->calendar = new CalendarService($db, $ruleset, $this->empires, $this->orders, $this->combat, $this->ops,
            $this->turns, $this->news, $clock, $this->military, $this->trade, $this->diplomacy, $management);
        $lang = new Lang($ruleset->key());
        $this->actions = new ActionService($db, $ruleset, $this->empires, $this->turns, $this->protection,
            $this->news, $clock, $random, $this->world, $this->messages, $lang, $this->diplomacy);
        $this->raiders = new RaiderService($db, $ruleset, $this->store, $this->empires, $this->combat, $this->ops, $this->turns,
            $this->protection, $this->news, $clock, $random, $lang);
        $this->nightly = new NightlyService($db, $ruleset, $this->empires, $this->actions, $this->turns, $clock);
        $this->defeat = new Defeat($db, $ruleset, $this->store, $this->empires, $this->news, $clock, $this->alliances,
            $this->market, $this->trade, $this->combat, $this->hooks);
        $this->empires->useDefeat($this->defeat);
        $this->actions->useDefeat($this->defeat);
        $this->map = (new EmpireMap($db, $ruleset, $lang, $this->raiders))->build($clock, $random);
        $this->empires->useMap($this->map);
        $this->defeat->useMap($this->map);
        $this->combat->useMap($this->map);
        $this->ops->useMap($this->map);
        $this->roster = new EmpireRoster($db, $ruleset, $clock);
        $rules = $ruleset->roundRules();
        $this->rounds = new RoundService($db, $ruleset->key(), $clock, $this, $this->news, (array)($config['rounds'] ?? []),
            $this->hooks, $rules['ends_on_day'] === null ? null
                : static fn(int $from): int => RoundEnd::endOfSetDay($from, $rules['ends_on_day'], $rules['min_days']),
            $rules['names'], $random);
        $this->roundEnd = new RoundEnd($db, $ruleset, $this->rounds, $this, $this->store, $this->world, $random, $clock);
        $this->empires->useRoundEnd($this->roundEnd, $this->roster);
        $this->defeat->useRoundEnd($this->roundEnd);
        $this->groups->useRoundEnd($this->roundEnd);
        $this->groups->useRounds($this->rounds, $this->world);
        $this->defeat->useGroups($this->groups);
        $this->info = new RoundInfo($db, $ruleset, $clock, $lang, $this->rounds, $this->roundEnd, $this->roster);
        $this->hallOfFameSize = max(1, (int)($config['rounds']['hall_of_fame'] ?? 10));
        $this->hooks->add('news.posted', new Notices($db, $this->messages, $lang), 10, 'engine');
        $this->playerSettings = new PlayerSettings($db);
        $this->turnsWarning = new TurnsWarning($db, $this->turns, $this->playerSettings, $this->messages, $lang,
            $ruleset->key(), (int)($config['turns']['warn_percent'] ?? 90));
        $this->reportsStale = max(1, (int)($config['reports']['stale_minutes'] ?? 360)) * 60;
        $this->targets = new Targets($this, max(1, (int)($config['targets']['idle_hours'] ?? 72)) * 3600);
        $this->afford = new Afford($this);
        $this->bonuses = new Bonuses($this);
        $llm = new ComputerLlm($db, $clock, new ComputerLlmSettings($db, $clock, $config), new ComputerLlmLog($db, $clock));
        $prompts = new LlmPrompts();
        $this->computers = new ComputerPlayers($db, $clock, $this->players, new ComputerSettings($db, $clock, $config), $this, $this, $random,
            $llm, new ComputerChat($db, $clock, $this->messages, $llm, $this, $prompts, $random, $lang), $prompts);
        $shield = new ComputerTargets($this->computers);
        $this->combat->computers = $shield;
        $this->ops->computers = $shield;
        $this->targets->computers = $shield;
        // shared features: the family's adapters, checked against what each switched-on feature needs
        $purse = new EmpirePurse($this->empires, $ruleset, $db);
        $ranked = new EmpireRanked($this->store, $ruleset);
        $boons = new EmpireBoons($db);
        $strike = new EmpireStrike($ruleset, $this->store, $this->world,
            fn(int $roundId, array $items, array $empires, array $only): int => $this->applyItems($roundId, $items, $empires, $only)['empires']);
        $this->features = Features::start(EmpireFamily::KEY, $ruleset->feature(...), [Purse::class => $purse,
            Ranked::class => $ranked, Boons::class => $boons, Roster::class => $this->roster, Strike::class => $strike]);
        $this->pools = isset($this->features[PoolsFeature::KEY])
            ? new PoolsService($db, (array)$ruleset->feature(PoolsFeature::KEY), $purse) : null;
        $this->turns->pools = $this->pools;
        $this->world->pools = $this->pools;
        $this->bank = isset($this->features[BankFeature::KEY])
            ? new BankService($db, (array)$ruleset->feature(BankFeature::KEY), $purse, $clock, $this->pools) : null;
        $this->titles = isset($this->features[TitlesFeature::KEY])
            ? new TitlesService($db, (array)$ruleset->feature(TitlesFeature::KEY), $ranked, $boons, $this->news, $clock) : null;
        $this->offers = isset($this->features[OffersFeature::KEY]) ? new OffersService($db, (array)$ruleset->feature(OffersFeature::KEY),
            $purse, $boons, $this->roster, $this->news, $clock, $random, $this->hooks,
            fn(Owner $o, string $key, array $params): array => $this->actions->performFree($o->id, $key, $params),
            $this->chooseOffers(...)) : null;
        if ($this->offers !== null) {
            $this->actions->useOffers($this->offers);
            $this->defeat->useOffers($this->offers);
        }
        $this->events = isset($this->features[EventsFeature::KEY]) ? new EventsService($db, (array)$ruleset->feature(EventsFeature::KEY),
            $purse, $boons, $this->roster, $ranked, $strike, $this->news, $clock, $random, $this->offers) : null;
        $this->info->useEvents($this->events);
        $this->byPoints = $this->titles !== null && ($config['rounds']['rank_by'] ?? 'score') === 'points';
        $this->hidePoints = $this->titles !== null && (bool)($config['rounds']['hide_points'] ?? false);
    }

    public function titles(int $roundId): array
    {
        $holders = $this->titles?->holders($roundId) ?? [];
        return $this->hidePoints ? array_map(static fn(array $h): array => ['days' => null, 'points' => null] + $h, $holders) : $holders;
    }

    /**
     * The empire's latest reports about other empires, newest first: the battles it fought as the attacker and the
     * ops it cast on others, once resolved (a delayed op's report comes in later). Each has its `kind` (battle or
     * op), `id`, the time it was made (`at`), its `age` in seconds, whether it is `stale` (older than
     * reports.stale_minutes), the `target`'s name and the `report` as the War page shows it.
     * @return list<array{kind:string, id:int, at:int, age:int, stale:bool, target:string, report:array<string,mixed>}>
     */
    public function reports(Empire $e, int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->db->fetchAll(
            "(SELECT 'battle' AS kind, a.attack_id AS id, a.resolved_at AS at, t.name AS target, a.result
              FROM attacks a JOIN empires t ON t.empire_id = a.defender_id
              WHERE a.attacker_id = :e1 AND a.resolved_at IS NOT NULL AND a.result IS NOT NULL
              ORDER BY a.resolved_at DESC LIMIT $limit)
             UNION ALL
             (SELECT 'op' AS kind, o.op_id AS id, o.resolved_at AS at, t.name AS target, o.result
              FROM spy_ops o JOIN empires t ON t.empire_id = o.target_id
              WHERE o.caster_id = :e2 AND o.target_id <> o.caster_id AND o.resolved_at IS NOT NULL AND o.result IS NOT NULL
              ORDER BY o.resolved_at DESC LIMIT $limit)
             ORDER BY at DESC, id DESC LIMIT $limit",
            ['e1' => $e->id, 'e2' => $e->id]
        );
        $now = $this->clock->now();
        return array_map(fn(array $r): array => ['kind' => (string)$r['kind'], 'id' => (int)$r['id'], 'at' => (int)$r['at'],
            'age' => max(0, $now - (int)$r['at']), 'stale' => $now - (int)$r['at'] >= $this->reportsStale,
            'target' => (string)$r['target'], 'report' => (array)json_decode((string)$r['result'], true)], $rows);
    }

    /** The War page's target list for the player's empire (GET /api/v1/targets). */
    public function apiLists(): array
    {
        return ['targets' => function (int $userId, array $query): array {
            $round = $this->rounds->current();
            $e = $round === null ? null : $this->store->forPlayer($round['round_id'], $userId);
            if ($e === null) {
                throw new GameError('no_empire');
            }
            $filters = isset($query['hide']) || isset($query['sort'])
                ? Targets::filters($query['hide'] ?? '', $query['sort'] ?? 'rank') : $this->targets->saved($userId);
            return ['filters' => $filters, 'targets' => $this->targets->list($e, $filters)];
        }];
    }

    /** The round's settings for the Round page and the API (Engine\RoundInfo): one section for each feature the ruleset uses. */
    public function roundInfo(int $roundId): array
    {
        return $this->info->sections($roundId);
    }

    /** The header note about the player's stored turns in the running round, if they are near or at the cap. */
    public function notes(int $userId): array
    {
        $round = $this->rounds->current();
        $empire = $round === null ? null : $this->store->forPlayer($round['round_id'], $userId);
        $note = $empire === null ? null : $this->turnsWarning->note($empire->turns);
        return $note === null ? [] : [$note];
    }

    /** Whether the round's title days and points are hidden until it ends (rounds.hide_points). */
    public function pointsHidden(): bool
    {
        return $this->hidePoints;
    }

    /** Whether a round ends ranked by title points (rounds.rank_by: points). */
    public function rankedByPoints(): bool
    {
        return $this->byPoints;
    }

    /** The offers, or a refusal when the ruleset has none. @throws GameError no_offers */
    public function offersOrFail(): OffersService
    {
        return $this->offers ?? throw new GameError('no_offers');
    }

    /**
     * The offers the ruleset's own code wants made today (RulesetInterface::offersFor()), for the offers' daily run.
     * @param list<Owner> $owners the empires in play
     * @return list<array{owner:Owner, kind:string, params?:array<string,mixed>, price?:?array<string,int>, hours?:?int}>
     */
    private function chooseOffers(int $roundId, array $owners, Random $random): array
    {
        $empires = [];
        foreach ($this->store->inRound($roundId) as $e) {
            $empires[$e->id] = ['state' => $e->state, 'score' => $e->score, 'networth' => $e->networth, 'name' => $e->name];
        }
        $this->world->forget();
        $out = [];
        foreach ($this->ruleset->offersFor($this->world->of($roundId), $empires, $random) as $item) {
            if (isset($empires[$item['empire']])) {
                $out[] = ['owner' => new Owner(EmpirePurse::KIND, $item['empire'], $roundId, $empires[$item['empire']]['name']),
                    'kind' => $item['kind'], 'params' => $item['params'] ?? [], 'price' => $item['price'] ?? null,
                    'hours' => $item['hours'] ?? null];
            }
        }
        return $out;
    }

    /** The bank, or a refusal when the ruleset has none. @throws GameError no_bank */
    public function bankOrFail(): BankService
    {
        return $this->bank ?? throw new GameError('no_bank');
    }

    public function roundModifiers(): array
    {
        return $this->info->offered();
    }

    public function roundModifiersOf(int $roundId): array
    {
        return $this->info->chosen($roundId);
    }

    public function chooseModifiers(array $keys): array
    {
        try {
            return $this->ruleset->chooseRoundModifiers($keys);
        } catch (InvalidRoundModifiers $e) {
            throw new GameError('bad_round_modifiers', ['detail' => implode('; ', $e->problems)]);
        }
    }

    public function chooseGoal(string $key, mixed $target): array
    {
        try {
            return $this->ruleset->chooseRoundGoal($key, $target);
        } catch (\InvalidArgumentException $e) {
            throw new GameError('bad_round_goal', ['detail' => $e->getMessage()]);
        }
    }

    public function chooseSeason(string $key): array
    {
        try {
            return $this->ruleset->chooseSeason($key);
        } catch (InvalidRoundModifiers $e) {
            throw new GameError('bad_round_modifiers', ['detail' => implode('; ', $e->problems)]);
        } catch (InvalidRoundSeason $e) {
            throw new GameError('bad_round_season', ['detail' => $e->getMessage()]);
        } catch (\InvalidArgumentException $e) {
            throw new GameError('bad_round_goal', ['detail' => $e->getMessage()]);
        }
    }

    public function roundGoals(): array
    {
        return $this->info->goalsOffered();
    }

    public function roundGoalOf(int $roundId): ?array
    {
        return $this->info->goalChosen($roundId);
    }

    public function roundSeasons(): array
    {
        return $this->info->seasonsOffered();
    }

    public function roundSeasonOf(int $roundId): ?array
    {
        return $this->info->seasonChosen($roundId);
    }

    /**
     * A new round: the land market's and the world market's opening stock, the raider camps and the map. A round with modifiers
     * is set up by the same game built on the modified ruleset (this one was built with no round running), so what the
     * modifiers change in the markets and camps is what the round starts with.
     */
    public function roundStarted(Database $db, int $roundId, int $now): void
    {
        $keys = $this->rounds->modifiers($roundId);
        if ($keys !== [] && $this->ruleset->activeRoundModifiers() !== $keys) {
            (new self($this->db, $this->ruleset->withRoundModifiers($keys), $this->settings, $this->clock, $this->random))
                ->setUpRound($db, $roundId, $now);
            return;
        }
        $this->setUpRound($db, $roundId, $now);
    }

    private function setUpRound(Database $db, int $roundId, int $now): void
    {
        $this->land->roundStarted($db, $roundId, $now);
        $this->market->roundStarted($db, $roundId, $now);
        if ($this->raiders->enabled()) {
            $this->raiders->roundStarted($roundId, $now);
        }
        $this->map?->roundStarted($roundId);
    }

    /**
     * The empire family's hook points, besides the core's (Hooks::CORE). All listen. `empire.defeated` and
     * `empire.turn_ended` came in module API 2 (Hooks::SINCE).
     */
    public const HOOKS = [
        'empire.founded' => 'listen',          // {round_id, empire_id, user_id, name}
        'empire.turns_spent' => 'listen',      // {empire_id, action, turns, events}
        'empire.attack_resolved' => 'listen',  // {attack_id, attacker_id, defender_id, type, won, report}
        'empire.defeated' => 'listen',         // {empire_id, round_id, state, reason, by}: it left play (dead or out)
        'empire.turn_ended' => 'listen',       // {kind, empire_id, round_id, action, events, change}: one tick was applied
    ];

    public function hooks(): Hooks
    {
        return $this->hooks;
    }

    public function moduleHost(string $module): ModuleHost
    {
        return new EmpireModuleHost($this, $module);
    }

    public function random(): Random
    {
        return $this->random;
    }

    public function moduleLimits(string $module): ?ModuleLimits
    {
        return ModuleLimits::of($module, $this->ruleset->feature('modules'));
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

    /**
     * The round's leaders. $sort `points` orders them by title points (when they are not hidden), and an empty one
     * by what the round is ranked by: a `best` goal's measure, else points with rounds.rank_by `points`, otherwise score.
     */
    public function rankings(int $roundId, int $limit, string $sort = 'score'): array
    {
        if ($sort === '') {
            $best = $this->bestGoal($roundId);
            $sort = $best !== null ? $best->measure : ($this->byPoints && !$this->hidePoints ? 'points' : 'score');
        }
        if ($this->titles === null) {
            return $this->store->rankings($roundId, $limit, $sort);
        }
        if ($sort === 'points' && !$this->hidePoints) {
            $rows = self::byPoints($this->store->rankings($roundId, 1000), $this->titles->points($roundId));
            $rows = array_slice($rows, 0, max(1, min(1000, $limit)));
            foreach ($rows as $i => $r) {
                $rows[$i]['rank'] = $i + 1;
            }
        } else {
            $rows = $this->store->rankings($roundId, $limit, $sort === 'points' ? 'score' : $sort);
        }
        $held = [];
        foreach ($this->titles->holders($roundId) as $h) {
            if ($h['id'] !== null) {
                $held[$h['id']][] = $h['title'];
            }
        }
        if ($this->hidePoints) {
            return array_map(static fn(array $r): array => $r + ['titles' => $held[$r['empire_id']] ?? []], $rows);
        }
        $points = $this->titles->points($roundId);
        return array_map(static fn(array $r): array => $r + ['titles' => $held[$r['empire_id']] ?? [],
            'title_points' => $points[EmpirePurse::KIND . ':' . $r['empire_id']] ?? 0], $rows);
    }

    /** The empires that left play, latest first, unless the ruleset hides them (defeat.rankings: false). */
    public function fallen(int $roundId): array
    {
        return $this->ruleset->defeat()['rankings'] ? $this->store->fallen($roundId) : [];
    }

    /** The empires still in play. */
    public function inPlay(Database $db, int $roundId): int
    {
        return (int)$db->fetchValue("SELECT COUNT(*) FROM empires WHERE round_id = :r AND status = 'active'", ['r' => $roundId]);
    }

    /**
     * Rows that carry empire_id (by score already), ordered by title points, keeping their order among equals.
     * @template T of array{empire_id:int}
     * @param list<T> $rows @param array<string,int> $points owner key => points
     * @return list<T>
     */
    private static function byPoints(array $rows, array $points): array
    {
        $of = static fn(array $r): int => $points[EmpirePurse::KIND . ':' . $r['empire_id']] ?? 0;
        usort($rows, static fn(array $a, array $b): int => $of($b) <=> $of($a));
        return $rows;
    }

    /** The round's goal when it is a `best` goal (the standings are ranked by its measure), else null. */
    private function bestGoal(int $roundId): ?Goal
    {
        $goal = $this->roundEnd->goal($roundId);
        return $goal !== null && !$goal->firstTo() ? $goal : null;
    }

    /**
     * Every empire's final place, with its player, land, population, net worth, race and alliance tag, and its title
     * points when the ruleset has daily titles; ranked by the round's `best` goal when it has one, otherwise by title
     * points with rounds.rank_by `points`. A round with a goal gives each empire's `goal` details: the goal's key,
     * kind and measure, the target and the empire's value of the measure. An empire the ruleset's resultNote() words
     * has the lang key as its `note` detail (left out for the rest). With alliances off there is no alliance tag
     * (the `alliance` detail is left out, not null).
     */
    public function finalStandings(Database $db, int $roundId): array
    {
        $alliances = $this->alliances->enabled();
        $rows = $db->fetchAll(
            'SELECT e.empire_id, e.name, e.score, e.networth, e.population, e.race, e.status, e.out_reason, e.out_at, u.username, '
            . ($alliances ? 'a.tag' : 'NULL AS tag') . ",
                    (SELECT COALESCE(SUM(l.amount), 0) FROM empire_land l WHERE l.empire_id = e.empire_id) AS land
             FROM empires e JOIN users u ON u.user_id = e.user_id"
            . ($alliances ? ' LEFT JOIN alliance_members m ON m.empire_id = e.empire_id LEFT JOIN alliances a ON a.alliance_id = m.alliance_id' : '')
            . ' WHERE e.round_id = :r ORDER BY e.score DESC, e.empire_id',
            ['r' => $roundId]
        );
        // the empires still in play first, by score (or title points); the fallen below them, the latest to fall first
        $live = array_values(array_filter($rows, static fn(array $r): bool => $r['status'] === Empire::ACTIVE));
        $fallen = array_values(array_filter($rows, static fn(array $r): bool => $r['status'] !== Empire::ACTIVE));
        usort($fallen, static fn(array $a, array $b): int => [(int)$b['out_at'], (int)$b['empire_id']] <=> [(int)$a['out_at'], (int)$a['empire_id']]);
        $points = $this->titles?->points($roundId);
        $goal = $this->roundEnd->goal($roundId);
        if ($goal !== null && !$goal->firstTo() && $goal->measure !== 'score') {
            // the rankings sort by the goal's measure; empires beyond the 1000 it lists keep their order by score
            $place = array_flip(array_column($this->store->rankings($roundId, 1000, $goal->measure), 'empire_id'));
            usort($live, static fn(array $a, array $b): int => ($place[(int)$a['empire_id']] ?? PHP_INT_MAX) <=> ($place[(int)$b['empire_id']] ?? PHP_INT_MAX));
        } elseif ($points !== null && $this->byPoints && $goal === null) {
            $live = self::byPoints(array_map(static fn(array $r): array => ['empire_id' => (int)$r['empire_id']] + $r, $live), $points);
        }
        $values = [];
        $notes = [];
        foreach ([...$live, ...$fallen] as $r) {
            $e = $this->store->load((int)$r['empire_id']);
            if ($goal !== null) {
                $values[(int)$r['empire_id']] = $e === null ? 0 : $goal->value($this->ruleset, $e);
            }
            $notes[(int)$r['empire_id']] = $e === null ? null : $this->ruleset->resultNote($e->state);
        }
        return array_map(static fn(array $r): array => ['subject_id' => (int)$r['empire_id'], 'name' => (string)$r['name'],
            'player' => (string)$r['username'], 'score' => (int)$r['score'],
            'details' => ['land' => (int)$r['land'], 'population' => (int)$r['population'], 'networth' => (int)$r['networth'], 'race' => $r['race']]
                + ($alliances ? ['alliance' => $r['tag']] : [])
                + ($points === null ? [] :['title_points' => $points[EmpirePurse::KIND . ':' . $r['empire_id']] ?? 0])
                + ($goal === null ? [] : ['goal' => ['key' => $goal->key, 'kind' => $goal->kind, 'measure' => $goal->measure,
                    'target' => $goal->target, 'value' => $values[(int)$r['empire_id']]]])
                + ($r['status'] === Empire::ACTIVE ? [] : ['status' => (string)$r['status'], 'reason' => $r['out_reason'],
                    'out_at' => $r['out_at'] === null ? null : (int)$r['out_at']])
                + (($notes[(int)$r['empire_id']] ?? null) === null ? [] : ['note' => $notes[(int)$r['empire_id']]])],
            [...$live, ...$fallen]);
    }

    /**
     * The top empires and alliances by score (rounds.hall_of_fame places each), and the empire with the most of each
     * of the ruleset's honours (ties to the higher score, then the older empire; none when nobody has any).
     */
    public function hallOfFame(Database $db, int $roundId): array
    {
        $out = [];
        $standings = $this->finalStandings($db, $roundId);
        $best = $this->bestGoal($roundId);
        $byPoints = $this->byPoints && $this->roundEnd->goal($roundId) === null;
        foreach (array_slice($standings, 0, $this->hallOfFameSize) as $s) {
            $out[] = ['category' => 'empire', 'name' => $s['name'], 'player' => $s['player'],
                'value' => $best !== null ? (int)round((float)($s['details']['goal']['value'] ?? 0))
                    : ($byPoints ? (int)($s['details']['title_points'] ?? 0) : $s['score']),
                'details' => $s['details'] + ($best !== null ? ['ranked_by' => $best->measure] : ($byPoints ? ['ranked_by' => 'points'] : []))];
        }
        // each title: the empires that held it longest
        $players = array_column($standings, 'player', 'subject_id');
        foreach (array_keys($this->titles?->titles() ?? []) as $title) {
            foreach ($this->titles?->tally($roundId, (string)$title, $this->hallOfFameSize) ?? [] as $t) {
                $out[] = ['category' => "title.$title", 'name' => $t['name'], 'player' => $players[$t['id']] ?? null,
                    'value' => $t['days'], 'details' => ['points' => $t['points']]];
            }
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

    /** Every empire of the round goes, with all it owned (the tables cascade), and so do its alliances, markets and pools. */
    public function roundPurge(Database $db, int $roundId): void
    {
        foreach (['raider_camps', 'empires', 'alliances', 'land_market', 'world_market', 'round_pools', 'round_shared_tax', 'bank_holdings', 'bank_interest_runs',
            'title_holders', 'title_tally', 'title_runs', 'owner_offers', 'offer_runs', 'round_events'] as $table) {
            $db->execute("DELETE FROM $table WHERE round_id = :r", ['r' => $roundId]);
        }
    }

    /**
     * The daily run for the active round: each empire's +turns bonus, workers' skill rising by each job's skill.rise,
     * upkeep debt interest, the shared tax, raider camps striking, then the ruleset's daily() with the round's
     * numbers and every empire. Each item it returns is applied to its empire in its own transaction (resources,
     * meters, timed effects, a change) and its news posted there. An item may end the round (`end_round`: a winner and a
     * reason); the run stops there. Before the items, the round's "N or fewer remain" check runs once more. When the
     * items are done and the round is still open, the module hook `round.daily` fires (dailyDone()).
     * @return int news posted
     */
    public function daily(): int
    {
        $this->turns->dailyBonus();
        $round = $this->rounds->current();
        if ($round === null) {
            return 0;
        }
        $roundId = (int)$round['round_id'];
        // empires idle for defeat.idle_days go first; a failure waits until the rest of the run is done
        $sweepFailed = null;
        try {
            $this->defeat->sweepIdle($roundId);
        } catch (\Throwable $ex) {
            $sweepFailed = $ex;
        }
        // too few left? (a fall asks as it happens; the run asks again, since a ruleset may have gone on)
        $this->roundEnd->checkRemaining($roundId);
        if (!$this->roundOpen()) {
            if ($sweepFailed !== null) {
                throw $sweepFailed;
            }
            return 0;
        }
        foreach ($this->ruleset->jobs() as $job => $def) {
            $skill = $def['skill'] ?? null;
            if ($skill !== null && ($skill['rise'] ?? 0) > 0) {
                $this->store->raiseSkill($roundId, (string)$job, (float)$skill['rise'], (float)$skill['max'], (float)$skill['start']);
            }
        }
        $interest = $this->ruleset->debtRules()['interest'] ?? 0.0;
        if ($interest > 0) {
            $this->store->addInterest($roundId, $interest);
        }
        $this->sharedTaxDay($roundId);
        if ($this->raiders->enabled()) {
            $this->raiders->strike($roundId);
        }
        $this->world->forget();
        $empires = [];
        foreach ($this->store->inRound($roundId) as $e) {
            $empires[$e->id] = ['state' => $e->state, 'score' => $e->score, 'networth' => $e->networth, 'name' => $e->name];
        }
        $posted = $this->applyItems($roundId, $this->ruleset->daily($this->world->of($roundId), $empires, $this->turns->random), $empires)['posted'];
        $this->dailyDone($roundId);
        if ($sweepFailed !== null) {
            throw $sweepFailed;
        }
        return $posted;
    }

    /**
     * Tell the modules the daily run is done: `round.daily` with the round id, the round's day number (1 on the day it
     * started, as Roster::day()) and the ids of the empires in play, lowest first. It fires outside any transaction (the
     * run has none of its own), so a module changes each empire through `host()->forEmpire()`, one transaction apiece.
     * Nothing is looked up when no module listens, and it is not fired when the run ended the round. A listener that
     * throws is logged and skipped.
     */
    private function dailyDone(int $roundId): void
    {
        if (!$this->hooks->has('round.daily') || !$this->roundOpen()) {
            return;
        }
        $ids = array_map(static fn(array $r): int => (int)$r['empire_id'], $this->db->fetchAll(
            "SELECT empire_id FROM empires WHERE round_id = :r AND status = 'active' ORDER BY empire_id", ['r' => $roundId]));
        $this->hooks->fire('round.daily', ['round_id' => $roundId, 'day' => $this->roster->day($roundId), 'empires' => $ids]);
    }

    /**
     * Apply the items a ruleset returns (daily() and worldEvent() give the same shape): each to its empire in its own
     * transaction, or as public news when it names none. An empire out of play gets nothing. An item may end the round;
     * the rest are then left.
     * @param iterable<array<string,mixed>> $items
     * @param array<int,array{state:EmpireState, score:int, networth:int, name:string}> $empires the empires the ruleset was given
     * @param ?array<int,mixed> $only when given, an item for an empire that is not a key of it is left out
     * @return array{posted:int, empires:int} items applied, and the empires they changed
     */
    private function applyItems(int $roundId, iterable $items, array $empires, ?array $only = null): array
    {
        $posted = 0;
        $changed = [];
        $status = array_column($this->store->inRound($roundId, true), 'status', 'id');
        foreach ($items as $item) {
            $empire = $item['empire'];
            if ($empire !== null && ($status[$empire] ?? Empire::ACTIVE) !== Empire::ACTIVE) {
                continue; // an empire out of play gets nothing
            }
            if ($only !== null && $empire !== null && !isset($only[$empire])) {
                continue; // an empire the event does not reach
            }
            if ($empire === null || !isset($empires[$empire])) {
                $this->db->transaction(function () use ($roundId, $item): void {
                    $this->news->post($roundId, null, $item['event'], $item['params'], true);
                    $this->roundEnd->request($roundId, $item['end_round'] ?? null);
                });
                $this->roundEnd->flush();
                $posted++;
            } else {
                $this->empires->change($empire, function (Empire $e) use ($item): void {
                    $this->applyDaily($e, $item);
                });
                $posted++;
                $changed[$empire] = true;
            }
            if (isset($item['end_round']) && !$this->roundOpen()) {
                break; // the round has ended: nothing is left to hand out
            }
        }
        return ['posted' => $posted, 'empires' => count($changed)];
    }

    /**
     * The active round while it is open for play, else null: the timed tasks that work on the running round leave a
     * tournament in its sign-up window, and a round whose time is up, alone.
     * @return ?array{round_id:int, name:string, ruleset:string, starts_at:int, ends_at:int}
     */
    private function runningRound(): ?array
    {
        $round = $this->rounds->current();
        return $round !== null && $this->rounds->isOpen($round) ? $round : null;
    }

    /** Whether the server's round is running and open for play (not closed or ended meanwhile). */
    private function roundOpen(): bool
    {
        $round = $this->rounds->current();
        return $round !== null && $this->rounds->isOpen($round);
    }

    /**
     * The shared tax's day: the pool's `payout` share goes back to the round's empires by sharedTaxShare(), then the
     * rate drifts at random by up to `drift`, kept within `min` and `max`.
     */
    private function sharedTaxDay(int $roundId): void
    {
        $tax = $this->ruleset->sharedTax();
        if ($tax === null || $this->pools === null) {
            return;
        }
        $weights = [];
        foreach ($this->store->inRound($roundId) as $e) {
            $weights[$e->id] = max(0.0, $this->ruleset->sharedTaxShare($e->state));
        }
        $total = (int)floor($this->pools->amount($roundId, $tax['pool']) * $tax['payout'] + 1e-9);
        $sum = array_sum($weights);
        $resource = $this->pools->resource($tax['pool']);
        foreach ($sum > 0 && $total > 0 ? $weights : [] as $id => $w) {
            $share = (int)floor($total * $w / $sum + 1e-9);
            if ($share < 1) {
                continue;
            }
            $this->empires->change($id, function (Empire $e) use ($tax, $share, $resource): void {
                $before = $e->state->resource($resource);
                $this->turns->settlePools($e, [$tax['pool'] => -$share]);
                $this->news->post($e->roundId, $e->id, 'shared_tax_payout',
                    ['amount' => $e->state->resource($resource) - $before, 'resource' => $resource], false, $e->name);
            });
        }
        $this->db->transaction(function (Database $db) use ($roundId, $tax): void {
            $rate = $db->fetchValue('SELECT rate FROM round_shared_tax WHERE round_id = :r FOR UPDATE', ['r' => $roundId]);
            $rate = $rate === null ? $tax['rate'] : (float)$rate;
            if ($tax['drift'] > 0) {
                $rate += $this->turns->random->between(-$tax['drift'], $tax['drift']);
            }
            $rate = round(max($tax['min'], min($tax['max'], $rate)), 6);
            $db->execute('INSERT INTO round_shared_tax (round_id, rate) VALUES (:r, :rate)
                ON DUPLICATE KEY UPDATE rate = :rate2', ['r' => $roundId, 'rate' => $rate, 'rate2' => $rate]);
        });
    }

    /**
     * One item of daily() on its locked empire.
     * @param array<string,mixed> $item
     */
    private function applyDaily(Empire $e, array $item): void
    {
        $now = $this->clock->now();
        $s = $e->state;
        $resources = $s->resources;
        foreach ($item['resources'] ?? [] as $resource => $n) {
            $resources[$resource] = max(0, ($resources[$resource] ?? 0) + (int)$n);
        }
        $meters = $s->meters;
        foreach ($item['meters'] ?? [] as $m => $change) {
            $def = $this->ruleset->meters()[$m] ?? null;
            if ($def !== null) {
                $meters[$m] = round(max($def['min'], min($def['max'], ($meters[$m] ?? $def['start']) + $change)), 4);
            }
        }
        $s = $s->with(['resources' => $resources, 'meters' => $meters]);
        $effects = $s->effects;
        foreach ($item['effects'] ?? [] as $fx) {
            $this->db->execute(
                'INSERT INTO empire_effects (empire_id, modifier, value, source, expires_at) VALUES (:e, :m, :v, :s, :until)',
                ['e' => $e->id, 'm' => (string)$fx['modifier'], 'v' => (float)$fx['value'], 's' => 'daily',
                    'until' => $now + (int)$fx['minutes'] * 60]
            );
            EmpireStore::combine($effects, (string)$fx['modifier'], (float)$fx['value']);
        }
        $s = $s->with(['effects' => $effects]);
        if (isset($item['change'])) {
            $s = ($item['change'])($s);
        }
        $e->state = $s;
        $this->turns->settlePools($e, $item['pools'] ?? []);
        RoundEnd::mark($item['end_round'] ?? null, ['self' => $e], $e);
        $this->news->post($e->roundId, $e->id, $item['event'], $item['params'], (bool)($item['public'] ?? false), $e->name);
        if ($item['mail'] ?? false) {
            $this->messages->notify($e->userId, (new Lang($this->ruleset->key()))->t('news.' . $item['event'], $item['params']));
        }
    }

    /** How much of a Hall of Fame measure the state has (see RulesetInterface::honours()). */
    private function measure(EmpireState $s, string $measure): int
    {
        return Goal::ofState($this->ruleset, $s, $measure);
    }

    public function apiState(int $userId): array
    {
        return (new EmpireApi($this))->state($userId);
    }

    public function apiActions(): array
    {
        return (new EmpireApi($this))->actions();
    }

    public function computers(): ComputerPlayers
    {
        return $this->computers;
    }

    // ------------------------------------------------------------------ computer players (Core\ComputerHost)

    /** @var ?array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}> the actions, built once for the computer players */
    private ?array $computerRunners = null;

    /**
     * The ruleset's own strategy class when its `computer.strategy` names one (a class in rulesets/<key>/src/, built with the
     * ruleset), else the engine's. A class that is missing or is not a Core\ComputerStrategy is logged and the engine's plays.
     */
    public function computerStrategy(string $personality, string $difficulty): ComputerStrategy
    {
        $name = $this->ruleset->computer()['strategy'];
        if ($name !== null) {
            $class = 'RealmForge\\Rulesets\\' . ucfirst($this->ruleset->key()) . '\\' . $name;
            if (class_exists($class) && is_subclass_of($class, ComputerStrategy::class)) {
                return new $class($this->ruleset);
            }
            error_log("RealmForge: the {$this->ruleset->key()} ruleset's computer strategy $name is not a ComputerStrategy class; the engine's plays");
        }
        return new EmpireStrategy($this->ruleset);
    }

    public function computerPersonalities(): array
    {
        return array_fill_keys(EmpireStrategy::personalities(), 1.0);
    }

    public function computerView(int $userId): array
    {
        $view = $this->apiState($userId);
        $e = $this->computerEmpire($userId);
        if ($e !== null && is_array($view['empire'])) {
            // what a person finds on the Diplomacy page and not in the state: the wars it is in and the alliances that asked it in
            $view['wars'] = $this->diplomacy->enabled() ? $this->diplomacy->wars($e->id) : [];
            $view['invitations'] = $this->alliances->invitations($e->id);
            $mine = $this->nations->enabled() ? $this->alliances->of($e->id) : null;
            if ($mine !== null) {
                $view['members'] = $this->alliances->members($mine['alliance_id']);   // for a vote: who is strongest
            }
        }
        return $view;
    }

    public function computerExtra(int $userId): array
    {
        return $this->computerEmpire($userId)?->state->extra ?? [];
    }

    public function computerTurns(array $view): int
    {
        return (int)($view['empire']['turns'] ?? 0);
    }

    public function computerTargets(int $userId): array
    {
        $e = $this->computerEmpire($userId);
        return $e === null ? [] : $this->targets->list($e, Targets::filters([], 'rank'));
    }

    public function computerActions(): array
    {
        $this->computerRunners ??= $this->apiActions();
        return array_map(static fn(array $a): array => $a['params'], $this->computerRunners);
    }

    public function computerPlay(int $userId, string $action, array $params): mixed
    {
        $this->computerRunners ??= $this->apiActions();
        $runner = $this->computerRunners[$action] ?? throw new GameError('unknown', ['item' => $action]);
        return $this->keepingTheRound(static fn(): mixed => ($runner['run'])($userId, $params));
    }

    /**
     * Run what a computer player does inside one transaction and take it back when it closed the round: a round ends only by what
     * people do (the ruleset's win condition, a goal, the last empires standing, a daily end), never by a computer player. The
     * action runs in its own change as for a person; what closes a round (RoundService::close()) is written inside it, and the round's
     * ending runs only after the outermost commit (RoundEnd::flush()), so the whole move is rolled back before anything has ended.
     * @template T
     * @param callable(): T $play
     * @return T
     * @throws GameError computer_ends_round
     */
    private function keepingTheRound(callable $play): mixed
    {
        $round = $this->rounds->current();
        $roundId = $round === null ? null : (int)$round['round_id'];
        if ($roundId === null || $this->db->inTransaction() || $this->rounds->endReason($roundId) !== null) {
            return $play();
        }
        try {
            return $this->db->transaction(function () use ($play, $roundId): mixed {
                $out = $play();
                if ($this->rounds->endReason($roundId) !== null) {
                    throw new GameError('computer_ends_round');
                }
                return $out;
            });
        } catch (GameError $e) {
            if ($e->key === 'computer_ends_round') {
                $this->roundEnd->discard($roundId);
                $this->world->forget();
            }
            throw $e;
        }
    }

    public function computerInPlay(int $userId): bool
    {
        return $this->computerEmpire($userId)?->inPlay() ?? false;
    }

    public function computerInRound(int $userId): bool
    {
        return $this->computerEmpire($userId) !== null;
    }

    public function computerFound(int $userId, string $personality): string
    {
        $choices = [];
        foreach ($this->ruleset->newEmpireChoices() as $key => $options) {
            // a ruleset's options may be keyed by name, and one with none to offer asks nothing of the player
            $options = array_values($options);
            if ($options !== []) {
                $choices[$key] = (string)$options[min(count($options) - 1, (int)floor($this->random->between(0, count($options) - 0.001)))];
            }
        }
        $names = new ComputerNames($this->random, [], $this->ruleset->computer()['names']['empires']);
        for ($try = 0; $try < 10; $try++) {
            $name = $names->empire();
            try {
                $this->computerPlay($userId, 'found', ['name' => $name, 'choices' => $choices]);
                return $name;
            } catch (GameError $e) {
                if ($e->key !== 'name_taken' && $e->key !== 'bad_empire_name') {
                    throw $e;
                }
            }
        }
        throw new GameError('no_name');
    }

    /** The player's empire gives itself up, as an abdication does (the state the ruleset names for it, else out of the game). */
    public function computerLeave(int $userId, bool $keepRound = false): bool
    {
        $e = $this->computerEmpire($userId);
        if ($e === null || !$e->inPlay()) {
            return false;
        }
        $state = $this->ruleset->defeat()['abdicate'] ?? Empire::OUT;
        $leave = function () use ($e, $state): void {
            $this->empires->change($e->id, static function (Empire $x) use ($state): void {
                $x->fall = ['state' => $state, 'reason' => 'abdicated', 'by' => null];
            });
        };
        if ($keepRound) {
            $this->keepingTheRound($leave);
        } else {
            $leave();
        }
        return true;
    }

    public function computerSummary(array $userIds): array
    {
        $round = $this->rounds->current();
        if ($round === null || $userIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->store->inRound($round['round_id'], true) as $e) {
            if (in_array($e->userId, $userIds, true)) {
                $out[$e->userId] = ['name' => $e->name, 'status' => $e->status, 'score' => $e->score];
            }
        }
        return $out;
    }

    public function computerWords(): array
    {
        return $this->ruleset->computer()['names'];
    }

    public function computerLlmActions(): array
    {
        return EmpireStrategy::LLM_ACTIONS;
    }

    public function computerGameName(): string
    {
        return $this->ruleset->name();
    }

    /** The player's empire in the running round, in play or not. */
    private function computerEmpire(int $userId): ?Empire
    {
        $round = $this->rounds->current();
        return $round === null ? null : $this->store->forPlayer($round['round_id'], $userId);
    }

    /**
     * The actions of parts of the game the ruleset has switched off (diplomacy.alliances, diplomacy.aid and
     * messages.players). The API still lists them and refuses them with the part's own error (`alliances_off`,
     * `aid_off`, `messages_off`); the web has no form for them and answers a post to one with a 404.
     * @return list<string>
     */
    public function actionsOff(): array
    {
        return [
            ...($this->alliances->enabled() ? [] : EmpireApi::ALLIANCE_ACTIONS),
            ...($this->nations->voting() ? [] : EmpireApi::NATION_ACTIONS),
            ...($this->relations->enabled() ? [] : EmpireApi::RELATION_ACTIONS),
            ...($this->groups->enabled() ? [] : EmpireApi::GROUP_ACTIONS),
            ...($this->diplomacy->aidOn() ? [] : EmpireApi::AID_ACTIONS),
            ...($this->messages->playersAllowed() ? [] : EmpireApi::WRITE_ACTIONS),
        ];
    }

    public function homePath(): string
    {
        return $this->paths->url('/empire');
    }

    /** The admin's editor of the player's empire in the running round (EmpireEditor). */
    public function playerEditor(): PlayerEditor
    {
        return $this->editor ??= new EmpireEditor($this->db, $this->ruleset, $this->store, $this->empires, $this->protection,
            $this->turns, $this->defeat, $this->rounds, $this->clock);
    }

    public function playerCount(int $roundId): int
    {
        return $this->store->countInPlay($roundId);
    }

    public function activePlayerCount(int $roundId, int $since): int
    {
        return $this->store->countInPlay($roundId, $since);
    }

    public function signupOpen(): bool
    {
        $round = $this->rounds->current();
        return $round !== null && ($this->rounds->isOpen($round) || $this->rounds->signingUp($round))
            && $this->roundEnd->joinClosed($round['round_id']) === null;
    }

    public function hasEmpire(int $userId): bool
    {
        $round = $this->rounds->current();
        return $round !== null && $this->store->forPlayer($round['round_id'], $userId) !== null;
    }

    public function navigation(): array
    {
        return $this->ruleset->navigation();
    }

    public function rankingsHide(): array
    {
        return $this->ruleset->rankingsHide();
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

    public function map(): ?GameMap
    {
        return $this->map;
    }

    /** The player's empire as the map knows it, in the running round: kind `empire` and its id, or null without one. */
    public function mapSubject(int $userId): ?array
    {
        $round = $this->map === null ? null : $this->rounds->current();
        $empire = $round === null ? null : $this->store->forPlayer($round['round_id'], $userId);
        return $empire === null ? null : ['kind' => 'empire', 'ref' => $empire->id];
    }

    /**
     * The empire pages this ruleset has no use for, which have no tab and which a navigation link leaves out: the War
     * page without attacks, covert ops or orders, Day plans without a calendar, the Market without one, the Bank and the
     * Offers without their features, and Actions with no action of the ruleset's own to show. The Diplomacy and Messages
     * pages always stay: switching off alliances, aid or player messages (part 6) takes sections and forms off them, not
     * the pages, since treaties, wars and the game's notices still come there.
     */
    public function pagesOff(): array
    {
        $off = [];
        foreach ([
            '/empire/war' => $this->combat->enabled() || $this->ops->enabled() || $this->orders->enabled(),
            '/empire/plans' => $this->calendar->enabled(),
            '/empire/market' => $this->market->enabled(),
            '/empire/bank' => $this->bank !== null,
            '/empire/offers' => $this->offers !== null,
            '/empire/actions' => $this->actions->list('actions') !== [],
        ] as $path => $on) {
            if (!$on) {
                $off[] = $path;
            }
        }
        return $off;
    }

    /**
     * - turns (DailyTurns and ContinuousWithActions): one turn (or action turn) for every empire each day / turns per
     *   day, up to the cap; with a daily clock (`pace.clock`) the task is `clock` instead (below).
     * - clock (DailyTurns with `pace.clock`): each day at the refill hour, every empire's day of turns arrives at once;
     *   checked every minute, and it plays the turns an empire would lose first.
     * - economy (ContinuousWithActions): ticks every empire that is due; checked every minute, in batches.
     * - world_day (WorldCalendar): applies finished in-game days; checked every minute, in batches.
     * - orders (rulesets with orders): resolves the orders that have arrived; every minute, in batches.
     * - attacks (rulesets with attack types): fights the attacks that have arrived; every minute, in batches.
     * - group_attacks (rulesets with `combat.group` on): launches the group attacks whose join window has ended, or calls them off, and calls off
     *   those whose target has fallen; every minute, each in its own transaction.
     * - ops (rulesets with ops): resolves planned ops that are due and drops expired effects; every minute.
     * - land_market (rulesets with a land market): the hourly refill.
     * - raiders (rulesets with raider camps that refill): each camp's refill when it is due; checked every hour.
     * - daily (every ruleset): the ruleset's daily() run, such as a daily prize; once a day.
     * - offers (rulesets with an `offers` section): the daily run that rolls each kind's chance and asks offersFor();
     *   checked every hour, it runs once a UTC day.
     * - offers_expire (the same): closes offers that have run out; every hour.
     * - events (rulesets with an `events` section): draws the game year's events once and strikes the ones that are due;
     *   checked every hour (every day-length in a calendar game with a shorter day), each event strikes once.
     * - actions (rulesets with queued actions that wait minutes): performs the ones that are due; every minute.
     * - nightly (rulesets with a nightly hour): the nightly run for the empires that are due; every minute, in batches.
     * - market (rulesets with a world market or trade): the hourly refill, and closing expired listings and deals.
     * - computer_players (every ruleset): keeps the admin's number of computer players (about every 10 minutes) and wakes the ones that are due, each at its own second; every minute, in batches.
     * - elections (rulesets with `diplomacy.nations` on and `election` set to `vote`): closes the alliances' elections that are due and opens
     *   the term elections; every minute, in its own transactions.
     */
    public function schedule(Scheduler $scheduler): void
    {
        if ($this->turns->dayClock !== null) {
            $scheduler->register('clock', function (): string {
                $refilled = $this->turns->refill();
                $reminded = $refilled > 0 ? $this->db->transaction(fn(): int => $this->turnsWarning->remind()) : 0;
                return 'refilled ' . $refilled . ' empire(s), reminded ' . $reminded . ' player(s)';
            }, 1, true);
        } elseif ($this->turns->accrues()) {
            // A DailyTurns ruleset with an automatic action plays the turns that would be lost, an empire in each
            // transaction (#141), so its task runs outside the clock's transaction.
            $plays = $this->ruleset->turnModel() === TurnModel::DailyTurns && $this->ruleset->hasAutoplay();
            $scheduler->register('turns', function (int $cycles): string {
                $gave = $this->turns->accrue($cycles);
                $reminded = $this->db->transaction(fn(): int => $this->turnsWarning->remind());
                return 'gave ' . $cycles . ' turn(s) to ' . $gave . ' empire(s), reminded ' . $reminded . ' player(s)';
            }, $this->turns->accrualMinutes(), $plays);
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
        if ($this->groups->enabled()) {
            $scheduler->register('group_attacks', fn(): string => 'settled ' . $this->groups->run() . ' group attack(s)', 1, true);
        }
        if ($this->ops->enabled()) {
            $scheduler->register('ops', fn(): string => 'resolved ' . $this->ops->resolve() . ' op(s)', 1, true);
        }
        if ($this->land->enabled()) {
            $scheduler->register('land_market', fn(int $cycles): string =>
                'refilled the land market in ' . $this->land->refill($cycles, $this->clock->now()) . ' round(s)', 60);
        }
        if (array_filter($this->raiders->defs(), static fn(array $c): bool => $c['refill'] !== null) !== []) {
            $scheduler->register('raiders', function (): string {
                $round = $this->runningRound();
                return 'refilled ' . ($round === null ? 0 : $this->raiders->refill((int)$round['round_id'])) . ' raider camp(s)';
            }, 60, true);
        }
        if ($this->nations->voting()) {
            $scheduler->register('elections', fn(): string => 'ran ' . $this->nations->run() . ' election step(s)', 1, true);
        }
        $scheduler->register('daily', fn(): string => 'posted ' . $this->daily() . ' daily item(s)', 1440, true);
        $scheduler->register('computer_players', fn(): string => $this->computers->run(PHP_SAPI === 'cli' ? ComputerPlayers::sleeper() : null), 1, true);
        if ($this->bank !== null && $this->bank->interest() !== []) {
            $scheduler->register('bank_interest', function (): string {
                $round = $this->runningRound();
                return 'paid interest ' . ($round === null ? 0 : $this->bankOrFail()->payInterest((int)$round['round_id'])) . ' time(s)';
            }, 60, true);
        }
        $titles = $this->titles;
        if ($titles !== null) {
            $scheduler->register('daily_titles', function () use ($titles): string {
                $round = $this->runningRound();
                return 'moved ' . ($round === null ? 0 : $titles->run((int)$round['round_id'])) . ' title(s)';
            }, 60, true);
        }
        $offers = $this->offers;
        if ($offers !== null) {
            // the daily run is recorded once a UTC day, so checking it every hour only catches the first of the day
            $scheduler->register('offers', function () use ($offers): string {
                $round = $this->runningRound();
                return 'posted ' . ($round === null ? 0 : $offers->run((int)$round['round_id'])) . ' offer(s)';
            }, 60, true);
            $scheduler->register('offers_expire', function () use ($offers): string {
                $round = $this->runningRound();
                return 'closed ' . ($round === null ? 0 : $offers->expire((int)$round['round_id'])) . ' offer(s)';
            }, 60, true);
        }
        $events = $this->events;
        if ($events !== null) {
            // the year's draw and the strikes are recorded per event, so checking often is safe; a calendar game's day may be short
            $minutes = $this->ruleset->turnModel() === TurnModel::WorldCalendar ? max(1, min(60, (int)$this->ruleset->pace()['day_minutes'])) : 60;
            $scheduler->register('events', function () use ($events): string {
                $round = $this->runningRound();
                $done = $round === null ? ['drawn' => 0, 'struck' => 0] : $events->run((int)$round['round_id']);
                return 'drew ' . $done['drawn'] . ' event(s), struck ' . $done['struck'];
            }, $minutes, true);
        }
        if (array_filter($this->ruleset->rulesetActions(), static fn(array $a): bool => is_int($a['queue'])) !== []) {
            $scheduler->register('actions', fn(): string => 'performed ' . $this->actions->resolve() . ' queued action(s)', 1, true);
        }
        if ($this->ruleset instanceof RulesetPages) {
            $this->ruleset->tasks(new RulesetTasks($scheduler, $this->ruleset->key()));
        }
        if ($this->nightly->enabled()) {
            $scheduler->register('nightly', fn(): string => 'ran the night for ' . $this->nightly->run() . ' empire(s)', 1, true);
        }
        if ($this->market->enabled()) {
            $scheduler->register('market', fn(int $cycles): string =>
                'refilled ' . $this->market->refill($cycles, $this->clock->now()) . ' good(s), closed '
                . $this->market->expire() . ' listing(s) and ' . $this->trade->expire() . ' deal(s)', 60);
        }
    }

    public function paths(): GamePaths
    {
        return $this->paths;
    }

    public function routes(Router $router, Web $web): void
    {
        $pages = new EmpirePagesController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang);
        $play = new GameController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang, $pages);
        $handlers = [
            'GET /empire' => [$play, 'show'],
            'POST /empire/new' => [$play, 'create'],
            'POST /empire/restart' => [$play, 'restart'],
            'POST /empire/abdicate' => [$play, 'abdicate'],
            'POST /empire/turns' => [$play, 'turns'],
            'POST /empire/build' => [$play, 'build'],
            'POST /empire/train' => [$play, 'train'],
            'POST /empire/release' => [$play, 'release'],
            'POST /empire/land' => [$play, 'buyLand'],
            'POST /empire/tax' => [$play, 'tax'],
            'GET /empire/war' => [$pages, 'war'],
            'GET /empire/plans' => [$pages, 'plans'],
            'GET /empire/diplomacy' => [$pages, 'diplomacy'],
            'GET /empire/market' => [$pages, 'market'],
            'GET /empire/bank' => [$pages, 'bank'],
            'GET /empire/offers' => [$pages, 'offers'],
            'POST /empire/offers/{id}/accept' => [$pages, 'acceptOffer'],
            'POST /empire/offers/{id}/decline' => [$pages, 'declineOffer'],
            'GET /messages' => [$pages, 'messages'],
            'GET /messages/{id}' => [$pages, 'message'],
            'POST /empire/act/{action}' => [$pages, 'act'],
        ];
        if ($this->actions->enabled()) {
            $handlers['GET /empire/actions'] = [$pages, 'actions'];
            $handlers['GET /empire/actions/{page}'] = [$pages, 'actions'];
        }
        // the pages go to the ruleset's paths (its `paths` section); each default path it renamed answers with a redirect
        $served = [];
        foreach (EmpirePaths::ROUTES as [$method, $path]) {
            if (isset($handlers["$method $path"])) {
                $router->add($method, $this->paths->url($path), $handlers["$method $path"]);
                $served[] = $this->paths->url($path);
            }
        }
        foreach (EmpirePaths::ROUTES as [$method, $path]) {
            if (isset($handlers["$method $path"]) && $this->paths->url($path) !== $path && !self::meets($path, $served)) {
                $router->add($method, $path, $this->movedTo($method === 'GET' ? 301 : 308));
            }
        }
        if ($this->ruleset instanceof RulesetPages) {
            $this->ruleset->routes(new ModuleRoutes($router, $this->ruleset->key(), '/r/'), $web);
        }
    }

    /** Whether a path can answer the same request as one of $served. @param list<string> $served */
    private static function meets(string $path, array $served): bool
    {
        foreach ($served as $other) {
            if (GamePaths::collides($path, $other)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The handler of a default path the ruleset renamed: it sends the request on to the ruleset's path with the query string
     * kept, 301 for a page (GET and HEAD) and 308 for a post, which keeps the method and the form.
     * @return callable(string...):string
     */
    private function movedTo(int $status): callable
    {
        return function () use ($status): string {
            $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
            if (!headers_sent()) {
                header('Location: ' . $this->paths->url($uri), true, $status);
            }
            return '';
        };
    }
}
