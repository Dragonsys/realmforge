# RealmForge engine: plan for the releases after 0.1.0

Status: agreed, written 2026-12-11 (#50). 0.2.0 (parts 1-5) was released on 2026-12-12, and 0.3.0
(parts 1-8, designed in [#87](https://github.com/Dragonsys/realmforge/issues/87)) on 2026-12-14, followed by 0.3.1 (doc
fixes) the same day. 0.4.0, designed in seven parts
([#133](https://github.com/Dragonsys/realmforge/issues/133)), was released on 2026-12-16. 0.5.0 followed on 2026-12-20
with land and acre names ([#171](https://github.com/Dragonsys/realmforge/issues/171)), images and maps
([#70](https://github.com/Dragonsys/realmforge/issues/70), in four batches: images for rulesets and for modules, the map,
and the map's rules), the admin's player editor
([#177](https://github.com/Dragonsys/realmforge/issues/177)), players as admins
([#203](https://github.com/Dragonsys/realmforge/issues/203)), restoring a backup
([#178](https://github.com/Dragonsys/realmforge/issues/178)), the public game list
([#72](https://github.com/Dragonsys/realmforge/issues/72), [#199](https://github.com/Dragonsys/realmforge/issues/199)) and
the engine's own branding ([#204](https://github.com/Dragonsys/realmforge/issues/204)), all built (the changelog has the
rest). 0.6.0 came on 2026-12-21 with computer players
([#73](https://github.com/Dragonsys/realmforge/issues/73), with [#223](https://github.com/Dragonsys/realmforge/issues/223),
[#225](https://github.com/Dragonsys/realmforge/issues/225), [#227](https://github.com/Dragonsys/realmforge/issues/227),
[#232](https://github.com/Dragonsys/realmforge/issues/232) and [#235](https://github.com/Dragonsys/realmforge/issues/235)),
nations ([#228](https://github.com/Dragonsys/realmforge/issues/228)), group attacks
([#229](https://github.com/Dragonsys/realmforge/issues/229)), names for rounds
([#230](https://github.com/Dragonsys/realmforge/issues/230)), web paths a ruleset names
([#206](https://github.com/Dragonsys/realmforge/issues/206)), the game list's player counts and instant updates
([#282](https://github.com/Dragonsys/realmforge/issues/282)) and the fixes
[#231](https://github.com/Dragonsys/realmforge/issues/231) and [#236](https://github.com/Dragonsys/realmforge/issues/236),
all built. 0.7.0 came on 2026-12-29 with the Orders family
([#239](https://github.com/Dragonsys/realmforge/issues/239), designed in [ORDERS_PLAN.md](ORDERS_PLAN.md) and built in
[#246](https://github.com/Dragonsys/realmforge/issues/246) to [#249](https://github.com/Dragonsys/realmforge/issues/249),
[#324](https://github.com/Dragonsys/realmforge/issues/324), [#326](https://github.com/Dragonsys/realmforge/issues/326) and
[#337](https://github.com/Dragonsys/realmforge/issues/337) to [#343](https://github.com/Dragonsys/realmforge/issues/343)),
its computer players ([#333](https://github.com/Dragonsys/realmforge/issues/333), [#335](https://github.com/Dragonsys/realmforge/issues/335),
[#336](https://github.com/Dragonsys/realmforge/issues/336)), a game family switch ([#312](https://github.com/Dragonsys/realmforge/issues/312)),
Reedmere, the Orders family's demo game ([#313](https://github.com/Dragonsys/realmforge/issues/313), [#331](https://github.com/Dragonsys/realmforge/issues/331)),
the example ruleset renamed `hearthvale` ([#318](https://github.com/Dragonsys/realmforge/issues/318)), rulesets and modules that
decide for themselves whether they suit the engine ([#327](https://github.com/Dragonsys/realmforge/issues/327)) and several smaller hooks
for rulesets, all built. 0.8.0 came on 2026-12-31 with the Saga family's base
([#241](https://github.com/Dragonsys/realmforge/issues/241), built in [#256](https://github.com/Dragonsys/realmforge/issues/256)
to [#258](https://github.com/Dragonsys/realmforge/issues/258), designed in [SAGA_PLAN.md](SAGA_PLAN.md)), Brackenmoor, its demo
game ([#315](https://github.com/Dragonsys/realmforge/issues/315)), and two engine features beside it: a narrower choice of places
for an Orders order ([#359](https://github.com/Dragonsys/realmforge/issues/359)) and a line on the Hall of Fame that says how a round
ended ([#366](https://github.com/Dragonsys/realmforge/issues/366)), all built.

RealmForge 0.1.0 shipped a complete empire engine, and the `hearthvale` ruleset (called "the demo" in the parts below that were
written before it was renamed) uses every part of it. The game rulesets in
[Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules) need more, and their `docs/ENGINE_CHANGES.md` (items
5-31) lists what they need, ruleset by ruleset. This page turns that list into engine releases, saying what goes into each one,
in which parts, and what the engine offers for each item. The item numbers are the add-ons' numbers.

- [Principles](#principles)
- [The releases at a glance](#the-releases-at-a-glance)
- [0.2.0: the hooks every ruleset needs](#020-the-hooks-every-ruleset-needs)
- [0.3.0: economy, diplomacy and management](#030-economy-diplomacy-and-management)
- [0.4.0: pace, round shapes and module reach](#040-pace-round-shapes-and-module-reach)
- [0.5.0: names, images and maps](#050-names-images-and-maps)
- [0.6.0: computer players, nations and paths](#060-computer-players-nations-and-paths)
- [0.7.0: the Orders family](#070-the-orders-family)
- [0.8.0: the Saga base](#080-the-saga-base)
- [Later](#later)
- [Decisions](#decisions)

## Principles

- **General features, not game features.** Each item becomes a config setting, a hook or a service any ruleset can
  use. Game rules stay in the rulesets' own classes (the add-ons list what each builds itself).
- **Nothing changes without the setting.** A ruleset that leaves a new setting out plays exactly as on 0.1. The `hearthvale`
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
- **Engine ranges.** A ruleset tested on several engine versions names them all (`^0.1 || ^0.2`), and since 0.7.0 a module names its range the same way. Breaking changes to
  `RulesetInterface` are allowed before 1.0, but each is listed in the changelog with what a ruleset class must change.

## The releases at a glance

| Release | Theme | Items | Unblocks |
|---------|-------|-------|----------|
| **0.2.0** | The hooks every ruleset needs | 8, 22, 28, 10, 11, 14, 15, 6, 16, 5, 7 | `baronies`' full version; the first playable `sovereign`; most of `seventh` and `cornerkings`' actions |
| **0.3.0** | Economy, diplomacy and management | 24, 19, 20, 21, 9, 17, 18, 13, 23; issues #76-#80, #86 | The first playable `glassfalcon` and `shires`; `sovereign` and `baronies` complete except for 0.4.0's items |
| **0.4.0** | Pace, round shapes and module reach | 12, 26, 25, 27, 29; issues #60, #84, #85, #92, #58, #59, #100, #74, #71, #75, #61, #81 | The first playable `cornerkings` and `seventh`; the casino and lottery modules |
| **0.5.0** | Names, images and maps (released 2026-12-20) | issues #171, #70, #177, #203, #178, #72, #199, #204, and #207, #209, #211, #188, #189, #197 | Rulesets with pictures; map games (sectors, hex and grid battlefields), and Traders' sectors |
| **0.6.0** | Computer players, nations and paths (released 2026-12-21) | issues #73, #223, #225, #227, #232, #235 (computer players), #228 (nations), #229 (group attacks), #230, #206, #282, and the fixes #231, #236 | Small games with rivals from the start; alliances that elect leaders and fight together; a game's own page addresses |
| **0.7.0** | The Orders family (released 2026-12-29) | issues #239, #245-#249, #324, #326, #337, #338, #343, #346, #348, #349, #351, #353, #358, #364, #365, #374 (the family), #333, #335, #336 (its computer players), #312, #313, #331, #318, #363 (family switch, demos, rename), #327, and #290, #291, #299, #300, #303, #304, #307, #352, #360, #367, #369, #373, #377, #379, #380 | Sealed-order games settled together at a fixed hour; a server that can switch families; rulesets and modules that name the engine they suit |
| **0.8.0** | The Saga base (released 2026-12-31) | issues #241, #256, #257, #258 (the family), #315 (its demo), #359 and #366 (an Orders hook and the Hall of Fame's line on how a round ended), and #387 (Tabletop dropped from the docs) | Character RPGs: a round of characters who walk between places, wear gear, shop, bank and fight; Saga parity and the LotGD-style `wyrm` game on top of it |
| Later | Play between servers | 30 (nations and group attacks on one server were built in 0.6.0), and what is left of 31 | Nations and group attacks between servers |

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
- **Meters** (8). A `meters` config section gives each meter a key, a start, a min and a max, a drift toward a value
  each tick, and changes in a hungry or unpaid tick. Meters are stored per empire, shown on the status page and in the
  API, and changed by focus actions and battle outcomes (ops in part 4). A meter may be named as the source of the
  unrest level (`unrest.meter` with thresholds), and part 3's `morale()` hook may read one.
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
  and `max`, a `military.buy` switch turns off buying, and land may be released for nothing (`release` on a land type).

### Part 2: ruleset actions, pages, and the daily and nightly runs (items 10, 11)

Done in [#54](https://github.com/Dragonsys/realmforge/issues/54). Where it differs from the plan:

- The API action is `act` (`action`, `target`, `item`, `amount`), posted from pages to `/empire/act/act`. Actions are
  offered on an Actions page, or on `/empire/actions/<page>` when an action names a page; a ruleset template
  `empire/actions-<page>` replaces the engine's form for that page.
- Actions from config alone (`gives`, `meters`, `effects`, `news`) need no class.
- `daily()` also gets the dice, and the engine runs each of its items in its own transaction. Its world is the same
  `World` as the tick's. Total net worth came with 0.3.0 part 1 and the round pools with part 3; the round end came
  with 0.4.0.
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
  job, average land and score, total net worth, and the round pools of 0.3.0. The engine works it out once per batch
  and caches it.
- **A daily run that sees every empire** (11). `daily(array $world, array $empires): array` returns changes for each
  empire (states, timed effects, flags, notices). The scheduler runs it in batches. `dailyReset()` becomes the default
  `daily()`, so `daily_prize` keeps working.
- **A nightly run** (11). At a set hour the engine runs a `nightly()` step for every empire, the way
  ContinuousWithActions runs its economy tick, and `TickContext` says which kind of run it is. The events are kept as
  that empire's report and shown once at its next visit (item 31's "since your last visit" report comes with it).

### Part 3: battles and attack types (items 14, 15, 6)

Done in [#56](https://github.com/Dragonsys/realmforge/issues/56). It differs from the plan in these ways:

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
- **Fronts** (14). `combat.fronts` lists groups of units that fight each other, with a `win` rule ("most fronts").
  Without it there is one battle, as now.
- **Extra defenders** (14). A hook that adds defenders before the battle (a draft) and settles them afterwards.
- **Replacing the battle** (14). `fight()` on the ruleset, returning the same battle result, for a ruleset that needs
  more than the settings above. The default calls `Engine\Battle`.
- **Attacks without a battle** (15). An attack type with `battle: false` sends no units; `battleOutcome` gets an empty
  battle, the random source and may change the attacker too (a backfire).
- **More attack-type options** (15): `cost` in resources, `consumes` (an item or unit used up), `daily` (a cap per
  type), `allies: false` (no treaty help), `counts: false` (outside the daily caps), `in_protection: true`, and a
  setting that lets an empire leave protection early.
- **Loss threshold** (6, optional). A `retreat` share on `combat` or an attack type makes the battle run in small
  slices until either side's losses reach it. This is cheap here, since part 3 already reworks the battle loop.

### Part 4: ops (item 16)

Done in [#62](https://github.com/Dragonsys/realmforge/issues/62). What turned out differently:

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
- **Tiers.** Ops are learned in order and unlocked by the ruleset (an action of part 2). The tier, which can be lost,
  is stored per empire.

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

Eight parts, in this order: later parts use what earlier ones add. Net worth comes first because titles and
treaty partner summaries read it. Workers and the building queue come before management costs, which charge for them.
Pools come before the shared tax and the bank, which are built on them. The last part brings player-page improvements from the
engine's own issue list, so every 0.3.0 feature is easy to use from the start.

Round pools, the bank pieces and daily titles are the first **shared features**
([REALMFORGE_PLAN.md](REALMFORGE_PLAN.md#shared-features), [#93](https://github.com/Dragonsys/realmforge/issues/93)):
written once against family-neutral contracts and allowed per family in `config/features.php`, so Saga and Traders
can use them later without rewriting them. Part 3 builds the shared-feature frame before them.

### Part 1: net worth and ranking columns (item 24)

- **Net worth.** A `networth(EmpireState $s): int` hook, worked out wherever score is, stored as `empires.networth` and
  ranked like score. `ConfigRuleset` reads an optional `networth` section of weights: per resource, per acre of each
  land type, per unit, building and worker, and per person. Without the section, net worth is 0 and nothing shows it.
- **Ranking columns.** `rankingColumns(EmpireState $s): array` returns labelled numbers (key => number, labels from
  the language file as `ranking.<key>`), stored with the empire when it is saved so the rankings page needs no
  hydration. The rankings page and the API show them, and the page can sort by score, net worth or any column.
- **Round-wide numbers.** `World` gains total and average net worth.
- **Reports.** Spy and scout reports may include net worth (an op with `effect: reveal` and `reveals: networth`).

Done in [#89](https://github.com/Dragonsys/realmforge/issues/89). Besides the plan, net worth also has a `land_types`
weight on top of `land`, and ranking columns come from a `ranking_columns` section of sources (`land`, `population`,
`networth`, a field's total or `<field>.<key>`). The empire page shows net worth and the columns, an empire report
includes net worth, and past rounds' final standings keep each empire's net worth.

### Part 2: workers and the building queue (items 19, 20)

- **Hiring and firing.** `EmpireService::hire()` and `fire()`, a Workers section on the empire page, and the API
  actions `hire` and `fire`. A hire is capped at the people not yet working.
- **Workers follow the people.** When the population falls (famine, battle losses, captured people), workers are cut
  in proportion, so there are never more workers than people.
- **Skill** (optional). `jobs.<key>.skill` with `start`, `first_start` (the starting workers), `max` and `rise` (a
  day). Each job keeps one average skill per empire (`empire_workers.skill`). New hires pull the average toward their
  start, and output is multiplied by skill / `max`. An `onHire($state, $job, $count): float` hook can change the starting
  skill (a building that trains recruits).
- **Building queue.** `buildings.<key>.build_turns` (ticks to build) and `construction.slots` (how many can be under
  way at once; unlimited by default). With neither, building stays instant. The queue is stored per empire, advanced
  by the tick, shown on the empire page and in the API, and a queued building may be cancelled for its cost back.
- **Building acres.** `buildings.<key>.acres` takes acres from free land: land that no building uses. A ruleset may
  say which land type a building stands on (`buildings.<key>.land`). Acres under buildings can't be captured
  (attack types with `takes: land` take free acres first).
- **Demolishing.** `EmpireService::demolish()`, a button on the empire page and the API action `demolish`, refunding
  `buildings.<key>.refund` (or `construction.refund`, default 0) of the cost and freeing the acres.

Done in [#91](https://github.com/Dragonsys/realmforge/issues/91). Besides the plan, `jobs.<key>.start` gives a new
empire its workers and skill rises in the daily run. Queued buildings count toward `max`, `requires` and `excludes`.
When land is lost, buildings on it go too, and an attack that takes land takes only free acres, in all and per land
type.

### Part 3: upkeep debt, round pools, shared tax and bank pieces (items 21, 9)

Built in three batches under [#96](https://github.com/Dragonsys/realmforge/issues/96): the frame and round pools first,
then upkeep debt and shared tax, then the bank pieces. All three are done. Besides the plan, in batch 1 the contracts
add a `Wallet` that a `Purse::change()` hands the feature, pools have a `resource` and `collects` (shares of upkeep
and action costs), `daily_prize.pool` pays the prize out of a pool, and the pools show on the empire page rather than
a world page (the Round page of 0.4.0 does not list them). In batch 2, debt lives in `empire_debt` and auto-pay in
`empires.debt_auto_pay`, and the daily run adds the interest. A shared tax of upkeep is charged on top of the upkeep
rather than diverted from it, the daily run pays the daily payout with `weight` (`equal`, `land`, `population`) as the
default of `sharedTaxShare()`, and the rate is kept per round in `round_shared_tax`. In batch 3, `Purse` also lists a
round's owners holding a resource, for the interest task. An account's `fee` is taken both ways, holdings keep the
rate of the day they were bought, the first interest run in a round only starts its clock, and a safe resource also
can't be named by an op that steals.

- **The shared-feature frame** (first, [#93](https://github.com/Dragonsys/realmforge/issues/93)). It adds `src/Shared`
  with the `Feature` interface and the contracts `Owner` and `Purse`, `config/features.php`, the empire family's
  adapters, a start-up check, migrations under `database/migrations/shared/`, and tests (no family namespace in
  `src/Shared`, a small test family with its own adapters, and adapters for every family each feature allows). Round
  pools and the bank are allowed for `empire` (and for `saga` and `traders` once those families exist).
- **Upkeep debt.** `upkeep.due_share` (default 1: everything is due, as now) and `upkeep.interest` (a day). Each tick
  pays the due share, and the rest becomes debt per resource (`empire_debt`) that gains interest. An empire counts as
  unpaid only when it misses the due share. The empire page gets a Debt section and the API the action `pay_debt`, and
  each empire may choose auto-pay, which pays debt whenever it can.
- **Round pools** (shared). A `pools` config section defines named stores per round (`round_pools`) with a start
  amount. Ticks and actions pay into them through the pools feature, and `daily()` and `nightly()` read them through
  `World` and may pay out from them. The empire page and the API (`me`'s `pools`) show each pool.
- **Shared tax** (empire, built on the shared pools). A `shared_tax` section, built on a pool, sets a rate of income
  (or of upkeep) that is paid into the pool each tick, a drift that moves the rate at random within bounds, and a
  payout once a day (equal shares, or weighted by a hook `sharedTaxShare()`), paid on each empire's first turn of the
  day or by the daily run.
- **Bank pieces** (shared: a `bank` feature working through `Purse`).
  - **Moving resources:** the bank's actions `deposit` and `withdraw` between resources a ruleset pairs in
    `bank.accounts` (`from`, `to`, an optional `rate` and fee), such as gold into savings and back.
  - **Interest:** `bank.interest` per resource (`rate`, `every` so many hours, an optional `cap`), paid by the bank's
    own timed task, so it needs no family's tick.
  - **Timed holdings:** `bank.holdings` (resource, `term` in days, `rate`, and a `floats` setting that moves the rate
    with a pool's size) stored per owner, with the actions `invest` and `cash_in` (early cash-in pays no interest).
  - **Safe from ops** (empire): a resource flag `safe: true` keeps it out of op and battle theft.

### Part 4: raiders (item 9)

- **Raider camps.** A `raiders` section: each camp has units, loot (resources and land), a refill on a schedule up to a
  maximum, and a share of what it takes added to its own strength. Camps are stored per round and made at round start.
- **Raiding a camp.** An attack type may target raiders (`target: raiders`), fought by the normal battle code with the
  camp as the defender. With part 3 of 0.2.0's options, raids may be allowed during protection and not counted
  against the daily caps (`in_protection`, `counts: false`). A win takes the camp's loot as the attack type says.
- **Camps strike.** The daily or nightly run lets a camp strike: at random, or back at whoever hit it last (`grudge`),
  with a chance and a share to take. Strikes are battles reported like any other, with news.
- **Scouting camps.** An op or ruleset action may target a camp (`target: raiders`) to see its strength.
- **Pages.** The War page lists the camps and their last known strength.

In two batches ([#101](https://github.com/Dragonsys/realmforge/issues/101)): camps, raids, scouting and the War page
first, then camps striking. Both are done. Besides the plan, raids are recorded in `raider_battles` and count towards
`max_attacks` (a camp has no `max_hits`), and a raid's loot share is cut by `repeat_gain` like an attack's. Raids are
fought at once and are not offered in a WorldCalendar game yet, and camps are scouted by ops only (a ruleset action
can't name a camp yet). In batch 2, strikes come in the daily run. A strike sends all the camp's units, never takes a
`safe` resource, and lets the camp keep a share of its take (`keep`) and grow its band (`grow`). Strikes don't count
towards `max_hits`, and treaty partners don't help defend against them.

### Part 5: uneven treaties (item 17)

In [#104](https://github.com/Dragonsys/realmforge/issues/104), in three batches: roles, tribute, limit groups and the
hook first, then shares, precedence and lending by unit, then custom treaties, trade and one sworn enemy. All three
batches are done.
Besides the plan, tribute is paid from what each resource gained in a tick and waits in `tribute_due` until the
partner's next turn or action, so the two empires never lock each other. A side's `defend` and `covert` stand in place
of the shared ones, and its `modifiers` add to them. The hook gets summaries as last saved, not live states. In batch
2, two empires still hold one treaty at a time, so `requires` is an upgrade (the new treaty replaces the required one
when signed). `blocks_defend` also keeps covert help out, and shares are of resources gained, delivered like tribute.
In batch 3, custom terms are stored with the treaty and read wherever its type is. A custom `defend` or `covert`
applies to both sides alike, and a custom tribute is a share of every resource the acceptor gains. Transport counts
the goods each side sends, checked when it offers or accepts, and carrying units are not used up. `max_wars` counts
the wars an empire declared, not the ones declared on it, and `requires: war` is met by a war either side declared.

- **Roles.** A treaty type may set `proposer` and `acceptor` settings apart (modifiers, defence shares, covert shares).
  A `tribute` setting moves a share of one side's income to the other each tick.
- **Limit groups.** `treaties.<type>.group` with `treaty_groups` (group => limit), so one limit covers several types.
- **Hook.** `treatyModifiers($type, $role, $me, $partner, $hoursHeld): array`, so a treaty can be worth more with a
  bigger partner or the longer it lasts. `TickContext` carries partner summaries (type, role, land, score, net
  worth, hours held).
- **Shares of a partner's work.** `shares`: a share of what a partner gains from a ruleset action of a kind (research)
  is added to mine.
- **Precedence.** `blocks_defend` (this treaty cancels another's help against the partner) and `requires` (for
  example peace before any other treaty after a war).
- **Lending by unit.** `defend` may be unit => share, and a unit may set `lends: false`.
- **Custom treaties.** A type with `custom` bounds lets the proposer set the shares and the length within them.
- **Trade between partners.** `trade.requires_treaty`, and `trade.transport` (unit => carrying capacity) to carry deals.
- **One sworn enemy.** `diplomacy.max_wars` limits declared wars (a declaration is news), and a ruleset action may
  require a declared enemy (`requires: war`).

### Part 6: trade, protection and management costs (items 18, 13)

In [#110](https://github.com/Dragonsys/realmforge/issues/110), in three batches: units in trade, wider protection and
the transfer hook first, then the land market window and the optional extras, then management that costs turns or
days. All three batches are done.
Besides the plan, protection's default blocks are `attack` and `ops`, as before (ops were already blocked). `trade` and
`aid` count both sides, while `market` counts only the empire that buys or lists. A raider camp strikes only empires
whose protection blocks attacks, and aid may still send any unit, as before, while deals and listings take only units
with `trade: true`. In batch 2, `window_minutes` works in any turn model, and the military market is a daily supply of
training the round shares (UTC days), not a separate shop, with units costing what training them costs. In batch 3,
the costs are one `management` section (`build`, `train`, `trade`, `treaty`) instead of a `turns` key in each place,
and aid keeps `diplomacy.aid_turns`. A cost of N fills N slots in a row (at least one), as `days` does, running on
into the next day. Accepting a deal or treaty and the players' market can't be planned, so they cost nothing in
WorldCalendar.

- **Units in trade.** Units with `trade: true` may go in trade deals and player listings.
- **Protection that blocks more.** `protection.blocks`: any of `attack` (the default), `ops`, `trade`, `aid` and
  `market`.
- **Transfer hook.** `onTransfer($goods, $from, $to, $kind)` for trade deals and aid, changing the goods (decay in
  transit, lower quality) or the receiver's state.
- **Land market in ContinuousWithActions.** The per-turn cap resets on a time window (`land.market.window_minutes`)
  instead of on turns spent.
- **Optional:** listings that can't be withdrawn (`trade.withdraw: false`), and a limited military market with a
  daily supply per unit (`military.market`).
- **Management that costs a turn or a day** (13). `build.turns`, `train.turns`, `trade.turns`, `aid.turns` and
  `treaty.turns` (0 by default). In WorldCalendar a cost of one or more takes day slots: the plan page gains plan kinds
  that carry a batch (a build or train list, a deal, a proposal), run at the end of the day like orders. Actions,
  attack types and ops may take `days`, filling that many slots in a row.

### Part 7: daily titles (item 23)

In [#116](https://github.com/Dragonsys/realmforge/issues/116), in two batches: the titles and their daily run, then the
Hall of Fame and rounds ranked by points. Both batches are done.
Besides the plan, moving the modifiers takes a second contract, `Boons` (timed modifiers by source), next to `Ranked`,
and the categories include population. The run is the feature's own hourly task that hands out titles once a UTC day
per round, and a holder's modifiers last two days and are renewed each run, so they lapse if the runs stop. In batch 2,
`rank_by` and `hide_points` are server settings under `rounds` in the config (set in `config/local.php`, not in the
admin panel). Hiding keeps who holds each title in view and hides only days and points. The Hall of Fame keeps each
title's longest holders (by days), a round ranked by points shows title points for its top empires, and final
standings keep every empire's title points.

- **Shared.** Daily titles are a shared feature reading a `Ranked` contract (an owner's numbers by category), which
  the empire family's adapter fills from score, land, net worth and ranking columns.
- **Titles.** A `daily_titles` section: each title has a category (score, land, net worth or a ranking column), a
  minimum to qualify, points a day, and timed effects (modifiers) for the holder while it holds the title.
- **The daily run** (the feature's own timed task) gives each title to the leader of its category, or to nobody when no one qualifies, and moves the
  effects from the last holder. Holders are kept per round, with a points tally per empire.
- **Showing them.** The front page and the rankings show the holders; the Hall of Fame records days held.
- **Rounds ranked by points.** `rounds.rank_by: points` ranks the round's end by title points, optionally hidden until
  the end.
- `daily_prize` stays as it is.

### Part 8: player pages (issues #76-#80, #86)

- **What you can afford** ([#79](https://github.com/Dragonsys/realmforge/issues/79)) on the empire page (build, train,
  land) and the market page.
- **Active bonuses at a glance** ([#80](https://github.com/Dragonsys/realmforge/issues/80)) on the empire page.
- **A warning before stored turns are full**
  ([#76](https://github.com/Dragonsys/realmforge/issues/76)).
- **How old a report is** ([#77](https://github.com/Dragonsys/realmforge/issues/77)).
- **Target list filters** on the War page ([#86](https://github.com/Dragonsys/realmforge/issues/86)).
- **One-time tokens**, so a double click never runs an action twice
  ([#78](https://github.com/Dragonsys/realmforge/issues/78)).

In [#119](https://github.com/Dragonsys/realmforge/issues/119), in three batches: the turns warning, report ages and
target filters first, then one-time tokens, then what you can afford and active bonuses. All three batches are done.
Besides the plan, the warning mark (`turns.warn_percent`), the age after which a report is greyed out
(`reports.stale_minutes`) and when an empire counts as idle (`targets.idle_hours`, no turn spent) are server settings
the admin panel can change. The reminder and the filters are kept per player across rounds (`player_settings`, keys
`turns.reminder` and `war.targets`). The War page gains a list of the empire's latest battle and op reports, so a
delayed op's report can be read, and the filters also narrow the attack choice (and, all but the range, the op
choice). The API gets the list as `GET /api/v1/targets`, the first family list (`FamilyGame::apiLists()`). In batch 2,
the one-time token comes with `Csrf::field()`, so every form has one, and one check before every POST handler
(`Core\OnceForms`) covers the engine's, the rulesets' and the modules' forms and the admin panel alike. Used tokens are
kept in the session, whose lock makes a double click run in turn, and the API's key is the `Idempotency-Key` header,
kept a day per API token. In batch 3, `Engine\Afford` works out, from the same costs, modifiers and limits the actions
check, the price of one, the most the empire can buy and what it lacks, for buildings, units, land and world-market
goods. `Engine\Bonuses` lists each modifier's total (`modifier()` and `bonus()` themselves, so they always agree with
the game) and its parts, from the ruleset's `modifierSources()` and the store's `effectSources()`.

**With 0.3.0**, `glassfalcon` and `shires` can be built in full, and `sovereign` and `baronies` have
everything on their lists except what 0.4.0 brings (a daily clock, rounds players end, defeat and events).

## 0.4.0: pace, round shapes and module reach

Seven parts, in this order: later parts use what earlier ones add. The daily clock comes first because it fixes how a
day's turns, the nightly run and the daily run line up, and parts 4 and 5 hang their daily work on that day. Defeat
comes before the round end because the "N or fewer empires remain" check counts live empires, and "live" is what part 2
defines. Offers and events come after the round end because they read a round's day and its empires in play, and the
Round settings page lists them. Module API 2 comes after the daily run and events because its hook points, `round.daily`
and `empire.turn_ended`, sit on those runs, and it lets a module act on what parts 2 to 4 added (a fallen empire, an
offer). Switching off alliances, aid and messages is small and comes before the look work, so the new navigation can
hide what a ruleset turns off. Look and navigation come last because the player pages were 0.3.0's.

Where each part sits:

- **Shared features**, written once against family-neutral contracts and allowed per family in `config/features.php`
  ([REALMFORGE_PLAN.md](REALMFORGE_PLAN.md#shared-features), [#93](https://github.com/Dragonsys/realmforge/issues/93)):
  offers and random events (part 4). Part 2 adds the one contract they need, `Roster`, to the empire family's adapters.
- **Core and empire work**: the daily clock (1) and defeat (2) are empire-family work, since they touch turn models and
  empire states. The round end, settings, modifiers and goals (3) are core, since rounds are core: the empire family
  supplies the numbers they read. The module host (5) is a core contract with an empire adapter, as the shared features
  are. Switching things off (6) is split the same way: messages are core, alliances and aid are empire. Look and
  navigation (7) is core pages plus ruleset config.

Every new setting defaults to today's behaviour, so a ruleset that sets none plays as on 0.3. Every new
`RulesetInterface` method has a default in `ConfigRuleset`. Migrations continue each folder's numbering: `empire/0020`
and `empire/0021`, `core/0010` to `core/0012` and `shared/0004` and `shared/0005`, as each part names them. 0.6.0's
`empire/0022_nations.sql` (nations, #228) and `empire/0023_group_attacks.sql` (#229) follow them.

### Part 1: a daily clock (item 12)

Tracked in [#134](https://github.com/Dragonsys/realmforge/issues/134). It is built, and the notes below are the design,
which the built behaviour matches (the `clock` task also sends the stored-turns reminder after a refill).

This is a set of pace options on DailyTurns, not a fourth turn model. A fourth model would touch every `match` on `TurnModel` (about two
dozen places), while everything a clock game needs (spending, protection by turns used, the turn warning, the API)
already reads DailyTurns.

- **`pace.clock`** (DailyTurns only; the section is optional). Keys:
  - `refill_hour` (0-23, UTC, default 0): when each day's turns arrive.
  - `bank` (default true): with false, the turns left at the refill are lost and the empire gets exactly
    `turns_per_day`; the schema then needs `max_turns` equal to `turns_per_day`.
  - `tick` (default true): with false, spending a turn runs no economy tick, and `pay()` runs none either. The economy
    runs in the nightly run (item 11), so the schema needs `nightly.hour`. The plain Turns form, the API's `turns`
    action and the focus `actions` are then refused with `not_ticking`, and the schema refuses an `actions` section
    beside `tick: false`.
  - `unit` (`turns` or `minutes`, default `turns`): `minutes` shows costs and what is left as hours and minutes. The
    stored number is the same `empires.turns`.
  - `shows_from` (minutes after midnight, optional): the story time the day starts at, so the page can say "it is 7:35
    PM" for an empire that has used 155 minutes of a day that starts at 5 PM.
- **Refill.** With `pace.clock`, the `turns` task is replaced by a timed task `clock` that checks every minute. It is
  one set-based UPDATE (like `accrue()`): `turns` becomes `turns_per_day`, or with `bank` the turns plus `turns_per_day`
  for each day missed, up to `max_turns`, for the empires whose `clock_day` is before today. `empires.clock_day` (the
  number of the last day refilled for, counted from `refill_hour`) makes a run twice in a day, or a run after a cron
  outage, safe. A new empire is founded with today's `clock_day` and `start_turns`, so it gets no second refill. The
  `daily` task and the nightly hour are unchanged: setting `refill_hour` to `nightly.hour` puts the day's start and the
  nightly run together.
- **Costs in ranges.** An attack type's, an op's and a ruleset action's `turns` may be a number or `[low, high]`
  (ruleset actions have had this since 0.2.0). The engine rolls once with its `Random` when it charges, and the report
  and the API's answer say what was charged. `management` costs stay whole numbers. The schema refuses a fixed cost
  larger than `max_turns` (which is `turns_per_day` when `bank` is false), since it could never be paid. For a
  range, it checks the lowest end.
- **Clock display.** The empire page's header shows used and left today, the time to the next refill, and the story time
  when `shows_from` is set. The API's `me` gains `clock` (`unit`, `left`, `per_day`, `resets_at`, `shows_at`). The
  stored-turns warning and inbox reminder (`turns.warn_percent`, 0.3.0) apply only when `bank` is true: with nothing
  banked there is nothing to overflow.
- **Unused turns** ([#141](https://github.com/Dragonsys/realmforge/issues/141)). Before 0.4.0 a ruleset's
  `autoAction()` ran only under WorldCalendar, so DailyTurns never played an empire's unused turns. Under DailyTurns,
  the turns an empire would lose (at the clock's refill with `bank: false`, or over `max_turns` when turns accrue) are
  first played for it with the action `autoAction()` names, one tick each, as the calendar does with an unplanned
  slot, and the player is told. A ruleset with no automatic action (`RulesetInterface::hasAutoplay()`) loses them as
  before.
- **Protection** stays `protection_turns`, counted in the clock's unit (a 540-minute day with `protection_turns: 540` is
  one day).
- **Migration** `empire/0020_daily_clock.sql`: `empires.clock_day`.
- **Rulesets.** `cornerkings` gets an evening of 540 minutes, with a cost in minutes for everything, ranges where a
  cost varies, and the evening clock shown from 1 PM. `seventh` gets ten actions a day and nothing banked.
- **Tests.** They check that the refill happens once a day however often the task runs, that catching up after missed
  days works with and without `bank`, that a new empire gets no second refill, that with `tick: false` spending
  refuses and `pay()` runs no tick, that a range cost rolled with a fixed `Random` stays inside its range and is
  reported, that turns which would be lost are played by `autoAction()` and nothing else is, the display's arithmetic
  and the schema's refusals. The demo keeps its banked pace, since a clock is a different pace, so its only use of this
  part is a `[1, 2]`-turn range on one op, and a made-up clock ruleset in `tests/rulesets` covers the rest.

### Part 2: defeat, death and starting over (item 26)

Tracked in [#135](https://github.com/Dragonsys/realmforge/issues/135). It is built, and the notes below are the design,
which the built behaviour matches. The rankings answer of the API gains `fallen`, and `me` gains `status`, `out_at`,
`out_reason`, `restarts`, `restart` and `abdicate`.

- **States.** `empires.status` (default `active`), `out_at`, `out_reason` and `restarts` (migration
  `empire/0021_defeat.sql`, with an index on `round_id, status`). Two states leave play: `dead`, and `out`, whose
  display name the ruleset gives in its language file (`status.out`: "Banished", "Exiled"). Both are hidden and take no
  part in the round. The difference is how they end: a `dead` empire can only start again (below), while an `out` empire
  keeps its state and may return, through an action result's `restore` flag.
- **How an empire falls.** A `defeat` section. `defeat.when` is a list of conditions on the empire's numbers (`measure`:
  `land`, `population`, `score`, `resource.<key>`, `unit.<key>`, `building.<key>`, with `at_most`, the `state` it leads
  to and a `reason` key). They are checked in `EmpireService::change()` and `changeAll()` right after `rescore()`, in
  the empire's own transaction, so an attack that takes the last acre defeats its target in the same commit. A hook
  `defeated(EmpireState $s): ?array` returns `['state' => 'dead'|'out', 'reason' => key]` or null (its default reads
  `defeat.when`). An action's result, and a battle's or op's outcome, may also carry `defeat => [side, state, reason]`
  for a fall the numbers do not show (a kill). The engine refuses to change an empire that is out (`empire_out`), except
  through the calls below.
- **What a fall does** (one place, `Engine\Defeat`, in the same transaction): sets the status and reason, posts public
  news (`empire_fell`), sends the fallen empire a private notice (`you_fell`: the empire that brought it down, if one
  did, the reason, and whether and from when it may start again), takes the empire out of its alliance, ends its
  treaties, withdraws its market listings and trade deals, drops its planned and queued actions and orders, and closes
  its offers (part 4). Attacks already on their way to it come home, and an attack aimed at it is refused with
  `target_out`. The row and its final state stay, for the standings. A module hook `empire.defeated` (`empire_id`, `round_id`,
  `state`, `reason` and `by`, the empire that brought it down or null) fires inside the transaction.
- **Out of play** means skipped by every run (accrual, economy, nightly, daily, calendar, raiders striking), left out of
  `World`'s counts and totals, hidden from target lists and the directory's choices, and refused as a target by attacks,
  ops, aid, trade and the market (one check in `Protection::check()` and the target checks of the attack, op and action
  services). `Roster` (a new contract in `src/Shared/Contracts`: a round's owners in play, an owner's state, the round's
  day number) gets the empire adapter `EmpireRoster`, which reads `status`. The rankings page ranks live empires and
  lists the fallen below them (`defeat.rankings: false` hides them). Final standings put live empires by score first,
  then the fallen with the latest to fall first.
- **Starting over.** `defeat.restart`: `allowed` (default false), `max` a round, `cooldown_hours`, `keeps` (resource =>
  share of the old amount carried over) and `protection` (default true: the new empire is protected again). The player
  gets a Start again button on the empire page (`POST /empire/restart`, API `restart`). A hook `restartState(EmpireState
  $old, array $choices, int $restarts): EmpireState` builds the new state; its default is `newEmpire($choices)` plus
  `keeps`. The row is reused, so the empire id, name and one-empire-per-player rule stay; `restarts` goes up, turns,
  clocks and `created_at` start again, and alliances and treaties are not restored. News: `empire_returned`.
- **Abdicating.** `defeat.abdicate` (`dead`, `out` or false; default false). A player may give up with a confirmed
  button (`POST /empire/abdicate`, API `abdicate`), with the reason `abdicated`; starting over then works as above.
- **Idle empires.** `defeat.idle_days` with `defeat.idle_action` (`dead` or `delete`): the daily run takes an empire
  whose player has neither spent a turn nor signed in for that many days (the later of `last_turn_at` or `created_at`
  and `users.last_login`) out of play, or removes it. A removed empire's rows cascade; news `empire_removed`.
- **Round end.** `RoundHooks` gains `inPlay(Database $db, int $roundId): int`, so the core can count live subjects
  without knowing the family. Part 3 uses it.
- **Rulesets.** In `baronies` and `sovereign`, having no land is a fall, with one restart that keeps a share of the
  gold. `shires` works the same way and also removes idle counties. In `seventh`, `out` is the banished god, which a
  ruleset action may bring back, and `dead` is the killed one. In `cornerkings`, bankrupt vendors start again once and
  idle ones are deleted. The demo falls at no acres and may start again once, keeping a quarter of its gold.
- **Tests.** They cover each condition, the same-transaction fall after an attack, what a fall clears, the private
  notice, refusals against an out empire, every run skipping it, `World` counting live empires only, restart limits,
  cooldown and `keeps`, abdication, idle removal, and the ranking and final-standings order.

### Part 3: rounds that players end, the Round settings page, round modifiers and seasons (items 25; #60, #84, #85)

Tracked in [#136](https://github.com/Dragonsys/realmforge/issues/136), with
[#60](https://github.com/Dragonsys/realmforge/issues/60), [#84](https://github.com/Dragonsys/realmforge/issues/84) and
[#85](https://github.com/Dragonsys/realmforge/issues/85). Four batches: the round end, the Round settings page, round
modifiers, and goals, seasons and tournaments. All four batches are built.

- **Ending a round from play.** `ActionResult::endRound(?int $winner, string $reason)`, also an `end_round` key on a
  `daily()` item and in an outcome array. Ending clears the round's play data, so it must not run inside an action's
  transaction. The engine instead sets `rounds.ends_at` to now, with `end_reason` and `winner_id`, inside the action's
  transaction (the round is closed at once, since `isOpen()` turns false), and calls `RoundService::endDue()` after the
  commit. The scheduler's `rounds` task is the backstop, and the first end wins. `end()` puts a declared winner first in
  the standings, records the reason, and adds a Hall of Fame entry in the category `winner`. However a round ends (its
  date, a player's action, a goal, too few left), every player gets a notice and the news says so (`round_ended`), with
  the winner and the reason. Migration `core/0010_round_end_reason.sql`: `rounds.end_reason`, `rounds.winner_id`.
  Built in batch 1 ([#136](https://github.com/Dragonsys/realmforge/issues/136)), `winner` may also be `self` or
  `target` (`attacker`, `defender`, `caster`), since a ruleset's action does not know empire ids, and the notice goes
  out from the `news.posted` listener while the round's empires still exist, so no `RoundHooks` method was added.
- **N or fewer remain.** `round.end.remaining` (a number) and `round.end.min_started` (default 2: a round that began
  with one empire does not end at once, and a round in which nobody has left play never ends this way). After a fall
  and in the daily run, the engine counts live empires through `RoundHooks::inPlay()`. At or below the number it calls
  a hook `fewRemain(array $live, World $world, Random $random): ?array`, which returns `['winner' => id|null,
  'reason' => key]` to end the round, or null to go on (a ruleset that plays a final battle starts it here and ends the
  round later from `daily()`). The default ends it with the best score among the live empires as the winner. `round.end.days_left` (added in
  0.7.0, [#299](https://github.com/Dragonsys/realmforge/issues/299)) asks the same hook in the last days of a round
  that has an end date, however many empires are in play.
- **Closing joining.** `round.join.close_below` (no new empire once the round has held that many empires and fewer
  than that many are in play, so a round that has not filled can still be joined) and `round.join.close_days_left`
  (none in the last days).
  `EmpireService::create()` refuses with `join_closed`; the new empire page and the Round page say why.
- **Late joiners.** `round.join.late`: `after_day` (default 0: off) and `scale` (resource, unit or building => the share
  of the start amount an empire founded on day d gets, as a factor per day after `after_day`, with a `floor`). A hook
  `lateStart(EmpireState $s, int $day): EmpireState` (default: apply `round.join.late`) runs after `newEmpire()`, so the
  ruleset sees the round's day (from `Roster`) without `newEmpire()` changing its signature. A restart (part 2) is not a
  late join.
- **Ending on a set day.** `round.ends_on_day` (1-28, UTC, at the end of that day) with `round.min_days` (default 14): a
  round starting at time T ends on the first such day at least `min_days` later. `RoundService::start()` takes the
  length from it, the admin's start form shows the date instead of a number of days, and auto-started rounds use it too.
- **The Round settings page** ([#60](https://github.com/Dragonsys/realmforge/issues/60)). A public page `/round`, with a
  menu link and the API's `GET /api/v1/round`. It shows the round's name, start and end, the ruleset and engine
  versions, the pace (turns a day, the most stored, the start, protection, the nightly hour, the day's length in a
  calendar game, the clock of part 1), the limits (attacks and ops a day, attack types, the score ratio), what is
  switched on or off, the join rules and the modifiers and goal below. It shows only what the ruleset uses. The core
  renders it from rows the family supplies (`FamilyGame::roundInfo(int $roundId)`); the empire family builds them in
  `Engine\RoundInfo`, one section per feature with a test of whether the ruleset uses it. A round's own choices live in
  `rounds.settings` (JSON; the column came with `core/0002_players.sql` and stays empty for a round started with no
  choices): `modifiers`, `goal`, `season`.
  Built in batch 2 ([#136](https://github.com/Dragonsys/realmforge/issues/136)): sections `round`, `pace`, `limits`,
  `features` (each part of the game as on or off, so a modifier that switches one off shows), `join`, `end` (a set end
  day and "N or fewer remain") and `defeat`; `round`, `pace` and `features` always show, the others only when the
  ruleset has a rule for them. Rows carry a `key`, `label`, `value` (text) and `data` (the raw value), so the API
  gives what the page shows. `RoundService::settings()` reads `rounds.settings` safely (an empty or broken column is
  an empty list), and `RoundInfo` builds its sections from a list, so batch 3's `modifiers` (after `pace`) and
  batch 4's `season` (first) and `goal` (with `end`) are one method and one list entry each. With no round running the
  page says so and shows no settings. A ruleset words any line through `round.*` keys in its lang file.
- **Round modifiers** ([#84](https://github.com/Dragonsys/realmforge/issues/84)). A `round_modifiers` section: key =>
  `name`, `description`, and any of `set` (config path => value, for a value that exists), `scale` (path => factor, for
  a number), `off` (optional sections or keys to remove, such as `bank.interest`) and `modifiers` (round-wide
  multipliers or `+` bonuses every empire gets, shown as the source `round:<key>` on the bonuses list). The admin picks
  any of them when starting a round; `rounds.modifiers` is the same choice for rounds that start on their own.
  `EmpireFamily::start()` reads the active round's choice and applies it to the ruleset's config
  (`RoundModifiers::apply()`) before the ruleset is built, so ruleset classes that read their config see it too. The
  result goes through `RulesetSchema`; a modifier may not add or remove an item key (a resource, unit or land type).
  Each modifier is checked alone when the ruleset loads, and the chosen set together when the round starts, so a broken
  one is refused before the round begins. A round's modifiers are fixed for its length. The engine's own, for every
  game, are `fast` and `slow` (the pace numbers of the turn model made twice as quick or half as quick), `peaceful`
  (attacks, ops and raiders off) and `no_trade` (trade and markets off). Part 6 adds the three switches that use its
  keys.
  Built in batch 3 ([#136](https://github.com/Dragonsys/realmforge/issues/136)), the choice is stored as
  `{"modifiers": [...]}` in `rounds.settings`, in the order it applies in, and `RoundService::start()` takes the keys
  and asks the family (`RoundHooks::chooseModifiers()`) before the round exists. The server setting `rounds.modifiers`
  (a string of keys; the admin Settings page checks it) is the choice for rounds that start on their own. The parts of
  one modifier apply as `set`, `scale`, `off`, and modifiers apply in catalogue order (the ruleset's own, then `fast`,
  `slow`, `peaceful`, `no_trade`). A path must exist, and a keyed path with a dot in it is found as written. Per turn
  model, `fast` and `slow` change `turns_per_day` and `max_turns` in DailyTurns, `tick_minutes` and `turn_minutes` in
  ContinuousWithActions (the same production, twice as many ticks) together with `action_turns_per_day` and
  `max_action_turns`, and `day_minutes` in WorldCalendar. The start and protection are not scaled. `peaceful` also
  drops the `against.*`, `covert.*` and `magic.*` modifiers that named a removed type or group. A ruleset hides an
  engine modifier with `false` or replaces it by defining the same key. `Game::roundStarted()` sets the new round up
  (land market stock, world market, raiders) on a second game built with the choice, since the game that starts the
  round may be built without it. A round-wide modifier is the bonuses source kind `round`. No news is posted when a
  round starts, so the page and dashboard are where the choice shows. A modified config keeps the package's as
  `round_base`, so a running round's ruleset still offers and checks choices against the package. Seasons and goals
  keep their keys in `rounds.settings` free.
- **Goals** ([#85](https://github.com/Dragonsys/realmforge/issues/85)). A `round_goals` section: key => `measure`
  (`score`, `networth`, `land`, `population`, a ranking column, or one of the Hall of Fame honours' measures such as
  `resource.<key>`) and `kind`: `first_to` (an empire reaches a target) or `best` (the best at the deadline). The admin
  picks a goal and its number for a round. A first-to goal is checked for the saving empire after each save, one
  comparison, and ends the round through the same path as above with the reason `goal`; a `best` goal ranks the end by
  that measure instead of score, as `rounds.rank_by` does for points. The winner is posted in the news and recorded in
  the Hall of Fame and in the round's results (`details.goal`).
  Built in batch 4 ([#136](https://github.com/Dragonsys/realmforge/issues/136)), the goal is stored as
  `{"goal": {"key", "measure", "kind", "target"}}` in `rounds.settings` (a snapshot, so a round keeps its goal if the
  ruleset changes later). `round_goals` entries take `name`, `description`, `measure`, `kind` and, for `first_to`, a
  default `target`, and `RulesetSchema` checks them when the ruleset loads. A `first_to` goal accepts every measure
  (`score`, `networth`, `land`, `population`, `military`, `resource.<key>`, `unit.<key>`, `building.<key>`, or a ranking
  column), while a `best` goal accepts only what the rankings can sort by (`score`, `networth`, `land`, `population` or
  a ranking column) and has no target. `RoundEnd::checkGoal()` runs inside `settle()` after each save. It picks the
  empire furthest past the target (the first on a tie), skips a closed round and ends the round with the reason
  `goal`. A `best` goal sets the default order of `Game::rankings()` and of the final standings, and the Hall of Fame's
  `empire` category carries the measure as `ranked_by`. Each standing gets `details.goal` (`key`, `kind`, `measure`,
  `target`, `value`), copied into the `winner` honour. The built-in goals, offered to every ruleset, are `first_land`
  (land, first to) and, with a `networth` section, `first_networth` and `best_networth`. A ruleset replaces one by the
  same key or hides it with `false`. The server setting `rounds.goal` (`key` or `key:target`) is the goal of rounds
  that start on their own. `RoundService::parseGoal()` lives in the core, since the core may not name the engine's
  classes.
- **Seasons and tournaments.** A `seasons` section: key => `name`, `description`, `days`, `modifiers`, `goal`, and for a
  tournament `tournament: true` with `signup_hours`. Choosing a season fills the round's choices, and the round is
  labelled with its name. A tournament round is created with `starts_at` in the future: empires may be founded in the
  sign-up window, but nothing ticks and no clock or protection starts before `starts_at` (every scheduled query already
  requires `starts_at <= now`; founding uses `max(now, starts_at)` for clocks). Nobody joins after the start, nobody
  starts again, and everyone starts equal. A declared winner closes it. Brackets and leagues wait.
  Built in batch 4 ([#136](https://github.com/Dragonsys/realmforge/issues/136)), `RoundService::start()` takes an
  optional season key. A season's `days`, `modifiers` and `goal` replace the admin's (the season is checked as a whole
  by `ConfigRuleset::chooseSeason()`, which runs its modifiers through `chooseRoundModifiers()` so the ruleset class
  may refuse them), and a blank name takes the season's. `days` is required unless the ruleset sets
  `round.ends_on_day`. The round stores `{"season": {"key", "name", "tournament", "signup_hours"}}`. The server
  setting `rounds.season`, when set, replaces `rounds.days`, `rounds.modifiers` and `rounds.goal` for rounds that
  start on their own. A tournament is created with `starts_at` = now + `signup_hours` (the end counts from
  `starts_at`).
  The engine enforces this in several places. `RoundService::signingUp()` is true from creation until `starts_at`, and
  the new-empire page and the API's `found` accept a founding then (`isOpen()` stays false, so every other page and
  action is closed). `EmpireService::create()` skips the late-join scaling and uses `starts_at` as the empire's
  creation time, `ticked_at`, world day and protection start. The turns, nightly, calendar, orders, land market, world
  market and daily-style tasks already require `starts_at <= now` (the land and world market refills and the economy
  tick gained the check here). `RoundEnd::joinClosed()` says `started` once a tournament has begun, and
  `Defeat::restartInfo()` says `restart_off` in one. `Game::roundStarted()` gets `starts_at` so markets and raider
  clocks begin then. A tournament ends like any round: by its date, by a goal, or by a declared winner. The round page
  puts a `season` section first (the season, the sign-up window and the tournament rules) and the goal in `end`, and
  the dashboard and the home page say when a pending round starts. The interface additions are
  `RulesetInterface::roundGoals()`, `chooseRoundGoal()`, `seasons()` and `chooseSeason()`, `RoundHooks::chooseGoal()`
  and `chooseSeason()`, and `FamilyGame::roundGoals()`, `roundGoalOf()`, `roundSeasons()` and `roundSeasonOf()`, all
  implemented by `ConfigRuleset` and `Game`. Demo ruleset 1.11.0 has the goal `hoard` and the season `skirmish` (a
  short tournament). There is no migration. This finishes part 3.
- **News fixes**, since this part touches the round's news: the taxes entry names the resource it is paid in
  ([#140](https://github.com/Dragonsys/realmforge/issues/140)), and the daily prize news names the empire as well as the
  rank ([#143](https://github.com/Dragonsys/realmforge/issues/143)).
- **Rulesets.** In `cornerkings`, the player who buys the diner ends the round (`endRound`), and the round ends on a
  set day each month. In `seventh`, `remaining: 2` hands over to its final battle, joining closes below five gods, a
  god founded late starts smaller, and its final battle ends the round from `daily()`. In `shires`, a season of twelve
  months is a season with a goal of best at the deadline. The others use time-limited rounds and modifiers.
- **Tests.** They check that an action's end closes the round at once and a second end is ignored, that every player
  is told, that the declared winner comes first, the remaining count and the default winner, the join refusals,
  late-join scaling and its floor, the taxes and daily prize news, the set-day maths across month ends, that the page
  shows only what a ruleset uses and the same numbers in the API, that a modifier applies while a broken one and a
  key-changing one are refused, that a first-to goal ends the round on the saving call, and that a tournament does not
  tick before its start.

### Part 4: offers and random events (item 27)

Tracked in [#137](https://github.com/Dragonsys/realmforge/issues/137). Two shared features, `offers` and
`events`, built on `Owner`, `Purse`, `Boons` and part 2's `Roster`, and listed in `config/features.php` for `empire`.
Two batches: offers (with #142), then round-wide events. Both are built.

- **Offers.** An `offers` section: kind => `price` (resources), `gives` (resources and timed effects), `hours` (how long
  it stays open; default 24), `max_open` (default 1 at a time per owner) and `chance` (0-1, a chance each owner gets one
  each day). The feature's own daily run (once per UTC day per round, recorded in `offer_runs`, like the titles' run)
  rolls the chance for each owner in play, using `Random`; its hourly task closes offers that have run out. An offer can
  also be posted by `ActionResult::offer(kind, params, price?, hours?)`, by an event, or by the hook `offersFor(World
  $world, array $empires, Random $random): array` for a ruleset that chooses who gets one and what is in it. Table
  `owner_offers` and `offer_runs` (`database/migrations/shared/0004_offers.sql`): owner key, round, kind, `params`,
  `price`, `gives`, `posted_at`, `expires_at`, `status` (open, taken, declined, expired).
- **Taking an offer.** `POST /empire/offers/{id}/accept` and `/decline`, an Offers tab with a count badge like the
  diplomacy tab's, and the API actions `offers`, `accept_offer` and `decline_offer`. Accepting is one transaction: the
  owner is locked through `Purse::change()`, the offer must still be open and unexpired, the price is paid, `gives` are
  granted (resources through the purse, timed effects through `Boons` with the source `offer:<kind>`) and the offer is
  closed. An offer kind in the empire family may name a ruleset action (`action`) to run on acceptance with the offer's
  `params`, at no turn cost, for what config cannot say. Core hooks `offer.posted` and `offer.accepted` (listen).
- **Round-wide events.** An `events` section: `year_days` (the game year's length in days; UTC days, or in-game days in
  a WorldCalendar game; default 30), `per_year` (default 1) and `list`: key => `weight`, `scope` (`all`, a `share` of
  the owners drawn at random, or the `top` or `bottom` N by score through `Ranked`), what it gives or takes (resources,
  as a number or a `percent`) and timed effects, and the news text. When a year starts, the feature draws its events
  with `Random` and stores each with its strike day; the daily task strikes the ones due, once. Table `round_events`
  (round, year, slot, event key, `due_day`, `struck_at`) makes a strike idempotent and gives the Round page its list of
  past events. The strike gives every owner in scope its change through `Purse` and `Boons`, posts public news, and a
  notice for each owner it hit. The round's day number comes from `Roster`.
- **Events that need a ruleset.** An event with `hook: true` is handed to the ruleset's `worldEvent(string $key, World
  $world, array $empires, Random $random): array`, which returns items in `daily()`'s shape and is applied with the same
  code, one empire per transaction. The shared feature only sees a small `Strike` contract; the empire adapter supplies
  it.
- **Resources off the market** ([#142](https://github.com/Dragonsys/realmforge/issues/142)), since this part touches
  buying and selling: a resource may say `trade: false`, as a unit can today, and the market refuses it with
  `not_tradable`. Offers and events may still give or take it.
- **Cleanup.** Both features' rows go with their round (`roundPurge`) and with a fallen empire's offers (part 2).

**Built in batch 1** (offers and #142; round-wide events are batch 2). `OffersFeature`, `OffersService` and the helper
`Grant` (checks and gives resources and timed modifiers; round events will reuse it) are in `src/Shared`, with
migration `database/migrations/shared/0004_offers.sql`. Where this plan was silent, the choices were these.
`max_open` counts per owner and kind, and `chance` defaults to 0 (an offer comes only from an action or `offersFor`).
`gives.effects` is `modifiers` plus one `hours` for the offer, and the same kind granted again replaces the earlier
effect (source `offer:<kind>`). An action that posts an offer in a ruleset with no `offers` section is a programming
error (`LogicException`). A fallen owner's open offers close as `expired`, without news. The daily run and an
action posting at once may exceed `max_open` by one. Posting adds a private news item `offer_posted` (mailed as a
notice) and the hourly task adds `offer_expired`. The API's `/me` shows `offers`, and the Round page lists the
feature. An accepted offer's `action` runs through `ActionService::performFree()` (no turns, cost, protection check or
queue; an action with a `target` is refused in the schema). The tasks are `offers` (daily run) and `offers_expire`
(hourly). For #142, a resource is tradable unless it says `trade: false` (refused with `not_tradable` by the world
market, listings and deals, and left out of the market and plans pages), units stay untradable unless they say
`trade: true`, and aid is not gated. The demo's `merchant` kind has `chance` 1, so every empire is offered it once a
UTC day.

**Built in batch 2** (round-wide events). `EventsFeature`, `EventsService`, the contract `Strike` and the empire
family's `EmpireStrike` are in place; migration `database/migrations/shared/0005_events.sql` (table `round_events`:
round, year, slot, event key, `due_day`, `struck_at` and `hit`, the number of owners hit).
Where this plan was silent, the choices were these:

- *The year.* Year n is round days (n-1) x `year_days` + 1 to n x `year_days`, counted by `Roster::day()`. The first run
  in a year draws its `per_year` events, each by weight with two rolls of `Random` (the event, then its day anywhere in
  the year); an event is not drawn twice in a year while the list has others. The rows are the record, so a rerun, or a
  second process (the round's row is locked for the draw), draws nothing. A year nobody ran in is never drawn later.
- *The strike.* The `events` task runs every hour (every day-length, at most hourly, in a calendar game) and strikes
  each event whose day has come, so one that was due while the server was down strikes late. The row is claimed
  (`struck_at`) before anything is changed, so a repeat or a crash never strikes twice. Each owner is then changed in
  its own transaction, and an owner that fails is skipped (the rest are still hit) and the first failure is thrown
  after. An event the ruleset no longer lists is claimed and skipped.
- *Scopes.* `share` rounds the share of the owners in play and takes at least one, drawn without repeats with one roll
  each; `top` and `bottom` use the new `Ranked::standings(round, category, count, lowest)` (the empire adapter ranks the
  first thousand empires in play) by the scope's `by`, default `score`, and are checked against `Roster` again.
- *What it does.* `resources` are signed (a number below 0 takes) or `['percent' => n]` of what the owner holds, rounded
  down; a take stops at what is held and the notice says what was really moved. `effects` are an offer's `gives.effects`
  (`modifiers` and `hours`), granted with the source `event:<key>`, which replaces the same event's earlier effect. An
  `offer` is posted to each owner hit through the offers feature (skipped for an owner at its `max_open`), so the
  schema needs an `offers` section for it.
- *News.* A public `round_event` and, for each owner hit, a private `round_event_hit` (a notice, in `Notices::EVENTS`).
  Their text is worded per event by the parameters `headline` and `outcome`, so a ruleset writes `headline.<key>` and
  `outcome.<key>` (which may use `{gave}`, `{took}`, `{hours}`) and `event.<key>` for the name; there are no new hook
  points.
- *The hook.* `Strike::strike()` gets the owners in scope and returns how many owners changed; `EmpireStrike` calls
  `RulesetInterface::worldEvent()` with only those empires and applies the items with the code of `daily()` (an item for
  an empire outside the scope is dropped). An event with `hook` and nothing else posts no `round_event_hit` (the items
  carry their news) and its `hit` is the number of empires the items changed; with built-in changes too, `hit` is the
  scope. `ConfigRuleset::worldEvent()` returns none.
- *Contracts.* `EventsFeature::needs()` is Purse, Boons, Roster, Ranked and Strike; `Ranked` gains `standings()`.
- *The Round page.* An Events section after Features: the year length (`year_days`, in game days in a calendar game),
  events a year, and each event that has struck, newest first (its name and `Day n`); Features lists Events on or off.
  The events still to come are not shown. The demo's year is seven days, with a harvest festival (400 grain and a growth
  boon of a tenth for 24 hours) each year.
- **Rulesets.** The demo gets a travelling merchant's offer (food for gold) and a harvest festival each game year.
  `cornerkings` gets supplier offers and city events such as a street fair (a boon) or an inspection week (a modifier).
  `seventh` uses omens as events, `shires` a bad harvest or a good one on the in-game year, and `sovereign` trade
  offers from passing freighters.
- **Tests.** They check the chance roll with a fixed `Random`, the one-open rule, accepting twice, after expiry and
  without the price, the price and grants in one transaction, an offer closed when its owner falls, that the year's
  draw happens once and the strike is idempotent across reruns, scopes, a resource with `trade: false` refused by the
  market, and a `worldEvent` hook. Both features also run against the small test family with its own adapters.

### Part 5: modules that change an empire: module API 2 (item 29)

Tracked in [#138](https://github.com/Dragonsys/realmforge/issues/138). Two batches: the API versions, the host,
`Play`, the limits and module state; then the two hook points with `EmpireChange` and `forEmpire()`. Both are built.
This is Decision 5: `Modules::API` becomes 2, a manifest's `api` may be 1 or 2, and **version 1 modules keep
working** and see exactly what they saw. A module on API 2 gets what follows, while a module on API 1 that calls it
gets a `ModuleError`, and one that names a version 2 hook point is not loaded, with the reason on the admin's Modules page
(`Hooks` gets a map of the API version each point came in).

- **The host.** A core interface `Core\ModuleHost`, reached as `$this->module->host()`, with the empire family's
  `Engine\EmpireModuleHost`. The Orders and Saga families use `Core\ClosedModuleHost` for now, which refuses every move with
  `module_off`, and Traders will write its own. The host's one entry is `play(int $userId, string $kind,
  callable $move, array $options = []): array`. It runs `$move(Play $play)` in one transaction after checking that the
  round is open, the empire exists and is in play, and the ruleset allows the module (below). `options` may name a
  `turns` cost (a number or a range, rolled with `Random` and paid through `TurnService`, as an action's; a
  WorldCalendar game ignores it, as it does for every other action) and a `stake`.
- **`Play`.** What a move may do: `stake()` and `resource()` (what the player put up, already checked against the cap),
  `balance()` (read only), `random()` (the engine's `Random`, so tests pass a fixed one), `state()` and `keep(array)`
  (state between moves, below), and `settle(int $net, array $notice = [])`, the one way to pay or take: the net change
  of the stake's resource, refused if it would take the empire below nothing, saved in the same transaction as the turn
  cost and the state, and posted as news if the notice says so. `pool(string $key, int $amount)` pays into a round pool
  (a positive amount) or out of it to the player (a negative one), in the same transaction, never below empty, for a
  pool the ruleset's `allow` names: a lottery that pays part of a prize from the overseer's pool. `settle()` inside the
  empire's transaction is why a casino bet cannot be half-applied.
- **Limits belong to the ruleset.** A ruleset `modules` section: module name => `resource`, `max_stake` and
  `max_stake_share` (the cap is the lower of the two: "no more than a fortieth of your cash"), `daily` (moves a day),
  `turns` (a default cost) and `allow` (resources and meters a module may change through the hooks below, and round
  pools as `pool.<key>`). A module with no entry gets no host rights, so existing rulesets and modules are unchanged.
  Refusals: `module_off`, `stake_too_high`, `daily_limit`. The schema checks the section.
- **State between moves.** A core table `module_state` (module, owner key, round, name, JSON value, updated time;
  migration `core/0011_module_state.sql`), read and written only through `Play`. It goes with the round's purge and with
  the module's removal (dropped or kept as the admin chooses, like its tables).
- **Hook point `empire.turn_ended`** (empire family, API 2, listen). It fires from `TurnService::apply()`, which every
  tick goes through, so it covers each turn spent, each economy tick, each calendar slot and the nightly step, with
  `kind` (`turn`, `economy`, `day`, `nightly`), the empire and round ids, the action and the tick's events. The event
  carries an `EmpireChange`: a module adds or takes resources, moves a meter, sets a timed effect or adds a notice
  through it; the engine applies it after every listener has run, in the same transaction, clamped by the ruleset's
  `modules.<name>.allow`. The existing `empire.turns_spent` stays as it is (once per spend, after all its ticks).
- **Hook point `round.daily`** (core, API 2, listen). The family fires it after its daily run with the round id, the day
  number and the ids of the empires in play. A module changes an empire in it through `host()->forEmpire(int $empireId,
  callable $change)`, one transaction each, with the same `EmpireChange` rules. It is not one transaction for all
  empires, since the daily run is not.
- **More points in the same API:** `empire.defeated` (part 2), `offer.posted` and `offer.accepted` (part 4).
- **Admin and docs.** The Modules page shows each module's API version. MODULES.md gains the host, `Play`, the new
  points and the ruleset `modules` section. `chronicle` stays on API 1 in 0.4.0, which keeps a test that version 1 still
  loads and runs; a test module on API 2 covers the rest. (0.5.0 moves it to API 2 for its banner; the tests then set a
  manifest or a context back to API 1.)
- **Tests.** They check that a bet inside its cap settles and a bet over it is refused, that a failed move rolls back
  the stake, the turn cost and the state together, that state survives between moves and goes with the round, the
  daily limit, that `empire.turn_ended` fires for every tick kind and its change respects `allow`, that `round.daily`
  changes empires one by one, that a pool payment inside `allow` works and is refused outside it and below empty, that
  an API 1 module is refused the host and the new points, and that a module on a ruleset with no `modules` entry gets
  nothing.
- **What it opens.** The casino and lottery modules in rf-modules: stakes and caps for the games, a draw on
  `round.daily` for the lottery. The engine plan says no more about them.

**Built in batch 1** (the API versions, the host, `Play`, the ruleset limits and module state; the points
`empire.turn_ended` and `round.daily` and `EmpireChange` are batch 2). Migration
`database/migrations/core/0011_module_state.sql` (table `module_state`).
`Core\ModuleHost` and `Core\Play` are interfaces, `Core\ModuleLimits` reads a module's `modules` entry,
`Core\ModuleState` keeps the state, and the empire family's `Engine\EmpireModuleHost` and `Engine\EmpirePlay` do the
work inside `EmpireService::change()`. Choices where this plan was silent:

- *Versions.* `Modules::API` is 2. `Hooks::SINCE` lists only the points that came after version 1 (`empire.defeated`,
  `offer.posted`, `offer.accepted`; batch 2 adds `empire.turn_ended` and `round.daily`; 0.5.0 adds `footer.links`), and `Hooks::since()` answers
  1 for the rest. A version 1 manifest naming one of them is a manifest problem (`hooks[0]: ... came in module API
  2 ...`), so the module cannot be installed or loaded and the Modules page shows the reason; an installed one is left
  out at boot and logged. No shipped module listens to those points (`chronicle` listens to
  `empire.attack_resolved` and `nav.links`), so it is untouched and stays on API 1 (until 0.5.0). The Modules page shows each
  module's API version in its Engine column.
- *Reaching the host.* `FamilyGame::moduleHost(string $module)` gives a host bound to the module's name, and
  `ModuleContext::host()` returns it (a `ModuleError` on API 1), so the ruleset's entry for the module is the one used.
- *A move.* `play()` takes the round (`no_round`, `round_closed`), the empire (`no_empire`) and the module's limits
  (`module_off`), then runs inside the empire's change (locked, `empire_out` when it has fallen): the daily count
  (`daily_limit`), the turn cost, the stake against the cap and the balance, then `$move`. The stake is checked after
  the turns are paid, since the move sees that balance, and it is not set aside: `settle()` moves the money. `turns` in
  the options replaces the ruleset's default; a WorldCalendar game skips the cost and the roll altogether and
  answers `turns` 0. `kind` is a lower-case word the move reads back and `play()` answers. The answer is `kind`,
  `stake`, `resource`, `net`, `balance`, `turns` and `result`. Unknown options, a bad `turns` and a bad `kind` are
  programming errors (`InvalidArgumentException`). A `stake` below 1 is `bad_stake`, and one with no `resource` named
  is a `LogicException`.
- *Caps.* No `max_stake` and no `max_stake_share` means only the balance limits a stake (`not_enough`). The share is
  taken of the balance as the move starts (after the turn cost) and rounded down.
- *`settle()`.* It may be called more than once, but no call may take the balance below nothing (`not_enough`). A notice
  needs an `event` to be posted: the news event is `module.<name>.<event>` (the column is 64 characters, so an event is
  24 at most), worded by the ruleset as `news.module.<name>.<event>`, with `net`, `stake`, `kind` and `resource` added
  to its parameters. It is neither mailed nor a notice (`Notices::EVENTS` is the engine's).
- *`pool()`.* Money is kept whole: a positive amount comes out of the player's balance of the pool's resource and goes
  into the pool, a negative amount comes out of the pool and goes to the player. A player who cannot pay gets
  `not_enough`, a pool that cannot give gets `pool_short`, and a pool the `allow` list lacks is `module_not_allowed`;
  a game with no pools is a `ModuleError`.
- *`allow`.* A list of strings: a resource key, a meter key or `pool.<key>`. A key that is both a resource and a meter
  is refused by the schema, so a bare key is never ambiguous. `ModuleLimits::allows(string $key)` is the one check:
  `Play::pool()` refuses on it, and batch 2's `EmpireChange` clamps on it.
- *The daily limit.* Counted in `module_state` under the engine's name `_daily` (a UTC day number and a count) for the
  module and the empire, so it needs no second table, goes with the round and the module's data, and is saved and rolled
  back with the move. It is checked under the empire's lock, so two moves at once cannot both take the last place. Only
  a move that completed is counted.
- *State.* `state()` answers every name the module kept (without the engine's `_` names); `keep()` stores each name it
  is given, `null` forgets one, and the rest stay. A value is plain data of up to 60,000 bytes. State is deleted by
  `RoundService::end()` after the family's `roundPurge()`, by a ruleset switch for every round, and by
  `Modules::uninstall()` when the admin drops the module's data; there is no foreign key on `modules`, so kept data is
  found again after a reinstall.
- *Schema.* A `modules` section: names match the module name pattern; keys are `resource` (a resource), `max_stake` (at
  least 1), `max_stake_share` (above 0, at most 1), `daily` (1 to 100000), `turns` (a number or a range) and `allow`;
  the caps need `resource`.
- *Refusal keys* (all in `lang/engine/en.php`): `module_off`, `stake_too_high`, `daily_limit`, `bad_stake`,
  `module_not_allowed` and `pool_short`, besides the engine's `not_enough`, `no_turns` and the rest.
- *Tests.* `tests/php/ModuleHostTest.php` runs the fixture module `tests/modules/bettor` (API 2), which plays whatever
  move a test gives it, and changes its manifest to API 1 to prove the refusals; `ModulesTest` loads and runs
  `chronicle` (on API 1 in 0.4.0, on API 2 since 0.5.0). The demo ruleset has no `modules` entry, so it is unchanged.

**Built in batch 2** (the two hook points, `EmpireChange` and `host()->forEmpire()`). `Core\EmpireChange` is what a
module asks with, `Core\EmpireChangeSet` is the `change` an event carries, `Engine\EmpireChanges` collects and applies
it and `Engine\ModuleChange` is one module's checked view of it; `ModuleHost::forEmpire()` is implemented by
`EmpireModuleHost`. No migration, no schema change beyond `allow`, and the demo ruleset is unchanged. Choices where this
plan was silent:

- *Where the points fire.* `empire.turn_ended` fires from `TurnService::apply()`, which takes the new arguments `kind`
  and `action`. Every tick goes through it, with nothing left over: a spent turn, the plain ticks `pay()` runs for an
  attack, op or module move, and the ticks `playAuto()` plays for turns that would be lost (`turn`); `economy()`
  (`economy`); the calendar's `tickSlot()`, one for each slot of each day (`day`); and the nightly run (`nightly`). The
  event is `kind`, `empire_id`, `round_id`, `action` (null for a plain tick), `events` (the tick's own, not added up)
  and `change`. It fires after the pool payments and the treaty tribute of the tick, so a module's change is not
  taxed. `empire.turns_spent` is unchanged. `round.daily` fires at the end of `Game::daily()` with `round_id`, `day`
  (`Roster::day()`: 1 on the round's first day) and `empires` (the ids in play, lowest first), outside any
  transaction, and not when the round is not open or the run ended it.
- *Module identity.* A listener gets only the event, so the event's `change` is an `EmpireChangeSet` and the module's
  context gives its part: `ModuleContext::change($event)` returns `change->by($name)`, an `EmpireChange` bound to the
  module's name and its `ModuleLimits`. A `ModuleError` on API 1. `forEmpire()` is already bound to the module and hands
  the callable its `EmpireChange`.
- *`allow` and clamping.* The one check is `ModuleLimits::allows()`, with the key a resource or meter key,
  `effect.<modifier>` or `notice` (the schema checks them: the modifier must be one the ruleset knows, as
  `production.<resource>` or a `+` bonus). It is made when the module asks, and an allowed change is recorded; the
  engine applies the records after the last listener, in the order asked. A resource never goes below nothing (a `take`
  takes at most what is there) and a meter is kept between its lowest and highest value, to four places, as a daily
  item's are. The stake's resource is not allowed implicitly. A change the ruleset does not allow, or any change of a
  module with no entry, is **left out, not thrown**: the method answers `false`, and the server log gets one line for
  each module and key in a process. Bad input (an unknown resource or meter, an amount below 1, a bad event name or
  number of minutes) is an `InvalidArgumentException`.
- *Effects and notices.* A timed effect is stored in `empire_effects` as source `mod:<name>` (the column is 32
  characters, so a longer name is cut), replacing the module's earlier row for the same modifier, for 1 to 43200
  minutes (as a daily item's); the empire's effects are then read again so the next tick sees it. A notice is news
  `module.<name>.<event>` as `Play::settle()`'s is: not mailed, worded as `news.module.<name>.<event>`.
- *A failing listener.* `Hooks::fire()` logs a listener that throws and goes on, as for every point, so a broken module
  cannot break a turn. It now takes an optional callback with the failing owner's name; `empire.turn_ended` uses it to
  drop what that module had asked for in the event, so a throw halfway does not leave half a change. Applying the
  change is itself guarded: a change that fails is logged and the others go on.
- *`forEmpire()`.* It checks the round (`no_round`, `round_closed`) and the entry (`module_off`, as `play()`), then runs
  `EmpireService::change()`: `no_empire` (also for an empire of another round) and `empire_out` come from there. The
  callable asks, and the engine applies on return, so `balance()` shows the empire as it was. An exception rolls this
  empire back and is thrown again; the module chooses whether to go on with the next. It refuses inside another
  transaction with a `ModuleError`, since a nested change would load the empire again and be overwritten when the
  outer one saved.
- *The cost when nobody listens.* `TurnService::turnEnded()` returns after `Hooks::has('empire.turn_ended')`, before
  building the event or the change, so a game with no module listening pays one array lookup a tick;
  `EmpireChanges::built()` counts the changes built, which the test uses. `round.daily` reads the empire ids only when a
  module listens.
- *Tests.* `tests/php/ModuleChangeTest.php` runs the fixture module `tests/modules/watcher` (API 2), which listens to
  both points and hands each event to a callback the test sets. The tests cover each tick kind with its data, the
  change applied after every listener and rolled back with a failed turn, each kind of change against `allow`, no
  entry, clamping and bad input, effects replaced, a listener that throws, `round.daily` after the daily run with the
  day and the empires, `forEmpire()` one empire at a time with one failing and its refusals, an API 1 module refused
  both points, no change built without a listener, and the schema's new `allow` entries.

### Part 6: switching off alliances, aid and messages ([#92](https://github.com/Dragonsys/realmforge/issues/92))

- **Settings**, all on by default: `diplomacy.alliances` and `diplomacy.aid` (empire) and `messages.players` (core, set
  through the family's game, so any family may turn it off). #92 sketched `messages: false`; a `messages` section keeps
  to the other settings' shape and leaves room for more keys. `diplomacy.alliance_size` is ignored when alliances are
  off.
- **What off means.** The page, tab and links are gone and their routes are not registered. Every service refuses, not
  only the page: `AllianceService` with `alliances_off`, `DiplomacyService::sendAid` with `aid_off`, and sending or
  replying to a message with `messages_off`. The API actions refuse with the same errors, and `GET /api/v1/me` leaves
  out `alliance` and the alliance's invitations. The Hall of Fame and final standings drop the alliance category and
  tags when alliances are off.
- **Messages keep what is not between players.** Admin announcements and system mail still reach the player. The inbox
  and the unread count stay for them, read only, with no Compose or Reply. `Core\Messages::allowPlayers(bool)` is set by
  the family when it builds the game; the core stays family-neutral.
- **Round modifiers.** Part 3's list gains `no_alliances`, `no_aid` and `no_messages`, each one line using these keys.
- **Schema and docs.** Checks for the new keys (a true or false each, and `messages` must be a list of settings),
  RULESETS.md and API.md updated. The demo leaves all three on, since it shows every feature; the test ruleset turns
  each off.
- **Rulesets.** `cornerkings` has no alliances, `seventh` has no aid, and a solo-race game may turn off all three.
- **Tests.** With each switch off, the page is a 404, the service and the API refuse, `me` leaves the part out, system
  mail still arrives and a player's reply is refused. With each on, today's behaviour stays.

**Built** ([#92](https://github.com/Dragonsys/realmforge/issues/92)). One change, no migration; the demo ruleset is
unchanged. Choices where this plan was silent:

- *No page of its own.* Alliances and aid are sections of the Diplomacy page, which also holds treaties and wars, so
  the page and its tab stay; the Alliance and Send aid sections and their forms are what go. The Messages page and its
  tab stay too, since the game's notices come there, with no New message form and no Reply form. What "routes are not
  registered" came to: a post to `/empire/act/<action>` for an action of a switched-off part is a 404 ("There is no such
  action."), checked by `Game::actionsOff()`; the API keeps the actions in its list and refuses them with the error.
- *Reads, not only actions.* With alliances off `AllianceService` answers its reads as if there were none: `of()` null,
  `together()` false, `invitations()`, `invited()` and `rankings()` empty. That one place makes every alliance-dependent
  rule behave: no "allied" refusal to a war, an attack or a hostile op (`DiplomacyService`), no ally marks in the target
  list (`Targets`), no alliance dropped when an empire falls (`Defeat`), no category in the Hall of Fame and no
  `alliance` detail in the final standings (`Game::finalStandings()` leaves the join and the key out, and the past round
  page leaves the Alliance column out when no row has the key). A round already holding alliances when a ruleset
  switches them off hides them and uses none; with the switch back on they return. There is no alliance chat, news
  feed or scoring beyond the ranking, and nothing else needed a change; an empire's score is its own.
- *Aid.* Only `sendAid()` refuses (`aid_off`, before every other check). A treaty type's `aid` flag stays valid and
  means nothing; `no_aid` is offered only while a treaty type allows aid, and the Round page's Aid row is on only then.
- *Messages.* `Messages::allowPlayers(bool)` and `playersAllowed()`; `Game` sets it from the new
  `RulesetInterface::messages()` (`['players' => bool]`), as a Saga or Traders game would from its own ruleset. `send()`
  and `reply()` refuse first, before the recipient is looked at. `notify()`, the inbox, threads, reading and deleting
  are untouched, so system mail (notices, the round-ended notice) still arrives and old conversations can be read and
  deleted. Admin announcements are not messages and show as before. The views get `$canWrite`.
- *Round modifiers.* `no_alliances`, `no_aid` and `no_messages` set `diplomacy.alliances`, `diplomacy.aid` and
  `messages.players` to false. The config usually leaves a switch that is on out, and a `set` must name an existing
  value, so an engine modifier (not a ruleset's own) may make the key (`RoundModifiers::locate()`'s `$create`). Each is
  offered only while its switch is on (`no_aid` also needs a treaty type that allows aid), so a ruleset that already
  turned a part off does not see it, and a ruleset hides one with `false` as it does the others.
- *The Round page.* The Features list has Alliances, Aid between partners and Messages between players, On or Off; the
  Limits section drops the size of an alliance without alliances.
- *`me`.* `alliance` is left out, not null, with alliances off; there is no invitations key in `me`, so nothing else
  goes.
- *Tests.* The test ruleset keeps all three on, because the alliance, aid and message tests use it; each switch is
  turned off by a config change in `tests/php/FeatureSwitchesTest.php` (services, API, `me`, notices, an alliance from
  before the switch, Hall of Fame and standings) and, over HTTP with the three modifiers, in
  `tests/php/FeatureSwitchesPageTest.php`. The modifiers and the schema have their own cases in `RoundModifiersTest`,
  `RoundInfoTest` and `RulesetSchemaTest`.

### Part 7: look and navigation (#58, #59, #100, #74, #71, #75, #61, #81)

Four batches, in this order, since each uses the one before: the footer and the Privacy Policy, names and navigation,
layout and sections, then colours and themes. Admin pages keep the engine's own colours, layout and names throughout, and a
ruleset that sets nothing looks as it does today. A ruleset's stylesheet and themes are served from its package by the
engine (a route per file in the package's `assets/` folder: `.css` and raster images), so they work under the strict
Content-Security-Policy with no inline styles. Colours reach the page as a generated stylesheet (`/theme.css`), not as
style attributes. All four batches are built.

- **A shorter footer** ([#61](https://github.com/Dragonsys/realmforge/issues/61)). One small line: the version, the
  copyright sign with the year, and "Source code" with the licence, split by bars. The year comes from the clock and
  "Source code" links to the repository. The licence is CC BY-NC-SA 4.0, the one in force since 2026-12-10 (the issue
  still names GPL v2). The rest of the old footer goes, and a "Privacy" link joins the line.
- **A Privacy Policy page** ([#81](https://github.com/Dragonsys/realmforge/issues/81)). A public `/privacy`, linked from
  the footer and the sign-up form. The engine's default text says what it stores and why (accounts, email addresses,
  sign-in times, rate-limit counters, session cookies, messages, API tokens), written from the tables and listed among
  the pages DEVELOPMENT.md's release review reads. The admin edits it in a new Privacy page, one text per language the
  game offers (table `privacy_policy`, `lang` and `body`, migration `core/0012_privacy_policy.sql`). Text is plain, with
  blank lines for paragraphs and every character escaped. With no edit, the default shows.
- **Names for things and pages** ([#59](https://github.com/Dragonsys/realmforge/issues/59)). Every hard-coded name in
  the views (Empire, War, Diplomacy, Market, Actions, Rankings, the page titles and headings) becomes a language key:
  `term.<name>` and `term.<name>s` for the singular and plural of what a player rules, and `page.<key>` for pages and
  menu entries. `Lang` already lets a ruleset's file override the engine's, with the engine's words as the fallback. A
  test scans the views for the engine's own terms, so a new view cannot bring a hard-coded one back. The demo renames a
  few, and RULESETS.md lists the keys.
- **Top navigation** ([#71](https://github.com/Dragonsys/realmforge/issues/71)). `Core\Navigation` builds the bar the
  layout prints. Every engine link gets a key (`rankings`, `news`, `hall_of_fame`, `round`, `empire`, `tokens`,
  `preferences`, `privacy`), and a module's link is `module:<name>`. A `navigation` section in the ruleset: `hide`
  (keys), `order` (keys; the rest follow in the engine's order) and `links` (a key, a label from the language file, a
  path on this site or an `https://` address, and who sees it: `all`, `players`, `empire` or `admin`). A link to a page
  the ruleset has turned off (part 6) is hidden automatically. The admin may override the ruleset's choices in a new
  Navigation page (stored as a server setting that wins over the ruleset's). `FamilyGame` gains `hasEmpire(int $userId)`
  for the "players with an empire" audience; modules still add links through `nav.links`, and a ruleset or the admin may
  hide them.
- **A full-width layout with columns** ([#75](https://github.com/Dragonsys/realmforge/issues/75)). `.page` fills the
  window with side padding on player and admin pages; running text (help, news, messages) keeps a readable line length;
  tables and panels use the room (panels side by side in a grid); and a family or ruleset may place panels in columns
  (`.columns` with `main`, `side` and `extra`), which stack into one column on phones.
- **A ruleset's own style and layout** ([#100](https://github.com/Dragonsys/realmforge/issues/100)). Page sections get
  stable keys: a partial wraps each section of the empire page, the war page and the others in `<section
  data-section="empire.stores">` and so on (`empire.stores`, `empire.pools`, `empire.debt`, `empire.buildings`, ...),
  and the list of keys is a constant that a test compares with the views, so a section cannot go missing from it. A
  `layout` section in the ruleset: `width` (`narrow`, `normal`, `wide`, `full`; classes in the engine's stylesheet, not
  inline values), `columns` per page (a number and a proportion from a fixed set), and per page which column each
  section goes in and in what order. A section it does not name keeps the engine's place, so a section added by a later
  engine release never goes missing. A package may ship a stylesheet (`assets/style.css`) loaded after the engine's. The
  schema refuses unknown section keys and bad widths. On a phone everything is one column, in the ruleset's order.
- **A ruleset's colours** ([#58](https://github.com/Dragonsys/realmforge/issues/58)). A `theme` section: `colors` (`bg`,
  `panel`, `line`, `text`, `muted`, `accent`, `ok`, `bad`, `warn`, each a hex colour the schema checks). The engine
  writes them as the CSS variables the stylesheet already uses, in `/theme.css`. With none set, the engine's colours are used.
- **Player-selectable themes** ([#74](https://github.com/Dragonsys/realmforge/issues/74)). A `themes` section: key =>
  `colors`, a `font` from a fixed list of safe stacks, and an optional stylesheet or background image in the
  package (the theme's name is the language key `theme.<key>`), with `default_theme`. The player picks one on the
  Preferences page, with a small swatch each (a class in the generated stylesheet, not a style attribute); it is saved
  with the account (`player_settings`, `ui.theme`) and follows them to every device. The admin may limit the offered
  themes and change the default (server settings `themes.offered` and `themes.default`). With one theme the choice is
  hidden, and visitors who are not signed in see the default. The `theme` section above is the ruleset's single default
  theme.
- **Rulesets.** All of it is data in the ruleset's config and package. Each ruleset gives itself its own colours, names
  and layout; none needs a class.
- **Tests.** They cover the footer's text and year, the privacy page's default, an admin edit and its escaping, term
  overrides and the view scan, navigation hide, order, audience, an external link, an admin override and a page turned
  off by part 6, the section-key constant against the views, and the schema's refusals. They also check that theme
  colours reach `/theme.css`, a bad colour is refused, the player's choice is saved and used, admin pages ignore all of
  it, and the CSP header still forbids inline styles.

**Built in batch 1** (the footer, [#61](https://github.com/Dragonsys/realmforge/issues/61), and the Privacy Policy,
[#81](https://github.com/Dragonsys/realmforge/issues/81)). It adds migration
`database/migrations/core/0012_privacy_policy.sql` (table `privacy_policy`). `Core\PrivacyPolicy` stores and splits the
text, `Controllers\PrivacyController` is the public page and the admin's page (`/admin/privacy`, with a menu entry),
and `Lang::available()` lists the languages a game offers (every two-letter file in `lang/engine` and the ruleset's
`lang` folder; today `en`). Where this plan was silent, the footer became
`RealmForge <version> | © <year> | Source code (CC BY-NC-SA 4.0) | Privacy` (the source and the licence link to the
repository and the licence deed, `Version::SOURCE_URL` and `Version::LICENCE_URL`), the year is the clock's in UTC, and
the admin pages share the footer (and its Privacy link). Since 0.5.0 a module's `footer.links` follow Privacy, and a
listed game adds a "Find other games" link. There is no Privacy link while migrations wait or in the installer.
`/privacy` is registered whatever the ruleset, so it works with no game running. The page's language is
`Lang::locale()`, and a language with no text of its own shows the default in that language and never another
language's text. The default is the language key `privacy.default` (`{name}` is the game's name), written from the
tables and from what the code keeps and deletes, and DEVELOPMENT.md's release review reads it. The text is plain:
blank lines make paragraphs, one line break stays a break, and everything is escaped. An empty save deletes the
language's row. A text must be valid UTF-8 and at most 60,000 bytes. The admin form shows the default beside each
language's text to copy from. The sign-up form links to the page, and the ruleset switch keeps the texts.

**Built in batch 2** (names for things and pages, [#59](https://github.com/Dragonsys/realmforge/issues/59), and the top
navigation, [#71](https://github.com/Dragonsys/realmforge/issues/71)). For names, `lang/engine/en.php` gets six
`term.*` keys and nineteen `page.*` keys. `Lang` fills `{term.x}`, `{Term.x}`, `{a_term.x}`, `{A_term.x}` and
`{page.x}` in every text before it fills parameters (so a typed name is never read as one) and gives views `term()`,
`aTerm()` and `page()`. The scan test reads every view except the admin pages and the installer. The removed keys
`round.menu` and `footer.privacy` are now `page.round` and `page.privacy`. For navigation there are `Core\Navigation`,
`Core\NavigationSettings` and `Controllers\NavigationController` (`/admin/navigation`, in the admin menu), and the
admin's choice is the server setting `navigation` (no migration). Where this plan was silent, the choices were these.
The privacy link is a footer link (it can be hidden, not ordered, and the sign-up form keeps its own). The sign-in,
sign-out and admin controls are not links of the bar. The default order is the public pages, the modules' links, the
ruleset's links, then the player's, and a module's links share one key and are attributed through
`Hooks::applyOwned()`. The admin's list replaces the ruleset's `hide` and `order` wholesale and leaves its `links`, and
the switch to another ruleset deletes the choice while the Settings page's reset keeps it. An `https://` link has
`rel="noopener noreferrer"` and no `target`, and a ruleset has at most 12 links. Part 6 switches take no page off
(they take sections and forms), so what the bar leaves out is the pages a ruleset does not use, from the new
`FamilyGame::pagesOff()` (the empire family: War, Day plans, Market, Bank, Offers, Actions), which the tabs use too.
The new interface methods are `RulesetInterface::navigation()` and `FamilyGame::hasEmpire()`, `navigation()` and
`pagesOff()`. The demo is version 1.14.0.

**Built in batch 3** (the full-width layout, [#75](https://github.com/Dragonsys/realmforge/issues/75), and a ruleset's
own layout and style, [#100](https://github.com/Dragonsys/realmforge/issues/100)). `Core\Sections` holds the 73 section
keys of 16 pages (0.5.0's Map page makes it 76 keys of 17, and 0.6.0's `war.group` 77) and does the placing. A view
wraps a section in `$ui->open('empire.stores')` ... `$ui->close()` and prints the page with `$ui->place('empire')`, and
`View` gives every template `$ui`. `Core\RulesetAssets` and `RulesetAssetsController` serve
`GET /ruleset/assets/{file}`. The new interface methods are `RulesetInterface::layout()` and `FamilyGame::layout()`.
There is no migration. Where this plan was silent, the choices were these:

- **Ordering by rendering, not by CSS.** The sections are kept aside as they are written and printed in their final
  order inside `<div class="columns cols-N p-A-B">` with one `<div class="column main|side|extra">` each. CSS `order`
  and inline styles are out: a phone's single column is the DOM order (`main`, `side`, `extra`), which is the order the
  ruleset wrote, and the policy is untouched. A section a view leaves unplaced (an old override of a page view that
  includes an engine partial) still prints, after the view's content.
- **Where unnamed sections go.** In `main`, in the engine's order, after the sections `main` names, or where a `*` in
  its list stands (once, only in `main`), so a layout written before a section existed never loses it. A named section
  the page does not have is skipped, an empty column is left out, and a section is named once on a page.
- **The shape.** `layout.width` is one of `narrow` (48 rem), `normal` (1000 pixels, the old width), `wide` (1400
  pixels) and `full` (the default), classes `w-*` on `<main class="page">`. `layout.pages.<page>` takes `columns` (1 to
  3, named `main`, `side`, `extra`), `proportion` (a fixed set per number of columns: `1:1`, `2:1`, `1:2`, `3:1`, `1:3`
  for two; `1:1:1`, `2:1:1`, `1:2:1`, `1:1:2` for three) and `place`. The pages are the player pages of the empire
  family; the keys are in RULESETS.md. Pages with one card (founding an empire, sign-in, the Privacy Policy, errors) and
  the admin pages have no sections, and a module's page has none either.
- **Without a layout** the sections sit in a CSS grid (`.sections`): the 38 small ones (`Sections::PANELS`) side by
  side, every other on a row of its own, in the order the views wrote them, which is the order of the lists. The page is
  full width by default (`--page-pad` of 1 to 3 rem each side), and a card's direct paragraphs and lists stop at 75
  characters.
- **The stylesheet** is the package's `assets/style.css`, linked after `site.css` with `?v=` and the first 12 hex digits
  of its SHA-256. The route is built to take more than one file for the themes of the next batch. The name rule
  (letters, digits, dots, dashes, underscores, no `..`, no sub-folders), the extension table `RulesetAssets::TYPES`
  (`css` now; the background image adds its types there) and the version are shared, and the file must resolve inside
  `assets/`. It sends `Cache-Control: public, max-age=86400`. Admin templates (under `admin/`) get `w-full` and no ruleset
  stylesheet.
- **Add-on rulesets.** A ruleset's own view that replaces a page keeps working but is not arranged by `layout` until it
  wraps its sections the same way; a page that places nothing prints what it has. Nothing changes for one that sets no
  layout, other than the full width.
- The demo is version 1.16.0: a wide page, the empire page in two columns (2:1) with the stores, pools, bonuses and
  news beside the rest, a small `assets/style.css` (all 1.15.0), and its treaty types named in full (1.16.0).

**Built in batch 4** (a ruleset's colours, [#58](https://github.com/Dragonsys/realmforge/issues/58), and
player-selectable themes, [#74](https://github.com/Dragonsys/realmforge/issues/74)). The new classes are `Core\Themes`,
`Controllers\ThemeController` (`GET /theme.css`) and `PreferencesController::saveTheme()` (`POST /account/theme`), and
the new interface methods are `RulesetInterface::theme()` and `FamilyGame::theme()`. There is no migration, since the
choice is the player setting `ui.theme`. Where this plan was silent, the choices were these:

- **The sections.** `theme` and each entry of `themes` take the same four settings: `colors`, `font`, `stylesheet`
  and `background`. With `themes`, `theme` is what each of them starts from (their colours go over its colours, their
  other settings replace its ones). Without `themes`, it is the one theme, key `default`, and there is no choice.
  `default_theme` is a top-level key naming one of `themes` (the first when it is left out). A theme's name is the
  language key `theme.<key>` (an item name, like a unit's), so it translates; there is no `name` setting.
- **`/theme.css` and caching.** The page links `/theme.css?t=<theme>&v=<hash of the text>`. The file behind an address
  is the same for everyone with that theme, so it is cacheable (`public, max-age=86400`, and a changed theme is a new
  address). Only the address depends on the player, and the page that carries it is never shared. Without `t`, the
  server's default is served with `no-cache`. The generated sheet also holds a swatch class for every theme, so the
  Preferences page needs no style attribute. It is not linked when a theme sets nothing and there is nothing to
  choose, so a ruleset that sets nothing is unchanged. It is linked after `site.css`, then the ruleset's `style.css`,
  then the theme's own stylesheet, on player pages only (`View::useTheme()`).
- **Fonts.** `system` (the engine's own, `--font` in `site.css`), `humanist`, `serif` and `mono`: stacks of fonts every
  system has, so nothing is downloaded and the policy needs no change. The page's font is the new variable `--font`.
- **Derived values.** `color-scheme` is light or dark from the background colour's luminance, and the text of a button
  (`--on-accent`, new in `site.css`) is dark or white from the accent's, so a light theme or a dark accent stays
  readable with no more settings.
- **Images.** `RulesetAssets::TYPES` gains `png`, `jpg`, `jpeg`, `webp` and `gif`, each with its own type. SVG stays
  out: it is a document that can carry script, which would run on the site's own origin if its address were opened, and
  the policy should not be the only thing standing in the way. A theme's `background` is written as `url()` through the
  asset route with the same content version, and covers the window (`cover`, fixed).
- **Files.** The schema checks the names (one plain name, a `.css` for `stylesheet` other than `style.css`, an image for
  `background`); `Rulesets::read()` checks that the files exist, and a package that lacks one is not offered, with the
  file named.
- **The player's choice.** On the Preferences page, only with two or more themes offered, as radio buttons with a swatch
  each. A visitor not signed in, and a player whose saved choice is gone or not offered, gets the default; the saved
  choice is kept, so it works again if the theme is offered again.
- **The admin's limits.** `themes.offered` and `themes.default` are text settings on the Settings page, under "Themes",
  with the ruleset's theme keys listed there; the page checks them against the ruleset (unknown keys, a default that is
  not offered). The settings reset clears them with the rest.
- **Add-on rulesets.** Nothing changes for one that extends `ConfigRuleset`, and none that sets nothing looks different.
  The pages now read their font from `--font`, and a ruleset's own `style.css` that sets `font` on `body` still wins.
- The demo is version 1.17.0: the `theme` section sets a humanist font, and three themes: Hearth (the default), Moonlit
  (with a background image generated for it) and Parchment (light, serif, with its own stylesheet).

**With 0.4.0**, `cornerkings` and `seventh` can be built in full: a clock-based day, defeat and starting over, rounds
that a player's action ends, offers and events, and the module host for the casino and lottery. Every ruleset gains its
own look, names and navigation.

## 0.5.0: names, images and maps

0.5.0 was released on 2026-12-20. It has four planned items, all built: **land and acre names**
([#171](https://github.com/Dragonsys/realmforge/issues/171)), **images and maps**
([#70](https://github.com/Dragonsys/realmforge/issues/70), designed below in four batches), the admin's
**player editor** ([#177](https://github.com/Dragonsys/realmforge/issues/177), part 3) and **players as admins**
([#203](https://github.com/Dragonsys/realmforge/issues/203), part 4). Part 5 lists what was added besides, from the
engine's own issue list. Every new setting defaults to today's behaviour, so a ruleset that sets none plays and looks
as on 0.4. Every new `RulesetInterface` method has a default in `ConfigRuleset`, and the `hearthvale` ruleset gains a small
use of each new setting.

### Part 1: land and acre names ([#171](https://github.com/Dragonsys/realmforge/issues/171))

A ruleset may rename the land and the acre, as it can the empire and the alliance: `term.land`, `term.acre` and
`term.acres` in its language file, so a space game can say "planets". Every player page, news line and refusal uses
them, and a count takes the singular for exactly one. **Built** (see the changelog); a test scans the views for a bare
"land" or "acre".

### Part 2: images and maps ([#70](https://github.com/Dragonsys/realmforge/issues/70))

Four batches, one issue and one PR each, in this order:

| Batch | Content | Needs |
|-------|---------|-------|
| 1 | Images for rulesets (built): the `images` config section, `$img` in the views, the pages show the pictures, a logo and a banner, generated art for the demo | nothing |
| 2 | Images for modules (built): a module's own `assets/` folder, its own route, `images` in `module.json` | batch 1 |
| 3 | The map (built): storage per round, grid, hex and graph maps, a fixed layout or one generated at the round's start, empires placed at founding, the `/map` page, `GET /api/v1/map`, the admin's map | nothing |
| 4 | Map rules (built): reach for attacks and ops, travel time, distance on targets, fog of war | batch 3 |

Images come first: they are the smaller change, and the map's terrain art reuses them. The map is core and
family-neutral, so Traders can use it for sectors ([TRADERS_PLAN.md](TRADERS_PLAN.md)) and Saga for its tile maps.

**Images** (batches 1 and 2).

- **Config.** A top-level `images` section, kind to key to file, the file being one in the package's `assets/` folder.
  The kinds are `logo`, `banner` and `favicon` (one file each; the favicon is a square PNG, added in
  [#185](https://github.com/Dragonsys/realmforge/issues/185)) and eight lists of key => file: `races`, `units`,
  `buildings`, `land_types`, `ops`, `attack_types`, `resources` and `terrain` (the map's, used since batch 3). The
  schema refuses an unknown kind, a key the matching section does not have, a name that is not a plain file name, and
  any extension but `png`, `jpg`, `jpeg`, `webp` and `gif`. SVG is not accepted, for now: it is a document that can
  carry script.
- **Serving.** The existing `/ruleset/assets/{file}` route serves them. The shared code moves to `Core\AssetFiles`, so
  modules can use it in batch 2. The URL carries a version taken from the file's content, and an image is served with
  `Cache-Control: public, max-age=31536000, immutable`, since the URL changes with the file (a stylesheet keeps its
  day). The Content-Security-Policy already allows `img-src
  'self'` and stays as it is.
- **In the views.** `Core\Images` builds the `<img>` tags, and the views get it as `$img`, the way they get `$ui`. A tag
  has a size class (`img-icon`, `img-card` or `img-banner`, defined in `site.css`), never an inline style, the file's
  own width and height, `loading="lazy"`, and an alt text that is the thing's name or empty when the page prints the
  name beside the picture. A picture sits beside the text and never replaces it. A thing with no picture, a file that is
  missing and an admin page all give no tag, and the page reads as it did.
- **Where.** The header (logo), the front page and the Round page (banner), the founding form and the overview (race),
  land, buildings, forces, the War page (the unit picker, ops and attack types), the market, and the stores and pools.
  Admin pages show none.
- **Limits and warnings.** At most 300 images a package, 512 KB each, 1024 pixels a side (2400 for the banner). A
  package check reports a missing file, an unreadable image or a limit passed as a warning on the admin Ruleset page,
  not a refusal: the game runs, and the text shows where a picture is missing.
- **Art.** Never taken from an original game. The demo's pictures are painted WebP files in its `assets/`: icons on a
  transparent background for every race, land type, building, unit, resource, op, attack type and kind of ground, a logo
  and a banner.
- **Favicon ([#185](https://github.com/Dragonsys/realmforge/issues/185)).** Built. A single `favicon` image, a square
  PNG of 16 to 512 pixels (a warning, like the other limits), is linked from every page's head with `rel="icon"` and
  `rel="apple-touch-icon"`. A ruleset with none, or a missing file, gets the engine's own icon
  (`public/assets/favicon.png`), and `public/favicon.ico` is a real file with the same picture, so a direct request is
  never a 404. The engine's icon files were replaced by generated art in
  [#204](https://github.com/Dragonsys/realmforge/issues/204), and the demo (version 1.21.0) has a favicon of its own.
- **Modules (batch 2).** A module may ship its own `assets/` folder, served by `/module/assets/{module}/{file}` for an
  installed, enabled and verified module only, and name pictures in `module.json` (`images`: `banner`, `icon` and keys
  of its own). The module's class gets `ModuleContext::image()`, its views `$modImg`. The chronicle module gets a
  banner. Built; see "Built in batch 2" below.

**Maps** (batches 3 and 4).

- **Storage.** Core and family-neutral: places and occupants, never empires. Tables `maps`, `map_places`, `map_links`
  and `map_occupants` (migration `core/0013_maps.sql`), all per round and cleared with the round.
- **Kinds.** `grid` (4 or 8 neighbours), `hex` (axial coordinates, 6 neighbours) and `graph` (named places and weighted
  links: sectors, planets, counties). The layout is fixed in the config, or generated at the round's start by a built-in
  generator (terrain weights, then smoothing) that uses the game's dice, with a ruleset class hook as the escape hatch.
  Limits: 2,500 cells, 500 places and 5,000 occupants; the Traders family asks for up to 5,000 places (0.9.0).
- **Placement.** At founding: spread out, random, fixed, or by a class hook. A full map refuses with `map_full`, and a
  restart places the empire anew. The empire family places `empire`, `camp` (raider camps) and `item` (with an owner: a
  holding) occupants.
- **The page.** `/map` renders the map on the server as an inline SVG, with every position an attribute so the policy
  holds, every place a link with a title, and a plain list of the places below as the text version. `?place=` shows a
  place's details with no script. It has its own layout page.
- **The API.** `GET /api/v1/map` is built from the same view as the page, so fog cannot leak through it. `me` gains
  `empire.place`. The admin's `/admin/map` shows the whole map, and "regenerate" works only before the first empire
  exists.
- **Rules (batch 4).** As data: `rules.attack.max_distance`, `adjacent_only` and a `range` per attack type or op (refusal
  `out_of_reach`), `rules.travel` (minutes per step), targets gain `distance` and `reach`, a filter and a sort, and fog is
  `none`, `radius` or `explored`, applied to the page, the API, the target list and a module's reader alike. Class hooks
  `mayReach()`, `travelMinutes()` and `sight()` are the escape hatch, and a round modifier may change `map.rules.*`.
  Rankings are unchanged.

**Decided** (2026-12-16):

1. A missing image falls back to the text, with a warning on the admin Ruleset page, not a refusal.
2. No SVG in packages for now.
3. An image is cached for a year as immutable, since its URL changes with the file.
4. The limits are 300 images a package and 512 KB each, 1024 pixels a side (2400 for the banner).
5. The map is rendered as inline SVG with a text list below it: a CSS grid cannot place hexes or graphs without inline
   style.
6. A map is optional for a ruleset, and nothing changes without one.
7. The generator is data first, with a class hook as the escape hatch.
8. A past round does not keep its map in 0.5.0 (a snapshot for the Hall of Fame may come later).
9. Modules get read-only map hooks now; writes later.
10. Fog applies to the target list as well, as a ruleset setting; the rankings do not change.
11. A fixed map names its places with language keys, a generated one with name templates.
12. The admin changes the map only before the first empire exists, with a regenerate button.

**Built in batch 1** (images for rulesets). One change, no migration. `Core\AssetFiles` holds what the asset route
needs (names, types, the path inside the folder, the content version and the cache header); `RulesetAssets` keeps its
public behaviour and finds the package of a ruleset. `Core\Images` is `$img` in every player template: `View` gives
admin templates an empty one, so they show nothing. Choices where this plan was silent:

- *The tag.* `$img->tag($kind, $key, $size, $named)`: `$named` says the page prints the name beside the picture (the
  default), which gives `alt=""`; with `false` the alt text is the name from `Lang`. The banner's alt text is the game's
  name, and so is the logo's when `$named` is false. The width and height come from `getimagesize()`, read once a
  request. A file that cannot be read gives no tag.
- *The header's logo (#211).* `Images::headerLogo()` gives the ruleset's logo as an `img-logo` tag at the header's height
  (the engine's logo has the same), without lazy loading; its alt text is empty, or the game's name when `images.logo_has_name`
  is true, which also leaves the name's text out of the header (`Images::logoHasName()`).
- *The section.* `RulesetInterface::images()` returns every kind with its defaults: `logo` and `banner` as a file name
  or null, `logo_has_name` as a bool (false), each other kind as key => file (empty when unset). `FamilyGame::images()` passes it on. `terrain` was accepted
  with any short lowercase key until the map named its terrain types; since batch 3 its keys must be terrain of the map
  when the ruleset has one.
- *Checks.* The schema checks names, kinds and keys. `Images::warnings()` is the package check (a missing or unreadable
  file, 512 KB, 1024 pixels a side, 2400 for a file used only as the banner, 300 distinct files); the admin Ruleset page
  shows what it finds for the running ruleset in a notice.
- *Where a picture cannot go.* An `<option>` cannot hold an image, so the War page's attack-type and op selects keep
  their text; the pictures show in the unit picker, the books list, the reports, the outgoing attacks and the outcome
  headings. The market shows one beside each good, a unit's or a resource's.
- *Art.* The demo's icons, logo and banner, painted WebP files in its `assets/` (demo 1.24.0 replaced the first small PNG set).
- *Round modifiers.* `peaceful` takes the attack types and ops out of the config, so `RoundModifiers::apply()` takes their
  pictures out of `images` too; the schema would refuse a picture for something the ruleset no longer defines.
- *The demo* is version 1.18.0, which needs 0.5 (`^0.5`).
- *Add-on rulesets.* Nothing has to change. A ruleset with no `images` section looks exactly as before; one that wants
  pictures adds the section and the files, and needs `^0.5`.

**Built in batch 2** (images for modules). One change, no migration. `Core\ModuleImages` is a module's `images` section
and its tags, `Modules::assetPath()` and `assetUrl()` decide what may be served, and `ModuleAssetsController` answers
`GET /module/assets/{module}/{file}`. Choices where this plan was silent:

- *Module API.* Pictures are module API 2: `ModuleContext::image()` and `images()` throw a `ModuleError` on API 1, and
  an API 1 manifest with files under `images` has a problem (an empty section is fine). There is no API 3, because this
  is a small addition to API 2. The manifest had no engine range then, so a module that needed 0.5 said so in its README (0.7.0 made the range required).
- *The helper.* `image($key, $size = 'icon', $alt = null)` gives the tag or an empty string. The alt text is empty
  unless given, except `banner`, which defaults to the module's title. The size, the width and height, lazy loading and
  the escaping are `Images::element()`, which batch 1's `Images::tag()` now uses too; `Images::fileWarnings()` and
  `Images::dimensions()` are shared the same way, so there is one copy of each.
- *The views.* A module's templates get its pictures as `$modImg` (`View::withModuleImages()`), not as `$img`: the
  layout is rendered by the same view, and its logo must stay the ruleset's. `$img` is still the ruleset's pictures in a
  module's page. `Modules::routes()` became an instance method, since it needs the module's pictures. Admin templates
  get none.
- *Serving.* A picture is served when the module is installed, switched on, running here (no `offReason()`), at the
  installed version. Only images are served: a module has no
  stylesheet route. Every refusal is the same plain 404.
- *Checks.* `ModuleImages::problems()` is part of the manifest check (a bad key, name, extension or SVG, an `images`
  that is not an object, `images` on API 1); `ModuleImages::warnings()` finds a missing or unreadable file and the
  limits of batch 1, and `Modules::available()` gives them as `warnings` for the admin Modules page.
- *The menu.* A module's icon beside its menu link is not offered: a `nav.links` entry is a `[path, label]` pair, and
  widening it touches the navigation, its admin page and every filter. It can come with a later change.
- *Art.* The chronicle shows a banner at the top of its page: a small 960 by 120 shape banner in version 1.1.0, and from
  version 1.2.0 a painted campaign table under lamplight (2172 by 434, `assets/banner.webp`). It is on module API 2, with
  its page showing the banner first.
- *Add-on modules.* Nothing has to change. A module that wants pictures says `"api": 2`, adds `images` and an `assets/`
  folder, shows them with `$modImg` or `image()`.

**Built in batch 3** (the map, [#70](https://github.com/Dragonsys/realmforge/issues/70)). One change, migration
`core/0013_maps.sql`. The core holds the map: `MapSpec` (the section: defaults and checks, shared by the schema),
`MapTopology` (who is next to whom, and distances), `MapGenerator`, `MapStore` (the four tables), `GameMap` (the
service), `MapReader` (the read-only face for modules) and `MapDrawing` (the SVG's numbers). The empire family's
`Engine\EmpireMap` builds the `GameMap` and says what the family keeps. Choices where this plan was silent:

- *When it is made.* At the round's start, inside the transaction that starts the round (`Game::setUpRound`). A running
  round that has no map yet (the ruleset gained one, or the server was updated) gets it the first time anything needs it
  (`GameMap::ensure()`, safe when two requests race), with the empires already playing placed on it.
- *The section.* `kind`, `width` and `height` (a grid or hex map) or `places` and `links` (a fixed graph) or `count`
  and `density` (a generated graph), `neighbours` (4 or 8 on a grid; 6 for a hex map), `terrain` (each with `weight`,
  `color` and `start`), `smoothing` (0 to 5), `name`, `layout` (rows of terrain keys for a fixed grid or hex map) and
  `start` (`mode`, `per_place`, `places`). With no `terrain` there is one, `open`. A ruleset class gets two hooks,
  `mapLayout()` (its own places and links) and `mapPlace()` (the place for a new occupant, used with `start.mode:
  class`); `ConfigRuleset` answers null to both.
- *Keys.* A grid or hex cell is `col_row`; a hex map stores axial `x` (q) and `y` (r) and keeps the column as
  `q + floor(r/2)` in the key, so the key reads like a grid's. A graph's places have keys of their own (`p1` to `pN` when
  generated).
- *The generator.* Each cell draws its terrain by weight from the game's dice; then `smoothing` passes give a cell the
  terrain more than half its neighbours have. A generated graph is a jittered grid of places linked right and down, plus
  diagonal links with the chance `density`, so it is always connected. A layout from a class is checked by
  `MapGenerator::problems()`; a bad one is a `LogicException`.
- *Placement.* `spread` takes the free place farthest from every empire and camp (by steps, or by the links' weights on a
  graph), ties by the dice. `random` takes any free place, `fixed` takes `start.places` in order, and `class` asks the
  ruleset and falls back to `spread` when it answers null. A place holds `start.per_place` empires (default 1) and is
  never on a terrain with `start: false`. It holds one camp, and any number of items, which ignore `start`. An empire
  with no place refuses with `map_full` and its founding is rolled back, while a camp with no place stays off the map.
  A restart is placed anew. An empire that falls (dead or out) leaves the map and its place is free, and if it is
  brought back it is placed again.
- *Names.* A place is named by the lang key `place.<key>` (a fixed map), else a fixed graph's key made readable, else
  the `name` template (`{terrain}`, `{n}`, `{x}`, `{y}`). A terrain is named `terrain.<key>` or `name.<key>`. What stands
  on a place is named by `EmpireMap` (an empire by its name, a camp by the ruleset's word for it).
- *The page and the API.* `GET /map` and `GET /api/v1/map` both come from `GameMap::read()`, which is `view()` plus
  `detail()`. The API answers `{map, place}`; an unknown `?place=` is the refusal `no_such_place` (404 on the page, 422
  on the API). `me.empire.place` is null without a map. The `map` page has the sections `map.board`, `map.place` and
  `map.places`. The nav link `map` shows only when the ruleset has a map. The terrain art uses the existing `terrain`
  image kind; its keys must now be terrain of the map when the ruleset has one.
- *The admin.* `/admin/map` and `POST /admin/map/regenerate` exist only for a ruleset with a map. Regenerate is refused
  with `map_locked` once the round has an empire (an Orders game: once it has a side, since 0.7.0).
- *Clearing.* `RoundService::end()` and `RulesetSwitch` delete the round's `maps` row; the other tables go with it
  (foreign keys with `ON DELETE CASCADE`).
- *Modules.* `ModuleContext::map()` (module API 2) gives a `MapReader`: `kind()`, `view()`, `places()`, `place()`,
  `occupants()` and `whereIs()`. It is null for a ruleset with no map and has no write methods.
- *Seams for batch 4.* `GameMap::view($roundId, $viewer)` is the one place the page, the API and the modules read the
  map, so fog is applied there once. `FamilyGame::mapSubject()` says who is looking. `MapTopology::adjacency()` and
  `distances()` give reach, travel time and target distance for every kind of map.
- *The demo* is version 1.19.0: a hex map of nine by seven with five terrains, a lake that nobody starts on, and one
  generated picture for each terrain.
- *Add-on rulesets.* Nothing has to change. A ruleset with no `map` section looks exactly as before.

**Built in batch 4** (map rules, [#70](https://github.com/Dragonsys/realmforge/issues/70)). One change, migration
`core/0014_map_seen.sql`. `MapSpec` holds the `rules` (checks and defaults), `GameMap` reads them (`checkReach()`,
`travelMinutes()`, `reachFrom()`, `sight()`), and the empire family asks in `CombatService`, `OpService` and `Targets`.
Where this plan was silent, the choices were these:

- *No place, no rule.* Reach is refused only when both empires stand on the map and are out of reach. An attacker or a target
  with no place (a map that was made late and is full, an empire that fell) is let through, and no travel time is added.
  Raids and scouting of raider camps are not limited: a camp has a place, but the rules speak of empires, and a raid has no
  travel time of its own to add to.
- *Reach.* Distances are `MapTopology::distances()`: steps on a grid or hex map, link weights on a graph. `max_distance`,
  `adjacent_only` and a type's `range` (a distance, `adjacent` or `any`) are all checked against it. A type's `range` replaces
  the general limit for that type. `op` has its own `max_distance`, `adjacent_only` and `range`, and a setting it leaves out
  follows `attack`'s. A list that asks without a type (`check()` with null, the War page's pickers and target list) asks
  whether any type would reach. The check is in `CombatService::check()` and `OpService::checkReach()`, before anything is paid, so
  it is a normal refusal with nothing spent; `cast()`, `castPlanned()`, `chance()` and `sendPlanned()` ask it too.
- *Travel time.* One clear shape: `rules.travel.minutes_per_step`, minutes for each step of the distance. The family already has
  delayed arrival (an attack type's `travel_minutes`, an op's `delay_minutes`), so the map's time is added to it: an attack that
  had none may now be on its way, and an op that had none is queued. A turn or resource cost per step was left out: it would be a
  second system beside the one the family has. Expeditions have no target and are not changed.
- *Targets.* The rows gain `distance` (null without a place, a route or sight) and `reach` (true, false, or null where fog hides
  the empire). The filter `reach` keeps only those known to be in reach, and the sort `distance` puts those with none last. The
  attack and op pickers use the same check, so an empire out of reach appears under "Why is it not listed?".
- *Fog.* One door, `GameMap::view()`: a place that is not in sight (or, for `explored`, not seen before) is left out of the
  view together with its links, so nothing about it can leak through the page, the API or a module. A place seen before
  is kept with its terrain and no occupants, and is marked `visible: false`. A viewer with no place sees nothing. In the target
  list an empire out of sight stays (the rankings show it) with no distance and a null reach, and a refusal for it does not
  say how far it is. A ruleset class can give a game fog that has none in its data (the view then says the mode is `custom`).
- *Explored.* `map_seen` is written when a view or a target list is read for an empire (a place that is newly in sight is
  inserted once), is per round, and goes with the round's map. An empire that falls or is placed anew forgets what it saw.
- *Modules.* A reader with no player sees nothing under fog; `as($userId)` reads for a player. `whereIs()` now goes through
  the view, so it answers null for a thing that fog hides.
- *Round modifiers.* A modifier changes `map.rules` values like any config path (`set`, `scale`, `off`), and the schema checks the
  result. `peaceful` takes the `range` entries of the attack types and ops it removes, as it does their pictures.
- *Cost.* A game with no `rules` and no class hooks does no extra work: reach is not asked, and fog is off. The class hooks are
  passed to the map only when the ruleset's class overrides them.
- *The demo* is version 1.20.0 here (1.21.0 adds a favicon): an attack reach of five steps, three for a volley, scouting anywhere, and fog within four steps.
  It has no travel time, so its attacks and ops stay instant.
- *Add-on rulesets.* Nothing has to change. A ruleset with no `rules` looks exactly as before; one that wants them adds the
  key and needs `^0.5`.

### Part 3: the admin's player editor ([#177](https://github.com/Dragonsys/realmforge/issues/177))

One page per player, `/admin/players/{id}`, for what an admin has to do by hand: rename a player, give them a new
password, ban or lock them, sign them out, and fix their game. The page is one form, filled in with the current values,
with one reason and one save button at its end; options such as ending protection are checkboxes. Built in the core and
the empire family; the rules are in [CORE_SPEC.md](CORE_SPEC.md#admin-panel).

- *Account half (core).* The player's name (the sign-up rule), a Banned checkbox, a lock time with a lift-the-lock
  checkbox (`users.locked_until`, no task needed to lift it), reset the password (a generated one, shown once) and sign
  out everywhere (`users.session_version` and the API tokens) as checkboxes, and the email shown but never editable.
- *Game half (family).* `FamilyGame::playerEditor()` returns a `PlayerEditor`, so the core names no family:
  `describe(int $userId): ?array` gives a heading, facts and the form's fields with their types (`text`, `number`,
  `decimal`, `choice`, `checkbox`, `note`) and current values, and `apply(int $userId, array $input): list<array{action, changes,
  notice}>` makes every change that differs, or is ticked, and returns one entry for each. The empire family's
  `EmpireEditor` renames the empire, sets exact amounts and turns, ends or gives back protection, and brings an empire
  back into play (last, so amounts set in the same save count), all through `EmpireService::change()`.
- *One save.* `PlayerAdmin::save()` does the account's changes and then the family's in one transaction (the name, the
  ban, the lock, the password or sign out, then the game), so a refusal anywhere keeps nothing. The Players list keeps
  its quick Ban and Lift ban forms.
- *Admin log.* `admin_log` records every change, one row each, with the save's required reason, in the same transaction
  as the changes. `admin_user_id` is the acting player admin's account (empty for the server password), since players can
  be admins ([#203](https://github.com/Dragonsys/realmforge/issues/203), roles in [CORE_SPEC.md](CORE_SPEC.md#admin-roles)).
- *Decisions.* Every change needs a reason (1 to 255 characters), including lifting a ban. A lock lasts at most 365
  days. A returned empire that the ruleset would defeat again at once is refused. Protection given back counts the turns
  spent as none (DailyTurns) or starts the clock again now (the timed models). No migration of existing rows; the new
  columns default to no lock and version 0. `RulesetInterface` was unchanged by this part; the ruleset's own fields came later (part 5), with defaults, so an add-on ruleset needs no change.

### Part 4: players as admins ([#203](https://github.com/Dragonsys/realmforge/issues/203))

A player can be an admin, with one of three fixed roles, so that helping run a server does not mean sharing the server
password. The rules are in [CORE_SPEC.md](CORE_SPEC.md#admin-sign-in) and [CORE_SPEC.md](CORE_SPEC.md#admin-roles).

- *Roles.* `users.admin_role`: `moderator`, `gamemaster` or `admin`, each including the one before, in one table in code
  (`AdminRoles::PAGES`, route to lowest role; anything not listed needs `admin`). The guard, the menu and the forms all read it.
- *Sign-in.* The server password stays as the fallback and acts as a full administrator. A player with a role signs in to the
  game, opens `/admin/login` and types their own password again. The account is asked again on every admin request, so a
  removed or changed role, a ban, a lock, a password reset, "sign out everywhere" or a game sign-out ends the session.
- *Who gives roles.* Only the server password: the editor's one form shows it an Admin role select, saved with the same
  reason in the same transaction, with its own `player.role` log row. Nobody changes their own role.
- *The editor by role.* A moderator uses the name, Banned, the lock and sign out everywhere; a gamemaster also the password
  reset and the game section (`AdminRoles::PLAYER_FIELDS`). The form leaves out what the role may not use, and
  `PlayerAdmin::save()` refuses the whole save when a post carries it anyway (`role_not_allowed`).
- *Decisions.* A player whose role is above the admin's cannot be changed by that admin (otherwise a gamemaster could reset
  an administrator's password and sign in as them). A banned or locked player keeps the role but cannot get in. The admin log
  records the acting account in `admin_user_id`, and the header names who is signed in. No migration of existing rows: the
  new column defaults to no role.

### Part 5: what else 0.5.0 holds

Built from the engine's own issue list, each as its own change; the changelog has the details and CORE_SPEC.md and
MODULES.md the rules.

- **Restoring a backup** ([#178](https://github.com/Dragonsys/realmforge/issues/178)). The Backups page restores a finished
  backup or an uploaded `.sql.gz`: `Core\DumpReader` and `Core\BackupInspector` accept only the format `BackupService`
  writes, `Core\RestoreService` runs the job in steps (a fresh backup first, the dump loaded into spare tables, one atomic
  `RENAME TABLE`, then the pending migrations) with the site in maintenance, and every session ends afterwards
  (`Core\SessionEpoch`). No migration.
- **The public game list** ([#72](https://github.com/Dragonsys/realmforge/issues/72),
  [#199](https://github.com/Dragonsys/realmforge/issues/199)). An opt-in listing at `GET /.well-known/game-listing.json`, the
  admin's Game list page, and registering with the list server to server (`Core\GameListRegistrar`). RealmForge's side is in
  [GAME_LIST.md](GAME_LIST.md), and the protocol is in the
  [games-list repository](https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md).
- **Modules.** The admin Modules page is one sortable table ([#179](https://github.com/Dragonsys/realmforge/issues/179))
  that hides the modules that do not fit the running game ([#197](https://github.com/Dragonsys/realmforge/issues/197)).
  The new field type `choice` ([#189](https://github.com/Dragonsys/realmforge/issues/189)) and the filter hook
  `footer.links` ([#188](https://github.com/Dragonsys/realmforge/issues/188)) are module API 2, and a module that needs
  the ruleset's entry (`needs_ruleset_entry`) or does not suit the running ruleset is no longer loaded
  ([#176](https://github.com/Dragonsys/realmforge/issues/176)).
- **Rulesets.** A ruleset may add its own fields to the admin's player editor, through
  `RulesetInterface::editorFields()` and `editorSet()` ([#207](https://github.com/Dragonsys/realmforge/issues/207)),
  leave out rankings columns (`rankings.hide`, [#209](https://github.com/Dragonsys/realmforge/issues/209)), and show a
  logo at the header's height with `images.logo_has_name`
  ([#211](https://github.com/Dragonsys/realmforge/issues/211)).
- **Branding** ([#204](https://github.com/Dragonsys/realmforge/issues/204)). The engine's logo, favicon and app icons,
  generated by Dragonsys, and a web app manifest.

## 0.6.0: computer players, nations and paths

0.6.0 was released on 2026-12-21. Its parts came from the engine's own issue list, and each was built as its own
change with tests and docs. Every new setting defaults to today's behaviour, so a ruleset that sets none plays as on
0.5. Every new `RulesetInterface` method (`computer()`, `nations()`, `groupAttacks()` and `paths()`) has a default in
`ConfigRuleset`. The `hearthvale` ruleset (version 1.23.0, which needs `^0.6`) turns on nations, group attacks and round
names; it sets no `computer` or `paths` section, since the engine's defaults serve it. The changelog has the details,
and [CORE_SPEC.md](CORE_SPEC.md) and [RULESETS.md](RULESETS.md) the rules.

### Part 1: computer players ([#73](https://github.com/Dragonsys/realmforge/issues/73))

Players the game plays itself, so a small game has rivals. The framework, the built-in strategy and the admin page came
first, then the optional language-model driver, then the follow-ups below.

- *The framework (core).* `Core\ComputerPlayers`, `ComputerSettings`, `ComputerSchedule` and `ComputerNames` and the
  seams `ComputerStrategy`, `ComputerContext`, `ComputerMove` and `ComputerHost` know no family; `FamilyGame::computers()`
  hands a family's own. A computer account has an ordinary-looking name, an email ending in `.invalid` and a password
  nobody can use (migrations `core/0017_computer_players.sql` and `core/0018_computer_llm.sql`). The empire family adds
  `Engine\Computer\EmpireStrategy`, which plays through `Game::apiActions()` as the computer's user in four
  personalities (builder, raider, trader, turtle) and three difficulties, and a ruleset may add a `computer` section
  with `computer.actions` hints and a strategy class of its own. The admin's **Computer players** page and the
  `computer` defaults in `config/config.php` set how many to keep, the mix, whether people may attack them and how they
  are disclosed.
- *The language-model driver (off by default).* Any OpenAI-compatible endpoint (OpenRouter by default) can play a
  player in place of the built-in strategy, through tool calls built from the game's own action list (`Core\LlmTools`),
  with spending limits per session, player and day (`computer_llm` defaults). Only the command-line worker
  `bin/computer_players.php` ever calls the model, and the built-in strategy plays when a call fails, a budget is
  spent or the worker is silent. Text players wrote reaches the model only after `Core\LlmText` has cleaned it.
- *Played like a person* ([#225](https://github.com/Dragonsys/realmforge/issues/225)). No computer move can end a
  round (`Game::computerPlay()` takes it back with `computer_ends_round`), and the built-in strategy now declares war
  where a ruleset asks for it, casts ops, uses the world market, sets taxes and settings, banks, trades, and founds and
  fills alliances, each scaled or ruled out by `computer.actions` hints.
- *Random rhythm* ([#227](https://github.com/Dragonsys/realmforge/issues/227)). Each local day a computer player rolls a
  plan (its window shifts and stretches, sessions vary, about one day in seven is a day off), kept in its row
  (migration `core/0019_computer_rhythm.sql`), and the `computer_players` task runs every minute and wakes each player at
  its own second.
- *Follow-ups.* A first wake founds an empire when the round has none for the player
  ([#232](https://github.com/Dragonsys/realmforge/issues/232)). A reasoning model gets room to think, with the admin's
  `max_tokens` setting and a `cutoff` result that hands the session to the built-in strategy
  ([#235](https://github.com/Dragonsys/realmforge/issues/235)), and the admin page says in plain words which strategy
  each player uses and what it spent ([#223](https://github.com/Dragonsys/realmforge/issues/223)).

### Part 2: nations ([#228](https://github.com/Dragonsys/realmforge/issues/228))

An optional `diplomacy.nations` section: alliance leaders the members elect (a vote, with a term, candidates, motions
of no confidence and a tie-break), and relations between alliances (wars and treaties of the ruleset's types) that apply
to every member. `NationService` and the timed task `elections` run the votes, `AllianceRelations` holds the relations,
and `DiplomacyService` reads them, so attacks, aid and the target lists see them. Migration `empire/0022_nations.sql`
(`alliances.home_server` is reserved for play between servers and unused). The Diplomacy page and the API gain the
election and relation actions, computer players take part, and the `hearthvale` ruleset elects a steward for a week.

### Part 3: group attacks ([#229](https://github.com/Dragonsys/realmforge/issues/229))

An optional `combat.group` section: allies commit units to one attack on an empire (or, with nations, on an enemy
alliance), and the pool fights as one attack when its window closes or the opener launches early. Losses are shared per
unit type and the spoils by committed strength. The timed task `group_attacks` resolves them; migration
`empire/0023_group_attacks.sql` (the `server` fields are reserved for play between servers). The War page gains the
`war.group` section, the API five actions, and `CombatService` gains `defend()`, `applyEffects()`, `helperShares()`
and `repeats()` for the groups to reuse. Computer players join, open and launch groups. The `hearthvale` ruleset allows raid
and march groups.

### Part 4: names, paths and the game list

- **Round names** ([#230](https://github.com/Dragonsys/realmforge/issues/230)). A round has a `name` and a `number`
  (its place among the rounds of its ruleset). The admin renames any round and names the next one; rounds that start on
  their own take the first name left from the admin's next name, the admin's list (`rounds.names`, `rounds.name_order`),
  the ruleset's `round.names` and the pattern `rounds.name`, and a name is used once (`Core\RoundNames`). No migration.
- **Paths** ([#206](https://github.com/Dragonsys/realmforge/issues/206)). A ruleset's `paths` section moves the game's own
  pages (`/empire` and `/messages` and everything under them) to addresses of its own, and every link, form and redirect
  goes through `Core\GamePaths` (a module uses `ModuleContext::gameUrl()`); the old addresses redirect.
  `RulesetInterface::paths()` and `FamilyGame::paths()` are new, and a family other than the empire's must answer
  `paths()` (and `computers()`, with null for none) as well.
- **The game list** ([#282](https://github.com/Dragonsys/realmforge/issues/282)). The Game list page has a switch for each
  player count, and a listed game updates the list as soon as a round starts, ends or is renamed or the ruleset
  changes, after the change has committed (`GameListRegistrar::changed()`, `Database::afterCommit()`).

### Part 5: fixes

A message or notice and its thread id are saved in one transaction, and migration `core/0020_message_thread_ids.sql`
repairs the rows already stranded ([#231](https://github.com/Dragonsys/realmforge/issues/231)). Two SonarQube findings
were fixed ([#236](https://github.com/Dragonsys/realmforge/issues/236)), and a ruleset's `config.php` is read in a
scope of its own.

## 0.7.0: the Orders family

0.7.0 was released on 2026-12-29. It is the first release to bring a second game family, so most of it is new code in
`src/Orders`, and the rest is what a second family showed the core and the empire family had to learn. The family's design,
its rules and its build phases are in [ORDERS_PLAN.md](ORDERS_PLAN.md); this section only says how the release was cut up.
Every new setting defaults to today's behaviour, and every new `RulesetInterface` method (`targetFields()`, `mayRestart()`
and `resultNote()`) has a default in `ConfigRuleset`, so an empire ruleset that sets none plays as on 0.6. Three things
are not that gentle: a module's `module.json` must now name an `engine` range (a module written before 0.7.0 needs the line
`"engine": "^0.7"` added), the example ruleset's key is `hearthvale` where it was `demo` (the old key is still read
everywhere), and the engine no longer keeps a list of tested rulesets and modules. The `hearthvale` ruleset (version
1.25.0, which takes `^0.6 || ^0.7`) is the same game as before. The changelog has the details, and
[CORE_SPEC.md](CORE_SPEC.md), [RULESETS.md](RULESETS.md), [MODULES.md](MODULES.md) and [API.md](API.md) the rules.

### Part 1: the family ([#239](https://github.com/Dragonsys/realmforge/issues/239))

Planned in [#245](https://github.com/Dragonsys/realmforge/issues/245), then built in four phases, each its own change.

- *The contract* ([#246](https://github.com/Dragonsys/realmforge/issues/246)). `OrdersFamily` is registered in
  `config/families.php`, `OrdersRulesetInterface` is what a ruleset implements, `ConfigOrdersRuleset` runs a whole game from
  its config and `OrdersRulesetSchema` checks it. A turn is a stored row (`ord_turns`) that the scheduler task `turns`
  settles once its deadline has passed. The family's tables come in `database/migrations/orders/0001_orders.sql`. The core
  learned two things for it: a map occupant of kind `unit`, and a viewer made of several things, so a side sees what all
  its units see. The hook points `orders.set` and `orders.resolved` are module API 2. `orderstest`, a made-up game under
  `tests/rulesets/`, is the family's test ruleset.
- *Sealed orders* ([#247](https://github.com/Dragonsys/realmforge/issues/247)). Joining a round, units, and `OrderBook`:
  one order per unit for the open turn, checked as it is written against what the writer can know, kept sealed from every
  page, API call, module and admin view, and refused once the deadline has passed. Idle sides go dormant and then out.
  Migration `orders/0002_side_names`.
- *Settling* ([#248](https://github.com/Dragonsys/realmforge/issues/248)). `Resolver` settles all the orders of a turn
  together as a pure function of the board and the orders, with a test for every case in the plan, and `Settlement`
  writes the outcome in the turn's one transaction.
- *Reports* ([#249](https://github.com/Dragonsys/realmforge/issues/249)). Each settlement writes events, and every side gets
  a report cut from them by what it could see. The core gained `FamilyAdminPages`, so a family can add admin pages (the
  Turn page), and an API list name may end in placeholders (`reports/{turn}`).

### Part 2: what the first game asked for

A real game for the family, Once A Day Dynasty in the add-ons repository, showed what the contract still lacked. Because the
family was not released yet, each of these changed the interface in place.

- **A settle hook that acts** ([#324](https://github.com/Dragonsys/realmforge/issues/324)): it is given every side, sees the
  orders of the ruleset's own types, and may return new side values, units to create and units to remove. Refusals of an
  order now name the place as the map does. `rankings.tiebreak` is new.
- **Orders a side gives without a unit** ([#326](https://github.com/Dragonsys/realmforge/issues/326)): `orders.extra` takes
  settings with a `scope`, and a side-scoped order is kept in `ord_side_orders` (migration `orders/0003_side_orders`).
- **A minimum of sides before a win, and shared places** ([#337](https://github.com/Dragonsys/realmforge/issues/337)):
  `sides.min_to_win`, and sides level on score share a rank. The core's `RoundHooks` may carry a `rank`, and migration
  `core/0023_shared_places` lets `round_results` hold two subjects on one rank.
- **Who holds a place** ([#338](https://github.com/Dragonsys/realmforge/issues/338)): the optional `placeOwners()` hook, a
  `holders` closure in the core's `MapHooks`, and a tint and outline on the Map page (the outline sits on a dark band so it shows on
  terrain of the same colour, [#346](https://github.com/Dragonsys/realmforge/issues/346)).
- **Beaten sides** ([#343](https://github.com/Dragonsys/realmforge/issues/343)): the optional `beaten()` hook puts a side
  that can never act again out at once.
- **Scored from the start** ([#348](https://github.com/Dragonsys/realmforge/issues/348)): a side is scored with the ruleset's
  `score()` as it joins, and a round that ends before its first turn has settled scores its sides before the results are cut, so the
  Rankings page and the Hall of Fame never show a row of zeros. `SideScorer` does the scoring.
- **Orders for a unit that name a place** ([#351](https://github.com/Dragonsys/realmforge/issues/351)): an extra type given to units
  may say `place`: `none`, `adjacent` or `any`. The engine checks the place before the ruleset's `checkOrder()`, and the orders page
  now offers a unit's extra types, which only computer players could give before. Each unit's form shows only the fields the
  chosen order reads ([#358](https://github.com/Dragonsys/realmforge/issues/358)).
- **A side in the ruleset's own word** ([#349](https://github.com/Dragonsys/realmforge/issues/349)): a family may name term
  fallbacks in `lang/family/<family>.php`. The Orders family reads the core's `term.empire` and `term.empires` as the ruleset's
  `term.side` and `term.sides`, so the front page, the Rankings and the refusals no longer speak of an empire in an Orders game.
  `Lang::andList()` and the line `word.and` join the sides of a standoff in a report the way a sentence does
  ([#353](https://github.com/Dragonsys/realmforge/issues/353)).
- **Pages that still spoke of empires** ([#365](https://github.com/Dragonsys/realmforge/issues/365)): the Hall of Fame heads an
  Orders round's list `hall.side` ("Top houses") and names the score as the Rankings page does, and each past round is worded
  with the ruleset it was played with (`Lang::forRuleset()`), so an old Empire round still reads as one after the server has
  switched families. A round's final standings leave out the Land column when no side has land. The admin dashboard says what
  ending a round clears from `family.<family>.round_clears`, and the Computer players, Map and Navigation pages name a side in
  the family's word (`family.<family>.thing` and `.things`, read through `Lang::thing()`).
- **A shared first place in the Hall of Fame** ([#364](https://github.com/Dragonsys/realmforge/issues/364)): when sides finish
  a round level at the top, the list of past rounds names all of them with a "shared first place" tag (`hall.shared`) instead of
  one winner. `RoundService::leaders()` gives the subjects at rank 1.
- **The map locks with the first side** ([#374](https://github.com/Dragonsys/realmforge/issues/374)): `Orders\Game` gives the
  core's map a `locked` hook that counts the round's sides, so the admin can no longer regenerate an Orders map once a side has
  joined and its units and holdings stand on places the new map would not have.

### Part 3: computer players for Orders ([#333](https://github.com/Dragonsys/realmforge/issues/333))

The core's framework from 0.6.0 needed only the family's side: `Orders\Computer\OrdersHost`, `OrdersStrategy` and the task
`computer_orders`, which wakes every computer that still has orders to write before the lock. A ruleset may add a `computer`
section to say what its ground is worth. Two follow-ups taught the strategy from long runs of computer-only rounds: it no
longer goes quiet when every order is refused ([#335](https://github.com/Dragonsys/realmforge/issues/335)), and it leaves
home on a graph map, stops standing on ground it holds and backs its attacks
([#336](https://github.com/Dragonsys/realmforge/issues/336)).

### Part 4: families, demos and compatibility

- **The family switch** ([#312](https://github.com/Dragonsys/realmforge/issues/312)). The admin dashboard has a Game family
  card that lists the families the engine ships and starts the first game of another one. The Ruleset page shows only the
  games of the family the server runs. `Rulesets::FAMILY_DEMOS` names each family's demo and `Rulesets::TEST_RULESETS` its
  made-up test game, which is offered only while the family has no package.
- **Reedmere** ([#313](https://github.com/Dragonsys/realmforge/issues/313), [#331](https://github.com/Dragonsys/realmforge/issues/331)).
  The Orders family's demo, a river delta of four fen-houses, ships in `rulesets/reedmere` as a config with no class of its own,
  with art of its own, and a server that switches to Orders starts with it.
- **The rename** ([#318](https://github.com/Dragonsys/realmforge/issues/318)). `rulesets/demo` is `rulesets/hearthvale`, so the
  engine's example ruleset has the name it always had in the game. `Rulesets::canonical()` reads `demo` as `hearthvale`, and
  migration `core/0021_hearthvale_key.sql` moves the stored setting and every round's ruleset.
- **Demos look like demos** ([#363](https://github.com/Dragonsys/realmforge/issues/363)). `Rulesets::isDemo()` picks out the
  family demos. The installer tags them "Demo" and points a live server to an add-on ruleset from Dragonsys/rf-modules, and while
  a demo runs the admin home, the Ruleset page and the family switch say it is not meant for a production server.
- **Compatibility is the package's say** ([#327](https://github.com/Dragonsys/realmforge/issues/327), Decision 6).
  `config/rulesets.php`, `config/modules.php`, the two hash scripts and the `verify` settings are gone (migration
  `core/0022_drop_verify_settings.sql`), and `Core\EngineRange` checks a manifest's `engine` range for rulesets and modules
  alike. A family with add-on rulesets but no demo can now be switched to, since `Rulesets::starting()` picks its first
  package.

### Part 5: smaller engine work from the issue list

- Target rows carry `uid`, the owning player's id ([#290](https://github.com/Dragonsys/realmforge/issues/290)), and a
  ruleset may add public fields to them with `targetFields()` ([#291](https://github.com/Dragonsys/realmforge/issues/291)).
- `round.end.days_left` asks a ruleset's `fewRemain()` hook in the last days of a round
  ([#299](https://github.com/Dragonsys/realmforge/issues/299)).
- `mayRestart()` lets a ruleset refuse a fallen empire's restart ([#300](https://github.com/Dragonsys/realmforge/issues/300)),
  and `resultNote()` puts a note beside an empire in a finished round's results
  ([#303](https://github.com/Dragonsys/realmforge/issues/303)).
- The top bar wraps onto more lines on a narrow screen ([#352](https://github.com/Dragonsys/realmforge/issues/352)), and on a
  phone the Map page's drawing and its list of places each scroll in a box of their own, so the page keeps the screen's width
  ([#360](https://github.com/Dragonsys/realmforge/issues/360)). Every other table in the engine's views and bundled modules
  scrolls in a `.table-wrap` box as well, and `WideTablesTest` fails when one is left outside
  ([#367](https://github.com/Dragonsys/realmforge/issues/367)). A form's label column and a list of facts give way on a narrow
  screen too, so a long label wraps instead of pushing the page wider
  ([#379](https://github.com/Dragonsys/realmforge/issues/379)).
- The Empire pages' founding, notices and front-page lines are language keys (`done.found`, `found.*`, `messages.*`,
  `supply.left`, `home.forging`, `home.signup`), so a game whose empires are not realms can reword them
  ([#369](https://github.com/Dragonsys/realmforge/issues/369)). The partial that lists the empires an attack form leaves out no
  longer reuses the war page's own loop variable, which broke its Books list
  ([#373](https://github.com/Dragonsys/realmforge/issues/373)). The Hall of Fame's list of past rounds, which mixes rounds of
  different games, heads its score column `hall.past_score` ("Score") rather than the running game's word
  ([#380](https://github.com/Dragonsys/realmforge/issues/380)).
- The CI test database starts in a step of its own that pulls the image from the AWS mirror, Google's mirror or Docker Hub
  with retries, instead of as a job service that failed the whole job on one bad pull
  ([#377](https://github.com/Dragonsys/realmforge/issues/377)).
- Hearthvale and the War Chronicle have new art
  ([#304](https://github.com/Dragonsys/realmforge/issues/304), [#307](https://github.com/Dragonsys/realmforge/issues/307)), the
  game list document covers only RealmForge's side ([#295](https://github.com/Dragonsys/realmforge/issues/295),
  [#297](https://github.com/Dragonsys/realmforge/issues/297)), and the docs and in-game text were reworded
  ([#293](https://github.com/Dragonsys/realmforge/issues/293)).

## 0.8.0: the Saga base

0.8.0 was released on 2026-12-31. It brings the third game family, the character RPGs of Saga, up to a base that a player can
already play: a round of characters who walk between places, wear gear, shop, bank and fight. The family's design and build
phases are in [SAGA_PLAN.md](SAGA_PLAN.md) (phases 1 to 3 are built; the rest is 0.10.0's); this section only says how the
release was cut up. Every new setting defaults to today's behaviour, so a ruleset of another family plays as on 0.7. The
Hearthvale and Reedmere demos and the War Chronicle module also run on 0.8 (`^0.7 || ^0.8`).

### Part 1: the family ([#241](https://github.com/Dragonsys/realmforge/issues/241))

Built in three phases, each its own change, with the demo game growing in step ([#315](https://github.com/Dragonsys/realmforge/issues/315)).

- *The contract and the demo* ([#256](https://github.com/Dragonsys/realmforge/issues/256)). `SagaFamily` is registered in
  `config/families.php`, `SagaRulesetInterface` is what a ruleset implements, `ConfigSagaRuleset` plays the whole game from its
  config and `SagaRulesetSchema` checks that file and names every problem, cross-references between stats, classes, items,
  monsters and places included. The contract leaves room for races and specialties, timed buffs, companions and groups of foes,
  several budgets, interest and a reset cycle. `sagatest`, a made-up game under `tests/rulesets/`, is the family's test ruleset,
  and `saga` is a reserved ruleset key. Brackenmoor (`rulesets/brackenmoor`), a small moorland adventure, is the family's demo
  and is registered in `Rulesets::FAMILY_DEMOS`, so the admin's Game family card starts a switch to Saga with it. It has no
  pictures yet: its art comes when the family is complete.
- *Characters, places and the new day* ([#257](https://github.com/Dragonsys/realmforge/issues/257)). A player makes a character
  from the choices the ruleset offers, reads its sheet, spends the stat points of a new level and walks between places. A walk
  follows a link to a place that admits the character (the living, the dead or both) and costs what the place's `cost` says in
  budgets. The scheduler runs a new day for each character in its own transaction: budgets refill with their carry-over and cap,
  health is restored, the fallen are raised, and the bank pays interest; a character that missed days is given each in turn. News,
  rankings and the Hall of Fame list characters with their level. The JSON API has `create_character`, `spend_points` and `move`.
  The first migration, `database/migrations/saga/0001_characters.sql`, adds `saga_characters`, `saga_stats`, `saga_budgets` and
  `saga_days`, and `SagaRulesetInterface` gains `advance()` and `spend()`. What the Orders family had on its own and Saga also
  needed became shared code: `SharedRanks`, `ClosedModuleHost`, `FamilyGameBasics`, `ApiParams` and `FormActions`.
- *Items, shops and combat* ([#258](https://github.com/Dragonsys/realmforge/issues/258)). A character wears gear in the slots of
  the ruleset's item types, buys and sells in a place with a shop, keeps gold in the bank and uses remedies that heal and leave a
  buff behind. Meeting a monster spends the budgets `combat.cost` names and starts a fight played a round at a time on a page of
  its own, with strike or flee, the monster's answer, buffs and regeneration; a victory pays experience and gold and a defeat
  takes what the death rules say, in the same transaction as the last blow. In a place with the `pvp` action a character may
  challenge another standing there, and the duel is played out at once against that character's saved stats. The JSON API gains
  `buy`, `sell`, `deposit`, `withdraw`, `equip`, `unequip`, `use_item`, `fight`, `attack`, `flee` and `pvp`. The config gains
  `combat.cost`, `combat.flee`, `items.<key>.buff` and a `pvp` section; the interface gains `pvp()`, `combatant()`, `regen()`,
  `flee()`, `reward()` and `duelPrize()`. The migration is `saga/0002_items_and_fights.sql` (`saga_inventory` and `saga_fights`).
  Brackenmoor 1.2.0 plays all of it. Resting at an inn or a healer, training, loans and the lottery are not built yet, and maps,
  encounters, quests and the rest wait for Saga parity.

### Part 2: two engine features beside it

- **Narrowing the places an Orders order may name** ([#359](https://github.com/Dragonsys/realmforge/issues/359)). An order that
  may name any place of the map used to be offered all of them. An Orders ruleset class may now answer the optional
  `orderPlaces(BoardView $board, string $type)` hook with the places a side may name for an order type; the orders page offers
  just those, an order with nowhere to go is left out, and the computer players choose from the same list. A ruleset that
  leaves the hook alone is played as before.
- **How a round ended** ([#366](https://github.com/Dragonsys/realmforge/issues/366)). The latest round on the Hall of Fame and
  each past round's page carry a line that closes the story, worded from the round's stored end reason, who finished first and
  any goal ("Thornwick was the first to reach 5,000 silver and took The Long Winter"). The engine's `hall.ended.<reason>.<placed>`,
  `hall.ended.<reason>` and `hall.ended.<placed>` lines are the default for the Empire and Orders families, and a ruleset overrides
  any of them in its own lang file (`Core\RoundEndLine`). `Lang::measure()` words a goal's measure for the Round page and this line.
  A round that ended before its reason was kept shows no line.

### Part 3: the docs

Tabletop, a family of board and card games played as matches, was dropped ([#387](https://github.com/Dragonsys/realmforge/issues/387),
see "Considered and set aside" below), and the later families moved up a release: Traders is 0.9.0, Saga parity 0.10.0 and Manager
0.11.0.

## Later

- **The filed order after 0.8.0.** The milestones on GitHub are, in order: 0.9.0 Traders (#242, #259-#267, demo #316), 0.10.0 Saga
  parity (#243, #268-#273), 0.11.0 Manager, running a sports club (#244, #274-#279, demo #317) and 1.0.0 (#83, add-ons installed
  from GitHub, and #289, play between servers). Each family gets its own plan when its turn comes: [ORDERS_PLAN.md](ORDERS_PLAN.md)
  was 0.7.0's, [SAGA_PLAN.md](SAGA_PLAN.md) covers 0.8.0 and 0.10.0, and [TRADERS_PLAN.md](TRADERS_PLAN.md) starts with 0.9.0. The
  Manager plan is the first issue of its milestone (#274). Each family ships a small demo game of its own from the moment the family
  is added, as Hearthvale, Reedmere and Saga's Brackenmoor do (`Rulesets::FAMILY_DEMOS`); the demo grows with each phase, its art comes
  when the family is complete, and the family switch offers a family's made-up test game only while it has no demo.
- **Considered and set aside.** A Tabletop family, with board and card games played as matches, was filed and then dropped
  ([#387](https://github.com/Dragonsys/realmforge/issues/387)). With more than two players a sequential game leaves everyone
  waiting on one person, every game would need a rules engine of its own where the other families need only a ruleset, it would
  want a second core (matches, matchmaking, ladders) unlike what RealmForge does well, and free correspondence sites already
  cover it. A head-to-head module for the empire games, where players challenge each other inside a round, may come later in
  the add-ons repository instead.
- **Bigger engine features** from the engine's own issues: add-ons from GitHub
  ([#83](https://github.com/Dragonsys/realmforge/issues/83), 1.0.0). Computer players
  ([#73](https://github.com/Dragonsys/realmforge/issues/73)) were built in 0.6.0 (see [CORE_SPEC.md](CORE_SPEC.md#computer-players)
  and [its driver](CORE_SPEC.md#the-language-model-driver)), and the Game Link
  List ([#72](https://github.com/Dragonsys/realmforge/issues/72)) in 0.5.0 (part 5).
- **Group attacks and nations** (30): nations on one server were built in 0.6.0
  ([#228](https://github.com/Dragonsys/realmforge/issues/228): elected alliance leaders, wars and treaties between alliances, a nullable
  `alliances.home_server`; see [CORE_SPEC.md](CORE_SPEC.md#nations)), and so were group attacks on one server
  ([#229](https://github.com/Dragonsys/realmforge/issues/229): allies pool their armies in one attack, with nullable `server` fields; see
  [CORE_SPEC.md](CORE_SPEC.md#group-attacks)). Only play between servers (nations and group attacks across them) waits for phase 13 of
  [REALMFORGE_PLAN.md](REALMFORGE_PLAN.md) ([#289](https://github.com/Dragonsys/realmforge/issues/289), filed under 1.0.0).
- **Smaller things** (31): number fields that take "3K", "6M", "50%" and "max"; news switches; anonymous messages;
  effects counted in the target's turns; a dry-run tick for forecasts. Each is picked up when its code is touched.

## Decisions

Decided 2026-12-11, before the parts that need them:

1. **Ruleset routes and timed tasks (part 2): yes.** A ruleset class gets routes and timed tasks the way a module
   does, for pages that are not actions. Every other page a player acts on stays an action.
2. **`daily()` in place of `dailyReset()` (part 2): yes.** This is a breaking change to `RulesetInterface`, but
   `ConfigRuleset` keeps the old behaviour, so only classes that override `dailyReset()` must change. The release
   notes say how.
3. **Meters and the unrest ladder (part 1): both.** A meter may drive the unrest level, or replace the ladder for a
   ruleset; the ladder stays the default.
4. **Replacing the battle outright (part 3): yes.** `fight()` is offered for what the settings miss; the settings
   cover every listed need, and the engine still checks the result's shape.
5. **Module API 2 (0.4.0): yes.** The host API raises the module API to version 2, and version 1 modules still load.

Decided 2026-12-27, for 0.7.0 ([#327](https://github.com/Dragonsys/realmforge/issues/327)):

6. **The engine keeps no list of tested rulesets or modules.** `config/rulesets.php`, `config/modules.php`, the two hash
   scripts and the `rulesets.verify` and `modules.verify` settings are gone. Whether a package suits the engine is the
   package's own say: a ruleset's manifest names the engine versions it runs on, and a module's names the same, besides its
   module API, its families and its rulesets. A list kept in the engine would stop anyone from adding a ruleset or module of
   their own. Both manifests carry the same required `engine` range (`Core\EngineRange`); modules had none before 0.7.0.

Also decided for 0.7.0, while the Orders family was built:

7. **The example ruleset is `hearthvale`, and every family gets a demo of its own**
   ([#318](https://github.com/Dragonsys/realmforge/issues/318), [#312](https://github.com/Dragonsys/realmforge/issues/312)).
   The engine's example game keeps the name it always had in the game, and the old key `demo` is read as `hearthvale`
   wherever a caller names a ruleset, though no package may take `demo` for itself. A server that switches to a family
   starts with that family's demo, and its made-up test game is only a fallback.
8. **No round is decided by who joined first** ([#337](https://github.com/Dragonsys/realmforge/issues/337)). Orders sides
   level on score share a rank, a lone side cannot win an empty board, and a round that ends with its leaders level is
   recorded as a shared first place. The core carries a rank with each final standing for this.
