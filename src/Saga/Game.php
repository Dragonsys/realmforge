<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Controllers\SagaFightPagesController;
use RealmForge\Controllers\SagaPagesController;
use RealmForge\Core\Clock;
use RealmForge\Core\ClosedModuleHost;
use RealmForge\Core\ComputerPlayers;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\FamilyGameBasics;
use RealmForge\Core\GameError;
use RealmForge\Core\GameMap;
use RealmForge\Core\GamePaths;
use RealmForge\Core\Hooks;
use RealmForge\Core\Lang;
use RealmForge\Core\ModuleHost;
use RealmForge\Core\ModuleLimits;
use RealmForge\Core\NewsService;
use RealmForge\Core\Players;
use RealmForge\Core\Random;
use RealmForge\Core\RoundHooks;
use RealmForge\Core\RoundService;
use RealmForge\Core\Router;
use RealmForge\Core\Scheduler;
use RealmForge\Core\SystemRandom;
use RealmForge\Core\Web;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * The Saga family's services for one ruleset, built once per request (or test): what the core's pages, the scheduler and the JSON API
 * reach through FamilyGame (docs/SAGA_PLAN.md#architecture). Phase 1 was the contract and phase 2 made it a game a player can start: a round
 * with characters (CharacterService), the places they walk between (PlaceService), the new day that refills their budgets (DayService),
 * their pages and API calls. Phase 3 adds what they do on the way: the gear they wear and use (InventoryService), the shop and the bank
 * counter (EconomyService), fights against monsters (FightService) and against other characters' saved stats (DuelService), with the fight
 * log. The map comes with phase 5, so a Saga game has no map yet.
 */
final class Game implements FamilyGame, RoundHooks
{
    use FamilyGameBasics;

    public readonly Hooks $hooks;
    public readonly NewsService $news;
    public readonly Players $players;
    public readonly RoundService $rounds;
    public readonly CharacterStore $store;
    public readonly CharacterService $characters;
    public readonly PlaceService $places;
    public readonly DayService $days;
    public readonly InventoryService $inventory;
    public readonly EconomyService $economy;
    public readonly FightService $fighting;
    public readonly DuelService $duels;
    public readonly FightStore $fightStore;
    private readonly PlaceOffers $offers;
    private readonly RoundRules $rules;
    private readonly Overview $overview;
    private readonly GamePaths $paths;
    private readonly Lang $lang;
    private readonly SagaApi $api;

    /** @param array<string,mixed> $config the server settings (security.password_min_length, rounds, ...) */
    public function __construct(
        public readonly Database $db,
        public readonly SagaRulesetInterface $ruleset,
        private array $config = [],
        public readonly Clock $clock = new Clock(),
        private ?Random $random = null,
    ) {
        $this->random ??= new SystemRandom();
        $character = $ruleset->paths()['character'] ?? 'character';
        // the core's own links to the player's game page name /empire: they land on the character's page
        $this->paths = new GamePaths($ruleset->paths() + ['empire' => $character]);
        $this->lang = new Lang($ruleset->key());
        $this->hooks = new Hooks();
        $this->news = new NewsService($db, $clock, $this->hooks);
        $this->players = new Players($db, $clock,
            (int)($config['security']['password_min_length'] ?? 8), (int)($config['security']['password_max_length'] ?? 72));
        $this->store = new CharacterStore($db);
        $this->rules = new RoundRules($this->store, max(1, (int)($config['rounds']['hall_of_fame'] ?? 10)));
        $this->rounds = new RoundService($db, $ruleset->key(), $clock, $this->rules, $this->news, (array)($config['rounds'] ?? []), $this->hooks,
            null, $ruleset->roundNames(), $this->random);
        $this->characters = new CharacterService($db, $clock, $ruleset, $this->store, $this->news);
        $this->fightStore = new FightStore($db);
        $turn = new CharacterTurn($db, $clock, $ruleset, $this->store, $this->fightStore);
        $stuff = new InventoryStore($db);
        $round = new FightRound($ruleset, $this->random);
        $this->places = new PlaceService($ruleset, $turn);
        $this->inventory = new InventoryService($ruleset, $turn, $stuff);
        $this->economy = new EconomyService($ruleset, $turn, $stuff);
        $this->fighting = new FightService($ruleset, $turn, $this->characters, $this->fightStore, $round, $this->random);
        $this->duels = new DuelService($ruleset, $turn, $this->store, $this->characters, $this->fightStore, $round, $this->news);
        $this->offers = new PlaceOffers($ruleset, $this->economy, $this->duels, $this->fightStore);
        $this->days = new DayService($db, $clock, $ruleset, $this->store, $this->rounds, $this->random, $this->hooks);
        $this->overview = new Overview($clock, $ruleset, $this->rounds, $this->store, $this->places, $this->news, $this->days->clock(), $this->fightStore);
        $this->api = new SagaApi($this);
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
        return new ClosedModuleHost($module);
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

    public function signupOpen(): bool
    {
        $round = $this->rounds->current();
        return $round !== null && $this->rounds->isOpen($round);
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

    /** The round's settings for the Round page: when a game day begins and how long it lasts. */
    public function roundInfo(int $roundId): array
    {
        if ($this->rounds->details($roundId) === null) {
            return [];
        }
        $day = $this->ruleset->day();
        return [['key' => 'pace', 'title' => $this->lang->t('round.section.pace'), 'note' => null, 'rows' => [
            ['key' => 'day_hour', 'label' => $this->lang->t('round.row.saga_day_hour'),
                'value' => $this->lang->t('round.row.turn_hour_value', ['hour' => sprintf('%02d', $day['hour'])]), 'data' => $day['hour']],
            ['key' => 'day_length', 'label' => $this->lang->t('round.row.saga_day_length'),
                'value' => $this->lang->duration($day['length_hours'] * 3600), 'data' => $day['length_hours']],
        ]]];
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
        return $this->paths->url('/character');
    }

    public function paths(): GamePaths
    {
        return $this->paths;
    }

    /**
     * The ruleset's navigation with the family's own links: the bar's "My empire" link goes to the core's /empire, which a Saga game
     * answers with the character's page, so it is hidden and the Character, Place, Inventory and Fight log links take its place.
     */
    public function navigation(): array
    {
        $nav = $this->ruleset->navigation();
        $nav['hide'] = array_values(array_unique([...$nav['hide'], 'empire']));
        $own = [['key' => 'character', 'label' => 'page.character', 'path' => '/character', 'audience' => 'players'],
            ['key' => 'place', 'label' => 'page.place', 'path' => '/place', 'audience' => 'players'],
            ['key' => 'inventory', 'label' => 'page.inventory', 'path' => '/inventory', 'audience' => 'players'],
            ['key' => 'fights', 'label' => 'page.fights', 'path' => '/fights', 'audience' => 'players']];
        foreach (array_reverse($own) as $link) {
            if (!in_array($link['key'], array_column($nav['links'], 'key'), true)) {
                array_unshift($nav['links'], $link);
            }
        }
        return $nav;
    }

    /** The engine columns of the rankings table a Saga game has no use for (it has no land, people or net worth), and the ruleset's own. */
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

    /** A Saga game has no map until phase 5 puts its grids and graphs on the core's map. */
    public function map(): ?GameMap
    {
        return null;
    }

    public function mapSubject(int $userId): ?array
    {
        return null;
    }

    // ------------------------------------------------------------------ the task

    /**
     * - saga_days: gives every character that owes one its new day (DayService), each in a transaction of its own, so it runs outside the
     *   clock's. Checked every minute, since it compares the day each character last began with the clock's: running more often, less
     *   often or twice at once changes nothing.
     */
    public function schedule(Scheduler $scheduler): void
    {
        $scheduler->register('saga_days', fn(): string => 'gave ' . $this->days->run() . ' new day(s)', 1, true);
    }

    // ------------------------------------------------------------------ the API

    public function apiState(int $userId): array
    {
        return $this->api->state($userId);
    }

    /** create_character, spend_points, move, buy, sell, deposit, withdraw, equip, unequip, use_item, fight, attack, flee and pvp (SagaApi). */
    public function apiActions(): array
    {
        return $this->api->actions();
    }

    /** GET /api/v1/character, place, inventory, fight, fights and fights/{id} (SagaApi). */
    public function apiLists(): array
    {
        return $this->api->lists();
    }

    /**
     * What the player sees of the running round: the `round` (null with none), whether it is `open` and the player's own `character`
     * (null before it is made), described in full (Overview::describe()).
     * @return array{round:?array<string,mixed>, open:bool, character:?array<string,mixed>}
     */
    public function overview(int $userId): array
    {
        return $this->overview->of($userId);
    }

    /**
     * The player's own character, described, for the API's lists.
     * @return array<string,mixed>
     * @throws GameError no_round, no_character
     */
    public function mine(int $userId): array
    {
        return $this->overview->describe($this->characterOf($userId));
    }

    /**
     * Where the player's character stands and what it can do there: `here` (the place and its exits) and what the place offers
     * (PlaceOffers::of()).
     * @return array<string,mixed>
     * @throws GameError no_round, no_character
     */
    public function scene(int $userId): array
    {
        $c = $this->characterOf($userId);
        return ['here' => $this->places->around($c->state)] + $this->offers->of($c, $this->clock->now());
    }

    /**
     * The player's character in the running round.
     * @throws GameError no_round, no_character
     */
    public function characterOf(int $userId): StoredCharacter
    {
        $round = $this->rounds->current() ?? throw new GameError('no_round');
        return $this->store->forPlayer($round['round_id'], $userId) ?? throw new GameError('no_character');
    }

    // ------------------------------------------------------------------ pages

    public function routes(Router $router, Web $web): void
    {
        $pages = new SagaPagesController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang);
        $router->get($this->paths->url('/character'), [$pages, 'character']);
        $router->post($this->paths->url('/character/create'), [$pages, 'create']);
        $router->post($this->paths->url('/character/points'), [$pages, 'points']);
        $router->get($this->paths->url('/place'), [$pages, 'place']);
        $router->post($this->paths->url('/place/move'), [$pages, 'move']);
        foreach (['buy', 'sell', 'deposit', 'withdraw', 'fight', 'duel'] as $action) {
            $router->post($this->paths->url('/place/' . $action), [$pages, $action]);
        }
        $router->get($this->paths->url('/inventory'), [$pages, 'inventory']);
        foreach (['equip', 'unequip', 'use'] as $action) {
            $router->post($this->paths->url('/inventory/' . $action), [$pages, $action]);
        }
        $fights = new SagaFightPagesController($web->view, $this, $web->players, $web->csrf, $web->session, $web->lang);
        $router->get($this->paths->url('/fight'), [$fights, 'show']);
        $router->post($this->paths->url('/fight/attack'), [$fights, 'attack']);
        $router->post($this->paths->url('/fight/flee'), [$fights, 'flee']);
        $router->get($this->paths->url('/fights'), [$fights, 'index']);
        $router->get($this->paths->url('/fights/{id}'), [$fights, 'log']);
        // the core's own links to the player's game page name /empire
        if ($this->paths->url('/character') !== '/empire') {
            $router->get('/empire', $this->redirectHome(...));
        }
    }
}
