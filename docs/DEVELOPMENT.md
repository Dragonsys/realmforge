# Development

How the code is laid out, how to add to it, and how to test it. Plain PHP 8.4+ and MySQL/MariaDB: no framework, no
Composer, no third-party packages. The design and the build order are in [REALMFORGE_PLAN.md](REALMFORGE_PLAN.md).

- [Directory structure](#directory-structure)
- [How a request is handled](#how-a-request-is-handled)
- [Rules for the code](#rules-for-the-code)
- [Database changes](#database-changes)
- [Timed tasks](#timed-tasks)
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
│   ├── local.php          # this server's settings, written by the installer; not in git
│   └── rulesets/          # one file per game: every game number lives there
├── database/migrations/
│   ├── engine/            # engine tables, applied first (0001_core.sql, ...)
│   └── <ruleset>/         # that ruleset's tables, prefixed with its name
├── docs/                  # plan, Promisance study notes, install and development guides, changelog
├── public/                # the web root: index.php, router.php (built-in server), setup/ (installer), assets/
├── scripts/               # migrate.php, set_admin_password.php
├── src/
│   ├── autoload.php       # PSR-4 autoloader for the Realmforge\ namespace
│   ├── Core/              # App (request wiring), Config, Database, Router, Session, Csrf, View, Scheduler,
│   │                      #   GameSchedule (the task list), RateLimiter, AdminAuth, Rulesets
│   ├── Controllers/       # web pages
│   ├── Services/          # Migrator; the engine services arrive in phase 3
│   ├── Engine/            # ruleset-agnostic game services (phase 3 on)
│   ├── Rulesets/          # one folder per ruleset, with optional Views/ that override src/Views/
│   └── Views/             # PHP templates
├── tests/
│   ├── run.php            # the test runner
│   └── php/               # *Test.php, TestCase, DbTestCase, HttpServer
└── vendor-src/            # not in git: QM Promisance 4.81 as a read-only reference (see below)
```

`vendor-src/qmpromisance/` holds the original QM Promisance 4.81 (`qmprom4_81.tar.bz2` from
https://sourceforge.net/projects/qmpromisance/, unpacked). Git ignores it; download it there yourself to follow the
`file:line` references in [PROMISANCE_NOTES.md](PROMISANCE_NOTES.md). Never edit it: port from it into `src/`.

## How a request is handled

`public/index.php` loads the settings (`Config::load()`) and hands the request to `Core\App`, which:

1. sends a server with no database settings, or an empty database, to the installer at `/setup/`;
2. answers `/webcron.php` before anything else;
3. runs due timed tasks, if page loads are allowed to;
4. builds the controllers, registers the routes and dispatches.

Controllers check input, call a service and render a view. Game rules live in services, so the web pages, the
future JSON API and the scheduler share them.

## Rules for the code

- `declare(strict_types=1)` in every PHP file; typed properties, parameters and returns.
- **Rules are data:** formulas, unit stats, land types, spells and prices go in `config/rulesets/<name>.php`, never in
  services.
- **One transaction per action:** wrap every turn, tick or action in `$db->transaction(fn(Database $db) => ...)`. It
  commits when the callback returns and rolls back when it throws; a nested call joins the outer transaction.
- **SQL:** MySQL/MariaDB only, through `Database::query()` and friends with bound parameters. Code copied from
  bnt-enhanced (PostgreSQL) must be translated: no `ILIKE`, `RETURNING`, `::casts` or `ON CONFLICT`; use
  `INSERT ... ON DUPLICATE KEY UPDATE` and `LAST_INSERT_ID()`.
- **Views:** escape every printed value with `e()`. The pages send a strict Content-Security-Policy, so no inline
  `<script>` or `style=""`: put styles in `public/assets/css/` and scripts in `public/assets/js/`.
- **Forms:** every POST form carries `$csrf->field()`, and every POST handler checks `$csrf->validRequest()`.
- **No original IP:** no names, text, art or data from the original door games; all wording is new.
- Code ported from QM Promisance keeps its copyright notice.

## Database changes

Add a new file; never edit one that has been released (servers record each file's checksum, and Admin flags a file
that changed after it was applied).

- Engine tables: `database/migrations/engine/NNNN_what.sql`. Ruleset tables: `database/migrations/<ruleset>/NNNN_what.sql`,
  with table names prefixed by the ruleset (`falcon_eye_holders`).
- The first comment line is the summary Admin shows.
- End each statement with `;` at the end of a line. MySQL commits DDL at once, so a migration cannot roll back as a
  whole: write it so it can run again after a failure (`CREATE TABLE IF NOT EXISTS`, and so on).

## Timed tasks

Register tasks in `Core\GameSchedule::build()`:

```php
$scheduler->register('turns', function (int $cycles) use ($db): string {
    // $cycles: how many intervals are due (more than 1 when cron was down); catch up in one go
    return "gave turns for $cycles intervals";
}, 10);   // every 10 minutes
```

A task runs inside one transaction with its clock update, holding its row lock, so two runners never run it at
once and a failure leaves no half-done work.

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
