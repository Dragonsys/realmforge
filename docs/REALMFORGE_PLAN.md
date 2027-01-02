# RealmForge: Design and Build Plan

Status: phases 1-8, 4b and 4c are done (skeleton, study, engine contract, engine core, core separation, clean-room audit
and relicense to CC BY-NC-SA 4.0 or later, other turn models, combat with covert ops and magic, diplomacy and markets,
rounds and admin with the module system), and so is 8b, the engine release. RealmForge 0.1.0 came out on 2026-12-11
with game pages for every feature, rulesets as add-on packages, the playable `hearthvale` ruleset and the admin's ruleset
switch. The game rulesets follow as add-ons, `baronies` first, and the engine features they need are planned in
[ENGINE_PLAN.md](ENGINE_PLAN.md) as releases 0.2.0 to 0.6.0, 0.7.0 added a second game family, Orders, and 0.8.0 a third, Saga.

Release by release, so far:

- 0.2.0, the hooks every ruleset needs, was released on 2026-12-12.
- 0.3.0, economy, diplomacy and management, was released on 2026-12-14, with 0.3.1 (doc fixes) the same day.
- 0.4.0, pace, round shapes and module reach, was released on 2026-12-16.
- 0.5.0, names, images and maps, was released on 2026-12-20. It brought land and acre names (#171), images and maps
  (#70, four batches; see [ENGINE_PLAN.md](ENGINE_PLAN.md#050-names-images-and-maps)), the admin's player editor
  (#177), players as admins (#203), restoring a backup from the admin panel (#178), the public game list (#72, #199)
  and the engine's own branding (#204).
- 0.6.0, computer players, nations and paths, was released on 2026-12-21. It brought computer players (#73, #223,
  #225, #227, #232, #235), elected alliance leaders and relations between alliances (#228), group attacks (#229),
  names for rounds (#230), the paths a ruleset gives its pages (#206), the game list's player counts and instant
  updates (#282), and fixes (#231, #236).
- 0.7.0, the Orders family, was released on 2026-12-29. It brought the family itself (#239, with its plan in
  [ORDERS_PLAN.md](ORDERS_PLAN.md)): sealed orders settled together at a fixed hour, turn reports, computer players for
  it (#333, #335, #336), and Reedmere, its demo game (#313, #331). It also brought a game family switch on the admin
  dashboard (#312), the example ruleset renamed `hearthvale` (#318), rulesets and modules that name the engine they suit
  in place of a list the engine kept (#327), and smaller hooks for rulesets (#290, #291, #299, #300, #303); see
  [ENGINE_PLAN.md](ENGINE_PLAN.md#070-the-orders-family).
- 0.8.0, the Saga base, was released on 2026-12-31. It brought the Saga family's base (#241, with its plan in
  [SAGA_PLAN.md](SAGA_PLAN.md)): the contract (#256), characters, places and the new day (#257), and items, shops and
  combat (#258), with Brackenmoor, its demo game (#315). It also brought a hook that lets an Orders ruleset narrow the places
  an order may name (#359) and a line on the Hall of Fame that says how a round ended (#366); see
  [ENGINE_PLAN.md](ENGINE_PLAN.md#080-the-saga-base).

The filed milestones after it are 0.9.0 Traders, 0.10.0 Saga parity, 0.11.0 Manager and
1.0.0 (add-ons from GitHub, #83, and play between servers, #289); see [ENGINE_PLAN.md](ENGINE_PLAN.md#later). I wrote this plan on
2026-12-09 from four game design docs (see the end) and changed the build order to engine-first on 2026-12-10, after
reading the original games' manuals.

RealmForge is one PHP engine that runs four browser empire games, each a **ruleset** on top of the engine. All four
descend from the same 1990s BBS family (SRGames: Solar Realms Elite, Barren Realms Elite, The Arcadian Legends,
Falcon's Eye), so they share most of their systems: an empire with land, an economy, an army, spies, alliances, news
and rounds, played on a turn budget. They differ in setting and in a few systems. An optional fifth ruleset,
`cornerkings` (Corner Kings), remakes a smaller door game of the same era on the same engine, and an optional sixth,
`seventh` (Seventh Day), remakes a god game.

RealmForge is also the base for more engine families on the same core: **Orders** (sealed orders settled together, built
and released in 0.7.0), **Saga** (character RPGs; its base was released in 0.8.0 and the rest comes with Saga parity) and
**Traders** (space trading), with Manager (running a sports club) filed too; see [Game families](#game-families),
[ORDERS_PLAN.md](ORDERS_PLAN.md), [SAGA_PLAN.md](SAGA_PLAN.md) and [TRADERS_PLAN.md](TRADERS_PLAN.md).

Decided 2026-12-11: RealmForge is released as an **engine**, and every game ruleset is an **add-on** released on its
own, so new rulesets never need engine changes; see [Engine releases and add-ons](#engine-releases-and-add-ons).

- [Goals](#goals)
- [Architecture](#architecture)
- [Game families](#game-families)
- [Engine releases and add-ons](#engine-releases-and-add-ons)
- [Shared data model](#shared-data-model)
- [Turn models](#turn-models)
- [Shared systems](#shared-systems)
- [Ruleset: baronies (Ashen Baronies)](#ruleset-baronies-ashen-baronies)
- [Ruleset: glassfalcon (The Glass Falcon)](#ruleset-glassfalcon-the-glass-falcon)
- [Ruleset: sovereign (Sovereign Stars)](#ruleset-sovereign-sovereign-stars)
- [Ruleset: shires (Shires of Arcady)](#ruleset-shires-shires-of-arcady)
- [Ruleset: cornerkings (Corner Kings)](#ruleset-cornerkings-corner-kings) (optional)
- [Ruleset: seventh (Seventh Day)](#ruleset-seventh-seventh-day) (optional)
- [QM Promisance as a reference](#qm-promisance-as-a-reference)
- [Build phases](#build-phases)
- [Testing](#testing)
- [Open questions](#open-questions)
- [References](#references)

## Goals

1. One engine, many games: a server runs one ruleset add-on, chosen at install. The admin can switch to another
   ruleset, which resets the game world.
2. Short daily sessions: a player spends their turns in 10-20 minutes.
3. Rounds that end: 4-8 week rounds, a Hall of Fame, then a reset.
4. Balance in config: every number a designer might tune lives in the ruleset config.
5. Self-hostable on a Synology NAS behind Cloudflare: PHP 8.4+, MariaDB 10.11+ or MySQL 8.4+, cron. Only versions
   still maintained upstream are supported.
6. A JSON API for every action, so a mobile client is possible later.

Non-goals for version 1: real-time combat, graphics beyond simple maps and icons, inter-realm play, and several
rulesets or realms on one server at once (designed for, built later as a feature upgrade).

## Architecture

```
public/            index.php (front controller), router.php, setup/ (installer), assets/, favicon.ico, site.webmanifest
bin/scheduler.php  the cron runner (or cron calls /webcron.php?key=)
bin/computer_players.php  the computer players' worker, run by cron every minute (the only caller of the language model)
scripts/           migrate, set_admin_password
src/Core/          Router, Database, Session, Scheduler, Config, View, Csrf, RateLimiter, Players, Messages,
                   NewsService, RoundService (with the Hall of Fame and RoundNames), modules, Navigation, Themes,
                   Sections, PrivacyPolicy, Images, the map, backups and their restore, the admin's roles and player
                   editor, the game list, GamePaths, the computer players' framework and language-model driver, the
                   game family registry, ...
src/Shared/        shared features (Pools, Bank, Titles, Offers, Events) and their contracts (see Shared features)
src/Services/      Migrator
src/Engine/        the empire family's services (ruleset-agnostic)
  TurnService      spends turns / runs ticks; calls the ruleset's tick hooks
  EmpireService    founding, building and the building queue, hiring, tax, debt
  LandService      land totals, exploring and buying land
  MilitaryService  training and releasing units, the daily military market
  CombatService    attack resolution using the ruleset's attack types and unit matrix
  OpService        covert ops and spells from the ruleset's op list
  AllianceService  alliances
  NationService    elected alliance leaders (0.6.0)
  AllianceRelations wars and treaties between alliances (0.6.0)
  DiplomacyService treaties, war, aid
  GroupAttackService allies pooling their armies in one attack (0.6.0)
  Computer/        the built-in computer player strategy (0.6.0)
  MarketService    player and world market
  TradeService     trade deals between two empires
  OrderService     travelling orders
  CalendarService  the WorldCalendar's planned days
  ActionService    the ruleset's own actions
  RaiderService    raider camps
  NightlyService   the nightly run
  Protection, Management, Treaties, Bonuses, Afford, DayClock, Defeat, RoundEnd, RoundInfo, ... (small rule helpers)
  Adapters/        the empire family's adapters for the shared features
src/Rulesets/     RulesetInterface, the contract each empire game implements; ConfigRuleset runs one from config,
                  RulesetSchema checks it; TurnModel, RulesetPages, RulesetTasks, RoundModifiers, RoundGoals,
                  RoundSeasons
src/Orders/       the Orders family (0.7.0): sides, units, sealed orders, the resolver, turn reports and its computer
                  players; its contract is in src/Orders/Rulesets (see ORDERS_PLAN.md)
src/Saga/         the Saga family (0.8.0): characters, places, the new day, items and shops, fights and duels; its
                  contract is in src/Saga/Rulesets (see SAGA_PLAN.md)
src/Controllers/, src/Views/   web pages for every engine feature; a ruleset may override any view
config/config.php              server settings (database, cron key, ruleset name)
config/families.php, features.php   game families (empire, orders and saga), shared features
database/migrations/           core/, then shared/ (the shared features' tables), then the running family's (empire/,
                               orders/ or saga/); a ruleset's own migrations/ run last
lang/engine/en.php             the engine's player-facing text
tests/php/, tests/rulesets/    the test suite and the made-up rulesets the tests run on (`test`, `orderstest` for Orders and `sagatest` for Saga)
modules/<name>/                module add-ons (see Modules)
rulesets/<key>/                ruleset add-ons, one self-contained package each (docs/RULESETS.md):
  ruleset.json                 manifest: key, name, tagline, version, family, engine range, author, license
  config.php                   all game numbers
  lang/en.php                  all player-facing text, so each game has its own voice
  assets/                      an optional stylesheet and theme images the engine serves (style.css, ...)
  views/                       templates that override the engine's
  src/                         the ruleset's own classes (FalconRuleset, EyeService, PlanetEconomyService, ...)
  migrations/                  its own tables, prefixed with its key (glassfalcon_, sovereign_, shires_)
```

**RulesetInterface** (first drafted in phase 3 and extended in each engine release; `src/Rulesets/RulesetInterface.php`
is the authority). An excerpt:

```php
interface RulesetInterface
{
    // identity and time
    public function key(): string;
    public function name(): string;
    public function family(): string;                   // the game family: empire (Orders and Saga have their own interfaces)
    public function turnModel(): TurnModel;             // DailyTurns | ContinuousWithActions | WorldCalendar
    public function pace(): array;                      // the turn model's pace numbers, from config
    // what an empire is made of, and what it can do (each a config section, keyed by short lowercase keys)
    public function resources(): array;                 // money, food and the ruleset's other stores
    public function landTypes(): array;
    public function buildings(): array;                 // cost, requires, excludes, races, max, modifiers
    public function units(): array;                     // cost, upkeep, food, attack, defence, role, races
    public function jobs(): array;                      // workers (glassfalcon)
    public function races(): array;                     // modifiers, race units and buildings (glassfalcon)
    public function actions(): array;                   // focus actions a turn is spent on: farm, mine, explore...
    public function attackTypes(): array;
    public function ops(): array;                       // covert ops and spells
    public function treaties(): array;
    public function unrestLevels(): array;              // morale/approval ladder, best to worst
    public function population(): array;                // growth, food, tax and housing settings
    public function landMarket(): ?array;               // the shared land market, or null when land is only explored
    // questions the engine asks about one empire
    public function resourceWithRole(string $role): ?string;  // the money or food resource
    public function modifier(EmpireState $s, string $name, ?string $action = null): float;
    public function cannotBuild(EmpireState $s, string $building): ?string;  // race, requires, excluded, max
    public function mayTrain(EmpireState $s, string $unit): bool;
    // hooks; all pure calculations on plain state, so the engine can run them inside its own transaction
    public function newEmpireChoices(): array;          // what sign-up must ask, e.g. race
    public function newEmpire(array $choices): EmpireState;
    public function tick(EmpireState $s, TickContext $ctx): TickReport;  // income, food, upkeep, growth, unrest
    public function score(EmpireState $s): int;
    public function daily(World $world, array $empires, Random $random): array;  // once a day, e.g. the daily prize
    // ...plus construction, combat, ops, diplomacy, markets, management, settings, net worth, rankings and nightly
    // hooks: see the file
}
```

`ConfigRuleset` implements all of it from the config file, checked by `RulesetSchema` when it loads. A game with
its own rules extends it and overrides a tick step (`produce`, `feed`, `grow`, ...) or a hook. The tick takes and
returns an `EmpireState` (plain numbers) and reports events as language keys, never finished English.

## Game families

Decided 2026-12-10: RealmForge is the shared base for several engine families (three then; Orders joined them on 2026-12-21, #239, and
was released in 0.7.0, and Saga's base followed in 0.8.0). A server still runs one ruleset, and each ruleset belongs to one family; since 0.7.0 the admin can switch to
another family from the dashboard's Game family card, which starts that family's demo game.

| Layer | Code | Games |
|-------|------|-------|
| Core | `src/Core` | Every game: router, database, migrations, sessions, CSRF, rate limits, scheduler, installer, admin login, accounts, rounds, news, messages, Hall of Fame, language files |
| Shared features | `src/Shared` (from 0.3.0) | Features written once and allowed per family in `config/features.php`: see [Shared features](#shared-features) |
| Empire | `src/Engine` | This plan: `baronies`, `glassfalcon`, `sovereign`, `shires`, `cornerkings`, `seventh` |
| Orders | `src/Orders` (built, 0.7.0) | Sealed-order games: players write orders for their units during the day and the server settles them all at once at a fixed hour. See [ORDERS_PLAN.md](ORDERS_PLAN.md) |
| Traders | `src/Traders` (in build for 0.9.0: the universe, its zones, the galaxy map and the captain's ship with its turns and travel are built) | Space trading: a BlackNova-style game replacing bnt-enhanced, and a Planets: TEOS-style exploration game. See [TRADERS_PLAN.md](TRADERS_PLAN.md) |
| Saga | `src/Saga` (built in 0.8.0: the contract, characters, places, the new day, items, shops and fights; maps, quests and the rest come with Saga parity in 0.10.0) | Character RPGs: a Falcon's Honor remake, a post-apocalyptic RPG (Operation: Overkill II with Land of Devastation ideas), The Clans, NetRunner, Food Fight, and possibly Usurper. See [SAGA_PLAN.md](SAGA_PLAN.md) |
| Manager | `src/Manager` (planned, 0.11.0) | Running a sports club: leagues, squads, transfers and a match simulator (#244, with its plan as #274) |

**What this changes in the empire work.** Nothing from phases 1-4 is thrown away and the empire plan stays as it is.
One small refactor, **phase 4b (core separation)**, came before phase 5, while the code was still small. It is done;
it made these changes:

1. `src/Core` imports neither `RealmForge\Engine` nor `RealmForge\Rulesets` (before it, `App`, `GameSchedule`,
   `PlayerAuth` and `Rulesets` did).
2. The family-neutral classes moved from `src/Engine` into `src/Core`: `Players` (accounts), `Clock`, `GameError` and
   `NewsService`. `RoundService` was split into a core round lifecycle (open, close, archive, Hall of Fame) and the
   empire's hooks (`RoundHooks`: new empire, score).
3. A small `GameFamily` registry (`GameFamilies`, `config/families.php`: `empire`, `orders` and `saga`). Each ruleset reports
   its family; `Rulesets::load()` builds the right ruleset type and `App` wires that family's game, controllers and
   views. `RulesetInterface` stays the empire contract; Saga gets its own interface.
4. Migrations are split by folder: `database/migrations/core/` (scheduler, rate limits, users, rounds, news, messages)
   and `database/migrations/empire/` (empires and their tables), with `orders/` and `saga/` added for those families.
5. The optional renames (`src/Engine` to `src/Empire`, `RulesetInterface` to `EmpireRulesetInterface`) were not made.
6. Rulesets with no land, units or buildings load (empty config sections), for `cornerkings` and `seventh`.

Tests: the whole suite passed unchanged, and `CoreSeparationTest` fails if any file in `src/Core` references the
`RealmForge\Engine` or `RealmForge\Rulesets` namespaces.

### Modules

Decided 2026-12-10: the core has a module system, like LotGD's, for every family. A module adds a feature without
changing the engine: a new place, event, item type, game mode, admin page or rule tweak.

- **Shape:** a folder `modules/<name>/` with a `module.json` manifest (name, version, author, license, family and
  rulesets it supports, the engine range it runs on, the core module API version it needs, settings, player preferences, hooks) and a PHP class.
- **Hooks:** the engines call named hooks at fixed points. A hook either listens (gets an event) or filters (gets a
  value and returns it, maybe changed), and has a priority. Each family defines its own hooks: Empire has tick steps,
  attack resolved and round end, Orders has an order written and a turn settled (`orders.set` and `orders.resolved`), Saga
  will have new day, village and forest navigation, battle rounds, death and dragon kill (none is built yet: a Saga
  game's modules are refused moves until its host opens up), and Traders will have move, trade, combat,
  port and round end. The core's hooks are sign-up, login, news, round end, site
  menu links and the admin menu (see [MODULES.md](MODULES.md)).
- **Settings and preferences:** declared in the manifest and stored by the core. Settings are edited in the admin
  panel and preferences on the player's preferences page, with types checked on save.
- **Data:** a module owns its own tables, created by its own migrations (`modules/<name>/migrations/`) and prefixed
  `mod_<name>_`. Uninstalling asks whether to keep or drop them.
- **Pages:** a module can add pages under `/m/<name>/...`, using the core router, CSRF, sessions and views.
- **Install and trust:** modules are trusted PHP, not sandboxed. The admin panel installs, enables, disables and removes
  them, and a module is installed when its own manifest fits this server (the module API, family and ruleset it names).
  The engine keeps no list of approved modules, so anyone may add their own (decided 2026-12-27).
- **License:** modules shipped with RealmForge are written new under its license, and third-party modules state their
  own.

The module system is built in phase 8 (rounds and admin) of this plan, so every family can use it. Saga's `wyrmhaven`
ruleset needs it most.

**As built in phase 8, part 3** (decided 2026-12-11): the manifest is `module.json`, which lists hooks by point,
method and priority, and a handler that throws is logged and skipped. A module migration may only create, change,
fill or drop `mod_<name>_` tables, and it is checked before any statement runs. Until 0.7.0 a list of tested versions
(`config/modules.php`, file => SHA-256) decided what could install; the module's own manifest decides now. A new install
starts switched off, and a module whose files are a newer version than the one installed is not loaded until the admin upgrades it. The empire family's points are `empire.founded`, `empire.turns_spent`,
`empire.attack_resolved`, `empire.defeated` and `empire.turn_ended`, and more are added as rulesets need them. The
example module is `chronicle`. See [MODULES.md](MODULES.md).

**Module API 2** (0.4.0, [ENGINE_PLAN.md](ENGINE_PLAN.md#part-5-modules-that-change-an-empire-module-api-2-item-29)):
`Modules::API` is 2 and a manifest says `api` 1 or 2, so modules on API 1 keep working. A module on API 2 plays moves
for a player through the host (`$this->module->host()->play()`, with a stake, a turn cost and state kept between moves,
within the limits of the ruleset's `modules` section). It also changes an empire from `empire.turn_ended` and the
core's `round.daily` (`ModuleContext::change()` and `host()->forEmpire()`). `empire.defeated`, `offer.posted` and
`offer.accepted` came in API 2 as well, so a module on API 1 that names one is not loaded. 0.5.0 added to API 2 the
`choice` field type for settings and preferences, the `footer.links` filter hook, pictures under `images` in
`module.json`, read-only access to the map, and the manifest's `needs_ruleset_entry`. 0.6.0 added
`ModuleContext::gameUrl()`, so a module links to a game page by the address the ruleset gives it. 0.7.0 made the
manifest's `engine` range required, and added the Orders family's hook points `orders.set` and `orders.resolved`, also on
API 2.

### Shared features

Decided 2026-12-12 ([#93](https://github.com/Dragonsys/realmforge/issues/93)): between the core and the families sits
a layer of **shared features**. A shared feature is written once and allowed per family in a master config. A family
that needs an existing feature adds itself to the config and writes a short adapter, so the feature's own code does not
change and no module has to repeat it.

| Layer | Code | Who has it |
|-------|------|------------|
| Core | `src/Core` | Every family, always: accounts, rounds, news, messages, scheduler, admin, modules |
| Shared features | `src/Shared/<Feature>/` | The families `config/features.php` allows, in rulesets that switch the feature on |
| Family | `src/Engine` (empire), `src/Orders`, `src/Saga`, `src/Traders` | One family: empire land, buildings, units, combat; Saga's character classes |

**Which layer.** The core holds what every game needs and nobody switches off. A feature goes in the shared layer
when more than one family could use it, or a plan names it for more than one (the bank: empire, Saga, Traders). A
feature stays in its family when it only makes sense in that family's terms (acres and buildings, character levels,
sectors). When unsure, a new feature is built shared.

**Contracts and adapters.** A shared feature never touches a family's own classes. It works through small
family-neutral contracts in `src/Shared/Contracts/`. `Owner` and `Wallet` are shared classes, and the others are
interfaces that each family supplies an adapter for, wherever it supports them (the empire family's are in
`src/Engine/Adapters/`):

- `Owner` (a value class) says who holds something, by its kind and id (key `empire:12`, `character:7`, `ship:3`), its
  round and its display name.
- `Wallet` holds the amounts per resource handed to a `Purse::change()` callback to read and change.
- `Purse` holds amounts per resource key for an owner, and they are changed only inside `change($owner, $fn)`, which
  runs in the family's own transaction with the owner's row locked (an action is still one transaction). It also lists
  a round's owners holding a resource (for timed tasks such as interest) and the resources the family has.
- `Ranked` gives the categories a family ranks its owners by, a round's leader in one (for daily titles) and its first
  or last N owners (`standings()`, for the scope of a round-wide event).
- `Boons` holds the timed modifiers an owner gets from a feature, granted and revoked by source (for daily titles,
  offers and events).
- `Roster` tells who is in play in a round, whether a given owner is, and the round's day number (for offers and
  events). `Grant` is the shared helper that checks and gives resources and timed modifiers through a `Purse` and
  `Boons`.
- `Strike` covers an event that needs the ruleset's own code (a round-wide event with `hook: true`). The family hands
  it to its ruleset and applies what comes back, an owner at a time, and the feature only learns how many owners
  changed.
- More contracts are added as features need them, each as small as it can be.

News goes through the core's `NewsService`, dice through `Random`, time through `Clock`.

**The master config.** `config/features.php` lists each shared feature with its class and the families allowed to use
it, for example `'bank' => ['class' => Shared\Bank\BankFeature::class, 'families' => ['empire']]`. Today every feature
lists only `empire`, and Saga and Traders are added when they need a feature and have its adapters. The file ships with the engine and is not an admin
setting, because allowing a family takes that family's adapters, which are code. Adding a future family to a feature
is one line here plus its adapters.

**A feature's parts.** A feature class implements `Shared\Feature`, which gives its key, the contracts it needs
(`needs()`) and its config check (`check()`). Its service (for example `BankService`) holds the rules, and the
family's game builds the service when the feature is on and supplies its pages, API actions and timed tasks. Its tables
are in `database/migrations/shared/NNNN_<feature>.sql`. They key rows by owner key and round, since one table serves
every family, and rows go when their round is deleted. A feature's own views live in `src/Views/shared/<feature>/`
(today the bank's and the offers' panels, while simpler displays sit in the family's pages), and a family or ruleset
may override them as it does other views. Wording lives in the engine's language files under the feature's own prefix.

**Switching a feature on.** A ruleset turns a shared feature on with a config section named after it (`bank`,
`pools`, `daily_titles`, `offers`, `events`), as it turns on family features today. The family's schema hands that
section to the feature's own check, so a feature's rules are checked the same way in every family. A ruleset from a
family the master config does not allow is refused when it is checked.

**At start-up**, the running family's game loads each feature allowed for it and switched on by the ruleset, and
stops with a clear error if the family lacks an adapter the feature needs. Tests:

- `src/Shared` imports no family namespace (`RealmForge\Engine`, `RealmForge\Rulesets`, `Saga` and `Traders`),
  as the core-separation test does for `src/Core`; families may import `src/Shared`.
- Each shared feature runs its tests against a small test family with its own adapters as well as against the empire
  family, so a feature that only works for empires fails.
- Every family listed for a feature in `config/features.php` has its adapters.

**Modules** stay as they are, for optional and third-party additions. Planned: a module may name the shared
features it uses in `module.json`, and is not loaded where they are off.

**Moving existing features.** Features already built in the empire family stay there until a second family needs
them. Then they move to the shared layer and keep their config keys and API actions, so rulesets and clients do not
change. Round pools and the bank pieces (0.3.0 part 3), daily titles (0.3.0 part 7), and offers and round events
(0.4.0 part 4) were built shared from the start. The ones likely to move when Saga or Traders starts are alliances
(The Clans, traders' teams), the world market and trade deals, turn models (Saga's DailyTurns), and ranking columns.

## Engine releases and add-ons

Decided 2026-12-11. RealmForge ships as an engine; games and extra features ship as add-ons.

- **The engine release** holds everything a ruleset needs to work completely, for every family the release supports.
  It has the core, the family's services, a web page and an API action for every feature, the admin panel and
  modules, and the docs for writing rulesets and modules. 0.1.0 supports the empire family, 0.7.0 added the Orders family, 0.8.0 the base of the Saga family, and
  the other families join in later releases, each with its own complete family.
- **Ruleset add-ons** are self-contained packages in `rulesets/<key>/` (see [Architecture](#architecture)). The
  installer reads the folder and offers every ruleset whose manifest is valid, whose family this engine has and whose
  engine version matches, and it names the problems of any other. A ruleset is trusted PHP, like a module, and where
  the engine keeps no list of approved rulesets either (decided 2026-12-27): the manifest's engine range is the whole check.
- **Switching rulesets.** An admin option moves the server to another ruleset and recreates the game world, the way
  BlackNova Traders recreates its universe. It asks for confirmation and suggests a backup first. Since 0.7.0 the
  dashboard's Game family card does the same for a whole family: it starts the first game of the family you pick.
  - Kept: player accounts, messages, admin settings, announcements, API tokens, and the Hall of Fame and results of past
    rounds, labelled with their ruleset.
  - Deleted: every round's game data, including the old ruleset's own tables.
  - Refused while a round is running, so every round ends with its results (decided 2026-12-11).
  - Modules that do not support the new ruleset switch off.
- **The `hearthvale` ruleset** ships with the engine. It is the made-up `test` ruleset turned into a real add-on package, so
  a fresh install has something to play and ruleset authors have a working example. The example module `chronicle`
  ships with the engine too, while the tests keep using their own copy, `tests/rulesets/test.php`.
- **The `reedmere` ruleset** is the Orders family's demo, shipped the same way (a config file, its wording, painted pictures and a
  README, with no class). A server that switches to the Orders family starts with it, and the tests keep using their own made-up
  `orderstest` (`tests/rulesets/orders.php`). Each family gets a demo of its own from the moment it is added.
- **The `brackenmoor` ruleset** is the Saga family's demo, a small moorland adventure (a manifest, a config, its wording and a README; no
  pictures until the family is complete). It started with phase 1 of the family, when there was no game to play, and grows with each phase.
- **The add-ons repository** is [Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules). The game rulesets
  (`baronies`, `glassfalcon`, `sovereign`, `shires`, `cornerkings`, `seventh`) and the extra modules live there, each
  package versioned and released on its own with the engine version it needs. The five identity-only rulesets moved
  there in phase 8b, each on its own branch until it is built. Ruleset add-ons were first to use a tested-version list like
  the modules' (decided 2026-12-11); 0.7.0 dropped both lists, because the engine keeping them stopped anyone from adding a
  ruleset or module of their own (decided 2026-12-27).
- **Versions.** The engine follows Semantic Versioning, and a ruleset's or module's manifest names the engine (or
  module API) version it needs, so a breaking engine change shows up as a refused add-on, not a broken game. A ruleset
  tested on several engine versions names them all (`^0.1 || ^0.2`, decided 2026-12-11), so a minor engine release
  needs no new add-on release when nothing it uses changed.
- **Later, not 0.1.0:** inter-realm play, and running several rulesets or realms on one server at once. Both are
  feature upgrades of the engine.

## Shared data model

| Table | Holds |
|-------|-------|
| `users` | Login name, email, bcrypt password, ban flag with reason and time, a timed lock (0.5.0), a session version that ends sessions (0.5.0) and an admin role, empty for a player, or moderator, gamemaster or admin (0.5.0) |
| `admin_log` | One row for every change an admin makes to a player (0.5.0): when, the player, the action key, what changed (JSON), the reason, the admin's address and the admin's account (empty for the server password) |
| `maps`, `map_places`, `map_links`, `map_occupants`, `map_seen` | A round's map (0.5.0): its kind and size, the places, a graph's links, what stands on each place (empires, raider camps, Orders units), and the places an empire has seen, for fog that is explored; all cleared with the round |
| `rounds` | Ruleset, settings JSON (modifiers, goal, season), start/end, why it ended and who won (0.4.0), status (at most one active) |
| `empires` | Per user per round: name, race, population, unrest level, tax rate, turns and turns spent, score, net worth and ranking columns, the building queue, land-market counters, the daily clock's last day (0.4.0), whether it is in play, fallen or out and how often it started again (0.4.0), ruleset-specific JSON column `extra` |
| `empire_resources`, `empire_land`, `empire_buildings`, `empire_units`, `empire_workers` | (empire, item key, amount): one row per item owned, keyed by the ruleset's own keys |
| `land_market` | The shared land market's stock per round |
| `attacks` | Attacker, defender, type, result JSON, time; also used for rate limits |
| `spy_ops` | Same for espionage |
| `empire_effects` | Timed effects of spells and ops |
| `empire_meters`, `empire_settings`, `empire_op_groups` | Each empire's meters, settings and learned op groups (0.2.0) |
| `empire_plans`, `empire_orders`, `empire_queued_actions`, `empire_reports` | Day plans, queued orders and actions, and reports kept for the player |
| `empire_debt` | Upkeep each empire has put off (0.3.0) |
| `treaties`, `wars`, `aid_log`, `treaty_tribute`, `tribute_due` | Diplomacy, with each treaty's custom terms and the tribute it carries (0.3.0) |
| `raider_camps`, `raider_battles`, `raider_intel` | Raider camps per round, raids on them, and what each empire last saw (0.3.0) |
| `military_market`, `round_shared_tax` | The realm's daily supply of units, and a round's shared tax (0.3.0) |
| `round_pools`, `bank_holdings`, `bank_interest_runs`, `title_holders`, `title_tally`, `title_runs`, `owner_offers`, `offer_runs`, `round_events` | The shared features' tables: round pools, the bank, daily titles, offers and round events (0.3.0; offers and events 0.4.0) |
| `player_settings`, `api_idempotency` | A player's own page settings, and API actions kept for a repeat (0.3.0) |
| `alliances`, `alliance_members`, `alliance_invites` | Alliance groups, with the time the leader took the lead and a reserved home server (0.6.0) |
| `alliance_elections`, `alliance_candidates`, `alliance_votes`, `alliance_motions`, `alliance_relations` | Nations (0.6.0): elections for alliance leader with their candidates and votes, motions of no confidence, and wars and treaties between alliances |
| `group_attacks`, `group_attack_members` | Group attacks (0.6.0): the open or settled group, and each member's committed units; the attacks it fights carry a `group_id` |
| `world_market` | The world market's stock per good and round |
| `market_orders` | Player market listings |
| `trade_deals` | Goods-for-goods offers between two empires |
| `messages` | Communication |
| `news` | The public feed and each empire's own news, as language keys with parameters |
| `round_results` | Every empire's (or side's) final place in a past round; since 0.7.0 two subjects may share a rank |
| `hall_of_fame` | Round, category (top empires, top alliances, each ruleset honour), rank, name, player, value, details |
| `scheduler_tasks`, `scheduler_log`, `scheduler_runner` | Timed tasks' last runs, a log of runs, and when cron last called |
| `rate_limits` | Hits per bucket and window |
| `settings`, `announcements`, `privacy_policy`, `backup_jobs` | Admin settings, announcements, the Privacy Policy texts, backups in progress |
| `api_tokens` | Players' API tokens, stored as hashes |
| `computer_players`, `computer_activity`, `computer_llm_calls`, `computer_chat` | Computer players (0.6.0): each player's personality, play hours and daily plan, what it did, every language-model call (kept 30 days) and its chat; the account is a `users` row with `computer` set |
| `ord_sides`, `ord_units`, `ord_turns`, `ord_orders`, `ord_side_orders`, `ord_results`, `ord_events`, `ord_reports`, `ord_control` | The Orders family's tables (0.7.0, made only when that family runs): sides, units (their places are in `map_occupants`), turns, the sealed orders, what each unit's order came to, the events and each side's report; `ord_control` is made but not used by the engine |
| `saga_characters`, `saga_stats`, `saga_budgets`, `saga_days`, `saga_inventory`, `saga_fights` | The Saga family's tables (0.8.0, made only when that family runs): characters with their place, health, gold and experience, their stat points, their budgets of actions, the game days each has been given, their items (worn or carried) and the fights being played |
| `tr_sectors`, `tr_ships`, `tr_explored` | The Traders family's tables (0.9.0, made only when that family runs): the zone of each sector of a round's universe, the ships (their sector, turns, turn multiplier, turns used and score) and the record of the sectors each ship has visited or seen |
| `modules`, `module_settings`, `module_preferences` | Installed modules, their settings and players' preferences |
| `module_state` | What a module on API 2 keeps for a player between moves, and the engine's count of its moves a day (0.4.0) |
| `schema_migrations` | Applied migration files and their checksums (made by the Migrator) |

Ruleset tables are prefixed with their ruleset's key
(`glassfalcon_eye_holders`, `sovereign_bonds`, `shires_action_queue`, ...).

## Turn models

The engine supports three, chosen by the ruleset. The pace (turns a day, cap, tick length) is always ruleset config.
The originals ran 5 to 20 turns a day and Promisance about 144, and the engine must not assume either.

1. **DailyTurns** (baronies, glassfalcon). Turns accrue on a schedule (rate and cap from config, banked to a cap). Spending a turn
   runs one `tick()` for that empire, then allows one action. Used by most classic web empire games.
2. **ContinuousWithActions** (sovereign). A scheduler task applies income, upkeep and feeding to every empire every 10
   minutes. Separate action turns (1 an hour, banked to 10) are spent on offensive actions. Buying and selling are free.
   Attacks travel: they resolve at an arrival time, and troops away leave home exposed. (From Amit Patel's own notes on
   how SRE should work online. SRE itself used about 5 daily turns, so this is a deliberate new design.)
3. **WorldCalendar** (shires). A shared in-game day passes every 2 real hours. Each empire gets exactly one action
   per in-game day, from a queue of up to 5 planned days; empires with nothing queued are auto-played (farm if food is
   short, otherwise mine). (TAL itself gave each player their own daily turns, one action per in-game day, and
   auto-played unused turns; the shared calendar is a deliberate new design.)

How the shared ticks run (decided 2026-12-10, built in phase 5): a scheduler task runs the ruleset's own `tick()` for
each empire that is due, in batches, with each empire in its own transaction and its row locked. Each empire records how
far it has got (`ticked_at` for the economy, `world_day` for the calendar), so a tick is never applied twice, and a
crash or a missed cron run is caught up on the next run. The formulas are written once, in the ruleset, rather than
again in SQL. Plain counters (turn and action-turn accrual) stay one set-based UPDATE.

- **DailyTurns** pace: `turns_per_day`, `max_turns`, `start_turns`, `protection_turns`, and an optional `clock`
  (0.4.0). With a `clock`, the turns arrive all at once each day at `refill_hour`. Setting `bank` to false loses what
  is left, setting `tick` to false runs the economy only in the nightly run, `unit` shows turns as minutes and
  `shows_from` sets a story time. A task `clock` replaces `turns` for it.
- **ContinuousWithActions** pace: `tick_minutes` (how often the economy ticks), `turn_minutes` (how much time one turn
  of the ruleset's numbers stands for, so each tick is `tick_minutes / turn_minutes` of a turn), `action_turns_per_day`,
  `max_action_turns`, `start_action_turns` and `protection_hours`. A missed run catches up at most 144 ticks per empire
  at a time.
- **WorldCalendar** pace: `day_minutes`, `actions_per_day`, `queue_days` (how far ahead a player may plan) and
  `protection_days`. Day 0 starts with the round. Each finished day runs one tick per action slot, with the planned
  action or the ruleset's `autoplay` choice. A plan for a day already applied moves to the next open day, and at most
  30 days per empire are caught up at a time. A plan may fill several slots in a row (an action, attack type or op with
  `days`, or a management step whose `management` cost is N), and it runs in its last slot. Building, training, deals
  and treaties can be planned like orders (`build:<building>`, `train:<unit>`, `deal`, `treaty:<type>`).
- **Travelling orders** (any model; the ruleset's `orders`, nothing to do with the Orders family's sealed orders): units leave home when the order is sent and are away until it
  arrives `travel_minutes` later, and a scheduler task resolves arrived orders, one transaction each. DailyTurns pays
  turns for an order, ContinuousWithActions pays action turns, and in WorldCalendar an order is a day's planned action
  that leaves at the end of that day. Phase 5 ships one effect, `explore` (claim land), and attacks plug in at phase 6.
- **Nightly run** (any model; a ruleset with `nightly.hour`): once a day at that UTC hour each empire resolves its
  queued night actions and runs the ruleset's `nightly()` step, and the player sees a report at the next visit.

## Shared systems

- **Protection:** new empires are untouchable for 20 turns or 3 days (configurable).
- **Land:** there are two ways in, chosen per ruleset. *Exploring* (shires, Promisance) adds acres for turns. A
  *shared land market* (baronies, sovereign, glassfalcon) is stocked at round start, refills through the day, gets
  dearer as an empire buys, caps purchases per turn, and always lets a newcomer buy a starter amount. Both live in the
  engine.
- **Combat:** battles run for several rounds, with the attacker's and defender's unit groups hitting each other through
  a ruleset-defined effectiveness matrix, and morale or approval multiplies strength. Attack types are ruleset
  handlers (standard, raid, guerrilla, nuclear, ...), each with its own strength, land-taken and retreat-loss
  settings. Rate limits are daily attack caps per empire and per target, and land gains shrink on repeats.
- **Covert ops and magic:** one engine system. The ruleset supplies an op list, and success comes from the ratio of
  agents (or mages) per acre on each side and the op's difficulty. A failure can lose agents and reveal the sender,
  and daily caps and repeat costs come from config.
- **As built in phase 6** (decided 2026-12-10): battles and ops use bounded dice, a roll within the ruleset's
  `combat.luck` range from an injectable random source, so tests are exact. A ruleset's battle settings are its
  `combat` section (rounds, luck, loss rate, attack turns, daily caps `max_attacks` and `max_hits`, `repeat_gain`,
  `min_score_ratio`, morale per unrest level) and each unit's `vs` matrix row. An attack type with `travel_minutes`
  is in flight until it arrives, with its units away, and otherwise it is fought at once with both empires locked.
  Phase 6 shipped four op effects (reveal, steal, destroy and modifier, which is a timed effect in `empire_effects`),
  and 0.2.0 added grant, dispel, meter and unrest. In DailyTurns the turns an attack, op or order costs run the
  economy tick like any spent turn. Special attack types (guerrilla, nuclear) are left to the rulesets that need them,
  as ConfigRuleset subclasses that override the battle hooks `attackPower()` and `battleOutcome()` (added in phase 8b).
  0.2.0 widened both, as `RulesetSchema::checkCombat` and the battle hooks in `RulesetInterface` show (attackPower,
  defencePower, battleMorale, fight, extraDefenders, battleOutcome).
- **Unrest:** a ruleset-defined ladder (popular support and morale, insurgency levels, approval) replaces Promisance's
  single health value, and unpaid upkeep or hunger moves an empire down it.
- **Diplomacy:** treaties between empires, not Promisance's clans. Treaty types come from the ruleset, each with a
  per-empire limit, an optional binding length, and effects (trade income, a share of an ally's army sent to defend,
  shared covert defence). A declaration of war can be required before attacking, and breaking a treaty posts news.
  Optional alliance groups sit on top (a chat for them is planned). Since 0.6.0 a ruleset may turn on **nations**
  (`diplomacy.nations`), where members elect their alliance's leader and the leaders set wars and treaties between
  whole alliances that bind every member. It may also turn on **group attacks** (`combat.group`), where allies pool
  their armies in one attack. Both work on one server only, and play between servers is later (see Inter-realm play
  below).
- **As built in phase 7, part 1** (decided 2026-12-10): two empires hold at most one treaty, pending or active, at a
  time. Each treaty type sets `limit`, `binding_hours` (hours rather than turns, so it reads the same in every turn
  model), `peace` (no attacks or hostile ops between the two, the default), `modifiers` for both while it lasts,
  `defend` (the share of the partner's army that fights beside a defender and shares its losses), `covert` (the
  share of the partner's agents that counts against hostile ops) and `aid`. With `diplomacy.require_war` an attack
  needs a war between the two, a war also lifts the score range, and signing a treaty ends it. Aid costs
  `diplomacy.aid_turns`, with a daily cap and a share of what the sender holds. Alliance groups (a name, a tag, a
  leader, invitations, `diplomacy.alliance_size`) rule out attacks and ops between members and are ranked by their
  members' total score. An alliance chat is not built yet (planned), and player messages are a core service. (0.6.0's
  `diplomacy.nations` lets the members elect the leader instead of the founder leading, and adds wars and treaties
  between alliances.)
- **Markets, as built in phase 7, part 2** (decided 2026-12-10): there are three ways to trade, costing no turns unless
  the ruleset's `management.trade` sets a cost (0.3.0). (0.3.0 also added a military market, a daily supply of units
  the round shares, `military.market`.)
  - The *world market* (the ruleset's `market`) buys and sells goods from a stock per round, refilled hourly. A unit
    costs `price` x (1 + `scarcity` x the share of `max_stock` missing) x (1 + `holdings` x the buyer's own amount
    over `max_stock`), priced at the middle of a purchase, so buying in one go costs about what buying one at a time
    would. `holdings` is sovereign's food rule. Selling pays `sell_share` of the scarcity price.
  - The *player market* (the ruleset's `trade`) holds listed goods away from the seller until sold, cancelled or
    expired (`listing_hours`); buyers take any part, and the seller pays a `fee`.
  - *Trade deals* offer goods for goods to one empire, held back until accepted, declined, withdrawn or expired
    (`deal_hours`).
- **Rounds:** the length comes from settings. A round ends by time, or from play (0.4.0: an action, a goal, a set day of
  the month, or few empires left), then the Hall of Fame (top empire, top alliance, ruleset honours) is filled and the
  game resets. A round may start with round modifiers, a goal or a season, and the public Round page lists its
  settings. Since 0.6.0 every round has a name (the admin's, or the next free one from the admin's list, the ruleset's
  `round.names` or a pattern) and a number. Since 0.7.0 a family may report a shared rank, and a round that ends with its leaders
  level and no declared winner is recorded as a shared first place. Since 0.8.0 the Hall of Fame closes a round's story with a line
  on how it ended (the end reason, who finished first and any goal), worded by the ruleset the round was played with.
- **As built in phase 8, part 1** (decided 2026-12-10): ending a round stores every empire's final place
  (`round_results`) and the Hall of Fame (`hall_of_fame`: top empires, top alliances, and the ruleset's `honours`),
  then deletes the round's empires, alliances and markets. The next round starts by hand, or on its own after a pause
  (`rounds` settings). The daily task gives the ruleset's `daily_prize`.
- **Admin panel:** rounds, server settings, bans, announcements, backups, modules, the Navigation and Privacy Policy
  pages (0.4.0) and the ruleset switch. 0.5.0 adds the player editor (one form per player, every change in the admin
  log), three admin roles a player can hold (moderator, gamemaster, admin, while the server password stays a full
  administrator), restoring a backup (a stepped job in maintenance mode), the game list's page, the map page and a
  Modules table that hides what does not fit the running game. 0.6.0 adds the Computer players page (and renaming
  rounds on the dashboard) and a switch for each player count on the Game list page. 0.7.0 adds the Game family card on the
  dashboard, and a family may add admin pages of its own (the Orders family's Turn page, which moves a turn's deadline).
- **API:** `/api/v1/...` for every action, with token auth and rate limits.
- **As built in phase 8, part 2** (decided 2026-12-10): the admin panel's settings page stores an allow-list of
  server settings in the database, bans carry a reason, and announcements can expire. Backups are written in the
  background by a scheduler task, a batch of rows per run, and listed only once finished. The API uses personal
  tokens (stored as hashes) with a per-token rate limit, and the family lists its actions
  (`FamilyGame::apiActions()`). See [API.md](API.md).
- **Defeat (0.4.0):** a ruleset's `defeat` section says when an empire falls (`dead` or `out`), whether it may start
  again or give up, and when an idle one goes. A fallen empire is out of every run, the rankings and target lists, and
  the round is told. See [ENGINE_PLAN.md](ENGINE_PLAN.md#part-2-defeat-death-and-starting-over-item-26).
- **Look (0.4.0):** the engine's own words for what a player rules and for its pages are language keys (`term.*`,
  `page.*`) that a ruleset renames. A ruleset also sets a page layout (width, columns, section order), colours and
  player-selectable themes and a top navigation, and it may ship a stylesheet. The admin edits the navigation and the
  Privacy Policy page.
- **Pictures and maps (0.5.0):** a ruleset may set an `images` section (a logo, a banner, a favicon and a picture for
  each race, unit, building, land type, op, attack type, resource and terrain, files in its `assets/`) and a `map`
  section (a grid, hex or graph map, generated or fixed, with rules for reach, travel time and fog). A module may ship
  pictures too, and the engine has a logo, a favicon and app icons of its own. The land and the acre are renamed
  through `term.land`, `term.acre` and `term.acres`, and a ruleset may leave engine columns out of the rankings
  (`rankings.hide`). A game can list itself on the public game list at games.dragonsys.org (off until the admin turns
  it on; [GAME_LIST.md](GAME_LIST.md)).
- **Computer players (0.6.0):** players the game plays itself, so a small game has rivals. The core runs them for any
  family, with accounts that cannot sign in, a schedule with a random daily rhythm, the admin's settings, and a worker
  that is the only thing to call the optional language-model driver. The empire family supplies a built-in strategy
  in four personalities and three difficulties, a ruleset tunes it with a `computer` section, and no computer move
  can end a round. Since 0.7.0 the Orders family has its own host and strategy too, which take a seat and write sealed orders
for every unit. See [CORE_SPEC.md](CORE_SPEC.md#computer-players) and [ORDERS_PLAN.md](ORDERS_PLAN.md#computer-players).
- **Paths (0.6.0):** a ruleset's `paths` section moves the game's own pages (`/empire`, `/messages`) to addresses of its
  own, and the old addresses redirect.
- **Inter-realm play (later):** realms exchange signed JSON messages over HTTPS through a queue table, replacing the
  doors' inter-BBS packets. The `attacks` and `news` tables should be designed so a remote empire can be a participant.

## Ruleset: baronies (Ashen Baronies)

Post-apocalyptic baronies. Turn model: DailyTurns (40 a day, cap 100).

- **Land:** farmland (food), mines (gold), towns (population, taxes), barracks (troops), labs (tech bonus),
  fortified zones (defence).
- **Units:** infantry, armour, aircraft, missiles, with a rock-paper-scissors matrix.
- **Attacks:** standard (takes land), raid (takes resources), guerrilla (damage scales with the target's army, so small
  players can hurt big ones), nuclear (destroys land and population; sanctions the attacker).
- **Espionage:** scout, sabotage morale, poison food, steal gold.
- **Tick:** income, food, upkeep, population growth; if anything goes out of balance, popular support or military
  morale drops.
- **Rounds:** 4-8 weeks.

## Ruleset: glassfalcon (The Glass Falcon)

Fantasy counties. Turn model: DailyTurns (30 a day, cap 90). The deepest ruleset and my top pick.

- **Races** (first draft; replace with values read from the Falcon's Eye Remake source and Kenny Root's GAME.DAT notes
  where better):

  | Race | Strength | Weakness |
  |------|----------|----------|
  | Humans | +10% gold | none |
  | Elves | +20% spell power | -10% food |
  | Dwarves | +25% mining, +10% defence | -20% spell power |
  | Orcs | +20% attack | -15% approval |
  | Halflings | +20% food, +10% population | -15% attack |
  | Gnomes | +20% build speed | -10% army size |

- **Workers:** population assigned to jobs (farmers, miners, smiths, builders, scholars, soldiers, spies); the job mix
  drives the tick.
- **Buildings:** farms, mines, smithies, towers (mana, spell resistance), temples (approval), barracks, walls, markets.
- **Spells:** self (harvest, fortify, inspire), hostile (blight, plague, firestorm, confusion), scrying. Mana from
  scholars and towers.
- **Approval:** taxes, food, temples and wins raise it; losses, hunger and holding the Eye lower it; low approval cuts
  output and can cause revolts.
- **The Eye:** at the daily reset the top score holds the Eye for 24 hours, which gives +15% production and attack and
  -10% approval a day held. The holder shows on the front page, and the Hall of Fame records most days held. Whether
  to cap consecutive days is still an open question.
- **Rounds:** 6 weeks.

## Ruleset: sovereign (Sovereign Stars)

Space empires. Turn model: ContinuousWithActions. Numbers are Amit Patel's published SRE design notes, as a starting
balance.

- **Planet types** (the "land"): Ore (credits), Tourism (credits; hurt by attacks), Petroleum (credits; price falls as
  more exist, about 1 per 10 planets matches Ore), Food (46-54 megatons a turn), Population/Urban (births),
  Education (immigration), Supply (soldiers each turn), Research (production boosts), Government and Anti-pollution
  (stability).
- **Production smoothing:** each planet type has long-term and short-term output; each tick the short-term value moves
  about 10% toward the long-term one. Research boosts change only the short-term value.
- **Units and upkeep:** soldiers 5 credits and 1 megaton food per 33; fighters 8; defence stations 8; heavy cruisers
  12. Planets about 980 credits each, rising slowly with size.
- **Economy mode:** non-inflationary (flat purchase prices, upkeep rises with net worth).
- **Food market:** price from market supply plus the buyer's own holdings (stops buy-and-resell cycling).
- **Attacks:** conventional (scales with your army), guerrilla (scales with theirs), nuclear and chemical (anger the
  Galactic Coordinator, who cuts your funds), covert. Attacks travel and resolve on arrival.
- **Covert ops:** spy, poison food, take hostages. **Galactic Bonds** hide money from attackers.
- **Side systems:** daily lottery (jackpot grows by less than each ticket), Solar Bank (loan rate rises with demand),
  NPC pirates that raid and can be attacked.
- **Input:** number fields accept "3K" for 3,000.

## Ruleset: shires (Shires of Arcady)

Medieval counties. Turn model: WorldCalendar (1 in-game day per 2 real hours; 30-day months; a season of 12 months is
about 30 real days).

- **One action per day:** farm, mine (gems), build (one project), train, rally (morale +5%), trade (one order), spy,
  envoy (treaty), war (resolves 2 days later; army away meanwhile).
- **Food:** each day population changes, income shifts and people eat; without food the county declines.
- **Morale:** +1% a day up to 100%, +5% with Rally; multiplies battle strength.
- **Income ramp:** newcomers are less productive; income flat early, rising once population settles.
- **Buildings:** farm, mine, barracks, market, keep, temple, walls.
- **Growth:** land from war, settling frontier land, and treaties.
- **Seasons:** end after 12 in-game months; largest county and strongest alliance to the Hall of Fame.

## Ruleset: cornerkings (Corner Kings)

Optional fifth ruleset. A remake of PimpWars (Paul J. Martino / Ahpah Software, 1990; PimpWars II 1994; later versions
maintained by James Coyle of Mystic BBS), a small daily business war. It is not an empire game, but it fits the
engine's daily budget, accounts, news, scheduler and admin, so it can ship as a light fifth ruleset. The mechanics
and numbers below come from studying and playing the original v1.52 door; the notes stay out of the repo.

**Re-theme.** The original's subject matter isn't suitable for a public site. Keep the mechanics and set the game among
rival **street-food vendors** in one city. All names and wording are new:

| Original | Corner Kings |
|----------|--------------|
| A pimp and his workers (max 20) | A vendor and cooks (max 20) |
| A brothel at <street> & Main | A food stand at <street> & Main (streets 1-99) |
| A clothing shop with 10 items; the best piece decides who will work for you | Same idea: 10 style items |
| Condoms, $10 each | Health permits, $10 each; a cook holding any is safe from the inspector |
| An agent who puts a rival's worker out of service | A bribed health inspector who closes a rival's cook for good |
| A police tip: the rival is fined, or it's taken as a hoax | Same |
| Steal money (and maybe get robbed back), or steal workers | Steal cash, or poach a rival's cook |
| Firebomb a rival's place: they move, and business is poor for days | Sabotage a stand: the rival moves; it can fizzle, or backfire and ruin one of your own style items |
| A casino with six games | Same six games (blackjack, dice blackjack, craps, roulette, slots, a push-your-luck dice duel); cash only |
| A famous restaurant and its signature meal, the win condition | The same goal at a diner with a new name |

**The day is a clock.** Each vendor's day runs on an evening clock, from about 1 PM to about 10 PM, and every action
spends minutes of it. Looking at a screen or walking costs 5, a casino game 5, buying permits 25, a theft 35, a police
tip 40, asking a cook to join 40-50, sabotage 65 and setting up a stand 80. At nightfall the vendor is done until
tomorrow. In engine terms this is DailyTurns with minutes as the turns, about 540 a day, with per-action costs in
config (some as ranges). Since 0.4.0 the engine's daily clock does this, with `pace.clock` set to `unit: minutes`,
nothing banked and a story time from 1 PM.

**Starting state.** A vendor starts with $1,000 and the first style item, with no stand and no cooks, standing at 1st &
Main.

**Prices.**
- A stand at street *n* costs **75 × n²** ($75 at 1st, $7,500 at 10th, $735,075 at 99th). Setting up a new one
  sells the old one back.
- Style items are bought strictly in order; item *n* costs **5,000 × n²** ($5,000 up to $500,000).
- Permits cost $10, at most cash / 10 at a time, and are never used up.

**Daily loop.**
1. Hire cooks at the diner (a stand is needed first). Each try takes time. A cook refuses if your style and your
   corner are too poor, and nobody joins after your 4th hire of the day.
2. Each cook arrives with her own asking rate (about $320-430 an hour, drifting day to day) and hours (9 or 10); the
   vendor sets neither.
3. Overnight the stand runs. Each cook earns her hours × an actual rate that lands below her asking rate (35-90% in
   the original), plus about $800-950 of odd-job money.
4. The morning report lists the night's profit per cook and every inspector closure, theft and fine. Failed
   inspector visits aren't reported.

The rankings show "daily profit" (cash plus asking rate × hours over all cooks) and the number of cooks.

**Rivals.** Every attack targets one vendor:
- Theft: find some cash, find nothing, get noticed and run, or get caught and lose all your own cash. The victim
  learns who tried.
- Poaching a cook needs a stand of your own; she may refuse.
- The inspector asks a random small bribe. You pick the rival and one cook; overnight that cook is closed for good,
  unless she holds a permit.
- Police tip: a fine, or a hoax.
- Sabotage is free but slow.
- Looking up a rival shows all their figures, cash included, and tells them.

**Casino.** The largest bet is cash / 40, and the casino closes for you when you're broke.

**Winning.** Hold about $5,000,000 in cash, own the top style item, have **no cooks working for you** (the owner won't
sell to someone still running a stand), and eat at the diner. The owner then sells to you, everyone is told, and the
round ends (`ActionResult::endRound()`). The round also resets on a set day each month (`round.ends_on_day`).

**Engine fit.** It uses DailyTurns (minutes as turns) and these parts of the core: `users`, `news`, the scheduler and
admin. It adds its own tables (`corner_cooks`, `corner_stands`, `corner_items` and `corner_casino_log`) and needs no
units, land, treaties or combat formulas. It can be built after the four main rulesets, or first as a small test of the
engine.

## Ruleset: seventh (Seventh Day)

Optional. Remakes On The Seventh Day (Randy Schad / ArenaSoft, 1992, QuickBASIC): every player is a god competing for
followers on an Earth built as the gods' battlefield. The last god with followers wins. All names, miracle texts and
wording are new; only the mechanics carry over.

Turn model: DailyTurns, 10 actions a day (config). View, messages and quit are free.

| Original | Engine part |
|----------|-------------|
| Followers | the population resource; score = followers |
| Energy (max 100) | a capped resource; Let Time Pass refills 25 |
| Respect | a resource, gained when a weaker god shows you respect |
| Follower name (up to 30 characters) | a sign-up choice |
| Declare Ally / Work with Ally | treaty `ally` (one at a time); action `work_with_ally`: both gain followers x 3%, once a day per pair |
| Declare Enemy | treaty `enemy`, announced in the news; needed before any miracle at that god |
| 25 miracles | ops in 25 tiers, learned in order; energy cost 5 + 2 x tier; power tier x sqrt(followers) x 0.8-1.2; the target loses that many followers and the caster converts a share (more at higher tiers) |
| Devise New Miracle | action: learn the next tier if followers >= 100 x tier^2; if followers are under 50% of your peak, forget your top tier instead |
| Let Time Pass | action: followers + 2-4% + 10, energy + 25 |
| Show Respect | action toward a stronger god who isn't your enemy: they gain respect, you gain followers x 2% and a day's protection from their miracles |
| Banish | attack type: target must have under 100 followers; success scales with your strength against theirs; the target drops to 0 and you convert 25-50% |
| Kill | attack type on a god with 0 followers: success removes them; failure banishes you |
| No land, buildings or units | empty config sections |

**Round end.** When two gods remain, a three-day Final Battle runs (a round hook): each day both sides lose followers
weighted by followers, respect and best miracle; the winner takes the Hall of Fame. Late joiners start with 100
followers; joining closes when fewer than five gods remain. The engine has the hooks since 0.4.0: `round.end.remaining`
with `fewRemain()`, `round.join.late` with `lateStart()`, `round.join.close_below` and `ActionResult::endRound()`.

**Engine needs.** The engine has to offer resource caps, ops with unlock tiers, attack types that use no units (the
ruleset supplies the strength), and a round-end hook that can trigger on "N players left". All of these are in the
engine as of 0.4.0. The ruleset's own tables are `seventh_miracles_known` and `seventh_peaks` (or columns on a ruleset
state table). All formulas are new, since the original's are undocumented, so they need a bot-round balance pass.

A live, match-based version ("Pantheon Wars", with ticks, queued actions and chat) is out of scope here, and it would
use ContinuousWithActions later.

## QM Promisance as a reference

QM Promisance 4.81 (2014, GPL v2 or later, PHP, MySQL) is a web descendant of Earth: 2025, which grew out of BRE. Its
model (turns, land types, units, clans, market, attacks) is close to the `baronies` ruleset, so it is the main
**reference**, not starting code ([CLEAN_ROOM.md](CLEAN_ROOM.md), decided 2026-12-10).

1. The original stays outside this repository's folder, as a read-only reference.
2. `docs/PROMISANCE_NOTES.md` describes its behaviour in prose (tables, turn processing, formulas, what to keep), and
   that spec is what build work reads.
3. No Promisance code, text or structure is carried over, and formulas are re-derived from the notes and rebalanced.

## Build phases

Engine first, then the games as add-ons. The engine is finished, tested and released before any real ruleset is
built, so no game's quirks leak into it. Each phase ends with passing tests and, from phase 4 on, a playable state.

1. **Skeleton.** Repo layout, router, config, database layer, migrations runner, sessions, CSRF, web installer,
   scheduler (`bin/scheduler.php`, or `/webcron.php?key=`), admin login.
2. **Study.** `docs/PROMISANCE_NOTES.md`, plus private notes on the original games' manuals (kept out of the repo).
3. **Engine contract.** `RulesetInterface` and the config schema, drafted against all four games at once, and a small
   `test` ruleset (config only, made-up numbers) that every engine test runs on.
4. **Engine core.** Users, rounds, empires, land (exploring and the shared land market), units, buildings, the tick
   hooks, protection, news, the DailyTurns model. Playable solo with the `test` ruleset.
   **4b. Core separation.** Decided 2026-12-10, see [Game families](#game-families). It is small and comes before
   phase 5.
   **4c. Clean-room audit and relicense.** Decided 2026-12-10, see [CLEAN_ROOM.md](CLEAN_ROOM.md). It rewrites the core
   files modelled on bnt-enhanced and anything that follows Promisance closely, records the audit, and then switches
   the license to CC BY-NC-SA 4.0 or later. It can be done together with 4b.
5. **Other turn models.** ContinuousWithActions (scheduled economy ticks, action turns, attacks in flight) and
   WorldCalendar (shared day, action queue, auto-play), both tested with the `test` ruleset.
6. **Combat, covert ops and magic.** Attack-type handlers, the matrix, rate limits; the op system.
7. **Diplomacy and markets.** Treaties and war declarations, ally aid; player market, food market, trade deals;
   messages.
8. **Rounds and admin.** End, archive, Hall of Fame, daily prize hook, reset; admin panel; JSON API; the module system
   ([Modules](#modules)).
   **8b. Engine release 0.1.0.** Decided 2026-12-11, see [Engine releases and add-ons](#engine-releases-and-add-ons):
   web pages for every engine feature (attacks, covert ops and spells, diplomacy, alliances, messages, markets and
   trade deals), rulesets as add-on packages found by the installer, the `hearthvale` ruleset, switching rulesets from the
   admin panel, and then a review of every doc and the release. The engine is complete here.
   **8c. Engine releases 0.2.0 to 0.5.0.** The engine features the game rulesets need, taken from the add-ons' list,
   in four themed releases (see [ENGINE_PLAN.md](ENGINE_PLAN.md)). They run alongside phases 9-12. 0.2.0 and 0.3.0 are
   released, 0.4.0 followed on 2026-12-16 and 0.5.0 on 2026-12-20. 0.6.0 (computer players, nations, group attacks,
   round names and paths, 2026-12-21), 0.7.0 (the Orders family, 2026-12-29) and 0.8.0 (the Saga base, 2026-12-31) came from the
   engine's own issue list and the family plans. The milestones filed after them are 0.9.0 Traders, 0.10.0 Saga parity,
   0.11.0 Manager and 1.0.0, so Traders starts with 0.9.0 and the rest of Saga with 0.10.0 (see
   [ENGINE_PLAN.md](ENGINE_PLAN.md#later)).
9. **`baronies` ruleset.** Config, lang, views; first closed test round. From here on each ruleset is built and
   released as an add-on in the add-ons repository.
10. **`glassfalcon` ruleset.** Races, workers, buildings, spells, approval, the Eye.
11. **`sovereign` ruleset.** Planet economy, bonds, bank, lottery, pirates.
12. **`shires` ruleset.** Calendar config, actions, auto-play rules.
13. **Inter-realm play and several realms on one server.** A feature upgrade of the engine.

The Orders, Saga and Traders engines have their own plans and phases ([ORDERS_PLAN.md](ORDERS_PLAN.md),
[SAGA_PLAN.md](SAGA_PLAN.md), [TRADERS_PLAN.md](TRADERS_PLAN.md)). Each can start once phase 4b is done, and runs alongside
phases 5-13 or after them. Orders was built first and shipped in 0.7.0, and Saga's base (phases 1 to 3) followed in 0.8.0. The rest are filed as milestones:
Traders in 0.9.0, Saga parity in 0.10.0 and Manager in 0.11.0.

Phases 9-12 could run in any order once the engine was released. The six empire rulesets now exist in the add-ons repository,
each tagged 0.1.0 there; the ruleset sections above are their original designs.

## Testing

- Unit tests for every formula against known inputs (later: against values from the originals and Patel's notes).
- Turn tests: a tick applies once, inside a transaction, and survives a crash halfway (rollback).
- Combat simulations (planned, with the first real ruleset): 10,000 random battles per matrix to check no unit
  type dominates.
- Calendar tests: missed days auto-play, and a plan for a day already applied moves to the next open day (done in
  phase 5, on copies of the `test` ruleset; the `shires` ruleset's own numbers come with it).
- Bot rounds: computer players (0.6.0 for the empire family, 0.7.0 for Orders) can play rounds on their own, and the Orders tests run
  four computers through six settled turns of Reedmere. Planned, with the first real ruleset of each family: a seeded script that
  plays 50 empires for a simulated month, to catch runaway economies.

## Open questions

Decided 2026-12-10: treaties replace Promisance's clans, the engine is built first, the shared land market is an
engine feature, and each ruleset sets its own pace.

- Nuclear attacks in `baronies` at all, or a late-round unlock?
- `sovereign`: continuous economy (Patel's online design) or the original's daily turns?
- `shires`: shared 2-hour world day, or the original's per-player daily turns with one action each?
- `glassfalcon`: cap how many days in a row one player can hold the Eye? (The original made the holder's score decay
  faster instead.)
- Order of the four rulesets once the engine is released.
- `seventh` (Seventh Day): build it, and when? It is small and tests rulesets without land or units.
- `cornerkings` (Corner Kings): build it at all, and when: after the four main rulesets, or first as a small engine test?
- Missing numbers (prices, yields, starting values): the original manuals don't give them. Record them by playing
  the originals, take Promisance's, or balance our own.

## References

Design docs: one per game plus an overview of all four (private).

Code and rules sources:

- QM Promisance: https://sourceforge.net/projects/qmpromisance/ (home page http://www.qmtpro.com/)
- Solar Imperium (SRE port, PHP/Java, GPL v2): https://sourceforge.net/projects/solar/
- Falcon's Eye Remake (Java, GPL v2): https://sourceforge.net/projects/fe2/ (https://fe2.sourceforge.io)
- Kenny Root's Falcon's Eye notes: http://the-b.org/Falcon%27s_Eye
- Amit Patel's SRE design notes: http://www-cs-students.stanford.edu/~amitp/Articles/SRE-Design.html
- SRE documentation: http://www-cs-students.stanford.edu/~amitp/Articles/SRE-Documentation.html
- NeoPromisance (TypeScript port, UI reference): https://github.com/blake365/typescript_promisance
- Earth Empires (live reference game): https://www.earthempires.com
- bnt-enhanced (my other game; reference only, AGPL): https://github.com/Dragonsys/bnt-enhanced
- Break Into Chat wiki pages for each original game: https://breakintochat.com/wiki/
