<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Controllers\AdminUniverseController;
use RealmForge\Controllers\TradersPagesController;
use RealmForge\Core\AdminWeb;
use RealmForge\Core\Clock;
use RealmForge\Core\ClosedModuleHost;
use RealmForge\Core\ComputerPlayers;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyAdminPages;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\FamilyGameBasics;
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
use RealmForge\Traders\Rulesets\TradersRulesetInterface;

/**
 * The Traders family's services for one ruleset, built once per request (or test): what the core's pages, the scheduler and the JSON API
 * reach through FamilyGame (docs/TRADERS_PLAN.md#architecture). Phase 2, part 1 is the universe: a round's sectors, their warp links and
 * zones (UniverseService), drawn by the core's map page and API, with the admin's pages to make it or make it again. There are no ships
 * yet (part 2 adds them with turns, warp jumps and the course plotter), so nobody can join a round, the rankings are empty and the
 * game's own page is the galaxy's.
 */
final class Game implements FamilyGame, FamilyAdminPages, RoundHooks
{
    use FamilyGameBasics;

    public readonly Hooks $hooks;
    public readonly NewsService $news;
    public readonly Players $players;
    public readonly RoundService $rounds;
    public readonly UniverseService $universe;
    private readonly RoundRules $rules;
    private readonly GamePaths $paths;
    private readonly Lang $lang;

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
        $this->universe = new UniverseService($db, $clock, $this->random, $ruleset, $this->lang, new UniverseStore($db));
        $this->rules = new RoundRules($this->universe);
        $this->rounds = new RoundService($db, $ruleset->key(), $clock, $this->rules, $this->news, (array)($config['rounds'] ?? []), $this->hooks,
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

    /** Nobody is ranked until ships exist. */
    public function rankings(int $roundId, int $limit, string $sort = 'score'): array
    {
        return [];
    }

    public function playerCount(int $roundId): int
    {
        return 0;
    }

    public function activePlayerCount(int $roundId, int $since): int
    {
        return 0;
    }

    /** Nobody can join a round until part 2 of phase 2 gives a player a ship. */
    public function signupOpen(): bool
    {
        return false;
    }

    public function hasEmpire(int $userId): bool
    {
        return false;
    }

    public function computers(): ?ComputerPlayers
    {
        return null;
    }

    // ------------------------------------------------------------------ the round

    /**
     * The round's settings for the Round page: how big the universe is, how its sectors are linked and how big the zones are. They come
     * from the ruleset, so the page reads the same before and after the universe is made.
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
        return $this->paths->url('/galaxy');
    }

    public function paths(): GamePaths
    {
        return $this->paths;
    }

    /**
     * The ruleset's navigation with the family's own link: the bar's "My empire" link goes to the core's /empire, which a Traders game
     * answers with the galaxy page, so it is hidden and the Galaxy link takes its place.
     */
    public function navigation(): array
    {
        $nav = $this->ruleset->navigation();
        $nav['hide'] = array_values(array_unique([...$nav['hide'], 'empire']));
        if (!in_array('galaxy', array_column($nav['links'], 'key'), true)) {
            array_unshift($nav['links'], ['key' => 'galaxy', 'label' => 'page.galaxy', 'path' => '/galaxy', 'audience' => 'players']);
        }
        return $nav;
    }

    /** The engine columns of the rankings table a Traders game has no use for (it has no land, people or net worth), and the ruleset's own. */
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

    /** The round's universe, on the core's graph map. */
    public function map(): GameMap
    {
        return $this->universe->map;
    }

    /** Nobody stands on the map until ships exist. */
    public function mapSubject(int $userId): ?array
    {
        return null;
    }

    // ------------------------------------------------------------------ the task

    /** No timed task yet: turns and their accrual come with part 2 of phase 2. */
    public function schedule(Scheduler $scheduler): void {}

    // ------------------------------------------------------------------ the API

    /**
     * What GET /api/v1/me adds to the player's account: the running round's universe (its sectors, links and zones), null with none.
     * @return array{universe:?array<string,mixed>}
     */
    public function apiState(int $userId): array
    {
        $round = $this->rounds->current();
        return ['universe' => $round === null ? null : $this->universe->summary($round['round_id'])];
    }

    public function apiActions(): array
    {
        return [];
    }

    public function apiLists(): array
    {
        return [];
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
        $pages = new TradersPagesController($web->view, $this, $web->players, $web->lang);
        $router->get($this->paths->url('/galaxy'), [$pages, 'galaxy']);
        // the core's own links to the player's game page name /empire
        if ($this->paths->url('/galaxy') !== '/empire') {
            $router->get('/empire', $this->redirectHome(...));
        }
    }
}
