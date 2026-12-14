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
├── .htaccess              # serves public/ when the project folder is the web root (Synology Web Station)
├── bin/scheduler.php      # runs the timed tasks from cron
├── config/
│   ├── config.php         # every server setting and its default (plain array)
│   ├── families.php       # the engine families this checkout ships (empire; later saga, traders)
│   ├── features.php       # the shared features and the families that may use them
│   ├── modules.php        # the tested module versions: every file's SHA-256
│   ├── local.php          # this server's settings, written by the installer; not in git
│   └── rulesets.php       # the tested ruleset versions: every file's SHA-256
├── database/migrations/
│   ├── core/              # every family's tables, applied first: scheduler, rate limits, users, rounds, news
│   ├── empire/            # the empire family's tables: empires and what they own, the land market
│   └── shared/            # the shared features' tables: round pools, the bank, daily titles
├── docs/                  # plans, clean-room policy and audit, core spec, Promisance study notes, install and development guides, changelog
├── lang/
│   └── engine/en.php      # the engine's player-facing text: turn reports, news, refusals
├── modules/               # one folder per module: module.json, its class, migrations/, views/ (MODULES.md)
├── rulesets/              # ruleset packages (ruleset.json, config.php, lang/, src/, views/, migrations/); demo ships
│                          #   with the engine, the game rulesets come from the add-ons repository
├── public/                # the web root: index.php, router.php (built-in server), setup/ (installer), assets/
├── scripts/               # migrate.php, set_admin_password.php, module_hashes.php, ruleset_hashes.php
├── src/
│   ├── autoload.php       # PSR-4 autoloader for the RealmForge\ namespace
│   ├── Core/              # shared by every family, and names none of them: App (request wiring), Config,
│   │                      #   Database, Router, Session, Csrf, View, Scheduler, GameSchedule (the task list),
│   │                      #   RateLimiter, AdminAuth, PlayerAuth, Lang, Rulesets, GameFamily and GameFamilies,
│   │                      #   FamilyGame, Players, RoundService, NewsService, Clock, GameError, Hooks,
│   │                      #   Modules, Module, ModuleContext, ModuleRoutes, Random and SystemRandom, Messages,
│   │                      #   Settings, RulesetSwitch, Announcements, BackupService, ApiTokens, ApiIdempotency,
│   │                      #   OnceForms, PlayerSettings
│   ├── Controllers/       # web pages: Home (front page, rankings, news), Player (accounts), Game (the empire),
│   │                      #   EmpirePages (war, day plans, diplomacy, market, messages, actions), Admin and
│   │                      #   AdminTools, Api, Cron, Modules, Preferences, Ruleset, Setup, Token
│   ├── Services/          # Migrator
│   ├── Engine/            # the empire family, ruleset-agnostic: EmpireFamily, Game (wires the services), the
│   │                      #   tick types, EmpireStore, EmpireService, MilitaryService, LandService, TurnService,
│   │                      #   Protection, Battle, CombatService, OpService, ActionService, NightlyService,
│   │                      #   WorldService and the rest in the table below
│   ├── Shared/            # shared features, written once against family-neutral contracts (Contracts/):
│   │                      #   Pools, Bank and Titles; each family gives adapters (Engine/Adapters/)
│   ├── Rulesets/          # RulesetInterface, RulesetSchema, ConfigRuleset, TurnModel, RulesetPages,
│   │                      #   RulesetTasks; a ruleset's own classes and views live in its package
│   └── Views/             # PHP templates
├── tests/
│   ├── run.php            # the test runner
│   ├── php/               # *Test.php, TestCase, DbTestCase, HttpServer
│   └── rulesets/          # test.php, the made-up ruleset every engine test runs on, and bare.php (no land, units
│                          #   or buildings); never offered by the installer
```

RealmForge is a clean-room rewrite: read [CLEAN_ROOM.md](CLEAN_ROOM.md) before writing code. Reference copies of the
originals (QM Promisance 4.81 and the rest) live **outside** this folder, for example in `../realmforge-reference/`.
They are opened only to write prose specs such as [PROMISANCE_NOTES.md](PROMISANCE_NOTES.md); code is written from the
specs and the plans, never with an original open. The core's own behaviour is written down in
[CORE_SPEC.md](CORE_SPEC.md), and [CLEAN_ROOM_AUDIT.md](CLEAN_ROOM_AUDIT.md) records the phase 4c audit.

## How a request is handled

`public/index.php` loads the settings (`Config::load()`) and hands the request to `Core\App`, which:

1. sends a server with no database settings, or an empty database, to the installer at `/setup/`;
2. answers `/webcron.php` before anything else;
3. runs due timed tasks, if page loads are allowed to;
4. builds the controllers, registers the routes and dispatches.

The server's ruleset names its **engine family** (`family` in its config; `empire` today). `config/families.php`
maps each family to a `Core\GameFamily` class. The family builds the running game (`Core\FamilyGame`), which adds its
own timed tasks and pages; the core pages (front page, rankings, news, accounts, admin) reach the game only through
that interface. `src/Core` never names a family's code, and `tests/php/CoreSeparationTest.php` fails if it does.

Controllers check input, call a service and render a view. Game rules live in services, so the web pages, the
JSON API and the scheduler share them. The game pages' forms post to `/empire/act/{action}`, which runs the JSON API's
action of that name (`Game::apiActions()`) with the form's fields as its parameters; a new API action gets a form
without a new controller method.

## Rules for the code

- `declare(strict_types=1)` in every PHP file; typed properties, parameters and returns.
- **Rules are data:** formulas, unit stats, land types, spells and prices go in the ruleset's config file
  (`rulesets/<key>/config.php`), never in services.
- **One transaction per action:** wrap every turn, tick or action in `$db->transaction(fn(Database $db) => ...)`. It
  commits when the callback returns and rolls back when it throws; a nested call joins the outer transaction.
- **SQL:** MySQL/MariaDB only, through `Database::query()` and friends with bound parameters: no `ILIKE`,
  `RETURNING`, `::casts` or `ON CONFLICT`; use `INSERT ... ON DUPLICATE KEY UPDATE` and `LAST_INSERT_ID()`.
- **Views:** escape every printed value with `e()`. The pages send a strict Content-Security-Policy, so no inline
  `<script>` or `style=""`: put styles in `public/assets/css/` and scripts in `public/assets/js/`.
- **Forms:** every POST form carries `$csrf->field()`, and every POST handler checks `$csrf->validRequest()`. The
  field's one-time token makes a form run once however often it is sent (`Core\OnceForms`); a handler that acts
  should end in a redirect, so a repeat can be sent to the same result.
- **No original IP:** no names, text, art or data from the original door games; all wording is new.
- **Clean room:** no code, text or data from QM Promisance, BlackNova Traders, bnt-enhanced, LotGD or any original
  game, not even translated or rewritten line by line ([CLEAN_ROOM.md](CLEAN_ROOM.md)).

## Database changes

Add a new file; never edit one that has been released (servers record each file's checksum, and Admin flags a file
that changed after it was applied).

- Tables every family uses: `database/migrations/core/NNNN_what.sql`. A shared feature's tables, made for every family:
  `database/migrations/shared/NNNN_<feature>.sql`. A family's tables:
  `database/migrations/<family>/NNNN_what.sql` (`empire/`). Ruleset tables come with the ruleset's package
  (`rulesets/<key>/migrations/NNNN_what.sql`), with table names prefixed by its key (`glassfalcon_eye_holders`). The Migrator applies core, then shared, then the
  family, then the ruleset.
- The first comment line is the summary Admin shows.
- End each statement with `;` at the end of a line. MySQL commits DDL at once, so a migration cannot roll back as a
  whole: write it so it can run again after a failure (`CREATE TABLE IF NOT EXISTS`, and so on).

## Timed tasks

`Core\GameSchedule::build()` registers `housekeeping` (hourly), `backup` and `rounds` for every server, then asks the
running game for its own (`FamilyGame::schedule()`). The empire family's, in `Engine\Game::schedule()`, are `turns`
(DailyTurns rulesets: one turn every day / `turns_per_day`), `economy`, `world_day`, `orders`, `attacks`, `ops`,
`daily`, `actions`, `nightly`, `land_market`, `market`, `raiders`, `bank_interest` and `daily_titles`, each only
where the ruleset uses it, plus a ruleset's own
tasks as `<key>_<name>` (`RulesetPages::tasks()`). The
game tasks are only registered while the ruleset is a whole game.

```php
$scheduler->register('pirates', function (int $cycles) use ($db): string {
    // $cycles: how many intervals are due (more than 1 when cron was down); catch up in one go
    return "moved the pirates $cycles times";
}, 10);   // every 10 minutes
```

A task runs inside one transaction with its clock update, holding its row lock, so two runners never run it at
once and a failure leaves no half-done work.

## The engine core

`Engine\Game` builds the empire family's services for the server's ruleset once per request. The pages, the timed
tasks and the JSON API all go through it. `Players`, `RoundService` and `NewsService` are core classes that
every family shares:

| Service | What it does |
|---------|--------------|
| `Players` | Accounts: sign-up checks, bcrypt passwords, sign-in by name or email |
| `Settings`, `Announcements`, `BackupService`, `ApiTokens` | The admin panel's stored settings, announcements, background backups, and players' API tokens |
| `RoundService` | The round lifecycle: the active round, starting one (from Admin, or on its own with `rounds.auto_start`), ending one when its time is up or early, past rounds, final standings and the Hall of Fame. The family's `RoundHooks` set a round up, give its standings and honours, and clear its play data; for empires that is `Game` |
| `EmpireStore` | Loads an `empires` row and its item rows into an `EmpireState`, and saves it back; the rankings |
| `EmpireService` | Founding an empire (the ruleset's `newEmpireChoices()`, such as the race), building, the tax rate, the empire settings, and settling unsettled land |
| `MilitaryService` | Training units, and releasing them for their `sell` share of the cost |
| `LandService` | The shared land market: price, per-turn limit, starter acres, the hourly refill; giving up land |
| `TurnService` | DailyTurns: the accrual task, and spending turns (one `tick()` per turn). ContinuousWithActions: action-turn accrual and the batched economy tick |
| `CalendarService` | WorldCalendar: the in-game day, players' plans for coming days, and the batched task that applies finished days (auto-playing empty slots) |
| `OrderService` | Orders that travel: sending one (units leave home), the orders on their way, and the batched task that resolves them on arrival |
| `CombatService` | Attacks: who may attack whom, the daily caps (overall and per attack type), the cost and what an attack consumes, sending (at once or in flight), the batched task that fights arrived attacks, extra defenders, and what a win takes; leaving protection early. The battle is the ruleset's `fight()`, by default `Battle`, which has no database |
| `ActionService` | The ruleset's own actions: checking and paying for them, performing them with both empires locked, the queue and its batched task |
| `NightlyService` | The nightly run at the ruleset's hour: each empire's queued actions for the night and `nightly()`, and the report shown at the next visit |
| `WorldService` | The round-wide numbers (`World`), summed once a request |
| `OpService` | Covert ops and spells: the caster's agents (units or workers) and costs, groups and tiers, the daily caps, the ruleset's chance against the target's agents and its preview in bands, the built-in effects and the ruleset's outcome, timed effects, learning op groups, and the batched task for delayed ops and ops planned in WorldCalendar |
| `DiplomacyService` | Treaties (propose, accept, decline, withdraw, end), war, ally aid, and the checks combat and ops ask: peace, alliances, required war, and the partners that help defend |
| `AllianceService` | Alliance groups: founding, invitations, joining, leaving and removal, the lead passing on, and alliance rankings |
| `MarketService` | The world market (prices from stock and holdings, buying, selling, the hourly refill) and the player market (listings, buying parts of them, cancelling, expiry) |
| `TradeService` | Trade deals: offering goods for goods, accepting, declining, withdrawing, expiry |
| `NewsService` | The public feed and each subject's own news (a subject is an empire here), with the name it had when posted |
| `TurnsWarning` | Stored turns against the cap: the warning mark, the time until full, the header note and the inbox reminder some players switch on |
| `Targets` | The War page's target list: hiding empires in protection, out of range, allies and treaty partners and idle ones, sorting, and each player's kept filters |
| `Afford` | What an empire can afford: the price of one with every modifier, the most it can buy now and what it lacks, for buildings, units, land and world-market goods |
| `Bonuses` | The modifiers in force on an empire: each total and the parts it comes from (race, buildings, settings, treaties, timed effects, hostile ones marked) |
| `PlayerSettings` | A player's own settings for the game's pages, kept across rounds (`player_settings`) |
| `Protection` | Whether a new empire is still protected, counted in the way its turn model counts time |
| `RaiderService` | Raider camps: making them, raids fought at once, scouting, what each empire last saw, camps that grow, refill and strike back |
| `Management` | What managing an empire costs in turns (building, training, trading, treaties), or day slots in WorldCalendar |
| `Limits` | What people and land can hold: workers never outnumber the people, buildings never stand on more land than the empire owns; free land |
| `Treaties` | Reading a treaty type's terms for one side (proposer or acceptor) |

The shared features (`src/Shared`, allowed per family in `config/features.php`) are `PoolsService` (round pools),
`BankService` (accounts with interest, and holdings to invest in and cash in) and `TitlesService` (daily titles). They reach an empire only through the
family's adapters in `Engine/Adapters`: `EmpirePurse` (resources, changed in one transaction), `EmpireRanked`
(leaders by category) and `EmpireBoons` (timed modifiers).

Every action that changes an empire goes through `EmpireService::change()`, which runs in one transaction. It locks
the empire's row (`SELECT ... FOR UPDATE`), applies the change, saves the new score and commits, so two requests at
once never spend the same turns or gold. A refusal is a `GameError` carrying a language key (`error.not_enough`) and
its numbers. It rolls the transaction back, and the page shows it through `Core\Lang`.

**Text:** pages never print English the engine made up. Tick events, news and refusals are keys, worded in
`lang/engine/en.php`. A ruleset's `rulesets/<key>/lang/en.php` overrides any line and names its items (`'name.plains' =>
'Grasslands'`). Without a name, an item shows as its key, capitalised.

**Playing the `test` ruleset:** a test server can run the made-up ruleset. Set `'game' => ['ruleset' => 'test']` in
`config/local.php` (or `REALMFORGE_RULESET=test`), then start a round in Admin. The installer never offers it. A
server whose ruleset is not a whole game yet shows "being forged", with no game pages.

## Writing a ruleset

A ruleset is an add-on package in `rulesets/<key>/`: a manifest, a config file with every game number, and
optionally its wording, templates, classes and tables. [RULESETS.md](RULESETS.md) is the guide, with every config
section; `rulesets/demo` is the working example.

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

Without `RF_TEST_DB_USER` those classes are skipped. Each class gets its own throw-away database, built by the
migrator exactly as the installer builds a new server, and drops it afterwards.

## Continuous integration

`.github/workflows/check.yml` runs on every push to `main` and `dev`, on every pull request, and on manual runs:

- **Lint:** `php -l` on every PHP file under every maintained PHP (8.4, 8.5, 8.6), and JSON syntax.
- **PHPStan** at level 5 on PHP 8.4 (`phpstan.neon.dist`; a local `phpstan.neon` may override it).
- **Tests** on the oldest supported versions (PHP 8.4 with MariaDB 10.11 and with MySQL 8.4) and the newest (PHP 8.6
  with MariaDB 12.3 and with MySQL 9.7). A skipped database test fails the job.
- **SonarQube Cloud** (project `Dragonsys_realmforge`), using the `SONAR_TOKEN` repository secret. Automatic analysis
  is off for the project, so the scan runs here only. Coverage is not measured (`sonar.coverage.exclusions`).

### Supported versions

Only versions still maintained upstream are supported; https://endoflife.date tracks them. When one reaches end of
life, raise the minimum in the same change in all of these places: `src/autoload.php` (PHP),
`Database::MIN_MARIADB` and `Database::MIN_MYSQL`, the test matrix in `check.yml`, README and `docs/INSTALL.md`.

## Branches and versions

Work happens on `dev`, in short `feature/`, `fix/`, `docs/` or `chore/` branches merged by pull request. Only releases
go to `main`. Versions follow Semantic Versioning 2.0.0: `src/Version.php` holds the next version with a `-dev`
suffix until it is released. A release merges `dev` into `main`, is tagged `v<version>` with notes on GitHub, and
starts `dev` again from `main` at the next `-dev` version.
