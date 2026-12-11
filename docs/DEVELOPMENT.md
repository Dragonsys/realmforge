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
│   ├── modules.php        # the tested module versions: every file's SHA-256
│   ├── local.php          # this server's settings, written by the installer; not in git
│   └── rulesets/          # one file per game: every game number lives there
├── database/migrations/
│   ├── core/              # every family's tables, applied first: scheduler, rate limits, users, rounds, news
│   ├── empire/            # the empire family's tables: empires and what they own, the land market
│   └── <ruleset>/         # that ruleset's tables, prefixed with its name
├── docs/                  # plans, clean-room policy and audit, core spec, Promisance study notes, install and development guides, changelog
├── lang/
│   ├── engine/en.php      # the engine's player-facing text: turn reports, news, refusals
│   └── <ruleset>/en.php   # a game's own wording and item names, overriding the engine's
├── modules/               # one folder per module: module.json, its class, migrations/, views/ (MODULES.md)
├── public/                # the web root: index.php, router.php (built-in server), setup/ (installer), assets/
├── scripts/               # migrate.php, set_admin_password.php, module_hashes.php
├── src/
│   ├── autoload.php       # PSR-4 autoloader for the RealmForge\ namespace
│   ├── Core/              # shared by every family, and names none of them: App (request wiring), Config,
│   │                      #   Database, Router, Session, Csrf, View, Scheduler, GameSchedule (the task list),
│   │                      #   RateLimiter, AdminAuth, PlayerAuth, Lang, Rulesets, GameFamily and GameFamilies,
│   │                      #   FamilyGame, Players, RoundService, NewsService, Clock, GameError, Hooks,
│   │                      #   Modules, Module, ModuleContext
│   ├── Controllers/       # web pages: Home (front page, rankings, news), Player (accounts), Game (the empire),
│   │                      #   EmpirePages (war, day plans, diplomacy, market, messages), Admin
│   ├── Services/          # Migrator
│   ├── Engine/            # the empire family, ruleset-agnostic: EmpireFamily, Game (wires the services), the
│   │                      #   tick types, EmpireStore, EmpireService, MilitaryService, LandService, TurnService,
│   │                      #   Protection
│   ├── Rulesets/          # RulesetInterface, RulesetSchema, ConfigRuleset, TurnModel; one folder per ruleset
│   │                      #   with its own classes and optional Views/ that override src/Views/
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
- **Rules are data:** formulas, unit stats, land types, spells and prices go in `config/rulesets/<name>.php`, never in
  services.
- **One transaction per action:** wrap every turn, tick or action in `$db->transaction(fn(Database $db) => ...)`. It
  commits when the callback returns and rolls back when it throws; a nested call joins the outer transaction.
- **SQL:** MySQL/MariaDB only, through `Database::query()` and friends with bound parameters: no `ILIKE`,
  `RETURNING`, `::casts` or `ON CONFLICT`; use `INSERT ... ON DUPLICATE KEY UPDATE` and `LAST_INSERT_ID()`.
- **Views:** escape every printed value with `e()`. The pages send a strict Content-Security-Policy, so no inline
  `<script>` or `style=""`: put styles in `public/assets/css/` and scripts in `public/assets/js/`.
- **Forms:** every POST form carries `$csrf->field()`, and every POST handler checks `$csrf->validRequest()`.
- **No original IP:** no names, text, art or data from the original door games; all wording is new.
- **Clean room:** no code, text or data from QM Promisance, BlackNova Traders, bnt-enhanced, LotGD or any original
  game, not even translated or rewritten line by line ([CLEAN_ROOM.md](CLEAN_ROOM.md)).

## Database changes

Add a new file; never edit one that has been released (servers record each file's checksum, and Admin flags a file
that changed after it was applied).

- Tables every family uses: `database/migrations/core/NNNN_what.sql`. A family's tables:
  `database/migrations/<family>/NNNN_what.sql` (`empire/`). Ruleset tables: `database/migrations/<ruleset>/NNNN_what.sql`,
  with table names prefixed by the ruleset (`falcon_eye_holders`). The Migrator applies core, then the family, then
  the ruleset.
- The first comment line is the summary Admin shows.
- End each statement with `;` at the end of a line. MySQL commits DDL at once, so a migration cannot roll back as a
  whole: write it so it can run again after a failure (`CREATE TABLE IF NOT EXISTS`, and so on).

## Timed tasks

`Core\GameSchedule::build()` registers `housekeeping` (hourly) for every server, then asks the running game for its own
(`FamilyGame::schedule()`). The empire family's are `turns` (DailyTurns rulesets: one turn every day /
`turns_per_day`) and `land_market` (rulesets with a land market: the hourly refill), in `Engine\Game::schedule()`. The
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
tasks and, later, the JSON API all go through it. `Players`, `RoundService` and `NewsService` are core classes that
every family shares:

| Service | What it does |
|---------|--------------|
| `Players` | Accounts: sign-up checks, bcrypt passwords, sign-in by name or email |
| `Settings`, `Announcements`, `BackupService`, `ApiTokens` | The admin panel's stored settings, announcements, background backups, and players' API tokens |
| `RoundService` | The round lifecycle: the active round, starting one (from Admin, or on its own with `rounds.auto_start`), ending one when its time is up or early, past rounds, final standings and the Hall of Fame. The family's `RoundHooks` set a round up, give its standings and honours, and clear its play data; for empires that is `Game` |
| `EmpireStore` | Loads an `empires` row and its item rows into an `EmpireState`, and saves it back; the rankings |
| `EmpireService` | Founding an empire (the ruleset's `newEmpireChoices()`, such as the race), building, the tax rate |
| `MilitaryService` | Training units, and releasing them for their `sell` share of the cost |
| `LandService` | The shared land market: price, per-turn limit, starter acres, the hourly refill |
| `TurnService` | DailyTurns: the accrual task, and spending turns (one `tick()` per turn). ContinuousWithActions: action-turn accrual and the batched economy tick |
| `CalendarService` | WorldCalendar: the in-game day, players' plans for coming days, and the batched task that applies finished days (auto-playing empty slots) |
| `OrderService` | Orders that travel: sending one (units leave home), the orders on their way, and the batched task that resolves them on arrival |
| `CombatService` | Attacks: who may attack whom, the daily caps, sending (at once or in flight), the batched task that fights arrived attacks, and what a win takes. The maths is in `Battle`, which has no database |
| `OpService` | Covert ops and spells: the caster's agents and costs, success against the target's agents, the four effects, timed effects, and the batched task for ops planned in WorldCalendar |
| `DiplomacyService` | Treaties (propose, accept, decline, withdraw, end), war, ally aid, and the checks combat and ops ask: peace, alliances, required war, and the partners that help defend |
| `AllianceService` | Alliance groups: founding, invitations, joining, leaving and removal, the lead passing on, and alliance rankings |
| `MarketService` | The world market (prices from stock and holdings, buying, selling, the hourly refill) and the player market (listings, buying parts of them, cancelling, expiry) |
| `TradeService` | Trade deals: offering goods for goods, accepting, declining, withdrawing, expiry |
| `NewsService` | The public feed and each subject's own news (a subject is an empire here), with the name it had when posted |
| `Protection` | Whether a new empire is still protected, counted in the way its turn model counts time |

Every action that changes an empire goes through `EmpireService::change()`, which runs in one transaction. It locks
the empire's row (`SELECT ... FOR UPDATE`), applies the change, saves the new score and commits, so two requests at
once never spend the same turns or gold. A refusal is a `GameError` carrying a language key (`error.not_enough`) and
its numbers. It rolls the transaction back, and the page shows it through `Core\Lang`.

**Text:** pages never print English the engine made up. Tick events, news and refusals are keys, worded in
`lang/engine/en.php`. A ruleset's `lang/<key>/en.php` overrides any line and names its items (`'name.plains' =>
'Grasslands'`). Without a name, an item shows as its key, capitalised.

**Playing the `test` ruleset:** a test server can run the made-up ruleset. Set `'game' => ['ruleset' => 'test']` in
`config/local.php` (or `REALMFORGE_RULESET=test`), then start a round in Admin. The installer never offers it. A
server whose ruleset is still identity-only shows "being forged", with no game pages.

## Writing a ruleset

A ruleset is one config file, `config/rulesets/<key>.php`, and only as much PHP as its own rules need. The engine
talks to it through `Rulesets\RulesetInterface`. `Rulesets\ConfigRuleset` implements the whole interface from the
config file, so a ruleset with no special logic needs no class at all.

**The config file** returns an array. `Rulesets\RulesetSchema` documents and checks every section. Until a ruleset's
build phase, the file holds only its identity, which `RulesetSchema::identity()` checks: `key`, `family` (`empire`),
`name`, `tagline` and `turn_model`. The full game adds these sections; `land`, `buildings` and `units` may be left out
for a game without them (`corner`, `seventh`):

| Section | What it holds |
|---------|---------------|
| `pace` | The turn model's numbers (`TurnModel::paceKeys()`): turns a day and the cap; the tick length, the time a turn stands for and the action turns; or the day length, actions a day and days to plan ahead |
| `resources` | Each store with its `start`. One has `role` money and at most one `role` food; `decay` is the share lost each turn |
| `population` | `start`, `growth`, `food_per_person`, `tax_per_person`, `tax_rate` (min, default, max), `starvation_loss`, `overcrowd_loss`, `base_housing` |
| `land.types` | Each land type: `start`, `housing`, `produces`, `upkeep` |
| `land.market` | Optional shared land market: `stock` at round start, `max_stock`, `refill_per_day`, `price` per acre, `price_per_acre` added for each acre the buyer owns, `max_per_turn`, `starter_acres` a protected newcomer may always buy |
| `buildings` | `cost`, `requires`, `excludes`, `races`, `max`, `housing`, `produces`, `upkeep`, `modifiers` |
| `units` | `cost`, `upkeep`, `food`, `attack`, `defence`, `sell` (share of cost refunded), `role` (military, agent, mage), `races`, `vs` (the matrix: unit key => multiplier against it) |
| `jobs` | Workers: `produces` and `wage` |
| `races` | `modifiers`, plus the race-only `units` and `buildings` |
| `actions` | Focus actions a turn is spent on: `turns`, `boost` (modifiers for that turn), `explore` and `land_type` |
| `orders` | Optional orders that travel: `travel_minutes`, `turns` (cost), `units` (`all` or a list), `loss` (share of units lost), `effect` (`explore`: `acres_per_unit`, `land_type`) |
| `autoplay` | Optional, for WorldCalendar: rules tried in order for a day slot with nothing planned, each an `action` with an optional `below` (resource => amount); none applying means a plain tick |
| `attack_types` | `attackers` and `defenders` (`all` or a unit list), `bonus`, `takes` (land, people, resources, buildings, none), `share`, `turns`, `travel_minutes` |
| `combat` | Optional battle settings, each with a default: `rounds` (3), `luck` ([0.8, 1.2]), `loss_rate` (0.05), `turns` (2), `max_attacks` and `max_hits` a day (none), `repeat_gain` (1), `min_score_ratio` (0), `morale` (a multiplier per unrest level) |
| `ops` | Covert ops and spells: `family`, `agent` unit, `cost`, `difficulty`, `target` (self or enemy), `turns`, `loss`, `exposure`, `daily`, `repeat_cost`, and an `effect`: reveal; steal (`resource`, `share`); destroy (`destroys` units, buildings or resources, optional `keys`, `share`); modifier (`modifiers`, `minutes`) |
| `treaties` | `limit` (null for none), `binding_hours`, `peace` (default true), `modifiers`, `defend` and `covert` (shares from 0 to 1), `aid` |
| `market` | Optional world market: resource key => `price`, `stock`, `max_stock`, and optionally `refill_per_day` (0), `scarcity` (1), `holdings` (0) and `sell_share` (0.8; 0 for buying only). Not the money resource |
| `honours` | Optional Hall of Fame honours: key => `land`, `population`, `military`, `resource.<key>`, `unit.<key>` or `building.<key>`; the empire with the most wins |
| `daily_prize` | Optional: `top` empires by score (default 1) each get `resources` once a day |
| `trade` | Optional player market and trade deals, each setting with a default: `fee` (0.05), `listing_hours` (48), `max_listings` (10), `deal_hours` (24), `max_deals` (5) |
| `diplomacy` | Optional settings, each with a default: `require_war` (false), `aid_turns` (1), `aid_daily` (3), `aid_share` (0.5), `alliance_size` (none) |
| `unrest` | `levels`, from best to worst |
| `score` | Weights for `land`, `population`, and per key for `resources`, `units` and `buildings` |

Keys inside a section are short lowercase words. Every cross-reference must name a key that exists: a cost in an
unknown resource, a building that requires a missing one, or a race-only unit for an unknown race is an error.
Modifiers are multipliers (`1.1` = +10%): `income`, `growth`, `housing`, `food_consumption`, `attack`, `defence`,
`covert`, `magic`, `build_cost`, `unit_cost`, `explore`, `production.<resource or unit>` and `upkeep.<resource>`.
Those that apply (race, each building type owned, this turn's action) multiply together.

`new ConfigRuleset($config)` refuses a file with problems and lists them all, each with its path (for example
`units.knight.cost.gems is not a known key`), so a bad balance change never reaches a round.

**The tick** is a pure calculation: `tick(EmpireState, TickContext): TickReport`. No database, no clock. The engine
loads the empire, runs the tick and saves the result inside one transaction. `ConfigRuleset` runs eight steps in
order (explore, produce, collect tax, pay upkeep, feed, grow, decay, unrest); the class comment gives each formula.
`TickContext::$scale` shrinks every per-turn amount for rulesets that tick more often than their numbers are stated.
Events go into the report as language keys with numbers (`famine`, `['short' => 50, 'lost' => 10]`), never as
finished English, so each game words them in its own voice.

**Own rules:** create `src/Rulesets/<Name>/<Name>Ruleset.php`, extend `ConfigRuleset`, and override only the step or
hook that differs. For example, override `grow()` for a different growth curve, or `dailyReset()` for a daily prize.

**Tests:** engine tests use the `test` ruleset in `tests/rulesets/test.php`, which has made-up round numbers. It
lives under `tests/` so the installer never offers it, and it uses every section once. `tests/rulesets/bare.php` has
no land, units or buildings, the shape of `corner` and `seventh`. When you add to the schema,
add the new setting there too and work the expected numbers out by hand in the test's comments
(`tests/php/ConfigRulesetTest.php`).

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

`.github/workflows/check.yml` runs on every push to `main` and `dev` and on every pull request:

- **Lint:** `php -l` on every PHP file under every maintained PHP (8.4, 8.5, 8.6), and JSON syntax.
- **PHPStan** at level 5 on PHP 8.4 (`phpstan.neon.dist`; a local `phpstan.neon` may override it).
- **Tests** on the oldest supported versions (PHP 8.4 with MariaDB 10.11 and with MySQL 8.4) and the newest (PHP 8.6
  with MariaDB 12.3 and with MySQL 9.7). A skipped database test fails the job.

### Supported versions

Only versions still maintained upstream are supported; https://endoflife.date tracks them. When one reaches end of
life, raise the minimum in the same change in all of these places: `src/autoload.php` (PHP),
`Database::MIN_MARIADB` and `Database::MIN_MYSQL`, the test matrix in `check.yml`, README and `docs/INSTALL.md`.
- **SonarQube Cloud** (project `Dragonsys_realmforge`), using the `SONAR_TOKEN` repository secret. Automatic analysis
  is off for the project, so the scan runs here only. Coverage is not measured (`sonar.coverage.exclusions`).

## Branches and versions

Work happens on `dev`, in short `feature/`, `fix/`, `docs/` or `chore/` branches merged by pull request. Only releases
go to `main`. Versions follow Semantic Versioning 2.0.0: `src/Version.php` holds the next version with a `-dev`
suffix until it is released.
