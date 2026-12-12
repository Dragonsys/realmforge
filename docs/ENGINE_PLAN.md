# RealmForge engine: plan for the releases after 0.1.0

Status: agreed, written 2026-12-11 (#50). 0.2.0 (parts 1-5) was released on 2026-12-12; 0.3.0 is next. RealmForge
0.1.0 ships a complete empire engine, and the `demo` ruleset
uses every part of it. The game rulesets in [Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules) need more,
and their `docs/ENGINE_CHANGES.md` (items 5-31) lists it, ruleset by ruleset. This page turns that list into engine
releases: what goes into each, in which parts, and what the engine offers for each item. The item numbers are the
add-ons' numbers.

- [Principles](#principles)
- [The releases at a glance](#the-releases-at-a-glance)
- [0.2.0: the hooks every ruleset needs](#020-the-hooks-every-ruleset-needs)
- [0.3.0: economy, diplomacy and management](#030-economy-diplomacy-and-management)
- [0.4.0: pace, round shapes and module reach](#040-pace-round-shapes-and-module-reach)
- [Later](#later)
- [Decisions](#decisions)

## Principles

- **General features, not game features.** Each item becomes a config setting, a hook or a service any ruleset can
  use. Game rules stay in the rulesets' own classes (the add-ons list what each builds itself).
- **Nothing changes without the setting.** A ruleset that leaves a new setting out plays exactly as on 0.1. The `demo`
  ruleset gains a small use of each new setting, so it keeps using every part of the engine, and the made-up `test`
  ruleset gains the cases the tests need.
- **Hooks have defaults.** Every new `RulesetInterface` method is implemented in `ConfigRuleset` to keep today's
  behaviour, so a ruleset class overrides only what differs.
- **One transaction per action**, as now. New actions, the daily and nightly runs and queued work all lock the empires
  they change.
- **Repeatable randomness.** Every hook that may roll dice gets the engine's `Random` source, so tests pass a fixed one.
- **A release per theme, in parts.** Each part is one issue and one PR into `dev`, with tests, docs (RULESETS.md, the
  changelog) and a page or API action for anything a player does. A release goes out when its parts are done and the
  docs are reviewed.
- **Engine ranges.** A ruleset tested on several engine versions names them all (`^0.1 || ^0.2`). Breaking changes to
  `RulesetInterface` are allowed before 1.0, but each is listed in the changelog with what a ruleset class must change.

## The releases at a glance

| Release | Theme | Items | Unblocks |
|---------|-------|-------|----------|
| **0.2.0** | The hooks every ruleset needs | 8, 22, 28, 10, 11, 14, 15, 6, 16, 5, 7 | `baronies`' full version; the first playable `sovereign`; most of `seventh` and `cornerkings`' actions |
| **0.3.0** | Economy, diplomacy and management | 9, 17, 18, 19, 20, 21, 13, 23, 24 | The first playable `glassfalcon` and `shires`; `sovereign` and `baronies` complete |
| **0.4.0** | Pace, round shapes and module reach | 12, 25, 26, 27, 29 | The first playable `cornerkings` and `seventh`; the casino and lottery modules |
| Later | Play between servers | 30, and what is left of 31 | Group attacks and nations |

The order follows the add-ons' suggested order. Items 8, 10, 11, 14 and 16 are needed by four or more rulesets, so
they come first. `baronies` is already playable, and its next needs (5, 7, 8, 14, 15) all fit in 0.2.0. Item 31's
smaller things are picked up in whichever part touches the same code.

## 0.2.0: the hooks every ruleset needs

Five parts, in this order, because later parts use the earlier ones (the random source, the modifier names, ruleset
actions).

### Part 1: randomness, output hooks, meters and modifiers (items 8, 22, 28)

Done in [#52](https://github.com/Dragonsys/realmforge/issues/52); the notes below say where it differs from the plan.

- **Random source** (8). `TickContext` carries the engine's `Random`; the battle and op hooks get it in parts 3 and 4,
  the actions of part 2 and the daily run in part 2. Tests pass a fixed one.
- **Output hook** (8). `landOutput(EmpireState $s, string $landType, array $produces, TickContext $c): array`, called
  by `produce()` for each land type; the default returns `$produces`. Rulesets stop copying the production loop.
- **Meters** (8). A `meters` config section: key, start, min, max, a drift toward a value each tick, and changes in
  a hungry or unpaid tick. Stored per empire, shown on the status page and in the API, changed by focus actions and
  battle outcomes (ops in part 4). A meter may be named as the source of the unrest level (`unrest.meter` with
  thresholds), and part 3's `morale()` hook may read one.
- **Paid actions** (8). Focus actions may cost resources as well as turns, and may change a meter or add timed
  effects (paying to lift support or morale). Actions that cost no turn are part 2's ruleset actions.
- **Additive bonuses** (22). Alongside the multipliers, modifiers with a `+` key add: `+attacks`, `+ops`, `+turns`,
  and ruleset-named stats. `modifier()` keeps returning the product; a new `bonus()` returns the sum.
- **New modifier names** (22): `wage`, `decay.<resource>` and `price.<resource>` (`wage` and `decay` may be 0). The
  per-unit names `attack.<unit>` and `defence.<unit>` come with part 3, and `magic_defence`, `magic.<group>` and
  `exposure` with part 4, the parts that read them.
- **Daily limits per empire** (22). `combat.max_attacks` and a new `op_limits` section (`per_day`, with `exempt` ops)
  are read through each empire's `+attacks` and `+ops`. Each empire's `+turns` is saved with it and handed out by the
  daily run, so the turn accrual stays one set-based update.
- **Optional sections and limited units** (28). `population` and `unrest` may be left out, as `land`, `units` and
  `buildings` may: the tick skips feeding, growth, tax and unrest, and the pages hide them. Units get `buyable: false`
  and `max`; a `military.buy` switch turns off buying; land may be released for nothing (`release` on a land type).

### Part 2: ruleset actions, pages, and the daily and nightly runs (items 10, 11)

Done in [#54](https://github.com/Dragonsys/realmforge/issues/54). Where it differs from the plan:

- The API action is `act` (`action`, `target`, `item`, `amount`), posted from pages to `/empire/act/act`. Actions are
  offered on an Actions page, or on `/empire/actions/<page>` when an action names a page; a ruleset template
  `empire/actions-<page>` replaces the engine's form for that page.
- Actions from config alone (`gives`, `meters`, `effects`, `news`) need no class.
- `daily()` also gets the dice, and the engine runs each of its items in its own transaction. Its world is the same
  `World` as the tick's. Total net worth comes with 0.3.0's pools, and the round end with 0.4.0.
- Pages and timed tasks come through an optional interface, `RulesetPages`. Timed tasks are new for modules as well
  as rulesets, so the module system has none to share yet.

- **Ruleset actions** (10). `rulesetActions(): array` declares each action: key, parameters (an optional target
  empire, an item, an amount), a cost in turns (fixed or a range) and resources, and the page it is offered on.
  `perform(string $key, EmpireState $self, ?EmpireState $target, array $params, ActionContext $c): ActionResult` returns
  new states for both sides, private notices for each (the target told or not who did it), public news, timed effects
  and, from 0.4.0, a round end.
- The engine checks and pays the cost, locks both empires in one transaction, applies protection, round and target
  checks, offers the action at `/empire/act/{action}` and in the API (`act`), and lets the ruleset give the page a
  template.
- **Queued actions** (10). An action may be queued until the next nightly run or a set time, and is resolved there
  with both states, before incomes.
- **Routes and timed tasks for a ruleset class** (10), as modules have, for pages that are not actions (a research
  status page, a bond market). This uses the module system's `ModuleRoutes` and scheduler registration.
- **Round-wide numbers** (11). A `world` value on `TickContext`: the number of empires, totals per land type, unit and
  job, average land and score, total net worth, and the round pools of 0.3.0. Worked out once per batch and cached.
- **A daily run that sees every empire** (11). `daily(array $world, array $empires): array` returns changes for each
  empire (states, timed effects, flags, notices). The scheduler runs it in batches. `dailyReset()` becomes the default
  `daily()`, so `daily_prize` keeps working.
- **A nightly run** (11) at a set hour: a `nightly()` step for every empire, run like ContinuousWithActions' economy
  tick, with `TickContext` saying so. Its events are kept as that empire's report and shown once at its next visit
  (item 31's "since your last visit" report comes with it).

### Part 3: battles and attack types (items 14, 15, 6)

Done in [#56](https://github.com/Dragonsys/realmforge/issues/56). Where it differs from the plan:

- `attackPower()` keeps its signature, since ruleset classes already override it; `defencePower()` gets the units
  fighting, and `fight()` covers whatever else needs them.
- The morale hook is `battleMorale()`, so it does not clash with a ruleset's own `morale()`.
- The defence against one attack type is the modifier `against.<attack type>`.
- `battleOutcome()` keeps its signature too: for an attack with no battle, the dice come as `roll` in the battle.

- **The defender's side** (14). `defencePower($type, $power, $attacker, $defender, $units)`, mirroring
  `attackPower()`, which also gains the units sent and the defender's units. Defence modifiers see the attack type, so
  forts can count only against the regular attack.
- **Morale** (14). A `morale(EmpireState $s): float` hook both sides use; the default reads `combat.morale` by unrest
  level as now. A ruleset may base it on a meter.
- **Per-unit detail** (14). `attack.<unit>` and `defence.<unit>` modifiers, building modifiers that scale with the
  number owned (`per_building`), and unit settings `loss_weight` (0 for units only named units can hurt), `escort`
  (one of unit Y per N sent; the rest stay home) and `first_strike` rounds.
- **Fronts** (14). `combat.fronts`: groups of units that fight each other, with a `win` rule ("most fronts"). Without
  it, one battle as now.
- **Extra defenders** (14). A hook that adds defenders before the battle (a draft) and settles them afterwards.
- **Replacing the battle** (14). `fight()` on the ruleset, returning the same battle result, for a ruleset that needs
  more than the settings above. The default calls `Engine\Battle`.
- **Attacks without a battle** (15). An attack type with `battle: false` sends no units; `battleOutcome` gets an empty
  battle, the random source and may change the attacker too (a backfire).
- **More attack-type options** (15): `cost` in resources, `consumes` (an item or unit used up), `daily` (a cap per
  type), `allies: false` (no treaty help), `counts: false` (outside the daily caps), `in_protection: true`, and a
  setting that lets an empire leave protection early.
- **Loss threshold** (6, optional). A `retreat` share on `combat` or an attack type: fight in small slices until
  either side's losses reach it. Cheap here, since part 3 already reworks the battle loop.

### Part 4: ops (item 16)

Done in [#62](https://github.com/Dragonsys/realmforge/issues/62). Where it differs from the plan:

- The defence modifiers are `covert_defence` and `magic_defence`, and the strength with one group is
  `covert.<group>` or `magic.<group>`.
- An op has one `group`; an op in every book is one with no group, or one the ruleset allows through `mayCast()`.
- The engine stores the op tier (`EmpireState::$opTier`) and checks it; the ruleset raises or lowers it.
- `dispel` ends the timed effects an enemy set: the engine now marks those in `empire_effects.hostile`.

- **Modifier names:** `magic_defence`, `magic.<group>` and `exposure`.
- **Hooks.** `opChance($op, $ratio, $caster, $target)` sets the chance and whether a failed caster is revealed;
  `opOutcome($op, $success, $ratio, $caster, $target)` returns new states, effects and notices, like `battleOutcome`.
- **More built-in effects:** `population` and `workers` as targets of steal and destroy; `grant` (the caster gains);
  `dispel` (removes hostile timed effects); a meter or unrest step up or down; reveal `treaties`.
- **Costs and agents.** An op may cost population; its `agent` may name a job.
- **Limits and timing:** `delay_minutes`, `daily_per_target`, `in_protection`, and a chance preview in bands, built
  on `ratio()`.
- **Spell books.** A `group` on each op, a setting for how many groups an empire may learn (changed by `+books`), a
  page to learn them for good, and a `mayCast(EmpireState, $op)` hook like `mayTrain`.
- **Tiers.** Ops learned in order, unlocked by the ruleset (an action of part 2), with a tier that can be lost, stored
  per empire.

### Part 5: empire settings and changing land (items 5, 7)

Done in [#64](https://github.com/Dragonsys/realmforge/issues/64). Where it differs from the plan:

- A `mix` takes each target's full-rate amount from `produces` (a foundry's soldiers or gold), times its share.
- A choice's options carry their own modifiers, so a specialisation needs no class.
- Abandoning land was already there: a land type with `release` may be given up (`release_land`).
- Unsettled land is not counted in an empire's land until it has a type.

- **Empire settings** (5). An `empire_settings` config section with three kinds: **shares** (named targets, each
  0-100%, adding up to at most 100%, the rest going to a named default), **rates** (one number within bounds) and
  **one-time choices** (a pick that can't be undone). Stored per empire, set on a settings page and through the API
  like the tax rate, checked by a `validateSetting()` hook, and read in `produce()` and `modifier()`. A `mix` on a
  land type, building or job splits its output by a share setting.
- **Changing land's type** (7). An action effect `convert`: `from`, `to` (a type, or the player's choice), a `share`
  or `acres` per use, and a `cost`. Waste land is a land type like any other.
- **Land waiting for a type** (7). A store of unsettled acres per empire, with a page to give them types; an attack
  type option `captured: unsettled` sends captured land there.
- **Abandoning land** (7): an action that gives up acres of a type.

**When 0.2.0 is done**, `baronies` can have its foundry mix, waste land and clean-up, missiles, carriers and bombers,
support and morale as meters, and raids that bring no treaty help. `sovereign` has its actions, overnight income,
three-front invasions and superweapons. The release notes list what each changed hook means for a ruleset class.

## 0.3.0: economy, diplomacy and management

Planned in outline; each item gets its design when 0.2.0 is out.

- **Raiders, round pools and bank pieces** (9). Neutral raider camps the engine runs (an army and loot, refilled on a
  schedule, striking at random or back); a round pool that ticks pay into and the daily run shares out; a free action
  that moves one resource into another, timed holdings that pay after a term, and interest on a schedule.
- **Uneven treaties** (17). Roles with settings per role, tribute, limit groups, `treatyModifiers()` with partner
  summaries on `TickContext`, `shares` of a partner's action, `blocks_defend` and `requires`, `defend` by unit,
  custom treaties within bounds, trade only between partners, and one sworn enemy at a time.
- **Trade and protection** (18). Units in deals and listings; `protection.blocks` (attack, ops, trade, aid); an
  `onTransfer()` hook; a time window for the land market's cap in ContinuousWithActions.
- **Workers** (19). A service, page and API action to hire and fire; workers trimmed when people are lost; optional
  skill per job.
- **Building queue** (20). `build_turns`, `construction.slots`, `acres` per building, and demolishing with a refund.
- **Upkeep debt** (21). A due share, interest on the rest, a pay-debt page and auto-pay.
- **Management that uses a turn or a day** (13). A turn or day-slot cost per service (`build`, `train`, `trade`, `aid`,
  `treaty`), WorldCalendar plans that carry a batch, and a `days` cost that fills several slots.
- **Daily titles** (23). Several daily categories, a minimum to qualify, a holder with timed effects, a points tally,
  and rounds ranked by points.
- **Net worth and ranking columns** (24). A `networth()` hook, stored and ranked like score, and `rankingColumns()`.

## 0.4.0: pace, round shapes and module reach

- **A daily clock** (12). Pace options for DailyTurns, or a `DailyClock` turn model: refill once a day, nothing
  banked, no economy tick per spend (the nightly run does it), costs in minutes or ranges, and a clock display.
- **Rounds that players end** (25). `endRound($winner, $reason)` from an action result; a hook when N or fewer empires
  remain; closing joining below N; rounds that end on a set day of the month.
- **Defeat, death and starting over** (26). Empire states `dead` and a ruleset-named `out`, hidden from target lists;
  a hook for what an empire comes back with; abdicating; deleting idle empires after a set number of days.
- **Offers and random events** (27). Offers posted to an empire with a price and an expiry, and round-wide events once
  a game year.
- **Modules that change an empire** (29). A host API for modules (stake, bet cap, cost, `settle()` inside the empire's
  transaction, state between moves, the random source) and the hook points `empire.turn_ended` and `round.daily`. This
  raises the module API to version 2; modules on version 1 keep working.

## Later

- **Group attacks and nations** (30) come with play between servers (phase 13 of
  [REALMFORGE_PLAN.md](REALMFORGE_PLAN.md)).
- **Smaller things** (31): number fields that take "3K", "6M", "50%" and "max"; news switches; anonymous messages;
  effects counted in the target's turns; a dry-run tick for forecasts. Each is picked up when its code is touched.

## Decisions

Decided 2026-12-11, before the parts that need them:

1. **Ruleset routes and timed tasks (part 2): yes.** A ruleset class gets routes and timed tasks the way a module
   does, for pages that are not actions. Every other page a player acts on stays an action.
2. **`daily()` in place of `dailyReset()` (part 2): yes.** A breaking change to `RulesetInterface`; `ConfigRuleset`
   keeps the old behaviour, so only classes that override `dailyReset()` must change. The release notes say how.
3. **Meters and the unrest ladder (part 1): both.** A meter may drive the unrest level, or replace the ladder for a
   ruleset; the ladder stays the default.
4. **Replacing the battle outright (part 3): yes.** `fight()` is offered for what the settings miss; the settings
   cover every listed need, and the engine still checks the result's shape.
5. **Module API 2 (0.4.0): yes.** The host API raises the module API to version 2, and version 1 modules still load.
