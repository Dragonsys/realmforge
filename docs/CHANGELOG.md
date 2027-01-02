# Changelog

All notable changes to RealmForge. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
versions follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased] - 0.9.0-dev

### Added

- The Traders parity checklist, [docs/TRADERS_PARITY.md](TRADERS_PARITY.md) (phase 1 of [docs/TRADERS_PLAN.md](TRADERS_PLAN.md)). It lists
  every feature of bnt-enhanced 3.3.0-dev, one row each with a short spec, the build phase that delivers it and its status (most are
  still to do, the core already covers some, and bnt-enhanced's own planned features are marked later). It also records the gaps in
  bnt-enhanced, the new names that replace the ones taken from the original game, and the questions I still have to decide
  ([#259](https://github.com/Dragonsys/realmforge/issues/259)).
- The Traders family and its universe (part 1 of phase 2 of [docs/TRADERS_PLAN.md](TRADERS_PLAN.md),
  [#260](https://github.com/Dragonsys/realmforge/issues/260), part of [#242](https://github.com/Dragonsys/realmforge/issues/242)). A ruleset that
  names `"family": "traders"` now loads and is checked, and the admin dashboard's Game family card can switch a server to it. The `universe` and
  `zones` sections of its config say how many sectors a round has, how wide they are spread, how many links each may have and how big the free-port and
  conflict zones are, and `TradersRulesetSchema` names every mistake in them. When a round starts, the game builds its universe in one step from the
  game's dice: numbered sectors in a disc with sector 1 at the centre, a loop through them with extra two-way links between near neighbours (never more than
  the ruleset's link limit, and every sector reachable from sector 1), and the four zones: open space, Concord Space (sector 1 and its neighbours) and a
  free-port zone and a conflict zone, each in one connected piece. The sectors are places of the core's map, so the galaxy map (`/map`) and
  `GET /api/v1/map` show them, with each zone in its own colour, and the family's own table `tr_sectors` keeps their zones. The admin has a Universe page
  to make the universe, or make it again before a ship has joined, and each is written in the admin log in the same transaction. A Traders game
  has a galaxy page, empty rankings and a Round settings page for the universe, and nobody can join a round yet: ships come with the next part. The
  engine ships a demo for it, `emberwake` (Emberwake, 120 sectors), and the tests have a made-up `traderstest` ruleset.
- Captains, ships and travel in the Traders family (part 2 of phase 2,
  [#260](https://github.com/Dragonsys/realmforge/issues/260)). Once a round has its universe, a signed-in player can sign up with a ship: a name, and
  it starts in sector 1 with the ruleset's starting turns (`tr_ships`, `tr_explored`). A ship earns turns as time passes (2 every 2 minutes up to 2,500
  by default, for as long as its captain has been seen in the last 30 days) and is paid the turns it missed the next time it is seen, in the action
  that sees it, so nothing has to run to hand them out. The ship's page warns from 90 percent of the cap and says when the turns will be full, and a
  captain can ask for a note in the inbox when they are (the `traders_reminders` task, every five minutes). A ship travels by warp jump along a
  link for a turn a jump times its turn multiplier (fractions carry over), by the course plotter and the autopilot (the shortest route up to 20 jumps, with
  its true turn cost; the autopilot stops when the turns run out, and the list of reasons to stop can grow), and, where the ruleset allows it,
  by free flight to any sector for ceil(distance / speed x cost multiplier) turns. The local scan is free; the long-range scan, also a ruleset switch,
  costs a turn and shows the sectors within two jumps. Every sector a ship visits or scans goes in its explored record, and the number of sectors
  explored is its score in the rankings. The game keeps its own date, the Galactic Standard Date (GSD 37.73 is day 37 and 73 hundredths since the round
  began), on the ship page and in the API. The galaxy page has a search for a sector number and a link to the ship's own sector on the map. A
  ruleset's config has three new sections, `turns`, `ship` and `travel`, checked by the schema (see
  [RULESETS.md](RULESETS.md#the-config-of-a-traders-ruleset)); the round's new settings show on the Round page, and the ruleset may ask the galaxy
  map to show a captain only the sectors its ship has explored (`travel.fog`). Every action is also in the API (`create_ship`, `move`, `free_flight`,
  `autopilot`, `local_scan`, `long_range_scan` and `turns_reminder`, with the reads `ship`, `plot` and `explored`; see [API.md](API.md#traders-games)) and gives
  the same refusals as the pages. When a round ends, its ships go with it (the final standings and the Hall of Fame keep them); a new round is a new
  universe and each captain signs up again in sector 1. Emberwake is now 0.2.0: a captain starts with 200 turns, free flight and the long-range scan are on,
  and it words the pages in its own voice.

### Changed

- The core's graph map may now have up to 5,000 places where a family asks for it (Traders does, for a universe of up to 5,000 sectors); every other
  family stays at 500. A graph of more than 150 places is drawn wider with smaller circles and all its links in one path, so a map of 2,000 places is a
  page of about 0.85 MB, and every place on any map has a CSS class for its terrain (`map-terrain-<key>`). The admin's Map page now writes the admin log
  when it makes the map again (`map.regenerate`), as the new Universe page does. The installer and the Game family card offer `emberwake` with the
  other demos.
- The Orders, Saga and Traders families no longer each carry their own copy of the same code. The `Game` classes take the core's services, their
  look (paths, layout, theme, images, the rankings columns to hide) and the round hooks from shared traits in `src/Core`
  (`FamilyGameServices`, `FamilyGameLook`, `DelegatesRoundHooks`), the `RoundRules` classes take their refusal of round modifiers, goals and
  seasons from `NoRoundExtras`, and the Saga and Traders schemas check the core's page sections with `FamilySchemaChecks`. Nothing changes for
  players or rulesets.
- The engine's demos and its example module also run on RealmForge 0.9: Hearthvale is version 1.26.1, Reedmere 1.3.1 and
  Brackenmoor 1.2.1 (all `^0.8 || ^0.9`), and the War Chronicle is 1.3.2 (`^0.8 || ^0.9`). Hearthvale, Reedmere and the War
  Chronicle no longer run on 0.7 ([#394](https://github.com/Dragonsys/realmforge/issues/394)).

## [0.8.0] - 2026-12-31

### Added

- The Saga family's contract, a test ruleset and its demo (phase 1 of [docs/SAGA_PLAN.md](SAGA_PLAN.md)). A ruleset that names `"family": "saga"` now
  loads and is checked: `SagaRulesetInterface` is the contract, `ConfigSagaRuleset` runs the plain game from the config file (a
  character begins from its class and the other choices it made, a blow hits and hurts by the stats the config names, a new day
  refills budgets, heals, raises the dead and pays the bank's interest, a defeat costs gold and experience, a finished cycle begins
  again with a legacy), and `SagaRulesetSchema` names every problem in that file, with the cross-references between stats, classes,
  items, monsters and places. The contract leaves room for races and specialties beside classes, timed buffs, companions and groups of
  foes, several budgets, interest and a reset cycle. `SagaFamily` is registered in `config/families.php` and `sagatest`, a made-up game
  under `tests/rulesets/`, is the family's test ruleset. Like every family it also ships a demo from the start: Brackenmoor
  (`rulesets/brackenmoor`), a small moorland adventure with three stats, two callings and three places of origin, eight levels, eight
  items, four monsters and six places around a hamlet, all in its config and wording and without pictures (they come when the family
  is complete). It is registered in `Rulesets::FAMILY_DEMOS`, so the admin's Game family card starts a switch to Saga with it.
  `saga` is now a reserved ruleset key ([#256](https://github.com/Dragonsys/realmforge/issues/256)).
- Characters and places for the Saga family (phase 2 of [docs/SAGA_PLAN.md](SAGA_PLAN.md)). A server that runs a Saga ruleset can now start
  a round, and a signed-in player makes a character from the choices the ruleset offers (a name, a calling and where it is from), reads its
  sheet, puts the stat points of a new level where they like, and walks between the places of the game. A walk follows a link from the
  place the character stands in, only to a place that admits it (a place may be for the living, the dead or both) and only if it can
  pay what the place costs in budgets, a new `cost` setting of a place. A new day runs from the scheduler for each character in a
  transaction of its own: budgets refill with their carry-over and cap, health is restored, the fallen are raised and taken back to the
  start, and the bank pays interest. A game day may be shorter than a real day, and a character that missed days (a server that was down) is
  given each one in turn. News tells of new characters, levels reached and falls, and the rankings and Hall of Fame list characters with
  their level. The same three actions are in the JSON API (`create_character`, `spend_points` and `move`, with `character` and `place`
  lists). Fights, items, shops and the bank's deposits follow in the next entry. The Saga tables (`saga_characters`, `saga_stats`,
  `saga_budgets` and `saga_days`) come with the family's first migration, the `SagaRulesetInterface` gains `advance()` and `spend()`, and
  Brackenmoor 1.1.0 makes its outer places cost journeys. Some code that only the Orders family had is now shared by both families
  (`SharedRanks`, `ClosedModuleHost`, `FamilyGameBasics`, `ApiParams` and `FormActions`) ([#257](https://github.com/Dragonsys/realmforge/issues/257)).
- Items, shops and combat for the Saga family (phase 3 of [docs/SAGA_PLAN.md](SAGA_PLAN.md)). A character now wears gear in the slots of the
  ruleset's item types (what it wears adds to its stats and, through vitality, its hit points), buys and sells at the prices and buying share
  of the config in a place with a shop, keeps gold in the bank, and uses remedies that heal and leave a buff behind. Meeting a monster
  spends the budgets `combat.cost` names and begins a fight that is played a round at a time on a page of its own: the player strikes
  or tries to run, the monster answers, the buffs apply their multipliers and regenerate, and the fight is kept between page loads. A
  victory pays experience and gold, which can bring a level, and a defeat takes what the ruleset's death rules say, each in the same
  transaction as the last blow. In a place with the `pvp` action a character can challenge another that stands there: the duel is played
  out at once against that character's saved stats, gear and full health, whether or not its player is about, the winner takes a share of
  the loser's gold and experience, and both sides are told in the news and can read the fight blow by blow in the fight log. The same
  actions are in the JSON API (`buy`, `sell`, `deposit`, `withdraw`, `equip`, `unequip`, `use_item`, `fight`, `attack`, `flee` and `pvp`,
  with the `inventory`, `fight`, `fights` and `fights/{id}` lists, and the place's offers). The config gains `combat.cost`, `combat.flee`,
  `items.<key>.buff` and a `pvp` section, and the `SagaRulesetInterface` gains `pvp()`, `combatant()`, `regen()`, `flee()`, `reward()` and
  `duelPrize()`; `attack()` now applies the buffs' multipliers. The tables are `saga_inventory` and `saga_fights`. Resting at an inn or
  a healer, training, loans and the lottery are not built yet. Brackenmoor 1.2.0 plays: a stall and a bank at Kettlewick, poultices and
  draughts, a chance to flee, and duels on the reed track and at Heathrise ([#258](https://github.com/Dragonsys/realmforge/issues/258)).
- An Orders ruleset can narrow the places an order may name. An order that may name any place of the map used to be offered every one of
  them, which is a long list when it can only go on a few (a raise that can only go on one of the side's own homes showed 52 places when
  three would do). A ruleset class may now answer the optional `orderPlaces(BoardView $board, string $type)` hook with the places a side may
  name for an order type. The orders page then offers just those, an order with nowhere to go is left out, and the computer players pick their
  place from the same list. A ruleset that does not override the hook is offered and played as before
  ([#359](https://github.com/Dragonsys/realmforge/issues/359)).
- A line on a round's Hall of Fame that says how the round ended, so the story is closed for the players once the news page
  has gone quiet: "Thornwick was the first to reach 5,000 silver and took The Long Winter", or "The year turned on The
  Barley Moon, and Brightmere stood highest with a score of 940". The latest round on the Hall of Fame and each past round's
  page show it, worded from the round's stored end reason, who finished first and any goal, by the lang of the ruleset the
  round was played with. The engine's `hall.ended.<reason>.<placed>`, `hall.ended.<reason>` and `hall.ended.<placed>` lines
  are the default for the Empire and Orders families, and a ruleset overrides any of them in its own lang file. A round that
  ended before its reason was kept shows no line. Hearthvale (1.26.0) and Reedmere (1.3.0) word the endings in their own
  voices. `Lang::measure()` now words a goal's measure for both the Round page and this line ([#366](https://github.com/Dragonsys/realmforge/issues/366)).

### Changed

- The engine's demos and its example module also run on RealmForge 0.8: Hearthvale (now 1.26.0) and Reedmere (now 1.3.0) both name
  `^0.7 || ^0.8`, and so does the War Chronicle (1.3.1).
- The planned Tabletop family (board and card games played as matches) is dropped from the docs, and the later families move up
  a release: 0.8.0 is now the Saga base, 0.9.0 Traders, 0.10.0 Saga parity and 0.11.0 Manager
  ([#387](https://github.com/Dragonsys/realmforge/issues/387)).

## [0.7.0] - 2026-12-29

### Added

- The Orders family's contract, its first pages and a test ruleset (phase 1 of [docs/ORDERS_PLAN.md](ORDERS_PLAN.md)). A
  ruleset that names `"family": "orders"` now loads: `OrdersRulesetInterface` is the contract, `ConfigOrdersRuleset` runs a
  whole game from its config file, and `OrdersRulesetSchema` checks that file and names every problem it finds, the turn
  settings, the units, the seats and what each starts with, and the rest. `OrdersFamily` is registered in
  `config/families.php`, and its `Game` answers the core's pages: the round starts with its map and its first turn open, the
  rankings, news, Hall of Fame and the Map page work, and a player's page at `/orders` shows the open turn and its deadline
  (the core's own links to `/empire` land there). Turns are stored rows that a scheduler task, `turns`, settles once the
  deadline of the ruleset's fixed hour has passed: two runners settle a turn only once, a server that was down settles one
  turn and does not catch up in a burst, and in this phase everything simply holds, so the turn number advances and
  nothing moves. The family's tables (`ord_sides`, `ord_units`, `ord_turns`, `ord_orders`, `ord_results`, `ord_events`,
  `ord_reports`, `ord_control`) come in `database/migrations/orders/0001_orders.sql`, and the round's end clears them.
  The core's map gains a `unit` occupant, one to a place, and a viewer made of several things: a viewer may carry `things`
  (a side and all its units), sees what any of them sees, has every one of them marked `mine`, and keeps its explored
  places as one, so they outlive any unit. A viewer of a single thing reads exactly as before. The hook points
  `orders.set` and `orders.resolved` are declared (module API 2), and `orderstest`, a small made-up game under
  `tests/rulesets/`, is never an installable package: the installer and the Ruleset page do not list it ([#246](https://github.com/Dragonsys/realmforge/issues/246), part of
  [#239](https://github.com/Dragonsys/realmforge/issues/239)).
- Sealed orders for the Orders family (phase 2 of [docs/ORDERS_PLAN.md](ORDERS_PLAN.md)). A player joins the round from
  the `/orders` page or the `join` action, taking a seat or a free place with a name of their own, and the ruleset's
  `startSide()` puts the side's units on the map; joining is refused with `already_joined`, `no_such_seat`, `seat_taken`,
  `bad_side_name`, `side_name_taken` or `join_closed`. The `OrderBook` keeps one order per unit for the open turn, the latest only,
  with a revision count and the time of the last change: hold, move (with an optional list of places to fall back to), support
  a hold and support a move. An order is checked as it is written against what the writer can know (the unit, the places, the
  terrain and who is next to whom) and refused with `not_your_unit`, `unit_gone`, `bad_order`, `bad_place`, `not_adjacent`,
  `blocked_terrain`, `cannot_move`, `support_off` or `too_many_choices`, never because a place is empty or occupied. Every change
  runs in one transaction that locks the turn's row, so it cannot slip past a settlement, and a write once the lock before the
  deadline has begun is refused with `turn_closed` and saves nothing; several orders sent together are all kept or none. Orders
  stay sealed: no page, API answer, module call or admin view shows another side's orders for the open turn, and the admin
  gets only how many sides have written and the names of those who have not. `/orders` has a plain form for each unit that
  works without scripts, and the API gains the `turn` and `orders` reads, a `side` in `GET /api/v1/me` and the actions `join`,
  `set_order`, `set_orders`, `clear_order`, `clear_orders` and `rename_unit` (see [docs/API.md](API.md#orders-games)). A ruleset
  can turn on `idle.dormant_after` and `idle.out_after` to mark a side that writes no orders dormant and then out; its next
  order makes a dormant side active again, and an out side keeps its units but can no longer give orders. A ruleset's new
  `sides.rename_units` lets players name their units. The hook `orders.set` now fires, carrying the units that changed and never
  what the orders say. Migration `orders/0002_side_names` keeps side names unique in a round, and the core's `GameMap` gains
  `placeNames()`. The Round page of an Orders game also says "A turn lasts" again: that line shared its lang key with the Empire family's "One turn of production is", and the later definition silently won, so it now has a key of its own ([#247](https://github.com/Dragonsys/realmforge/issues/247), part of
  [#239](https://github.com/Dragonsys/realmforge/issues/239)).
- Orders are settled all at once (phase 3 of [docs/ORDERS_PLAN.md](ORDERS_PLAN.md)). The `turns` task no longer treats every
  turn as everyone holding: `Resolver` is a pure function of the board and the orders, with no database, clock or dice, and
  settles them by the plan's rules. An order that cannot be carried out becomes a hold with its reason, a support counts only
  if what it names is really going on and is cut by another side's valid move into the supporter's place (even if that move
  bounces, but not by the move it is aimed against), and strengths are compared strictly, so a tie favours nobody, two equal
  units leave an empty place empty, units never swap, a side never dislodges its own unit, and chains and rotations of three or
  more all move together. A unit that is pushed out is destroyed, or with `resolution.dislodged` set to `retreat` falls back to
  the first place of its list that is free, next to it, not where the attacker came from and not a standoff, with clashing
  choices moving on. The settlement runs in the turn's one transaction: it writes a row of `ord_results` for every unit, moves
  and removes units on the map and in `ord_units`, calls the ruleset's `settle` hook (with dice seeded from the round and the
  turn number) and `roundEnd`, keeps each side's score through the ruleset's `score`, and keeps counting idle sides. A ruleset
  that ends the round ends it once the turn is committed, and a failure anywhere, a ruleset's hook included, rolls the whole turn
  back. The ruleset's `orders.support.foreign`, `resolution.dislodged` and `resolution.retreat.max_choices` now take effect.
  The resolver is covered by a test for every case of the plan, each played on a 4-neighbour grid, an 8-neighbour grid, a hex map
  and a graph with the orders shuffled and the units renumbered, by seeded property tests over generated boards, and by tests of
  the settlement against a database ([#248](https://github.com/Dragonsys/realmforge/issues/248), part of
  [#239](https://github.com/Dragonsys/realmforge/issues/239)).
- A turn report for every side of an Orders game (phase 4 of [docs/ORDERS_PLAN.md](ORDERS_PLAN.md)). Settling a turn now writes
  what happened to `ord_events` (moves, bounces, standoffs, cut and void supports, units pushed out, falling back or destroyed)
  and stores a report for each side in `ord_reports`, in the same transaction as the rest, so a failure leaves no events and no
  reports. A report always tells a side what became of each of its own units and why, and shows the rest of the board only as
  far as the side could see it at the start or at the end of the turn under the game's fog; a unit seen arriving comes without
  its origin, and a blocker the side could not see is "something you could not see". The ruleset's `reports.reveal` (`all`,
  `seen` or `none`) says how much of the orders behind those events a side learns. The report also carries the board as the
  side sees it, the notes the `settle` hook left for it, its score and rank and the next deadline. Players read them at
  `/reports` and `/reports/{turn}` (plain pages, renamable through `paths.reports`, linked from the orders page and the menu),
  and through `GET /api/v1/reports` and `/reports/{turn}` (an unknown turn is `no_such_turn`); nobody can reach another side's
  report. Each side gets a news item pointing to its report, next to the public one for the turn. A new **Turn** page at
  `/admin/turn` (gamemaster) shows the open turn, moves its deadline (never into the past or past the round's end, and written
  to the admin log) and shows how many sides have written orders and which have not, never the orders themselves. To make that
  possible without teaching the core about any family, a family can now add admin pages (`FamilyAdminPages`), and an API list
  name may end in placeholders such as `reports/{turn}` ([#249](https://github.com/Dragonsys/realmforge/issues/249), part of
  [#239](https://github.com/Dragonsys/realmforge/issues/239)).
- The settle hook of an Orders ruleset can now read and change the game, where before it could only watch
  ([docs/ORDERS_PLAN.md](ORDERS_PLAN.md#after-phase-4-the-settle-hook-can-act)). `settle()` takes a fourth argument, every
  side of the round with its seat, status, units in play and its own `state` values, and `TurnOutcome::$orders` lists the
  turn's orders of the ruleset's own types (unit, side, type, place, `from` and the decoded `extra`), which the resolver still
  holds in place. The `SettleResult` can carry `states` (a side's new values, written to `ord_sides.state`), `create` (units to
  add, put on the map the way a joining side's units are) and `remove` (units to take off, ended like a destroyed one). The
  settlement applies them in the turn's one transaction before it scores the sides and asks `roundEnd()`, and a request it
  cannot carry out (an unknown side, type or place, ground a type may not enter, a place that is taken, a unit that is not in
  play, values that cannot be stored) rolls the whole turn back. The turn report lists a side's own new and lost units as
  `changes`, and other sides see them as `create` and `remove` events where they could see the place. The order check's
  `BoardView` now knows its writer's side, seat and values, and a new ruleset key, `rankings.tiebreak` (`none` or `units`),
  decides how sides with the same score rank (`units` by default, as before). Because the family is not released yet, the interface changed in place
  ([#324](https://github.com/Dragonsys/realmforge/issues/324), part of [#239](https://github.com/Dragonsys/realmforge/issues/239)).
- Orders a side gives as a whole, with no unit to carry them ([docs/ORDERS_PLAN.md](ORDERS_PLAN.md#orders-a-side-gives-without-a-unit)). An extra order
  type in `orders.extra` can now be written as a list of settings with a `scope`: `unit` (as before) or `side`, and a side-scoped type says whether it
  takes a place (`place`: `required`, the default, `optional` or `none`) and how many of it a side may give in a turn (`per_turn`, 1 by default).
  A side writes such an order in a numbered slot, replaces or takes it back like a unit's, and the same guarantees hold: one transaction, the turn's
  row locked, `turn_closed` once orders are locked, `no_side` and `side_out`. The engine checks the type, the place and the count first
  (`bad_order`, `place_needed`, `bad_place`, `too_many_orders`), then asks the ruleset's `checkOrder()` with a draft that has no unit
  (`OrderDraft::isForSide()`). The orders are stored in the new `ord_side_orders` (migration `orders/0003_side_orders`), count as writing for the
  idle rules, are never shown to another side, a module or the admin (the admin's turn progress only counts a side that has given some), and
  reach the settle hook in `TurnOutcome::$orders` with `unit` null and a `slot`, after the orders of units; the side's own report lists them.
  Players give them from a new section of `/orders` (with a new route, `/orders/side-order`) and through the actions `set_side_order` and
  `clear_side_order`; `GET /api/v1/orders` and the side in `/me` carry `side_orders`, and `clear_orders` takes back both kinds. Entries of
  `TurnOutcome::$orders` gained a `slot` key (null for an order of a unit), the hook `orders.set` a `slots` list, and `OrdersRulesetInterface` a
  `sideOrders()` method; the family is not released, so they changed in place ([#326](https://github.com/Dragonsys/realmforge/issues/326), part of
  [#239](https://github.com/Dragonsys/realmforge/issues/239)).
- A **Game family** card on the admin dashboard. It lists every family the engine ships under a readable name, marks the one
  the server runs, and has one drop-down of the other families. Choosing one starts that family's first game: its demo
  (`Rulesets::FAMILY_DEMOS`, `hearthvale` for Empire and, since [#313](https://github.com/Dragonsys/realmforge/issues/313), `reedmere` for Orders) when it is offered, else its made-up test ruleset (`Rulesets::TEST_RULESETS`,
  `test` for Empire, `orderstest` for Orders), labelled as a test game and used only while the family has no package of its own; a family with
  neither is listed but not offered. The Ruleset page now lists only the games of the family the server runs, so Orders shows
  just itself and Empire never shows `test`, and it refuses a ruleset of another family with a note that points to the card.
  Both forms post to the same switch, with the same form token, role, confirmation and refusals, and the server works the
  starting game out from the family again. `RulesetSwitch` takes the offered test ruleset as well as installed packages, and
  the new family's migrations run on the switch, so the `ord_` tables exist after a switch to Orders, and switching back lands
  on Hearthvale ([#312](https://github.com/Dragonsys/realmforge/issues/312)).
- Reedmere, a small playable demo of the Orders family, ships in `rulesets/reedmere` the way Hearthvale ships for the Empire family, and
  a server that switches to Orders now starts with it instead of the made-up `orderstest`. It is a river delta on a grid of eight
  columns by six rows, with reed beds, fen, low hills, a channel and four staithes at the one place the river can be crossed on
  foot, and four fen-houses (alder, heron, otter and sedge) that each begin with a watchtower, a warband and a reed barge. It is a
  whole game from its config alone, with no class of its own: turns settle once a day at 20:00 UTC with orders closing ten minutes
  before, support may help a rival's unit, a unit that is pushed out retreats to one of up to three places it listed, a house
  that stays silent goes dormant after three turns and drops out after four more, a side sees what lies within two steps of its units
  and keeps what it has seen, and each unit standing is worth ten points. Every place, unit, house and piece of
  ground is worded in `lang/en.php`, and its painted art is listed below. `orderstest` stays under
  `tests/` for the engine's own Orders tests and is still the fallback for an Orders family with no package, so the made-up game
  never shows on a server that has Reedmere ([#313](https://github.com/Dragonsys/realmforge/issues/313)).
- The rows a computer player's strategy gets from `ComputerContext::targets()` now carry `uid`, the id of the player who
  owns the empire. Rulesets keep named enemies and allies as player ids in an empire's own state, but a row held only the
  empire id, so a strategy had no way to tell which row was the one it meant. The id is the one the message directory
  already lists; the rows are built in `Targets::list()`, so the War page's list and `GET /api/v1/targets` show it too
  ([#290](https://github.com/Dragonsys/realmforge/issues/290)).
- A ruleset can add public fields of its own to the rows of the target list. A computer player's strategy used to see
  only a rival's ranking columns, so a game ranked by cooks could not tell which of a rival's cooks were covered by
  permits. `RulesetInterface::targetFields(EmpireState $s)` returns extra key => value pairs (strings, numbers, bools or
  null) for the rival whose state it is given, and the engine merges them into that rival's row, so strategies read them
  from `ComputerContext::targets()`; the War page's list and `GET /api/v1/targets` carry them as well, which is why
  they must be things a person could already see on public pages. The engine's own keys are never overwritten, and a
  value that is an array or an object is dropped. `ConfigRuleset` returns an empty list, so existing rulesets look the
  same ([#291](https://github.com/Dragonsys/realmforge/issues/291)).
- A ruleset can have the round ask its `fewRemain()` hook in the last days, however many empires are still in play
  (`round.end.days_left`, 1 to 365, off by default). Until now the hook was asked only once the empires in play had
  dropped to `round.end.remaining`, which left no way for a finale to start near the round's date. Once a round that has
  an end date is that many days or fewer from it, the engine asks after every fall and in every daily run, ignoring
  `remaining` and `min_started` from then on, and a ruleset that answers null (carry on) is simply asked again the next
  day. Rounds without an end date, and rulesets without the option, behave as before. The daily run is at midnight UTC,
  so a ruleset whose finale needs K days should set `days_left` to K + 1. The Round page shows the option in its `end`
  section ([#299](https://github.com/Dragonsys/realmforge/issues/299)).
- A ruleset can now close the door on a fallen empire's restart for reasons the `defeat.restart` settings cannot
  express. `RulesetInterface::mayRestart(EmpireState $old)` is asked once the empire is out of play, before the allowed
  switch, the limit and the cooldown, and a no refuses the restart with `restart_off`, so the empire's page, its notice
  and the API stop offering it. `ConfigRuleset` answers yes, so existing rulesets behave as before
  ([#300](https://github.com/Dragonsys/realmforge/issues/300)).
- A ruleset can put a short note beside an empire in a finished round's results, such as "Finalist" for the two empires
  of a final battle. `RulesetInterface::resultNote(EmpireState $s)` returns the lang key of the note, or null, and is asked
  for every empire as the final standings are built, before the round's empires are purged. The key is kept as `note` in
  the empire's `round_results` details (so no migration), and in the Hall of Fame details of the top empires and the
  winner; the past round's page and the Hall of Fame print it as a small tag after the name, worded by the ruleset's
  lang, and the API's `results` and `hall_of_fame` carry the key. `ConfigRuleset` answers null, so no empire gets a note
  and existing rulesets look the same ([#303](https://github.com/Dragonsys/realmforge/issues/303)).
- The plan for the Orders family, the first new family after the empire one: games where every player writes sealed orders
  for their units during the day and the server settles them all together at a fixed hour, so nobody gains by logging in
  first. [docs/ORDERS_PLAN.md](ORDERS_PLAN.md) sets out the family's contract, what an order is, turns and deadlines, the
  rules for moves, clashes, bounces and support, the turn report, the API, the tables and the build phases (the other
  family plans are [SAGA_PLAN.md](SAGA_PLAN.md) and [TRADERS_PLAN.md](TRADERS_PLAN.md)). It is a plan only; the family is
  built in the rest of 0.7.0 ([#245](https://github.com/Dragonsys/realmforge/issues/245), part of
  [#239](https://github.com/Dragonsys/realmforge/issues/239)).
- Computer players for the Orders family ([#333](https://github.com/Dragonsys/realmforge/issues/333)). The admin's Computer players page,
  the target count, the mix of personalities and difficulties, churn, adding by hand and the optional language-model driver now work in an Orders
  game as they do in an Empire one. A computer joins a round through the same `join` a person uses, takes a free seat (or a made-up side name where
  sides are not seated) and is turned away by a full or closed round like a person; it never takes a seat a person holds. The built-in strategy
  (`Orders\Computer\OrdersStrategy`) writes an order for every unit of its side each turn through the player's own order calls, from what its side
  sees and no more: it attacks a rival it is sure to push out and backs its own attack, moves toward ground the ruleset values, backs a unit that
  rivals could push out, backs the weaker side against the leader where the ruleset lets a unit support another side's, and lists places to fall back
  to; the personality and the difficulty change how it plays, and it never retries an order the game refused. A new scheduler task,
  `computer_orders`, wakes every computer that still has orders to write in the last stretch before the orders lock, so no computer's side goes
  silent, and a computer move that would close the round is rolled back as in the Empire family. A ruleset may add a `computer` section to say what
  its ground is worth and how to play its own order types (`OrdersRulesetSchema` checks it; [docs/RULESETS.md](RULESETS.md#computer-players-orders)),
  and Reedmere does (version 1.2.0). The core's prompts for the language model take a family's own wording, and the admin page and the disclosure
  line say "side" for an Orders game.
- Orders rounds are no longer won by a lone side or by whoever joined first ([#337](https://github.com/Dragonsys/realmforge/issues/337)).
  A new setting, `sides.min_to_win`, is the fewest sides in play (not out) before the ruleset's `roundEnd()` is asked; it is 2 unless the
  ruleset says otherwise, so a single player can no longer walk an empty board to a win in a week. Below the minimum the turns run and sides
  are scored as usual and only the win is held back, and the round's time or an admin ending it work as before. The schema checks it (1 to
  200, and not more than the seats of a seat game or than `sides.max`). Sides that are level on score, and on units when `rankings.tiebreak`
  is `units`, now share a rank (1, 1, 3) in the rankings, the reports, the final standings and the Hall of Fame, and are listed among
  themselves in the order they joined only to keep the page steady. A round that ends with the leaders level and no declared winner is
  recorded and told as a shared first place (a new `placed.shared` line, and `others` in the news), where the earliest joiner used to be
  named; the `round.ended` hook then carries `winner` null and the names that share it as `shared`. For this the core's `RoundHooks` may give
  a `rank` with each standing and honour, and the core's migration `0023_shared_places` lets `round_results` hold two subjects on one rank.
  `rankings.tiebreak: none` now leaves equal scores level rather than ranking them by who joined first.
- An Orders ruleset can now show who holds a place after its units have moved on ([#338](https://github.com/Dragonsys/realmforge/issues/338)).
  The map only knew terrain and the units standing on it, so a game that keeps claims in its own side values had no way to draw them. A
  ruleset's class may override the new optional hook `placeOwners(Board $board, array $sides)` and answer `place key => side id`; a game that
  leaves it alone is drawn exactly as before. The answer is checked first (a place the map does not have, a side that is not in the round or is
  out, and a value that is not a side's id are dropped, and a hook that throws counts as no answer), so a mistake in a ruleset never breaks the
  page. On the Map page a held place gets a tint and an outline in its holder's colour, the outline set on a dark band so that a colour close
  to the terrain's own still stands out (a yellow holder on yellow plains nearly vanished without it, [#346](https://github.com/Dragonsys/realmforge/issues/346)), and the holder is named in the place's title, its
  details, a "Held by" column in the list of places and the key, so the colour is never the only cue; holding is public like the rankings, so
  it shows on every place a player knows, in sight or not. `GET /api/v1/map` gives each place a `holder`, a computer player's view gives each
  place an `owner`, and `Picture::$owners` reads it for a strategy to use later. The core's `MapHooks` has a matching `holders` closure.
  [docs/RULESETS.md](RULESETS.md#own-rules-of-an-orders-game) and [docs/ORDERS_PLAN.md](ORDERS_PLAN.md#who-holds-a-place) describe it.
- An Orders ruleset can now declare a side beaten ([#343](https://github.com/Dragonsys/realmforge/issues/343)). A side with no units left and
  nothing in its ruleset that could ever give it new ones can never act again, but the engine only saw a silent side: it went dormant through
  the `idle` counts, went out many turns later, and counted as in play for `sides.min_to_win` until then. A ruleset's class may now override the
  new optional hook `beaten(SideState $side, Board $board)`. It is asked about every side still in play once a turn's moves and the settle
  hook's changes are made, and a side it answers `true` for goes out at once, before the scores are kept and before the round's end is looked
  at, so it no longer counts towards a win that same turn. The side gets a news item (`news.orders_beaten`) and a note in its own report
  (`report.note.beaten`), and its units, if it has any left, stay where they stand. A game that leaves the hook alone is settled exactly as
  before, and a hook that throws is logged and counts as "not beaten". A beaten side shows as out, the same as one that went idle.
  [docs/RULESETS.md](RULESETS.md#own-rules-of-an-orders-game) and [docs/ORDERS_PLAN.md](ORDERS_PLAN.md#beaten-sides) describe it.
- The engine's demo rulesets, Hearthvale and Reedmere, are marked as demos wherever an admin meets them: a Demo tag in the
  installer's game list, on the Ruleset page and on the Admin page, with a note that a demo is for trying the engine and not for
  a production server. While the server runs a demo, the Admin page says so at the top and points to the Ruleset page
  ([#363](https://github.com/Dragonsys/realmforge/issues/363)).

### Changed

- A refusal of an order that names a place now says the place's name, as the map shows it (`Plain 12 is not next to the
  unit.`), where it said its key (`3_2 is not...`). The refusal's parameters keep `place` and add `place_name`, so the API's
  answer keeps its shape and its `error` key, with the better words in `message`. The order's reason in a report when a unit
  was given an order of the ruleset's own type is now `extra_order` (it was `unknown_order`), and its text says the unit held
  its place for the moves ([#324](https://github.com/Dragonsys/realmforge/issues/324)).
- The engine's example ruleset has the key and folder `hearthvale`, the name it always had in the game, where it was `demo`
  (`rulesets/demo` is now `rulesets/hearthvale`, and the ruleset is version 1.25.0, with the same game). Servers that
  still say `demo` keep working: `Rulesets::canonical()` reads it as `hearthvale` in `REALMFORGE_RULESET`, in
  `game.ruleset` of `config/local.php`, in the stored setting, in a module's `rulesets` list, in a backup's header and
  wherever a caller names the ruleset (the `Migrator`, `RulesetSwitch`, the Ruleset page's form). `demo` also stays out
  of reach for any ruleset package, so nothing can take its place. The upgrade migration `core/0021_hearthvale_key.sql`
  moves the stored `game.ruleset` setting and every round's `ruleset` to `hearthvale`. The game list now sees the key `hearthvale` for this game
  ([#318](https://github.com/Dragonsys/realmforge/issues/318)).
- docs/GAME_LIST.md now covers only RealmForge's side of the game list: its admin page, its settings, and how it builds
  and sends its listing. The protocol is in the games-list repository, and the links point at its main branch now that
  games-list 0.5.0 is out ([#295](https://github.com/Dragonsys/realmforge/issues/295),
  [#297](https://github.com/Dragonsys/realmforge/issues/297)).
- The docs, READMEs and in-game text read more smoothly
  ([#293](https://github.com/Dragonsys/realmforge/issues/293)). The `chronicle` module is version 1.1.1, with only its
  README reworded. In the demo game, the alms and pillage hints now speak of silver and grain, as the game does.
- The backup restore (#178) is now listed only under 0.5.0, where it shipped, instead of in five releases.
- The demo ruleset is version 1.24.0, which also runs on RealmForge 0.7 (`^0.6 || ^0.7`). Hearthvale has new painted art in
  the style of the add-on games: the logo, the banner, the Moonlit background and the icons are all new, and every op and
  every attack type now has a picture of its own, where only three ops and two attacks had one before. The pictures are
  WebP files on transparent backgrounds (only the favicon stays a PNG), and `scripts/make_demo_art.php` is gone, since the
  art no longer comes from it ([#304](https://github.com/Dragonsys/realmforge/issues/304)).
- Reedmere is version 1.1.0 and has painted art in the same style as Hearthvale's: a heron medallion for the header and
  the tab icon, a banner of the delta at golden hour, a top-down tile for each of the five terrains, which now fill the
  map's squares instead of flat colours, and a portrait of the warband, the reed barge and the watchtower, ready for when
  the Orders pages show units. The pictures are WebP files (the favicon is a PNG), with the logo and the units on
  transparent backgrounds ([#331](https://github.com/Dragonsys/realmforge/issues/331)).
- The War Chronicle, the engine's example module, has a new painted banner of a campaign table under lamplight, in the
  style and slim 5:1 shape of the add-on modules' banners. It replaces the small shape banner, and the module is version
  1.2.0. `scripts/make_module_art.php` and
  `scripts/art_canvas.php` are gone, since no art comes from them any more
  ([#307](https://github.com/Dragonsys/realmforge/issues/307)).
- Rulesets and modules decide for themselves whether they suit the engine ([#327](https://github.com/Dragonsys/realmforge/issues/327)).
  The engine used to hold a list of tested versions, with a SHA-256 for every file, in `config/rulesets.php` and
  `config/modules.php`, and the installer, the Ruleset page and the Modules page took only packages that matched it. That
  list stood in the way of anyone who wanted to add a ruleset or module of their own, so it is gone. A ruleset is now offered
  when its manifest is sound, its family is one the engine has and its `engine` range takes this version, and a module installs
  when its manifest names a module API the core offers and its families and rulesets take this server's. Nothing else about
  the files in a package matters to the engine. The Ruleset page and the Modules page no longer talk about tested versions,
  and the Modules table no longer says whether a module matches one. `Rulesets::offered()`, `switchable()` and `starting()`,
  `RulesetSwitch` and `Modules` lose the parameters that carried the list. Core migration `core/0022_drop_verify_settings.sql`
  deletes the saved `rulesets.verify` and `modules.verify` settings, which are not needed any more.
- A family that has an add-on ruleset but no engine demo can now be switched to. It used to have nothing to start with, since
  its package hid the test ruleset and only a demo counted, so a server that left Orders for Empire could not go back once an
  Orders add-on was installed. `Rulesets::starting()` now picks the family's demo, else the first of its packages by key,
  else its test ruleset ([#327](https://github.com/Dragonsys/realmforge/issues/327)).
- Every module's `module.json` must now name an `engine` range, the engine versions it runs on, written as a ruleset's is (`^0.7`,
  or up to eight ranges joined by `||`). A module with no `engine`, a malformed one or one that does not take this engine is
  refused, with the same words a ruleset gets, and the Modules page says so in its Engine column. `api` stays as it was. A
  module written before 0.7.0 needs the line `"engine": "^0.7"` added, or it will not install or run. The range check lives in
  the new `Core\EngineRange`, shared with rulesets, so `Rulesets::engineRanges()`, `engineFits()` and `MAX_RANGES` are now
  `EngineRange::ranges()`, `fits()` and `MAX_RANGES`. The `chronicle` module is version 1.3.0, with the line added
  ([#327](https://github.com/Dragonsys/realmforge/issues/327)).

- Orders computer players leave home on a graph map, stop standing on ground they already hold, and back their attacks
  ([#336](https://github.com/Dragonsys/realmforge/issues/336)). Long runs of computer-only rounds on a graph map showed three things
  the built-in strategy did badly. With no values in the ruleset it headed for the middle of the map, and a graph has none, so only the
  players who chase rivals moved at all; it now heads for the graph's most connected place (the known place with the fewest steps to
  the rest, for the terrain the unit may enter), and where the map shows who holds what (`Picture::$owners`) every place the side does
  not hold yet pulls a little, so units spread outward from home. A valued place the side already holds is no longer somewhere to go,
  which had frozen units on their home places; it is defended instead when a rival could take it (a unit standing on it stays, and
  another may step in), while valued ground that is unheld or held by a rival remains a goal. And attacks won only a quarter of the time
  because spare units seldom backed them: the strategy now weighs the attacks it could make together and mounts the best one it can win
  first, valued ground first and then the most to spare, with a spare backer for a player who judges soundly. It no longer adds a
  second, short-handed attack once a better one is going (only a player's lone gamble goes in short-handed), and units that would only
  hold and have nothing to fear lend their support to the attack that most needs it. A new personality value, `rally`, says how readily a
  unit does that (a raider always, a turtle half the time), and a careless player still does it less. A move has to beat staying put by
  0.005 where it was 0.02, so a goal far away on a big map still pulls. No ruleset needs to change, and there are no new `computer`
  hints. [docs/RULESETS.md](RULESETS.md#computer-players-orders) and [docs/ORDERS_PLAN.md](ORDERS_PLAN.md#computer-players) describe it.

### Removed

- `config/rulesets.php`, `config/modules.php`, `scripts/ruleset_hashes.php` and `scripts/module_hashes.php`, the lists of
  tested ruleset and module versions and the scripts that printed their entries, together with the `rulesets.verify` and
  `modules.verify` settings (config keys and Settings page fields), `Rulesets::tested()` and `fileProblems()`,
  `Modules::fileProblems()` and `Modules::hashes()`, and SonarQube's duplication exclusion for the generated list
  ([#327](https://github.com/Dragonsys/realmforge/issues/327)).

### Fixed

- Orders computer players that had every order refused wrote nothing at all, and an Orders game could then count the side as idle
  ([#335](https://github.com/Dragonsys/realmforge/issues/335)). A session now goes on to another pass whenever the last one was
  refused something new, so the strategy is shown the refusal and falls back to a hold; it still ends as soon as a pass plays nothing
  and adds no refusal. A refused order also stays refused when the places it lists to fall back to change from one pass to the next
  (`ComputerMove` takes a list of `loose` parameters that its signature leaves out), and only a hold, a move and a support carry those
  places, not an order of the ruleset's own type.
- A side of an Orders game showed a score of 0 until its round's first turn had settled, and a round that ended before then put
  every side in the results and the Hall of Fame with 0
  ([#348](https://github.com/Dragonsys/realmforge/issues/348)). A side is now scored with the ruleset's `score()` as it joins,
  in the same transaction as its units, so the Rankings page and the API show the real figure from the start. A round that ends
  with no turn settled scores its sides once more before the results are cut. A `score()` hook that fails is logged and leaves
  the side on 0 instead of refusing the join; a turn's settlement still treats a failing hook as it always has.
- The top bar wraps onto more lines on a narrow screen instead of running off the page. On a phone the links spilled past the
  right edge and the whole page scrolled sideways, and at tablet width the longer links broke over two lines each. The header
  and its links now wrap, and each link, name and button stays whole ([#352](https://github.com/Dragonsys/realmforge/issues/352)).
- A turn report names the sides in a standoff as a sentence would, "your barge and the barge of House Alder", instead of
  joining them with bare commas. `Lang::andList()` joins names with commas and a final `word.and`, which a language file can
  word its own way ([#353](https://github.com/Dragonsys/realmforge/issues/353)).
- The core's pages still said "empire" in an Orders game, whatever the ruleset calls a side: the front page's "Go to your empire"
  button, the Top list's heading and the first column of the Rankings table, and the refusals and news the core words
  ([#349](https://github.com/Dragonsys/realmforge/issues/349)). In the Orders family, `term.empire` and `term.empires` now read as the
  ruleset's `term.side` and `term.sides` (capital letters and "a"/"an" follow), unless the ruleset sets them itself. The fallback is
  data, in `lang/family/orders.php`, and `Lang` applies it, so no core view names a family. The Orders lines that said "side"
  outright (the reports, the standings note, the Turn page's count and the rest) now use `{term.side}` too.
- The `/orders` page never offered a person the extra orders a ruleset declares for its units, so only the computer players could give
  them ([#351](https://github.com/Dragonsys/realmforge/issues/351)). Each unit's Order list now has its ruleset's own types after hold,
  move and the supports, worded from the lang key `order.<type>` (or the key made readable), and the order shows with its place in the
  unit's summary and in the reports. To say where such an order may aim, a unit-scoped type in `orders.extra` takes `place`: `none`, `adjacent`
  (a place next to the unit that its type may enter) or `any` (any place of the map). The engine checks it before the ruleset's own check
  is asked, with the refusals a move or a side order gives (`place_needed`, `bad_place`, `not_adjacent`, `blocked_terrain`), and the page
  gives an `any` type its own list of every place. A type that says nothing is checked by the ruleset alone, as before. A ruleset with no
  class now accepts a unit's order that has a `place` setting, as it does a side order. Computer players never write a place a type does not
  take: a `none` type gets none, and a type that needs a place is given only where one can be named.
- The Map page fits a phone. Its list of places was wider than a 375px screen and pushed the whole page sideways, and the
  drawing shrank until its names could not be read. The list now scrolls inside its own box, and a large drawing keeps a
  readable width and scrolls sideways in a box of its own ([#360](https://github.com/Dragonsys/realmforge/issues/360)).
- Each unit's card on the `/orders` page showed every field whatever order was picked: the place, where a supported unit starts, the
  list of any place on the map and the fall-back places, all at once ([#358](https://github.com/Dragonsys/realmforge/issues/358)).
  Each order type now lists the fields it reads in a `data-fields` attribute on its option, and a few lines of `site.js` show only those
  when the type changes, and disable the rest so the browser neither checks nor sends them. With scripts off every field still shows and the
  server reads only the ones that belong to the chosen type, as before. The list of any place is now labelled "Place (anywhere on the map)"
  instead of naming the orders it serves. An order that takes no place now ends in a full stop in the summary and the reports ("Disband."),
  never doubled when the ruleset's own wording has one, and the page says "1 of 4 units has an order" for one unit
  (`orders.ordered_one`, which a ruleset that rewords `orders.ordered` can reword too).
- The Hall of Fame still named a winner for a round that ended with the leaders level. The core had recorded first place as shared since
  #337, but the "Winner" column of the list of past rounds simply took the first row of the final standings, so an admin ending a round
  with three sides level on 5 holdfasts showed one of them as its winner. The column now names the sides that share first place, joined
  with "and", with a "shared first place" tag and no player beside them (a new `hall.shared` line); a round with a clear leader, or a
  winner a ruleset declared, shows that one as before, and an empire round, which never shares a rank, is unchanged. For this
  `RoundService::leaders()` gives the subjects that finished in first place ([#364](https://github.com/Dragonsys/realmforge/issues/364)).
- The Empire pages worded some of their sentences with text written straight into the templates, so a game whose empires are not
  realms still said "Choose a name for your realm" on the founding page, with no way to change it. The founding page, the flash that
  follows it, the tournament sign-up notice and the waiting page, the notices' sender and the empty and read-only lines on the Messages pages,
  the "left in the realm today" note on the unit table and the front page's "being forged" and sign-up lines are now language keys
  (`done.found`, `found.*`, `messages.*`, `supply.left`, `home.*`) that read as before until a ruleset words them its own way
  ([#369](https://github.com/Dragonsys/realmforge/issues/369)).
- A few more pages still spoke of "empires" and "Score" in an Orders game ([#365](https://github.com/Dragonsys/realmforge/issues/365)).
  The Hall of Fame headed its list "Side" and its score column "Score" whatever the ruleset called them: it now reads "Top houses"
  (or whatever `term.sides` is) with the same score heading as the Rankings page (`ranking.score`), through a new `hall.side` line. A
  past round is worded with the ruleset it was played with, so an old Empire round still reads as one after the server has switched
  to an Orders game, and the round's final standings leave out the Land column when no side has any. The admin dashboard's round box
  said ending a round "clears every empire, alliance and market"; it now says what the running family clears, from the lang key
  `family.<family>.round_clears` (the Orders one names the sides, their units, orders and reports, and the map), and the Empire
  wording is unchanged. Removing a computer player, the Computer players page, the Map page, the Navigation page's audience and the
  line about signing up before a round starts name the ruleset's own word for a side as well (`family.<family>.thing` and
  `.things`, read through `Lang::thing()`; the Empire family keeps its plain "empire").
- CI starts the test database in a step of its own instead of as a job service, which failed the whole job whenever one
  image pull failed. The step tries the AWS mirror, Google's mirror and Docker Hub in turn over a few rounds, then waits for
  the server to report healthy ([#377](https://github.com/Dragonsys/realmforge/issues/377)).
- Every page with a table now fits a phone. Many tables were wider than a 375px screen and pushed the whole page sideways, as
  the Map page did before #360: the reports list, the front page, the Rankings and the Hall of Fame, the empire's own, war,
  market and bank pages, and the admin home, players, navigation and computer players pages among them. Every table in the
  engine's views and its bundled modules now scrolls inside a box of its own (`.table-wrap`), so the page keeps the screen's
  width, and a test makes sure no table is left outside one ([#367](https://github.com/Dragonsys/realmforge/issues/367)).
- The war page could stop with "Attempt to read property "race" on array" in its Books list, in a game whose books are kept for some
  races. The list of empires an attack form leaves out, a partial the page includes, looped with the same `$s` the page uses for
  the empire's state, so the Books list read the last skipped row instead. The partial now uses a name of its own
  ([#373](https://github.com/Dragonsys/realmforge/issues/373)).
- The admin could make an Orders map again after sides had joined the round, since only an Empire game's empires locked it.
  A generated map would then have left the sides' units and holdings on places that no longer exist. An Orders map is now the
  round's as soon as a side joins ([#374](https://github.com/Dragonsys/realmforge/issues/374)).
- A form's rows of counts, such as the trade offer form on the market page, ran past a phone's width when a label was long or
  the theme's font was wide: the label column was sized to its text and could not shrink. It now gives way and its labels wrap,
  and the list of facts on a page does the same ([#379](https://github.com/Dragonsys/realmforge/issues/379)).
- The Hall of Fame's list of past rounds headed its score column with the running ruleset's word for the score, so after a
  switch every old round's score was called "Holdfasts". The list mixes rounds of different games, so the column is now headed
  `hall.past_score` ("Score") ([#380](https://github.com/Dragonsys/realmforge/issues/380)).

## [0.6.0] - 2026-12-21

### Added

- The game list shows each player count on its own and learns of changes at once ([#282](https://github.com/Dragonsys/realmforge/issues/282)). The Game list page has a switch for the player count and another for the active player count, in place of the single one; `players` and `active_players` are each a whole number or `null`, and never more active players than players when both are sent. A game whose settings were saved with the old switch keeps showing or hiding both exactly as before until the admin changes it. A listed game now also updates the list straight away, after the change has committed, when a round starts, ends or is renamed (by hand or by the scheduler) or the ruleset is switched, instead of waiting for the list's next visit. One update goes out for several changes, and a list that is down never undoes the change (`GameListRegistrar::changed()`, `Database::afterCommit()` and `hold()`).
- Computer players wake at random times ([#227](https://github.com/Dragonsys/realmforge/issues/227)), so no two days are alike and a player cannot read a pattern in when a computer plays. Each local day a computer player rolls a plan from its usual rhythm with the game's dice and keeps it in its row (migration `core/0019_computer_rhythm.sql`). Its window opens earlier or later (default up to 2 hours) and runs shorter or longer (40 per cent), it holds more or fewer sessions (up to 2), and about one day in seven is a day off. One day in five it also plays once outside its window, though never in the dead of the night unless its hours take it in, and the gaps between sessions are wide and skewed. The five settings are on the admin Computer players page and in the `computer` defaults. The `computer_players` task now runs every minute (it tops the round up about every ten) and wakes each player at its own second, with pauses capped at 45 seconds a run, in the worker too, so activity does not cluster at the task's run times. A session now sets the account's last sign-in as a person's visit does, and the admin page shows each day's plan in plain words.
- Nations: elected alliance leaders and relations between alliances ([#228](https://github.com/Dragonsys/realmforge/issues/228)).
  A new optional `diplomacy.nations` section (checked by `RulesetSchema` and read through the new `RulesetInterface::nations()`) is off by
  default, and a game without it plays exactly as before. It holds `enabled`, the `leader_title` (else the language's new `term.leader`) and
  the `election` mode: `founder`, where the founder leads and the lead passes by joining order as ever, or `vote`, where the members elect.
  It also holds the `term_hours` of a leader (null for no term), the `vote_hours` an election stays open, what it takes to `win`
  (`plurality`, or a `majority` of the members, and without one the leader stays), how a `tie` is broken (`incumbent`, `networth` or
  `oldest`), `no_confidence` (null, or the share of the members whose motions force an election) and whether alliances have `relations`
  with each other.
  Members stand and vote once in an election, and a vote may be changed while the election is open, for any member who stands, oneself
  included. A `term` election opens when a term runs out, a `vacancy` election when the leader leaves, falls or is put out (the member who
  joined first leads meanwhile), and a `confidence` election when enough motions are filed. The new timed task `elections` (every minute,
  only where the members vote) opens and closes them (`NationService`), and the leader's powers (invite, remove, relations) follow the
  elected leader.
  Leaders of two alliances may set a **war** (the declarer ends it, and it counts against `diplomacy.max_wars`) or a **treaty** of the
  ruleset's types between their alliances (`AllianceRelations`). A treaty is proposed, accepted, declined, withdrawn or ended after its
  `binding_hours`, and a type that `requires` another upgrades it. Either applies to every member: `DiplomacyService::atWar()`,
  `treatyBetween()`, `declareWar()` and so `checkHostile()`, the target lists' `war` and `friend` flags, aid and the computer players all
  see it, and joining or leaving an alliance changes an empire's cover at once. A treaty between two empires goes first, and a treaty's
  defend, covert, tribute and modifiers stay with treaties between empires. Relations end when an alliance closes.
  Migration `empire/0022_nations.sql` adds `alliances.home_server` (unused for now; it will name the server a whole nation lives on) and
  `alliances.leader_since`, and the tables `alliance_elections`, `alliance_candidates`, `alliance_votes`, `alliance_motions` and
  `alliance_relations`. The Diplomacy page shows the leader under the ruleset's title, the election with its candidates, votes, time left
  and buttons, the motion of no confidence, and the alliance's wars and treaties with the leader's forms. The API has `stand_for_leader`,
  `vote_leader`, `no_confidence`, `declare_alliance_war`, `end_alliance_war`, `propose_alliance_treaty`, `accept_alliance_treaty`,
  `decline_alliance_treaty`, `withdraw_alliance_treaty` and `end_alliance_treaty`, and `GET /api/v1/me` gains `nation`,
  `alliance_relations` and `alliances`.
  Computer players vote (a raider or trader who stands for itself, a builder or turtle for its leader, others for the strongest), stand
  now and then, and as a leader answer treaty offers and offer peace or declare war on other alliances. Their attacks go first to empires
  at war with their alliance and never to a treaty partner. The new moves are valid `computer.actions` hints (`stand_for_leader`,
  `vote_leader`, `declare_alliance_war`, `propose_alliance_treaty`, `accept_alliance_treaty`), and a language model may stand and vote
  (`stand_for_leader`, `vote_leader`), while alliance relations stay out of its reach, as every change to an alliance does. The engine's
  `demo` ruleset turns nations on, with a `steward` chosen for a week.

- Group attacks: allies pool their armies ([#229](https://github.com/Dragonsys/realmforge/issues/229)).
  A new optional `combat.group` section (checked by `RulesetSchema` and read through the new `RulesetInterface::groupAttacks()`) is off by
  default, and a game without it plays exactly as before. Its keys are `enabled` (needs `diplomacy.alliances`), the `types` that may be
  grouped (null means every attack type that sends units, goes at once and targets empires), `window_minutes` a group stays open (60),
  `min_members` to launch (2), `max_members` (null for no limit), `partners` (treaty partners may join as well as alliance members) and
  `nations` (a whole alliance may be the target; needs `diplomacy.nations`) with `nation_target` (`strongest` fights its strongest member,
  `each` fights its members in turn while the pool keeps winning). Then come the `share` of its proportion each member gets of the spoils
  (0.8), `turns` joining costs (null for the attack type's own), `launch_early` (the opener may launch once `min_members` are in) and
  `cancel` (the opener may call it off).
  An alliance member opens a group attack on an empire (or, with `nations`, an enemy alliance) and commits units. They leave home at once,
  as an attack's units do, and are held in the group so they cannot be sent twice; an empire is in one group at a time. Allies join within
  the window and pay the attack's turns and costs on joining (not refunded when a member leaves or the group is called off; only the units
  return). The group resolves once, either when the new timed task `group_attacks` (every minute, own transactions) finds its window over
  or when the opener launches early. At the launch every member and the target are checked again with the rules of an attack of one's own
  (war, treaties, protection, range, the daily caps), and a member who may no longer fight drops out with its units back. If fewer than
  `min_members` are left, the group is called off.
  The pooled units fight the defender's battle as one attack under the opener's modifiers. The losses are shared per unit type by what each
  member committed, and the gains the battle's outcome gives are shared by committed strength times `share` (the defender loses all of it).
  A group counts once toward the daily caps (`attacks.group_id`). Each member has its own report, news and mailbox notice, the target is
  told who joined, and the public news shows one battle. `Defeat` returns the units of a member that falls, and a fallen target or a closed
  alliance cancels the group at the next run.
  Migration `empire/0023_group_attacks.sql` adds the tables `group_attacks` and `group_attack_members` (nullable `server` fields reserved
  for play between servers, unused) and `attacks.group_id`. The War page lists the open groups of the player's alliance (target, type, who
  is in, strength, time left) with open, join, leave, launch and call-off forms. The API has `open_group_attack`, `join_group_attack`,
  `leave_group_attack`, `launch_group_attack` and `cancel_group_attack`, and `GET /api/v1/me` gains `group_attacks`.
  Computer players join their allies' groups against a rival they would attack anyway when they have units to spare, open one now and then
  against a rival stronger than themselves when enough allies could join, and launch their own early. The moves are valid
  `computer.actions` hints, and a language model is never offered them. A launch by a computer player goes through the round-end guard: a
  group the task resolves ends a round as any attack that arrives would when a person fought in it, but a group of computer players only
  that would end the round is taken back whole and called off with the units home (`round_end`). `CombatService` gains `defend()`,
  `applyEffects()`, `helperShares()` and `repeats()`, taken out of `fight()` and `outcome()` for the groups to reuse. The engine's `demo`
  ruleset turns group attacks on (raid and march, up to three, half an hour, 80 per cent). `group` joins the words a ruleset key may not be.

- Computer players play like a regular player ([#225](https://github.com/Dragonsys/realmforge/issues/225)). No computer move, built-in or
  model, can end a round: `Game::computerPlay()` runs every move in one transaction and takes it back with `computer_ends_round` when it
  closed the round, so a goal, a last-empire win or a daily end is left to people, and churn and lowered-target removals are guarded the
  same way.
  The built-in strategy declares war before an attack where `diplomacy.require_war` asks for it (within `max_wars`), casts ops with the
  unit or job an op's `agent` names, and buys and sells every good the world market trades by what it holds against what its buildings,
  units and people use. It now also sets the tax rate and its empire settings, settles land, pulls buildings down, hires and fires, banks
  silver (deposit, withdraw, invest, cash in), answers and offers trade deals and joins, and founds and fills alliances. Each of these is
  scaled or ruled out by `computer.actions` hints (the engine's moves, `EmpireStrategy::MOVES`, are valid hint keys), and the ruleset may
  name its tax rate (`computer.tax`) and settings (`computer.settings`).
  The strategy and the model see the ruleset's own state of the player's empire (`ComputerContext::$extra`,
  `ComputerHost::computerExtra()`), the wars and alliance invitations of the player, and each target's war flag, race, population, titles
  and ranking columns. `ComputerHost` gains `computerExtra()` and `computerLeave(…, $keepRound)`. Without `computer.tax` the strategy never
  raises the tax past a rate where the ruleset's own tick shows unrest or slower growth. The `declare_war` action refuses a war on an
  empire already at war with the player, whichever side declared it (`at_war`), for people as well as computer players.

- Computer players ([#73](https://github.com/Dragonsys/realmforge/issues/73)): players the game plays itself, so a small game has rivals.
  Migrations `core/0017_computer_players.sql` (`users.computer`, `computer_players`, `computer_activity`) and `core/0018_computer_llm.sql`
  (the language-model driver's columns on `computer_players` and the tables `computer_llm_calls` and `computer_chat`) add the storage. A
  computer account has an ordinary-looking name, an email ending in `.invalid` and a password nobody can use, and sign-in, sessions,
  password reset and API tokens refuse it.
  The core framework (`Core\ComputerPlayers`, `ComputerSettings`, `ComputerSchedule`, `ComputerNames`, and the seams `ComputerStrategy`,
  `ComputerContext`, `ComputerMove` and `ComputerHost`) is family-agnostic. The empire family adds `Engine\Computer\EmpireStrategy`, which
  reads any ruleset's config and plays through `Game::apiActions()` with the computer's user id, in four personalities (builder, raider,
  trader, turtle) and three difficulties (easy, normal, hard). Each player has a time zone and play hours, and the new timed task
  `computer_players` (every minute, see #227) tops the round up and wakes the players that are due, in batches.
  The admin settings (the new `computer` defaults in `config/config.php`) cover how many to keep, the mix, whether people may attack them
  (off keeps them out of target lists and refuses attacks and ops with `no_target`, through `Engine\ComputerTargets`), joining and leaving,
  a disclosure line on the front page and the Round page, the batch size and the move limit. The new admin page **Computer players**
  (`/admin/computer-players`) lets a gamemaster list, add, wake now and remove players and an administrator change settings, with changes
  going to the admin log, and a mark shows on the Players list and the player's page.
  A ruleset may add an optional `computer` section (checked by `RulesetSchema`; new `RulesetInterface::computer()`) and a strategy class
  of its own in `src/`. The built-in strategy scores a focus action from the engine's own sections (`boost`, `explore`, `meters`, timed
  `effects`, `autoplay`) and a ruleset's own action from its `gives`, `meters`, `effects` and `convert`. The `computer.actions.<action>`
  hints (`weight`, `target`: `rival`, `ally` or `any`, and `never`) let a ruleset give an action its class reads (a workday, a day of
  study, a trade hired) a worth, let an action that needs a target be played against a suitable empire, and keep an action from ever being
  played.
  The optional **language-model driver** (off by default; new `computer_llm` defaults in `config/config.php`) plays a player through any
  OpenAI-compatible chat endpoint (OpenRouter by default) instead of the built-in strategy. Only the new command-line worker
  `bin/computer_players.php` (cron, every minute; takes a lock and writes a heartbeat) ever calls the model, never a page load, the web
  cron or the scheduler. The key is typed on the admin page and stored in the `settings` table, not encrypted, so it is in backups (the
  page says so). It is write-only: only its last four characters are shown, and it is never logged. `config/local.php` may supply
  `computer_llm_key` instead, and the admin's key wins.
  The administrator-only settings are the master switch, endpoint, default model (empty by default), chat, calls per session (8), dollars
  per session ($0.25), per player per day ($1) and for the game per day ($10), and a price estimate per million tokens; each player has its
  own switch and model. The model sees a compact state and a persona restated every call, and answers with tool calls built from the
  game's own action list (`Core\LlmTools`; nothing that gives, writes to or changes another player or an account), each schema-checked
  and then played through `Game::apiActions()`, so the game checks it again. The built-in strategy plays instead when the switch is off,
  there is no key or model, a budget is spent, three calls in a row fail (retried after 30 minutes), a call fails, or the worker's
  heartbeat is over 15 minutes old.
  Text players wrote reaches the model only cleaned (`Core\LlmText`) and between fixed data markers. Replies to messages are in
  character, at most 280 characters and 5 an hour, sent after a delay and only to the sender, and refused if they repeat the
  instructions. Without the model a computer player now and then sends a short stock line (lang keys `computer.chat.1` to `.6`). Every
  call is logged (tokens, cost, a redacted excerpt; kept 30 days) and shown per player on the admin page, with today's spend per player
  and for the game, and **Wake now** queues a model player for the worker. The instructions are plain files in
  `resources/prompts/computer/`.
  Adding a player that fails for any reason undoes itself (no account or row is left), and the admin page shows the error on the page it
  came from, with the trace in the server's log, instead of the generic 500. A ruleset's sign-up choices may be keyed by name or empty,
  and a ruleset whose clock does not tick (`pace.clock.tick` off) is no longer asked to spend turns every session. See CORE_SPEC.md,
  RULESETS.md and INSTALL.md.
- Web paths a ruleset names for the game's own pages ([#206](https://github.com/Dragonsys/realmforge/issues/206)). The new optional
  config key `paths` maps engine paths to the ruleset's own, such as `'empire' => 'cart'` and `'empire/actions' => 'cart/street'` (both
  without a leading slash). The longest key that starts a path wins, and the rest of it (`{id}`, `{page}`, `{action}`, a query string)
  follows, so `/empire/bank` is `/cart/bank` and `/empire/actions/rites` is `/cart/street/rites`. It covers `/empire` and everything
  under it and `/messages`, while the core pages, the admin, setup, the assets, the JSON API (`/api/v1`) and the pages of modules and
  ruleset classes keep their paths.
  Every link, form action, `back` field and redirect of the engine's pages, the top bar, the front page, the layout's notes and the
  shared bank and offers panels goes through the new `Core\GamePaths` (`$paths->url('/empire/bank')` in a template,
  `FamilyGame::paths()` in PHP, `ModuleContext::gameUrl()` for a module), so no hand-written `/empire` path is left. The controllers
  redirect through it and read a form's `back` as either the new or the engine path. With a map set, each default path it moved still
  answers with a redirect to the new one, query string kept: 301 for GET and HEAD, 308 for POST. `OnceForms` no longer records a 301,
  307 or 308 as a finished form, so a post moved by a 308 still runs at its new address.
  `RulesetSchema` refuses a `paths` that is not text to text, a key that does not start a game path or has a placeholder or a slash at an
  end, and a value with anything but lowercase letters, digits, dashes and `/` between whole segments. It also refuses a value starting
  with a segment the engine owns (`GamePaths::RESERVED`: `admin`, `api`, `setup`, `assets`, `ruleset`, `module`, `modules`, `m`, `r`,
  `login`, `logout`, `register`, `signup`, `rankings`, `round`, `news`, `map`, `hall-of-fame`, `account`, `privacy` and more) and two
  game routes that could answer the same request. A module's routes sit under `/m/` and `/r/`, which are reserved, so they cannot clash.
  New `RulesetInterface::paths()` (empty for a ruleset that sets none), `FamilyGame::paths()` and `Engine\EmpirePaths::ROUTES`. The demo
  ruleset sets none. See RULESETS.md, "Paths".
- Rounds have real names ([#230](https://github.com/Dragonsys/realmforge/issues/230)). The admin dashboard renames the running round and
  any past one (the administrator role; one transaction with an admin-log row `round.rename`), and names the round that starts next
  (`round.next_name` in the log; the setting `rounds.next_name`, cleared when any round starts). Rounds that start on their own take the
  first name left in this order: that next name, the admin's list (new settings `rounds.names`, one name per line, and
  `rounds.name_order`, `in_order` or `random`, on the Settings page), the ruleset's list (new optional `round.names` of the ruleset,
  checked by `RulesetSchema` and read through `roundRules()['names']`) and the pattern `rounds.name`. A name is used once, as long as no
  round of the server has it, and a name an earlier round has takes the round's number ("The Long Winter 4").
  A round now has a `number` (its place among the rounds of its ruleset) beside its `name`. `RoundService::current()`, `details()` and
  `past()`, and the API's `round` and `rounds`, give both, and `rounds/{id}/results` and `rounds/{id}/hall-of-fame` add the `round` they
  belong to. New `RoundNames` (`unique()` and the list helpers). Pages show a round by its name alone, so a renamed round shows only its
  new name, and the number is for the API. News and notices that spelled out an old name keep it. No migration. See CORE_SPEC.md, "Round
  names", and RULESETS.md.

### Changed

- Admin, Computer players: the language-model column says in plain words which strategy each player is using, which model, why it
  falls back to the built-in strategy, and what it spent today; the switch reads "Play with the language model"
  ([#223](https://github.com/Dragonsys/realmforge/issues/223)).
- The demo ruleset is version 1.23.0 and needs RealmForge 0.6 (`^0.6`): it turns on nations (a steward elected for a week, relations between alliances) ([#228](https://github.com/Dragonsys/realmforge/issues/228)) and group attacks ([#229](https://github.com/Dragonsys/realmforge/issues/229)), and offers eight names for rounds that start on their own ([#230](https://github.com/Dragonsys/realmforge/issues/230)).

### Fixed

- A language-model player played nothing when a reasoning model spent its whole answer limit thinking
  ([#235](https://github.com/Dragonsys/realmforge/issues/235)). The 700-token limit was gone before the model reached a tool call, the
  log said "no moves" as if it had chosen to do nothing, and the session ended with the player keeping every action.
  The answer limit is now the admin's new setting `max_tokens` (3000 by default, 300 to 32000; under Language model on the Computer
  players page and in the `computer_llm` defaults of `config/config.php`; a form without it keeps the stored value, so no migration). A
  call to OpenRouter (its host only) also sends `"reasoning": {"effort": "low"}`, and other endpoints get no such field. An answer whose
  finish reason is `length`, or the provider's equivalent (`max_tokens`, `max_output_tokens`, also read from `native_finish_reason`), is
  logged with the new result `cutoff` ("cut off" on the calls view) and counts toward the three failed calls in a row. When such an
  answer brings no moves, or the session's first answer brings none (unless the model ended the session itself), the built-in strategy
  plays the rest of the session, as it does after a failed call; a later answer with no moves still just ends the session. A reply to a
  message that was cut off is not sent and counts as a failed call, and replies now get 800 tokens (was 300).
- A computer player with no empire in the running round (a new round, a game switched to another ruleset, or a player added before the
  round began) never played again, because "Wake now" and the scheduled wakes skipped it as having no empire. Its first wake now founds an
  empire, with a name from the ruleset's `computer.names` and through the same action a person joins by, and it then plays as usual. A
  round closed to new empires still refuses it (the wake reports no empire and tries again later), and one whose empire fell follows the
  restart rules and does not found a second empire. A player the engine made for the "How many to keep in a round" count founds only while
  fewer are in play than the target ([#232](https://github.com/Dragonsys/realmforge/issues/232)).
- Two SonarQube findings are fixed ([#236](https://github.com/Dragonsys/realmforge/issues/236)): the admin's ruleset switch now uses a key taken from the list of installed rulesets (and the migrator finds the family and ruleset migration folders in the directory listing) instead of building a path from the posted text, and the Modules table's scrolling box no longer has a `tabindex` of its own (the links and buttons inside it take the keyboard focus).
- A long choice in a dropdown (an expedition or an op with its costs) no longer pushes the box past the edge of its panel.
- A ruleset's `config.php` is read in a scope of its own, so a variable it sets (a loop over `$key`, say) can no longer
  rename the ruleset while it loads ([#73](https://github.com/Dragonsys/realmforge/issues/73)).
- A message or a game notice is saved and given its thread id in one transaction, so a reader in between no longer finds it with no
  thread, which the message list showed as thread 0 and the Notices link opened as "Not found". Migration
  `core/0020_message_thread_ids.sql` gives the rows already stranded a thread ([#231](https://github.com/Dragonsys/realmforge/issues/231)).

## [0.5.0] - 2026-12-20

### Added

- The ruleset's logo at the header's height ([#211](https://github.com/Dragonsys/realmforge/issues/211)). The header shows a ruleset's
  `logo` like the engine's own, as an `img-logo` image at the header's height with the file's own proportions and no lazy loading,
  instead of a small square icon, so a wordmark keeps its shape and a square logo just sits at that height. The new
  `images.logo_has_name` setting (`true` or `false`, off by default; the schema refuses anything else) says the logo already carries the
  game's name. The header then leaves the name's text out and the logo's alt text is the game's name; otherwise the name is printed beside
  the logo and the alt text stays empty. The package check lets a file used only as the banner or the logo be up to 2400 pixels a side
  (it was 1024 for a logo). A ruleset with no logo, and every admin page, still shows the engine's logo with the name. New
  `Images::headerLogo()` and `Images::logoHasName()`, and `RulesetInterface::images()` also returns `logo_has_name`.
- A ruleset's own fields in the admin's player editor ([#207](https://github.com/Dragonsys/realmforge/issues/207)). A ruleset that keeps
  game state of its own (in the empire's `extra`, in a config section's numbers or in tables of its own) can now have an administrator or
  gamemaster edit it from the player editor. Two new hooks do the work: `RulesetInterface::editorFields($state, $context)` lists the
  fields (types `text`, `number`, `decimal`, `choice`, `checkbox` and `note`, with a `group`, bounds and the current values), and
  `editorSet($field, $value, $state, $context)` sets one changed field inside the save's one transaction. `ConfigRuleset` lists none and
  refuses every name, so existing rulesets need no change. A new `Engine\EditorContext` hands the hooks the database, the empire, the
  player, the round and the time. The editor checks each value against its declared type and bounds, drops what is blank or unchanged,
  posts the fields as `game[ruleset][...]` (they cannot clash with the engine's own) and logs each changed field as its own admin log
  row, `empire.<ruleset key>.<field>`, with the save's reason. A refusal rolls back the whole save, the standard fields and the ruleset's
  own tables with it. The player editor page gains a `choice` field (a select), and there is a new error `bad_value`. See RULESETS.md,
  "Fields in the admin's player editor".
- Rankings columns a ruleset can leave out, and headings it can word ([#209](https://github.com/Dragonsys/realmforge/issues/209)). The
  new config key `rankings.hide` lists engine columns of the rankings table to drop, any of `land`, `population`, `networth` and
  `title_points` (the schema refuses anything else), on the front page's Top list and on `/rankings`. A hidden column has no heading, no
  cell and no sort link, and a `?sort=` on one gets the default order. This is for games whose score is followers or a daily profit and
  that have no land or people to show. The headings are now language keys with the engine's words as defaults: `ranking.score`,
  `ranking.population`, `ranking.networth`, `ranking.title_points` and, for the fallen table, `ranking.fallen.fate`,
  `ranking.fallen.cause` and `ranking.fallen.when`; the Land heading stays `term.land`. A ruleset that sets nothing prints the same table
  as before. New `RulesetInterface::rankingsHide()` and `FamilyGame::rankingsHide()`.
- Engine branding ([#204](https://github.com/Dragonsys/realmforge/issues/204)). The engine has a logo, a favicon and app icons of its
  own, images generated by Dragonsys (CC BY-NC-SA 4.0). The header shows the engine's logo (the "RealmForge" wordmark,
  `public/assets/logo.png`) on every admin page, in the installer and for a ruleset with no `logo`, while a ruleset's own logo still wins
  on player pages. The engine's favicon (`public/assets/favicon.png`, `public/favicon.ico` with 16, 32 and 48 pixel images) is a new flat
  mark. Pages without a ruleset favicon also link an `apple-touch-icon` (180 pixels) and a web app manifest, `/site.webmanifest` (name
  RealmForge, 192 and 512 pixel maskable icons, colour `#14161a`), and a ruleset's own favicon replaces all of them. The README opens
  with the logo as a banner (`docs/images/`). `scripts/make_engine_favicon.php` is gone, since the old icon it generated is replaced.
- Restore a backup from the admin panel ([#178](https://github.com/Dragonsys/realmforge/issues/178)). The **Backups** page has a
  **Restore** link on each finished backup and a **Restore from a file** upload (a `.sql.gz`, up to `backups.restore_max_mb`, 256 by
  default). Both lead to a confirm page that shows the backup (made, size, ruleset, engine version, tables and rows, migrations) and says
  plainly that all live data is replaced, everything since the backup is lost, and everyone is signed out. The administrator ticks **I
  understand the live data is replaced**, gives a reason (1 to 255 characters) and confirms.
  **One reader for both sources** (`Core\DumpReader`, checked by `Core\BackupInspector`) accepts only the format `BackupService` writes,
  line by line: the header, `SET NAMES utf8mb4;`, `SET FOREIGN_KEY_CHECKS`, `DROP TABLE IF EXISTS` and `CREATE TABLE` for a table of the
  engine, the running ruleset or an installed module, and `INSERT`s of at most 100 one-line rows of strings, numbers and `NULL`. The file
  is refused if it has any other statement (`GRANT`, `CREATE USER`, `FUNCTION`, `TRIGGER`, `EVENT`, `LOAD DATA`, `INTO OUTFILE`, `USE`,
  another `SET`, a comment, a second statement on a line), any table that is not the engine's, any word in a table definition that `SHOW
  CREATE TABLE` does not print for an ordinary table (`DATA DIRECTORY`, `CONNECTION`, a foreign engine, `AS SELECT`, a generated
  column), or if it is cut short. Nothing from the file is ever run as SQL: the table definition is rebuilt from the checked line and the
  rows are bound as parameters. An upload is stored under a name of ours (`restore-upload-<random>.sql.gz`, never the uploaded name),
  checked whole first, and deleted if refused, with the reason shown.
  **Checks before anything changes.** New backups now start with a header (`-- engine:`, `-- ruleset:`, `-- migrations:`). An older
  backup without one is placed from its dumped `settings`, `rounds` and `schema_migrations` tables, and **refused when its ruleset cannot
  be told**. A backup of **another ruleset** is refused (switch rulesets first), and so is one **newer than this code** (a migration this
  server does not have, or a newer engine version).
  **How it runs.** The job (`Core\RestoreService`, state in `restore-job.json` in the backups folder, not in the database) puts the site
  in maintenance (503 "being updated" for every page, the API and the game list; only the restore's own pages and the cron URL work) and
  goes in steps. Each visit to the progress page or call of `/webcron.php` (or `bin/scheduler.php`) does `backups.restore_step_seconds`
  seconds of work. First, a **fresh backup of the live data is taken** (if it fails nothing is restored; the backup being restored is
  protected from pruning). Then the backup is loaded into **spare tables** (`rfr_<table>`, without their foreign keys) so the live data
  is not touched, and the row counts are checked. **One atomic `RENAME TABLE`** then puts them in place and moves the old tables aside
  (`rfo_<table>`, dropped next), the foreign keys are added, an older backup gets the **pending migrations** (the ordinary migration
  path), and the site opens. A step that stops without saving how far it got is redone from the start of its table. A failure before the
  switch changes nothing: the progress page shows the error and the name of the backup taken first and offers **Try again** or
  **Cancel**. After the switch, the site stays in maintenance with the error and **Try again** (or **Open the site without the missing
  migrations**).
  **Afterwards,** every session is ended (`Core\SessionEpoch`, a mark kept in a file, so the restore cannot bring an old one back), an
  uploaded file is deleted, and a `restore` line goes to the scheduler log. The admin log gets a `backup.restore` row written after the
  restore, with `user_id` 0 for the server and `admin_user_id` the acting admin (empty for the server password or when that account is
  not in the restored data). Its `changes` hold the admin's name, the backup, its source `listed` or `upload` (and the upload's SHA-256),
  the backup taken first and the engine version from and to, and the reason. The restore pages are administrator-only. New settings
  `backups.restore_max_mb`, `backups.restore_max_uncompressed_mb` and `backups.restore_step_seconds`.
- The admin's player editor ([#177](https://github.com/Dragonsys/realmforge/issues/177)). There is one page per player at
  `/admin/players/{id}`, linked from the player's name on the Players page. The page is **one form** with a section for the account and
  one for the player's game, filled in with the current values, and one **Reason** field and one **Save changes** button at its end; the
  player's history follows the form. A save changes only what differs from the current values (or is ticked) and lists what it did, and
  with nothing changed it is an error ("Nothing to change.").
  **Account** covers the player's name (the sign-up rule, case as sign-up compares it), a **Banned** checkbox (tick to ban, untick to lift
  the ban; the reason is kept with the ban), and a **Locked until** UTC date and time (up to 365 days ahead) with a **Lift the lock**
  checkbox. A locked player cannot sign in, and their sessions and API tokens stop at once, like a ban; the lock lifts itself when the
  time passes, with no task. There are also the checkboxes **Reset the password** (a generated one, shown once after saving, only its
  hash stored; it ends the player's sessions and revokes their API tokens) and **Sign out everywhere and revoke API tokens**. The email
  is shown and cannot be changed.
  **Empire** (the empire family, through the new `FamilyGame::playerEditor()` and `Core\PlayerEditor`) covers its name, exact amounts for
  every resource, land type, building, unit, job and meter and the people and tax rate (whole numbers from 0 to 1,000,000, meters and the
  tax rate within their bounds; the game's limits still trim, and the result says so), its turns, and the checkboxes **End protection
  now** (while it is protected), **Give protection back** (where the game has protection) and **Bring back into play** (while it is out of
  play; refused if it would fall again at once).
  Everything from one save runs in one database transaction. When any part is refused (a bad value, a name that is taken, a return that
  falls again) nothing is kept, not a change, not a reset password, not a log row. Each change writes its own row in the new **admin
  log** (`admin_log`: when, player, action, what changed, reason, the admin's address and `admin_user_id`, which names the acting admin
  and is empty for the server password, see [#203](https://github.com/Dragonsys/realmforge/issues/203); no password or hash), all with the
  save's one reason (1 to 255 characters), and the rows appear in the player's history on the page. The Players list keeps its quick
  **Ban** and **Lift ban** forms (each needs a reason; lifting a ban now needs one too).
  Migration `core/0015_player_editor.sql` adds `admin_log` and the `users` columns `locked_until`, `lock_reason`, `locked_at` and
  `session_version`. A player's session now carries the account's session version, so a reset or "sign out everywhere" ends it at its
  next request. New refusals: `account_locked`, `bad_reason`, `bad_lock_until` and the editor's own (see `lang/engine/en.php`).
  `Players::cleanName()` and `EmpireService::cleanName()` hold the name rules that sign-up and founding use, and `Defeat::reinstate()`
  brings back a dead or out empire. `admin` joins the ruleset keys a ruleset may not take (`Rulesets::RESERVED`), since the log's table
  starts with it. An add-on needs no change: `FamilyGame` gains a method, which only the empire family implements.
- Players as admins ([#203](https://github.com/Dragonsys/realmforge/issues/203)). A player can hold one of three **admin roles**, each
  including the one before. A **moderator** has the dashboard, the Players list, the player editor's account part (the name,
  **Banned**, a lock and lifting it, **Sign out everywhere**) and announcements. A **gamemaster** also has the **Reset the password**
  checkbox and the whole game section of the editor, starts and ends rounds, regenerates the map and runs tasks. An **admin** has
  everything else (settings, modules, ruleset, navigation, privacy, game list, backups, migrations).
  One table, `AdminRoles::PAGES` (route to lowest role, anything not listed needs `admin`), decides the pages, and
  `AdminRoles::PLAYER_FIELDS` the two parts of the editor's one form above a moderator. The admin guard checks the table, and the admin
  menu, the dashboard and the editor show only what the role may use: a page above the role goes back to the dashboard with a note, and a
  moderator's editor has no password checkbox and a short note in place of the game fields. `PlayerAdmin::save()` enforces the same on the
  server. A post that changes something above the admin's role (a ticked password reset, game fields) is refused as a whole with
  `role_not_allowed`, and nothing is saved.
  A player with a role signs in to the game as usual, opens `/admin/login` (the game header shows them an **Admin** link to it) and types
  their own password again. The server password stays as the fallback way in and acts as a full administrator. Every admin request asks
  the database again, so taking away or changing the role, a ban, a lock, a password reset, "sign out everywhere" or signing out of the
  game ends the admin session (a role change applies at once), and the admin session times out as before. Failed passwords of either
  kind share one count per client address.
  Only the server password can give or take away a role: the editor shows it an **Admin role** select (none, moderator, gamemaster,
  administrator) in the Account section, saved with the same reason in the same transaction, with its own log row (`player.role`), and
  nobody changes their own. A player cannot be changed by an admin whose role is below theirs (a gamemaster could otherwise reset an
  admin's password and sign in as them). The editor then shows the player's facts and history with a notice and no form, and a post is
  refused with `role_outranked`, as is the Players list's Ban and Lift ban.
  The admin log now records who acted (`admin_user_id`, empty for the server password), the player's history shows it in a new **By**
  column, and the header shows who is signed in to the panel. The Players list shows each player's role. Migration
  `core/0016_player_admins.sql` adds `users.admin_role`. New refusals: `bad_role`, `role_server_only`, `role_self`, `role_outranked` and
  `role_not_allowed` (see `lang/engine/en.php`).
- A listed game registers itself with the game list ([#199](https://github.com/Dragonsys/realmforge/issues/199)). When the admin turns the
  listing on, and when the admin saves its settings while it is on, the game posts its address (`url=<app.url>`) to
  `<list address>/register` once the save has committed, and the list reads the listing at once. When the admin turns the listing off,
  the game posts to `<list address>/unregister`, and the list removes the game because its listing now answers `404`. The request goes
  server to server with a 10 second timeout, over `https` only (plain `http` only when the list's address is on this computer, which the
  setting now allows for a test list), with no redirect and the user agent `RealmForge/<version> (+<app.url>)`. It uses curl when the
  extension is loaded and PHP's http stream wrapper otherwise, so no new extension is needed.
  The admin's Game list page shows the last result and a **Register again** button (`POST /admin/game-list/register`, with the form
  token). The result reads "Listed on games.dragonsys.org (added ...)" with a link to the game on the list, "The list refused it: ...",
  or "Could not reach the list: ...", with the list's own words escaped. It is kept in the `game_list_result` row of the `settings` table,
  which the Settings reset keeps. A failed request never blocks the save, and with no good `app.url` the game sends nothing and the page
  says why. The Join and Leave links stay as the manual way. docs/GAME_LIST.md now describes `/register` and `/unregister` for every
  engine, how to style a game's own page on the list, and the list's icons, table and feed, and is checked against the list's code.
- A game can be listed on the public game list ([#72](https://github.com/Dragonsys/realmforge/issues/72)), a directory of running games at
  `https://games.dragonsys.org` that players use to find a game to join. It is off until the admin turns it on. The new admin page **Game
  list** has the opt-in, a description (1 to 500 characters of plain text), a choice whether the player counts are public, and the list's
  address (default `https://games.dragonsys.org`, an `https://` address with no path). Once the game is listed, the page shows the
  listing as it will be published, with a "Join the game list" link and a "Leave the game list" link to the list, built with the game's
  address URL-encoded.
  The game publishes the listing at `GET /.well-known/game-listing.json`, built from its live state on every request: the game's address,
  name, description, language, the engine and ruleset, whether sign-up is open, the player counts (all players and those active in the
  last 7 days; `null` when hidden), the running round, the ruleset's favicon and when the details last changed. It answers with
  `Access-Control-Allow-Origin: *` and `Cache-Control: public, max-age=300`, with no session and no cookie, and gives a plain `404` while
  the game is not listed. While it is listed, the page footer has a "Find other games" link to the list's RealmForge view. The listing
  needs no new PHP extension, and the content security policy is unchanged.
  The protocol, which every Dragonsys game engine follows, and RealmForge's side are in [GAME_LIST.md](GAME_LIST.md). The new setting
  `app.url` (empty by default) sets the game's public address when a proxy or a second name makes the request's host differ from it.
  `FamilyGame` gets `playerCount()` and `signupOpen()`. The Settings page's "Go back to the config files" and the ruleset switch keep the
  game list's choices.
- The admin Modules page is one table instead of cards, with a row for each module. A line above it counts the modules installed and how
  many are active and inactive (and off for this ruleset, or with the folder missing), then the ones in the folder that are not
  installed. The columns are the title (with the version and name under it), the description from `module.json`, the status (Active,
  Inactive, Off for this ruleset, Not installed or Folder missing, each a word with its own colour), whether it supports this family,
  whether it supports this engine (its module API against the one the core offers, with the reason in words), the author, when it was
  installed and the version installed, and the actions (install or upgrade, switch on or off, settings, remove). Click a heading to sort
  by title, status, family, engine, author or installed, and click again to reverse it. The sort is in the address
  (`?sort=status&dir=desc`) and is done on the server, so it needs no JavaScript. The rows group by the new optional manifest field
  `category` (1 to 32 characters), with the modules that name none last, and by nothing when no module names one. The manifest's optional
  `description` is now checked too (1 to 300 characters). The table scrolls sideways on a phone
  ([#179](https://github.com/Dragonsys/realmforge/issues/179)).
- A module's setting or preference can be a drop-down list. The new field type `choice` (module API 2; an API 1 module
  that declares one is refused) takes `options`, an object of `"key": "label"` pairs (at least two; keys are lower-case
  letters, digits and `_`, starting with a letter), and a `default` that is one of the keys. module.json is refused at
  install, with the reason, when the options are missing, empty or malformed, when the default is not a key, or when a
  field of another type has `options`. The admin's module settings page and the player's Preferences page show it as a
  labelled select with the saved (or default) value chosen; a value that is not a key is refused like any wrong value,
  and nothing is saved. The module reads the saved key as a string
  ([#189](https://github.com/Dragonsys/realmforge/issues/189)).
- A module can add links to the page footer. The new filter hook `footer.links` (module API 2; an API 1 module that names
  it is refused) takes a list of `[path, label]` pairs like `nav.links`, with the signed-in `player` (or null for a
  visitor) in its context. The footer prints them after Privacy, separated by the same bars, on every page that shows
  the footer, the admin's pages included. Each module's links share the key `module:<name>`. The admin's Navigation page
  gets a Footer links table, shown while a module adds footer links, to hide and order them with a Show box and a position
  for each module; the choices are kept as `footer_hide` and `footer_order` in the `navigation` setting, apart from the bar's.
  A site with no footer links looks and saves as before
  ([#188](https://github.com/Dragonsys/realmforge/issues/188)).
- A ruleset can rename the land and the acre, like the empire and the alliance: `term.land` (default "land"),
  `term.acre` and `term.acres` (default "acre" and "acres"), so a space game can say "planets". Every player page,
  news line, refusal and flash that said land or acres now uses them (the empire page, the War page, the rankings, the
  Hall of Fame, past rounds, the round's goal and features), and a count takes the singular for exactly one
  ("1 acre", where the engine used to print "1 acres"). A text writes `{term.acre:acres}` for the unit's word chosen by
  the count in the parameter `acres`; `Lang::plural()` and `Lang::counted()` do the same in a view. A ruleset that sets
  none reads as before, except three sentences reworded to fit any count or word ("For sale: only 7 acres.", "You
  settled your new land.", "Marsh is not a type you may settle."). The names scan in `NamesTest` now fails a bare
  "land", "acre" or "acres" in a player view
  ([#171](https://github.com/Dragonsys/realmforge/issues/171)).
- [ENGINE_PLAN.md](ENGINE_PLAN.md) designs 0.5.0's maps and images in four batches (images for rulesets, images for
  modules, the map, map rules), and the status lines of REALMFORGE_PLAN.md and ENGINE_PLAN.md say 0.5.0 is released.
  SAGA_PLAN.md and TRADERS_PLAN.md list what the core gives every family from 0.5.0 (pictures, the map, the player editor),
  and TRADERS_PLAN.md says its sectors will use the map's `graph` kind.
- Images for rulesets. A ruleset may set an `images` section with a `logo` and a `banner`, and per kind (`races`, `units`, `buildings`,
  `land_types`, `ops`, `attack_types`, `resources`, `terrain`) a picture for each key, with the files in the package's `assets/` folder.
  The schema refuses an unknown kind, a key the matching section does not have, a name that is not a plain file name and any extension
  but png, jpg, jpeg, webp and gif (never SVG, which can carry script).
  The pages show the pictures beside the text, never instead of it: the logo in the header, the banner on the front page and the Round
  page, a race on the founding form and the overview, and land types, buildings, forces, the War page's unit picker, ops and attack
  types, the market's goods, the stores and the round pools. A thing with no picture, a missing file and every admin page show the text
  alone, so a ruleset with no `images` section looks as before. `Core\Images` writes the tags, which the views get as `$img`
  (`$img->tag('units', 'soldier', 'icon')`). Each tag has a size class (`img-icon`, `img-card`, `img-banner` in `site.css`), the file's
  own width and height, lazy loading, an alt text that is the thing's name (or empty where the page prints the name) and no inline style,
  so the Content-Security-Policy is unchanged. `RulesetInterface::images()` and `FamilyGame::images()` give the section with its defaults.
  A package check, shown as a warning on the admin Ruleset page and never a refusal, reports a missing or unreadable file, an image over
  512 KB or 1024 pixels a side (2400 for the banner) and more than 300 images. The shared file rules moved from `Core\RulesetAssets` to
  `Core\AssetFiles` (`RulesetAssets` keeps its methods). An image's URL carries a version taken from its content and is served with
  `Cache-Control: public, max-age=31536000, immutable`, while a stylesheet keeps its day. The demo's pictures (a logo, a banner and 26
  small icons) are generated by the new `scripts/make_demo_art.php` with PHP's GD. Part of
  [#70](https://github.com/Dragonsys/realmforge/issues/70) (batch 1).
- Images for modules. A module may ship an `assets/` folder and an `images` section in `module.json` (key => file; `banner`, `icon` and
  keys of its own), on module API 2. The manifest check refuses an `images` that is not an object, a key that is not a short lower-case
  word, a file name that is not a plain name ending in png, jpg, jpeg, webp or gif (never SVG), and files under `images` on API 1. A
  missing or unreadable file and the limits of a ruleset's pictures (512 KB, 1024 pixels a side, 2400 for a banner, 300 files) are only
  warnings that the admin Modules page shows, and the module runs.
  The new route `GET /module/assets/{module}/{file}` serves a picture only for a module that is installed, switched on, running on this
  server and at its installed version, and, with the tested-version check on, whose file is in the tested version's list with the same
  SHA-256 (`Modules::assetPath()`; only that file is hashed). Anything else is a plain 404. It sends the same headers as a ruleset's
  picture: a versioned address, `Cache-Control: public, max-age=31536000, immutable`, the image type and `nosniff`, with the
  Content-Security-Policy unchanged.
  A module's class gets `$this->module->image($key, $size, $alt)`, which gives an `<img>` tag or an empty string (so the text stays), and
  its views get its pictures as `$modImg` (`$img` stays the ruleset's). Both use `Core\ModuleImages` and the tag of `Core\Images`
  (`Images::element()`, `Images::fileWarnings()`). `Modules::routes()` is now an instance method. The admin pages still show no pictures.
  The shipped `chronicle` module is version 1.1.0 on module API 2, with a banner generated by the new `scripts/make_module_art.php` (it
  and `make_demo_art.php` share `scripts/art_canvas.php`), and its tested-version entry replaced. Part of
  [#70](https://github.com/Dragonsys/realmforge/issues/70) (batch 2).
- The map. A ruleset may set a `map` section describing a `grid` (4 or 8 neighbours), `hex` (six) or `graph` (named places with weighted
  links) map. It is either fixed in the config (`layout`, or `places` and `links`) or generated when the round starts from terrain
  weights and smoothing with the game's dice, up to 2,500 cells, 500 places and 5,000 things on the map. A ruleset class may give its own
  layout (`mapLayout()`) and its own placement (`mapPlace()`). The migration `core/0013_maps.sql` adds `maps`, `map_places`, `map_links`
  and `map_occupants`, per round and cleared when the round is.
  Empires are placed as they are founded, start over or are brought back (`spread`, `random`, `fixed` or by the class). A full map
  refuses with `map_full` and the founding is undone, and a fallen empire leaves the map. Raider camps are placed when the map is made.
  The new Map page (`/map`) draws the map as an inline SVG with every position an attribute (no inline style, so the
  Content-Security-Policy is unchanged), every place a link with a title, a plain list under it, and `?place=` for a place's details with
  no script. Its link is in the top bar only for a ruleset with a map, and its sections are `map.board`, `map.place` and `map.places`.
  `GET /api/v1/map` answers from the same view, `me` gains `empire.place`, and the admin's Map page (`/admin/map`) shows the whole map
  with a Regenerate button that works only before the round's first empire. Modules on API 2 read the map with `ModuleContext::map()`,
  read only.
  A ruleset with no `map` section is unchanged. The schema now checks that the `images.terrain` keys are terrain of the map. The demo is
  version 1.19.0 with a hex map of nine by seven and five generated terrain pictures. Part of
  [#70](https://github.com/Dragonsys/realmforge/issues/70) (batch 3).
- Map rules. The `map` section may set `rules`, all optional. These are `attack` and `op` (`max_distance`, `adjacent_only`, and a `range`
  for single attack types or ops: a distance, `adjacent` or `any`), `travel` (`minutes_per_step`) and `fog` (`mode` `none`, `radius` or
  `explored`, with a `radius`). An attack or an op on another empire beyond its reach is refused with the new `out_of_reach` before
  anything is spent; an empire with no place on the map is never limited, and raids on raider camps are not. Travel time is added to an
  attack type's `travel_minutes` and an op's `delay_minutes`, so a far target takes longer. The War page's target list and
  `GET /api/v1/targets` give each empire a `distance` and a `reach`, with a new filter (`reach`: keep those in reach) and a new sort
  (`distance`).
  Fog applies in one place, `GameMap::view()`, so the Map page, `GET /api/v1/map`, the target list and a module's reader all show the
  same thing. Places out of sight are left out (and their links), `explored` keeps the places seen before as terrain only, each place has
  `visible`, the view has `fog`, and `?place=` for a hidden place is `no_such_place`. A module reader sees nothing under fog until it
  looks `as()` a player, while the admin's Map page shows everything. The migration `core/0014_map_seen.sql` adds `map_seen` for
  `explored`, cleared with the round and when an empire falls or is placed anew.
  A ruleset class may answer `mayReach()`, `travelMinutes()` and `sight()` (`ConfigRuleset` answers null, so the data rules apply). A
  round modifier may change any `map.rules` value, and `peaceful` takes the ranges of the attack types and ops it removes. A ruleset
  with no `rules` is unchanged. The demo is version 1.20.0 with an attack reach of five steps (three for a volley, scouting anywhere)
  and fog within four. Part of [#70](https://github.com/Dragonsys/realmforge/issues/70) (batch 4).
- A favicon for each ruleset. The `images` section takes a third single picture, `favicon`, a square PNG in the package's `assets/` (the
  schema refuses any other extension, and SVG as everywhere). Every page's head now links it with `<link rel="icon" type="image/png">`
  and `<link rel="apple-touch-icon">`, admin pages included, through the same versioned URL and year-long cache as the other pictures,
  so the Content-Security-Policy is unchanged. A ruleset with none, and a favicon whose file is missing or unreadable, gets the engine's
  own icon at `public/assets/favicon.png`. `public/favicon.ico` is a real file with the same picture (a PNG inside an ICO), so a request
  for `/favicon.ico` is answered by the web server and never a 404 (Apache with the top `.htaccess`, and PHP's built-in server through
  `router.php`). The package check warns about a favicon that is not a PNG, not square or outside 16 to 512 pixels a side.
  `Images::favicon()` and `Images::faviconWarnings()` are new, `View::useFavicon()` gives the layout its URL, and
  `RulesetInterface::images()` and `FamilyGame::images()` now include `favicon` (null when unset). `scripts/make_demo_art.php` generates
  the demo's. The demo is version 1.21.0 with a 128 pixel favicon of its own (the hearth fire in its shield)
  ([#185](https://github.com/Dragonsys/realmforge/issues/185)).

### Changed

- The admin Modules page hides, by default, the modules that do not fit the game you are running
  ([#197](https://github.com/Dragonsys/realmforge/issues/197); it also covers [#196](https://github.com/Dragonsys/realmforge/issues/196),
  closed into it, since a module that is hidden needs no compatibility to show). A module that is not installed and does not support the
  running family, needs a newer module API than the engine offers, or is off for the running ruleset is left out. A link above the table,
  "Show all modules (n hidden)", lists every module, and "Hide modules that don't fit" goes back. The choice is the query parameter
  `show=all`, so it works without script, and both links and the column headings keep the current sort.
  A module that is installed is never hidden, even one that no longer fits (after a ruleset switch), so it can be switched off, explained
  or removed. Every row that does not fit says why in words under its status ("Needs the saga family", "Needs engine module API 3", "Off
  for this ruleset: works with baronies, shires"; all that apply are listed), never by colour alone, and a row that fits gets nothing
  extra. The summary line adds how many installed modules do not fit and how many modules are hidden. `Modules::available()` gains `fit`
  (from the new `Modules::misfits()`), and `ModuleList::build()` takes a `showAll` argument. The note under "Off for this ruleset" no
  longer repeats the old "it does not support this ruleset (x)" line, since the reasons above replace it.
- docs/GAME_LIST.md lists `privacy` among the engine keys the list reserves, since games-list 0.3.0 serves its
  privacy policy at `/privacy` ([#201](https://github.com/Dragonsys/realmforge/issues/201)).
- The test runner reports every PHP notice, warning and deprecation and fails the test that raised it (`@`-silenced
  calls and the runner's own "headers already sent" aside), so a call that a newer PHP deprecates fails in the tests and
  not on a live page ([#199](https://github.com/Dragonsys/realmforge/issues/199)).
- The home page says a round "ends at" its end time, not "runs until"
  ([#191](https://github.com/Dragonsys/realmforge/issues/191)).
- The Lang parameters `distance`, `reach` and `radius` are printed as given, like `place`, so a refusal can carry a ready
  phrase ([#70](https://github.com/Dragonsys/realmforge/issues/70), batch 4).
- CI pulls the MariaDB and MySQL images for its test jobs from AWS's public mirror of Docker Hub, since Docker Hub
  refused GitHub's runners ([#181](https://github.com/Dragonsys/realmforge/issues/181)).
- The demo ruleset is version 1.21.0 and needs RealmForge 0.5 (`^0.5`): it sets the `images` section (with a favicon of its own) and the `map` section (with rules).
- The `chronicle` module is version 1.1.0 and on module API 2 (it was 1.0.0 on API 1): its page starts with a banner,
  and it needs RealmForge 0.5. A module on API 1 is unaffected, and so is every other module.

### Fixed

- A switched-on module that the running ruleset does not support no longer loads. A module's manifest may now say
  `"needs_ruleset_entry": true` (API 2 only; refused on API 1). Without an entry for it under the ruleset's `modules` section (an empty
  entry counts), the module is not loaded, so one that works only through the host, such as a lottery, no longer shows a menu link and a
  page saying "not available in this game", and no longer runs its daily hook on a ruleset with no `modules` section, like the demo. A
  module whose `families` or `rulesets` leaves out the running one is likewise left out quietly, where the error log had named it on
  every request. Such a module stays switched on in the database, so it runs again by itself on a ruleset that supports it. The admin
  Modules page shows it as "Off for this ruleset" with the reason in plain words, and the player's Preferences page leaves it out.
  `Modules::available()` gives each module `active` (running) next to `enabled` (the admin's switch) and `off_reason`, and
  `Modules::offReason()` gives the reason for one module ([#176](https://github.com/Dragonsys/realmforge/issues/176)).

## [0.4.0] - 2026-12-16

### Added

- [ENGINE_PLAN.md](ENGINE_PLAN.md) designs 0.4.0 in seven parts
  ([#133](https://github.com/Dragonsys/realmforge/issues/133)): a daily clock; defeat, death and starting over; rounds
  that players end, with the Round settings page, round modifiers and seasons; offers and random events; module API 2,
  so modules can change an empire (version 1 modules keep working); switching off alliances, aid and messages; and
  look and navigation (colours, themes, names for things, top navigation, a full-width layout with columns, a shorter
  footer and a Privacy Policy page). It also names which parts are shared features and which are core or empire work.
- The 0.4.0 plan also covers late joiners, a notice to every player when a round ends and to an empire that falls,
  and modules paying from a round pool ([#144](https://github.com/Dragonsys/realmforge/issues/144)). It places four bug
  fixes in the parts that touch their code: unused daily turns
  ([#141](https://github.com/Dragonsys/realmforge/issues/141)),
  the taxes and daily prize news ([#140](https://github.com/Dragonsys/realmforge/issues/140),
  [#143](https://github.com/Dragonsys/realmforge/issues/143)) and resources kept off the market
  ([#142](https://github.com/Dragonsys/realmforge/issues/142)).
- A daily clock for a DailyTurns game (`pace.clock`, [#134](https://github.com/Dragonsys/realmforge/issues/134)). Every day at
  `refill_hour` each empire's turns arrive at once, from a timed task `clock` that replaces `turns`, once for each day however often it
  runs (the new `empires.clock_day`, migration `empire/0020`). `bank` keeps what is left or loses it. With `tick` false, spending runs no
  economy tick (the economy runs in the nightly run), and plain turns, the API's `turns` and focus actions are refused with
  `not_ticking`. `unit` shows turns as turns or minutes, and `shows_from` gives a story time that moves on by the minutes used. The
  empire page shows the turns left and the time to the next refill, the API's `me.empire.clock` the same, and the stored-turns warning and
  inbox reminder apply only when turns are kept. A game with no `pace.clock` is unchanged.
- Attack types and ops may take a `[lowest, highest]` turn cost, rolled with the engine's dice each time (as
  `ruleset_actions` already could); the cost paid is shown after the report and is `turns` in the API's `attack`,
  `raid`, `scout`, `cast` and `act` answers. The schema refuses a turn cost above `max_turns`, which nobody could pay.
- The demo ruleset is version 1.7.0: pilfering takes one turn or two, and it needs engine `^0.4`.
- Defeat, death and starting over ([#135](https://github.com/Dragonsys/realmforge/issues/135), migration `empire/0021`). A ruleset's
  `defeat` section says when an empire falls (`when`: land, population, score, a resource, unit or building at or below a number),
  whether the rankings list the fallen, whether and how often it may start again (`restart`: `max`, `cooldown_hours`, `keeps` and
  `protection`), whether a player may give it up (`abdicate`) and when an idle empire goes (`idle_days`, `idle_action`). An empire is
  `active`, `dead` or `out`. An attack, op or action may also bring one down (`defeat` in `battleOutcome()` and `opOutcome()`,
  `ActionResult::defeat()`), and an action with `on_out` may bring an `out` one back (`ActionResult::restore()`).
  A fall, in the transaction of the change that caused it, ends the empire's alliance, treaties, listings, deals, plans and queued work,
  brings its attacks home, tells the round (`empire_fell`) and the empire (`you_fell`: who brought it down, why, whether it may start
  again and from when), and fires the module hook `empire.defeated`. An empire out of play is skipped by every run and left out of the
  world's counts, the rankings (the fallen are listed below), target lists and directory choices. It is refused as a target
  (`target_out`) and as an actor (`empire_out`). Players can start again (`POST /empire/restart`, the API's `restart`) or give up
  (`POST /empire/abdicate`, `abdicate`), and there is `fallen` in the rankings answer and `status` in `me`. New `RulesetInterface`
  methods `defeat()`, `defeated()` and `restartState()`, all with defaults in `ConfigRuleset`, and `RoundHooks::inPlay()`,
  `FamilyGame::fallen()` and the `Roster` contract with the empire family's `EmpireRoster`, for the parts that follow.
- The demo ruleset is version 1.8.0: a realm with no acre left falls, a lord may give the realm up, and a fallen
  realm may start again once, keeping a quarter of its silver.
- `RulesetInterface::hasAutoplay()`, true when the ruleset has an auto action, beside `autoAction()`.
- Rounds that end from play, the first batch of part 3 ([#136](https://github.com/Dragonsys/realmforge/issues/136), migration
  `core/0010`). An action ends the round with `ActionResult::endRound($winner, $reason)`, and so may an `end_round` key in a `daily()`
  item and in a `battleOutcome()` or `opOutcome()` array. The engine closes the round at once in the transaction that did it
  (`RoundService::close()`: the end moves to now, with `rounds.end_reason` and `rounds.winner_id`; the first end wins) and ends it right
  after the commit, with the `rounds` task as the backstop.
  However a round ends (its date, an action, too few left, or the admin), the final standings put a declared winner first, the Hall of
  Fame gets an entry in the category `winner`, the news `round_ended` gives the reason and the winner, and every player who had an empire
  gets a notice. The API's `rounds` shows each round's `end_reason`, and the module hook `round.ended` carries it too.
  A ruleset's `round` section adds `end.remaining` and `end.min_started` (the round ends when that many empires or fewer are in play,
  asking the new hook `fewRemain()`, which by default names the best score the winner), `join.close_below` and `join.close_days_left`
  (new empires are refused with `join_closed`, and the new-empire page says why), `join.late` (an empire founded after a given day
  starts with a smaller share of its start amounts through the new hook `lateStart()`; a restart is not a late join) and `ends_on_day`
  with `min_days` (a round ends at the end of a day of the month; the admin's start form shows the date, and `RoundService::start()` and
  rounds that start on their own use it). New `RulesetInterface` methods `roundRules()`, `lateStart()` and `fewRemain()`, all with
  defaults in `ConfigRuleset`, the new `Engine\RoundEnd`, and `RoundService::start()` taking a null length.
- The demo ruleset is version 1.9.0: a realm founded after the first week starts with a little less silver and grain.
- The Round settings page, the second batch of part 3 ([#136](https://github.com/Dragonsys/realmforge/issues/136),
  [#60](https://github.com/Dragonsys/realmforge/issues/60)). A public page `/round` with a menu link, and `GET /api/v1/round` (which
  keeps its `round` and gains `sections`), show the running round's name, start and end (and, once it is over, why and who won), the
  ruleset and engine versions, the pace by turn model (turns a day, the most stored, the start, protection and what it blocks, the daily
  clock, the length of a game day, the nightly hour), the limits (attacks and ops a day, attack types, the score a target needs, alliance
  size, wars), what is switched on or off, the join rules (`round.join`), how the round ends early (`round.ends_on_day`,
  `round.end.remaining`) and what makes an empire fall. A section appears only when the ruleset uses its feature, and with no round
  running the page says so.
  The core renders what the family returns from the new `FamilyGame::roundInfo()` (sections of rows with a `label`, a `value` and the raw
  `data`). The empire family builds them in `Engine\RoundInfo`, one method per section, with room for the round modifiers, goal and
  season of the next batches. New `RoundService::details()` and `settings()` (reads `rounds.settings`, an empty list when it is empty or
  broken). All wording is `round.*` in `lang/engine/en.php`, which a ruleset may override.
- Round modifiers, the third batch of part 3 ([#136](https://github.com/Dragonsys/realmforge/issues/136),
  [#84](https://github.com/Dragonsys/realmforge/issues/84)). A ruleset's `round_modifiers` section (key => `name`, `description` and any
  of `set`, `scale`, `off` and `modifiers`) lists changes the admin may start a round with. The start form has a checkbox for each, and
  `rounds.modifiers` (an admin setting, keys split by commas) is the choice for rounds that start on their own. The choice is stored in
  `rounds.settings` and fixed for the round.
  The engine applies it to the ruleset's config before the ruleset is built (`RoundModifiers::apply()`), checks the result with the
  ruleset schema, and refuses a modifier that adds or removes an item key. Each modifier is checked alone when the ruleset loads and the
  chosen set together when the round starts, so a broken choice is refused before the round begins (`bad_round_modifiers`). Every game
  gets `fast` and `slow` (the pace twice as quick or half as quick by turn model), `peaceful` (attacks, ops and raiders off) and
  `no_trade` (trade and markets off), where they make sense; a ruleset hides one with `false` or replaces it with a modifier of the same
  key. A modifier's round-wide `modifiers` show on the bonuses list as the source `round:<key>` (kind `round`).
  The Round page and the API's `/round` gain a `modifiers` section after `pace`, and the admin dashboard lists them for the running
  round. New `RulesetInterface` methods `roundModifiers()`, `chooseRoundModifiers()`, `withRoundModifiers()` and `activeRoundModifiers()`
  (all implemented by `ConfigRuleset`), `RoundHooks::chooseModifiers()` and `FamilyGame::roundModifiers()` and `roundModifiersOf()`; a
  ruleset that extends `ConfigRuleset` needs no change. Demo ruleset 1.10.0 offers `harvest` (half again as much food) and `lean` (half
  the starting silver and the opening land market). Migration: none.
- Goals, seasons and tournaments, the last batch of part 3 ([#136](https://github.com/Dragonsys/realmforge/issues/136),
  [#85](https://github.com/Dragonsys/realmforge/issues/85)). A ruleset's `round_goals` section (key => `name`, `description`, `measure`,
  `kind` and a default `target`) gives a round a way to be won. A `first_to` goal ends the round at once when an empire reaches the
  target (checked for the saving empire after each save, with the reason `goal` and that empire as the winner in the news, the Hall of
  Fame and the results as `details.goal`). A `best` goal ranks the standings and the end by its measure instead of score. The admin
  picks a goal and its number on the start form, and `rounds.goal` (`key` or `key:target`) is the choice for rounds that start on their
  own. Every game gets `first_land`, and with a `networth` section `first_networth` and `best_networth`; a ruleset hides or replaces
  one.
  A `seasons` section (key => `name`, `description`, `days`, `modifiers`, `goal`, and `tournament` with `signup_hours`) gives ready-made
  rounds: choosing a season (the start form, or `rounds.season`) fills the length, modifiers and goal, and labels the round. A tournament
  is created to start after its sign-up window. Players found empires in it, and nothing ticks and no clock, turn or protection starts
  before the start (the land and world market refills and the economy tick now check the round has started). Nobody joins after the
  start (`join_closed`, reason `started`), nobody starts again after a fall (`restart_off`), and every empire starts equal, without the
  late-join scaling.
  A goal and a season are checked when the ruleset loads and again, through the ruleset class, when the round starts (`bad_round_goal`,
  `bad_round_season`, `bad_round_modifiers`). The Round page and the API's `/round` gain a `season` section (first) and the goal in
  `end`. The admin dashboard shows the running round's season and goal, and the home page says when a round that has not started begins.
  New `RulesetInterface` methods `roundGoals()`, `chooseRoundGoal()`, `seasons()` and `chooseSeason()` (implemented by `ConfigRuleset`),
  `RoundHooks::chooseGoal()` and `chooseSeason()`, and `FamilyGame::roundGoals()`, `roundGoalOf()`, `roundSeasons()` and
  `roundSeasonOf()`; a ruleset that extends `ConfigRuleset` needs no change. Demo ruleset 1.11.0 adds the goal `hoard` (first to 5,000
  silver) and the season `skirmish` (a three-day tournament on a fast round with a one-hour sign-up). Migration: none. This finishes
  part 3.
- Offers, a shared feature for the empire family (part 4 batch 1 of [ENGINE_PLAN.md](ENGINE_PLAN.md), part of
  [#137](https://github.com/Dragonsys/realmforge/issues/137)). A ruleset's `offers` section gives kinds with a `price`, `gives`
  (resources and timed modifiers), an optional ruleset `action` run for free when the offer is taken, `hours`, `max_open` and `chance`.
  The daily run (once a UTC day) rolls the chance for each empire, an action may post one with `ActionResult::offer()`, and a ruleset may
  choose with the new `RulesetInterface::offersFor()` (`ConfigRuleset` returns none). Offers show on a new Offers page and tab with a
  count of those waiting, and in the API (`offers` in `/me`, the actions `offers`, `accept_offer` and `decline_offer`).
  Taking one pays the price, gives everything and runs the action in one transaction, and it cannot be taken twice, after it runs out or
  without the price. An hourly task closes offers that ran out, and an empire that falls loses its open ones. New core hooks
  `offer.posted` and `offer.accepted`, a new shared `Grant` helper, new `ActionService::performFree()`, and `offer` and `owner` join the
  keys a ruleset may not take (`Rulesets::RESERVED`). Demo ruleset 1.12.0 adds the `merchant` offer. Migration:
  `shared/0004_offers.sql` (tables `owner_offers` and `offer_runs`).
- Round-wide random events, a shared feature for the empire family (part 4 batch 2 of [ENGINE_PLAN.md](ENGINE_PLAN.md), part of
  [#137](https://github.com/Dragonsys/realmforge/issues/137); this finishes part 4). A ruleset's `events` section sets the game year
  (`year_days`, default 30: UTC days, or in-game days in a calendar game), `per_year` (default 1) and a `list` of events. Each event has
  a `weight`, a `scope` (`all`, a `share` of the empires drawn at random, or the `top` or `bottom` N through the new `Ranked::standings()`
  by score or another ranking), `resources` given or taken (a number or a `percent` of what the empire holds, never below none), a timed
  `effects`, an `offer` kind to post to each empire hit, and `hook: true` to hand the event to the ruleset.
  The first run in a game year draws its events by weight with the engine's dice and gives each a due day, and the new task `events`
  (hourly, or every day-length in a calendar game with a shorter day) strikes the ones due, once. Each empire is changed in its own
  transaction through `Purse`, `Boons` and `Grant` (the source is `event:<key>`), gets a private news item `round_event_hit` (a notice)
  and the round a public `round_event`; the lang keys `event.<key>`, `headline.<key>` and `outcome.<key>` word them. The Round page and
  the API's `round` have an Events section (the year, events a year and the events that struck, newest first) and Features shows Events
  on or off. New contracts `Strike` (the empire family's `EmpireStrike` supplies it) and `Ranked::standings()`, and new
  `RulesetInterface::worldEvent(string $key, World $world, array $empires, Random $random)` (`ConfigRuleset` returns none, so a class
  that extends it needs no change; the items are applied by the same code as `daily()`'s). Demo ruleset 1.13.0 adds a harvest festival
  each seven-day year. Migration: `shared/0005_events.sql` (table `round_events`).
- Module API 2, the first batch of part 5 ([#138](https://github.com/Dragonsys/realmforge/issues/138)). `Modules::API` is 2, and a
  manifest says `api` 1 or 2. Modules on API 1 (`chronicle`) see what they always saw, and a call to the host gives them a
  `ModuleError`. One that names `empire.defeated`, `offer.posted` or `offer.accepted`, which came in API 2 (`Hooks::SINCE`), is not
  loaded, and the admin's Modules page shows the reason and each module's API version.
  A module on API 2 plays moves for a player through `$this->module->host()->play($userId, $kind, $move, $options)` (`Core\ModuleHost`,
  `Engine\EmpireModuleHost`; `FamilyGame::moduleHost()`). It runs in one transaction, after checking that the round is open, the empire
  is in play and the ruleset allows the module, with an optional `stake` and turn cost (a number or a range, rolled with the engine's
  dice; a WorldCalendar game ignores it). The move gets a `Play` (`stake()`, `resource()`, `balance()`, `random()`, `state()`, `keep()`,
  `settle()` and `pool()`), and a refusal or an exception rolls back the stake, the turn cost, the state and the day's count together.
  A new ruleset section `modules` sets each module's `resource`, `max_stake` and `max_stake_share` (the cap is the lower of the two),
  `daily` moves a day, default `turns` and `allow` (resources, meters, and pools as `pool.<key>`). A module with no entry is refused
  with `module_off`, and the other refusals are `stake_too_high`, `daily_limit`, `bad_stake`, `module_not_allowed` and `pool_short`.
  What a module keeps between moves is in the new table `module_state` (migration `core/0011_module_state.sql`), which goes with the
  round and with the module when the admin drops its data. The demo ruleset needs no change. Part of #138.
- Module API 2, the second and last batch of part 5 ([#138](https://github.com/Dragonsys/realmforge/issues/138)). It adds two hook
  points and the way a module changes an empire from them. `empire.turn_ended` (empire family) fires from `TurnService::apply()`, so for
  every tick of every turn model. Its `kind` is `turn` (a spent turn, and the plain ticks an attack, op or module move pays turns with),
  `economy`, `day` (each calendar slot) or `nightly`, and it carries the empire and round ids, the `action` and the tick's `events`.
  `round.daily` (core) fires after the empire family's daily run with the round id, the round's `day` and the ids of the empires in
  play. Both are API 2 (`Hooks::SINCE`), so a module on API 1 that names one is not loaded.
  The event of `empire.turn_ended` carries `change`, and a module takes its part with `ModuleContext::change($event)`: an `EmpireChange`
  to `add()` or `take()` a resource, `moveMeter()`, `setEffect()` (a timed effect, source `mod:<name>`, replacing the module's earlier
  one on that modifier) or `notice()` (news `module.<name>.<event>`), and to read `balance()` and `meterValue()`. The engine applies it
  after every listener has run, in the empire's transaction, so a failed turn takes it back, and a resource never goes below nothing and
  a meter stays in its range. From `round.daily` a module calls the new `ModuleHost::forEmpire($empireId, $change)`, which changes one
  empire in one transaction of its own (not one for all) with the same rules, and refuses `no_round`, `round_closed`, `no_empire`,
  `empire_out` and `module_off`.
  What a change may touch is the ruleset's `modules.<name>.allow`: resource and meter keys as before, and now `effect.<modifier>` and
  `notice` (the schema checks them). A change it does not list, and every change of a module with no entry, is left out and logged once,
  not thrown. A listener that throws is logged and skipped as at every point, and also loses what it had asked for in that event
  (`Hooks::fire()` takes an optional callback for the failing owner). With no module listening, a tick builds no event and no change.
  The demo ruleset needs no change. Part of #138 (batch 2), which completes part 5.
- A module's listener can reach the game's dice and its ruleset entry
  ([#166](https://github.com/Dragonsys/realmforge/issues/166)): `ModuleContext::random()` gives the game's `Random`,
  the same instance `Play::random()` gives a move (so a test that fixes the game's dice fixes a daily draw), and
  `ModuleContext::limits()` gives the module's `ModuleLimits` from the ruleset's `modules` section, or null when it
  has no entry. Both are API 2 only and throw a `ModuleError` on API 1. `FamilyGame` gains `random()` and
  `moduleLimits()`, which the empire family's `Game` implements. Closes #166.
- Switching off alliances, aid and messages ([#92](https://github.com/Dragonsys/realmforge/issues/92), part 6). Three settings, all on
  by default. `diplomacy.alliances` false takes alliances out. The Diplomacy page loses its Alliance section and forms, `AllianceService`
  refuses every action with `alliances_off` (so do the API's six alliance actions), `GET /api/v1/me` leaves out `alliance`, nobody counts
  as an ally (no ally rules, no ally marks in target lists), and the Hall of Fame and final standings lose the alliance category, tag and
  column. `diplomacy.alliance_size` is ignored, and an alliance an earlier setting left behind is hidden, not used. `diplomacy.aid` false
  removes the Send aid section, and `sendAid()` and the API's `send_aid` refuse with `aid_off`.
  `messages.players` false (a new `messages` section; `Core\Messages::allowPlayers(bool)` is called by the family's game, so any family
  may turn it off) refuses `send()` and `reply()` with `messages_off` and takes the New message and Reply forms away. The game's own
  notices still arrive, and the inbox, the unread count, reading and deleting work as before. A web post for any of the removed forms is
  a 404, while the API keeps the actions in its list and answers them with the error.
  New round modifiers `no_alliances`, `no_aid` and `no_messages` turn each one off for a round (an engine modifier may now `set` a
  switch the config leaves out, which makes the key), and the Round page's Features list has a row each (Alliances, Aid between
  partners, Messages between players). `RulesetSchema` checks the new keys, `RulesetInterface` gains `messages()`, and `diplomacy()`
  gains the keys `alliances` and `aid`. A view of a ruleset that replaces `empire/messages` or `empire/message` gets `$canWrite` and
  should hide its compose and reply forms when it is false. The demo ruleset needs no change. Closes #92.
- A Privacy Policy page ([#81](https://github.com/Dragonsys/realmforge/issues/81)). It is a public `/privacy`, open to anyone (signed in
  or not, with or without a running round), linked from the footer and the sign-up form. Until the admin writes one, it shows the
  engine's default text (language key `privacy.default`), which says in plain English what the engine stores and why: accounts (player
  name, email address, password hash, sign-up and last sign-in time, ban reason), the session cookie, hashed internet addresses in
  rate-limit counters (deleted within a day or two), each round's empire and play data (deleted when the round ends; standings, Hall of
  Fame and news stay), messages (kept until both sides delete them), settings, API tokens (hashed) and their idempotency keys (about a
  day), add-ons' data and backups.
  The admin writes the page's text in a new **Privacy** admin page (`/admin/privacy`, menu entry), one text per language the game offers
  (`Lang::available()`; today `en`), stored in the table `privacy_policy` (`lang`, `body`, `updated_at`; migration
  `core/0012_privacy_policy.sql`). The text is plain: blank lines make paragraphs and every character is escaped, so tags show as typed.
  A language with no text of its own, and an empty save, show the default. `privacy` joins the reserved ruleset keys (the table prefix).
  The release review in DEVELOPMENT.md now reads the default text too. Closes #81.
- Names for things and pages ([#59](https://github.com/Dragonsys/realmforge/issues/59)). The engine's own words for what a player rules
  and for its pages are language keys a ruleset renames: `term.empire` and `term.empires`, `term.alliance(s)` and
  `term.treaty`/`term.treaties` (lower case, as they stand in a sentence), and `page.<key>` for every page and menu entry (`empire`,
  `my_empire`, `your_empire`, `found`, `war`, `plans`, `diplomacy`, `market`, `bank`, `offers`, `actions`, `messages`, `rankings`,
  `news`, `round`, `hall_of_fame`, `tokens`, `preferences`, `privacy`). A text says `{term.empire}`, `{Term.empire}` (capital),
  `{a_term.empire}` ("an empire", "a realm") or `{A_term.empire}`, and `{page.war}`. The engine's own sentences (news, refusals, the
  Round page, the default Privacy Policy) do the same, so a ruleset that sets `term.empire` to "realm" says realm everywhere, and the
  pages built from it (`page.empire`, `page.my_empire`) follow. New `Lang::term()`, `aTerm()` and `page()` for views. Every player view
  and page title now takes its names from them, and `NamesTest` scans the views so that none can hard-code one again (admin pages and
  the installer keep the engine's names). English output is unchanged for a ruleset that renames nothing. The demo ruleset is version
  1.14.0: realms and fellowships, the Marches, the Embassy, the Market square and the Standings. RULESETS.md lists the keys. Closes #59.
- Top navigation ([#71](https://github.com/Dragonsys/realmforge/issues/71)). `Core\Navigation` builds the bar the layout prints. Every
  link has a key: `rankings`, `news`, `round`, `hall_of_fame`, `empire`, `tokens`, `preferences`, `module:<name>` for what a module adds
  through `nav.links`, and the footer's `privacy` (hide only). A ruleset's `navigation` section sets `hide` and `order` (the rest follow
  in the engine's order) and its own `links`, each with a key, a label from its lang file, a path on this site or an `https://` address,
  and an audience (`all`, `players`, `empire` or `admin`). An `https://` link carries `rel="noopener noreferrer"`. The schema refuses
  unknown keys, bad audiences and paths that are not a path of this site or an `https://` address, and a link to a page of the game the
  ruleset does not use (`FamilyGame::pagesOff()`) is left out.
  A new **Navigation** admin page (`/admin/navigation`) hides and orders links. Its choices are the server setting `navigation` (in
  `settings`, no migration), win over the ruleset's, and can be undone. `FamilyGame` gains `hasEmpire(int $userId)`, `navigation()` and
  `pagesOff()`, `RulesetInterface` gains `navigation()` (a ruleset class that extends `ConfigRuleset` needs nothing), and
  `Hooks::applyOwned()` and `owners()` tell which module added which link. The demo puts the Round link first and adds a link to the
  ruleset guide. RULESETS.md and MODULES.md describe it. Closes #71.
- A full-width page ([#75](https://github.com/Dragonsys/realmforge/issues/75)). `.page` fills the window with side padding
  (`--page-pad`) on player and admin pages instead of a 1000-pixel column. Small panels sit side by side in a grid and every other
  section, table or form takes a row of its own, direct paragraphs and lists in a card stop at 75 characters, and a phone keeps one
  column. A page may put its sections in columns (`.columns` with `main`, `side` and `extra`, in a fixed set of proportions), which stack
  on a phone in the same order. Closes #75.
- A ruleset's own layout and style ([#100](https://github.com/Dragonsys/realmforge/issues/100)). The player pages are made of sections
  with stable keys (`empire.stores`, `war.targets`, `market.deals`, ...: 73 keys on 16 pages, `Core\Sections::KEYS`, which `SectionsTest`
  compares with the views). A view wraps each in `$ui->open()` and `$ui->close()` and prints the page with `$ui->place()`, each as
  `<section data-section="...">`. A `layout` section in the ruleset sets the page `width` (`narrow`, `normal`, `wide`, `full`: classes
  `w-*`), and per page `columns` (1 to 3), a `proportion` from a fixed set and `place` (the section keys of each column, in order). In
  `place`, `*` marks where the sections it does not name go; those stay in `main` in the engine's order, so a section a later release
  adds never goes missing. The sections are printed in their final order on the server, so there is no inline style and a phone's single
  column follows the ruleset's order. The schema refuses unknown keys, widths, pages, columns, proportions and sections, a section named
  twice and a misplaced `*`.
  A package may ship `assets/style.css`. The engine serves it at `/ruleset/assets/style.css?v=<hash of the file>` (`Core\RulesetAssets`,
  a route per file of the package's `assets/` folder, `.css` only, 404 for any other name, extension or path outside the folder), and
  the layout links it after the engine's stylesheet on player pages. Admin pages keep the engine's own width, layout and style. New
  `RulesetInterface::layout()` and `FamilyGame::layout()` (a ruleset class that extends `ConfigRuleset` needs nothing). A ruleset's own
  view of a page keeps working but is arranged by the layout only when it wraps its sections the same way. The demo ruleset is version
  1.15.0: a wide page, the empire page in two columns and a small stylesheet. RULESETS.md, CORE_SPEC.md, DEVELOPMENT.md and MODULES.md
  describe it. Closes #100.
- A ruleset's colours and player-selectable themes ([#58](https://github.com/Dragonsys/realmforge/issues/58),
  [#74](https://github.com/Dragonsys/realmforge/issues/74)). A `theme` section sets `colors` (a hex colour for any of `bg`, `panel`,
  `line`, `text`, `muted`, `accent`, `ok`, `bad`, `warn`), a `font` (`system`, `humanist`, `serif` or `mono`) and optionally a
  `stylesheet` and a `background` image from the package's `assets/`. A `themes` section offers several (key => the same settings, at
  most 12), with `default_theme`, and `theme` is what each starts from. The engine writes them as the variables of its stylesheet in a
  generated `/theme.css?t=<theme>&v=<hash>`, linked after `site.css` on player pages only. There is no inline style, so the policy is
  unchanged, and the file is the same for everyone with that theme, so it is cached for a day. A ruleset that sets nothing looks as
  before.
  With two or more themes the Preferences page shows them with a swatch each, and the choice is kept with the account (player setting
  `ui.theme`) for every device. A visitor not signed in, or a player whose theme is gone or not offered, gets the default. The admin may
  offer fewer themes and change the default (`themes.offered` and `themes.default` on the Settings page). `RulesetAssets` now serves
  `.png`, `.jpg`, `.jpeg`, `.webp` and `.gif` too (never `.svg`, which can carry script). The schema refuses a bad colour, an unknown
  colour or font, a `default_theme` that is no theme and bad file names, and a package is not offered when a file a theme names is
  missing. New `RulesetInterface::theme()` and `FamilyGame::theme()` (a ruleset class that extends `ConfigRuleset` needs nothing). The
  page's font now comes from the CSS variable `--font`, and a button's text from `--on-accent`. The demo ruleset is version 1.17.0: three
  themes, Hearth, Moonlit and Parchment. RULESETS.md, CORE_SPEC.md and DEVELOPMENT.md describe it. Closes #58, closes #74.

### Changed

- Every doc was read in full and checked against the code for this release
  ([#170](https://github.com/Dragonsys/realmforge/issues/170)): stale names, statuses and lists are fixed across the
  README, the plans, the specs and the guides, and the demo ruleset's and the chronicle module's READMEs (their hashes
  are recorded again for the same versions).
- The pages are full width ([#75](https://github.com/Dragonsys/realmforge/issues/75)): the 1000-pixel column is now the
  `normal` width a ruleset may choose, and the default is the whole window. The empire page's first cards are no
  longer a fixed grid of their own: the page's small panels share the new section grid, in the same order.
- The language key `round.menu` is now `page.round`, and `footer.privacy` is `page.privacy`; a ruleset or language file
  that set the old keys sets the new ones ([#59](https://github.com/Dragonsys/realmforge/issues/59)). The top bar and
  the footer print the same words as before.
- The footer is one small line ([#61](https://github.com/Dragonsys/realmforge/issues/61)): `RealmForge <version> |
  © <year> | Source code (CC BY-NC-SA 4.0) | Privacy`, in language keys `footer.*`. The year comes from the clock,
  "Source code" links to the repository and the licence to its deed (`Version::SOURCE_URL` and `Version::LICENCE_URL`),
  and the sentence about being free and non-commercial is gone (the licence is CC BY-NC-SA 4.0, in force since
  2026-12-10, not GPL v2 as the issue still says). The admin pages share the footer. Closes #61.
- A span of time inside a sentence on the Round page is worded in full ("in 30 days", "every 10 minutes", "6 hours
  after it fell") by the new `Lang::duration()`; the brief form ("30 d", "6 h") stays in tables and short values.

### Fixed

- The admin Settings page saves again ([#167](https://github.com/Dragonsys/realmforge/issues/167)). Four settings had
  no field on it (`turns.warn_percent`, `targets.idle_hours`, `reports.stale_minutes` and `rulesets.verify`), so every
  save sent them empty and was refused with nothing marked. The page now makes a section for every setting's prefix,
  with new Turns, War page, Reports and Rulesets sections.
- Treaty and battle sentences no longer double the treaty word or always say "a"
  ([#164](https://github.com/Dragonsys/realmforge/issues/164)). A text may say `{a_<param>}` or `{A_<param>}`
  (`Lang::article()` does the same for a view) to put "a" or "an" before a parameter's wording: battles read "with an
  Arrow storm", not "with a Arrow storm". The treaty sentences print a type's name on its own ("a Shield pact", "an
  Oath of fealty") and no longer add `{term.treaty}` after it ("a Shield pact treaty"), and the Diplomacy page's offers
  and buttons do the same. For rulesets: a treaty type's name should be the full phrase (`Peace treaty`); one that
  overrode these sentences to avoid the doubling can drop its overrides. The demo ruleset is version 1.16.0: `Peace
  treaty` and `Oath of fealty`. SonarQube's duplication check leaves out `config/rulesets.php`, the generated list
  of ruleset hashes, where each version repeats the hashes of the files it did not change.
- A resource can say `trade: false` ([#142](https://github.com/Dragonsys/realmforge/issues/142)): the world market,
  players' listings and trade deals refuse it with `not_tradable`, and the market and plans pages leave it out.
  Resources stay tradable unless they say so; a unit still needs `trade: true`, and aid is unchanged. The money
  resource cannot say `trade: false`.
- A round modifier that the ruleset's own class refuses (a class may check more than the schema, such as a table that
  names an attack type `peaceful` removes) is no longer offered or accepted when a round starts; before, the round
  started and then the game stopped loading until it ended. If a running round's modifiers are refused, the game plays
  the ruleset unmodified and logs it ([#153](https://github.com/Dragonsys/realmforge/issues/153)).
- The style sheet and script links carry the file's change time (`asset()`), so a cache in front of the site, such as
  a CDN or a browser, fetches them again after an upgrade instead of showing the new pages with the old style for hours.
  The Round page's cards are wider and split each row evenly, so long labels no longer squeeze the values.
- Unused daily turns were lost for nothing: a DailyTurns game with an auto action now plays the turns an empire would
  lose first, one tick each as the calendar does, and tells the player ("N of your unused turns were played for you").
  It plays the turns over `max_turns` when they accrue and, with a clock, the ones over the cap at the refill or, when
  nothing is kept, all that were left ([#141](https://github.com/Dragonsys/realmforge/issues/141)).
- A server whose code is newer than its database no longer fails every page with a 500
  ([#148](https://github.com/Dragonsys/realmforge/issues/148)). While migrations are waiting, the game is not started
  and no task runs: players see a "being updated" page (503 with `Retry-After`), the API answers 503 `updating`, and
  `/webcron.php` answers 503. The admin sign-in and dashboard still work, so the admin can apply the migrations
  (`Migrator::hasPending()`, one query per request).
- The taxes entry of a turn's report names the resource the tax is paid in, so a ruleset's `event.taxes` text that
  names `{resource}` is filled in ([#140](https://github.com/Dragonsys/realmforge/issues/140)).
- The `daily_prize` news carries the winning empire's name as well as the rank, so its text may name the empire
  ([#143](https://github.com/Dragonsys/realmforge/issues/143)).

## [0.3.1] - 2026-12-14

Every doc read in full against the code, about 120 fixes, and one API fix.

### Fixed

- The API's `turns_reminder` action takes `on` as a JSON number too (`1` or `0`), as the API's rule for numbers
  says; it took only the string `"1"` (#129).

### Changed

- Every doc was read in full against the code after the 0.3.0 release, and about 120 stale or wrong statements were
  fixed: API, CORE_SPEC, RULESETS, INSTALL, MODULES, DEVELOPMENT, the plans, the clean-room notes and the demo and
  chronicle READMEs (#129). The release steps in DEVELOPMENT now start with that full review.
- The demo ruleset is version 1.6.1 and runs on engines `^0.3 || ^0.4`, so it also loads on the coming 0.4 engine.

## [0.3.0] - 2026-12-14

Economy, diplomacy and management, from the add-ons' list ([ENGINE_PLAN.md](ENGINE_PLAN.md)). This release adds net worth and ranking
columns, workers and the building queue, upkeep debt, round pools, a shared tax and a bank, raider camps, uneven treaties and tribute,
trade carried by units, protection rules, turn costs for managing an empire, and daily titles and points. Player pages now warn before
turns overflow, show how old reports are, filter targets, never run a form twice, and show what an empire can afford and the bonuses in
force. Round pools, the bank and daily titles are the first shared features, written once for every family.

### Added

- [ENGINE_PLAN.md](ENGINE_PLAN.md) designs 0.3.0 in eight parts
  ([#87](https://github.com/Dragonsys/realmforge/issues/87)): net worth and ranking columns; workers and the building
  queue; upkeep debt, round pools, shared tax and bank pieces; raiders; uneven treaties; trade, protection and
  management costs; daily titles; and player-page improvements. It also places the engine's other new issues in 0.4.0
  or later.
- [REALMFORGE_PLAN.md](REALMFORGE_PLAN.md#shared-features) designs shared features
  ([#93](https://github.com/Dragonsys/realmforge/issues/93)): a layer between the core and the families, written once
  against family-neutral contracts and allowed per family in `config/features.php`. Round pools, the bank pieces and
  daily titles in 0.3.0 are built this way; SAGA_PLAN and TRADERS_PLAN say how those families join in.
- Net worth and ranking columns, 0.3.0 part 1 ([#89](https://github.com/Dragonsys/realmforge/issues/89)):
  - A ruleset hook `networth()`, worked out with the score whenever an empire is saved. `ConfigRuleset` reads it from
    an optional `networth` section of weights per acre, land type, person, resource, unit, building and worker.
  - A ruleset hook `rankingColumns()`, read by `ConfigRuleset` from an optional `ranking_columns` section, labelled by
    lang `ranking.<key>` and saved with the empire.
  - The rankings show net worth (once above 0) and the columns, and sort by any of them, score, land or population
    (`/rankings?sort=`, and `?sort=` on `GET /api/v1/rankings`). The empire page and `GET /api/v1/me` show them too.
  - `World` has `totalNetworth` and `averageNetworth()`; ruleset `daily()` gets each empire's `networth`.
  - An op effect `reveal` with `reveals: networth` tells a rival's score and net worth; an empire report includes
    net worth.
  - Past rounds' final standings keep each empire's net worth.
  - Migration `empire/0011_networth.sql`: columns `empires.networth` and `empires.ranking_columns`.
- Workers and the building queue, 0.3.0 part 2 ([#91](https://github.com/Dragonsys/realmforge/issues/91)):
  - Hiring and firing: `EmpireService::hire()` and `fire()`, a Workers section on the empire page, and the API
    actions `hire` and `fire`. A hire takes only people not working yet, and workers are cut in proportion when the
    population falls. `jobs.<key>.start` gives a new empire its workers.
  - Skill: `jobs.<key>.skill` (`start`, `max`, `first_start`, `rise`), one average per job and empire, rising each
    daily run; a job's output is times skill / max. A ruleset hook `onHire()` sets a new hire's skill.
  - The building queue: `buildings.<key>.build_turns` and `construction.slots`. Buildings under way move on with each
    tick, show on the empire page and in `GET /api/v1/me` (`construction`), and can be cancelled for their cost back
    (API `cancel_build`).
  - Building acres: `buildings.<key>.acres` and `land` take free land; buildings go when the land under them is lost,
    and attacks that take land take only free acres.
  - Demolishing: `EmpireService::demolish()`, a button on the empire page and the API action `demolish`, paying back
    `buildings.<key>.refund` or `construction.refund` of the cost.
  - A ruleset hook `construction()`; an engine class `Limits` for free land and fitting workers and buildings.
  - Migration `empire/0012_workers_queue.sql`: `empire_workers.skill` and `empires.construction`.
- The shared-feature frame and round pools, 0.3.0 part 3 batch 1 ([#96](https://github.com/Dragonsys/realmforge/issues/96)):
  - `src/Shared`: the `Feature` interface, the contracts `Owner`, `Purse` and `Wallet`, and `Features`, which reads
    `config/features.php` (feature => class and allowed families), refuses a ruleset section for a feature its family
    may not use, and refuses to start a family without the adapters a switched-on feature needs.
  - The empire family's adapter `Engine\Adapters\EmpirePurse`, and a ruleset hook `feature()` for a feature's section.
  - The Migrator applies `database/migrations/shared/` after `core/`, for every family.
  - Round pools, the first shared feature: a `pools` section of named stores per round (`resource`, `start`,
    `collects` shares of `upkeep` and `actions`), `PoolsService`, and `TickReport::pool()` and `ActionResult::pool()`
    to pay in or out in the same transaction. `daily_prize.pool` pays the prize's resource out of a pool. Pools show
    on the empire page, in `GET /api/v1/me` (`pools`) and in `World`, and go with the round.
  - Migration `shared/0001_pools.sql`: table `round_pools`.
- Upkeep debt and the shared tax, 0.3.0 part 3 batch 2 ([#96](https://github.com/Dragonsys/realmforge/issues/96)):
  - An optional `upkeep` section: `due_share` of each turn's upkeep must be paid and the rest becomes debt per resource,
    with daily `interest`. A Debt section on the empire page, `EmpireService::payDebt()` and `setAutoPay()`, the API
    actions `pay_debt` and `auto_pay`, and `debt` and `auto_pay_debt` in `GET /api/v1/me`. Ruleset hook `debtRules()`.
  - An optional `shared_tax` section on a round pool: a share of income (or of upkeep) paid in each turn, a rate that
    drifts within bounds each day, and a daily payout weighted by the ruleset hook `sharedTaxShare()`. Ruleset hook
    `sharedTax()`; `World::$sharedTaxRate`; `shared_tax_rate` in `GET /api/v1/me`.
  - Migration `empire/0013_debt_shared_tax.sql`: table `empire_debt`, column `empires.debt_auto_pay` and table
    `round_shared_tax`.
- The bank, 0.3.0 part 3 batch 3 ([#96](https://github.com/Dragonsys/realmforge/issues/96)), a shared feature:
  - An optional `bank` section with `accounts` (`deposit` and `withdraw` between two resources, at a rate, less a fee),
    `interest` (paid every so many hours by the bank's own timed task `bank_interest`, with a cap) and `holdings`
    (`invest` for a term at a rate that may float with a pool, and `cash_in`).
  - `BankService` works through `Purse`, which now also lists a round's owners holding a resource. A Bank page and tab
    (`/empire/bank`, showing the view `shared/bank/panel`), the API actions `deposit`, `withdraw`, `invest` and `cash_in`, and
    `bank` in `GET /api/v1/me`.
  - A resource flag `safe: true` keeps it from attacks that take resources and from ops that steal.
  - Migration `shared/0002_bank.sql`: tables `bank_holdings` and `bank_interest_runs`.
  - `bank` joins the ruleset keys a ruleset may not take (`Rulesets::RESERVED`), since the bank's tables start with it.
- Raider camps, 0.3.0 part 4 batch 1 ([#101](https://github.com/Dragonsys/realmforge/issues/101)):
  - An optional `raiders` section of camps with units, loot and land, made with each round, and refilled every so many
    hours up to a cap by the timed task `raiders`.
  - Attack types with `target: raiders` raid a camp (API action `raid`): fought at once with the camp as the defender,
    taking a share of its loot and land, and counting towards `max_attacks`. Ops with `target: raiders` scout one (API
    action `scout`). `RaiderService`; ruleset hook `raiders()`; `CombatService::checkCaps()`; `OpService::scoutCamp()`.
  - A Raider camps section on the War page with each camp's last known strength and the raid and scout forms;
    `raiders` in `GET /api/v1/me`.
  - Migration `empire/0014_raiders.sql`: tables `raider_camps`, `raider_battles` and `raider_intel`. `raider` joins the
    reserved ruleset keys.
- Raider camps strike, 0.3.0 part 4 batch 2 ([#101](https://github.com/Dragonsys/realmforge/issues/101)): a camp's
  optional `strike` lets it attack an empire in the daily run, at random or back at its last raider (`grudge`), taking
  a share of its resources and land, keeping some (`keep`) and growing (`grow`). News `camp_strike` for the round, and
  `camp_struck` or `camp_held` for the empire, which are also notices.
- Uneven treaties, 0.3.0 part 5 batch 1 ([#104](https://github.com/Dragonsys/realmforge/issues/104)):
  - A treaty type's `proposer` and `acceptor` give each side its own `modifiers`, `defend` and `covert`; a partner
    lends by its own side's terms.
  - A side's `tribute` pays a share of its income each tick to the other side, collected at the partner's next turn or
    action. The Diplomacy page shows each side and the tribute paid and received.
  - `treaty_groups` and a type's `group`: one limit covers several types (error `treaty_group_limit`).
  - The `treatyModifiers()` hook, and `TickContext::$partners` (type, role, land, score, net worth, hours held).
  - Migration `empire/0015_treaty_tribute.sql`: tables `tribute_due` and `treaty_tribute`. `treaty` and `tribute` join
    the reserved ruleset keys.
- Treaty shares, precedence and lending by unit, 0.3.0 part 5 batch 2
  ([#104](https://github.com/Dragonsys/realmforge/issues/104)):
  - A ruleset action's `kind`, and a treaty's (or side's) `shares`: a share of what the partner gains from an action of
    that kind, delivered at the next turn or action (news `treaty_share`).
  - `requires`: a type offered only while another is in force between the two, which it replaces when signed (error
    `treaty_requires`).
  - `blocks_defend`: a partner lends no help, in battle or against ops, against the other side of such a treaty.
  - `defend` may be military unit => share, and a unit with `lends: false` is never lent.
  - The Diplomacy page offers the upgrade on the row of a treaty that another type `requires`, and keeps that partner
    in the offer form.
- Custom treaties, trade between partners and one sworn enemy, 0.3.0 part 5 batch 3
  ([#104](https://github.com/Dragonsys/realmforge/issues/104)):
  - A treaty type's `custom` bounds: the proposer sets `defend`, `covert`, `tribute` and `binding_hours` within them
    (error `bad_terms`); the Diplomacy page has a form for each such type and shows a treaty's terms. Migration
    `empire/0016_treaty_terms.sql` adds `treaties.terms`.
  - `trade.requires_treaty` (error `deal_needs_treaty`) and `trade.transport` (error `no_transport`).
  - `diplomacy.max_wars` (error `war_limit`), and a ruleset action's `requires: war` (errors `needs_war`, `no_enemy`).
- Units in trade, wider protection and the transfer hook, 0.3.0 part 6 batch 1
  ([#110](https://github.com/Dragonsys/realmforge/issues/110)):
  - A unit with `trade: true` goes in trade deals and player listings, and the Market page offers it.
  - `protection.blocks`: attack, ops, trade, aid and market (default attack and ops). Errors `protected_trade`,
    `protected_aid`, `protected_market`, `partner_protected_trade` and `partner_protected_aid`.
  - The `onTransfer($goods, $from, $to, $kind)` ruleset hook for trade deals and aid.
- The land market window and the optional extras, 0.3.0 part 6 batch 2
  ([#110](https://github.com/Dragonsys/realmforge/issues/110)):
  - `land.market.window_minutes`: the land allowance starts again with each window instead of each turn (error
    `market_limit_window`).
  - `trade.withdraw: false`: a listing can't be taken down (error `listing_fixed`).
  - `military.market`: unit => how many the round may train a day (error `unit_supply`); the empire page shows what
    is left. Migration `empire/0017_military_market.sql` adds the table `military_market`, and `military` joins the
    reserved ruleset keys.
- Management that costs turns or days, 0.3.0 part 6 batch 3
  ([#110](https://github.com/Dragonsys/realmforge/issues/110)):
  - `management`: the turns a build order, a training order, a trade step (offering or accepting a deal, listing or
    buying a listing) and a treaty step (proposing or accepting) cost; 0 by default. Aid keeps `diplomacy.aid_turns`.
  - In WorldCalendar a build, training, deal or treaty that costs turns is planned on the Plans page instead (error
    `plan_it`): plan kinds `build:<building>` and `train:<unit>` with a count, `deal` with a target and goods, and
    `treaty:<type>` with a target and terms, done at the end of their last slot. Steps that can't be planned
    (accepting, listings) cost nothing there. The API's `plan` takes `count`, `gives`, `wants` and `terms`.
  - Actions, attack types and ops may take `days`: the plan fills that many slots in a row, running on into the next
    day, and is done in its last one; the slots before it tick with no action. Cancelling any slot of a plan removes
    all of it, and a new plan replaces any plan in its way.
  - Migration `empire/0018_plan_spans.sql` adds `empire_plans.main_day` and `main_slot`, and lengthens `action_key`.
- Daily titles, 0.3.0 part 7 batch 1 ([#116](https://github.com/Dragonsys/realmforge/issues/116)), a shared feature:
  - `daily_titles`: each title's `category` (score, land, population, net worth or a ranking column), `min`, `points`
    a day and `modifiers` for the holder. Once a UTC day each goes to its category's leader, or to nobody; its
    modifiers move with it, and the holder's days and points add up. News `title_won` and `title_vacant`.
  - Contracts `Ranked` and `Boons` in `src/Shared/Contracts`, with the empire adapters `EmpireRanked` and
    `EmpireBoons`; `FamilyGame::titles()`.
  - The front page and the rankings show the titles of the day; ranking rows carry `titles` and `title_points`, and
    `GET /api/v1/me` has `titles`. Migration `shared/0003_daily_titles.sql` adds `title_holders`, `title_tally` and
    `title_runs`, and `title` joins the reserved ruleset keys.
- The Hall of Fame and rounds ranked by points, 0.3.0 part 7 batch 2
  ([#116](https://github.com/Dragonsys/realmforge/issues/116)):
  - The Hall of Fame keeps each title's longest holders with their days held, and final standings keep every
    empire's title points.
  - `rounds.rank_by: points` (site settings) ranks a round by title points: its final standings, the Hall of Fame's
    top empires and the rankings by default. Rankings sort by `points` too; an empty sort means the round's own.
  - `rounds.hide_points` keeps title days and points hidden until the round ends; who holds each title still shows.
- The turns warning, report ages and target filters, 0.3.0 part 8 batch 1
  ([#119](https://github.com/Dragonsys/realmforge/issues/119); [#76](https://github.com/Dragonsys/realmforge/issues/76),
  [#77](https://github.com/Dragonsys/realmforge/issues/77), [#86](https://github.com/Dragonsys/realmforge/issues/86)):
  - From `turns.warn_percent` of the cap (90%), a note under every page's header and on the empire page says the
    stored turns are nearly full and when they will be; at the cap it says new turns are being lost. A player may
    switch on an inbox reminder (`turns_reminder`), sent once each time their turns pass the mark. The API state gives
    `turns_cap` and `turns_reminder`. Only for turn models that bank turns.
  - Reports about other empires show their age ("14 min ago"), and past `reports.stale_minutes` (6 hours) are greyed
    out: the report after an action, the raider camps' last sightings, and a new list of the empire's latest battle
    and op reports on the War page. The API state gives the `reports` with the time each was made.
  - The War page lists the other empires with filters (hide empires in protection, out of attack range, allies and
    treaty partners, and those idle for `targets.idle_hours`) and a sort (rank, score or land). The attack and op
    choices follow them, each player's filters are kept (`target_filters`), and `GET /api/v1/targets` takes the same.
  - Core: `player_settings` and `Core\PlayerSettings`; `FamilyGame::notes()` and `FamilyGame::apiLists()`;
    `Lang::span()` and `Lang::ago()`. Migrations core/0008 and empire/0019.
- One-time tokens, 0.3.0 part 8 batch 2 ([#119](https://github.com/Dragonsys/realmforge/issues/119);
  [#78](https://github.com/Dragonsys/realmforge/issues/78)):
  - Every form carries a one-time token with its anti-forgery field, and a form sent twice (a double click, a reload
    of a POST) runs once: the repeat goes to the page the first one led to, with its message, report and outcome, and
    says it was already done. One check before every POST handler covers the game's, the rulesets' and the modules'
    forms and the admin panel (`Core\OnceForms`).
  - API actions take an `Idempotency-Key` header: a repeat with the same key gets the first answer again
    (`Idempotent-Replayed: true`), 409 `in_progress` while the first runs, and `key_reused` for another action. Keys are
    kept for a day per API token (`Core\ApiIdempotency`, migration core/0009).
- What you can afford and bonuses in force, 0.3.0 part 8 batch 3 ([#119](https://github.com/Dragonsys/realmforge/issues/119);
  [#79](https://github.com/Dragonsys/realmforge/issues/79), [#80](https://github.com/Dragonsys/realmforge/issues/80)):
  - The empire and market pages show prices with every modifier applied, an "up to" button beside each amount that
    fills in the most the empire can buy now (its resources and the action's own limits), and what it lacks for one
    when it can't ("120 Gold short"). The API state gives the same figures (`afford`; `Engine\Afford`).
  - A "Bonuses in force" panel on the empire page: the total of each modifier and where each part comes from (race,
    buildings, chosen settings, treaties and timed effects with the time left); effects other empires put on the
    empire are listed apart. The API state gives the same (`modifiers`; `Engine\Bonuses`,
    `RulesetInterface::modifierSources()`, `EmpireStore::effectSources()`). A ruleset class that adds modifiers of its own
    lists each rule as kind `rule`, named by lang `rule.<key>` ([#123](https://github.com/Dragonsys/realmforge/issues/123)).
  - The site's first script (`public/assets/js/site.js`) fills in a field from a button.

### Changed

- The Traders plan credits `starlane` to Trade Wars 2002, by way of BlackNova Traders Enhanced Edition (bnt-enhanced).
- The Saga and Traders plans name each ruleset after its own game: `wyrmhaven`, `cafeteria`, `deckrunner`,
  `halvenreach`, `clanhold` and `durunghin` (Saga), and `starlane` (Traders), as the base packages in rf-modules are.
- The demo ruleset is version 1.6.0 and needs engine `^0.3` (version 1.5.1 ran on engines `^0.2 || ^0.3`). It adds net worth, ranking
  columns for muster and gold, and an appraisal op ([#89](https://github.com/Dragonsys/realmforge/issues/89)). It has skilled miners to
  hire, houses and farms that take land, temples and muster halls that take turns, and pulling buildings down
  ([#91](https://github.com/Dragonsys/realmforge/issues/91)), along with a temple fund that pays the daily prize, upkeep debt, a shared
  tax and a bank ([#96](https://github.com/Dragonsys/realmforge/issues/96)). A raider camp can be tracked and raided, and it strikes back
  ([#101](https://github.com/Dragonsys/realmforge/issues/101)). For diplomacy there is fealty, a treaty that trades tribute for a shield
  and shares a limit with pacts, and a league that grows out of peace, shares the forage and keeps archers at home. Also new are a
  charter on the proposer's terms, trade carried by soldiers between treaty partners, at most two wars and pillage against an enemy
  ([#104](https://github.com/Dragonsys/realmforge/issues/104)). Players can buy spies, protection also stops aid, mages arrive in a daily
  supply, and building and treaties take a turn ([#110](https://github.com/Dragonsys/realmforge/issues/110)). Three daily titles round it
  out ([#116](https://github.com/Dragonsys/realmforge/issues/116)).
- `RulesetInterface` gains, all implemented by `ConfigRuleset` so a class that extends it needs no other change:
  `networth()` and `rankingColumns()` (part 1); `construction()` and `onHire()` (part 2); `feature()`, `debtRules()`,
  `sharedTax()` and `sharedTaxShare()` (part 3); `raiders()` (part 4); `treatyGroups()`, `treatyModifiers()` and
  `onTransfer()` (part 5); `protection()` and `management()` (part 6); and `modifierSources()` (part 8).
- `FamilyGame` gains `titles()`, `notes()` and `apiLists()`, and `rankings()` takes an optional sort.
- `Csrf::field()` prints a one-time token next to the anti-forgery one, so a form sent twice runs once.
- `EmpireState` gains `skills`, `queue`, `debt` and `autoPayDebt`; `EmpireStore::effects()` folds the new
  `effectSources()`.

### Upgrading from 0.2.0

Copy the files over and apply the new migrations in Admin: `core/0008` and `core/0009` (player settings and API
idempotency keys), `empire/0011` to `empire/0019` (net worth, workers and the queue, debt and the shared tax,
raiders, treaty tribute and terms, the military market, plan spans, the turns warning) and `shared/0001` to
`shared/0003` (round pools, the bank, daily titles). The shared features are allowed for the empire family in
`config/features.php` and switched on by a ruleset's own sections. A ruleset class that extends `ConfigRuleset` needs
no change; one that adds modifiers in its own `modifier()` or `bonus()` should list them in `modifierSources()` as
`rule` sources, so the bonuses panel shows them. Rulesets for 0.2 that need none of the new features can name both
engines (`"engine": "^0.2 || ^0.3"`).

## [0.2.0] - 2026-12-12

These are the hooks every empire ruleset needs, from the add-ons' list ([ENGINE_PLAN.md](ENGINE_PLAN.md)). They cover randomness,
meters and bonuses, the ruleset's own actions, pages and nightly run, battle detail and new kinds of attack, ops with spell books and
tiers, and empire settings and changing land.

### Added

- A ruleset's manifest may name several engine ranges joined by `||`, such as `"engine": "^0.1 || ^0.2"`
  ([#48](https://github.com/Dragonsys/realmforge/issues/48)): the package runs on an engine any of them takes, so a
  package tested on a new engine version needs no new release. Up to 8 ranges.
- [ENGINE_PLAN.md](ENGINE_PLAN.md) plans the engine releases after 0.1.0 from the add-ons' list of what the empire
  rulesets need ([#50](https://github.com/Dragonsys/realmforge/issues/50)): 0.2.0 the hooks every ruleset needs, 0.3.0
  economy, diplomacy and management, 0.4.0 pace, round shapes and module reach.
- Engine 0.2.0 part 1, randomness, output hooks, meters and modifiers
  ([#52](https://github.com/Dragonsys/realmforge/issues/52)):
  - `TickContext::$random` hands the engine's dice to a ruleset's tick; tests pass a fixed source.
  - A `landOutput()` hook: what one acre of a land type makes this tick, so a class can change land output without
    copying the production loop.
  - Meters (`meters`): figures such as support or morale between a lowest and a highest value, with a drift and
    changes in hungry or unpaid ticks, stored per empire (new table `empire_meters`; the `+turns` bonus is kept in `empires.turn_bonus`), shown on the empire page and in
    the API. `unrest.meter` with `thresholds` lets a meter set the unrest level.
  - Focus actions may cost resources (`cost`), change meters (`meters`) and set timed effects (`effects`). In
    WorldCalendar a planned action the empire can't pay for is auto-played instead.
  - Bonuses: a modifier named `+<key>` adds rather than multiplies, read with the new `bonus()`. The engine reads
    `+attacks` (on `combat.max_attacks`), `+ops` (on the new `op_limits` daily cap across all ops, with exempt ops)
    and `+turns` (extra turns handed out by the daily run).
  - New modifiers `wage`, `decay.<resource>` and `price.<resource>`.
  - `population` and `unrest` may be left out: the tick skips tax, food, growth and unrest, and the empire page hides
    them.
  - Units may be `buyable: false` and have a `max`; `military.buy: false` turns training off. Land types with
    `release: true` may be given up for nothing (`release_land` in the API, a form on the empire page).
- Engine 0.2.0 part 2: ruleset actions, pages, and the daily and nightly runs
  ([#54](https://github.com/Dragonsys/realmforge/issues/54)):
  - A ruleset's own actions (`ruleset_actions`, run by `perform()`): a target empire, an item and an amount; turns
    fixed or a range rolled with the dice; a cost; whether they may be used under protection. The engine checks and
    pays for them and locks both empires in one transaction. `ActionResult` carries both new states, notices for
    each side (named or not, by mail or not), public news and timed effects. Simple ones need no class (`gives`,
    `meters`, `effects`). They are offered on a new Actions page and in the API (`act`).
  - Queued actions wait until the nightly run or for a number of minutes (new table `empire_queued_actions`, the
    timed task `actions`), and are checked again when they are performed.
  - Round-wide numbers: `World` on `TickContext` and `ActionContext`, with the number of empires and totals per land
    type, unit, job and resource.
  - A nightly run (`nightly.hour`, the timed task `nightly`): each empire resolves its actions queued for the night
    and runs `nightly()`. What it reports is kept (new table `empire_reports`, column `empires.nightly_at`) and shown
    once, under "Since your last visit".
  - A ruleset class may implement `RulesetPages` for pages under `/r/<key>/` and timed tasks named `<key>_<name>`.
- Engine 0.2.0 part 3: battles and attack types ([#56](https://github.com/Dragonsys/realmforge/issues/56)):
  - New battle hooks: `defencePower()` (with the units fighting), `battleMorale()`, `extraDefenders()` and
    `settleExtraDefenders()` (a draft), and `fight()`, which can replace the battle. The engine checks the shape of
    what `fight()` returns.
  - Modifiers `attack.<unit>`, `defence.<unit>` and `against.<attack type>`; a building with `per_building` counts
    each one owned.
  - Unit settings for battle: `loss_weight` and `hits` (units only some foes can hurt), `escort` (one escort unit per
    so many sent) and `first_strike` rounds.
  - `combat.fronts` (battles between groups of units, won on `most` or `all` fronts) and `retreat` (fight until a
    side has lost a share), on `combat` or an attack type.
  - Attack-type options: `battle: false` (no units and no battle; `battleOutcome()` gets a dice `roll`), `cost`,
    `consumes`, `daily`, `allies: false`, `counts: false` and `in_protection: true`.
  - `combat.leave_protection`: an empire may give up its protection early (a button on the empire page, the API
    action `leave_protection`, new column `empires.protection_ended_at`).
- Engine 0.2.0 part 4: ops ([#62](https://github.com/Dragonsys/realmforge/issues/62)):
  - New hooks: `opChance()` (the chance an op works and that a failed caster is named), `opOutcome()` (runs after
    every op, like `battleOutcome()`) and `mayCast()`.
  - New effects: steal or destroy population and workers, `grant`, `dispel`, `meter`, `unrest`, and reveal
    `treaties`.
  - An op may cost population, its agent may be a job, and it may have `delay_minutes`, `daily_per_target` and
    `in_protection`. The war page and the API action `op_chance` show the chance in eight bands.
  - Op groups (spell books): `group` on an op, `op_groups` with `+books`, learned for good on the war page or with
    the API action `learn_group`. Op tiers: `tier` on an op against the empire's op tier.
  - Modifiers `covert_defence`, `magic_defence`, `exposure`, `covert.<group>` and `magic.<group>`.
  - Migration `empire/0009_ops.sql`: table `empire_op_groups`, columns `empires.op_tier` and
    `empire_effects.hostile`.
- Engine 0.2.0 part 5: empire settings and changing land ([#64](https://github.com/Dragonsys/realmforge/issues/64)):
  - `empire_settings`: shares, rates and one-time choices a player sets on the empire page or with the API action
    `set_setting`; a `mix` on a land type, building or job splits its output by a shares setting; a choice's options
    carry modifiers. Hooks `setting()` and `validateSetting()`.
  - A ruleset action may `convert` land from one type to another (waste cleaned up, say).
  - An attack type with `captured: unsettled` sends captured land to a store of unsettled acres, which the player
    settles on the empire page or with the API action `settle`; `settle: false` keeps a land type out of it.
  - Migration `empire/0010_settings_land.sql`: table `empire_settings` and column `empires.unsettled_land`.

### Changed

- The demo ruleset is version 1.5.0 and needs engine `^0.2` (version 1.0.1 ran on engines `^0.1 || ^0.2`). Through versions 1.1.0 to
  1.5.0 it gained a meter (good cheer), a feast, bonuses, the wage and decay modifiers, a cap on mages, hills that may be released, a
  daily cap on ops, alms and envoys (ruleset actions, one at the nightly run), watchtowers, fire arrows, leaving protection early, two
  books of spells with rumours, a reckoning, a cleansing and a delayed gloom, the muster halls' drill, a calling, marsh to drain and
  marches whose land arrives unsettled.
- Breaking for ruleset classes: `RulesetInterface::dailyReset($scores)` is replaced by `daily(World $world, array
  $empires, Random $random)`, which sees every empire's state (#54). A class that overrode `dailyReset()` renames it
  to `daily()` and reads each score from `$empires[$id]['score']`.
- `RulesetInterface` gains, all implemented by `ConfigRuleset` so a class that extends it needs no other change:
  - `landOutput()`, `bonus()`, `meters()`, `opLimits()` and `military()` (part 1);
  - `rulesetActions()`, `perform()`, `nightlyHour()` and `nightly()` (part 2);
  - `defencePower()`, `battleMorale()`, `fight()`, `extraDefenders()` and `settleExtraDefenders()` (part 3);
  - `opGroups()`, `opChance()`, `opOutcome()` and `mayCast()` (part 4);
  - `empireSettings()`, `setting()` and `validateSetting()` (part 5).
- `EmpireState` gains `meters`, `opGroups`, `opTier`, `settings` and `unsettled`; `TickContext` gains `random`,
  `world` and `nightly`. `population()` and `unrestLevels()` may be empty, and the tick has a ninth step,
  `moveMeters()`, between decay and unrest.
- An ordinary battle and an ordinary op come out exactly as before for the same dice.
- The daily task runs each change in its own transaction.

### Upgrading from 0.1.0

Apply the new migrations in Admin: `empire/0006` to `empire/0010` (meters, ruleset actions and reports, leaving
protection, op groups and tiers, empire settings and unsettled land). A ruleset class that overrides `dailyReset()`
renames it to `daily()`, as above; nothing else in a class needs to change.

## [0.1.0] - 2026-12-11

The first engine release: the core, the empire family with all three turn models, a web page and an API action for
every feature, the admin panel, modules, rulesets as add-on packages, the `demo` ruleset and the `chronicle` module.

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
  RealmForge and the `barren` ruleset.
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
  - [docs/DEVELOPMENT.md](DEVELOPMENT.md#writing-a-ruleset) explains how to write a ruleset (now
    [docs/RULESETS.md](RULESETS.md)).
- Phase 4, the engine core ([#7](https://github.com/Dragonsys/realmforge/issues/7)):
  - Player accounts: sign-up, sign-in by name or email, and sign-out. Passwords are bcrypt; sign-in and sign-up are
    rate-limited per address, and a sign-in gives the session a new id.
  - Rounds: the admin panel starts a round with a name and a length. At most one round is active.
  - Empires: one per player per round. Founding one asks for the ruleset's choices (the race, for example). An
    empire's state is stored in `empires` plus one row per item owned. Every change runs in one transaction with the
    empire's row locked, so a refused or failed action leaves no trace.
  - Daily turns: a timed task hands out turns at the ruleset's pace up to its cap, in one UPDATE. Spending turns runs
    one tick per turn with the chosen focus action, and the turn report adds up what happened.
  - Land: exploring through a focus action, and a shared land market, set by a new optional `land.market` section in
    the ruleset. The market is stocked at round start and refilled each hour. Land gets dearer as an empire grows,
    purchases are capped per turn, and a protected newcomer can always buy a few starter acres.
  - Building, with each building's prerequisites, exclusions, race limits and maximums; training units, and
    releasing them for part of their cost; the tax rate.
  - Protection for new empires, counted the way their turn model counts time.
  - News: a public feed, and each empire's own news.
  - Pages: the front page with the round and the top empires, the rankings, the news, sign-up, sign-in and the
    empire page.
  - All player-facing text comes from `lang/engine/en.php`, which a ruleset's `lang/<key>/en.php` can override.
  - A test server can run the made-up `test` ruleset (`game.ruleset = 'test'`); the installer never offers it.
  - The ruleset contract gains `population()`, `landMarket()`, `resourceWithRole()`, `modifier()`, `cannotBuild()`
    and `mayTrain()`, so the engine asks the ruleset instead of reading its config.
  - Tests: the engine services against a real database, and a solo game played end to end over HTTP.
- An optional fifth ruleset, `corner` (Corner Kings), with only its identity so far
  ([#9](https://github.com/Dragonsys/realmforge/issues/9)). It remakes the 1990 door game PimpWars as rival
  street-food vendors in one city: the mechanics carry over, and all names and wording are new. The plan describes
  it, with the prices, daily clock and attack rules found by playing the original.
- The plan now builds the engine first: an engine contract and a `test` ruleset, then the engine core, the three
  turn models, combat and covert ops, diplomacy and markets, rounds and admin, and only then the four rulesets. From
  reading the original games' manuals: treaties replace Promisance's clans, a shared land market joins exploring in
  the engine, each ruleset sets its own pace, and the `solar` and `arcadia` turn models are marked as new designs.
- Plans for the clean-room rewrite and the engine families ([#13](https://github.com/Dragonsys/realmforge/issues/13)):
  [docs/CLEAN_ROOM.md](CLEAN_ROOM.md) (only the originals' concepts are used; the target license is CC BY-NC-SA 4.0
  or later), [docs/SAGA_PLAN.md](SAGA_PLAN.md) (character RPGs) and [docs/TRADERS_PLAN.md](TRADERS_PLAN.md) (space
  trading). The main plan gains the game families, phase 4b (core separation), phase 4c (clean-room audit and
  relicense), the module system and the optional `seventh` ruleset (Seventh Day).
- Phase 4b, core separation ([#15](https://github.com/Dragonsys/realmforge/issues/15)): the core now serves any engine
  family and names none of them. A `GameFamily` registry (`config/families.php`, `empire` for now) builds the server's
  game; each ruleset names its `family`. Accounts (`Players`), rounds, news, `Clock` and `GameError` moved into the
  core; a round's family set-up (the land market) runs through `RoundHooks`. Migrations are split into `core/`,
  `empire/` and the ruleset's own folder. Rulesets without land, units or buildings now load and play, for `corner` and
  `seventh` (tested with a new `bare` test ruleset), and a test fails if `src/Core` references the empire code.
- Phase 4c, the clean-room audit ([#17](https://github.com/Dragonsys/realmforge/issues/17)): [CORE_SPEC.md](CORE_SPEC.md)
  describes the router, session, database, scheduler, rate limiter, installer and admin sign-in in prose, and each was
  rewritten from it; [CLEAN_ROOM_AUDIT.md](CLEAN_ROOM_AUDIT.md) records the review of every file. Behaviour is
  unchanged.
- Phase 5, the other turn models ([#20](https://github.com/Dragonsys/realmforge/issues/20)):
  - **ContinuousWithActions:** an `economy` task ticks each due empire every `tick_minutes`, in batches with one
    transaction per empire, scaling the ruleset's per-turn numbers by `tick_minutes / turn_minutes`; missed ticks are
    caught up. Action turns accrue like daily turns.
  - **WorldCalendar:** a shared in-game day counted from the round's start. A `world_day` task applies each finished
    day to each empire: its planned actions, or the ruleset's `autoplay` choice. Players plan up to `queue_days`
    ahead; a plan for a day already applied moves to the next open day.
  - **Orders that travel** (the ruleset's `orders`): units leave home now and the order takes effect when it arrives;
    an `orders` task resolves them. The first effect is `explore`; attacks come in phase 6.
  - The scheduler can run a task outside its clock's transaction, for work in batches.
  - New pace keys `turn_minutes` and `start_action_turns`; new `empires` columns `ticked_at` and `world_day`; new
    tables `empire_plans` and `empire_orders`.
- Phase 6, combat, covert ops and magic ([#22](https://github.com/Dragonsys/realmforge/issues/22)):
  - **Battles** of several rounds: each side's power from its units' attack or defence, the ruleset's unit matrix
    (`vs`), modifiers, morale from the unrest level and bounded dice; losses each round from the other side's power;
    on a win the attack type takes its share of land, people, resources or buildings.
  - **Attacks** are fought at once, or travel (`travel_minutes`) with their units away until an `attacks` task fights
    them. Protection, a score range, daily caps per attacker and per target, and smaller gains on repeats come from
    the new `combat` section. In WorldCalendar an attack is a day's planned action.
  - **Covert ops and spells** from the ruleset's `ops`: success from agents per acre on each side and dice against
    the difficulty; failures lose agents and may name the caster; daily caps and rising repeat costs. Effects:
    reveal, steal, destroy and timed modifiers (`empire_effects`).
  - New tables `attacks`, `spy_ops` and `empire_effects`; a core random source for the dice.
- Phase 7 part 1, diplomacy, alliances and messages ([#24](https://github.com/Dragonsys/realmforge/issues/24)):
  - **Treaties** of the ruleset's types: proposed, accepted, declined, withdrawn, and ended once no longer binding.
    Types set a limit, binding hours, peace, modifiers for both, a share of the partner's army that helps defend, a
    share of its agents that counts against hostile ops, and whether aid may be sent. Signing and breaking are
    public news.
  - **War** declarations, optionally required before an attack (`diplomacy.require_war`); a war lifts the score range.
  - **Ally aid**: resources and units to a partner, for turns, with a daily cap and a share limit.
  - **Alliance groups** with a name, tag, leader and invitations, a size cap, no fighting between members, and
    rankings by total score.
  - **Messages** between players (core): inbox, sent, read marks, deletion per side, unread count, hourly limit.
  - New tables `treaties`, `wars`, `aid_log`, `alliances`, `alliance_members`, `alliance_invites` and `messages`.
- Phase 7 part 2, markets ([#24](https://github.com/Dragonsys/realmforge/issues/24)):
  - **World market** from the ruleset's `market`: a stock per good and round, refilled hourly; prices rise as the
    stock falls and, optionally, with the buyer's own holdings; selling pays a share of the price.
  - **Player market**: listings held away from the seller, bought in parts, with a fee, cancelling and expiry.
  - **Trade deals**: goods for goods between two empires, held back until accepted, declined, withdrawn or expired.
  - A `market` task every hour refills stock and closes expired listings and deals.
  - New tables `world_market`, `market_orders` and `trade_deals`.
- Phase 8 part 1, the round lifecycle ([#27](https://github.com/Dragonsys/realmforge/issues/27)):
  - Rounds end when their time is up (a `rounds` task every minute) or early from the admin side. Ending stores the
    final standings and the Hall of Fame (top empires, top alliances, and ruleset honours), then clears the round's
    play data, in one transaction.
  - The next round can start on its own after a pause (`rounds.auto_start`, `pause_hours`, `days`, `name`).
  - A daily task runs the ruleset's daily reset; the config can give a `daily_prize` to the top empires.
  - New tables `round_results` and `hall_of_fame`; rounds record when they ended.
- Phase 8 part 2, the admin panel and the JSON API ([#27](https://github.com/Dragonsys/realmforge/issues/27)):
  - Admin pages for players (search, ban with a reason, lift a ban), announcements, settings stored in the database,
    and backups; the dashboard can end the running round early and lists past rounds.
  - Background backups: a scheduled task writes a gzip SQL dump a batch at a time; finished backups are listed,
    downloaded and pruned.
  - The JSON API at `/api/v1` ([API.md](API.md)): personal tokens made on the player's API tokens page, a rate limit
    per token, reads (round, rankings, news, past rounds, the player's empire) and every empire action.
  - Public Hall of Fame pages for past rounds.
  - New tables `settings`, `announcements`, `api_tokens` and `backup_jobs`; bans record a reason and a time.
  - Every entry point checks for the PHP extensions RealmForge needs (`ctype`, `filter`, `mbstring`, `pdo_mysql`,
    `session`, `zlib`) and names any
    that are missing, instead of failing partway through a page.
- Phase 8 part 3, the module system ([#27](https://github.com/Dragonsys/realmforge/issues/27);
  [MODULES.md](MODULES.md)):
  - Modules in `modules/<name>/`: a `module.json` manifest, a class, migrations for their own `mod_<name>_` tables,
    and pages under `/m/<name>/`.
  - Hook points that listen or filter, by priority: sign-up, login, news, round end, the site and admin menus, and
    the empire family's founding, turns and attacks. A failing handler is logged and skipped.
  - The admin panel's Modules page installs, upgrades, switches on and off, and removes modules (keeping or dropping
    their tables), and edits their settings; players set their preferences on a new Preferences page.
  - Only tested versions are installed: every file must match `config/modules.php` (`scripts/module_hashes.php`
    prints an entry), unless `modules.verify` is off.
  - The example module, `chronicle`, keeps a public page of the round's battles.
  - New tables `modules`, `module_settings` and `module_preferences`.
- Phase 8b part 1, game pages for every engine feature ([#31](https://github.com/Dragonsys/realmforge/issues/31)):
  - War: attacks with a battle report, covert ops and spells with their outcome, and expeditions, with the attacks
    and expeditions on their way.
  - Day plans (calendar games): plan each day's actions, attacks, ops and expeditions, and cancel a plan.
  - Diplomacy: found, lead, join and leave an alliance, invite and remove members, alliance rankings; offer, accept,
    decline, withdraw and end treaties; declare and call off wars; send aid.
  - Market: buy and sell on the world market; list goods on the players' market, buy and take down listings; offer,
    accept, decline and withdraw trade deals.
  - Messages as conversations: a list of threads sorted by the last reply, each read as one page with a reply box,
    and an unread count on the tab.
  - Notices reach the player's mailbox as one thread (`src/Engine/Notices.php`) for an attack on you (broken through or held off, with
    what you lost and what was taken), aid received, a war declared on you, trade deals offered and answered, alliance invitations,
    declined invitations, members leaving or removed, and treaties offered, accepted, declined or ended. The Diplomacy and Market tabs
    count what waits for an answer, and their pages list it at the top, with the latest outcomes under "Lately".
  - Target lists offer only the empires the action allows (attacks, ops, aid, invitations, treaties, wars), using the
    same checks as the actions, and say why the others are missing.
  - Refusals say why: which units an attack or expedition takes, why a target is out of range, what protection means, and so on. The
    language layer words list and map parameters ("Soldier or Archer", "10 Gold, 5 Soldier") and dates.
  - New actions `decline_invite`, `threads`, `read_thread`, `reply_message` and `delete_thread`; migration
    `core/0007_message_threads`.
  - Each page shows only when the ruleset has its feature. Every form runs the same action as the JSON API, through
    `POST /empire/act/{action}`, so the web and the API refuse and do the same things.
- Phase 8b part 2, rulesets as add-on packages ([#32](https://github.com/Dragonsys/realmforge/issues/32)):
  - A ruleset is a package in `rulesets/<key>/`: a manifest (`ruleset.json`: key, name, tagline, version, family,
    engine range, author, license, optional class), its config, and optionally its wording, templates, classes and
    migrations. The installer offers every package that can run on this engine and names what is wrong with the
    others.
  - Tested versions, as for modules: `config/rulesets.php` lists every tested file's SHA-256, printed by
    `scripts/ruleset_hashes.php`; the admin setting `rulesets.verify` turns the check off while writing a ruleset.
    Ruleset keys that name engine tables are refused.
  - The `demo` ruleset, Hearthvale: a small realm that uses every engine feature, with its own wording. It is the
    default for a new install.
  - The admin panel's **Ruleset** page switches the server to another ruleset between rounds. It keeps accounts,
    messages, settings, announcements, API tokens and the past rounds' results and Hall of Fame; it deletes the play
    data, the news and the old ruleset's tables, and switches off modules that do not support the new one. The Hall of
    Fame shows the ruleset each round was played with.
  - [docs/RULESETS.md](RULESETS.md), the guide for admins and ruleset authors.
- A battle hook for rulesets ([#40](https://github.com/Dragonsys/realmforge/issues/40)), for attacks that an attack
  type's settings cannot describe:
  - `attackPower()` sees each battle round's attack power and can scale it, for example by the defender's army (a
    guerrilla strike).
  - `battleOutcome()` says what an attack does once its battle is over: both empires' new states, what moved to the
    attacker, what was destroyed, and timed effects on either side (stored in `empire_effects` as `attack:<type>`),
    for example a nuclear strike that destroys land and people and puts sanctions on the attacker.
  - `ConfigRuleset`'s versions keep today's rules. The battle report shows what was destroyed and any effects, and the
    target gets an `attack_destroyed` notice.
- A README in each package that ships with the engine, the demo ruleset and the chronicle module
  ([#42](https://github.com/Dragonsys/realmforge/issues/42)); RULESETS.md and MODULES.md list it in a package.
- RULESETS.md says a ruleset with a class may keep config sections of its own, which its class checks; a
  RulesetSchemaTest case keeps the engine from checking them.

### Changed

- An attack type that `takes` buildings reports them as destroyed, not as gains.
- The docs and comments use the rulesets' new keys ([#42](https://github.com/Dragonsys/realmforge/issues/42)):
  `baronies`, `glassfalcon`, `sovereign`, `shires` and `cornerkings` (were `barren`, `falcon`, `solar`, `arcadia` and
  `corner`). Entries above keep the keys of their time.

- The turn report opens with the focus the turns were spent on, for example "Focus: Farm (2 turns)." (keys
  `report.focus` and `report.no_focus`).
- Some refusals have new keys ([#31](https://github.com/Dragonsys/realmforge/issues/31)): `no_units` (nothing chosen to
  send, was `bad_count`), `no_agent` (an op with no agents, was `too_few`), `you_in_alliance` (founding or joining while
  in one, was `in_alliance`) and `no_alliance` (leaving none, was `not_in_alliance`). `wrong_unit` and `out_of_range`
  carry more parameters, and aid news carries its `goods` instead of an `amount`.
- The game rulesets (`barren`, `falcon`, `solar`, `arcadia`, `corner`) left the engine for the add-ons repository,
  [Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules) ([#32](https://github.com/Dragonsys/realmforge/issues/32)).
  A ruleset's files moved into its package: `config/rulesets/<key>.php` is now `rulesets/<key>/config.php` with a
  manifest, and its wording, templates, classes and migrations live in the package too.
- The Hall of Fame and the JSON API's `rounds` list every past round, each with its `ruleset`.
- The plan releases RealmForge as an engine, with every game ruleset as an add-on package released on its own; the
  0.1.0 engine release adds game pages for every feature, a `demo` ruleset and switching rulesets
  ([#32](https://github.com/Dragonsys/realmforge/issues/32)).
- Treaty types set `binding_hours` instead of `binding_turns`, and `modifiers` with named effects instead of `effects`.
- In DailyTurns, the turns an order costs now run the economy tick like any spent turn, as attacks and ops do
  ([#22](https://github.com/Dragonsys/realmforge/issues/22)).

- The shared economy tick and world day run the ruleset's tick for each empire in batches, not as set-based SQL as
  the plan first said: the formulas stay in one place ([#20](https://github.com/Dragonsys/realmforge/issues/20)).

- RealmForge is now licensed under Creative Commons BY-NC-SA 4.0 or any later version, in place of GPL v2, after the
  clean-room audit: `LICENSE` holds the notice and the full legal code, and the README, the page footer and the file
  headers say so ([#17](https://github.com/Dragonsys/realmforge/issues/17)).
- News items keep the name of what they are about when posted (`subject_name`), so the core news needs no empire
  table ([#15](https://github.com/Dragonsys/realmforge/issues/15)).
- The docs no longer describe porting from QM Promisance or reusing bnt-enhanced code: the originals are references
  for prose specs only, kept outside the repository ([#13](https://github.com/Dragonsys/realmforge/issues/13)).
- The project name is spelled **RealmForge** everywhere ([#10](https://github.com/Dragonsys/realmforge/issues/10)): the
  pages, the docs and the PHP namespace (`RealmForge\`). The lowercase `realmforge` stays in identifiers: the
  repository, database defaults, cookie and lock names.

### Fixed

- `scripts/migrate.php` reads its arguments from `$_SERVER['argv']`, which newer PHPStan versions accept.
- Page loads are faster: due timed tasks run after the page has been sent (PHP-FPM), and checking whether any is
  due takes one query instead of a transaction per task.
- The empire page offered to spend turns in games that don't spend them (ContinuousWithActions, WorldCalendar);
  it now points to the War or Day plans page instead.
- A ruleset's own class (`src/Rulesets/<Name>/<Name>Ruleset.php`) was never found, because the class name was built
  wrong; no ruleset has one yet ([#15](https://github.com/Dragonsys/realmforge/issues/15)).

[0.8.0]: https://github.com/Dragonsys/realmforge/releases/tag/v0.8.0
[0.7.0]: https://github.com/Dragonsys/realmforge/releases/tag/v0.7.0
[0.6.0]: https://github.com/Dragonsys/realmforge/releases/tag/v0.6.0
[0.5.0]: https://github.com/Dragonsys/realmforge/releases/tag/v0.5.0
[0.4.0]: https://github.com/Dragonsys/realmforge/releases/tag/v0.4.0
[0.3.1]: https://github.com/Dragonsys/realmforge/releases/tag/v0.3.1
[0.3.0]: https://github.com/Dragonsys/realmforge/releases/tag/v0.3.0
[0.2.0]: https://github.com/Dragonsys/realmforge/releases/tag/v0.2.0
[0.1.0]: https://github.com/Dragonsys/realmforge/releases/tag/v0.1.0
