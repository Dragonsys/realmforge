# Changelog

All notable changes to Realmforge. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
versions follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased] - 0.1.0-dev

### Added

- Phase 1, the engine skeleton ([#1](https://github.com/Dragonsys/realmforge/issues/1)):
  - Project layout, GPL v2 license, PSR-4 autoloader, no third-party dependencies.
  - Supported versions are the ones still maintained upstream: PHP 8.4+, MariaDB 10.11+, MySQL 8.4+. The installer
    refuses an older database server and the admin page warns about one.
  - Settings in layers: defaults in `config/config.php`, this server's `config/local.php`, then environment variables.
  - MySQL/MariaDB database layer: PDO with real prepared statements, utf8mb4, strict SQL mode, UTC, and a
    `transaction()` helper that commits or rolls back a whole action.
  - Router with path parameters, 404 and 405; sessions with Secure, HttpOnly, SameSite=Lax cookies (an opt-out
    for plain-HTTP test sites); CSRF tokens; templates with
    escaping and per-ruleset overrides; security headers with a strict Content-Security-Policy.
  - Migrations runner: engine migrations, then the chosen ruleset's, recorded with checksums.
  - Web installer at `/setup/`: database, choice of game, admin password; creates a cron key; refuses a database that
    has tables; deletes itself afterwards.
  - Scheduler with row locks and catch-up, run by `/webcron.php`, `bin/scheduler.php` or page loads.
  - Admin panel: rate-limited sign-in, migrations, scheduler status and "run now".
  - Identity files for the four rulesets: Ashen Baronies, The Glass Falcon, Sovereign Stars, Shires of Arcady.
  - Test runner with unit, database and end-to-end install tests; GitHub Actions (lint on PHP 8.4 to 8.6, PHPStan,
    tests on the oldest and newest PHP against the oldest and newest MariaDB and MySQL) and SonarQube Cloud.
- Phase 2, the Promisance study ([#3](https://github.com/Dragonsys/realmforge/issues/3)):
  [docs/PROMISANCE_NOTES.md](PROMISANCE_NOTES.md) maps QM Promisance 4.81: files, tables, the per-turn tick, the
  scheduler, economy, markets, bank, lottery, combat, magic, races, eras, units, buildings, clans, accounts and rounds,
  with formulas and `file:line` references; its bugs and unsafe patterns; and what to keep, change or drop for
  Realmforge and the `barren` ruleset.
- Phase 3, the engine contract ([#5](https://github.com/Dragonsys/realmforge/issues/5)):
  - `RulesetInterface`: what the engine asks of a game. That covers its identity, turn model and pace; its resources,
    land, buildings, units, workers, races and focus actions; its attack types, covert ops and spells, treaties and
    unrest ladder; and the hooks for a new empire, a tick, the score and the daily reset.
  - `RulesetSchema` checks a ruleset file and names every problem by its config path. The `pace` it needs depends on
    the turn model.
  - `ConfigRuleset` runs a whole game from its config file. A tick is a pure calculation on an `EmpireState`: explore,
    produce, tax, upkeep, food, growth, decay, unrest. Modifiers come from the race, the buildings owned and the
    turn's focus action. It also checks building prerequisites, exclusions, race-only buildings and units, and the
    score.
  - A `test` ruleset with made-up numbers (`tests/rulesets/test.php`) for every engine test, and unit tests that work
    each tick formula out by hand.
  - [docs/DEVELOPMENT.md](DEVELOPMENT.md#writing-a-ruleset) explains how to write a ruleset.
- The plan now builds the engine first: an engine contract and a `test` ruleset, then the engine core, the three
  turn models, combat and covert ops, diplomacy and markets, rounds and admin, and only then the four rulesets. From
  reading the original games' manuals: treaties replace Promisance's clans, a shared land market joins exploring in
  the engine, each ruleset sets its own pace, and the `solar` and `arcadia` turn models are marked as new designs.
