# Rulesets

A ruleset is a game that runs on the RealmForge engine: its numbers, its wording, and any rules of its own. Each
ruleset is an add-on package in `rulesets/<key>/`, released on its own, so a new game never needs a change to the
engine. A server runs one ruleset at a time. The design is in
[REALMFORGE_PLAN.md](REALMFORGE_PLAN.md#engine-releases-and-add-ons); this page is for admins who install rulesets
and for people who write them.

The engine ships one example ruleset for each of its three game families, so a fresh install has a game to play and ruleset
authors have a working model. [`rulesets/hearthvale`](../rulesets/hearthvale) (Hearthvale; its key was `demo` before 0.7.0)
is the Empire family's: a small realm that uses nearly every config section (all but `computer`, `messages`, `modules`,
`paths` and `rankings`). [`rulesets/reedmere`](../rulesets/reedmere) (Reedmere) is the Orders family's: four fen-houses
fighting for the crossings of a river delta, a whole game from its config file alone (see
[Own rules of an Orders game](#own-rules-of-an-orders-game)). The game rulesets (`baronies`, `glassfalcon`, `sovereign`,
`shires`, `cornerkings`, `seventh`) live in the add-ons repository,
[Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules). [`rulesets/brackenmoor`](../rulesets/brackenmoor) (Brackenmoor) is the Saga family's: a small moorland adventure that
starts with the family's first phase and grows with each one. A character can walk its places, shop, bank, wear gear, fight monsters and duel
other characters, and the demo is a config file and its wording and nothing else (see [The config of a Saga ruleset](#the-config-of-a-saga-ruleset)).
[`rulesets/emberwake`](../rulesets/emberwake) (Emberwake) is the Traders family's: a frontier cluster of 120 numbered sectors with a free-port zone and a
conflict zone, which grows with the family (see [The config of a Traders ruleset](#the-config-of-a-traders-ruleset)).

## Contents

- [For admins](#for-admins)
- [Switching rulesets](#switching-rulesets)
- [A ruleset's package](#a-rulesets-package)
- [The manifest](#the-manifest)
- [The config file](#the-config-file)
- [Round modifiers](#round-modifiers)
- [Wording](#wording)
- [Names for things and pages](#names-for-things-and-pages)
- [Navigation](#navigation)
- [Paths](#paths)
- [Layout and style](#layout-and-style)
- [Colours and themes](#colours-and-themes)
- [Images](#images)
- [The map](#the-map)
- [Templates](#templates)
- [Computer players](#computer-players)
- [The config of a Saga ruleset](#the-config-of-a-saga-ruleset)
- [The config of a Traders ruleset](#the-config-of-a-traders-ruleset)
- [Own rules](#own-rules)
- [Tables](#tables)
- [Testing a ruleset](#testing-a-ruleset)
- [Trust](#trust)

## For admins

To add a ruleset, copy its folder into `rulesets/`. The installer offers every package that can run on this server:
its manifest is sound, its family is one this engine has, and its `engine` range takes this engine's version. It lists the
other packages with what is wrong with each, for example `it needs engine ^0.7, and this engine is 0.6.0`.

The engine keeps no list of rulesets it approves. Whether a package suits this engine is the package's own say, through the
`engine` range in its manifest, so you can add a ruleset of your own, or one from anybody else, the same way as the ones
that come with the engine. Nothing has to be registered, hashed or switched off first.

After the install, the admin panel's **Ruleset** page shows the running ruleset and the other games of its family the server could
switch to, and the same checks decide what it offers.

To upgrade the running ruleset, replace its folder with the new version's files and apply its new migrations on the
Admin page, between rounds.

## Switching rulesets

The **Ruleset** page moves the server to another ruleset and recreates the game world for it. The switch waits until
no round is running, so every round ends with its results and Hall of Fame recorded. It asks for a confirmation and
shows when the latest backup was made: make one first.

- **Kept:** player accounts, messages, admin settings, announcements, the Privacy Policy, API tokens, and every past
  round with its results and Hall of Fame. The Hall of Fame shows the ruleset each round was played with.
- **Deleted:** what is left of every round's empires, alliances, markets and maps, the news, modules' saved state for the
  rounds, the admin's choices on the Navigation page (their link keys belong to the old ruleset), and the old
  ruleset's own tables (`<key>_...`) with their migration records, so switching back later starts it afresh.
- **Modules** that do not support the new ruleset are switched off. Their data stays.

Then the new ruleset's migrations run, and the server runs it from the next page load. The choice is stored in the
`settings` table, where it wins over `game.ruleset` in `config/local.php`. Only `REALMFORGE_RULESET` wins over it.
Start a round on the Admin page when you are ready.

The **Ruleset** page lists only the games of the family the server runs, and refuses a ruleset of another family with a
note that points to the Game family card. Moving to another family is the **Game family** card's job on the Admin page. It
lists every family the engine ships (`config/families.php`), marks the one the server runs, and offers the other families,
not their games: choosing one starts that family's own first game. That is the family's demo, named in
`Rulesets::FAMILY_DEMOS` (`hearthvale`, Hearthvale, for Empire, `reedmere`, Reedmere, for Orders, `brackenmoor`, Brackenmoor, for Saga and `emberwake`, Emberwake, for Traders), when it is offered. The
installer, the Ruleset page and the Admin page mark a demo with a Demo tag (`Rulesets::isDemo()`) and say it is not meant for a
production server, and the Admin page warns while the server runs one. A
family without a demo starts with the first of its installed packages by key, and the admin can pick another of them on the
Ruleset page afterwards. A family with no package at all starts with its made-up test ruleset, named in
`Rulesets::TEST_RULESETS` (`test` for Empire, `orderstest` for Orders, `sagatest` for Saga, `traderstest` for Traders), labelled as a test game. Every
family ships a demo, so this only happens on a server where the demo package has been removed. A switch to Saga starts Brackenmoor,
which plays (characters, places, gear, shops, fights and duels) but has no pictures yet, and a switch to Traders starts Emberwake, whose universe is
built and drawn on the galaxy map and which a player can join with a ship, though it has no ship classes, ports or trade yet. A family with none of these is not offered. Once the
server runs the family, the Ruleset page lists its games, so Orders shows Reedmere and whatever Orders add-ons are installed, Saga shows Brackenmoor, Traders shows Emberwake,
and Empire shows the installed Empire packages and never `test`.

Both forms post to the same address (`/admin/ruleset`), with the same form token, the same administrator role, the same
confirmation box and the same refusals (a round is running, or the package does not fit this engine). The family form posts a family
key, and the server works out the starting game again from it, so what the form says about the game is never used; an
unknown family, the family that already runs, and a ruleset posted for another family are all refused. The switch runs the
new ruleset's family migrations, so the Orders tables (`ord_...`) exist after a switch to Orders the Saga tables (`saga_...`)
after a switch to Saga and the Traders tables (`tr_...`) after a switch to Traders. Switching back to Empire lands on Hearthvale, a switch to Orders
lands on Reedmere, a switch to Saga lands on Brackenmoor and a switch to Traders lands on Emberwake.

## A ruleset's package

```
rulesets/<key>/
  ruleset.json      the manifest (required)
  config.php        every game number (required)
  lang/en.php       the ruleset's wording
  assets/           style.css, loaded after the engine's (see "Layout and style"), and the files of its themes: a
                    stylesheet and a background image each (see "Colours and themes"), and its pictures (see
                    "Images")
  views/            templates that replace the engine's
  src/              the ruleset's own classes
  migrations/       its own tables
  README.md         what it is, its state, the engine versions it needs, how to install it, its files, its license
```

The key is 2 to 20 lower-case letters or digits, starting with a letter, and is the folder's name. It names the
ruleset's tables (`<key>_...`), so a key may not be the first word of an engine table (`api`, `empire`, `land`, `round`,
`saga` and others; the full list is `Rulesets::RESERVED`). Only the manifest and the config file are required, though every
package should have a README. The Hearthvale ruleset has a manifest, a config file, its wording, its assets (a stylesheet, a
stylesheet and an image for its themes, and its pictures) and a README.

The engine's own example was called `demo` until 0.7.0, and its folder and key are now `hearthvale`, like its name. A server
that still says `demo` (a `REALMFORGE_RULESET` variable, `game.ruleset` in `config/local.php`, or a stored setting) keeps
working: the engine reads the old key as `hearthvale` (`Rulesets::LEGACY_KEYS`), and the upgrade migration
`core/0021_hearthvale_key.sql` moves the stored setting and the rulesets of past rounds. No ruleset may take `demo` as its
key, so nothing can stand in for Hearthvale under the old name.

## The manifest

`ruleset.json`:

```json
{
    "key": "hearthvale",
    "name": "Hearthvale",
    "tagline": "A small valley realm to try every part of the engine: farm, build, trade, raid and make treaties.",
    "version": "1.26.0",
    "family": "empire",
    "engine": "^0.7 || ^0.8",
    "author": "Dragonsys",
    "license": "CC BY-NC-SA 4.0"
}
```

| Field | Meaning |
|-------|---------|
| `key` | The folder's name |
| `name` | The game's name, 1 to 64 characters, shown in the installer, the menu and the Hall of Fame |
| `tagline` | One line about the game, up to 200 characters, shown under its name |
| `version` | The package's version, `1.2.3` (Semantic Versioning) |
| `family` | The engine family it runs on (`empire`, the default, `saga` (see [The config of a Saga ruleset](#the-config-of-a-saga-ruleset)), `traders` (see [The config of a Traders ruleset](#the-config-of-a-traders-ruleset)) or `orders`: see [ORDERS_PLAN.md](ORDERS_PLAN.md#the-family-contract) for the sections of an Orders ruleset's config, including `sides.rename_units`, which lets a player name their units, `sides.min_to_win`, the fewest sides in play before a round can be won (1 to 200, default 2), and the `idle` section, which marks a side that writes no orders dormant and then out, and the `orders` and `resolution` sections, which say whether a support may help another side's unit (`orders.support.foreign`), name the ruleset's own order types (`orders.extra`: a plain key for an order given to a unit, or a list of settings `type`, `scope` (`unit`, the default, or `side`), `place` and, for the side scope, `per_turn` (1 to 20, default 1); a side order is one a side gives as a whole with no unit to carry it and takes its `place` as `required`, the default, `optional` or `none`, see [Orders a side gives without a unit](ORDERS_PLAN.md#orders-a-side-gives-without-a-unit), and an order given to a unit takes it as `none`, `adjacent` (a place next to the unit) or `any` (any place of the map), with no setting leaving the place to the ruleset's own check, see [Orders given to a unit that the ruleset adds](ORDERS_PLAN.md#orders-given-to-a-unit-that-the-ruleset-adds)) and whether a unit that is pushed out is destroyed or falls back to a place it listed (`resolution.dislodged`, `resolution.retreat.max_choices`), and the `reports` section: `reveal` (`all`, `seen`, the default, or `none`) says how much of the orders behind the events in a side's turn report the side learns, and `keep` is `round`; the report's sentences come from the `report.*` keys, and the notes a `settle` hook leaves for a side are worded from `report.note.<key>`, with the note's parameters, and the `rankings` section: `tiebreak` is `units` (the default: among equal scores the side with more units in play ranks higher) or `none` (equal scores are level); sides that are still level share a rank, and the one that joined first gets no place for it; what a ruleset's own class may do in `settle` is under [Own rules of an Orders game](#own-rules-of-an-orders-game)) |
| `engine` | The engine versions it works with, as in Composer: `^1.2` takes 1.2.0 up to, not including, 2.0.0. Before 1.0 a minor release may break, so `^0.1` takes only 0.1.x. A package tested on several engine versions joins up to 8 ranges with `\|\|`: `^0.1 \|\| ^0.2` runs on either |
| `author`, `license` | Required: who wrote it (1 to 100 characters) and its license (1 to 64) |
| `class` | Optional: its own class in `src/` (see [Own rules](#own-rules)) |

The manifest's identity (key, name, tagline, family, version, class) is laid over the config file, so the config file does
not repeat it.

## The config file

`config.php` returns an array with every game number, and `Rulesets\RulesetSchema` documents and checks every section.
While a ruleset is being written, the file may hold only `turn_model`. The installer offers it then, but the server
shows "being forged" and no game pages until the whole game is there. A whole game adds the sections below. Only `pace`,
`resources` and `score` are required, and every other section may be left out for a game that has no use for it
(`cornerkings` and `seventh`, for example, have no `land`, `buildings` or `units`):

| Section | What it holds |
|---------|---------------|
| `pace` | The turn model's numbers (`TurnModel::paceKeys()`): turns a day and the cap; the tick length, the time a turn stands for and the action turns; or the day length, actions a day and days to plan ahead. Each model also needs the turns a new empire starts with (`start_turns` or `start_action_turns`; none for WorldCalendar) and how long its protection lasts (`protection_turns`, `protection_hours` or `protection_days`); DailyTurns also takes an optional `clock` (see "The daily clock" below) |
| `resources` | Each store with its `start`. One has `role` money and at most one `role` food; `decay` is the share lost each turn; `safe: true` keeps it out of reach of attacks that take resources, and no op may steal it, and `trade: false` keeps it off the markets and out of trade deals (refused with `not_tradable`, not listed; the money resource cannot say it; aid is not affected) |
| `population` | `start`, `growth`, `food_per_person`, `tax_per_person`, `tax_rate` (min, default, max), `starvation_loss`, `overcrowd_loss`, `base_housing`. Without it there are no people: no tax, food for people or growth, and no tax rate |
| `meters` | Optional figures each empire holds between `min` (0) and `max` (100), such as support or morale: `start`, and optionally `toward` and `drift` (moved toward `toward` by up to `drift` a turn), `hungry` and `unpaid` (the change in a turn the empire goes hungry or leaves upkeep unpaid) |
| `land.types` | Each land type: `start`, `housing`, `produces`, `upkeep`, `release` (true: may be given up for nothing), `settle` (false: unsettled land can't be given this type, as for waste), `mix` (a shares setting that splits what it produces) |
| `land.market` | Optional shared land market: `stock` at round start, `max_stock`, `refill_per_day`, `price` per acre, `price_per_acre` added for each acre the buyer owns, `max_per_turn`, `starter_acres` a protected newcomer may always buy, `window_minutes` (optional: the `max_per_turn` allowance starts again with each window of that many minutes, up to 10080, instead of after each turn; for turn models whose turns are not the clock, such as ContinuousWithActions) |
| `buildings` | `cost`, `requires`, `excludes`, `races`, `max`, `housing`, `produces`, `upkeep`, `modifiers`, `per_building` (true: the modifiers count once for each one owned, `1.05` x 3 = `1.15`), `build_turns` (turns it is under way before it counts; 0, built at once), `acres` (free land it stands on), `land` (the land type those acres must be; any land without it) `refund` (the share of its cost a demolish pays back; `construction.refund` without it) and `start` (how many a new empire owns) |
| `construction` | Optional: `slots` (how many buildings may be under way at once; no limit without it) and `refund` (the share of cost a demolish pays back; 0) |
| `units` | `cost`, `upkeep`, `food`, `attack`, `defence`, `sell` (share of cost refunded), `role` (military, agent, mage), `races`, `vs` (the matrix: unit key => multiplier against it), `buyable` (false: never trained), `max` (the most an empire may own), `lends` (false: never lent to an ally's defence), `trade` (true: may go in trade deals and player listings like a resource), and in battle `loss_weight` (1; 0 for a unit lost only to foes whose `hits` name it), `hits` (units it can hurt whatever their `loss_weight`), `escort` (`unit` and `per`: one escort for every `per` of this unit, or the rest stay out of the battle) `first_strike` (rounds it fights before the battle, with nobody striking back), and `start` (how many a new empire owns) |
| `military` | Optional: `buy` (true; false: no unit is trained, units come only from production), `market` (unit => how many the whole round may train a day, UTC; the count starts again each day, and units not listed have no limit) |
| `jobs` | Workers, hired from the people not working yet: `produces`, `wage`, `mix`, `start` (workers a new empire has) and `skill` (optional: `start`, the skill a new hire has; `max`; `first_start`, the starting workers' skill; and `rise`, how much it grows each day, up to `max`). A job with skill makes its output times the workers' average skill / `max` |
| `empire_settings` | Optional settings each player sets for the empire, like the tax rate, on the empire page or with the API action `set_setting`. Each has a `kind`: `shares` (`targets`, resources or units; `rest`, what gets the share left over; `start`, target => percent: whole percents adding up to at most 100), `rate` (`min`, `max`, `start`) or `choice` (`options`, option => `modifiers` that apply once it is chosen; chosen once, for good). A land type, building or job with `mix` naming a shares setting makes each target's `produces` amount times its share |
| `races` | `modifiers`, plus the race-only `units` and `buildings` |
| `actions` | Focus actions a turn is spent on: `turns`, `boost` (modifiers for that turn), `explore` and `land_type`, and for each use `cost` (resources), `meters` (meter => change) and `effects` (timed modifiers, each `modifier`, `value` and `minutes`), and in WorldCalendar `days` (1 to 30: slots it fills in a row, done in the last; attack types and ops take it too) |
| `ruleset_actions` | Optional actions of the ruleset's own, offered on the Actions page and in the API (`act`): `params` (some of `target`, `item`, `amount`), `items` (the keys an item may be), `max_amount` (1,000,000), `turns` (a number, or `[lowest, highest]` rolled with the dice; default 1), `cost` (times the amount), `in_protection` (may be used under protection; default true without a target), `kind` (a word such as `research`: treaty `shares` name it), `requires` (`war`: the target must be at war with the actor, either side having declared it; with no target, the actor must be in some war), `on_out` (true: the target is an empire that is out of play, which the action may bring back with `ActionResult::restore()`; the target must be an `out` one, never a fallen `dead` one), `queue` (`nightly`, or minutes to wait), `page` (`actions`; another word gives it a page of its own at `/empire/actions/<page>`), and for actions with no class of their own: `gives` (resources, times the amount), `meters`, `effects`, `news` (true: the round hears of it) and `convert` (land changes type: `from`, `to` a land type or `item` for the one the player picks from the action's `items`, and `acres` or a `share` of the from land a use) |
| `orders` | Optional orders that travel: `travel_minutes`, `turns` (cost), `units` (`all` or a list), `loss` (share of units lost), `effect` (`explore`: `acres_per_unit`, `land_type`) |
| `autoplay` | Optional: rules tried in order for the turns nobody planned, each an `action` with an optional `below` (resource => amount); none applying means a plain tick. WorldCalendar plays a day slot with nothing planned with them. DailyTurns plays the turns an empire would lose with them: the ones over `max_turns` when turns accrue, or over the cap at a clock's refill, or, with a clock that keeps nothing (`bank` false), the ones left at the refill. Not with a clock that does not tick |
| `attack_types` | `attackers` and `defenders` (`all` or a unit list), `bonus`, `takes` (land, people, resources, buildings, none), `share`, `turns` (a number, or `[lowest, highest]`, rolled with the dice each time), `travel_minutes`, and optionally `battle` (false: no units and no battle, as for a missile), `cost` (resources), `consumes` (units or resources used up), `daily` (a cap on this type), `captured` (`unsettled`: land taken arrives unsettled, for the player to settle; only with `takes` land), `allies` (false: no treaty partner helps the defender), `counts` (false: outside `max_attacks` and `max_hits`), `in_protection` (true: the attacker may be under protection), `retreat` (as on `combat`) and `target` (`empires`, the default, or `raiders`: the type raids a camp from `raiders`, is fought at once, takes `loot`, a `share` of the camp's loot and land, and counts towards `max_attacks` unless `counts` is false; not allowed with `travel_minutes` or `captured`, or in a WorldCalendar game yet) |
| `combat` | Optional battle settings, each with a default: `rounds` (3), `luck` ([0.8, 1.2]), `loss_rate` (0.05), `turns` (2), `max_attacks` (raised by each empire's `+attacks`) and `max_hits` a day (none), `repeat_gain` (1), `min_score_ratio` (0), `morale` (a multiplier per unrest level), `retreat` (a share from 0.01 to 1: fight until either side has lost that much, instead of the set rounds), `fronts` (a list of fronts, each `attackers` and `defenders`, fought as battles of their own) with `win` (`most` fronts or `all`), `leave_protection` (true: an empire may give up its protection early), and `group` (allies pool their armies, off by default: [group attacks](#group-attacks)) |
| `ops` | Covert ops and spells: `family`, `agent` (a unit, or a job whose workers carry it out), `cost` (resources, and `population`), `difficulty`, `target` (self, enemy, or raiders: it scouts a camp and always works, with effect reveal, no `delay_minutes`, and not in a WorldCalendar game yet), `turns` (a number, or `[lowest, highest]`, rolled each time), `loss`, `exposure`, `daily`, `daily_per_target`, `repeat_cost`, `delay_minutes` (an op on an enemy works that long after it is cast), `in_protection` (true: allowed while the caster is protected), `group` (an op group from `op_groups`, which the empire must have learned), `tier` (the empire's op tier must reach it), and an `effect`: reveal (`reveals` empire, the default, treaties, or networth: the target's score and net worth; an empire report includes net worth too); steal (`resource`: a resource, `population` or `workers`, with optional `keys` jobs; `share`); destroy (`destroys` units, buildings, resources, workers or population, optional `keys`, `share`); modifier (`modifiers`, `minutes`); grant (`gives`: what the caster gains); dispel (the target's timed effects set by enemies end); meter (`meters`: meter => change); unrest (`steps` levels, worse above 0) |
| `op_groups` | Optional op groups, spell books: `max` (how many an empire may learn, plus its `+books` bonus) and `groups` (group key => optionally `races`, the races that may learn it). A group is learned for good on the war page |
| `op_limits` | Optional cap on ops across all of them: `per_day` (raised by each empire's `+ops`), and `exempt` ops that do not count |
| `treaties` | `limit` (null for none), `binding_hours`, `peace` (default true), `modifiers`, `defend` (a share from 0 to 1 of the partner's military units, or military unit => share) and `covert` (a share), `aid`, `group` (a group in `treaty_groups`), `requires` (another type that must be in force between the two; signing this one replaces it), `blocks_defend` (true: neither side lends help to a third empire against the other), `custom` (term => `[lowest, highest]`: the proposer sets each term within its bounds when offering, and a term left out keeps the type's own value; the terms are `defend` and `covert` (shared shares for both sides), `tribute` (a share of all the acceptor's income) and `binding_hours`, up to 720), `shares` (ruleset action kind => the share of what the partner gains from such an action that this side gets on top; it arrives at its next turn or action), and `proposer` and `acceptor`: one side's own terms, with `modifiers` (added to the shared ones), `defend`, `covert` and `shares` (in place of the shared ones) and `tribute` (a share of that side's income each tick paid to the other side: one number, or resource => share; it arrives at the partner's next turn or action) |
| `treaty_groups` | group => the most treaties of the group's types an empire may hold at once, on top of each type's own `limit` |
| `market` | Optional world market: resource key => `price`, `stock`, `max_stock`, and optionally `refill_per_day` (0), `scarcity` (1), `holdings` (0) and `sell_share` (0.8; 0 for buying only). Not the money resource |
| `honours` | Optional Hall of Fame honours: key => `land`, `population`, `military`, `resource.<key>`, `unit.<key>` or `building.<key>`; the empire with the most wins |
| `upkeep` | Optional upkeep debt: `due_share` (the share of each turn's upkeep that must be paid, above 0 up to 1; default 1) and `interest` (added to debt by each daily run, 0 to 1; default 0). Upkeep not paid, including a shortfall, becomes debt per resource; an empire counts as unpaid only when it misses the due share. Players pay debt on the empire page (API `pay_debt`) or turn on auto-pay (`auto_pay`), which pays all upkeep due and as much debt as it can each turn. Without the section unpaid upkeep is lost |
| `shared_tax` | Optional, on a round pool: `pool`, `of` (`income`, the default, taken from the money a turn's taxes bring in, so the pool must hold the money resource; or `upkeep`, taken on top of the upkeep paid in the pool's resource), `rate`, `min` and `max` (0 to 1; the rate stays between them), `drift` (the most the daily run moves the rate either way), `payout` (the share of the pool handed back each day; default 1) and `weight` (`equal`, `land` or `population`; a ruleset class can override `sharedTaxShare()`) |
| `raiders` | Optional raider camps: `camps`, key => starting `units` (military), `loot` (resources) and `land` (acres per land type), an optional `refill` (`every` so many hours, 1 to 720, it gains its `units`, `loot` and `land`) an optional `cap` on each (default: the start), and an optional `strike`: each daily run, with its `chance`, the camp strikes an empire out of protection (its last raider with the `grudge` chance, otherwise one at random) in the battle of the `attack` type (one on empires, with a battle), sending all its units; a win takes `share` of each of the empire's resources (never a `safe` one) and/or land, as `takes` lists (default `resources`), the camp keeps `keep` of that (default 1) and its units grow by `grow` (default 0). Camps are made with each round. Raided by attack types and scouted by ops with `target: raiders`; the War page lists them with what the empire last saw of each. Named by lang `camp.<key>` |
| `bank` | Optional bank (a [shared feature](REALMFORGE_PLAN.md#shared-features)), with any of: `accounts` (key => `from` and `to` resources, `rate`, the `to` amount each `from` buys, default 1, and `fee`, 0 to 0.99, taken both ways; actions `deposit` and `withdraw`), `interest` (resource => `rate`, `every` hours and an optional `cap` per payment, paid by the bank's own timed task to every owner holding it) and `holdings` (key => `resource`, `term` in days and `rate`, with optional `floats`: `pool`, `per`, `step`, `min`, `max`, moving the rate by `step` for each `per` in the pool; actions `invest` and `cash_in`, which pays no interest before the term is over). Named by lang `account.<key>` and `holding.<key>` |
| `daily_titles` | Optional daily titles (a [shared feature](REALMFORGE_PLAN.md#shared-features)): key => `category` (`score`, `land`, `population`, `networth` or a ranking column), `min` (the least the leader must have to take it; default 1), `points` (a day; default 1) and `modifiers` (the holder's while it holds the title). Once a UTC day each title goes to the leader of its category, or to nobody, and its modifiers move with it; the front page, the rankings and the API show the holders, days held and points, and the Hall of Fame keeps each title's longest holders. The site's `rounds.rank_by: points` ranks rounds by title points, and `rounds.hide_points` hides days and points until a round ends. Named by lang `title.<key>` |
| `offers` | Optional offers (a [shared feature](REALMFORGE_PLAN.md#shared-features)): kind => `price` (resource => whole amount, at least 1; nothing without it), `gives` (`resources` => amounts, and `effects`: `modifiers` (name => multiplier) for `hours`; `income` raises only the taxes a turn brings in, so where money comes mostly from production use `production.<money>` too; the later offer of the same kind replaces the earlier effect), `action` and `params` (a `ruleset_actions` key with no `target`, run for free, no turns or cost, when the offer is taken; `params` set the action's parameters), `hours` (how long it stays open; 24, up to 720), `max_open` (the most open offers of the kind an empire may have; 1, up to 20) and `chance` (0 to 1, default 0: each empire's chance of getting one with the daily run, once a UTC day). A kind needs `gives` or an `action`. An action result may post offers with `ActionResult::offer(kind, params, price, hours)`, and `offersFor` posts those the ruleset picks in the daily run. A player takes or declines an offer on the Offers page (a tab with a count of those waiting) or with the API actions `offers`, `accept_offer` and `decline_offer`; taking it pays the price, gives everything and runs the action in one transaction, and an offer cannot be taken twice, after it runs out or without the price. An empire that falls loses its open offers. Named by lang `offer.<kind>` (or `name.<kind>`) and `offer.<kind>.desc` |
| `daily_prize` | Optional: `top` empires by score (default 1) each get `resources` once a day; with `pool`, the prize's amount of that pool's resource is paid out of the pool, as far as it holds |
| `pools` | Optional round pools (a [shared feature](REALMFORGE_PLAN.md#shared-features)): key => `resource` (the one it holds), `start` (its amount when the round begins; 0) and `collects` (shares from 0 to 1 of the empires' `upkeep` and ruleset `actions` costs in that resource, paid in by themselves). Named by lang `pool.<key>`; shown on the empire page and the API. Own rules pay in or out with `TickReport::pool()` and `ActionResult::pool()`, and daily items with `pools` |
| `nightly` | Optional nightly run: `hour` (0-23, UTC), and `tick` (true: each empire runs one plain tick then) |
| `trade` | Optional player market and trade deals, each setting with a default: `fee` (0.05), `listing_hours` (48), `max_listings` (10), `deal_hours` (24), `max_deals` (5), `requires_treaty` (false; true: deals only between empires with a treaty in force; or a list of treaty types), `transport` (none; unit => how much one carries: the goods each side sends in a deal must fit in its own units, which are not used up), `withdraw` (true; false: a listing stays up until it sells or runs out) |
| `diplomacy` | Optional settings, each with a default: `require_war` (false), `aid_turns` (1), `aid_daily` (3), `aid_share` (0.5), `alliance_size` (none), `max_wars` (none: the most wars an empire may have declared at once), `alliances` (true: false takes alliances out of the game, and `alliance_size` is then ignored) and `aid` (true: false stops empires sending each other aid; a treaty's `aid` flag then means nothing) and `nations` (elected alliance leaders and relations between alliances; off). See "Switching off alliances, aid and messages" and "Nations" below |
| `messages` | Optional message settings: `players` (true: false stops players writing to each other; the game's own notices still come, and the inbox stays, read only). See "Switching off alliances, aid and messages" below |
| `navigation` | Optional top bar (see "Navigation" below): `hide` and `order` (lists of link keys) and `links`, the ruleset's own links (`key`, `label`, `path` and `audience`). Nothing set: the engine's bar |
| `paths` | Optional web paths of the game's own pages (see "Paths" below): a list of engine path => the ruleset's path, both without a leading slash (`'empire' => 'cart'`, `'empire/actions' => 'cart/street'`, `'messages' => 'mail'`; in an Orders game `orders` and `reports`, and `/reports/{turn}` follows `reports`). The longest key that starts a path wins and the rest follows; the old paths redirect (301, or 308 for a post). Core pages, the admin and the API keep their paths. Nothing set: every page stays at its engine path |
| `theme`, `themes`, `default_theme` | Optional colours and themes (see "Colours and themes" below): `theme` is the ruleset's own colours (and font, stylesheet, background image), `themes` a choice of them for players, `default_theme` the one they start with. Nothing set: the engine's colours |
| `images` | Optional pictures (see "Images" below): `logo`, `banner`, `favicon` and, per kind, key => file name in the package's `assets/` for `races`, `land_types`, `buildings`, `units`, `ops`, `attack_types`, `resources` and `terrain`. Nothing set: no pictures |
| `map` | Optional map (see "The map" below): `kind` (`grid`, `hex` or `graph`), `width` and `height` or `layout`, `places` and `links` or `count` and `density`, `terrain`, `smoothing`, `name`, `start` and `rules` (reach, travel time and fog of war). Nothing set: no map |
| `layout` | Optional page layout (see "Layout and style" below): `width` (`narrow`, `normal`, `wide` or `full`) and, per page, `columns`, `proportion` and `place` (which section goes in which column, in what order). Nothing set: the engine's full-width grid |
| `management` | Optional turns a management step costs, each 0 (the default) to 10: `build` (a build order), `train` (a training order), `trade` (offering or accepting a trade deal, listing goods, buying a listing) and `treaty` (proposing or accepting). In WorldCalendar a build, training, deal or treaty proposal that costs turns is planned on the Plans page instead, filling that many day slots; accepting and listings cost nothing there. Aid costs `diplomacy.aid_turns` |
| `protection` | Optional: `blocks`, what protection keeps an empire out of: any of `attack`, `ops`, `trade` (trade deals, either side), `aid` (sending or receiving) and `market` (the world market and the players' market); default `attack` and `ops` |
| `defeat` | Optional: when an empire falls and what it may do after (see "Defeat and starting over" below): `when` (conditions), `rankings`, `restart`, `abdicate`, `idle_days` and `idle_action`. Without it nobody ever falls |
| `round` | Optional: how a round ends from inside the game and who may join (see "Rounds that end from play" below): `end` (`remaining`, `min_started`, `days_left`), `join` (`close_below`, `close_days_left`, `late`), `ends_on_day` and `min_days`; and the names it offers (`names`, see "Round names" below). Without it a round ends only on its date, anyone may join at any time and rounds are named by the server's pattern |
| `round_modifiers` | Optional changes the admin may start a round with (see "Round modifiers" below): key => `name`, `description` and any of `set`, `scale`, `off` and `modifiers`; `false` for an engine modifier hides it. The engine adds `fast`, `slow`, `peaceful`, `no_trade`, `no_alliances`, `no_aid` and `no_messages` to every game |
| `round_goals` | Optional goals the admin may start a round with (see "Round goals" below): key => `name`, `description`, `measure`, `kind` (`first_to` or `best`) and, for `first_to`, a default `target`; `false` for an engine goal hides it. The engine adds `first_land`, and with a `networth` section `first_networth` and `best_networth` |
| `seasons` | Optional ready-made rounds (see "Seasons and tournaments" below): key => `name`, `description`, `days`, `modifiers`, `goal` (`key` and `target`), and for a tournament `tournament` => true with `signup_hours` |
| `unrest` | `levels`, from best to worst; optionally `meter` and `thresholds` (from the best level down, the lowest meter value for each level but the last), so the meter sets the level |
| `score` | Weights for `land`, `population`, and per key for `resources`, `units` and `buildings` |
| `events` | Optional round-wide random events (a [shared feature](REALMFORGE_PLAN.md#shared-features)): `year_days` (the game year's length in round days, UTC days, or in-game days in a WorldCalendar game; 30, up to 3650), `per_year` (events drawn each year; 1, up to 20) and `list`, key => event. An event has a `weight` (1 to 1000; default 1), a `scope` (`'all'` by default, `['share' => 0.3]` that share of the empires in play drawn at random, at least one, or `['top' => 3]` or `['bottom' => 3]` (1 to 1000) the leaders or the laggards, ranked by `['by' => 'land']`, default `score`; `by` is score, land, population, networth or a ranking column), `resources` (resource => a whole number, above 0 gives and below 0 takes, or `['percent' => n]` of what the empire holds, from -100 to 1000; a take stops at what it has, and a resource with `trade: false` may be given or taken), `effects` (`modifiers` and `hours`, as an offer's, granted with the source `event:<key>`), `offer` (an `offers` kind posted to each empire it hits) and `hook` (true: also handed to `worldEvent()`, below). An event needs `resources`, `effects`, `offer` or `hook`. The first run in a game year draws that year's events (an event is not drawn twice in a year while others remain) and a due day for each; the task `events` strikes the ones due, once, and a year nobody ran in is not drawn later. Each empire hit gets the change, a private news item and a notice, and the round a public news item; the Round page lists the events that struck. Named by lang `event.<key>` (the name), `headline.<key>` (the public news) and `outcome.<key>` (the notice, which may use `{gave}`, `{took}`, `{event}` and, for an event with `effects`, `{effects}` and `{hours}`) |
| `modules` | Optional limits for modules on module API 2 (see [MODULES.md](MODULES.md#the-host)): module name => `resource` (what it stakes and settles in), `max_stake` (at least 1) and `max_stake_share` (above 0, up to 1, of the player's balance of `resource`; the cap is the lower of the two, and with neither a stake is limited only by the balance), `daily` (moves a day for each player, counted in UTC days; 1 up to 100000), `turns` (the default turn cost of a move: a number or `[lowest, highest]`, rolled with the engine's dice; a WorldCalendar game ignores it) and `allow` (what the module may change besides its stake's resource: resource keys, meter keys, round pools as `pool.<key>`, and for the changes a module makes from `empire.turn_ended` and `round.daily`, [MODULES.md](MODULES.md#changing-an-empire-from-a-hook), timed effects as `effect.<modifier>` and news as `notice`; a change the list does not name is left out). `max_stake` and `max_stake_share` need a `resource`. A module with no entry gets no host rights and is refused with `module_off`; a stake over the cap is refused with `stake_too_high`, and a move past the day's count with `daily_limit`. An entry may be empty, which gives the host and nothing else. A module whose manifest says `needs_ruleset_entry` is off without an entry (not loaded: no hooks, menu link or pages), and the admin's Modules page shows it as "Off for this ruleset" |
| `networth` | Optional weights for what an empire is worth: `land` (every acre), `land_types` (more per acre of a type), `population`, and per key for `resources`, `units`, `buildings` and `workers`. Net worth is worked out with the score, ranked like it, and shown once it is above 0; without the section it is 0 |
| `ranking_columns` | Optional extra columns for the rankings, key => source: `land`, `population`, `networth`, a field's total (`units`, `buildings`, `workers`), or one item as `<field>.<key>` (`resources.gold`, `land.plains`, `units.soldier`, `buildings.house`, `workers.miner`, `meters.morale`). Each is labelled by lang `ranking.<key>`, saved with the empire, shown on the rankings, the empire page and the API, and the rankings can sort by it |
| `rankings` | Optional settings of the rankings table (the front page's Top list and the Rankings page): `hide`, a list of the engine's own columns to leave out, any of `land`, `population`, `networth` and `title_points` (each once; nothing else is allowed, and `score` always stays). For a game whose score is not about land and people (followers, a daily profit), so the table does not print columns of zeros. Default: nothing hidden, every column the table always had. A hidden column has no heading, no cell and no sort link, and a request for `/rankings?sort=` on it gets the default order. The API's rankings still list every field, and a ranking column of the ruleset's own (`ranking_columns`) is not hidden by this. The headings are the lang keys `ranking.score`, `ranking.population`, `ranking.networth`, `ranking.title_points` and, in the fallen table, `ranking.fallen.fate`, `ranking.fallen.cause` and `ranking.fallen.when` (see "Names for things and pages"); the Land heading is `term.land` |
| `computer` | Optional: how the engine's computer players play in this ruleset (see "Computer players" below): `aggression`, `tax`, `settings`, `personalities`, `build_order`, `unit_order`, `actions` (hints for single actions), `names` and `strategy` (a class of the ruleset's own). Nothing set: the built-in strategy plays with its defaults. An Orders ruleset has a `computer` section of its own, with other keys: see [Computer players (Orders)](#computer-players-orders) |

### The daily clock

A DailyTurns game may add `pace.clock`, so turns come once a day at a fixed hour instead of a few every hour. The
engine's timed task `clock` (every minute) then replaces `turns`: each empire gets its turns when the day changes, and
`empires.clock_day` makes sure that happens once a day however often the task runs. Every key is optional, and a ruleset
with no `clock` runs as before.

| Key | Meaning |
|-----|---------|
| `refill_hour` | The hour (0 to 23, UTC) a day starts at. Default 0 |
| `bank` | true (default): the day's `turns_per_day` are added to what an empire has, up to `max_turns`, for each day it missed (up to the days it takes to fill the bank). false: the empire gets exactly `turns_per_day` and what was left is lost, so `max_turns` must equal `turns_per_day` |
| `tick` | true (default): a turn spent runs an economy tick. false: spending runs no tick, so the plain `turns` action, the API's `turns` and focus actions are refused with `not_ticking`, `actions` must be left out, and `nightly.hour` is required: the economy runs once a night |
| `unit` | `turns` (default) or `minutes`: what a turn is called and shown as. Costs and the empire's turns are still whole numbers; `minutes` shows 90 as "1 h 30 min" |
| `shows_from` | With `minutes`: the story's time of day (minutes after midnight, 0 to 1439) a new day starts at. The empire page shows it moving on by the minutes the empire has used |

The warning that stored turns are nearly full, and its inbox reminder, apply only when turns are kept (`bank` true).

Attack types and ops (and `ruleset_actions`, as before) may give `turns` as `[lowest, highest]`. The engine rolls the
cost with its dice each time (both ends can come up), the player pays it like any cost, and it is told to the player
("It cost 90 min") and in the API answer's `turns`. The schema refuses a cost, or a range's lowest, above `max_turns`,
since no empire could ever pay it (with `bank` false that is `turns_per_day`).

For turns an empire would otherwise lose, see `autoplay`: with `tick` true, a DailyTurns game that has an auto action
plays them for the empire first, one tick each, as the WorldCalendar plays a day nobody planned.

### Defeat and starting over

An empire is in play (`active`), or out of it: `dead`, or `out`, which the ruleset words as it likes (banished,
exiled; `status.out` in its language file). A game with no `defeat` section never lets an empire fall. Every key is
optional.

| Key | Meaning |
|-----|---------|
| `when` | A list of conditions; the first an empire meets brings it down, checked right after its score is worked out in every change. Each has `measure` (`land`, which counts settled and unsettled acres; `population`; `score`; `resource.<key>`; `unit.<key>`; `building.<key>`), `at_most` (the empire falls when the measure is this or lower), `state` (`dead`, the default, or `out`) and `reason` (a key, `defeated` by default, worded as `reason.<key>` in the lang file: a noun phrase such as "it lost its last acre") |
| `rankings` | true (default): the rankings page and the API list the fallen below the live empires; false hides them |
| `restart` | Whether a fallen empire may start again: `allowed` (default false), `max` (starts per round, 1 to 1000; default 1), `cooldown_hours` (0 to 720, from the fall; default 0), `keeps` (resource => share from 0 to 1 of what the old empire held, added to the new empire's start) and `protection` (true, the default: the new empire is protected again) |
| `abdicate` | `dead` or `out`: the player may give the empire up, to that state, with the reason `abdicated`; false (default): no |
| `idle_days` | Days (1 to 365) after which an empire nobody has played falls, counted from the later of its last turn (or its founding) and its player's last sign-in; checked by the daily run |
| `idle_action` | `dead` (default): the idle empire falls with the reason `idle`; `delete`: it falls, then its row is removed with everything it owned (news `empire_removed`). Needs `idle_days` |

**What a fall does.** Everything happens in the transaction of the change that caused it. The empire's status, time and
reason are saved (its state stays, for the standings). The round hears `empire_fell`, and the empire gets a private
notice `you_fell` (also in its mailbox) that says who brought it down if one empire did, the reason, and whether and
from when it may start again. The empire leaves its alliance, and its treaties and wars end (the partners are told). Its
market listings and the trade deals it offered are withdrawn with the goods back in its state, its day plans, queued
actions, orders and unresolved ops are dropped, and the attacks it sent come home.

Other things that involve the fallen empire are called off later, so that a fall never has to lock the empires acting
against it. Attacks of others on their way to it, trade deals offered to it and queued actions or ops aimed at it are
cancelled by the timed tasks (`attacks`, `market`, `actions`, `ops`) at their next run, each in its sender's own
transaction. The sender is told (`attack_recalled`, or `action_failed` with reason `target_out`), and the deal's goods
go back to its sender. The module hook `empire.defeated` fires with `empire_id`, `round_id`, `state`, `reason` and `by`
(the empire that did it, or null).

**Out of play.** An empire that is out of play gets nothing from any run (turn accrual, the clock, the economy, the
nightly run, the calendar, raiders, the daily run, skill and interest). `World` and the round's pools count only empires
in play, and the empire is left out of target lists, the directory and the daily items. It cannot be the target of an
attack, op, aid, trade, listing, treaty, alliance invitation or ruleset action (`target_out`), and it cannot act itself
(`empire_out`). It keeps its page (what happened, and the Start again button), its messages and its news. The rankings
show the live empires first by score, and the fallen are listed below them, the latest to fall first, as the final
standings do.

**Starting again** is the Start again button on the fallen empire's page (`POST /empire/restart`, API action `restart`
with `choices`). It is allowed by `restart.allowed` while the empire has fresh starts left (`max`) and the cooldown has
passed. A ruleset class may also close the door on a single empire by answering false from `mayRestart($old)`, which is
asked first (with the state the empire fell with) once the empire is out of play: the empire is then refused with
`restart_off`, as when `restart.allowed` is false, and its page and the API offer no restart. `ConfigRuleset` always
says true, so the settings decide. The empire begins again as a new one in the same row (id, name and player stay): `restartState()` builds its
state (by default `newEmpire($choices)` plus the `keeps` shares of what it held), `restarts` goes up, its turns, clocks
and creation time start over, and it is protected again unless `protection` is false. Its alliances and treaties are not
restored. The round hears `empire_returned`.

**Giving up** (`abdicate`) is a form with a ticked confirmation on the empire page (`POST /empire/abdicate`, API
action `abdicate` with `confirm` true).

**Wording.** Each reason needs a `reason.<key>` line (the engine words `defeated`, `abdicated` and `idle`), and the
state's name comes from `status.out` (and `status.dead`). To change the notices, override `news.you_fell`,
`news.empire_fell` and the `fell_by.*` and `restart.*` lines they are built from.


Keys inside a section are short lowercase words. Every cross-reference must name a key that exists: a cost in an
unknown resource, a building that requires a missing one, or a race-only unit for an unknown race is an error.
Modifiers are multipliers (`1.1` = +10%): `income`, `growth`, `housing`, `food_consumption`, `attack`, `defence`,
`covert`, `magic`, `build_cost`, `unit_cost`, `explore`, `wage`, `production.<resource or unit>`,
`upkeep.<resource>`, `decay.<resource>`, `price.<resource>` (what the empire pays on the world market),
`attack.<unit>` and `defence.<unit>` (one unit's strength in battle), `against.<attack type>` (the defence
against that attack type only, such as forts against a raid), `covert_defence` and `magic_defence` (the defence
against enemy ops), `exposure` (the chance a failed caster is named) and `covert.<op group>` and
`magic.<op group>` (the caster's strength with one group's ops). `wage` and `decay.<resource>` may be 0. Those that
apply (race, each building type owned, this turn's action, each chosen empire-setting option, timed effects) multiply
together. A modifier named `+` and a key is a bonus that adds instead (`'+attacks' => 1`). The engine reads `+attacks`,
`+ops`, `+turns` (extra turns each day) and `+books` (op groups), and a ruleset may name others for its own rules and
read them with `bonus()`.

`new ConfigRuleset($config)` refuses a file with problems and lists them all, each with its path (for example
`units.knight.cost.gems is not a known key`), so a bad balance change never reaches a round.

The tick is a pure calculation, `tick(EmpireState, TickContext): TickReport`, with no database and no clock. The engine
loads the empire, runs the tick and saves the result inside one transaction. `ConfigRuleset` runs ten steps in order
(construct, explore, produce, collect tax, pay upkeep, feed, grow, decay, meters, unrest). Without `population` it skips
tax, feeding and growth, and without `unrest` it skips the last step; the class comment gives each formula.
`TickContext::$scale` shrinks every per-turn amount for rulesets that tick more often than their numbers are stated.
`TickContext::$random` is the engine's dice: a ruleset that rolls anything asks it, never PHP's own functions, so its
tests can pass known numbers. `TickContext::$world` holds the round-wide numbers (`Engine\World`: the number of empires,
and totals per land type, unit, job and resource, people, score and net worth, the round pools' amounts and the shared
tax's current rate), and `TickContext::$nightly` is true in the nightly run. Events go into the report as language keys
with numbers (`famine`, `['short' => 50, 'lost' => 10]`), never as finished English, so each game words them in its own
voice.

### Rounds that end from play

A game with no `round` section is as before: a round ends on its date (or when the admin ends it), anyone may join at
any time, and every new empire starts the same. Every key is optional.

| Key | Meaning |
|-----|---------|
| `end.remaining` | The round ends when this many empires or fewer are in play (1 to 100000; default: never). After a fall and in the daily run the engine counts the empires in play (`RoundHooks::inPlay()`); at or below the number it asks the hook `fewRemain()` |
| `end.min_started` | The round must have had this many empires (default 2) for `remaining` to apply, so a round that began with one empire does not end at once. It also needs at least one empire out of play: a round nobody has left never ends this way |
| `end.days_left` | In the last days of a round that has an end date, the engine asks `fewRemain()` however many empires are in play (1 to 365; default: off). From the moment the round is this many days or fewer from its end it is asked after a fall and in every daily run, and `remaining` and `min_started` no longer hold it back; before that, `remaining` works as ever. See "Asking in the last days" below |
| `join.close_below` | No new empire once the round has had this many empires and fewer than this many are in play (a round that never filled stays open, so the first joiners are never turned away). The player gets `join_closed` (`why` `few`, `n`), and the new-empire page says why |
| `join.close_days_left` | No new empire in the last days: when this many days (1 to 365) or fewer are left. `join_closed` with `why` `days_left` |
| `join.late` | An empire founded on day `d` of the round, after `after_day` (default 0, which is off), starts with `scale` (resource, unit or building => a factor from above 0 to 10) applied once for each day after `after_day`: `start x factor^(d - after_day)`, never below `floor` (a share of the start amount from 0 to 1; default 0). The round's day is 1 on the day it starts (in-game days in a WorldCalendar game). A restart (`defeat.restart`) is not a late join |
| `ends_on_day` | 1 to 28: the round ends at the end of that day of a month (UTC; days 29 to 31 do not exist in every month). A round starting at time T ends on the first such day at least `min_days` after T, so the end moves a month on when the day is too near. `RoundService::start()` takes the length from it and ignores a number of days: the admin's start form shows the date instead of a number of days, and a round that starts on its own (`rounds.auto_start`) ends the same way |
| `min_days` | 1 to 365 (default 14): the least length of a round with `ends_on_day`. Needs `ends_on_day` |
| `names` | A list of names for rounds that start on their own, to suit the setting (see "Round names" below) |

**Round names.** A round that starts on its own (`rounds.auto_start`) is named from the first source that has a name
left: the name the admin set for the next round, the admin's own list (`rounds.names`), this ruleset's `round.names`,
then the server's pattern (`rounds.name`, `Round {n}`). `round.names` is a list of strings, each 1 to 64 characters with
no control characters, no leading, trailing or doubled spaces, and none repeated (in any case), at most 200 in all (the
schema names the path of a bad one, such as `round.names.3`). The names are used in the order written, each once, as
long as no round of the server has that name already. The admin's `rounds.name_order` setting (`in_order`, the default,
or `random`) decides the order for the admin's own list and this one. A name that an earlier round already has gets the
round's number added (`The Long Winter 4`). Write names that suit the setting and are your own, and do not borrow the
names of an original game. Hearthvale offers eight, named after the vale's years (`The Long Winter`, `The Barley Moon`).
`RulesetInterface::roundRules()` returns them as `names` (empty without any). A round started by hand is named by the
admin, who is offered the next name. Pages show a round by its name alone, and the round's number appears only in the
API. See CORE_SPEC.md, "Round names".

**Ending a round from play.** An action's `ActionResult::endRound($winner, $reason)` ends the round, and so may an
`end_round` key (`['winner' => ..., 'reason' => ...]`) in an item of `daily()` and in the array `battleOutcome()` or
`opOutcome()` returns. `$winner` is an empire's id, `self` or `target` for the empires of an action (`attacker` and
`defender`, or `caster` and `target`, in an outcome), or null for no winner. `$reason` is a key worded as `reason.<key>`
in the ruleset's lang file ("the diner was bought"). Ending a round clears its play data, so it cannot happen inside the
action's transaction. Instead, the engine sets the round's end to now, with the reason and the winner, in that
transaction (so the round is closed at once: it is no longer open, and nothing else can be played), and ends it right
after the commit. The `rounds` timed task is the backstop, and the first end wins, a second one being ignored. A daily
item that ends the round stops the daily run there.

**However a round ends** (its date, an action, too few left, or the admin), the engine stores the final standings with
the declared winner first. It adds a Hall of Fame entry in the category `winner` (only when a winner was declared),
posts the news `round_ended` (`round`, `reason`, `winner` and `placed`: `declared`, `first`, `shared` or `none`, and `others` with `shared`: how many more share first place with `winner`) and sends every
player who had an empire in the round a notice with the same words, in their mailbox. The reason is kept: `end_reason`
in the API's `rounds` list is `time`, `admin`, `remaining`, `goal` (a first-to goal was reached) or the ruleset's own
key. The words are `news.round_ended`, `placed.*` and `reason.<key>` (the engine words `time`, `admin`, `remaining` and
`goal`).

**How it ended, on the Hall of Fame.** The Hall of Fame's latest round and each past round's page carry one line that says how
the round closed, such as "Thornwick was the first to reach 5,000 silver and took The Long Winter". It is worded from the
round's `end_reason` and who finished first, by the lang of the ruleset the round was played with, so a past round still reads
in its own game's voice. The engine's lang file gives every family a default, and a ruleset words any ending by adding a line
of the same key to its own lang file. The first of these keys that has a wording is used:

1. `hall.ended.<reason>.<placed>`, for one reason and one outcome;
2. `hall.ended.<reason>`, for one reason whatever the outcome;
3. `hall.ended.<placed>`, the engine's line for any reason.

`<reason>` is the round's `end_reason` (`time`, `admin`, `remaining`, `goal`, or the ruleset's own key), and `<placed>` is
`declared` (the end named a winner: a goal, a crown, the last realm standing), `first` (the best score took it), `shared`
(two or more are level at the top) or `none` (nobody is left to name). The engine words `time` and `admin` for `first`,
`shared` and `none`, `remaining.declared` and `goal.declared`, and a line for each outcome for any other reason, so a
ruleset that ends a round with its own reason `crown` needs no line, and reads better with `hall.ended.crown.declared`
("{winner} took the crown with {score} holdfasts"). A line may use `{round}`, `{reason}` (the reason's own `reason.<key>`
wording), `{winner}` (the names, joined with "and" when first place is shared), `{player}`, `{score}`, `{others}` (how many
more share first place) and, for a round played for a goal, `{target}`, `{value}` and `{goal_measure}`. A round that ended
before its reason was kept (before engine 0.4.0) shows no line. The same words serve the Empire, Orders, Saga and Traders families, and
`{term.empire}` and `{term.empires}` follow the family's own words for a player. Hearthvale and Reedmere word `time` and
`admin` in their own voices, and Hearthvale also `remaining` and `goal`. The line is made by `RealmForge\Core\RoundEndLine`.

A ruleset class may put a short note beside an empire in those results by answering a lang key from `resultNote($state)`,
which is asked for every empire as the standings are built, before the empires are purged (`ConfigRuleset` answers null:
no notes). The key is kept as `note` in the empire's result details, and in the Hall of Fame entries of the top empires and
of the winner. The past round's page and the Hall of Fame print it, worded by the ruleset's lang, as a small
tag after the empire's name, and the API's `results` and `hall_of_fame` carry the key. A game with a final battle,
for instance, can mark the two empires that fought it "Finalist".
**N or fewer remain.** `fewRemain(array $live, World $world, Random $random): ?array` returns `['winner' => id|null,
'reason' => key]` to end the round, or null to go on (a ruleset that plays a final battle starts it there and ends the
round later with `end_round` from `daily()`). The engine asks it after every fall that leaves `remaining` or fewer, and
again in each daily run while they stay at or below the number, so it must give the same answer for the same state.
`$live` is every empire in play, oldest first, as `daily()` gets them (id => `state`, `score`, `networth`, `name`).
`ConfigRuleset` ends the round at once with the best score among them as the winner (the older empire on a tie) and the
reason `remaining`, or with no winner if none are left.

**Asking in the last days.** With `end.days_left` set, a round that has an end date also asks `fewRemain()` once that many
days or fewer are left, with any number of empires in play (even all of them, or none), and it keeps asking in each
daily run until the round ends. A round without an end date, or a ruleset without the option, behaves exactly as before,
and `remaining` may be left out when this is all a ruleset wants. Answering null (carry on) has no side effect, so a
ruleset may be asked every day, but it must not do anything irreversible just by being asked. The default
`ConfigRuleset::fewRemain()` ends the round at once, so this option is only useful with a class that answers for itself,
such as one that plays a finale over several days and ends the round later with `end_round` from `daily()`. The daily run
happens at midnight UTC, so the first question can come up to a day after the round crosses the line. A ruleset whose
finale needs K days should therefore set `days_left` to K + 1, which leaves it K full days when it is first asked.

**Late joiners.** `lateStart(EmpireState $state, int $day): EmpireState` runs after `newEmpire()` for every new empire
(not for a restart, which uses `restartState()`), so a ruleset sees the round's day without `newEmpire()` changing its
signature. `ConfigRuleset` applies `join.late`, and a class may start a late empire with more land, a smaller army or
anything else the state holds.

**Wording.** A round's end needs a `reason.<key>` line for each reason, plus `news.round_ended` (with `placed.declared`,
`placed.first`, `placed.shared` and `placed.none`), `error.join_closed` with `why.few`, `why.days_left` and `why.started`, and
`hall.winner`, and (for a family that ranks ties) `hall.shared`. A line `hall.ended.<reason>.<placed>` words how the round ended for the Hall of Fame (see above); the engine's default serves any reason.

**The Round page.** `/round` and `GET /api/v1/round` show the running round's settings, built from your config, so a
ruleset writes nothing for them beyond wording. A section is shown only when the ruleset uses its feature: `round` and
`pace` always, `season` for a round started with a season, `modifiers` for a round started with round modifiers,
`limits` when it sets attack, op, alliance or war limits, `features` always (each part of the game as on or off),
`events` with an `events` section, `join` with a `round.join` rule or in a tournament, `end` with `round.ends_on_day`,
`round.end.remaining`, `round.end.days_left` or a round goal, and `defeat` with a way to fall. The sections come in that order, `season` first.
Every line is a language key a ruleset may override: a section's title `round.section.<key>`, an optional
note under it `round.note.<key>` (none by default), a row's label `round.row.<key>`, a value's wording
`round.fmt.<key>`, `round.on` and `round.off`, the parts of the game `round.feature.<key>` and what protection blocks
`round.block.<key>`. Item names (a resource, an attack type, an op) come from the usual `name.<key>`,
`attack_type.<key>` and `op.<key>`. The `modifiers` section lists the round modifiers the round was started with,
`season` (first on the page) shows the season, `events` shows the game year and the events that have struck (the
`events` section above), and `end` shows the goal (see below).

### Switching off alliances, aid and messages

Three parts of the game are on unless a ruleset says otherwise. A game for solo racers may turn them all off; a
street-food game has no alliances; a game of gods has no aid.

```php
'diplomacy' => ['alliances' => false, 'aid' => false],
'messages'  => ['players' => false],
```

| Setting | Off means |
|---------|-----------|
| `diplomacy.alliances` | No alliances. The Alliance section of the Diplomacy page (founding, invitations, members and the alliance table) is gone, and so are the forms; a post to one of their actions is a 404. `AllianceService` refuses every action with `alliances_off`, as do the API's `create_alliance`, `invite`, `join_alliance`, `decline_invite`, `leave_alliance` and `remove_member`. `GET /api/v1/me` leaves out `alliance`. No alliance is ever seen: nobody is allied, so the ally rules (no attacks, no hostile ops, no war on an ally) do not apply, the target list marks no ally, and the Hall of Fame and the final standings have no alliance category, no tag and no Alliance column. `diplomacy.alliance_size` is ignored, and the Round page shows no alliance size. An alliance an earlier setting left in the database is hidden and not used, and returns if the switch goes back on |
| `diplomacy.aid` | No aid. The Send aid section of the Diplomacy page is gone and so is its form (a post is a 404). `DiplomacyService::sendAid()` and the API's `send_aid` refuse with `aid_off`, before anything else is checked. Treaties still work, and a treaty type's own `aid` flag then means nothing |
| `messages.players` | Players cannot write to each other. `Core\Messages::send()` and `reply()` refuse with `messages_off`, as do the API's `send_message` and `reply_message`; the Messages page has no New message form and a conversation no Reply form (a post to either is a 404). What is not between players stays: the game's own notices (and system mail such as a round ending) still arrive, the inbox, the unread count and `unread_messages` in `me` work as before, and a conversation from before the switch can be read and deleted. The setting is read by the family's game, which gives it to the family-neutral `Core\Messages` with `allowPlayers(bool)`, so a Saga or Traders game may turn it off the same way |

The pages and the API show it: the Round page's Features list has a row each for Alliances, Aid between partners
(on only while a treaty type allows aid too) and Messages between players, each On or Off, and wording keys
`round.feature.alliances`, `round.feature.aid` and `round.feature.messages`. The API keeps the actions in its list and
answers them with the error key and `error.<key>` wording (`alliances_off`, `aid_off`, `messages_off`). Each switch is
also a round modifier: `no_alliances`, `no_aid` and `no_messages` (see below) turn it off for one round.

**Views.** The Messages page (`empire/messages`) and a conversation (`empire/message`) get `$canWrite`, false when
players may not write; a ruleset that replaces either view should hide its compose and reply forms when it is false.
The Diplomacy view gets `$alliancesOn`, and `$aidTypes` is empty while aid is off.


### Nations: elected leaders and relations between alliances

`diplomacy.nations` is an optional section, off unless `enabled` is true. Without it an alliance is led by its founder and the lead
passes to the member who joined first when the leader leaves, and alliances have nothing to do with each other.

```php
'diplomacy' => ['alliance_size' => 5, 'nations' => [
    'enabled' => true, 'leader_title' => 'steward', 'election' => 'vote', 'term_hours' => 168, 'vote_hours' => 24,
    'win' => 'plurality', 'tie' => 'incumbent', 'no_confidence' => 0.5, 'relations' => true,
]],
```

| Key | Default | Meaning |
|-----|---------|---------|
| `enabled` | false | Turns nations on (needs `diplomacy.alliances`). Every other key is optional |
| `leader_title` | null | The word for the leader on the Diplomacy page, in news and in refusals; null uses the language's `term.leader` ("leader"). A word of up to 32 characters |
| `election` | `vote` | `founder`: no elections, the founder leads and the lead passes by joining order. `vote`: members stand and vote, each once per election (a later vote replaces the earlier while it is open) |
| `term_hours` | 168 | Hours a leader holds the lead before a `term` election opens; null for no term (then only a vacancy or a motion calls an election). Whole hours, at least 1 |
| `vote_hours` | 24 | Hours an election stays open. It closes early for nobody; the timed task `elections` (every minute) closes it |
| `win` | `plurality` | `plurality`: the candidate with most votes wins. `majority`: needs more than half of the alliance's members, else the election `failed` and the leader stays |
| `tie` | `incumbent` | Who wins a tie: the sitting `incumbent` (if tied), the candidate with the higher `networth`, or the member who has been in the alliance longest (`oldest`); a tie still open goes to the lowest empire id |
| `no_confidence` | null | null: no motions of no confidence. A number above 0 and up to 1: the share of the members (at least one) whose motions call a `confidence` election |
| `relations` | true | Leaders may set wars and treaties between alliances. false keeps elections but gives alliances no dealings with each other |

An election needs at least two members. A `term` election lists the sitting leader as a candidate; with no votes cast the leader stays
(`kept`). Only members' votes for members who stand count, and a member who leaves takes their vote and candidacy away. A leader who leaves
starts a `vacancy` election (the member who joined first leads until it closes). A new term starts whenever an election closes.

Relations reuse the `diplomacy` rules: a war counts against `max_wars` and is ended by its declarer, and a treaty is one of the ruleset's
`treaties` types (its `binding_hours`, and `requires` to upgrade one into another), offered by one leader and accepted by the other. A war or
treaty between alliances applies to every member, at once, through `DiplomacyService::atWar()`, `treatyBetween()` and the hostile-action check, so
a member who joins is covered and one who leaves is not. A treaty between two empires comes first. Between alliances only the treaty's
protection and `aid` count; its `defend`, `covert`, tribute and modifiers stay with treaties between empires. Relations end when an alliance closes.

The Diplomacy view gets `$nationsOn`, `$votingOn`, `$relationsOn`, `$leaderTitle`, `$nation` (the same as the API's `nation`),
`$electionHistory`, `$relations` and `$relatable` (the other alliances a leader may deal with). The language has `term.leader`,
`kind.term`, `kind.vacancy` and `kind.confidence`, the `news.election_*` and `news.alliance_*` texts, `done.<action>` for each new action and
the new `error.<key>` texts (`nations_off`, `relations_off`, `no_election`, `already_standing`, `not_standing`, `no_confidence_off`,
`motion_filed`, `election_open`, `leader_motion`, `same_alliance`, `no_such_alliance`, `alliance_not_at_war`). The `alliances` table
has a nullable `home_server`, unused until play between servers is built.

### Group attacks

`combat.group` is an optional section, off unless `enabled` is true. Without it every attack is one empire's own. With it, allies pool
their armies: a member of an alliance opens a group attack on a target, allies commit units to it within a window, and it is fought once.

```php
'combat' => [/* ... */ 'group' => [
    'enabled' => true, 'types' => ['raid', 'march'], 'window_minutes' => 30, 'min_members' => 2, 'max_members' => 3,
    'partners' => false, 'nations' => true, 'nation_target' => 'strongest', 'share' => 0.8, 'turns' => null,
    'launch_early' => true, 'cancel' => true,
]],
```

| Key | Default | Meaning |
|-----|---------|---------|
| `enabled` | false | Turns group attacks on (needs `diplomacy.alliances` on). Every other key is optional |
| `types` | null | The attack types that may be grouped; null: every type that sends units (a `battle`), goes at once (no `travel_minutes`) and targets empires. A list must name only such types: an attack type with a `travel_minutes` (an army that is on its way for a while) cannot be a group attack, since a group fights at once when it launches and the schema refuses it in `types`; with `types` null such a type is left out |
| `window_minutes` | 60 | Minutes a group stays open for joining, from the moment it is opened; the timed task `group_attacks` (every minute) launches it when the window is over |
| `min_members` | 2 | Fewest empires in a group for it to launch (the opener may launch early only with this many); at the end of the window fewer than this calls it off and everyone's units go home |
| `max_members` | null | Most empires in one group (at least `min_members`); null for no limit |
| `partners` | false | Treaty partners of the opener may join as well as members of its alliance |
| `nations` | false | An enemy alliance may be the target (needs `diplomacy.nations` enabled); false: a group attacks one empire |
| `nation_target` | `strongest` | With an alliance as the target: `strongest` fights its strongest empire, once; `each` fights its empires in turn, strongest first, while the pool keeps winning and has units left |
| `share` | 0.8 | A number above 0 and up to 1: the share of its proportion of the gains each member keeps. The defender loses all the battle takes; the rest is not given to anyone, so a group's spoils are smaller than a lone attack of the same pool, as the price of a safe, joint attack |
| `turns` | null | Turns joining or opening costs (a whole number from 0); null: the attack type's own cost. An attack type's resource cost and what it consumes are paid on joining as well |
| `launch_early` | true | The opener may launch once `min_members` are in |
| `cancel` | true | The opener may call the group off while it is open |

**Units.** The units a member commits leave home when it opens or joins, as a dispatched attack's units do, and are held in the group
(`group_attack_members`), so they cannot be sent to another attack, committed to another group or trained away. An empire is in one group at a
time. Leaving, being dropped, a call-off or a fall (`Defeat`) returns them; the turns and costs paid are not refunded.

**Checks.** At opening and joining the member must pass the checks of an attack of its own against the target (`CombatService::check()`:
self, protection, war or treaty, range and reach, the daily caps), and may join only if it is in the alliance of the opener (or a treaty
partner with `partners`). At the launch every member and the target are checked again; a member who may not fight now (it made peace with the
target, is protected again, left the alliance, is out of attacks for the day) drops out with its units back and a `group_dropped` news item,
and if fewer than `min_members` remain the group is called off (`group_failed` to each). A fallen target or a closed target alliance cancels it.

**Fight and shares.** The remaining units are pooled and fight the defender as one attack of the group's type, with the opener's modifiers (or
the first member's, should the opener have dropped out), against the defender and any treaty partners who defend it, by the ruleset's
`fight()` as ever. The attackers' losses are shared per unit type by what each committed (largest remainders), and the gains and costs of
the outcome by committed strength (Σ units × attack) times `share` for gains, rounded down. The repeat-gain rule counts the most repeats any
member has on the target. A group counts as one attack for the daily caps. Each member gets its own report (with the `group` details), news
(`group_result`) and the defender is told who attacked (`attacked`, `attack_held`, `attack_destroyed`). The `empire.attack_resolved` hook runs
once per member with an extra `group_id`.

**Round end.** A computer player never ends a round, so a group is held to that rule. A battle that ends the round (a goal, a conquest, the last
empire standing) does so for a group the task launches when at least one person fought in it, just as it does for an attack that arrives: the group
is that person's play. When every member left at launch is a computer player and the launch would end the round, the whole launch (every battle of
an `each` nation target included) is taken back and the group is called off instead: every member's units go home (turns and costs are not
refunded, as for any call-off), the members are told with `group_failed` and the reason `why.round_end`, and the round goes on. A computer
player's own `launch_group_attack` is refused with `computer_ends_round` and the group stays open.

A game on the `WorldCalendar` turn model has no group attacks, and neither does a type with `travel_minutes`, an op or
an attack without a battle. The layout section key is `war.group`. The language needs `news.group_*`, `why.*`,
`done.*_group_attack` and `error.group_*` texts (the engine's `lang/engine/en.php` has them). The migration
`empire/0023_group_attacks.sql` adds `group_attacks`, `group_attack_members` and `attacks.group_id`, and the `server`
columns are nullable and unused until play between servers is built.

### Round modifiers

A round modifier changes the ruleset for one round. The admin ticks any of them when starting a round, and a round that
starts on its own takes the ones named in the server's `rounds.modifiers` setting (keys split by commas, in
`config/local.php` or on the admin Settings page, which checks them). The choice is stored with the round
(`rounds.settings`, `{"modifiers": ["harvest", "fast"]}`, in the order they apply) and holds until it ends. A ruleset's
own are its `round_modifiers` section: key (a short lowercase word) => a definition.

| Key | Meaning |
|-----|---------|
| `name`, `description` | Required: what the admin and the Round page show (1 to 64 and 1 to 300 characters) |
| `set` | Config path => the value to put there. The path must exist (a typo is refused, not added; the engine's own `no_alliances`, `no_aid` and `no_messages` are the exception, since a switch that is on is usually left out of the config), and a number, text or flag stays one, a list stays a list |
| `scale` | Config path => a factor above 0 for a number there: a whole number stays whole (rounded), any other is rounded to six places |
| `off` | A list of optional sections or keys to remove (`bank.interest`, `ops`, `autoplay.0`). The path must exist |
| `modifiers` | Round-wide modifiers every empire gets: multipliers (`production.food` => 1.5) that multiply with the race's and the buildings', and `+` bonuses (`+turns` => 2) that add. They are in `modifier()` and `bonus()` and shown on the bonuses list (the empire page and the API's `modifiers`) as the source `round:<key>`: kind `round`, key `round:<key>`, with the modifier's `name` |

A path is dotted keys from the top of the config (`pace.turns_per_day`, `units.knight.cost.gold`). A key that holds a
dot, such as the modifier `decay.food`, is found as it is (`races.elf.modifiers.production.food`), and a list entry is
its number (`autoplay.0`). `key`, `name`, `tagline`, `family`, `version`, `class`, `turn_model`, `round_modifiers`,
`round_goals` and `seasons` are not paths a modifier may change. One modifier applies its `set` first, then its `scale`,
then its `off`, and several apply in the order they are listed in (the ruleset's own first, then the engine's).

**Checks.** The engine's `RoundModifiers::apply()` puts the choice on the config before the ruleset is built, so a
ruleset's own classes, which read their config, see it too. The result goes through the same `RulesetSchema` as the
package's config, and a modifier may not add or remove an item key, that is, a key in `resources`, `land.types`,
`units`, `buildings`, `jobs`, `meters`, `races` or `empire_settings` (an empire's stored state is keyed by them). Each
modifier of a ruleset's own is applied to the config alone when the ruleset loads, and the ruleset is refused when one
does not work (`round_modifiers.harvest does not work on its own: ...`). The set the admin chooses is applied together
when the round starts, so two that fit alone but not together (turns a day scaled past its limit) are refused before the
round begins, with the reason. The applied config lists the choice as `round_active` and keeps the package's config as
`round_base`, so a running round's ruleset still knows what a round could start with.
`ConfigRuleset::withRoundModifiers()` is the same for a ruleset object.

**The engine's own** are in every game where they make sense and work with the config (one that does not is not
offered). Their words are lang `round_modifier.<key>` (the name) and `round_modifier_desc.<key>` (for `fast` and `slow`,
`round_modifier_desc.<key>.<turn model>` first), which a ruleset words in its own lang file.

| Key | Effect |
|-----|--------|
| `fast`, `slow` | The pace twice as quick or half as quick; the two together are refused. DailyTurns: `turns_per_day` and `max_turns` x2 (x0.5), so turns come twice as often and twice as many are kept. ContinuousWithActions: `tick_minutes` and `turn_minutes` x0.5 (x2), the same production in each tick and twice as many ticks, and `action_turns_per_day` and `max_action_turns` x2 (x0.5). WorldCalendar: `day_minutes` x0.5 (x2), so a game day passes twice as fast and each empire still plans `actions_per_day` in it. Starting turns and protection are not scaled |
| `peaceful` | Attacks, ops and raiders off: `attack_types`, `ops`, `op_limits`, `op_groups`, `raiders` and `combat.group` (group attacks) are removed, with the `against.<type>`, `covert.<group>` and `magic.<group>` modifiers that named them. Offered where the ruleset has attack types, ops or raiders |
| `no_trade` | Trade and markets off: `trade` (player listings and deals) and `market` (the world market). The land market stays. Offered where the ruleset has either |
| `no_alliances` | Alliances off: sets `diplomacy.alliances` to false (the key is made when the config leaves it out) and removes `combat.group` (group attacks need alliances). Offered while alliances are on |
| `no_aid` | Aid off: sets `diplomacy.aid` to false. Offered while aid is on and a treaty type allows it (`aid`) |
| `no_messages` | Messages between players off: sets `messages.players` to false. Offered while players may write to each other |

A ruleset takes one away by setting its key to `false` (`'round_modifiers' => ['fast' => false]`). It changes one by
defining a modifier of the same key, with its own words and its own `set`, `scale` and `off`, and the engine's is then
not used, the same way a ruleset's lang and views override the engine's. Add-ons that need a built-in to fit better (say
`peaceful` leaving ops for a ruleset whose raids are an op) define their own `peaceful`.

**The Round page** lists the round's modifiers in a `modifiers` section after `pace`, each with its name and
description (`round.section.modifiers` and `round.note.modifiers` word the section); every other section already
shows the modified numbers. The admin dashboard lists them for the running round.

### Round goals

A goal gives a round a way to be won besides the highest score at the date. The admin picks one when starting a round
(with its number, for a first-to goal), and a round that starts on its own takes the server's `rounds.goal` setting
(`key`, or `key:target` for a first-to goal). The choice is stored with the round as a copy (`rounds.settings`,
`{"goal": {"key": "hoard", "measure": "resource.gold", "kind": "first_to", "target": 5000}}`), so the round keeps its
goal if the ruleset changes later. A ruleset's own are its `round_goals` section: key (a short lowercase word) => a
definition.

| Key | Meaning |
|-----|---------|
| `name`, `description` | Required: what the admin and the Round page show (1 to 64 and 1 to 300 characters) |
| `measure` | What is counted: `score`, `networth` (needs a `networth` section), `land`, `population`, `military`, `resource.<key>`, `unit.<key>`, `building.<key>` (a key of the ruleset) or a key of `ranking_columns` |
| `kind` | `first_to`: the round ends at once when an empire reaches the target, and that empire wins. `best`: the round runs to its date and the standings are ranked by the measure instead of score |
| `target` | A first-to goal's default number (the admin may change it; a whole number from 1 to 1000000000000). A `best` goal has none |

A first-to goal takes any measure. A `best` goal takes only what the rankings can sort by: `score`, `networth`, `land`,
`population` or a ranking column. A first-to goal is checked for the saving empire after each save (one comparison). An
empire that reaches the target ends the round with the reason `goal` and is its winner, in the news, the Hall of Fame
(category `winner`, with `details.goal`) and the results. When two empires reach it in one save, the one furthest past
it wins. A `best` goal also sets the default order of the rankings and the Hall of Fame's `empire` category (`ranked_by`
names the measure), and each standing's `details.goal` has `key`, `kind`, `measure`, `target` and `value`.

**The engine's own** are `first_land` (land, first to a number the admin sets) and, in a ruleset with a `networth`
section, `first_networth` and `best_networth`. Their words are lang `round_goal.<key>` and `round_goal_desc.<key>`,
which a ruleset words in its own lang file. A ruleset replaces one by defining a goal of the same key and hides one with
`false`. The ruleset is checked when it loads (`round_goals.hoard.measure ...`).

### Seasons and tournaments

A season is a ready-made round: its length, its modifiers and its goal, with a name. The admin picks one on the start
form, or the server's `rounds.season` setting does for rounds that start on their own. A season replaces the length,
modifiers and goal that the admin or `rounds.days`, `rounds.modifiers` and `rounds.goal` would give, and a round started
without a name takes the season's. The round is labelled with it (`rounds.settings`, `{"season": {"key": "cup", "name":
"The cup", "tournament": true, "signup_hours": 6}}`). A ruleset's own are its `seasons` section: key => a definition.

| Key | Meaning |
|-----|---------|
| `name` | Required, 1 to 64 characters; `description` is optional (up to 300) |
| `days` | The round's length (1 to 365). Required unless the ruleset sets `round.ends_on_day` |
| `modifiers` | The keys of the round modifiers the season uses (the engine's too). Checked together, so `fast` and `slow` are refused, and the ruleset class may refuse them |
| `goal` | `key` (a round goal) and `target` (a first-to goal's number; the goal's own default when left out) |
| `tournament`, `signup_hours` | `tournament` => true makes the round a tournament, with a sign-up window of `signup_hours` (1 to 720). `signup_hours` needs `tournament`, and a tournament needs it |

**A tournament** is created to start `signup_hours` from now, and ends `days` after that start. During the sign-up
window players found their empires and nothing else runs. The pages and actions stay closed. No turns, ticks, nightly
runs or markets run, and no clock or protection starts. An empire's clocks, turns and protection begin at the start, so
everyone starts equal (a ruleset's `lateStart()` and `round.join.late` are not applied). Nobody joins after the start
(`join_closed`, the reason `started`), and nobody starts again after a fall (`restart_off`). A tournament ends like any
round: at its date, by a first-to goal or a declared winner. Brackets and leagues are not built.

**Checks.** The ruleset is checked when it loads (`seasons.cup.goal.target ...`), which covers each season's modifiers,
together, and its goal. The season is checked again when the round starts, through `chooseRoundModifiers()`, so a
ruleset class that refuses a set of modifiers (`bad_round_modifiers`) refuses a season that uses them, and a season it
refuses is not offered on the start form. `chooseRoundGoal($key, $target)` and `chooseSeason($key)` return what the
round will store, or throw `InvalidArgumentException` (`InvalidRoundSeason` for a season).

## Wording

Pages never print English the engine made up: tick events, news and refusals are language keys, worded in
`lang/engine/en.php`. The ruleset's `lang/en.php` returns an array that overrides any of those lines and names its
items, so each game speaks in its own voice. An item's name is looked up as `<kind>.<key>` (`action.farm`,
`building.farm`), then `name.<key>`; without either it shows as its key, capitalised. Hearthvale's
[`lang/en.php`](../rulesets/hearthvale/lang/en.php) names every item it has.

## Names for things and pages

The engine's own words for the things a player rules and for its pages are language keys too, so each ruleset can call
them what its game calls them. Admin pages keep the engine's own names; a ruleset that renames nothing reads exactly as
before. A name is a line in the ruleset's `lang/en.php` (or any other language's file); a line it leaves out keeps the
engine's word.

| Key | Engine's word | Where it shows |
|-----|---------------|----------------|
| `term.empire`, `term.empires` | empire, empires | what a player rules: headings, labels, buttons and the sentences of pages, news and refusals |
| `term.alliance`, `term.alliances` | alliance, alliances | the alliance sections of the Diplomacy page, the Hall of Fame, news and refusals |
| `term.treaty`, `term.treaties` | treaty, treaties | the treaty sections, the Day plans page, news and refusals |
| `term.leader` | leader | the head of an alliance when nations are on and the ruleset sets no `leader_title`: the election, the Diplomacy page and news (see "Nations") |
| `term.land` | land | the land as a whole, a mass noun: the Land heading, the land market, "Free land", "Land won", the Land column, "no land market", "First to the land" |
| `term.acre`, `term.acres` | acre, acres | the unit of land: "300 acres for sale", "Bought 5 acres of Plains", the Acres label and column; one takes the singular, any other count the plural |
| `page.empire` | `{Term.empire}` | the Empire tab and the page's name |
| `page.my_empire` | My `{term.empire}` | the top bar's link to the empire page |
| `page.your_empire` | Your `{term.empire}` | the title of the page while no round runs, and the tabs' label for screen readers |
| `page.found` | Found your `{term.empire}` | the sign-up form's title |
| `page.war`, `page.plans`, `page.diplomacy`, `page.market`, `page.bank`, `page.offers`, `page.messages` | War, Day plans, Diplomacy, Market, Bank, Offers, Messages | the tabs, the page titles and headings, and where one page names another |
| `page.actions` | Actions | the ruleset's own actions page; a ruleset's other action pages are `page.<page key>` too |
| `page.rankings`, `page.news`, `page.round`, `page.map`, `page.hall_of_fame` | Rankings, News, Round, Map, Hall of Fame | the top bar, the page titles and the places that name them |
| `page.tokens`, `page.preferences`, `page.privacy` | API tokens, Preferences, Privacy | the top bar, the page titles, and the footer's Privacy link |
| `term.character`, `term.characters` | character, characters | what a player runs in a Saga game: the core's `term.empire` and `term.empires` read as these there (see below) |
| `page.character`, `page.place`, `page.inventory`, `page.fight`, `page.fights` | Character, Place, Inventory, Fight, Fight log | a Saga game's own pages: the top bar, the page titles and the places that name them |
| `ranking.score`, `ranking.population`, `ranking.networth`, `ranking.title_points` | Score, Population, Net worth, Title points | the headings of the rankings table on the front page and the Rankings page, and `ranking.score` also heads the fallen table's score column; the Land heading is `term.land`, and a ranking column's own heading is `ranking.<key>` |
| `ranking.fallen.fate`, `ranking.fallen.cause`, `ranking.fallen.when` | Fate, Cause, When | the headings of the fallen empires' table below the rankings |

Terms are lower case, singular and plural, as they stand in a sentence ("realm", "realms"). A text names one with
`{term.empire}` (as written), `{Term.empire}` (first letter a capital), `{a_term.empire}` ("a realm", "an empire": the
article follows the word) or `{A_term.empire}` (the same at the start of a sentence), and a page with `{page.war}`. The
engine's sentences already do, so renaming `term.empire` to "realm" turns "You have no empire in this round yet."
into "You have no realm in this round yet.", and `page.empire` and `page.my_empire`, which are built from it, follow
("Realm", "My realm"). A ruleset's own lines may use the same names. A name a player typed (an empire's name, a
message) is never read as one.

A parameter's wording takes an article the same way: `{a_type}` and `{A_type}` (at the start of a sentence) put "a" or
"an" before what `{type}` would print, name lookup included, so "struck {target} with {a_type}" reads "with an
Arrow storm". `{a_<param>}` works for any parameter a sentence has, unless a parameter is itself called `a_<name>`,
which is printed as it is.

**Land and acres.** `term.land` is the land as a whole and `term.acre`/`term.acres` the unit it is counted in, so a game
about planets sets `term.land` => `planets`, `term.acre` => `planet` and `term.acres` => `planets`; set all three.
Wherever the engine prints a count it picks the word by the number, the singular for exactly one and the plural for any
other ("1 planet", "5 planets", "0 planets"). A text does the same with `{term.acre:acres}`: the word after the colon
is the parameter that holds the count, and the plural is `term.` plus the singular's name with an s (`term.acres`), so a
ruleset that renames the unit sets both keys. The engine's sentences read the same with a singular or a plural
word for the land ("You settled your new planets"). What stays: the names of the land types (`land_type.<key>` or
`name.<key>`, "Plains"), the ruleset's own lines, the API's `acres` and `land` fields and every config key, and the
admin pages.

**Treaty types are named in full.** The engine's treaty sentences print a type's name on its own, with the article
where the sentence had one ("signed {a_type}", "ended its {type} with {other}"), and add no `{term.treaty}` after
it. A ruleset therefore names each type as it should read: `name.peace` => `Peace treaty`, `name.pact` => `Shield
pact`, `name.fealty` => `Oath of fealty`. Where a sentence names the treaty on its own ("End the treaty first") it
still says `{term.treaty}`. A ruleset that overrode those sentences to stop the name and the word doubling can drop its
overrides.

**Sides in an Orders game.** An Orders ruleset names its players' side with `term.side` and `term.sides`, and the core's
pages (the front page's "Go to your ..." button and Top list, the Rankings table, the sign-up and refusal texts) still
speak of `term.empire` and `term.empires`. So in the Orders family those two read as `term.side` and `term.sides`
unless the ruleset's own `lang/en.php` sets them: a house game that says `term.side` => `house` is not told "your
empire" by the core, and the capital letter and the article follow ("A house", "a house"). A ruleset that does set
`term.empire` keeps its word. The fallback is a data file, `lang/family/<family>.php` (term key => the key it reads as; the
Empire family has none), which `Lang` applies when the ruleset is loaded, so a view never names a family. The Saga family has
one too: there `term.empire` and `term.empires` read as `term.character` and `term.characters`.

The Hall of Fame follows the same words: an Orders round's list is headed `hall.side` ("Top {term.sides}", so "Top houses"), its
score column carries `ranking.score` like the Rankings page, and a past round is worded with the ruleset it was played with. A
round's final standings leave out the Land column when no side has any. The
admin dashboard's round box reads `family.<family>.round_clears` (`family.orders.round_clears` names the sides, their units,
orders and reports, and the map; `family.empire.round_clears` keeps the Empire wording).
The Map, Navigation and Computer players pages of the admin call a player's place `family.<family>.thing` (and `.things`): the
ruleset's side term in an Orders game, "character" in a Saga game and a plain "empire" in an Empire game.

**Founding, notices and the front page.** A few sentences of the Empire pages and the front page are lines a ruleset can reword
when "realm" is not its word for what a player runs. `done.found` is the flash after founding (`{name}`), `found.intro` the line
above the founding form (`{round}`), `found.name_label` the label of the name field, `found.submit` the button,
`found.tournament` the notice above the form while a tournament's sign-up is open (`{round}` and `{starts}`, a date with its
time zone) and `found.waiting` the waiting page's paragraph (`{round}`, `{starts}` and `{wait}`, how long until the start).
`messages.realm` is who the game's notices come from, `messages.empty_notices` the line on the Messages page while a game
without player messages has sent none, `messages.notices_only` the note that players cannot write to each other, and
`supply.left` (`{left}`) the note under a unit's cost when its daily supply is limited. `home.forging` is the front page's
line for a ruleset that is not a whole game yet (any family), and `home.signup` the Empire front page's sign-up button. The
engine's lines say "realm" by default, so a game whose empires are something else rewords these, and `news.founded` that
announces a new empire, to match.

The engine's wording is English, so a language with different grammar words its own sentences in its own file. A list the
engine joins into a phrase (the sides of a standoff in a turn report, or the sides that share first place in the Hall of
Fame: "A, B and C") takes its joining word from `word.and`, which a language with another word sets in its file. The names
of the ruleset's own items (`name.<key>`) are worded as before, and the words the engine does not rename (round, turn,
score) stay the engine's.

The player views never print one of these names as plain text. A test (`NamesTest`) reads the engine's values for
`term.*` and `page.*` and fails when a view under `src/Views` (the admin pages and the installer excepted) prints one as
a literal, so a new view cannot bring a hard-coded one back. A ruleset's own template that replaces an engine one should
use `$lang->term('empire')`, `$lang->term('empire', true)`, `$lang->aTerm('empire')`, `$lang->counted($n, 'acre')` and
`$lang->page('war')` the same way.

## Navigation

The top bar of the player pages is built by `Core\Navigation`. Each link has a key, which is how a ruleset or the admin
hides, orders and (for its own links) adds it:

| Key | Link | Seen by |
|-----|------|---------|
| `rankings`, `news`, `round`, `hall_of_fame` | Rankings, News, Round, Hall of Fame | everyone |
| `map` | Map (`/map`), after Round | everyone, only when the ruleset has a `map` section |
| `module:<name>` | the links a module adds with the `nav.links` hook (see [MODULES.md](MODULES.md)); all of one module's links share the key | everyone, unless the module decides otherwise |
| the key of a link the ruleset adds | see `links` below | its `audience` |
| `empire` | My empire (`/empire`) | signed-in players |
| `tokens`, `preferences` | API tokens, Preferences | signed-in players |
| `privacy` | the footer's Privacy link | everyone; it can be hidden but has no place in the bar, so `order` refuses it |

The engine's order is the one in the table, with the modules' and the ruleset's links between `hall_of_fame` and
`empire`. The sign-in, sign-out and admin controls are not links of the bar: they always follow it. An Orders or a Saga game
has no empire page, so it hides the `empire` link and puts links of its own in front of the ruleset's (`orders` and `reports` for
Orders; `character`, `place`, `inventory` and `fights` for Saga, worded as `page.<key>`); a link of the ruleset with the same key
takes the place of the family's. Those two families' schemas check only the shape of the `navigation` section for now. A ruleset's
`navigation` section:

| Key | Meaning |
|-----|---------|
| `hide` | A list of keys left out of the bar |
| `order` | A list of keys that come first, in this order; the links it does not name follow in the engine's order. A key with no link (a module that is not installed) is ignored |
| `links` | The ruleset's own links, at most 12, each with `key` (a new short lowercase key, not an engine key), `label` (a language key, worded in the ruleset's lang file; without a line there it shows as the capitalised key), `path` (a path on this site starting with one `/`, or an `https://` address with a host, no sign-in details, no spaces or quotes, up to 255 characters) and `audience` |
| `links[].audience` | Who sees the link: `all` (the default), `players` (signed in), `empire` (signed in, with an empire in the running round: `FamilyGame::hasEmpire()`) or `admin` (the admin signed in) |

An `https://` link has `rel="noopener noreferrer"` and opens in the same window, like the others. A link to a game page
(the My empire link, a module's link, a ruleset link to `/empire/war`) is printed at the ruleset's path for it (see
"Paths"), while the keys, `hide`, `order` and the pages-off check go by the engine path. A link to a page of the game
that the ruleset does not use is left out whatever the section says. Such a page is one that `FamilyGame::pagesOff()`
lists, which for the empire family means the War page without attacks, covert ops or orders, Day plans without a
calendar, the Market without a world market or player trade, the Bank and Offers without those features, and Actions
with no action of the ruleset's own (these have no tab either). The Diplomacy and Messages pages are never off: turning
off alliances, aid or player messages (see "Switching off alliances, aid and messages") takes sections and forms off
them, not the pages. The schema refuses an unknown key, a `hide` or `order` that names a key that does not exist
(`module:<name>` only needs a module's name), a duplicate or engine-named link key, a bad label, a path that is not a
path of this site or an `https://` address, and a bad audience.

The admin may override the ruleset's `hide` and `order` on the Navigation page (`/admin/navigation`, in the admin menu),
which shows every link with a Show box and a position, and the footer's Privacy link. Below them, while a module adds
links to the footer with the `footer.links` hook (see [MODULES.md](MODULES.md)), a Footer links table lists each such
module with a Show box and a position in the same way. The footer's list is kept apart from the bar's, and the ruleset's
section has no part in it. The choice is stored as the server setting `navigation` (JSON, `hide` and `order`, and
`footer_hide` and `footer_order` for the footer, in the `settings` table). It wins over the ruleset's choices (both
lists are replaced, while the ruleset's own links stay and can be hidden or moved) and can be undone with one button.
The Settings page's reset leaves it alone, and switching to another ruleset deletes it, since its keys belong to the old
one. The form takes the admin's session and the form token like every admin form.

```php
'navigation' => [
    'hide' => ['tokens'],
    'order' => ['round', 'rankings'],
    'links' => [
        ['key' => 'guide', 'label' => 'nav.guide', 'path' => 'https://example.org/guide', 'audience' => 'all'],
        ['key' => 'rites', 'label' => 'nav.rites', 'path' => '/empire/actions/rites', 'audience' => 'empire'],
    ],
],
```

## Paths

The empire family serves its game pages at fixed engine paths: `/empire` and everything under it, and `/messages` (with
`/messages/{id}`). The Orders family's are `/orders` (with `/orders/join`, `/orders/order`, `/orders/side-order` and
`/orders/rename` under it) and `/reports` (with `/reports/{turn}`). A Saga game's are `/character` (with `/character/create` and `/character/points`), `/place`
(with `/place/move` and the actions of the place), `/inventory`, `/fight` and `/fights` (with `/fights/{id}`); its schema checks the
shape of `paths` and not yet the keys. A ruleset may show them at its own paths with the
`paths` section, so that a game about street-food vendors has its Empire page at `/cart` and its Actions page at
`/cart/street`. Nothing set: every page stays where it was.

```php
'paths' => [
    'empire' => 'cart',
    'empire/actions' => 'cart/street',
    'messages' => 'mail',
],
```

- **Keys and values** are paths without a leading or trailing slash. A key is the start of one of the game's paths, in
  whole segments: `empire`, `empire/actions`, `empire/offers`, `messages` (it has no `{placeholder}`). A value is one or
  more segments of lowercase letters, digits and dashes, joined by `/`.
- **The longest key wins**, and the rest of the path follows unchanged. With only `'empire' => 'cart'`, `/empire/bank` is
  `/cart/bank` and `/empire/offers/12/accept` is `/cart/offers/12/accept`; with `'empire/actions' => 'cart/street'` too,
  `/empire/actions/rites` is `/cart/street/rites`, while `/empire/act/{action}` (which only starts with `empire/act`)
  still goes under `/cart`. A page you map by itself moves alone: `'empire/war' => 'fights'`.
- **What moves:** the game pages and their forms (the empire page and its tabs, the actions, the bank, the offers, the
  messages), every link and form on them, every redirect after a post, the top bar's My empire link, the front page's
  link and the notes under the header, the home page a signed-in player starts from, and the links a module or the
  ruleset's own `navigation.links` make to a game page. **What stays:** the core pages (`/`, `/rankings`, `/round`,
  `/news`, `/map`, `/hall-of-fame`, `/privacy`, sign-in and sign-up, `/account/...`), the admin, setup, the JSON API
  (`/api/v1`, see [API.md](API.md): it keeps its paths whatever the section says), the assets, and the pages of a module
  (`/m/<name>/`) or a ruleset class (`/r/<key>/`).
- **The old paths redirect.** With a map set, every default path the map moved still answers: a GET or HEAD gets a 301
  and a POST a 308 (so the method and the form are kept) to the new path, with the query string. A bookmark, an older
  template or an add-on that still writes `/empire/bank` keeps working. A page whose old path is another page's new path
  (two pages that swap) is not redirected: the new meaning wins.
- **The schema refuses** (naming the path, like every other section) a `paths` that is not a list of text to text; a key
  that is not the start of a game path, has a placeholder or a slash at either end; a value with another character, an
  empty segment or a slash at either end; a value whose first segment is one the engine uses (`account`, `admin`, `api`,
  `assets`, `cron`, `hall-of-fame`, `login`, `logout`, `m`, `map`, `module`, `modules`, `news`, `privacy`, `public`, `r`,
  `rankings`, `register`, `round`, `ruleset`, `setup`, `signup`, and the files the engine serves from its root such as
  `site.webmanifest`, `theme.css` and `webcron.php`; `GamePaths::RESERVED` is the list, and a test keeps it in step with
  the core's routes); and a map in which two game routes could answer the same request (two pages with one
  value, or a path under `/messages/{id}`). A path mapped to itself is allowed and changes nothing. A clash with a module's
  routes cannot happen: a module's pages are always under `/m/<name>/` and a ruleset class's under `/r/<key>/`, and `m` and
  `r` are reserved, so a ruleset with a bad map is refused when it loads and no module is ever shadowed.
- **A `back` field** in a form names the page the player returns to. The engine's own templates write it with the
  ruleset's path; the controller takes either that or the engine path (an older template's), checks it against the game's
  pages and redirects to the ruleset's path.

**For add-on authors.** Never write `/empire...` or `/messages...` in a template, a controller or a link of your own:
use the helper. Every template gets `$paths`, and `$paths->url('/empire/bank')` is the address of that page for the
running ruleset (a query string or fragment may follow, and an address that is not a game page is returned as it is):

```php
<a href="<?= e($paths->url('/empire/offers')) ?>">Offers</a>
<form method="post" action="<?= e($paths->url('/empire/act/pray')) ?>">
    <input type="hidden" name="back" value="<?= e($paths->url('/empire/actions/rites')) ?>">
```

In PHP, a module reaches it with `$this->module->gameUrl('/empire/bank')`, and anything with the game with
`$game->paths()->url(...)`. A ruleset's own pages (`/r/<key>/...`) and a module's are never renamed and need no helper.
A template that replaces an engine page and still writes the engine path keeps working through the redirects, but
every link or form that does costs the player a redirect.

## Layout and style

Every page is full width by default: the content fills the window with side padding, small panels sit side by side
in a grid, tables and forms take a row of their own, and running text (help, news, messages, the Privacy Policy) keeps a
readable line length. Phones get one column. A ruleset may change the width, arrange a page's sections in columns, and
ship a stylesheet. Admin pages ignore all of it and keep the engine's own width, layout and style.

### Sections

Each player page is made of sections with a stable key, `<page>.<section>`. A view wraps a section in
`$ui->open('empire.stores')` ... `$ui->close()` and prints the page's sections with `$ui->place('empire')`, which writes
each as `<section class="card" data-section="empire.stores">` (a small panel also has the class `panel`).
`Core\Sections::KEYS` is the list, and a test compares it
with the views, so a section cannot go missing from it:

| Page | Sections, in the engine's order |
|------|---------------------------------|
| `home` | `hero`, `titles`, `top` |
| `rankings` | `table`, `fallen`, `titles` |
| `news` | `list` |
| `round` | `season`, `round`, `pace`, `modifiers`, `limits`, `features`, `events`, `join`, `end`, `defeat` |
| `map` | `board`, `place`, `places` (a ruleset with a `map` section) |
| `hall_of_fame` | `latest`, `past` |
| `past_round` | `fame`, `standings` |
| `empire` | `since`, `report`, `overview`, `settings`, `settle`, `stores`, `pools`, `turns`, `bonuses`, `land`, `buildings`, `debt`, `workers`, `forces`, `news`, `abdicate` |
| `war` | `outcome`, `recent`, `reports`, `targets`, `calendar`, `attack`, `group`, `outgoing`, `camps`, `ops`, `books`, `expeditions` |
| `diplomacy` | `waiting`, `recent`, `alliance`, `treaties`, `wars`, `aid` |
| `market` | `waiting`, `recent`, `world`, `players`, `deals` |
| `bank` | `accounts`, `holdings` |
| `offers` | `list` |
| `actions` | `list`, `waiting` |
| `messages` | `list`, `new` (the inbox), `thread`, `reply`, `delete` (one conversation) |
| `plans` | `planned`, `plan` |
| `tokens` | `new`, `list` |

A section appears only when the page has something to show there (a game with no pools has no `empire.pools`). The
page's heading, its tabs and the outcome of the last action stay above the sections. The pages for founding an empire,
sign-in and sign-up, the Privacy Policy, errors and the admin pages have no sections.

### The `layout` section

```php
'layout' => [
    'width' => 'wide',
    'pages' => [
        'empire' => [
            'columns' => 2,
            'proportion' => '2:1',
            'place' => [
                'main' => ['empire.since', 'empire.report', 'empire.overview', 'empire.land', '*'],
                'side' => ['empire.stores', 'empire.pools', 'empire.bonuses'],
            ],
        ],
    ],
],
```

| Key | Meaning |
|-----|---------|
| `width` | `narrow` (48 rem, for a text-heavy game), `normal` (1000 pixels, the old width), `wide` (1400 pixels) or `full` (the whole window, the default). Each is a class of the engine's stylesheet (`w-narrow`...), not an inline value |
| `pages` | Page => settings, for a page with sections (the first column of the table above). A page not named keeps the engine's grid |
| `pages.<page>.columns` | 1 to 3 (default 1). On a phone the columns stack into one, in the order below |
| `pages.<page>.proportion` | The columns' widths, from a fixed set: for 1 column `1`; for 2: `1:1` (the default), `2:1`, `1:2`, `3:1`, `1:3`; for 3: `1:1:1` (the default), `2:1:1`, `1:2:1`, `1:1:2` |
| `pages.<page>.place` | Column => the section keys of that page it holds, in order. The columns are named `main`, `side` and `extra`, as many as `columns` says |

A section the layout does not name goes in `main`, in the engine's order. The sections named for `main` come first, in
the order written, then the others; put `*` in the list (once, only in `main`) where the others should go instead, as
above, so notices stay at the top. A section a later engine release adds is not named by any layout written before it,
so it appears in `main` and never goes missing. A named section the page does not have (a game with no pools) is
skipped, and a column with nothing in it is left out. A section is named once on a page.

The engine does the arranging on the server: the sections are printed in their final order inside `<div class="columns
cols-2 p-2-1"><div class="column main">...</div><div class="column side">...</div></div>`. No inline style and no CSS
`order` is involved, so the Content-Security-Policy still forbids inline styles. A phone, whose CSS makes one column of
it, shows the sections in the order of the page: `main`, then `side`, then `extra`. The schema refuses an unknown key
(`layout.colour`), a width that is not one of the four, a page with no sections, `columns` outside 1 to 3, a proportion
the number of columns does not allow, a column the page does not have, a section key that is not a section of that page,
a section named twice, and a `*` anywhere but once in `main`.

### Its own stylesheet

A package may hold `assets/style.css`. The engine serves it at `/ruleset/assets/style.css?v=<hash>`, where the hash is
the first 12 hex digits of the file's SHA-256, so a cache in front of the site (Cloudflare keeps files for hours)
fetches it again as soon as the file changes. The layout links it after the engine's `site.css` on every player page
(never on an admin page). The route serves one file per name from the running ruleset's `assets/` folder: letters,
digits, dots, dashes and underscores, no sub-folders, and only the extensions the engine knows. Those are `.css`
(`text/css`) and the images a theme's background may be, `.png`, `.jpg`, `.jpeg`, `.webp` and `.gif`, each with its own
image type. Never `.svg`: it is a document that can carry script, which would run on the site's own origin if someone
opened its address. The engine adds `X-Content-Type-Options: nosniff` to every answer. Any other name, a file that is
not there and anything that leads out of the folder is a 404. The file is part of the package. Because the policy allows only
`'self'` styles, a stylesheet works with no inline styles, and it should not use `@import` or `url()` to other sites. A
theme's stylesheet and background image come through the same route ("Colours and themes" below).

## Colours and themes

A ruleset may give the game its own colours and offer players a choice of looks. The engine's stylesheet already reads
its colours from CSS variables (`--bg`, `--panel`, `--line`, `--text`, `--muted`, `--accent`, `--ok`, `--bad` and
`--warn`) and its font from `--font`, and a theme sets some of them. Everything is data in `config.php` and the package,
with no class to write and no inline style, so the Content-Security-Policy still forbids inline styles. Admin pages
ignore all of it and keep the engine's own colours.

```php
'theme' => ['font' => 'humanist'],                 // what every theme starts from (or the one theme, with no `themes`)
'themes' => [
    'hearth' => ['colors' => ['bg' => '#1b1612', 'panel' => '#2a221b', 'text' => '#efe6d6', 'accent' => '#e0a23a']],
    'moonlit' => ['colors' => ['bg' => '#0d1424', 'accent' => '#8fb4ff'], 'background' => 'moonlit.webp'],
    'parchment' => ['colors' => ['bg' => '#f2e8d5', 'text' => '#2b2118'], 'font' => 'serif',
        'stylesheet' => 'parchment.css'],
],
'default_theme' => 'hearth',
```

A theme (the `theme` section, or one entry of `themes`) takes four settings, all optional:

| Key | Meaning |
|-----|---------|
| `colors` | Colour => a hex colour, `#rgb` or `#rrggbb`. The colours are `bg` (the page), `panel` (cards and forms), `line` (borders), `text`, `muted` (secondary text), `accent` (links and buttons), `ok`, `bad` and `warn` (messages). A colour left out is the engine's. The engine sets `color-scheme` to light or dark from `bg`, and the text of a button from `accent` |
| `font` | One of four stacks of fonts every system has: `system` (the engine's own), `humanist`, `serif` and `mono` |
| `stylesheet` | The name of a `.css` file in the package's `assets/`, linked after the ruleset's own `style.css` when this theme is in use. Not `style.css` itself |
| `background` | The name of an image in the package's `assets/` (`.png`, `.jpg`, `.jpeg`, `.webp` or `.gif`), the page's background, covering the window and fixed |

- **One theme.** With `theme` and no `themes`, the colours are the game's own and there is nothing to choose.
- **Several themes.** `themes` is key => theme (a lower-case key, at most 12 themes), and `default_theme` names the one
  new players and visitors who are not signed in get (the first when it is left out). `theme`, when set, is what each
  theme starts from: a theme's colours go over its colours, and its font, stylesheet and background replace its ones.
  A theme's name for the choice is the language key `theme.<key>` (`'theme.moonlit' => 'Moonlit'` in `lang/en.php`; with
  none, the key with a capital).
- **Nothing set.** A ruleset with neither `theme` nor `themes` looks exactly as before, and the page links no extra
  stylesheet.

### What the engine writes

The engine writes a theme's colours and font as the variables of its stylesheet, in a generated stylesheet served at
`/theme.css?t=<theme>&v=<version>` and linked on player pages after `site.css` (then the ruleset's `style.css`, then the
theme's own stylesheet). `t` is the theme's key and `v` the first 12 hex digits of the SHA-256 of the text. What the
page links depends on the player, but the file behind one address is the same for everyone with that theme. It is
therefore served with `Cache-Control: public, max-age=86400`, and a cache in front of the site (Cloudflare keeps files
for hours) may keep it; a changed colour is a new version and a new address. Without `t` the server's default theme is
served and marked `no-cache`, since the admin may change the default, and a name that is not a theme is a 404. The
stylesheet also holds the swatch class of every theme (`swatch-<key>`, three of its colours side by side) for the
Preferences page. The background image is written as `url("/ruleset/assets/<file>?v=<version>")`, and the images come
through the same route as a ruleset's stylesheet, so they are part of the package. The
schema refuses a colour that is not a hex colour, a colour or font that is not in the lists, a `default_theme` that is
not a theme, a file name that is not a plain name with one of the served extensions, and a package that does not hold a
file a theme names (the package is not offered until it does).

### The player's choice

With two or more themes offered, the Preferences page shows them, with a small swatch each, and a **Save theme** button.
The choice is saved with the account (the player setting `ui.theme`), so it follows the player to every device. A
visitor who is not signed in sees the default. A choice that no longer exists or is no longer offered (the ruleset
dropped the theme, or the admin did) falls back to the default and is kept, so when the theme is offered again, it is
theirs again. With one theme offered there is no choice to show.

### The admin's limits

Two server settings, on the admin **Settings** page under "Themes": `themes.offered` (theme keys split by commas; empty
for all of the ruleset's) and `themes.default` (a theme key; empty for the ruleset's own `default_theme`). Each key must
be one of the ruleset's themes, and the default must be among those offered. A ruleset with no themes has none to
choose.

## Images

A ruleset may show pictures: a logo, a banner, a favicon (the icon in the browser's tab), and a small picture beside a
race, a land type, a building, a unit, an op, an attack type or a resource. Everything is data, in files in the
package's `assets/` folder and an `images` section in `config.php`. A picture sits beside the text and never replaces
it, so a ruleset with no `images` section looks exactly as before.

```php
'images' => [
    'logo' => 'logo.png',                          // in the header, at its height, beside the game's name
    'logo_has_name' => false,                      // true: the logo carries the name, so the header does not print it
    'banner' => 'banner.png',                      // on the front page and the Round page
    'favicon' => 'favicon.png',                    // the icon in the browser's tab: a square PNG
    'races' => ['human' => 'race-human.png', 'elf' => 'race-elf.png'],
    'units' => ['soldier' => 'unit-soldier.png'],
    'buildings' => ['farm' => 'building-farm.png'],
    'resources' => ['gold' => 'resource-gold.png'],
],
```

| Key | Meaning | Shown |
|-----|---------|-------|
| `logo` | A file name | In the header, before the game's name, at the header's height (see "Logo in the header" below) |
| `logo_has_name` | `true` or `false` (default `false`) | `true` when the logo already shows the game's name: the header then leaves the name's text out |
| `banner` | A file name | At the top of the front page and the Round page |
| `favicon` | A file name of a square PNG | As the icon in the browser's tab, on every page (see "Favicon" below) |
| `races` | race key => file name | On the founding form (beside each choice of a race) and the overview |
| `land_types` | land type key => file name | In the land table and the settle form |
| `buildings` | building key => file name | In the buildings table and the queue |
| `units` | unit key => file name | In the forces table, the unit pickers of the War page and the market's goods |
| `ops` | op key => file name | In the War page's books, reports and outcomes |
| `attack_types` | attack type key => file name | In the War page's reports, outcomes and outgoing attacks |
| `resources` | resource key => file name | In the stores, the round pools and the market's goods |
| `terrain` | terrain key => file name | On each place of the map (see "The map"); with a `map` section the key must be one of its terrain, without one any short lowercase key is accepted |

- **Files.** A file is a plain name (letters, digits, dots, dashes and underscores) in the package's `assets/` folder,
  ending in `.png`, `.jpg`, `.jpeg`, `.webp` or `.gif`. SVG is not accepted, since it is a document that can carry
  script. The same file may be used for several keys. The `favicon` must be a PNG. Admin pages show no pictures (but the
  tab still has the favicon, and the header shows the engine's own logo, see "Engine defaults").
- **Schema.** The schema refuses an `images` section that is not a list, a kind that is not in the table, a key that is
  not one of the matching section's (an unknown race, unit, building, land type, op, attack type or resource), a name
  that is not a plain image file name, a `favicon` that is not a `.png` and a `logo_has_name` that is not `true` or `false`.
- **Limits.** A package may hold at most 300 images, each at most 512 KB and at most 1024 pixels on a side (2400 for a
  file used only as the banner or the logo, so a wide wordmark fits). A small icon is 32 to 64 pixels, and the favicon
  is square, from 16 to 512 pixels a side. The limits are warnings, not refusals: the admin's **Ruleset** page lists a
  missing file, a file that is not a readable image and a limit passed for the running ruleset, and the game runs
  anyway.
- **Favicon.** Every page, admin pages and the installer too, links the favicon in its head: `<link rel="icon"
  type="image/png" href="/ruleset/assets/<file>?v=<hash>">`, and the same file as the `apple-touch-icon`, so a phone's
  home screen uses it (a side of 180 pixels or more looks best there, though 16 to 512 is accepted). It comes through
  the same route and cache as the other pictures, and the Content-Security-Policy is unchanged. A ruleset with no
  `favicon`, or a file that is missing or cannot be read, gets the engine's own icon (`public/assets/favicon.png`, the
  anvil-and-tower mark; see "Engine defaults"). The package check warns about a favicon that is not a PNG, not square or
  outside 16 to 512 pixels, and the page still links it. A browser or tool that asks for `/favicon.ico` directly gets
  the engine's icon, a real file in `public/`, so it is never a 404, while browsers that read the page's link show the
  ruleset's favicon.
- **Engine defaults.** The engine has art of its own, which a ruleset's art always replaces. With no `favicon` the page
  links the engine's icon (`public/assets/favicon.png`; `public/favicon.ico` for a direct request), its
  `apple-touch-icon` (`public/assets/apple-touch-icon.png`) and its web app manifest (`/site.webmanifest`, named
  RealmForge, icons `public/assets/icon-192.png` and `icon-512.png`, colour `#14161a`). A ruleset with a favicon links
  that one for both icons and no manifest, so a home-screen shortcut never shows the engine's icon for the ruleset's
  game. With no `logo`, the header shows the engine's logo (`public/assets/logo.png`, alt text "RealmForge") in its
  place, with the game's name beside it. The engine's logo is also what the admin pages (which never show a ruleset's
  pictures) and the installer show. A ruleset that sets a `logo` keeps it in the header on player pages, at the same
  height.
- **Logo in the header.** The ruleset's `logo` is shown like the engine's own: at the header's height (2.2rem, class
  `img-logo` in `site.css`) with the file's own proportions, so a wordmark such as 900 x 200 or 1800 x 400 keeps its
  shape and a square logo just sits at that height. It has no `loading="lazy"`, since it is at the top of every page. By
  default the game's name is printed beside it and the logo's alt text is empty (a screen reader would read the name
  twice). With `'logo_has_name' => true` the header prints the logo alone, and its alt text is the game's name. A
  ruleset with no `logo` (or one whose file is missing) shows the engine's logo and keeps the name whatever
  `logo_has_name` says, and the admin pages always show the engine's logo. The package check is wide-friendly about the
  logo: up to 2400 pixels a side when no other picture uses the file.
- **Fallback.** A thing with no entry, a file that is not in the folder and a file that cannot be read are shown by
  their text alone, as if the ruleset had no picture for it. The page still renders.
- **Size and style.** The engine's stylesheet has three size classes: `img-icon` (beside a name, as tall as the line),
  `img-card` (in a card) and `img-banner` (across the page). The tag carries the file's own width and height, so the
  page does not jump while it loads, `loading="lazy"` and no inline style (the Content-Security-Policy forbids one). A
  ruleset's own `assets/style.css` may restyle the classes.
- **Alt text.** The picture's alt text is the thing's name (the language file's `race.<key>`, `unit.<key>` and so on,
  which the pages' own text uses), or empty where the page prints the name beside the picture, so a screen reader does
  not read it twice. The banner's is the game's name. An `<option>` of a select cannot hold a picture, so the War
  page's attack type and op selects stay text.
- **Serving and caching.** The files come through the same route as a ruleset's stylesheet
  (`/ruleset/assets/<file>?v=<hash>`, "Its own stylesheet"), so they are part of the package, and the Content-Security-Policy (`img-src 'self'`) is unchanged. The URL carries the first 12
  hex digits of the file's SHA-256, so an image is served with `Cache-Control: public, max-age=31536000, immutable`:
  a changed file has a new address. A stylesheet keeps `max-age=86400`.
- **In a ruleset's own view.** A template of a ruleset's `views/` gets the pictures as `$img`:
  `<?= $img->tag('units', $key, 'icon') ?>` writes the tag for a kind and a key (or `$img->tag('banner')`), the size
  `icon`, `card` or `banner`; a fourth argument, `false`, says the page does not print the thing's name beside it, so
  the alt text is the name. It writes nothing when there is no picture.
- **Art.** Pictures are never taken from an original game's art ([CLEAN_ROOM.md](CLEAN_ROOM.md)). Hearthvale's are painted
  WebP files in `rulesets/hearthvale/assets/`, all in one style: icons on a transparent background, a logo, a banner and a
  moonlit scene for the Moonlit theme. The engine's own logo, favicon and app icons are images generated by Dragonsys
  (CC BY-NC-SA 4.0, credited in the README).
- **Modules.** A module's own pictures are separate from the ruleset's: they live in the module's `assets/` folder and
  come through `/module/assets/<module>/<file>`, and a module's page keeps `$img` as the ruleset's
  ([MODULES.md](MODULES.md#images)).

Hearthvale sets a logo, a banner, a favicon, and pictures for its three races, three land types, seven buildings, four units,
ten ops, five attack types, four resources and five kinds of ground.

## The map

A ruleset may have a map: places that empires, raider camps and other things stand on. It is optional, and a ruleset
with no `map` section has no Map page, no Map link, no `/api/v1/map` and an `empire.place` of null, and plays and looks
as before. The map is made when a round starts and cleared when the round is cleared. It is drawn on the server as an
inline SVG, so it needs no script and no inline style.

```php
'map' => [
    'kind' => 'hex',
    'width' => 9,
    'height' => 7,
    'terrain' => [
        'meadow' => ['weight' => 5, 'color' => '#7aa65a'],
        'forest' => ['weight' => 3, 'color' => '#3f7a4a'],
        'lake' => ['weight' => 2, 'color' => '#4a78b0', 'start' => false],
    ],
    'smoothing' => 1,
    'name' => '{terrain} {n}',
    'start' => ['mode' => 'spread', 'per_place' => 1],
],
```

| Key | Meaning |
|-----|---------|
| `kind` | `grid` (squares), `hex` (pointy-top hexagons, six neighbours) or `graph` (named places and links). Required |
| `width`, `height` | Cells across and down, 1 to 100, for a grid or hex map generated by the engine. Together at most 2,500 cells |
| `neighbours` | A grid's neighbours: 4 (the default) or 8, with the diagonals. A hex map has 6 |
| `layout` | A fixed grid or hex map: a list of rows, each a string of terrain keys separated by spaces (or a list of keys). It gives the size; `width` and `height` may be left out |
| `places` | A fixed graph: place key => `terrain`, `x` and `y` (all optional; a place with no position is spaced on a circle). At most 500 |
| `links` | A fixed graph: a list of `[place, place]` or `[place, place, weight]` (the weight, at least 1, is the step cost; default 1). A link joins both ways |
| `count`, `density` | A generated graph: how many places (2 to 500), and the chance (0 to 1, default 0.15) of a diagonal link besides the ones right and down |
| `terrain` | Terrain key => `weight` (how common it is, 0 to 100, default 1; 0 is never drawn), `color` (`#rrggbb`, the fill of the place) and `start` (false: no empire or camp starts there; default true). With none there is one terrain, `open`. At least one terrain must allow starting |
| `smoothing` | Passes (0 to 5, default 0) that give a cell the terrain most of its neighbours have, so each kind comes in patches |
| `name` | The name template of a generated map's places: `{terrain}`, `{n}` (the place's number), `{x}` and `{y}`. Default `{terrain} {n}` |
| `start` | Where empires go: `mode` (`spread`, the default, `random`, `fixed` or `class`), `per_place` (how many empires one place holds; default 1) and `places` (for `fixed`, the keys to take in order) |
| `rules` | Optional rules of play on the map (see "Map rules" below): `attack` and `op` (reach), `travel` and `fog` |

- **A fixed layout or a generated one.** Give `layout` (or, for a graph, `places`) and the map is as written. Without
  them, the engine generates it when the round starts, from the game's dice: each cell draws a terrain by the weights,
  then `smoothing` passes tidy it. The same dice make the same map. A generated graph has places `p1` to `pN` on a jittered
  grid, linked right and down, so it is always connected.
- **Keys.** A grid or hex cell's key is `column_row`, counted from 0 (`3_2`). A graph place has its key as written.
  The limits are 2,500 cells, 500 places and 5,000 things on the map; the schema refuses a section over them. (A Traders game builds its own map from its
  universe section and may have up to 5,000 places, see [The config of a Traders ruleset](#the-config-of-a-traders-ruleset).)
- **Placing.** An empire is placed when it is founded, when it starts over and when it is brought back; a fallen empire
  leaves the map. `spread` takes the free place farthest from every empire and camp, `random` any free one, `fixed` the
  next of `start.places`, `class` asks the ruleset's `mapPlace()` (below). A full map refuses the founding with
  `map_full`; the empire is not made. Raider camps are placed when the map is made, one to a place.
- **Names.** A fixed map's places are named in the lang file as `place.<key>`; a fixed graph with none shows its key
  made readable. A generated map uses the `name` template. A terrain is named by `terrain.<key>` (or `name.<key>`).
  These are worded by the ruleset like any name; `{place}` in a text is printed as given.
- **Pictures.** The `terrain` kind of `images` (see "Images") gives a terrain a small picture drawn on each of its
  places. Its keys must be terrain of the `map` section.
- **The page.** The Map page (`/map`) draws the map, with every place a link to `/map?place=<key>`. The link opens the
  place's details (terrain, what stands on it, the places next to it, with the step cost on a graph) with no script, and
  a plain list of the places under the map serves as the text version. Its sections are `map.board`, `map.place` (only
  with a place open) and `map.places`, so a `layout` may place them. The link `map` is in the top bar of a ruleset with
  a map (after `round`) and can be hidden or moved like any other, and the admin's menu has a Map page too.
- **The API.** `GET /api/v1/map` answers `{"map": ..., "place": ...}` from the same view as the page (`?place=<key>` fills
  `place`; an unknown key is the refusal `no_such_place`), and `me` has `empire.place`: the key, name, terrain,
  terrain name, `x` and `y` of the empire's place, or null.
- **The admin.** `/admin/map` shows the whole map. Its Regenerate button makes the map again, and works only before the
  round's first empire exists (in an Orders game, its first side); after that the refusal is `map_locked`.
- **Hooks for a ruleset class.** `RulesetInterface::mapLayout(array $spec, Random $random): ?array` may return its own
  `['places' => [['key', 'x', 'y', 'terrain'], ...], 'links' => [[a, b, weight], ...]]` instead of the generator's (null
  uses the generator; the engine checks the result against the limits and the section's terrain), and
  `mapPlace(string $kind, int $ref, array $free, array $occupants): ?string` picks the key of a place for a new
  occupant when `start.mode` is `class` (null uses `spread`; the key must be one of `$free`). The `kind` is `empire`,
  `camp` or `item`.
- **Modules.** A module on API 2 may read the map with `ModuleContext::map()` ([MODULES.md](MODULES.md#the-map)).
- **Holders.** In an Orders game a ruleset class may also say who holds each place after the units have moved on
  (`placeOwners()`, see [Own rules of an Orders game](#own-rules-of-an-orders-game)). The map then tints a held place, and each
  place in the API's map and in a module's reader carries a `holder`. A game with no such hook has none.
- **Rules.** `rules` sets reach, travel time and fog (next).

Hearthvale has a hex map of nine by seven (meadow, forest, hills, marsh and a lake), with a picture for each, an attack
reach of five steps and fog within four.

### Map rules

The `rules` key of the `map` section sets who may reach whom, how long a trip takes and how much of the map a player sees.
It is optional, and so is each part: a map with no `rules` (or with parts left out) plays as it did before. A distance is
counted in **steps** on a grid or hex map, and in the **links' weights** on a graph (a weight of 2 is two steps).

```php
'rules' => [
    'attack' => ['max_distance' => 5, 'range' => ['volley' => 3]],
    'op' => ['range' => ['scout' => 'any']],
    'travel' => ['minutes_per_step' => 2],
    'fog' => ['mode' => 'radius', 'radius' => 4],
],
```

| Key | Meaning |
|-----|---------|
| `attack.max_distance` | The farthest an attack may reach, 0 to 10,000. 0 is the same place only. Not set: no limit |
| `attack.adjacent_only` | True: only the places next to the attacker's (or its own place). Default false. On a graph, "next to" is a direct link, whatever its weight |
| `attack.range` | Attack type => the reach of that type, which replaces the two settings above for it: a distance, `adjacent` or `any` (no limit) |
| `op.max_distance`, `op.adjacent_only`, `op.range` | The same for ops, with op keys in `range`. A setting left out follows `attack`'s, so ops share the attack limits unless the ruleset says otherwise |
| `travel.minutes_per_step` | Minutes a trip takes for each step, 0 to 1,440. Default 0: no time |
| `fog.mode` | `none` (the default: everyone sees the whole map), `radius` (a player sees the places within `fog.radius` of its own place) or `explored` (the same, and a place once seen stays on the map with its terrain) |
| `fog.radius` | How far a player sees, 0 to 10,000, in steps or link weights. 0 is its own place only. Needed with `radius` and `explored`, and not allowed with `none` |

- **Reach.** An attack, or an op aimed at another empire, whose target is farther than its reach is refused with
  `out_of_reach` before anything is spent: no turn, no unit, no cost. Reach is measured between the two empires' places by
  the shortest route. A type with its own `range` ignores the general limit, so a siege may be short and a raid long.
  The War page and its target list ask "can any type reach?", so a target is offered when some type could.
- **No place, no rule.** The rules apply only when both empires stand on the map. An empire with no place (the ruleset has
  no map yet in this round, or it fell and has not been placed again) is not limited, and neither is an attack on it. Raids
  and scouting of raider camps are not limited either. The refusal does not tell how far an empire is that fog hides: it says
  "somewhere out of sight".
- **Travel time.** An attack, and an op aimed at another empire, takes `minutes_per_step` times the distance in minutes, **added
  to** the attack type's own `travel_minutes` or the op's `delay_minutes`. The units of an attack that now has a travel time
  are away from home until it arrives, and an op that now has a delay is queued, exactly as for those settings. Expeditions
  (`orders`) have no target and are not changed. A distance of 0 takes no time.
- **Targets.** The War page's target list, and `GET /api/v1/targets`, give each empire its `distance` and its `reach`: true
  when the viewer may act on it from where it stands. With no map, no place, or no route, `distance` is null (and `reach` is
  true unless a limit refuses it). The filter `reach` hides the empires that are not known to be in reach, and the sort
  `distance` puts the nearest first, those with none last. The rankings are unchanged.
- **Fog of war.** With fog a player sees only some places: the places in sight (their terrain and what stands on them)
  and, for `explored`, the places seen before (their terrain only, drawn paler, with nothing on them, since what they
  hold now is not known). A place the player may not see is not in the list at all, nor are its links, and `?place=` for
  it is the refusal `no_such_place`. A viewer with no place (a visitor, a player with no empire) sees nothing. The same
  view feeds the Map page, `GET /api/v1/map`, the target list and a module's `map()` reader, so the fog is the same in
  all of them. In the target list an empire whose place is hidden stays listed (the rankings show it) with `distance`
  and `reach` null. The admin's `/admin/map` always shows everything. `explored` keeps what each empire has seen in the
  table `map_seen`, and an empire that falls or is placed anew forgets it. The round's end clears it.
- **Round modifiers.** A modifier may change any of these like any other number or switch in the config (`set`,
  `scale` and `off` with a path such as `map.rules.attack.max_distance` or `map.rules.fog`). `peaceful`, which takes the
  attack types and ops away, takes their `range` entries away too.
- **Hooks for a ruleset class.** Three methods of `RulesetInterface`, each answering null in `ConfigRuleset` so that the
  data above applies:
  `mayReach(string $action, ?string $type, array $from, array $to, ?int $distance): ?bool` (`$action` is `attack` or `op`,
  `$type` the attack type or op, null when "any type" is asked; `$from` and `$to` each have `kind`, `ref`, `place` (the key),
  `x`, `y` and `terrain`; true allows, false refuses with `out_of_reach`),
  `travelMinutes(string $action, ?string $type, array $from, array $to, ?int $distance, int $minutes): ?int` (the minutes the
  trip takes, replacing `$minutes`, which is what `travel` gives; added to the type's own time) and
  `sight(array $viewer, array $distances): ?array` (`$viewer` has `kind`, `ref` and `place`, `$distances` maps every place that
  can be reached to its distance; return the keys of the places seen, or null; the viewer's own place is always seen. A class
  may give a game fog that the data does not have, and the view then says the fog `mode` is `custom`). A class that
  overrides none of them costs the game nothing.

## Templates

A file in `views/` with the same name as an engine template replaces it (`views/empire/show.php` replaces
`src/Views/empire/show.php`). Templates escape every printed value with `e()`, and the pages' Content-Security-Policy
allows no inline scripts or styles. A template that replaces a page keeps its sections by wrapping each in
`$ui->open('<key>')` ... `$ui->close()` and
printing them with `$ui->place('<page>')` (see "Layout and style"); one that does not still works, since sections it
leaves unplaced are printed after its content, but the ruleset's `layout` can only move the sections it wraps.

A template links to a game page with `$paths->url('/empire/bank')`, never with a hand-written path, because a ruleset may rename the page (see "Paths").

A template that prints a table wraps it in `<div class="table-wrap">` ... `</div>`, as the engine's own do, so a table wider
than a phone scrolls in its box instead of pushing the page sideways. A partial a template includes runs in the template's
own scope, so loop with a variable name the page does not use.

## Computer players

The engine can run computer players in any ruleset of the empire family ([CORE_SPEC.md](CORE_SPEC.md#computer-players)); an Orders ruleset has its own hints, described [below](#computer-players-orders).
The built-in strategy reads the ruleset's own config (resources, buildings, units, land types, focus actions, ops,
treaties, attack types, the world market) and plays only through the game's own actions, so a ruleset needs nothing to
get them. An optional `computer` section tunes them. Every key in it is optional, and `RulesetSchema` refuses a key it
does not know:

```php
'computer' => [
    'aggression' => 1.0,                 // 0 to 3: how readily attackers attack; 0 never attacks (default 1.0)
    'tax' => 20,                         // the tax rate they aim for, within population.tax_rate (default: the strategy reads the empire)
    'settings' => ['levy' => 12],        // what they set an empire setting to (below), by its key in `empire_settings`
    'personalities' => [                 // builder, raider, trader, turtle
        'raider' => [
            'aggression' => 2.0,         // this personality's own aggression (default: the one above)
            'priorities' => ['attack' => 8, 'build' => 1],   // weights 0 to 10 over build, land, army, market, ops, attack, diplomacy
        ],
    ],
    'build_order' => ['farm', 'house'],  // buildings to favour first (keys of `buildings`)
    'unit_order' => ['soldier'],         // units to favour first (keys of `units`)
    'actions' => [                       // hints for single actions (below), keys of `actions` or `ruleset_actions`
        'harvest' => ['weight' => 3],                       // worth 3 plain turns where the strategy can read nothing of it
        'envoy' => ['target' => 'rival', 'weight' => 2],    // an own action that needs a target: whom it may go to
        'end' => ['never' => true],                         // never played (an action that ends the round, say)
        'market_sell' => ['weight' => 3],                   // the engine's own moves are hint keys too (below)
        'declare_war' => ['never' => true],
    ],
    'names' => [                         // words for generated names
        'players' => ['Alder', 'Birch'],         // player names, 2 to 12 letters or digits
        'empires' => ['Northreach', 'The Grey Fells'],   // empire names that pass the empire name rule; a computer player founds its empire with one
    ],
    'strategy' => 'MyStrategy',          // a class in the ruleset's src/ (below)
],
```

- **A strategy class.** `strategy` names a class in `rulesets/<key>/src/<Name>.php`, in the ruleset's namespace
  (`RealmForge\Rulesets\<Key>\`), that implements `RealmForge\Core\ComputerStrategy`. It is built with the ruleset
  (`new MyStrategy(RulesetInterface $ruleset)`) and its `decide(ComputerContext $c)` returns the moves (`ComputerMove`) for one step of a
  session: it may reuse `RealmForge\Engine\Computer\EmpireStrategy` or replace it. The engine plays the moves through the game's actions;
  one the game refuses is not tried again that session. A missing or wrong class is logged and the built-in strategy plays. The class is
  loaded whether or not the ruleset has a `class` of its own.
- **The target rows.** `$c->targets()` lists the other players the computer player may act on, in the order of the rankings.
  A row names the empire (`empire_id`, `name`) and its owner (`uid`, the player id, which is the same id the message
  directory shows), and carries what the rankings page shows of it (`rank`, `score`, `land`, `networth`, `population`,
  `race`, `titles`, the ruleset's ranking `columns`), plus `protected`, `range`, `friend` and `war`. The `uid` is there so
  a strategy can match the player ids a ruleset keeps in its own state: a named enemy or ally in the empire's `extra`
  (`$c->extra`) is stored as a player id, and the row with that `uid` is the empire it means. Rows hold only what a person
  could already see.
- **Fields of its own on the target rows.** `$c->targets()` lists the other players the computer player may act on, and a
  row holds only what the rankings page shows of that empire plus the engine's `protected`, `range`, `friend` and `war`. A
  strategy that needs more about a rival, say how many of a ranked-by-cooks rival's cooks a permit covers, gets it when the
  ruleset class answers `targetFields(EmpireState $s)`, a map of extra key to a string, number, bool or null for the rival
  whose state it is given. The fields are merged into that rival's row, in the target list on the War page and in
  `GET /api/v1/targets` too, so they must be things a person could already see on the public pages, never private state.
  The engine's own keys (`empire_id`, `uid`, `name`, `rank`, `score`, `land`, `protected`, `range`, `friend`, `distance`,
  `reach`, `war`, `race`, `columns`, `population`, `networth`, `titles` and `title_points`) are never overwritten: a
  field with one of those names is dropped, as is a value that is an array or an object. The default is no fields.
- **What the built-in strategy reads of the actions.** For a **focus action** (`actions`, spent with `turns`) it adds up
  what the engine itself reads of it, per turn it costs, and compares that with a plain turn (0.2). It counts `boost`
  (each modifier at what it makes or saves: income and production at the resource's worth, upkeep, decay, wages and
  costs at what a cut saves, growth, `+bonuses` and the rest a little), `explore`, `meters` (a rise counts only up to
  the meter's top, a fall counts against it), timed `effects` (like a boost, up to four times for an effect that lasts
  four hours or more) and the action the ruleset's `autoplay` rules name for the state the empire is in, and it
  subtracts the action's `cost`. For one of the **ruleset's own actions** (`ruleset_actions`, played with `act`) it
  reads `gives`, `meters`, `effects` and `convert`, minus the `cost`. It never plays one that `requires` war or brings
  back an empire that is out (`on_out`), and it plays one that needs a `target` only when a hint below says whom. It
  asks for the most of an `amount` that a quarter of its stores pay for. What a ruleset's **class** does with an action
  (a workday, a day of study, a trade hired: the sections the class reads itself) the strategy cannot read, and such an
  action is worth nothing to it unless a hint says otherwise.
- **Hints for single actions** (`computer.actions.<action>`, the key of a focus action or one of `ruleset_actions`; every key optional):
  - `weight` (0 to 10): for an action with a worth the strategy can read, a multiplier on it; for one it cannot read, a worth of `weight`
    plain turns (a focus action) or of `weight` times 25 in money's terms (an own action), so 1 puts it level with a plain turn and 3 ahead
    of it. 0 is the same as `never`.
  - `target` (`rival`, `ally` or `any`; only for an own action whose `params` include `target`): whom it may be played on. A `rival` is
    an empire it may act on as on an enemy (not under protection, in range, no ally or treaty partner, within reach on a map; picked as
    for ops); an `ally` is an ally or treaty partner; `any` is any other empire within reach. `ally` and `any` skip an empire under
    protection unless the action has `in_protection`, and an action without it is not played while the player itself is under
    protection. With no such empire the action is skipped. Without `target` an action that needs one is never played (the safe default).
  - `never` (true): the strategy never plays it (an action that ends the round, gives away, or harms the player).
  The hints bind only the built-in strategy: a `strategy` class of the ruleset replaces all of it, and a language model (the optional
  driver) is not held to them. The schema refuses a hint for an action the ruleset does not have, a `weight` outside 0 to 10, a `target`
  that is not one of the three or is on an action that takes none, and any other key.
- **The engine's own moves.** Besides the keys of `actions` and `ruleset_actions`, `computer.actions` takes the names of
  the moves the strategy plays from the engine's own sections (`EmpireStrategy::MOVES`). Each takes `weight` (0 to 10: a
  multiplier on how often it is played, 5 being the usual, 0 never) and `never`, but no `target`. The moves are
  `declare_war`, `market_buy`, `market_sell`, `tax_rate`, `set_setting`, `settle`, `demolish`, `hire`, `fire`,
  `deposit`, `withdraw`, `invest`, `cash_in`, `offer_deal`, `accept_deal` (also stops it declining), `create_alliance`
  (also inviting) and `join_alliance`. With `diplomacy.nations` on there are also `stand_for_leader`, `vote_leader`,
  `declare_alliance_war`, `propose_alliance_treaty` and `accept_alliance_treaty` (also stops it declining), and with
  `combat.group` on `open_group_attack`, `join_group_attack` and `launch_group_attack`. A move exists only where the
  ruleset has the section behind it: wars where `diplomacy.require_war` is on, the market where `market` trades goods,
  `tax_rate` with `population.tax_rate`, `set_setting` with `empire_settings`, `hire` and `fire` with `jobs`, the bank
  moves with `bank`, deals with `trade` (a deal's goods must fit the ruleset's `transport`), and alliances with
  `diplomacy.alliances`.
- **`tax` and `settings`.** `computer.tax` is a whole number within `population.tax_rate` (`min` to `max`), the rate
  computer players move toward a step (a fifth of the range) at a time. Without it they keep the default rate, lower it
  while the people are unrestful and raise it while silver runs short, but never past the highest rate at which a tick
  of the ruleset brings no worse unrest than the lowest rate or slower growth than the default rate. The tick includes
  the ruleset's class, so a riot level or a drag on growth that only the class knows counts too. A ruleset whose tax
  slows growth above its default is therefore kept at the default, and one that riots below its default is aimed below
  it. `computer.settings` maps a key of `empire_settings` to what computer players set it to: a whole number within a
  `rate`'s bounds, the key of one of a `choice`'s options, or for `shares` a map of its targets to whole percents adding
  up to at most 100. Without an entry a choice is made once, to the option whose modifiers the personality values most.
  Shares for the army's units follow how much the personality cares for an army (15 percent a point for each kind of
  troop, cut back evenly to what the other shares leave of 100), and a `rate` is left alone.
- **What they read of the ops, war and the market.** An op's `agent` is a unit key or a job key: the strategy trains those units (or hires
  those workers) and casts the op with them. Where `diplomacy.require_war` is on, an attack is preceded by a declaration of war unless the
  empires are at war already or `max_wars` is reached. The market is read from `market` and the world's prices: it buys the goods that its
  buildings, units, people and upkeep use more of than it holds and sells a surplus (above one and a half times what it keeps) of every good
  the market takes.
- **Left alone.** The `hearthvale` ruleset sets no section, and a ruleset with none works with the defaults.

### Computer players (Orders)

An Orders ruleset gets computer players with no work: the built-in strategy (`Orders\Computer\OrdersStrategy`) plays any Orders game from its config alone,
and the admin's Computer players page works as it does for an Empire game ([CORE_SPEC.md](CORE_SPEC.md#computer-players),
[ORDERS_PLAN.md](ORDERS_PLAN.md#computer-players)). A computer takes a free seat the way a person does and writes the orders still missing for the open
turn before the lock. An optional `computer` section tells it what is worth having and how to play the ruleset's own orders; every key is optional, and
`OrdersRulesetSchema` refuses a key it does not know:

```php
'computer' => [
    'aggression' => 1.0,                  // 0 to 3: how readily it attacks and chases rivals; 0 never attacks (default 1.0)
    'personalities' => [                  // builder, raider, trader, turtle
        'raider' => ['aggression' => 1.5],    // this personality's own aggression (default: the one above)
    ],
    'values' => [                         // what holding ground is worth to it, 0 to 10 (default: nothing)
        'terrain' => ['staithe' => 4],        // by the terrain keys of the map
        'places' => ['3_2' => 9],             // by the place keys of the map
    ],
    'orders' => [                         // hints for the ruleset's own order types (the keys of `orders.extra`)
        'muster' => ['weight' => 5, 'place' => 'frontier'],
        'tax' => ['never' => true],
    ],
    'names' => [
        'players' => ['Reedwick', 'Eelcatcher'],   // account names, 2 to 12 letters or digits
        'sides' => ['Ash Marches'],                // side names that pass the side name rule, for a game whose sides are spawned
    ],
    'strategy' => 'MyStrategy',           // a class in the ruleset's src/ (below)
],
```

- **What it plays without hints.** Each unit gets an order. The side's best attack goes first: a unit goes into a place a visible rival holds when its
  own strength and the backing of neighbours whose support could not be cut beat what the rival holds with, and the units that are left do not
  start a second, weaker attack. The rest move toward ground. Where the ruleset shows who holds each place (`placeOwners()`), every place the
  side does not hold yet pulls a little, so units spread outward from home. It also heads for the middle of a grid or hex map, or the most
  connected place of a graph, which has no middle, and, for a player who chases, a rival it can see, as long as no rival could push it out of
  the place it moves to. A unit that only holds and has nothing to fear lends its support to an attack of its side next to it, backs a neighbour
  that rivals could push out (and, where `orders.support.foreign` is on, backs the weaker side against the leader of the rankings), and lists
  places to fall back to where `resolution.dislodged` is `retreat`. It sees only what its side is shown, so a unit out of sight does not exist for
  it. With no `values` it still holds, backs and attacks, and heads for the middle of the map.
- **`aggression`.** A multiplier on the chance that a personality attacks and goes after rivals (the personalities already differ: a raider attacks readily,
  a turtle seldom). `computer.personalities.<name>.aggression` replaces it for one personality. 0 means it never attacks, however strong it is.
- **`values`.** A whole number from 0 to 10 on a terrain or a place; the larger of the two counts for a place. Units head for valued ground that their
  type may enter and the side does not hold yet, so a ruleset that scores or rewards ground (in a class's `settle()`) can make the computers
  fight for it. Where the ruleset shows holders, a valued place the side holds already is not somewhere to go; a unit standing on it stays while a rival
  could take it, and another unit steps in to defend it if it is empty. Valued ground that nobody holds, or that a rival does, stays a goal (a
  unit on valued ground nobody holds yet stays to take it). Without holders a unit on valued ground counts as holding it and stays. The schema
  refuses a terrain or a place the map does not have.
- **`orders`.** The built-in strategy never invents the ruleset's own order types. A hint with a `weight` above 0 lets it give that type: for a
  type given to units, a unit that would only hold carries it with a chance of `weight` in 10 each turn; for a side order (`scope: side`), the side gives
  up to `per_turn` of it, each with the same chance. `place` says where one that needs a place is aimed: `own` (a place of one of its units), `frontier`
  (the place of its units that rivals press hardest), `valued` (the best place by `values`, else the middle of the map (the most connected place of a graph), else a place of its own; the default for a side order),
  `rival` (the nearest place where it sees a rival) or `none` (the default for an order given to a unit). Where the ruleset's `orders.extra` says where a unit's order may name its place, that wins over the hint: a `none` type never gets a place, and a type that needs one (`adjacent`, or `any`) is given only when the hint finds a place to aim at (for `adjacent`, one next to the unit). Where the ruleset's `orderPlaces()` hook narrows the places an order may name, the place is one of those: when the hint aims at a place that is not on the list, the order goes to the listed place the ruleset values most, then the one nearest the side's units, and an empty list means the order is not given (see [Own rules of an Orders game](#own-rules-of-an-orders-game)). `extra` is a map of fixed values (whole numbers or short texts) sent with each order.
  `never` (true) keeps it from ever giving the type, and so does a weight of 0. A type with no hint is not given. The orders still go through the
  ruleset's `checkOrder()`, so a refusal is counted and not retried that session.
- **`strategy`.** As for Empire games: a class in `rulesets/<key>/src/<Name>.php`, in the namespace `RealmForge\Rulesets\<Key>`, that implements
  `RealmForge\Core\ComputerStrategy`, built with the ruleset (`new MyStrategy(OrdersRulesetInterface $ruleset)`). Its `decide(ComputerContext $c)`
  returns `ComputerMove`s of the actions `set_order`, `clear_order`, `set_side_order` and `clear_side_order`. `$c->view` holds `round`, `turn` (with
  `orders_open`), `side`, `map`, `order_places`, `rankings` and `last_report` (the shape is in `OrdersHost::computerView()`), and `$c->random` is the game's dice.
  A missing or wrong class is logged and the built-in strategy plays.
- **Names.** `names.players` are mixed into the made-up account names. `names.sides` matters only for a ruleset whose `sides.mode` is `spawn`; in a
  seats game a computer takes its seat's own name.
- **Timing.** In the last stretch before orders lock (a twelfth of the turn's length, between five minutes and two hours) the engine wakes every computer
  that still has orders to write, whatever its own hours say. A ruleset needs nothing for it.
- **Reedmere** sets `values.terrain.staithe` and a harder raider and a gentler turtle (its `config.php`).


## The config of a Saga ruleset

A Saga ruleset names `"family": "saga"` in its manifest. Its `config.php` is checked by `Saga\Rulesets\SagaRulesetSchema`, which
lists every problem it finds with the path of the setting ("stats.strength.start must be from the stat's min, 1, to its max,
50"), and `Saga\Rulesets\ConfigSagaRuleset` runs a game from it. The family is built in phases
([SAGA_PLAN.md](SAGA_PLAN.md#build-phases)), and the first three are done: the contract, then characters, places and the new day,
then gear, shops, the bank, fights and duels. So a server that runs a Saga ruleset can start a round, players make characters, walk
between the places, shop, wear gear, fight monsters and each other, and a new day refills their budgets. A ruleset whose config is
only an identity (a name and a tagline) is still "being forged"; one that tries to be a game and has problems is refused with
every problem listed. [`rulesets/brackenmoor`](../rulesets/brackenmoor), the family's demo, is a whole config with its wording to
copy from, and `tests/rulesets/saga.php` (`sagatest`) is the engine tests' own, with made-up numbers. The demo uses what each phase
of the family builds and grows with it; its pictures come only once the family is complete, so for now its look is the colours of
its `theme`. The ruleset's text (names of places, items, monsters and classes) goes in its lang file, so the config holds keys and
numbers only. A config that is a game needs `day`, `budgets`, `stats`, `health`, `levels`, `places`, `characters` and `combat`;
every other section is optional. A key is a short lowercase word, and a number that is not a whole number in its range is refused.

| Section | What it holds |
|---------|---------------|
| `day` | `hour` (0 to 23, UTC) when a game day begins, `length_hours` (a divisor of 24, default 24; 6 gives four game days to a real day), `heal_percent` (0 to 100, default 100) of a character's hit points a new day restores, and `revive` (default true): whether a new day raises the dead |
| `budgets` | Budget key => `per_day`, `carry` (default false: what is left over goes into the next day) and `max` (the most a carried budget holds, default `per_day`; only with `carry`). Fights, moves, searches and the like; at least one |
| `stats` | Stat key => `min` (default 1), `max` (default 99) and `start`. At least one |
| `health` | `base`, `per_level` (for each level after the first, default 0) and `per_stat` (stat key => hit points for each point of it). The most a character may have is worked out from these |
| `classes` | Optional. Class key => `stats` (stat key => bonus at the start, may be negative) and `budgets` (budget key => what it adds to each day's). A player picks one when a character begins |
| `origins` | Optional. Choice group => option => the same settings as a class: a race, a specialty, a calling. A character picks one option of every group. The group may not be called `class` |
| `levels` | `xp`: the experience each level needs, as a list starting with 0 (so the top level is the number of entries, 2 to 100), and `points` (stat points a new level gives, default 0) |
| `item_types` | Optional. Type key => `slot` (where it is worn or wielded, one item to a slot; null for an item that is only carried), `stack` (the most of one item a character may hold, carried and worn together, default 1) and `limit` (the most items of the kind it may hold, or null) |
| `items` | Optional. Item key => `type` (one of `item_types`), `price`, `min_level` (default 1), `bonus` (stat key => bonus while it is worn), `heal` (hit points it restores when used) and `buff` (a key of `buffs` that using it puts on the character; an item with a `heal` or a `buff` can be used) |
| `monsters` | Optional. Monster key => `level`, `hp`, `stats` (the same keys as a character's; one left out counts as 0), `xp` (default 0) and `gold` (`[low, high]`, default `[0, 0]`) |
| `buffs` | Optional. Buff key => `rounds` (how many rounds of a fight it lasts; -1, the default, counts none down, so it stays until a new day takes it or for good with `survives_day`), `mods` (`attack`, `defense`, `damage`, `enemy_attack`, `enemy_defense` and `enemy_damage` as multipliers from 0 to 10, and `regen` as hit points a round, which may be negative) and `survives_day` (default false: a new day removes it) |
| `places` | Place key => `actions` (`fight`, `shop`, `rest`, `bank`, `train`, `pvp`; `rest` and `train` only mark what the place is for so far, they do nothing yet, and `pvp` needs the `pvp` section), `links` (the places it leads to), `monsters` (a place with `fight` must list some, and only such a place may), `sells` (the same for `shop`), `for` (`living`, the default, `dead` or `both`: who may enter it) and `cost` (budget key => 1 to 1000, what walking into the place spends, nothing by default). A character walks only along `links` from the place it stands in, and only to a place that admits it and that it can pay for. `bank` needs `economy.bank`, and every place must be reachable from the starting place |
| `characters` | `place` where a new character starts, and its `gold` (default 0) |
| `combat` | `hit`: `base` percent chance, `stat` and `per_point` (percent for each point of the stat the attacker has over the target), and the chance's `min` and `max` (default 5 and 95). `damage`: the attacker's `stat`, scaled by a roll from `low` to `high` percent (default 100), less `guard` percent of the target's `guard_stat`, and never under `least` (default 1). `cost`: the budgets meeting a monster spends (budget key => 1 to 1000; none by default, so fights are free). `flee`: the chance in percent that a try at running away works (0 to 100, default 0: nobody can run) |
| `pvp` | Optional. The rules of duels between characters, in a place with the `pvp` action: `cost` (budget key => what a challenge spends), `level_range` (the most levels apart two characters may be, default 2), `min_level` (the lowest level that may duel or be challenged, default 1), `protect_seconds` (how long a character that was challenged is left alone, default 0), `max_rounds` (a duel not decided by then is a draw, default 30), and `gold_percent` and `xp_percent` (the share of the loser's gold in hand and experience the winner takes, default 10 each) |
| `economy` | Optional. `shop.sell_percent` (default 50), `bank` (`interest_min` and `interest_max` percent a day, `cap`: no interest at or over it, `debt`: a negative balance is charged too, default true, and `needs_spent`: `{budget, left}`, no interest while more than `left` of that budget is unused), `loans` (`max`, `interest_percent`) and `lottery` (`ticket`, `prize_percent`) |
| `death` | Optional. `gold_lost_percent` and `xp_lost_percent` (0 to 100): what a defeat costs. Experience never falls under what the character's level needs |
| `cycle` | Optional. `points` (default 1): what each finished cycle adds to a character's legacy |
| `groups` | Optional. `kind` (`team`, `gang` or `clan`) and `max_size` |
| `score` | Optional. `level` (points for each level, default 100) and `gold_per_point` (one point for each so much gold in hand and in the bank; leave it out and gold does not count) |
| `map` | Optional. The core's [map](#the-map) section, checked in full; a Saga game has no map page and puts nothing on a map yet |

The core's sections (`round`, `messages`, `navigation`, `layout`, `theme`, `themes`, `images`, `modules`) are read as they are for
the other families, and `paths` takes an engine path => the ruleset's own path; the schema checks their shape for now. Of `round` a Saga game uses only
`names` so far: it has no round modifiers, goals or seasons, and a round started with one is refused.

**What the pages say.** The ruleset's lang file names what the config holds by key: `stat.<key>`, `budget.<key>`, `class.<key>` (with
`class.<key>.about` for a line about it), `origin.<group>` for the question a group asks and `origin.<group>.<key>` for each answer, and
`place.<key>` with `place.<key>.about`, `itemtype.<key>`, `slot.<slot>`, `item.<key>`, `buff.<key>` and `monster.<key>`. A key with no name is shown capitalised. The engine words the rest (the character page, the
place page, news such as a new character or a level reached, the notes of a new day, every refusal), and a ruleset may reword any of it
by setting the same key. A Saga game says *character* where the core says *empire* (`term.character`), unless the ruleset sets its own
`term.empire`.

**Own rules of a Saga game.** A game with rules of its own names a class in the manifest, extends `Saga\Rulesets\ConfigSagaRuleset`
in the namespace `RealmForge\Rulesets\<Key>`, and overrides the hooks it needs. They are pure calculations on plain values and run
inside the engine's transaction, so they return what should change and never write:

- `newCharacter(array $choices)` answers the `CharacterState` a character begins as. `$choices` has an option for every group
  `newCharacterChoices()` offers (`class`, then each `origins` group); a missing or unknown one throws `InvalidArgumentException`.
- `maxHp(CharacterState $s)` is the most hit points the character may have now.
- `advance(CharacterState $s, int $xp)` adds experience and the levels it earns, with the stat points each gives (`levels.points`) and the hit
  points the new level brings, and `spend(CharacterState $s, array $points)` puts points into stats (stat key => amount). The engine checks
  who may spend what (enough points, a stat that exists, nothing past its `max`) before it calls them.
- `attack(CombatState $c, CombatAction $a, Random $random)` plays one blow. The state is a party (the character first, then any
  companions) and its foes, each a `Combatant` of stats and hit points, and the action names the side, the actor and the target.
  The default rolls one die for the chance to hit and a second for the damage, both through `$random`, and applies the buffs of
  the two fighters: the attacker's `attack` scales the blow, the target's `defense` the guard it sets against it and the attacker's
  `damage` what is finally dealt. The `enemy_` multipliers of a fighter's buffs work the same way on the other fighter (a target's
  `enemy_attack` weakens the blow that lands on it). Override it for an action the config cannot say, such as a skill.
- `combatant(CharacterState $s)` turns a character into what it fights as: its stats with the bonus of what it wears, its hit
  points and its buffs. `regen(Combatant $c)` is the hit points the buffs of a fighter give (or take, if negative) at the start of a
  round, `flee(CombatState $c, Random $random)` whether a try at running gets away (by `combat.flee` unless overridden),
  `reward(CharacterState $s, string $monster, Random $random)` the `xp` and `gold` a beaten monster drops (its `xp`, and a whole number of
  gold from its range) and `duelPrize(CharacterState $winner, CharacterState $loser)` the `gold` and `xp` the winner of a duel takes.
- `daily(CharacterState $s, DayContext $ctx)` is what a new day does: it refills the budgets (adding what a character's choices
  give), heals, raises the dead when `day.revive` says so, drops the buffs that do not survive the day and rolls the bank's
  interest. It answers a `DayReport`: the character after the day and notes, each a `key` and its `params`, worded from
  `note.<key>`.
- `defeat(CharacterState $s)` is the character after dying, `restart(CharacterState $s)` the same character begun again after a
  finished cycle (the same choices, a fresh start, and a legacy that has grown), `score(CharacterState $s)` its score, and
  `roundEnd(array $characters)` whether the round ends now: a `RoundOutcome` naming a winning character's id or a reason, or null to
  go on. A hook that moves a character to another place (`daily()` when it raises the dead, `defeat()`) keeps it where it is when its place
  admits it, and otherwise takes it to the start place (the living) or to the first place `for` the dead, then the first `for` both.

## The config of a Traders ruleset

A Traders ruleset names `"family": "traders"` in its manifest. Its `config.php` is checked by `Traders\Rulesets\TradersRulesetSchema`, which lists
every problem it finds with the path of the setting ("universe.max_links must be at least 7, the most extra links a sector gets and the two the
chain gives every sector"), and `Traders\Rulesets\ConfigTradersRuleset` runs a game from it. The family is built in phases
([TRADERS_PLAN.md](TRADERS_PLAN.md#what-is-built)), and the universe and the captain's ship are done: a round has a universe of numbered sectors joined
by warp links and divided into zones, drawn on the galaxy map (`/map`, `GET /api/v1/map`), and a player signs up with a ship that earns turns, jumps along
the links, flies a plotted course, scans and keeps a record of the sectors it has explored. Ship classes, cargo, ports and trade come later. A ruleset whose config is only an identity (a name and a tagline) is still
"being forged"; one that tries to be a game and has problems is refused with every problem listed. [`rulesets/emberwake`](../rulesets/emberwake), the
family's demo, is a whole config with its wording to copy from, and `tests/rulesets/traders.php` (`traderstest`) is the engine tests' own, with
made-up numbers. A config that is a game needs a `universe` section (it may be empty, and then every default applies); `zones`, `turns`, `ship`,
`travel` and the core's sections are optional.

| Section | What it holds |
|---------|---------------|
| `universe` | `sectors` (10 to 5,000, default 1,000), `radius` (the radius of the disc the sectors are spread in, in light-years, 10 to 10,000, default 1,000), `layout` (only `web`, the default: a chain through every sector closed into a loop, then extra two-way links between near neighbours; the other layouts come with the round modes), `extra_links` (`min` and `max`, each 0 to 8, default 2 and 5: how many links a sector is given besides the two the chain gives it; it may end up with more, when other sectors choose it), `max_links` (the most links any sector may have, 3 to 20, default 10, and at least `extra_links.max` plus 2) and `name` (the template of a sector's name, with `{n}` for its number, default `Sector {n}`) |
| `zones` | Optional. `free_port` and `conflict`: `percent` (0 to 30, default 8) of the sectors each takes and `min` (0 to 200, default 3), the fewest sectors; the larger of the two counts is the zone's size, and the two together may take at most 60 percent of the sectors. `colors`: zone key (`open`, `concord`, `free_port`, `conflict`) => `#rrggbb` for the galaxy map (defaults are built in) |
| `turns` | Optional. How a ship earns turns: `per_tick` (1 to 1,000, default 2) turns every `tick_minutes` (1 to 1,440, default 2), held up to `cap` (1 to 100,000, default 2,500). A ship earns while its captain has been seen in the last `active_days` (1 to 365, default 30). The ship's page warns from `warn_percent` (1 to 100, default 90) of the cap. Turns are paid when a ship is next seen, for every whole tick since the last one paid, so no task is needed to hand them out |
| `ship` | Optional. `start_turns` (0 up to the cap, default 150): the turns a new ship starts with. `turn_multiplier` (0.01 to 10 with at most two decimals, default 1): what a jump costs in turns, and the multiplier that free flight's cost is scaled by. A half turn a jump (0.5) costs a turn for every two jumps, and the part of a turn not yet paid carries over. Ship classes, which will give each class its own multiplier, come with phase 3 |
| `travel` | Optional. `max_jumps` (1 to 100, default 20): the longest course the plotter plots and the autopilot flies. `free_flight`: `enabled` (default false), `speed` (light-years a turn, 0.1 to 10,000, default 12) and `cost_multiplier` (0.1 to 100 with at most two decimals, default 1); a flight costs ceil(distance / speed x cost multiplier) turns, at least one, times the ship's turn multiplier. `long_range_scan`: `enabled` (default false), `cost` (turns, 0 to 10, default 1), `reach` (jumps, 1 to 6, default 2) and `limit` (the most sectors it reports, 1 to 500, default 150). `fog`: `none` (default: the galaxy map shows every sector to everyone) or `explored` (a captain sees only the sectors its ship has visited or scanned, and the ships in the sector it stands in) |
| `round`, `messages`, `navigation`, `paths`, `layout`, `theme`, `themes`, `default_theme`, `images`, `modules` | The core's sections, read as for the other families (the schema checks their shape for now). The core's `map` section is not a setting here: the universe makes the map |

**The zones.** Every sector is in one of four zones. Concord Space is sector 1 and the sectors linked to it, and there is always exactly that much of
it. The free-port zone and the conflict zone are each one connected piece of the universe, grown outward from a random sector that no zone has yet, and
open space is everything else. In a small universe the second zone may be smaller than asked when there is no room left to grow it.

**Turns, travel and the explored record.** A ship earns turns by the clock, from where its last tick ended, and is paid them when it is next seen;
a ship that is full stops counting until it spends something, so turns above the cap are lost. What a warp jump, a free flight and the long-range scan
cost is in hundredths of a turn, so a ship with a multiplier of 0.5 pays nothing for its first jump and a turn for its second. The plotter finds the
shortest route by the fewest jumps. Every sector a ship visits (by a jump, a flight, the autopilot or a scan of its own sector) or sees from afar (the
long-range scan) is one row in its explored record, with when it was first and last seen; the rankings order ships by the number of sectors explored, then by
the fewer turns used. With `travel.fog` set to `explored` the ship is also put on the core's map as an occupant and the sectors it has explored are marked
seen there, so the galaxy map and `GET /api/v1/map` show a captain only those; with no fog the ships are left off the map, so that a map that shows every
sector to everyone does not show where everyone is.

**What the pages say.** The ruleset's lang file names the four zones, since a zone is a kind of terrain on the map: `terrain.open`, `terrain.concord`,
`terrain.free_port` and `terrain.conflict`. A key with no name is shown capitalised. The engine words the rest (the galaxy, ship and navigation pages, the
Round settings rows for the universe, turns and travel, every refusal, and the words of each action: `traders.done.<action>`), and a ruleset may reword any
of it by setting the same key. Emberwake does so for the page names and for a ship signing up and flying. A Traders game says *captain* where the core says
*empire* (`term.captain`), unless the ruleset sets its own `term.empire`. The sectors are named by the `universe.name` template and shown on the map
by their number.

**Own rules of a Traders game.** A game with rules of its own names a class in the manifest, extends `Traders\Rulesets\ConfigTradersRuleset` in the
namespace `RealmForge\Rulesets\<Key>`, and overrides the hooks it needs. So far there is one: `makeUniverse(Random $random)` returns the round's
`Traders\Universe` (the sectors with their positions and zones, and the two-way links between them), which the engine checks (the numbering, the
zones, the links, and that every sector can be reached from sector 1) before it stores anything. A hook is a pure calculation: it returns the
universe and never writes. The engine's map holds at most 5,000 sectors.
## Own rules

The engine talks to a ruleset through `Rulesets\RulesetInterface`. `Rulesets\ConfigRuleset` implements all of it from
the config file, so a ruleset with no special logic needs no class. For rules of its own, name a class in the manifest
(`"class": "EyeRuleset"`) and put it in `src/EyeRuleset.php`, in the namespace `RealmForge\Rulesets\<Key>`
(`RealmForge\Rulesets\Glassfalcon` for the key `glassfalcon`). It extends `ConfigRuleset` and overrides only the step or
hook that differs, for example `grow()` for a different growth curve or `daily()` for a daily prize. Other classes in
`src/` load from the same namespace.

A ruleset with a class may keep the numbers of its own rules in config sections of its own, next to the engine's
(`region_bonuses`, say). The engine's schema checks only the sections it knows and leaves other top-level sections
alone, so the class checks its own: in its constructor, after `parent::__construct($config)`, it lists every problem as
a path and a message (`region_bonuses.hills.max_share must be a number above 0, at most 1`) and throws
`InvalidRulesetException` with the list, as the engine's schema does. Pick section names the engine is unlikely to use,
and prefix them with the key if in doubt, because a later engine version that adds a section of the same name will check
it by its own rules.

Land whose output depends on more than its acres overrides `landOutput($state, $landType, $produces, $context)`,
which returns what one acre of the type makes this tick (by default its `produces`): coast that yields more while
support is high, or a river whose harvest swings with the dice. The engine multiplies it by the acres and the
production modifiers, so the class never copies the production loop.

**The ruleset's own actions.** `perform($key, $self, $target, $params, ActionContext $context)` runs one of
`ruleset_actions` once the engine has checked its parameters, protection and the round, and paid its turns and cost;
the acting empire and its target are locked in one transaction. `ActionContext` gives the time, the dice, the round's
`World`, and whether the action is queued. It returns an `Engine\ActionResult`: the new states (`self`, `target`),
notices for either side (`notify('target', 'pilfered', [...], named: false, mail: true)`: worded by `news.<event>`,
with `{empire}` the actor's name when `named`), public news (`post()`), timed effects (`effect()`) and `result`, the
numbers the player sees. Throwing a `GameError` refuses the action and keeps nothing, the cost included.
Every action, the ruleset's own included, runs once however often its form is sent (the one-time token in
`$csrf->field()`) and once per `Idempotency-Key` in the API; a ruleset whose views draw their own forms only needs to
print `$csrf->field()` in each.
`ConfigRuleset::perform()` applies `gives`, `meters` and `effects`; a class calls `parent::perform()` for the actions
it leaves alone. A queued action is paid for when it is ordered and performed when its time comes, checked again then.

**Net worth and ranking columns.** `networth($state)` and `rankingColumns($state)` are worked out with
`score($state)` each time an empire is saved; a class overrides them for worth that the weights can't express (land
worth more near the capital, say) or columns of its own, such as a rank title's number.

**Workers and buildings.** Workers never outnumber the people: when the population falls, each job loses workers in
proportion. Buildings with `acres` never stand on more land than the empire has: when land is lost, buildings go from
the last one in the list back, those on any land before those on a land type. An attack that `takes` land takes only
free acres. `onHire($state, $job, $count)` gives a new hire's skill (`skill.start`); a class overrides it for, say,
a building that trains recruits. Queued buildings count toward `max`, `requires` and `excludes` while under way.

**Once a day and once a night.** `daily(World $world, array $empires, Random $random)` runs once a day with every
empire's state and score. It returns news items; one that names an empire may also carry `resources` to add (or take,
below 0), `meters` changes, timed `effects`, and `change`, a function the engine runs on the empire's state under its
lock. `ConfigRuleset::daily()` hands out `daily_prize`. With `nightly.hour` set, `nightly($state, $context)` runs for
every empire once a day at that hour, after its actions queued for the night; what it reports is shown on the empire
page at the player's next visit, under "Since your last visit".

**Offers.** `offersFor(World $world, array $empires, Random $random)` runs with the daily run when the ruleset has
an `offers` section, after each kind's `chance` has been rolled. It returns items `['empire' => id, 'kind' => key,
'params' => [...], 'price' => [...], 'hours' => n]` (only `empire` and `kind` are needed; the rest default to the
kind's own); an empire out of play or a kind the ruleset does not have is skipped, and an empire that already has the
kind's `max_open` gets nothing. `ConfigRuleset::offersFor()` returns none. An action posts an offer with
`ActionResult::offer($kind, $params = [], $price = null, $hours = null)`. A class that extends `ConfigRuleset` needs
nothing more; only a ruleset that implements `RulesetInterface` itself must add `offersFor()`.

**Events.** `worldEvent(string $key, World $world, array $empires, Random $random)` runs when an event of the
`events` section that says `hook: true` strikes. $empires holds only the empires in the event's scope, with the numbers
`daily()` gets. It returns items in `daily()`'s shape (news, and for an empire `resources`, `meters`, timed `effects`
and `change`, an item may also end the round), which are applied by the same code, an empire in its own transaction; an
item for an empire outside the scope, or out of play, is left out, and an item that names no empire is public news. An
event that has only `hook` posts no notice of its own (its items carry their news); one with `resources`, `effects` or
`offer` as well changes the empires in scope first. `ConfigRuleset::worldEvent()` returns none, so a class that extends
`ConfigRuleset` needs no change; only a ruleset that implements the interface itself must add it.

**Pages and timed tasks.** A class that implements `Rulesets\RulesetPages` adds pages of its own under `/r/<key>/`
(`routes(ModuleRoutes $routes, Web $web)`, as a module does) and timed tasks (`tasks(RulesetTasks $tasks)`, each
named `<key>_<name>` on the admin page). Its templates live in `views/`. A page of actions needs none of this:
`views/empire/actions-<page>.php` replaces the engine's form for that page.

Battles, ops and settings that the config cannot describe use these hooks:

- `cannotBuild($state, $building)` gives why one more of a building may not be built (race, `requires`,
  `excludes`, `max`), or null; `mayTrain($state, $unit)` says whether the empire's race may train a unit.
- `newEmpire($choices)` and `newEmpireChoices()` build a new empire from the sign-up choices (its race).
- `score($state)` is the ranking score; `ConfigRuleset` uses the `score` weights.
- `autoAction($state)` picks the action for a WorldCalendar day slot with no plan, and for each turn a DailyTurns
  empire would lose (see `autoplay`); `ConfigRuleset` reads `autoplay`. `hasAutoplay()` says whether there is any
  such action at all, so the engine does no work for a game that has none; `ConfigRuleset` is true when `autoplay`
  has rules or a subclass overrides `autoAction()`. A class that overrides `autoAction()` without extending
  `ConfigRuleset` answers `hasAutoplay()` itself.
- `attackPower($type, $power, $attacker, $defender)` gets each battle round's attack power, after the units, the
  modifiers, morale, the type's bonus and the dice, and returns it, changed or not. A guerrilla strike might multiply
  it by the size of the defender's army.
- `defencePower($type, $power, $attacker, $defender, $units)` does the same for the defence, and gets the units
  fighting this round (`attackers` and `defenders`).
- `opChance($op, $ratio, $caster, $target)` gives an op's `chance` (0 to 1) and `exposure`, from the ratio of the
  caster's agents to the target's. `ConfigRuleset` gives the chance that the ratio times a roll on `combat.luck`
  reaches the op's `difficulty`. A class might make one empire's scrying always work.
- `opOutcome($op, $success, $ratio, $caster, $target)` runs after every op, worked or failed, and returns
  `caster` and `target` (new states), `effects` (timed: `side` caster or target, `modifier`, `value`, `minutes`),
  `notices` (private news: `side`, `event`, `params`) and `result` (added to what the caster is told).
  `ConfigRuleset`'s changes nothing. For an op on the caster's own empire, the engine keeps `caster`.
- `defeated($state)` says whether an empire has fallen, asked after every change once its score is worked out: null,
  or `['state' => 'dead'|'out', 'reason' => key]`. `ConfigRuleset` reads `defeat.when`; a class may judge by anything.
  `defeat()` gives the settings with their defaults filled in, and `restartState($old, $choices, $restarts)` builds the
  state of an empire that starts again (by default `newEmpire($choices)` plus `defeat.restart.keeps`).
  `mayRestart($old)` says whether a fallen empire may start again at all, before the `defeat.restart` settings are
  weighed; false refuses it with `restart_off`. `ConfigRuleset` returns true.
- `resultNote($state)` gives the lang key of a short note to print beside an empire in its round's final results (a
  finalist, say), or null for none; it is asked while the final standings are built, so it sees the state the empire
  ended with. `ConfigRuleset` returns null. See "Rounds that end from play".
- `targetFields($state)` adds public fields of the ruleset's own to a rival's row in the target list (what a computer player's
  strategy reads, and what the War page and `GET /api/v1/targets` show): a map of key to a string, number, bool or null.
  Return only what a person could already see on the public pages, since every player can read it. The engine's own
  keys are never overwritten (see "Computer players"). `ConfigRuleset` returns an empty list.
- `roundRules()` gives the `round` section with its defaults filled in; `lateStart($state, $day)` and
  `fewRemain($live, $world, $random)` are the hooks of "Rounds that end from play".
- `battleOutcome()` and `opOutcome()` may also return `defeat`, a fall the numbers do not show (a killed leader):
  `['side' => 'attacker'|'defender', 'state' => 'dead'|'out', 'reason' => key]` (`caster` or `target` for an op), or a
  list of them. An `ActionResult` does the same with `defeat('target', 'out', 'exiled')`, and
  `restore()` brings an `on_out` action's target, an empire that is `out`, back into play. When an attack, op or action
  is what takes an empire below a `when` condition, the empire that did it is named in the notice.
- `setting($state, $key)` is an empire setting's value, the player's or the default. `validateSetting($key, $value,
  $state)` may refuse a new value with a language error key, after the engine's own checks.
- `mayCast($state, $op)` says whether the empire may cast an op at all, beyond its group and tier (raise or lower
  the op tier in `EmpireState::$opTier` from an action or a tick).
- `treatyModifiers($type, $role, $me, $partner, $hoursHeld)` adds modifiers for one side of a treaty in force, on top of
  its terms: `$role` is proposer or acceptor, `$me` and `$partner` give `land`, `score` and `networth` as last saved,
  and `$hoursHeld` counts whole hours since signing (a treaty worth more with a bigger partner, or the longer it lasts).
  `ConfigRuleset`'s adds none. A tick sees the same partners in `TickContext::$partners`.
- `modifierSources($state)` lists where the empire's standing modifiers come from, for the empire page's bonuses panel
  and the API: its race, each building with modifiers (per_building applied for the count owned) and each chosen
  option. A ruleset that overrides `modifier()` or `bonus()` with modifiers of its own lists each of its rules here
  too, as kind `rule` keyed by the rule's name (`tech`, `region:ridge`): the panel names it by lang `rule.<key>`, or
  else `rule.<first part>` with the rest named after it ("Region (Ridge)"). The totals shown are always `modifier()` and
  `bonus()` themselves, for every modifier a source lists; modifiers that hold only during an action stay out. The
  round's own modifiers (`round_modifiers`) list themselves, as kind `round` keyed `round:<key>`.
- `roundModifiers()`, `chooseRoundModifiers($keys)`, `withRoundModifiers($keys)` and `activeRoundModifiers()` are the
  round modifiers of the config (see "Round modifiers"): `ConfigRuleset` implements them, and a ruleset class
  keeps them.
- `roundGoals()`, `chooseRoundGoal($key, $target)`, `seasons()` and `chooseSeason($key)` are the goals and seasons of
  the config (see "Round goals" and "Seasons and tournaments"): `ConfigRuleset` implements them, and a ruleset class
  keeps them. A class that refuses a combination does it in its constructor, as for modifiers.
- `navigation()`, `paths()`, `layout()`, `theme()`, `messages()`, `diplomacy()`, `computer()`, `nations()` (the
  `diplomacy.nations` section) and `groupAttacks()` (`combat.group`) give the config sections of that name with their
  defaults filled in (see "Navigation", "Paths", "Layout and style", "Colours and themes", "Switching off alliances, aid and
  messages", "Computer players", "Nations" and "Group attacks"). `ConfigRuleset` reads the config, so a class that extends it needs nothing; only a ruleset that
  implements `RulesetInterface` itself must add them.
- `onTransfer($goods, $from, $to, $kind)` sees goods passing between empires before the receiver gets them (`$kind`:
  `deal`, each side's part of a trade deal; or `aid`) and returns `goods` (what arrives: the engine never lets more of
  an item arrive than was sent) and `to` (the receiver's state, changed if the goods do more than add up). Goods lost
  on the way are gone. `ConfigRuleset`'s passes everything through.
- `battleMorale($state)` is each side's morale in battle; `ConfigRuleset` reads `combat.morale` by unrest level, and a
  class may read a meter instead.
- `extraDefenders($type, $defender)` adds units to the defence for one battle (a draft), and
  `settleExtraDefenders($type, $defender, $extra, $survivors)` decides what becomes of those that survived.
- `fight($type, $attacker, $sent, $defender, $random)` fights the battle; `ConfigRuleset` fights `Engine\Battle`. A
  class may fight its own and return the same shape; the engine refuses one that loses more units than fought.
- `battleOutcome($type, $battle, $share, $attacker, $defender)` runs once the battle is over, won or lost, with the
  battle's numbers and the type's `share` after cuts for repeat attacks. It returns `attacker` and `defender` (the new
  states), `gains` (moved to the attacker), `destroyed` (lost by the defender for nobody) and `effects`: timed effects,
  each a `side` (attacker or defender), `modifier`, `value` (a multiplier) and `minutes`. A nuclear strike might
  destroy land and people and put a sanction on the attacker's income. `ConfigRuleset`'s version applies `takes` and
  `share` on a win; call it with `parent::` for the attack types you leave alone.
  For an attack type with no battle, `$battle` is empty and won, with a `roll` from 0 to 1 that the class may use
  (a missile shot down, a strike that backfires on the attacker).

### Fields in the admin's player editor

The player editor of the empire family (`/admin/players/{id}`, [CORE_SPEC.md](CORE_SPEC.md#admin-panel)) edits what every
ruleset has: the name, the turns, protection, and an amount for each resource, land type, building, unit, job, meter, the
people and the tax rate. State a ruleset keeps for itself (a stand's street, a style, a cook count in a table of its own) is
not among them. A ruleset class adds those fields with two hooks; `ConfigRuleset` has no fields and refuses every name,
so a ruleset that does not override them shows the editor it always had.

- `editorFields(EmpireState $state, EditorContext $context)` returns the fields to show, in order, each filled in with the
  current value. Every field is an array with a `name`, a `label`, a `type` and a `value` (text), and optionally a `group`
  and a `note`. `name` is letters, digits and underscores, and brackets nest (`crew[cooks]`); it is unique in the list. The
  engine moves it under `ruleset[...]`, so the form posts it as `game[ruleset][crew][cooks]` and it can never clash with an
  engine field. A field with no `group` goes under the ruleset's name. The types are:
  `text` (one line; `max_length`, 255 by default), `number` (whole) and `decimal` (four places), both with an optional `min`
  and `max` (0 and 1,000,000 by default), `choice` (`options`: value => label, shown as a select), `checkbox` (an action,
  done when ticked, so `value` is empty) and `note` (a paragraph in `label`, with no name or value). A field that breaks
  these rules is a bug in the ruleset and ends in a `LogicException` on the page.
- `editorSet($field, $value, EmpireState $state, EditorContext $context)` sets one field and returns the empire's state. The
  engine has already checked the value against the field (a number in its bounds, one of a choice's options, a text within
  `max_length`, a checkbox ticked) and left out every field that is blank or already holds its value, so the method gets
  only real changes: a string, an int, a float, or `true` for a checkbox. It runs once for each changed field, in the
  form's order, inside the one change of the empire that also works out the score and checks defeat. A ruleset that keeps
  the value in the empire's `extra` returns `$state->with(['extra' => ...])`; one that keeps it in a table of its own writes
  it through `$context->db` and returns `$state`. To refuse a value, throw a `GameError`: the whole save is rolled back, the
  standard fields and the admin log with it, and the admin reads the error.
- `EditorContext` holds `db` (the editor's transaction is open: this is the one ruleset hook with a database, for the
  ruleset's own tables, whose names start `<key>_`), `empireId`, `userId`, `roundId` and `now`.

The fields follow the amounts, and only a gamemaster or an administrator sees or posts them (a moderator gets no game
section; a crafted post is refused with `role_not_allowed`, as for the standard fields). Each changed field is its own admin
log row with the save's reason: the action is `empire.<key>.<field>` (brackets as dots: `empire.cornerkings.crew.cooks`;
at most 48 characters) and the changes are `{<name>: {from, to}}`. When `editorSet()` keeps a value inside limits of its own,
the next `editorFields()` shows what stuck, and the log row says what was `requested` besides.

```php
final class KingsRuleset extends ConfigRuleset
{
    public function editorFields(EmpireState $state, EditorContext $context): array
    {
        return [
            ['name' => 'street', 'label' => 'Street', 'type' => 'choice', 'group' => 'Stand',
                'options' => ['main' => 'Main Street', 'dock' => 'Dock Street'], 'value' => (string)($state->extra['street'] ?? 'main')],
            ['name' => 'cooks', 'label' => 'Cooks', 'type' => 'number', 'min' => '0', 'max' => '10', 'group' => 'Stand',
                'value' => (string)$context->db->fetchValue('SELECT cooks FROM cornerkings_stand WHERE empire_id = :id', ['id' => $context->empireId])],
        ];
    }

    public function editorSet(string $field, string|int|float|bool $value, EmpireState $state, EditorContext $context): EmpireState
    {
        if ($field === 'street') {
            return $state->with(['extra' => ['street' => $value] + $state->extra]);
        }
        if ($field === 'cooks') {
            $context->db->execute('INSERT INTO cornerkings_stand (empire_id, cooks) VALUES (:id, :n) ON DUPLICATE KEY UPDATE cooks = :n2',
                ['id' => $context->empireId, 'n' => $value, 'n2' => $value]);
            return $state;
        }
        return parent::editorSet($field, $value, $state, $context);
    }
}
```

### Own rules of an Orders game

Most Orders games need no class at all: `rulesets/reedmere`, the family's demo, is a config file, its wording, its pictures and a README. A game with rules of its own adds a class: it names it in the manifest the same way an Empire ruleset does and extends `Orders\Rulesets\ConfigOrdersRuleset`, in the
namespace `RealmForge\Rulesets\<Key>`. Its hooks are pure calculations that run inside the settlement's transaction: they return what
should change and never write. The ones that make a game of its own:

- `checkOrder(OrderDraft $order, BoardView $board)` is asked only about the extra order types the ruleset lists in `orders.extra`
  (`hold`, `move` and `support` are checked by the engine). It answers a refusal key or null. For an order given to a unit whose type has a
  `place` setting the engine has already checked the place as the setting says (`none`: there is none, `adjacent`: next to the unit on terrain its
  type may enter, `any`: on the map; `place_needed` or `bad_place`, `not_adjacent`, `blocked_terrain` otherwise), and `OrdersRulesetInterface::unitOrders()`
  gives the settings; a type with no setting is checked here alone, whatever place it names. For an order a side gives as a whole
  (`scope` `side`) the engine has already checked the type, whether a place is named as `place` says, that the place is on the map and the
  count against `per_turn`; the draft then has `unit` 0 (`$order->isForSide()`), the place in `to` (null for none) and the order's values in
  `extra`, and the `BoardView`'s `own` lists all the side's units in play, since none of them carries the order. `ConfigOrdersRuleset` accepts
  such an order when it has no `extra` values and refuses it with them, and does the same for a unit's order whose type has a `place` setting, so
  override `checkOrder()` for a type that carries values (or has no setting, which `ConfigOrdersRuleset` always refuses). The `BoardView` holds what the writer may
  know: the terrain and neighbours of the places, their own units, and who they are: `side` (their side's id), `seat` (the key of the
  seat, or null) and `state` (the values the ruleset keeps for the side). The engine stores an accepted order with its `place` (the
  `to` or `at` it named), `from` and `extra`.
- `settle(TurnOutcome $outcome, Board $board, Random $random, array $sides)` runs once the moves are made. `$outcome->orders` holds the
  turn's orders of the extra types, each `{unit, side, type, place, from, extra, slot}`: first those given to units, lowest unit id first,
  with `slot` null (those units held in place for the moves, and the report says so: `extra_order`), then those a side gave as a whole, with
  `unit` null, `from` null and the `slot` they held, by side id and slot. `$sides` is every side as a `SideState` (`sideId`, `name`, `status`, `units`, `state`, `seat`). It returns
  a `SettleResult`:

  | Field | Holds |
  |-------|-------|
  | `news` | News items, each `event`, `params`, `public` and `side` |
  | `notes` | Lines for a side's report, by side id, each a `key` (worded from `report.note.<key>`) and its `params` |
  | `states` | Side id => the side's new `state`, an array of values that replaces the stored one (an empty array clears it); a side not named keeps its own |
  | `create` | Units to add: each `side` (id), `type`, `place` and an optional `name` |
  | `remove` | Ids of units to take off the board, as a destroyed unit is |

  The settlement applies `states`, then `remove`, then `create`, before it works out the scores and asks `roundEnd()`. It refuses what
  cannot be done (an unknown side, type or place, a unit type on terrain it may not enter, a place where a unit stands, a side over the
  type's `limit`, a unit that is not in play, values that cannot be stored as JSON) by throwing, and the whole turn is rolled back, so a
  mistake in a class never leaves a turn half applied. New units can be ordered at once in the next turn, and a report tells the side
  about them (`changes`) and other sides who saw the place (`create` and `remove` events), worded from `report.change.*` and
  `report.event.create` and `report.event.remove`, which the ruleset may reword.
- `score(SideState $side)` and `roundEnd(array $sides, Board $board)` read the sides and the board as `settle()` left them. The settlement scores every side each turn, a side is also scored as it joins (after `startSide()` has put its units down), and a round that ends before any turn has settled scores its sides first, so the rankings and the results never rest on a 0 that nobody worked out. A `score()` that throws while a side joins or a round ends is logged and the side keeps the score it has; inside a settlement it rolls the turn back.
  `roundEnd()` is asked only while at least `sides.min_to_win` sides are in play (not `out`; a side `beaten()` has put out is not in play). The default is 2, because with a single
  side on the board the round would be won by whoever joined first, with nobody to play against; a game that wants a larger field before
  it can end sets a larger number (the schema refuses more than the seats of a seat game, or more than `sides.max`), and one that really
  is meant for a lone player sets 1. Below the minimum the turns go on as usual, sides are scored and rank, and only the win is held back;
  the round's own time and an admin ending it work as always. `roundEnd()` names a winner by its own rule, so it is also where a game
  decides what a tie means: answer a winner only when one side is really ahead, and answer `new RoundOutcome(null, 'reason')` to end a
  round with no winner when sides are level, which the engine then records as a shared first place.
- `beaten(SideState $side, Board $board)` is optional. It answers whether a side can never act again, and the settlement asks it about every
  side that is not out once the turn's moves are made and everything `settle()` asked for is applied, so `$side` has the units and values that
  left it and `$board` is the round as it now stands. A side it answers `true` for goes out at once, before the scores are kept and before
  `sides.min_to_win` is counted, so it stops counting towards a win in that same turn. Its news item (`news.orders_beaten`, with the side's `name`)
  and a note in its own report (`report.note.beaten`) say it was beaten, and a ruleset may reword both in its lang file. Any units it still has
  stay where they stand, and a side that is out stays out and is never asked again. Without the hook (the default answers `false` for everyone)
  a side that has lost everything just goes quiet, drifts to dormant through `idle` and is out only `idle.out_after` turns after that. A hook
  that throws is logged and counts as `false` for that side, and it must not write. Answer `true` only when nothing in the game could ever give
  the side a unit again, since there is no way back.

  ```php
  public function beaten(SideState $side, Board $board): bool
  {
      return $side->units === 0 && (int)($side->state['reserves'] ?? 0) === 0;
  }
  ```

  A beaten side has the status `out`, like one that stayed silent, so the rankings leave it out, the final standings put it below the others and
  its computer player stops waking; the news and the report note are where it is called beaten.
- `placeOwners(Board $board, array $sides)` is optional. A game that keeps track of who holds a place in its own side values (a claim that
  stays when the units move on) answers `place key => side id`, and the map shows it. `$board` is the round as it stands and `$sides` is every
  side with its `state`, so the answer is a calculation on what `settle()` stored; the hook runs whenever a page or the API draws the map and
  must not write. A ruleset that does not override it holds nothing and is drawn as before.

  ```php
  public function placeOwners(Board $board, array $sides): array
  {
      $held = [];
      foreach ($sides as $side) {
          foreach ($side->state['claims'] ?? [] as $place) {
              $held[$place] = $side->sideId;
          }
      }
      return $held;
  }
  ```

  The answer is checked before it is used: a key that is not a place of the map, a side that is not in the round or is out of play, and a value
  that is not a whole number are dropped, and a hook that throws is logged and counts as no answer, so the page always draws. Holding is
  public, like the rankings: everyone sees who holds each place they know of, in sight or not (a place a side has never seen is not on its
  map at all), so the answer must not give away anything a side would not show openly. The Map page tints a held place in its holder's
  colour, names the holder in the place's title, details, list of places and key (words `map.held_by`, `map.held_by_you`, `map.holder` and
  `map.held_key`, which a ruleset may reword), and `GET /api/v1/map` gives each place a `holder`. A computer player's view has each place's
  `owner`, the holder's side id or null.
- `orderPlaces(BoardView $board, string $type)` is optional. An order that may name any place of the map (a unit's order whose `place` is `any`,
  or an order a side gives as a whole that takes a place) is offered every place by default, which is a long list when the order can only go
  on a few of them. A ruleset that knows better answers the places this side may name for the type, as a list of place keys, and the orders page
  offers just those. A computer player's view lists them too (`order_places`, by order type), and the built-in strategy picks its place from
  them. Returning null, which is what the default does, keeps every place on offer. The list is a guide for choosing and nothing more: the
  engine's checks and `checkOrder()` still decide each order, so keep refusing a wrong place there. `$board` is the side's own view, so a list
  can follow what the side holds:

  ```php
  public function orderPlaces(BoardView $board, string $type): ?array
  {
      // a raise can only go on one of the side's own homes
      return $type === 'raise' ? array_values(array_unique(array_column($board->own, 'place'))) : null;
  }
  ```

  The answer is checked before it is used: a value that is not the key of a place of the map is dropped, and so is a repeat, and a hook that
  throws is logged and counts as null, so the page always draws. An empty list says the order has nowhere to go for the side right now: the
  page leaves the order out of a unit's Order list, and out of the side's orders when it has to name a place, and a computer player does not
  give it. The hook runs whenever an orders page or a computer player's view is drawn, so it reads and calculates and must not write. A type
  that is narrowed gets a place list of its own on the page (the field `place_any_<type>`), and the types that are not keep sharing the one
  list of the whole map (`place_any`).

## Tables

Most rulesets need no tables of their own. A ruleset that does puts its migrations in `migrations/NNNN_what.sql`,
recorded as `<key>/NNNN_what`. The Migrator applies the core's, then the shared features', then the family's, then the
ruleset's. Name every table `<key>_...` (`glassfalcon_eye_holders`), because the switch drops all of them when the
server moves to another ruleset. The rules for migration files are in [DEVELOPMENT.md](DEVELOPMENT.md#database-changes).

## Testing a ruleset

Engine tests use the made-up `test` ruleset in `tests/rulesets/test.php`, never a real game's balance (the Orders
family's tests use `orderstest`, in `tests/rulesets/orders.php`, the Saga family's `sagatest`, in `tests/rulesets/saga.php`, and the Traders family's `traderstest`, in `tests/rulesets/traders.php`). It lives
under `tests/`, is no package, and uses most config sections; the tests of newer sections (bank, pools, titles,
raiders, debt, net worth, offers, events and others) add theirs to its config themselves. `tests/rulesets/bare.php` has
no land, units or buildings, the shape of `cornerkings` and `seventh`, and `tests/rulesets/clock.php` is the `test`
ruleset on a daily clock. When you add to the schema, test the new setting either way and work the expected numbers
out by hand in the test's comments (`tests/php/ConfigRulesetTest.php`). A test server can play the `test` ruleset: set
`'game' => ['ruleset' => 'test']` in `config/local.php` (or `REALMFORGE_RULESET=test`), and `orderstest`, `sagatest` and `traderstest` the same way.

A ruleset package is checked by loading it: `new ConfigRuleset($config)` (`ConfigOrdersRuleset`, `ConfigSagaRuleset` or `ConfigTradersRuleset` for the other families, or the ruleset's
own class) lists every problem in the config file, and the ruleset's tests show them. The installer and the Ruleset page check only the
package: the manifest, the engine range and the files the package says it has (its class, its config and its themes' pictures). An Empire server whose ruleset's config has problems treats
the game as not playable yet and shows "being forged", the same as a config that holds only `turn_model`. The Orders, Saga and Traders
families are stricter: only a config with none of the family's game sections is "being forged", and one that tries to be a game
and has problems is an error that lists every one of them.

## Trust

Rulesets are trusted PHP, like modules: a config file is PHP, and a ruleset's class can do anything the game can. The
engine cannot tell good code from bad, and it keeps no list of rulesets it has reviewed, so a ruleset you add is yours to
judge. Install only rulesets you have read or whose author you trust.

The three demo rulesets are written new under RealmForge's license, CC BY-NC-SA 4.0 or later. A ruleset add-on states its
own license in its manifest.
