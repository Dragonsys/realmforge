# Development

How the code is laid out, how to add to it, and how to test it. Plain PHP 8.4+ and MySQL/MariaDB: no framework, no
Composer, no third-party packages. The design and the build order are in [REALMFORGE_PLAN.md](REALMFORGE_PLAN.md).

- [Directory structure](#directory-structure)
- [How a request is handled](#how-a-request-is-handled)
- [Rules for the code](#rules-for-the-code)
- [Database changes](#database-changes)
- [Timed tasks](#timed-tasks)
- [The engine core](#the-engine-core)
- [Writing a ruleset](#writing-a-ruleset)
- [Tests](#tests)
- [Continuous integration](#continuous-integration)
- [Branches and versions](#branches-and-versions)

## Directory structure

```
realmforge/
├── .github/workflows/check.yml   # CI: syntax, static analysis, tests, SonarQube Cloud scan
├── .htaccess              # serves public/ when the project folder is the web root (Synology Web Station)
├── bin/scheduler.php      # runs the timed tasks from cron
├── bin/computer_players.php  # the computer players' language-model worker (optional), from cron
├── config/
│   ├── config.php         # every server setting and its default (plain array)
│   ├── families.php       # the engine families this checkout ships (empire, orders, saga, traders)
│   ├── features.php       # the shared features and the families that may use them
│   └── local.php          # this server's settings, written by the installer; not in git
├── database/migrations/
│   ├── core/              # every family's tables, applied first: scheduler, rate limits, players, rounds, news,
│   │                      #   messages, admin settings, modules and their state, player settings, API keys and
│   │                      #   idempotency, the Privacy Policy, the maps, the player editor's admin log and locks, admin roles,
│   │                      #   computer players and the language-model driver's calls, message thread ids, the Hearthvale
│   │                      #   key, and ranks that two subjects may share
│   ├── empire/            # the empire family's tables: empires and what they own, and everything they do to each
│   │                      #   other (combat, ops, diplomacy, markets, raiders, the daily clock, defeat, nations, group attacks)
│   ├── orders/            # the Orders family's tables (`ord_`): sides, units, turns, sealed orders, results, events and reports
│   ├── saga/              # the Saga family's tables (`saga_`): characters with their stats and budgets, the notes of each new
│   │                      #   day, what a character owns and wears, and the log of its fights
│   ├── traders/           # the Traders family's tables (`tr_`): the sectors of a round's universe and their zones, the ships and
│   │                      #   each ship's explored-sector record
│   └── shared/            # the shared features' tables: round pools, the bank, daily titles, offers, events
├── docs/                  # plans, clean-room policy and audit, core spec, Promisance study notes, install,
│                          #   development, ruleset, module and API guides, changelog
├── lang/
│   ├── engine/en.php      # the engine's player-facing text: turn reports, news, refusals, names, the Round page
│   └── family/            # a family's term fallbacks (orders.php: term.empire reads as term.side), see RULESETS.md
├── resources/
│   └── prompts/computer/  # the language-model driver's instruction files (rules, persona, data rule, output, chat), plain
│                          #   text, with the Orders family's own rules and persona in orders/
├── modules/               # one folder per module: module.json, its class, migrations/, views/ (MODULES.md)
├── rulesets/              # ruleset packages (ruleset.json, config.php, lang/, assets/, src/, views/, migrations/);
│                          #   hearthvale, reedmere, brackenmoor and emberwake ship with the engine, the game rulesets come from the add-ons repository
├── public/                # the web root: index.php, router.php (built-in server), setup/ (installer), assets/, favicon.ico, site.webmanifest
├── scripts/               # migrate.php, set_admin_password.php
├── src/
│   ├── autoload.php       # PSR-4 autoloader for the RealmForge\ namespace
│   ├── helpers.php        # e(), the HTML escape every view uses, asset(), a public file's URL with its version
│   ├── Version.php        # the engine's version (-dev until released)
│   ├── Core/              # shared by every family, and names none of them: App (request wiring), Config,
│   │                      #   Database, Router, Session, Csrf, View, Scheduler, GameSchedule (the task list),
│   │                      #   RateLimiter, AdminAuth and AdminRoles (the admin's two ways in and the three roles), PlayerAuth, Lang, Rulesets, GameFamily and GameFamilies,
│   │                      #   FamilyGame, PlayerEditor, Players, PlayerAdmin and AdminLog (the admin's player editor), RoundService, NewsService, Clock, GameError, Hooks, Modules, ModuleList (the admin table),
│   │                      #   Module, ModuleContext, ModuleRoutes, ModuleHost, Play, ModuleLimits, ModuleState, EngineRange (the
│   │                      #   `engine` range a ruleset or module names), FamilyAdminPages and AdminWeb (a family's own admin pages),
│   │                      #   EmpireChange and EmpireChangeSet (the module API 2 contracts), ModuleError, Random
│   │                      #   and SystemRandom, Messages, Settings, RulesetSwitch, Announcements, PrivacyPolicy,
│   │                      #   RoundNames (names for rounds), GamePaths (the web paths a ruleset renames), Navigation and NavigationSettings (the top bar), GameListSettings, GameListing and GameListRegistrar with its ListTransport classes and ListReply (the game list), Sections (page sections, layout),
│   │                      #   AssetFiles and RulesetAssets (a package's files), Images (the ruleset's pictures,
│   │                      #   `$img` in the views), ModuleImages (a module's, `$modImg`), Themes (colours and
│   │                      #   themes), GameMap, MapSpec, MapGenerator, MapTopology, MapStore, MapHooks, MapReader
│   │                      #   and MapDrawing (the map), BackupService, and the restore of a backup (RestoreService, RestoreJob,
│   │                      #   DumpReader and BackupInspector, DumpError and RestoreError, SessionEpoch),
│   │                      #   ApiTokens, ApiIdempotency, OnceForms, PlayerSettings, Field (typed form values),
│   │                      #   LocalConfig (config/local.php), RoundHooks, Web (what a family's pages get), the pieces two families share
│   │                      #   (SharedRanks, ClosedModuleHost, FamilyGameBasics, FamilyGameServices, FamilyGameLook, DelegatesRoundHooks, NoRoundExtras, ApiParams), and the computer players'
│   │                      #   framework (ComputerPlayers, ComputerSettings, ComputerSchedule, ComputerNames, ComputerStrategy,
│   │                      #   ComputerContext, ComputerMove, ComputerHost) and its optional language-model driver (ComputerLlm, ComputerLlmSettings,
│   │                      #   ComputerLlmLog, ComputerChat, LlmStrategy, LlmTools, LlmText, LlmPrompts, LlmTransport and CurlLlmTransport, LlmAnswer)
│   ├── Controllers/       # web pages: Home (front page, rankings, news, round settings), Player (accounts),
│   │                      #   Game (the empire), EmpirePages (war, day plans, diplomacy, market, messages,
│   │                      #   actions), Admin, AdminTools and AdminPlayer, Api, Cron, GameList, Modules, Navigation, Preferences, Restore,
│   │                      #   Privacy, Ruleset, RulesetAssets, ModuleAssets, Map, AdminMap, AdminComputer, Setup, Theme, Token; the Orders
│   │                      #   family's OrdersPages, ReportsPages and AdminTurn; the Saga family's SagaPages and SagaFightPages; AdminPage (the admin pages'
│   │                      #   base), FormActions (a page's form run as the API runs its action) and ApiAnswer (an API answer with its own status)
│   ├── Services/          # Migrator
│   ├── Engine/            # the empire family, ruleset-agnostic: EmpireFamily, Game (wires the services), the
│   │                      #   tick types, EmpireStore, EmpireService, MilitaryService, LandService, TurnService,
│   │                      #   Protection, EmpireEditor and EditorContext (the admin's player editor), Battle, CombatService, OpService, ActionService, NightlyService,
│   │                      #   WorldService, EmpireMap (the map's empire side), EmpirePaths (the routes a ruleset may rename) and the rest in the table below
│   ├── Orders/            # the Orders family (sealed orders settled together), ruleset-agnostic: OrdersFamily, Game (wires the
│   │                      #   services), SideStore, SideService and UnitService (sides and their units), OrderBook (the sealed
│   │                      #   orders), TurnService, TurnClock and Settlement (the turns and what settling one does), the Resolver
│   │                      #   with its steps (OrderNormaliser, SupportMap, MoveSolver, Dislodgement), ReportBuilder and ReportService
│   │                      #   (the turn reports), Vision (the fog), PlaceOwners (who holds a place), OrdersApi and OrdersPaths, the
│   │                      #   computer players' Computer/ (OrdersStrategy, OrdersHost, OrdersPlan, LastCall) and Rulesets/ (OrdersRulesetInterface,
│   │                      #   ConfigOrdersRuleset, OrdersRulesetSchema)
│   ├── Saga/              # the Saga family (character RPGs), ruleset-agnostic: SagaFamily, Game (wires the services), CharacterStore,
│   │                      #   CharacterService, PlaceService, EconomyService, InventoryService, FightService, DuelService and DayService (see the table
│   │                      #   below), CharacterTurn, DayClock, Overview, PlaceOffers, FightStory, SagaApi, RoundRules,
│   │                      #   the plain values the hooks pass (CharacterState, StoredCharacter, Combatant, CombatState, CombatAction,
│   │                      #   CombatResult, RoundResult, DayContext, DayReport, RoundOutcome) and Rulesets/ (SagaRulesetInterface, ConfigSagaRuleset,
│   │                      #   SagaRulesetSchema)
│   ├── Shared/            # shared features, written once against family-neutral contracts (Contracts/):
│   │                      #   Feature and Features (config/features.php), Pools, Bank, Titles, Offers (with Grant)
│   │                      #   and Events, and the contracts in Contracts/ (Owner, Purse, Wallet, Roster, Ranked,
│   │                      #   Boons, Strike); each family gives adapters (Engine/Adapters/)
│   ├── Rulesets/          # RulesetInterface, RulesetSchema, ConfigRuleset, TurnModel, RulesetPages,
│   │                      #   RulesetTasks, RoundModifiers, RoundGoals, RoundSeasons, InvalidRulesetException,
│   │                      #   InvalidRoundModifiers, InvalidRoundSeason (the empire family's; the Orders family's are in
│   │                      #   Orders/Rulesets/); a ruleset's own classes and views live in its package
│   └── Views/             # PHP templates; player pages wrap each section in $ui->open('<key>')
│                          #   and print them with $ui->place('<page>'); the keys are Sections::KEYS
├── tests/
│   ├── run.php            # the test runner
│   ├── php/               # *Test.php, TestCase, DbTestCase, HttpServer
│   ├── modules/           # the small modules (bettor, watcher, footera, footerb) that the module tests use as fixtures
│   └── rulesets/          # test.php, the made-up ruleset every engine test runs on, bare.php (no
│                          #   land, units or buildings), clock.php (a daily clock), orders.php (`orderstest`, the Orders
│                          #   family's) and saga.php (`sagatest`, the Saga family's); never offered by the installer
├── phpstan.neon.dist      # PHPStan settings (level 5)
└── sonar-project.properties   # SonarQube Cloud settings
```

RealmForge is a clean-room rewrite: read [CLEAN_ROOM.md](CLEAN_ROOM.md) before writing code. Reference copies of the
originals (QM Promisance 4.81 and the rest) live **outside** this folder, for example in `../realmforge-reference/`.
They are opened only to write prose specs such as [PROMISANCE_NOTES.md](PROMISANCE_NOTES.md); code is written from the
specs and the plans, never with an original open. The core's own behaviour is written down in
[CORE_SPEC.md](CORE_SPEC.md), and [CLEAN_ROOM_AUDIT.md](CLEAN_ROOM_AUDIT.md) records the phase 4c audit.

## How a request is handled

`public/index.php` loads the settings (`Config::load()`), sets the timezone and hands the request to `Core\App`,
which:

1. while a restore of a backup runs (`restore-job.json` in the backups folder), answers only the restore's progress page
   for the admin and the cron URL, which advances it, and every other page says 503 "being updated"
   (`App::whileRestoring()`);
2. sends a server with no database settings, or an empty database, to the installer at `/setup/`;
3. lays the settings stored from the admin panel over the config;
4. while migrations are waiting (the code is newer than the database), answers only the admin sign-in, dashboard and
   apply-migrations; every other page, the API and `/webcron.php` say 503 "being updated" (`App::whileMigrating()`);
5. starts the game and boots the modules;
6. answers `/webcron.php` (or `/cron`);
7. runs due timed tasks after the page is sent, if page loads are allowed to;
8. answers the JSON API under `/api/`, with no session;
9. answers the game list's listing, `/.well-known/game-listing.json`, with no session (404 unless the admin listed the game);
10. builds the controllers, registers the routes and dispatches, with every POST passing through `OnceForms`.

The server's ruleset names its **engine family** (`family` in its manifest, `ruleset.json`; `empire`, the default,
`orders` or `saga`). `config/families.php` maps each family to a `Core\GameFamily` class. The family builds the running game
(`Core\FamilyGame`), which adds its own timed tasks and pages; the core pages (front page, rankings, news, round
settings, accounts, admin) reach the game only through that interface. `src/Core` never names a family's code, and
`tests/php/CoreSeparationTest.php` fails if it does.

Controllers check input, call a service and render a view. Game rules live in services, so the web pages, the
JSON API and the scheduler share them. The empire page's found, start again, give up, turns, build, train, release,
land and tax forms, and the Offers page's accept and decline, have their own routes; the other game pages' forms post
to `/empire/act/{action}`, which runs the JSON API's action of that name (`Game::apiActions()`) with the form's
fields as its parameters. That way a new API action gets a form without a new controller method.

## Rules for the code

- `declare(strict_types=1)` in every PHP file; typed properties, parameters and returns.
- **Rules are data:** formulas, unit stats, land types, spells and prices go in the ruleset's config file
  (`rulesets/<key>/config.php`), never in services.
- **One transaction per action:** wrap every turn, tick or action in `$db->transaction(fn(Database $db) => ...)`. It
  commits when the callback returns and rolls back when it throws, and a nested call joins the outer transaction.
- **SQL:** MySQL/MariaDB only, through `Database::query()` and friends with bound parameters: no `ILIKE`,
  `RETURNING`, `::casts` or `ON CONFLICT`; use `INSERT ... ON DUPLICATE KEY UPDATE` and `LAST_INSERT_ID()`.
- **Views:** escape every printed value with `e()`. The pages send a strict Content-Security-Policy, so no inline
  `<script>` or `style=""`: put styles in `public/assets/css/` and scripts in `public/assets/js/`.
  A page's sections are wrapped in `$ui->open('<page>.<section>')` ... `$ui->close()` and printed with
  `$ui->place('<page>')`, so a ruleset's `layout` can arrange them: add a new key to `Sections::KEYS` (`SectionsTest`
  compares the list with the views), and never write `data-section` or `<section>` for a page section by hand. A
  ruleset's own stylesheet lives in its package (`assets/style.css`).
- **Forms:** every POST form carries `$csrf->field()`, and every POST handler checks `$csrf->validRequest()`. The
  field's one-time token makes a form run once however often it is sent (`Core\OnceForms`); a handler that acts
  should end in a redirect, so a repeat can be sent to the same result.
- **No original IP:** no names, text, art or data from the original door games; all wording is new.
- **Clean room:** no code, text or data from QM Promisance, BlackNova Traders, bnt-enhanced, LotGD or any original
  game, not even translated or rewritten line by line ([CLEAN_ROOM.md](CLEAN_ROOM.md)).

## Database changes

Add a new file; never edit one that has been released (servers record each file's checksum, and Admin flags a file
that changed after it was applied).

- Tables every family uses go in `database/migrations/core/NNNN_what.sql`, a shared feature's tables (made for every
  family) in `database/migrations/shared/NNNN_<feature>.sql`, and a family's tables in
  `database/migrations/<family>/NNNN_what.sql` (`empire/`, `orders/`, `saga/`, `traders/`). Ruleset tables come with the ruleset's package
  (`rulesets/<key>/migrations/NNNN_what.sql`), with table names prefixed by its key (`glassfalcon_eye_holders`). The
  Migrator applies core, then shared, then the family, then the ruleset.
- The first comment line is the summary Admin shows.
- End each statement with `;` at the end of a line. MySQL commits DDL at once, so a migration cannot roll back as a
  whole: write it so it can run again after a failure (`CREATE TABLE IF NOT EXISTS`, and so on).
- While any migration is waiting, the whole game is closed (503 "being updated"; `App::whileMigrating()`): no game
  code runs against the old schema, so new code may read a new column freely. Only the admin sign-in and dashboard
  run, and they must not touch family tables.

## Timed tasks

`Core\GameSchedule::build()` registers `housekeeping` (hourly) for every server, `backup` (every minute) while backups
are on, and `rounds` (every minute) while the ruleset is a whole game. It then asks the running game for its own tasks
(`FamilyGame::schedule()`), which are only registered while the ruleset is a whole game.

The empire family's tasks are in `Engine\Game::schedule()`. Each is registered only where the ruleset uses it, except
`daily` and `computer_players`, which are always there. A ruleset's own tasks are added as `<key>_<name>`
(`RulesetPages::tasks()`). A few need a note:

- `turns` gives a turn every day / `turns_per_day` in DailyTurns, or an action turn every day / `action_turns_per_day`
  in ContinuousWithActions. It also sends the turns reminders.
- `clock` runs every minute in place of `turns` in a DailyTurns game with `pace.clock`. At the refill hour each
  empire's day of turns arrives at once, guarded by `empires.clock_day`. It plays the turns an empire would lose, and
  sends the reminders.
- `group_attacks` settles the group attacks whose window is over.
- `elections` opens and closes an alliance's elections, only where the members vote.
- `computer_players` runs every minute, tops the round up and wakes the computer players that are due.
- `offers` is the daily run, and `events` draws the game year's events and strikes the ones due.

The others are `economy`, `world_day`, `orders` (units on their way), `attacks`, `ops`, `daily`, `actions`, `nightly`, `land_market`,
`market`, `raiders`, `bank_interest`, `daily_titles` and `offers_expire`.

The Orders family's tasks are in `Orders\Game::schedule()`, and a ruleset adds none of its own there. `turns` runs every minute and
settles the open turn once its deadline has passed (two runners settle a turn once, and a server that was down settles one
turn and does not catch up in a burst). `computer_orders` runs every minute and wakes the computer players that still have
orders to write in the last stretch before the orders lock, and `computer_players` is the same task as in the empire
family.

The Saga family registers one task in `Saga\Game::schedule()`, `saga_days`. It runs every minute and gives each character that
owes one its new day (`DayService`), in a transaction of its own for each character, so it runs outside the clock's. It compares the
day each character last began with the clock's day, so running it more often, less often or twice at once changes nothing, and a
server that was down gives a character every day it missed, in turn. A Saga game has no computer players yet.

The Traders family registers one task in `Traders\Game::schedule()`, `traders_reminders`. It runs every five minutes and sends the inbox note
"your turns are full" to each captain who switched it on (`ShipService::remind()`), once each time the ship fills: it marks the ship as told in
the same transaction as the note, and clears the mark the next time the ship spends a turn. Turns themselves need no task, because a ship is paid the
ticks it is owed by whichever action (or page) next sees it. Running the task more often, less often or twice at once changes nothing but how soon a
reminder comes.

```php
$scheduler->register('pirates', function (int $cycles) use ($db): string {
    // $cycles: how many intervals are due (more than 1 when cron was down); catch up in one go
    return "moved the pirates $cycles times";
}, 10);   // every 10 minutes
```

A task runs inside one transaction with its clock update, holding its row lock, so two runners never run it at
once and a failure leaves no half-done work. A task registered with `$ownTransactions = true` (the batched game
tasks, such as `economy`, `attacks` or `daily`) instead claims and moves its clock in a short transaction, then runs
outside it, each item in its own transaction; it keeps its own progress, so a failure is picked up on the next run.

## The engine core

`Engine\Game` builds the empire family's services for the server's ruleset once per request. The pages, the timed
tasks and the JSON API all go through it. `Players`, `RoundService` and `NewsService` are core classes that
every family shares:

| Service | What it does |
|---------|--------------|
| `Players` | Accounts: sign-up checks, bcrypt passwords, sign-in by name or email, bans, timed locks, renames, generated passwords and the session version that ends sessions |
| `PlayerAdmin`, `AdminLog`, `PlayerEditor` | The admin's player editor (see [CORE_SPEC.md](CORE_SPEC.md#admin-panel)): the editor's one form is saved in one transaction, as far as the admin's role allows (`AdminRoles::PLAYER_FIELDS`), with an `admin_log` row for each change (rename, a new password, ban and unban, a timed lock, sign out everywhere, an admin role, each with the acting admin), and the family's half through `FamilyGame::playerEditor()`; `EmpireEditor` is the empire family's |
| `ComputerPlayers`, `ComputerSettings`, `ComputerSchedule`, `ComputerNames` | Computer players (see [CORE_SPEC.md](CORE_SPEC.md#computer-players)): accounts nobody can sign in to, the admin's settings (a JSON row, not `Settings::EDITABLE`), the target count and its top-up, the play hours, and a session that asks a `ComputerStrategy` for moves and plays them through the family's own actions (`ComputerHost`); the empire family's strategy is `Engine\Computer\EmpireStrategy` and its leave-out rule `Engine\ComputerTargets`. Tests: `ComputerPlayersTest`, `ComputerRhythmTest` (the daily plan, as arithmetic), `ComputerRhythmPlayTest` (the stored plan, the spread of a run, last seen), `ComputerDemoTest`, `ComputerActionsTest` (what the strategy reads of actions, the `computer.actions` hints), `ComputerActionsPlayTest`, `ComputerPlayersPageTest` |
| `ComputerLlm`, `ComputerLlmSettings`, `ComputerLlmLog`, `ComputerChat`, `LlmStrategy`, `LlmTools`, `LlmText`, `LlmPrompts`, `LlmTransport` | The optional language-model driver of computer players (see [CORE_SPEC.md](CORE_SPEC.md#the-language-model-driver)): the settings, the write-only key and the worker's heartbeat; the call to an OpenAI-compatible endpoint (`CurlLlmTransport`; tests use `FakeLlmTransport`) and the budgets and failure count around it; the strategy that turns a model's tool calls into moves played through the game's own actions; the cleaning, marking and leak check of text; the plain-text prompt files in `resources/prompts/computer/`; and the chat. It runs only from `bin/computer_players.php`. Tests: `ComputerLlmTest`, `ComputerLlmPageTest`, `LlmDriverUnitTest` |
| `Settings`, `Announcements`, `PrivacyPolicy`, `NavigationSettings`, `BackupService`, `ApiTokens` | The admin panel's stored settings, announcements, Privacy Policy texts, top-bar choices, background backups, and players' API tokens |
| `RestoreService`, `RestoreJob`, `DumpReader`, `BackupInspector`, `SessionEpoch` | Restoring a backup from the admin panel (see [CORE_SPEC.md](CORE_SPEC.md#restoring-a-backup)): the one strict reader of RealmForge's own backup format, the check of a whole file against this server, the stepped job that loads the backup into spare tables and swaps them in with one `RENAME TABLE` while the site is in maintenance, and the mark that ends every session. The tests (`DumpReaderTest`, `RestoreServiceTest`, `RestoreFlowTest`) restore into databases of their own |
| `GameListSettings`, `GameListing`, `GameListRegistrar` | The admin's opt-in to the public game list (off by default), the listing file built from the live state at `/.well-known/game-listing.json`, and the game registering itself with the list (`ListTransport`: `CurlListTransport` or `StreamListTransport`; tests use `FakeList`, a local stand-in list) (see [GAME_LIST.md](GAME_LIST.md)) |
| `Navigation`, `Lang` | The top bar (keys, hide, order, audience, the ruleset's links and the admin's override), and the engine's words: `term.*` and `page.*` names a ruleset renames (see [RULESETS.md](RULESETS.md#names-for-things-and-pages)) |
| `Sections`, `RulesetAssets`, `AssetFiles` | The page sections with stable keys (`$ui->open()`, `close()`, `place()`; `Sections::KEYS` is the list) and the ruleset's `layout` (columns, order, width); the files a ruleset package serves from `assets/`: stylesheets and raster images, with their content-hash version and cache headers (`AssetFiles` holds the rules, `RulesetAssets` finds the package; see [RULESETS.md](RULESETS.md#layout-and-style)) |
| `Images` | The ruleset's pictures: `$img->tag()` in the views writes an `<img>` for the logo, the banner or a thing's icon, `Images::headerLogo()` the header's logo (the ruleset's or the engine's), and `Images::warnings()` is the package check for the admin Ruleset page (see [RULESETS.md](RULESETS.md#images)) |
| `Themes` | A ruleset's colours and themes: the generated `/theme.css` (`ThemeController`), which theme a visitor gets (their saved choice, the admin's `themes.offered` and `themes.default`, the ruleset's default) and the swatches (see [RULESETS.md](RULESETS.md#colours-and-themes)) |
| `RoundService` | The round lifecycle: the active round, starting one (from Admin, or on its own with `rounds.auto_start`), ending one when its time is up, early or from play (`close()`, then `endDue()` after the commit), past rounds, final standings and the Hall of Fame. A round may start with modifiers, a goal (`parseGoal()` reads the `rounds.goal` setting) and a season, and a tournament starts in the future (`signingUp()`). It names rounds (`rename()`, `nextName()`, `setNextName()`; the rules are `RoundNames`'s, see CORE_SPEC.md, "Round names") and gives each its `number`. The family's `RoundHooks` set a round up, give its standings and honours, and clear its play data; for empires that is `Game` |
| `EmpireStore` | Loads an `empires` row and its item rows into an `EmpireState`, and saves it back; the rankings |
| `EmpireService` | Founding an empire (the ruleset's `newEmpireChoices()`, such as the race), building and the building queue, demolishing, hiring and firing workers, the tax rate, the empire settings, debt and auto-pay, and settling unsettled land |
| `MilitaryService` | Training units, and releasing them for their `sell` share of the cost; the round's daily supply of `military.market` units |
| `LandService` | The shared land market: price, per-turn limit, starter acres, the hourly refill; giving up land |
| `TurnService` | DailyTurns: the accrual task (or the clock's refill), and spending turns (one `tick()` per turn, none when the clock does not tick), the cost of an attack or op (`charge()`: a range rolled once) and playing the turns an empire would lose with the ruleset's `autoAction()` (#141). Every tick of every turn model ends in `apply()`, which fires the module hook `empire.turn_ended`. ContinuousWithActions: action-turn accrual and the batched economy tick |
| `CalendarService` | WorldCalendar: the in-game day, players' plans for coming days, and the batched task that applies finished days (auto-playing empty slots) |
| `OrderService` | Orders that travel: sending one (units leave home), the orders on their way, and the batched task that resolves them on arrival |
| `CombatService` | Attacks: who may attack whom, the daily caps (overall and per attack type), the cost and what an attack consumes, sending (at once or in flight), the batched task that fights arrived attacks, extra defenders, and what a win takes; leaving protection early. The battle is the ruleset's `fight()`, by default `Battle`, which has no database |
| `ActionService` | The ruleset's own actions: checking and paying for them, performing them with both empires locked, the queue and its batched task |
| `NightlyService` | The nightly run at the ruleset's hour: each empire's queued actions for the night and `nightly()`, and the report shown at the next visit |
| `WorldService` | The round-wide numbers (`World`), summed once a request |
| `OpService` | Covert ops and spells: the caster's agents (units or workers) and costs, groups and tiers, the daily caps, the ruleset's chance against the target's agents and its preview in bands, the built-in effects and the ruleset's outcome, timed effects, learning op groups, and the batched task for delayed ops and ops planned in WorldCalendar |
| `DiplomacyService` | Treaties (propose, accept, decline, withdraw, end), war, ally aid (refused with `aid_off` when `diplomacy.aid` is off), and the checks combat and ops ask: peace, alliances, required war, and the partners that help defend |
| `AllianceService` | Alliance groups: founding, invitations, joining, leaving and removal, the lead passing on, and alliance rankings. With `diplomacy.alliances` off every action is refused (`alliances_off`) and the reads show none |
| `NationService`, `AllianceRelations` | Nations (the ruleset's `diplomacy.nations`, off by default): an alliance's elected leader (candidates, votes, terms, vacancies, motions of no confidence, the timed `elections` task) and the wars and treaties between alliances, which `DiplomacyService` counts for every member |
| `GroupAttackService` | Group attacks (the ruleset's `combat.group`, off by default): allies open a group against an empire (or an enemy alliance), commit units, join and launch; the timed `group_attacks` task settles each group once, as one battle through `CombatService`, and shares the losses and the gains |
| `MarketService` | The world market (prices from stock and holdings, buying, selling, the hourly refill) and the player market (listings, buying parts of them, cancelling, expiry) |
| `TradeService` | Trade deals: offering goods for goods, accepting, declining, withdrawing, expiry |
| `NewsService` | The public feed and each subject's own news (a subject is an empire here), with the name it had when posted |
| `DayClock` | A DailyTurns game's `pace.clock`: the day's number, the next refill, the clock the API and pages show, and the "2 h 5 min" and story-time wording |
| `TurnsWarning` | Stored turns against the cap: the warning mark, the time until full, the header note and the inbox reminder some players switch on |
| `Targets` | The War page's target list: hiding empires in protection, out of range, allies and treaty partners and idle ones, sorting, and each player's kept filters |
| `Afford` | What an empire can afford: the price of one with every modifier, the most it can buy now and what it lacks, for buildings, units, land and world-market goods |
| `Bonuses` | The modifiers in force on an empire: each total and the parts it comes from (race, buildings, settings, treaties, timed effects, hostile ones marked) |
| `PlayerSettings` | A player's own settings for the game's pages, kept across rounds (`player_settings`) |
| `Protection` | Whether a new empire is still protected, counted in the way its turn model counts time; and the one place that refuses a trade, aid or market partner that is out of play |
| `Defeat` | How an empire leaves play and comes back: the check after every change (`defeat.when`, or what a battle, op or action marked), everything a fall clears, starting again, giving up, and the daily sweep of idle empires |
| `RoundEnd` | What ends a round from inside the game and who may still join (the ruleset's `round` section): an end an action, a battle or op outcome or a daily item asks for, "N or fewer remain" after a fall and in the daily run, ending the round after the commit, `joinClosed()` and the set end day's date |
| `RaiderService` | Raider camps: making them, raids fought at once, scouting, what each empire last saw, camps that grow, refill and strike back |
| `Management` | What managing an empire costs in turns (building, training, trading, treaties), or day slots in WorldCalendar |
| `RoundInfo` | The rows of the Round settings page and `GET /api/v1/round` (`FamilyGame::roundInfo()`): one method per section (season, round, pace, modifiers, limits, features, events, join, end with the goal, defeat), each returning no rows when the ruleset does not use the feature |
| `Limits` | What people and land can hold: workers never outnumber the people, buildings never stand on more land than the empire owns; free land |
| `Treaties` | Reading a treaty type's terms for one side (proposer or acceptor) |
| `Costs` | Prices: a cost map times a count and a modifier, paying it, and goods moving between empires |
| `Notices` | Mailbox notices for news that concerns a player (attacks, aid, war, deals, invitations, treaties, offers, events) |
| `EmpireApi` | The family's side of the JSON API: what `/api/v1/me` shows and every action |
| `EmpireModuleHost`, `EmpirePlay`, `EmpireChanges`, `ModuleChange` | The empire family's side of module API 2: `host()->play()` and `forEmpire()`, the `Play` a move gets, and the `EmpireChange` that `empire.turn_ended` listeners and `forEmpire()` callables use (`modules.<name>.allow` limits it) |
| `Goal` | A round's goal as stored in the round (`first_to` or `best`): what an empire has of its measure |

The Orders family's `Orders\Game` builds its own services the same way, once per request; the design is in
[ORDERS_PLAN.md](ORDERS_PLAN.md#architecture). It shares `Players`, `RoundService`, `NewsService`, the map and the
computer players with the empire family, and adds:

| Service | What it does |
|---------|--------------|
| `SideStore`, `SideService`, `UnitService` | Sides (`ord_sides`), joining a round (the `join` action: a seat or a name of the player's own, then the ruleset's `startSide()`), the rankings and final standings with their shared ranks, and each side's units, which stand on the core's map as `unit` occupants |
| `OrderBook` | The sealed orders of the open turn: writing, replacing, clearing and reading them in one transaction that locks the turn's row, and the orders a side gives as a whole (`ord_side_orders`). No page, API answer, module or admin view shows another side's orders |
| `TurnClock`, `TurnService` | The deadlines on the ruleset's fixed hour, and opening a round's first turn and settling a due one (the `turns` task), exactly once |
| `Resolver` and its steps (`OrderNormaliser`, `SupportMap`, `MoveSolver`, `Dislodgement`) | Settling a turn: a pure function of the `Board` and the orders, with no database, clock or dice |
| `Settlement` | What a settlement does to the database, in the turn's one transaction: the results, the units on the map, the ruleset's `settle()`, `beaten()` and `roundEnd()` hooks, the scores and the reports |
| `ReportBuilder`, `ReportService`, `ReportWords`, `Vision` | The turn report of each side: the events, the fog each side had, the stored reports and their wording |
| `PlaceOwners` | The ruleset's optional `placeOwners()` hook, checked, for the map's tint. The ruleset's optional `orderPlaces()` hook, which narrows the places an order type may name, is read by `OrderBook` and offered to the orders page and the computer players by `Orders\Game::orderPlaces()` |
| `OrdersApi`, `OrdersPaths` | The family's side of the JSON API ([API.md](API.md#orders-games)) and the list of its pages' routes, which a ruleset's `paths` may rename |

The Saga family's `Saga\Game` (the design is in [SAGA_PLAN.md](SAGA_PLAN.md#architecture)) shares `Players`, `RoundService` and `NewsService` too, and adds:

| Service | What it does |
|---------|--------------|
| `CharacterStore` | The reads and writes of `saga_characters`, `saga_stats`, `saga_budgets` and `saga_days` (and the worn gear, read from `saga_inventory`), the rankings and final standings with their shared ranks, and the round purge |
| `CharacterService` | Making a character from the ruleset's choices, giving it experience and the levels that earns, spending its stat points, and a defeat; each one transaction that takes the character's row first |
| `PlaceService`, `PlaceOffers` | Where a character may go: the links, who a place admits (living, dead or both) and the budgets a walk costs; and what the place the character stands in offers it (monsters, the shop's stock, the bank counter, who it may challenge), each with whether it may take it up and why not |
| `CharacterTurn` | The frame a player's action runs in: one transaction, the character's row locked (and another's, for a duel, in the order of their ids), the round open and no fight in the way, then the character saved with its new score and counted as playing |
| `EconomyService` | The shop (buying and selling at the config's prices, to the stack and limit of each kind) and the bank counter (deposit and withdraw) |
| `InventoryService`, `InventoryStore`, `Pack` | What a character wears and carries (`saga_inventory`): wearing, taking off, using a remedy, and the counts the shop checks |
| `FightService`, `DuelService`, `FightRound`, `FightStore`, `Budgets` | Fights (`saga_fights`): meeting a monster for the budgets it costs, the rounds that follow (the same `FightRound` plays a duel's rounds), the victory or defeat settled in the round's own transaction, a duel against another character's saved stats, and the fight log |
| `DayClock`, `DayService` | The arithmetic of game days (a grid from the day's hour), and the `saga_days` task: each character's new days, one transaction apiece, catching up on missed ones, then the `round.daily` hook and the ruleset's `roundEnd()` |
| `Overview`, `SagaApi` | What a player sees of the round and their character, and the family's side of the JSON API ([API.md](API.md#saga-games)) |

The Traders family's `Traders\Game` (the design is in [TRADERS_PLAN.md](TRADERS_PLAN.md#architecture), what is built in
[What is built](TRADERS_PLAN.md#what-is-built)) shares `Players`, `RoundService` and `NewsService` too, and adds:

| Service | What it does |
|---------|--------------|
| `UniverseService`, `UniverseGenerator`, `UniverseStore`, `Universe`, `Zone` | A round's universe: the generator (pure, from the dice) and the one transaction that stores it as the core's map plus `tr_sectors`, and what the admin's Universe page reads and does |
| `ShipStore`, `ExploredStore`, `Ship` | The reads and writes of `tr_ships` (with the rankings, the final standings, the reminder list and the round purge) and of `tr_explored`; `Ship` is the plain value the services pass around |
| `ShipService` | Signing a player up with a ship, and the opt-in reminder (`remind()` is the `traders_reminders` task) |
| `Turns`, `ShipTurn` | The arithmetic of turns (ticks, the cap, the window of activity, the warning, what a jump and a flight cost in hundredths of a turn), with no database; and the frame every action runs in: one transaction, the ship's row locked, the turns it is owed paid first |
| `TravelService`, `Plotter`, `AutopilotStops` | Warp jumps, free flight, the course plotter (a breadth-first search, pure) and the autopilot with its list of reasons to stop |
| `ScanService`, `Exploration`, `SectorMap` | The local and long-range scans; writing a ship's explored record (and the core map's fog, when the ruleset asks); and how the services read the universe off the core's map |
| `GalacticDate`, `Overview`, `TradersApi` | The game's calendar, what a player sees of the round and the ship, and the family's side of the JSON API ([API.md](API.md#traders-games)) |

The shared features (`src/Shared`, allowed per family in `config/features.php`) are `PoolsService` (round pools),
`BankService` (accounts with interest, and holdings to invest in and cash in), `TitlesService` (daily titles),
`OffersService` (offers a player may take or decline; `Grant` gives what an offer promises) and `EventsService`
(round-wide random events: the year's draw into `round_events` and the strikes, which reuse `Grant`). They reach an
empire only through the family's adapters in `Engine/Adapters`: `EmpirePurse` (resources, changed in one
transaction), `EmpireRanked` (leaders and standings by category), `EmpireBoons` (timed modifiers), `EmpireRoster`
(who is in play) and `EmpireStrike` (hands a `hook: true` event to the ruleset's `worldEvent()` and applies what it
returns).

Every action that changes an empire goes through `EmpireService::change()` (or `changeBoth()` and `changeAll()` when
it changes more than one empire), which runs in one transaction. It locks the empire's row (`SELECT ... FOR UPDATE`),
applies the change, saves the new score and commits, so two requests at once never spend the same turns or gold. A
refusal is a `GameError` carrying a language key (`error.not_enough`) and
its numbers. It rolls the transaction back, and the page shows it through `Core\Lang`.

After `rescore()` every change asks `Defeat::check()` whether the empire has fallen, in the same transaction; once its
empires are saved, `RoundEnd::settle()` closes the round for an `end_round` the change asked for (an action's
`endRound()`, a battle or op outcome) and, after a fall, checks `round.end.remaining` (and `round.end.days_left` in a round's last days). Closing only moves the round's
end to now; `change()` and `changeAll()` then call `RoundEnd::flush()`, which ends the round with
`RoundService::endDue()` once the transaction has committed (nothing runs while an outer transaction is open: the
`rounds` task finishes it). An empire out of play is refused (`empire_out`; `target_out` for the other empires of a
`changeAll()`). Anything that lists empires for a run (`EmpireStore::inRound()`, `directory()`, `rankings()`, the SQL
of the timed tasks) takes only those in play, and the daily run first takes idle empires out (`defeat.idle_days`). The
`attacks`, `market`, `actions` and `ops` tasks also close what other empires had under way against one that fell.

**Text:** pages never print English the engine made up. Tick events, news and refusals are keys, worded in
`lang/engine/en.php`. A ruleset's `rulesets/<key>/lang/en.php` overrides any line and names its items
(`'name.plains' => 'Grasslands'`). Without a name, an item shows as its key, capitalised. A player view never
hard-codes what the engine calls an empire, an alliance, a treaty, the land, an acre or a page: it asks
`Lang::term()`, `Lang::counted()` or `Lang::page()`, and `NamesTest` fails when a view does not. A family may stand one
term in for another in `lang/family/<family>.php`: the Orders family reads `term.empire` as the ruleset's `term.side`, so the
core's pages name a side as the game does (see [RULESETS.md](RULESETS.md#names-for-things-and-pages)). `Lang::andList()`
joins names as a sentence does, with the line `word.and`. A page about a past round words it with that round's own ruleset
(`Lang::forRuleset()`), and an admin page names a player's place in the round through `Lang::thing()`. The sentences the
Empire pages write around founding an empire and reading the notices (`found.*`, `messages.*`, `home.*`) are lines too.

**Views:** every `<table>` sits in a `<div class="table-wrap">` so it scrolls inside its own box on a phone, and
`WideTablesTest` fails for a view or a bundled module's view that leaves one outside. A partial runs in the scope of the page
that includes it, so its loops use names the page does not.

**Playing the `test` ruleset:** a test server can run the made-up ruleset. Set `'game' => ['ruleset' => 'test']` in
`config/local.php` (or `REALMFORGE_RULESET=test`), then start a round in Admin. A ruleset chosen in Admin → Ruleset
takes precedence over `config/local.php`; `REALMFORGE_RULESET` overrides both. The Orders family has its own, `orderstest`, and the Saga family `sagatest`.
The installer never offers either, and the admin's Game family card starts a family's test ruleset (marked as a
made-up game) only when that family has no package of its own. A server whose ruleset is not a whole game yet (a config that is only a name and a tagline) shows "being
forged", with no game pages.

**The old key `demo`:** the Empire demo, Hearthvale, had the key `demo` until 0.7.0. A caller that still passes it (an add-on's
test, say, or a `REALMFORGE_RULESET=demo`) is read as `hearthvale`. Keep `Rulesets::LEGACY_KEYS` as the one place the old name
lives in code, and use `hearthvale` everywhere else.

## Writing a ruleset

A ruleset is an add-on package in `rulesets/<key>/`: a manifest, a config file with every game number, and
optionally its wording, templates, a stylesheet, classes and tables. [RULESETS.md](RULESETS.md) is the guide, with
every config section; `rulesets/hearthvale` is the working example for the Empire family, `rulesets/reedmere` (a short config file and no class) is the one for Orders, and `rulesets/brackenmoor` (a config file and its wording) is the one for Saga.

## Tests

```bash
php tests/run.php              # everything
php tests/run.php Router       # classes whose name contains "Router"
```

Unit tests need nothing. Database tests (and the end-to-end install test, which runs the game in PHP's built-in
server) need a MySQL or MariaDB account that may create and drop databases named `rf_test_*`:

```sql
CREATE USER 'rftest'@'127.0.0.1' IDENTIFIED BY 'rftest';
GRANT ALL ON `rf\_test\_%`.* TO 'rftest'@'127.0.0.1';
```

```bash
RF_TEST_DB_HOST=127.0.0.1 RF_TEST_DB_PORT=3306 RF_TEST_DB_USER=rftest RF_TEST_DB_PASS=rftest php tests/run.php
```

Without `RF_TEST_DB_USER`, or when the server can't be reached, those classes are skipped (CI treats that as a
failure). Each class gets its own throw-away database, built by the migrator exactly as the installer builds a new
server, and drops it afterwards. The module tests install the small modules in `tests/modules/` (`bettor`,
`watcher`, `footera` and `footerb`, all on module API 2), and `NamesTest`, `SectionsTest`, `WideTablesTest` and `CoreSeparationTest` scan the views and
`src/Core` for the rules in this guide.

The runner turns on every error level and fails a test on any notice, warning or deprecation it raises, so code
that a newer PHP deprecates is caught here. A call silenced with `@` is left alone, and so is "Cannot modify header
information", which a page always hits on the command line because the runner has already printed.

## Continuous integration

`.github/workflows/check.yml` runs on every push to `main` and `dev`, on every pull request, and on manual runs:

- **Lint:** `php -l` on every PHP file under every maintained PHP (8.4, 8.5, 8.6), and JSON syntax.
- **PHPStan** at level 5 on PHP 8.4 (`phpstan.neon.dist`; a local `phpstan.neon` may override it).
- **Tests** on the oldest supported versions (PHP 8.4 with MariaDB 10.11 and with MySQL 8.4) and the newest (PHP 8.6
  with MariaDB 12.3 and with MySQL 9.7). A database test skipped because the server could not be reached fails the
  job. The database is not a job service: a step of its own pulls the image (the matrix names it as `mariadb:10.11`
  and so on) from the AWS mirror (`public.ecr.aws`), Google's (`mirror.gcr.io`) or Docker Hub, whichever answers first,
  over four rounds with a longer pause after each, then starts the container and waits for it to report healthy. A single
  failed pull no longer fails the job, and the job fails only when no registry gave the image.
- **SonarQube Cloud** (project `Dragonsys_realmforge`), using the `SONAR_TOKEN` repository secret. Automatic analysis
  is off for the project, so the scan runs here only. Coverage is not measured (`sonar.coverage.exclusions`).
  While the secret is missing, the scan is skipped with a notice.

### Supported versions

Only versions still maintained upstream are supported; https://endoflife.date tracks them. When one reaches end of
life, raise the minimum in the same change in all of these places: `src/autoload.php` (PHP),
`Database::MIN_MARIADB` and `Database::MIN_MYSQL`, the test matrix and header comment in `check.yml`,
`tests/php/CoreUnitTest.php`, README, `docs/INSTALL.md`, `docs/CORE_SPEC.md`, and the stack lines in REALMFORGE_PLAN,
ORDERS_PLAN, SAGA_PLAN and TRADERS_PLAN.

## Branches and versions

Work happens on `dev`, in short `feature/`, `fix/`, `docs/` or `chore/` branches merged by pull request. Only releases
go to `main`. Versions follow Semantic Versioning 2.0.0, and `src/Version.php` holds the next version with a `-dev`
suffix until it is released.

A release starts with a release-prep change into `dev`. It sets the version, dates the changelog, and reviews every
living doc in full against the code at the new version, fixing everything stale. Those docs are the README, everything
in `docs/`, the module and ruleset READMEs, the changelog, and the engine's default Privacy Policy (the
`privacy.default` text in `lang/engine/en.php`). The default privacy text is checked against `database/migrations` and
what the code keeps and deletes, so a new table or column that holds personal data, or a changed retention, changes
that text in the same release. After that, `dev` is merged into `main`, tagged `v<version>` with notes on GitHub, and
started again from `main` at the next `-dev` version.
