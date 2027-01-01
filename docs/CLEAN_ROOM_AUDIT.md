# Clean-room audit

This is the phase 4c audit, done on 2026-12-10 under [CLEAN_ROOM.md](CLEAN_ROOM.md). Every file in `src/`, `config/`,
`database/`, `public/`, `lang/`, `scripts/`, `bin/` and `tests/` was reviewed before the license changed, and this
page records what I found and what I did about it.

## Method

1. **Core parts modelled on bnt-enhanced.** Phase 1 built the router, session, database, scheduler, rate limiter,
   installer and admin sign-in following bnt-enhanced's patterns, as the plan said at the time. I wrote their
   behaviour down in plain prose in [CORE_SPEC.md](CORE_SPEC.md), with no code. Each was then rewritten from that spec
   and the test suite. bnt-enhanced (its source and its repository) was not opened during the spec or the rewrite.
   The rewrites keep the public interface (class and method names the rest of the code calls) and the behaviour the
   tests pin down; their insides are new. The router, for example, now compares paths segment by segment instead of
   building patterns.
2. **Engine files from phases 3 and 4.** They were compared with QM Promisance using only
   [PROMISANCE_NOTES.md](PROMISANCE_NOTES.md), the prose spec written during the phase 2 study. Promisance's source
   was not opened. For each file I asked whether it follows Promisance's structure, meaning its file and function
   split, its one long turn routine, its table and column names, and the quirks and patterns the notes list in
   sections 18 and 19. Sharing a mechanic or a formula doesn't count, because the policy allows that.
3. **Everything else** (front controller, views, text, rulesets, migrations, tests, tooling) was read for anything
   taken from another project, such as copied text, names, data tables or file structure.
4. The originals and my private notes moved out of the repository folder to `../realmforge-reference/` beforehand,
   so build work can't open them by accident.

The full test suite passed after the rewrites (2026-12-10): 103 tests, 765 assertions.

## Rewritten from the spec

| File | Spec section |
|------|--------------|
| `src/Core/Router.php` | [Router](CORE_SPEC.md#router) |
| `src/Core/Session.php` | [Session](CORE_SPEC.md#session) |
| `src/Core/Csrf.php` | [CSRF tokens](CORE_SPEC.md#csrf-tokens) |
| `src/Core/Database.php` | [Database](CORE_SPEC.md#database) |
| `src/Core/Scheduler.php` | [Scheduler](CORE_SPEC.md#scheduler) |
| `src/Controllers/CronController.php` | [Runners](CORE_SPEC.md#runners) |
| `bin/scheduler.php` | [Runners](CORE_SPEC.md#runners) |
| `src/Core/RateLimiter.php` | [Rate limiter](CORE_SPEC.md#rate-limiter) |
| `src/Core/AdminAuth.php` | [Admin sign-in](CORE_SPEC.md#admin-sign-in) |
| `src/Core/Config.php` | [Settings](CORE_SPEC.md#settings) |
| `src/Core/LocalConfig.php` | [Settings](CORE_SPEC.md#settings) |
| `src/Services/Migrator.php` | [Migrations](CORE_SPEC.md#migrations) |
| `src/Controllers/SetupController.php` | [Web installer](CORE_SPEC.md#web-installer) |
| `scripts/migrate.php` | [Command-line tools](CORE_SPEC.md#command-line-tools) |
| `scripts/set_admin_password.php` | [Command-line tools](CORE_SPEC.md#command-line-tools) |

## Engine files compared with Promisance

Compared using [PROMISANCE_NOTES.md](PROMISANCE_NOTES.md) only. Nothing needed rewriting.

| Files | Finding |
|-------|---------|
| `src/Engine/Empire.php`, `EmpireState.php`, `EmpireStore.php` | An empire is a value object of keyed maps (resources, land, units, buildings), stored as one row plus item tables. Promisance keeps one wide row behind a lazy entity base class (notes section 1); section 20 asks for this split |
| `src/Engine/TurnService.php`, `TickContext.php`, `TickReport.php` | Turns accrue with one set-based statement. A tick returns events with named parameters, not numbered slots (section 20) |
| `src/Rulesets/ConfigRuleset.php` | The tick is eight small, overridable steps driven by the ruleset's config, not one long routine. Its order (explore, produce, tax, upkeep, food, growth, decay, unrest) is the usual economy order and differs from section 5: production comes before income, and there's no bank, loan or health step (at the audit; later phases added construction and meter steps) |
| `src/Engine/EmpireService.php`, `MilitaryService.php`, `LandService.php`, `Costs.php`, `Protection.php` | Building, training and land buying follow RealmForge's own rules: building costs no turns, units are trained, and land comes from a shared round-wide stock. None of these exist in that form in Promisance (sections 7, 8). Protection by turns spent is a mechanic (section 3) |
| `src/Engine/Game.php`, `EmpireFamily.php` | RealmForge's own wiring; Promisance uses one page per file with globals (section 19) |
| `src/Rulesets/RulesetInterface.php`, `RulesetSchema.php`, `TurnModel.php`, `InvalidRulesetException.php` | Rules as checked data; Promisance uses constants plus race and era classes (sections 1, 19) |
| `src/Core/Players.php`, `PlayerAuth.php`, `NewsService.php`, `RoundService.php` | Password hashing with a timing-safe dummy check, a new session id at sign-in, rate limits, news as an event key with JSON parameters, rounds as rows. They avoid the patterns of section 19 and the news slots of section 14 |
| `src/Controllers/GameController.php`, `PlayerController.php`, `HomeController.php` | CSRF on every POST, then a redirect; `$_POST` only (section 19 lists the opposite) |

Two points share a *mechanic* with Promisance, and the policy allows both:

- Spending several turns on one focus action (farm, explore and so on) that boosts a normal tick, as Promisance's
  turn routine does (section 5). In RealmForge the actions and their boosts are ruleset config, and there is no
  interruptible mode, no condensed mode, and none of the quirks in section 18.
- The per-turn tick itself, which section 20 keeps as a concept.

No quirk from section 18 is reproduced. The migrations share only plain words with Promisance's schema (section 2):
`users`, `empires`, `turns`, `turns_used`, `score` and `name`. There are no `e_`, `u_` or `n_` column prefixes, and no
`var`, `market`, `lottery` or `empire_effect` tables.

## Reviewed and kept

| Files | Why they stay |
|-------|---------------|
| `src/Core/App.php`, `GameSchedule.php`, `GameFamily.php`, `GameFamilies.php`, `FamilyGame.php`, `RoundHooks.php`, `Web.php`, `Rulesets.php` | RealmForge's own design: the families and the request flow were rewritten in phase 4b |
| `src/Core/View.php`, `Lang.php`, `src/helpers.php`, `src/autoload.php`, `src/Version.php` | Small, generic PHP (an include-based template renderer, a string table, an escaping helper, a class loader); nothing project-specific to copy |
| `src/Controllers/AdminController.php`, `HomeController.php`, `PlayerController.php`, `GameController.php` | RealmForge's own pages and wording |
| `src/Views/**` | RealmForge's own pages and wording; plain HTML forms and tables |
| `public/index.php`, `public/router.php`, `public/setup/index.php`, `public/.htaccess`, `.htaccess`, `public/assets/css/site.css` | Standard front-controller wiring and a stylesheet written for RealmForge |
| `config/config.php`, `config/families.php` | RealmForge's own settings |
| `tests/rulesets/*.php` | Made-up numbers and an identity in original wording; no names, text or data tables from the originals. The five identity-only game rulesets audited here moved to the add-ons repository in phase 8b |
| `rulesets/hearthvale/**` (called `rulesets/demo` until 0.7.0) | Added in phase 8b: RealmForge's own example ruleset, its numbers from `tests/rulesets/test.php` and its wording written new |
| `rulesets/reedmere/**` | RealmForge's own Orders demo ruleset: a delta, houses, units and wording written new for it, with no names, places, text or data from any original game |
| `rulesets/brackenmoor/**` | RealmForge's own Saga demo ruleset: a moorland hamlet, its callings, items, monsters and places, and wording written new for it, with no names, places, text or data from Legend of the Green Dragon or any other original game |
| `lang/engine/en.php` | RealmForge's own wording |
| `database/migrations/**` | RealmForge's own schema; see the engine section for the comparison with Promisance's tables |
| `tests/**` | Tests and the test runner were written for RealmForge's own behaviour |
| `.github/workflows/check.yml`, `phpstan.neon.dist`, `sonar-project.properties`, `.gitignore`, `.gitattributes` | Tooling configuration |

## Outcome

Nothing left in the repository was copied or translated from QM Promisance, bnt-enhanced or any original game. The
mechanics and formulas the rulesets use are reimplemented as rules, which the policy allows. With the audit done, the
license changed to Creative Commons BY-NC-SA 4.0 or later ([LICENSE](../LICENSE)).

Files added after phase 8b are written under the same policy ([CLEAN_ROOM.md](CLEAN_ROOM.md)) and are not listed here.
