# RealmForge engine: plan for the releases after 0.1.0

Status: agreed, written 2026-12-11 (#50). 0.2.0 (parts 1-5) was released on 2026-12-12, and 0.3.0
(parts 1-8, designed in [#87](https://github.com/Dragonsys/realmforge/issues/87)) on 2026-12-14, followed by 0.3.1 (doc
fixes) the same day. 0.4.0 is next. RealmForge 0.1.0 ships a complete
empire engine, and the `demo` ruleset uses every part of it. The game rulesets in
[Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules) need more, and their `docs/ENGINE_CHANGES.md` (items
5-31) lists it, ruleset by ruleset. This page turns that list into engine releases: what goes into each, in which
parts, and what the engine offers for each item. The item numbers are the add-ons' numbers.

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
| **0.3.0** | Economy, diplomacy and management | 24, 19, 20, 21, 9, 17, 18, 13, 23; issues #76-#80, #86 | The first playable `glassfalcon` and `shires`; `sovereign` and `baronies` complete except for 0.4.0's items |
| **0.4.0** | Pace, round shapes and module reach | 12, 25, 26, 27, 29; issues #58-#61, #71, #74, #75, #81, #84, #85, #92 | The first playable `cornerkings` and `seventh`; the casino and lottery modules |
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
  `World` as the tick's. Total net worth came with 0.3.0 part 1 and the round pools with part 3; the round end comes with 0.4.0.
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

Done in [#89](https://github.com/Dragonsys/realmforge/issues/89). Besides the plan: net worth also has a `land_types`
weight on top of `land`; ranking columns come from a `ranking_columns` section of sources (`land`, `population`,
`networth`, a field's total or `<field>.<key>`); the empire page shows net worth and the columns; an empire report
includes net worth; and past rounds' final standings keep each empire's net worth.

### Part 2: workers and the building queue (items 19, 20)

- **Hiring and firing.** `EmpireService::hire()` and `fire()`, a Workers section on the empire page, and the API
  actions `hire` and `fire`. A hire is capped at the people not yet working.
- **Workers follow the people.** When the population falls (famine, battle losses, captured people), workers are cut
  in proportion, so there are never more workers than people.
- **Skill** (optional). `jobs.<key>.skill` with `start`, `first_start` (the starting workers), `max` and `rise` (a
  day). Each job keeps one average skill per empire (`empire_workers.skill`). New hires pull the average toward their
  start; output is multiplied by skill / `max`. An `onHire($state, $job, $count): float` hook can change the starting
  skill (a building that trains recruits).
- **Building queue.** `buildings.<key>.build_turns` (ticks to build) and `construction.slots` (how many can be under
  way at once; unlimited by default). With neither, building stays instant. The queue is stored per empire, advanced
  by the tick, shown on the empire page and in the API, and a queued building may be cancelled for its cost back.
- **Building acres.** `buildings.<key>.acres` takes acres from free land: land that no building uses. A ruleset may
  say which land type a building stands on (`buildings.<key>.land`). Acres under buildings can't be captured
  (attack types with `takes: land` take free acres first).
- **Demolishing.** `EmpireService::demolish()`, a button on the empire page and the API action `demolish`, refunding
  `buildings.<key>.refund` (or `construction.refund`, default 0) of the cost and freeing the acres.

Done in [#91](https://github.com/Dragonsys/realmforge/issues/91). Besides the plan: `jobs.<key>.start` gives a new
empire its workers; skill rises in the daily run; queued buildings count toward `max`, `requires` and `excludes`;
when land is lost, buildings on it go too; and an attack that takes land takes only free acres, in all and per land
type.

### Part 3: upkeep debt, round pools, shared tax and bank pieces (items 21, 9)

Built in three batches under [#96](https://github.com/Dragonsys/realmforge/issues/96): the frame and round pools;
upkeep debt and shared tax; the bank pieces. All three are done. Besides the plan, in batch 1: the contracts add a `Wallet` that a
`Purse::change()` hands the feature; pools have a `resource` and `collects` (shares of upkeep and action costs);
`daily_prize.pool` pays the prize out of a pool; and the pools show on the empire page rather than a world page, which
does not exist yet. In batch 2: debt lives in `empire_debt` and auto-pay in `empires.debt_auto_pay`; interest is added
by the daily run; a shared tax of upkeep is charged on top of the upkeep rather than diverted from it; the daily payout
is paid by the daily run, with `weight` (`equal`, `land`, `population`) as the default of `sharedTaxShare()`; and
the rate is kept per round in `round_shared_tax`. In batch 3: `Purse` also lists a round's owners holding a resource,
for the interest task; an account's `fee` is taken both ways; holdings keep the rate of the day they were bought; the
first interest run in a round only starts its clock; and a safe resource also can't be named by an op that steals.

- **The shared-feature frame** (first, [#93](https://github.com/Dragonsys/realmforge/issues/93)). `src/Shared` with the
  `Feature` interface and the contracts `Owner` and `Purse`; `config/features.php`; the empire family's adapters; the
  start-up check; migrations under `database/migrations/shared/`; and the tests: no family namespace in `src/Shared`, a
  small test family with its own adapters, and adapters for every family each feature allows. Round pools and the bank
  are allowed for `empire` (and for `saga` and `traders` once those families exist).
- **Upkeep debt.** `upkeep.due_share` (default 1: everything is due, as now) and `upkeep.interest` (a day). Each tick
  pays the due share; the rest becomes debt per resource (`empire_debt`), gaining interest. An empire counts as unpaid
  only when it misses the due share. A Debt section on the empire page and the API action `pay_debt`, and an auto-pay
  choice per empire that pays debt whenever it can.
- **Round pools** (shared). A `pools` config section: named stores per round (`round_pools`) with a start amount.
  Ticks and actions pay into them through the pools feature; `daily()` and `nightly()` read them through `World` and may pay out from them. The world page
  and the API show each pool.
- **Shared tax** (empire, built on the shared pools). A `shared_tax` section built on a pool: a rate of income (or of upkeep) paid into the pool each
  tick, a drift that moves the rate at random within bounds, and a payout once a day (equal shares, or weighted by a
  hook `sharedTaxShare()`), paid on each empire's first turn of the day or by the daily run.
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

In two batches ([#101](https://github.com/Dragonsys/realmforge/issues/101)): camps, raids, scouting and the War page;
then camps striking. Both are done. Besides the plan: raids are recorded in `raider_battles` and count towards
`max_attacks` (a camp has no `max_hits`); a raid's loot share is cut by `repeat_gain` like an attack's; raids are fought
at once and are not offered in a WorldCalendar game yet; and camps are scouted by ops only (a ruleset action can't name a
camp yet). In batch 2: strikes come in the daily run; a strike sends all the camp's units, never takes a `safe`
resource, and lets the camp keep a share of its take (`keep`) and grow its band (`grow`); strikes don't count towards
`max_hits`, and treaty partners don't help defend against them.

### Part 5: uneven treaties (item 17)

In [#104](https://github.com/Dragonsys/realmforge/issues/104), in three batches: roles, tribute, limit groups and the
hook; then shares, precedence and lending by unit; then custom treaties, trade and one sworn enemy. All three batches
are done.
Besides the plan: tribute is paid from what each resource gained in a tick and waits in `tribute_due` until the
partner's next turn or action, so the two empires never lock each other; a side's `defend` and `covert` stand in place
of the shared ones, and its `modifiers` add to them; the hook gets summaries as last saved, not live states. In batch
2: two empires still hold one treaty at a time, so `requires` is an upgrade (the new treaty replaces the required one
when signed); `blocks_defend` also keeps covert help out; shares are of resources gained, delivered like tribute. In batch 3: custom terms are
stored with the treaty and read wherever its type is; a custom `defend` or `covert` applies to both sides alike, and a
custom tribute is a share of every resource the acceptor gains; transport counts the goods each side sends, checked
when it offers or accepts, and carrying units are not used up; `max_wars` counts the wars an empire declared, not the
ones declared on it; `requires: war` is met by a war either side declared.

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
the transfer hook; then the land market window and the optional extras; then management that costs turns or days.
All three batches are done.
Besides the plan: protection's default blocks are `attack` and `ops`, as before (ops were already blocked); `trade` and
`aid` count both sides, `market` only the empire that buys or lists; a raider camp strikes only empires whose protection
blocks attacks; aid may still send any unit, as before, while deals and listings take only units with `trade: true`. In batch 2: `window_minutes` works in any turn model; the
military market is a daily supply of training the round shares (UTC days), not a separate shop, and its units cost
what training them costs. In batch 3: the costs are one `management` section (`build`, `train`, `trade`, `treaty`)
instead of a `turns` key in each place, and aid keeps `diplomacy.aid_turns`; a cost of N fills N slots in a row (at
least one), as `days` does, running on into the next day; accepting a deal or treaty and the players' market can't be
planned, so they cost nothing in WorldCalendar.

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
Besides the plan: moving the modifiers takes a second contract, `Boons` (timed modifiers by source), next to `Ranked`;
the categories include population; the run is the feature's own hourly task that hands out titles once a UTC day per
round; a holder's modifiers last two days and are renewed each run, so they lapse if the runs stop. In batch 2:
`rank_by` and `hide_points` are server settings under `rounds` in the config (set in `config/local.php`, not in the
admin panel); hiding keeps who holds each title in view and
hides only days and points; the Hall of Fame keeps each title's longest holders (by days), and a round ranked by points
shows title points for its top empires; final standings keep every empire's title points.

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
target filters; then one-time tokens; then what you can afford and active bonuses. All three batches are done.
Besides the plan: the warning mark (`turns.warn_percent`), the age after which a report is greyed out
(`reports.stale_minutes`) and when an empire counts as idle (`targets.idle_hours`, no turn spent) are server settings
the admin panel can change; the reminder and the filters are kept per player across rounds (`player_settings`, keys
`turns.reminder` and `war.targets`); the
War page gains a list of the empire's latest battle and op reports, so a delayed op's report can be read; the
filters also narrow the attack choice (and, all but the range, the op choice); the API gets the list as
`GET /api/v1/targets`, the first family list (`FamilyGame::apiLists()`). In batch 2: the one-time token comes with
`Csrf::field()`, so every form has one, and one check before every POST handler (`Core\OnceForms`) covers the engine's,
the rulesets' and the modules' forms and the admin panel alike; used tokens are kept in the session, whose lock makes a
double click run in turn; the API's key is the `Idempotency-Key` header, kept a day per API token. In batch 3:
`Engine\Afford` works out, from the same costs, modifiers and limits the actions check, the price of one, the most the
empire can buy and what it lacks, for buildings, units, land and world-market goods; `Engine\Bonuses` lists each
modifier's total (`modifier()` and `bonus()` themselves, so they always agree with the game) and its parts, from the
ruleset's `modifierSources()` and the store's `effectSources()`.

**With 0.3.0**, `glassfalcon` and `shires` can be built in full, and `sovereign` and `baronies` have
everything on their lists except what 0.4.0 brings (a daily clock, rounds players end, defeat and events).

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
- **Round settings, modifiers and seasons** (issues [#60](https://github.com/Dragonsys/realmforge/issues/60),
  [#84](https://github.com/Dragonsys/realmforge/issues/84), [#85](https://github.com/Dragonsys/realmforge/issues/85)),
  beside rounds that players end: a Round settings page, rule switches for a round, and rounds with a goal.
- **Look and navigation** (issues [#58](https://github.com/Dragonsys/realmforge/issues/58),
  [#59](https://github.com/Dragonsys/realmforge/issues/59), [#61](https://github.com/Dragonsys/realmforge/issues/61),
  [#71](https://github.com/Dragonsys/realmforge/issues/71), [#74](https://github.com/Dragonsys/realmforge/issues/74),
  [#75](https://github.com/Dragonsys/realmforge/issues/75), [#81](https://github.com/Dragonsys/realmforge/issues/81)):
  a ruleset's colours, themes and names for things, the top navigation, a full-width layout with columns, a shorter
  footer and a Privacy Policy page.
- **Switching off alliances, aid and messages** ([#92](https://github.com/Dragonsys/realmforge/issues/92)): a ruleset
  can turn off alliances, sending aid and player messages, as it already can the other optional features.

## Later

- **Bigger engine features** from the engine's own issues: maps and images
  ([#70](https://github.com/Dragonsys/realmforge/issues/70)), the Game Link List
  ([#72](https://github.com/Dragonsys/realmforge/issues/72)), computer players
  ([#73](https://github.com/Dragonsys/realmforge/issues/73)) and add-ons from GitHub
  ([#83](https://github.com/Dragonsys/realmforge/issues/83)). Each gets its own plan when its turn comes.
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
