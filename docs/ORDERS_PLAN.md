# RealmForge Orders: Design and Build Plan

Status: built, and released in RealmForge 0.7.0 on 2026-12-29. Phases 1 to 4 made the family
([#246](https://github.com/Dragonsys/realmforge/issues/246), [#247](https://github.com/Dragonsys/realmforge/issues/247), [#248](https://github.com/Dragonsys/realmforge/issues/248), [#249](https://github.com/Dragonsys/realmforge/issues/249)),
and what came after them is in the sections headed "After phase 4" under [Build phases](#build-phases): a settle hook that can
act, orders a side gives without a unit, computer players, ties and the fewest sides, who holds a place, and beaten sides. One more
piece came in 0.8.0: a ruleset may narrow the places an order may name ([#359](https://github.com/Dragonsys/realmforge/issues/359)).
The engine's own demo for the family, Reedmere, shipped with it. Written 2026-12-24 for [#245](https://github.com/Dragonsys/realmforge/issues/245), as part of
[#239](https://github.com/Dragonsys/realmforge/issues/239). Orders is a RealmForge engine family for **sealed-order
games**: during the day every player writes an order for each of their units, nobody can see anyone else's orders, and at
a fixed hour the server settles all of them at the same moment. Logging in first gains nothing and logging in last
loses nothing. The idea is old (play-by-mail games ran on it long before browsers), and the family is a clean-room
design from our own understanding of how simultaneous orders can be settled fairly ([CLEAN_ROOM.md](CLEAN_ROOM.md)).

It is the smallest of the new families because it reuses so much of the core. It was the 0.7.0 milestone, built before
Saga and Traders (see [ENGINE_PLAN.md](ENGINE_PLAN.md#070-the-orders-family)); the other family plans are
[SAGA_PLAN.md](SAGA_PLAN.md) and [TRADERS_PLAN.md](TRADERS_PLAN.md), and the families are introduced in
[REALMFORGE_PLAN.md](REALMFORGE_PLAN.md#game-families).

- [Goals](#goals)
- [What the family owns and what the core gives it](#what-the-family-owns-and-what-the-core-gives-it)
- [Architecture](#architecture)
- [The family contract](#the-family-contract)
- [Units and orders](#units-and-orders)
- [Turns and the deadline](#turns-and-the-deadline)
- [Resolution](#resolution)
- [The turn report](#the-turn-report)
- [Data model](#data-model)
- [API](#api)
- [Rulesets](#rulesets)
- [Computer players](#computer-players)
- [Build phases](#build-phases)
- [Testing](#testing)
- [Open questions](#open-questions)

## Goals

1. **Fair timing.** Every order of a turn is settled together, from the same starting board, so the result cannot depend
   on who acted first. That also means it cannot depend on the order in which orders were given, on unit ids, or on the
   speed of the server.
2. **A rule set small enough to explain in a paragraph.** A unit holds, moves one step, or supports another unit. Strength
   decides clashes. The rules for ties, cuts and chains are written down precisely enough to test every case, so players
   can trust the result and work it out for themselves before the deadline.
3. **Sealed means sealed.** An order is visible only to the side that wrote it until the turn is settled. That holds for
   pages, the API, modules and the admin panel.
4. **Rules are data.** Turn hour and length, unit types, which terrain they may enter, what happens to a dislodged unit,
   what a report reveals and how a side scores live in the ruleset's `config.php`, never in a service. A ruleset adds its
   own rules through a few hooks, as in the other families.
5. **Shared core.** Accounts, rounds, news, messages, rankings, the scheduler, the map with its fog of war, the admin
   panel, the API and modules come from `src/Core`, unchanged where possible. Two small additions to the map were
   needed, and are named under [Architecture](#architecture).
6. **Same stack and rules as the rest of RealmForge.** PHP 8.4+ with `declare(strict_types=1)`, MariaDB 10.11+ / MySQL
   8.4+ (InnoDB, utf8mb4), no framework, no third-party runtime dependencies, the project's license
   (CC BY-NC-SA 4.0 or later), one transaction around every action and every settlement, and tests for every rule.

Not goals for version 1: real-time play, transport across water or between places that are not neighbours (see
[Transport](#transport-later)), and negotiation tools beyond the core's messages.

## What the family owns and what the core gives it

| The core gives it | Orders adds |
|-------------------|-------------|
| Accounts, sign-in, admin panel, settings, announcements | Sides (a player's part in a round) and their units |
| Rounds: start, end, names, goals, seasons, Hall of Fame, `RoundService::close()` | The turn: its number, deadline and state |
| The map: grid, hex and graph kinds, terrain, fog of war, the Map page and `GET /api/v1/map` | Orders: written, sealed, changed, settled |
| News (public feed and a subject's own items) and the messages inbox | The resolver: the rules that settle a turn |
| The scheduler, with tasks that manage their own transactions | The task that closes a turn at the fixed hour |
| Rankings page, game list, API tokens, rate limits, `Idempotency-Key` | The turn report per side, built under fog |
| Modules, language files, themes, images, navigation, paths | Pages and API calls for orders and reports |
| `Random`, `Clock` and `GameError` | A `Random` seeded for each turn, for a ruleset that wants chance; the resolver itself uses none (see [Resolution](#resolution)) |

Orders does not use the empire family's `OrderService`. That service sends units on trips that take a number of minutes
(`orders` in an empire ruleset's config), which is a different thing. To keep the two apart, this plan says **orders**
for sealed orders and **travelling orders** for the empire feature, and the new family's tables start with `ord_` and
its order class is called `OrderBook`.

## Architecture

```
src/Core/                   shared with every family
src/Orders/                 the Orders engine (ruleset-agnostic)
  OrdersFamily              GameFamily: key 'orders', builds the game from a ruleset
  Game                      FamilyGame: pages, API, rankings, the scheduled task
  SideService               join a round (built in phase 2); SideStore holds a side's state and idle counting
  UnitService               create, list and rename units; where they stand is on the core's map (phase 2)
  OrderBook                 write, change, clear and read orders; sealing; deadline checks (phase 2)
  RoundMap                  a round's places, their terrain and who is next to whom, for checking orders (phase 2)
  OrdersApi                 what the API shows and does for this family (phase 2)
  TurnClock                 turn numbers and deadlines from the ruleset's fixed hour
  TurnService               open the next turn, close the due one in one transaction (phase 3 wired in the settlement)
  Settlement                what settling does to the database: read the board and orders, run the resolver, write the
                            results, move units on the map, call the ruleset's hooks (phase 3)
  Resolver                  settles a turn: a pure class with no database, clock or dice (phase 3); its steps are the
                            internal classes OrderNormaliser, SupportMap, MoveSolver, Movement and Dislodgement
  Board, Order, Outcome     the plain values the resolver reads and returns (with UnitResult, ResolveRules, Moved)
  TurnEvents, Event         cut a turn's outcome into events: moves, bounces, standoffs, cuts, dislodgements (phase 4)
  Vision                    what each side could see at the start and at the end of a turn, from the map's fog (phase 4)
  ReportBuilder             builds one side's report body from the events, the results and its vision (phase 4)
  ReportService             writes the events, stores and reads the reports, posts the news about them (phase 4)
  ReportWords               turns a stored report into sentences from the language keys, for the pages (phase 4)
  RoundRules                RoundHooks for this family (start, final standings, in play, purge)
  PlaceOwners               asks the ruleset's optional placeOwners() hook and checks its answer, for the map
  Computer/                 the family's side of computer players: OrdersHost, OrdersStrategy (planned by OrdersPlan on a
                            Picture of the board) and LastCall, the task that wakes computers before the lock
src/Orders/Rulesets/        OrdersRulesetInterface, ConfigOrdersRuleset, OrdersRulesetSchema
database/migrations/orders/ the family's tables (0001_orders.sql, 0002_side_names.sql and 0003_side_orders.sql)
rulesets/<key>/             each Orders ruleset is a package (docs/RULESETS.md): ruleset.json with "family": "orders",
                            config.php, lang/en.php, assets/, and src/ for its own class
```

Phase 1 built `OrdersFamily`, `Game` (which is also the family's `RoundHooks`, delegating to `RoundRules`), `TurnClock`, `TurnService`,
`TurnRandom`, `SideStore` (the reads of `ord_sides` and the round purge), `OrdersPaths`, `OrdersModuleHost` (it refuses with
`module_off`, since there is nothing yet a module may play), the plain values the contract passes around (`SideSeat`,
`SideStart`, `OrderDraft`, `BoardView`, `Board`, `TurnOutcome`, `SettleResult`, `SideState`, `RoundOutcome`, all `final
readonly`) and the three ruleset classes. Phase 2 added `SideService`, `UnitService`, `OrderBook`, `RoundMap` and `OrdersApi`,
and turned `SideStore` into the one place that writes `ord_sides`. Phase 3 added `Resolver` and `Settlement` and the values
they use. Phase 4 added the events, `Vision`, `ReportBuilder`, `ReportService` and `ReportWords`, the report pages, and the admin's Turn page.
The work after phase 4 added `PlaceOwners` and the `Computer` folder, and changed the contract in place (see the sections
headed "After phase 4").

The family registers itself in `config/families.php` next to `empire` (a `GameFamily`, with `start()` returning a
`FamilyGame`), and a ruleset names it with `"family": "orders"` in its manifest. The migration folder takes the family's
key, as `database/migrations/empire/` does. The shared features of `config/features.php` (bank, pools, daily titles,
offers, events) are not planned for Orders; each lists the families allowed to use it, so a later ruleset that wants one
needs the adapters written first.

**Where units live.** A unit's place is kept on the core's map, not in a table of the family's own. The map's occupant
kinds are a closed list, `MapSpec::OCCUPANTS` (`empire`, `camp` and `item`), and `map_occupants` is keyed by
`(round_id, kind, ref_id)`, so each thing stands in exactly one place. Phase 1 adds a fourth kind, `unit`, with a
capacity of one per place (the same mechanism as `GameMap::capacity()` gives `empire` and `camp`; `unit` is in
`MapSpec::OCCUPANTS`, the `.map-unit` style and the `map.occupant.unit` wording are the engine's, and a ruleset may restyle
or reword them). The resolver reads the
board through `MapStore::occupants()` and writes final positions through `GameMap::put()` and `GameMap::vacate()`, so the
Map page, the API's map and the fog all see the same positions without a second copy to keep in step. The map is made when
the round starts, and the admin may make it again only until the first side joins: the core's map asks the family through
its `MapHooks::locked` closure, which `Orders\Game` answers from the round's side count, because from then on units and holdings
stand on places a new map might not have. After that, regenerating is refused with `map_locked`.

**The two changes to the core.** Both are small and additive, and both were built in phase 1 (#246), because Orders
cannot be built on the map as it stood:

1. The `unit` occupant kind above.
2. A viewer made of several things. A viewer is still `{kind, ref}`, and now it may also carry `things`, a list of
   `{kind, ref}`. `GameMap::sight()` takes the union of what each thing sees (its own place always included, and a thing
   that is not on the map adds nothing), `view()` marks every occupant that is one of the things as `mine` and leaves
   `you` null, since a side stands in many places, and the `explored` memory in `map_seen` is kept under the viewer's own
   `kind` and `ref`, so it belongs to the side and outlives any one unit. `FamilyGame::mapSubject()` answers for an Orders
   player with `{kind: 'side', ref: <side id>, things: [every unit of the side still in play]}`. The ruleset's sight hook
   (`MapHooks::sight`) is asked once for each thing, with that thing's place. In a game with no fog a thing the hook has no
   opinion about sees everything, and so does the viewer. A viewer with no `things` key is read by exactly the code it was
   read by before, one query included, so the empire family is unchanged (its map tests pass as they were). The
   alternative the plan weighed, a separate `custom` sight hook for the family, would have given the Orders map a
   second way to read fog that the Map page, the API and modules would each have had to learn.

Movement uses the map's adjacency only: `MapTopology::adjacency()` gives each place's neighbours (4 or 8 on a grid, 6 on
a hex map, the links of a graph), and the resolver reads that and ignores link weights. Terrain passability is not on the
map (terrain has only `weight`, `color` and `start`), so it lives in the family's `units` config, per unit type.

### Who holds a place

The map shows what stands on a place, and a side's units are all it knows of a side. A game where a side can hold ground after its
units have left it (a claim kept in the side's own values, say, in `ord_sides.state`) has no way to show that, so the contract has an
optional hook, `placeOwners(Board $board, array $sides)`, that answers `place key => side id` for the places the ruleset cares about.
`ConfigOrdersRuleset` answers an empty list, and a game whose class does not override it is never asked, so such a game is drawn exactly
as before (`Orders\Game` checks which class declares the method, as the empire family does for its map hooks).

- **Where it goes.** The hook is run through the core map's new `MapHooks::holders` closure, so the Map page, `GET /api/v1/map` and the
  computer players, which all read `GameMap::view()`, get it in one place. Every place of the view then has a `holder`: null, or
  `kind` (`side`), `ref` (the side's id), `name`, `mine`, `tone` and `label`. `tone` numbers the holders of the round by side id and is
  the same for every viewer, so a side keeps its colour on every page.
- **What is checked.** `Orders\PlaceOwners` reads the board and the sides, asks the hook and throws away what cannot be right: a key that
  is not a place, a value that is not an integer, a side that is not in the round and a side that is `out`. A hook that throws is logged
  and counts as no answer. `GameMap` drops holders with no name and keys it has no place for, so the page never breaks on a ruleset's bug.
- **Fog.** Holding is public, like the rankings: a viewer sees who holds every place it knows, in sight or not (for `explored` fog that
  includes the places it saw earlier). A place it does not know is not in its view at all, held or not, so nothing leaks through the
  map. The hook's answer is the ruleset's to keep public: it is given the whole board, so a game must not let a claim reveal where a
  hidden unit stands.
- **On the page.** A held place has a tint and an outline in its holder's colour (eight colours, taken from a set that stays distinct
  for most kinds of colour blindness, and going round past eight holders). The outline sits on a dark band, so it still shows on terrain of
  the same colour ([#346](https://github.com/Dragonsys/realmforge/issues/346)). Colour is never the only cue: the holder is named in the
  place's title, in a "Held by" column of the list of places, in the place's details and in the key. Words come from
  `map.held_by`, `map.held_by_you`, `map.holder` and `map.held_key`, which a ruleset may reword.
- **Computer players.** `OrdersHost::computerView()` gives each place an `owner` (the side's id, or null) and `Picture::$owners` holds
  them, so a strategy can use them. The built-in strategy does: it does not walk onto a valued place it holds already, defends one that a rival
  could take, and treats every place the side does not hold as ground to spread to ([#336](https://github.com/Dragonsys/realmforge/issues/336); see [Computer players](#computer-players)).

## The family contract

Built in phase 1 and exercised by the `orderstest` ruleset, as the Saga and Traders plans say of theirs. A ruleset
implements `OrdersRulesetInterface`; `ConfigOrdersRuleset` implements all of it from the config file, checked by
`OrdersRulesetSchema`, and a game with rules of its own extends it and overrides only the hooks it needs.

```php
interface OrdersRulesetInterface
{
    public function key(): string;
    public function name(): string;
    public function family(): string;                    // 'orders'

    // data: the config sections, with defaults filled in
    public function turns(): array;                      // hour, length_hours, first_window_hours, lock_seconds
    public function sides(): array;                      // mode: seats or spawn; the seats and what each starts with
    public function unitTypes(): array;                  // power, whether it moves, the terrain it may enter, a limit
    public function orderTypes(): array;                 // hold and move, support when enabled, plus the ruleset's extra ones
    public function sideOrders(): array;                 // the extra types a side gives as a whole, with no unit: place rule and count a turn
    public function unitOrders(): array;                 // the extra types a unit is given: where each may name its place (none, adjacent or any)
    public function resolution(): array;                 // dislodged: destroy or retreat, and how many places a retreat may list
    public function idle(): array;                       // when a silent side goes dormant, and when it drops out
    public function reports(): array;                    // reveal: all, seen or none; how long reports are kept
    public function scoring(): array;                    // points for each unit a side has (the default score())
    public function rankings(): array;                   // tiebreak: none or units, for sides with the same score; sides still level share a rank
    public function map(): array;                        // the core's map section (kind, terrain, fog)
    public function computer(): array;                   // hints for the computer players (docs/RULESETS.md#computer-players-orders)

    // the core's own sections, which the family hands on as the empire family does
    // navigation(), paths(), rankingsHide(), layout(), theme(), images(), messages(), roundNames(), modules()

    // hooks: pure calculations on plain values, run inside the engine's transaction
    public function startSide(SideSeat $seat, array $choices): SideStart;     // the units and places a new side begins with
    public function checkOrder(OrderDraft $order, BoardView $board): ?string; // a refusal key for an extra order type, or null
    public function settle(TurnOutcome $outcome, Board $board, Random $random, array $sides): SettleResult; // after movement
    public function orderPlaces(BoardView $board, string $type): ?array;     // optional: the places an order of this type may name, or null for every place
    public function placeOwners(Board $board, array $sides): array;           // optional: place key => id of the side that holds it
    public function beaten(SideState $side, Board $board): bool;              // optional: can this side never act again? default false
    public function score(SideState $side): int;
    public function roundEnd(array $sides, Board $board): ?RoundOutcome;      // a winner, or null to go on
}
```

- **Data first.** Everything above the hooks is read from `config.php`. A ruleset with no class of its own is a whole
  game if its config says so.
- **`startSide`** is asked when a player joins (or when a seat is filled): it answers with the units to create and the
  places to put them on. With `sides.mode` `seats` the config names the places; with `spawn` the core's placement
  (`GameMap::place()` and the map's `start` rules) picks them.
- **`checkOrder`** exists for the extra order types a ruleset declares (raising or disbanding a unit, say). The engine
  checks the shape of every order and the four core types completely; it asks the ruleset only about types it does not
  know. The check may use only what the writer could know, as under [Orders are checked in two steps](#orders-are-checked-in-two-steps), and that includes who the writer is: the `BoardView` carries their side's id, its seat and its own values (`state`). It is asked about the orders a side gives as a whole too (`unit` 0; see [Orders a side gives without a unit](#orders-a-side-gives-without-a-unit)).
- **`settle`** runs after movement is decided, in the same transaction. It gets the outcome (who moved, who was dislodged,
  who was destroyed, which places had standoffs, and the turn's orders of the ruleset's own types), the board as it stands
  after the moves, a `Random`, and every side of the round as a `SideState` with its seat and its own values. It answers with
  a `SettleResult`: news items and report notes as language keys with parameters (never finished English, as in the other
  families), and, all optional, new `state` values for sides, units to create and units to remove, which the settlement applies
  before the scores are worked out. A request it cannot carry out throws and rolls the turn back. The `Random` is there only so
  that a ruleset that wants chance can have it; the engine seeds it from the round and the turn number, so settling the same
  turn again gives the same answer. The details are under [After phase 4](#after-phase-4-the-settle-hook-can-act).
- **`placeOwners`** is optional, and only a ruleset's class that overrides it is ever asked. A game that keeps track of who holds a place
  in its own side values (a claim that stays after the units have moved on) answers `place key => side id` for the places it cares about,
  and the map shows it: see [Who holds a place](#who-holds-a-place).
- **`beaten`** is optional too, and answers `false` for every side unless a ruleset's class overrides it. A side with no units left that
  nothing in the ruleset could ever give new ones can never act again, yet it is only an idle side to the engine: it writes no orders, drifts
  to dormant and goes out many turns later, and until then it counts as in play. A game that knows better answers `true` for such a side, and
  the settlement puts it out at once: see [Beaten sides](#beaten-sides).
- **`roundEnd`** is asked after `settle`. A non-null answer ends the round through `RoundService::close()` with a reason
  and an optional winner; the task then calls `RoundService::endDue()` after its transaction commits, because ending a
  round clears play data (the core spec's note on `close()`). It is asked only while at least `sides.min_to_win` sides are in play (not
  `out`), 2 unless the ruleset sets it: with fewer the turns go on and the sides are scored, but no win is possible, so a lone player cannot
  take an empty board. The round's own time and an admin ending it are not held back. A ruleset that finds its sides level should answer
  `RoundOutcome(null, <reason>)` rather than pick one; see [Ties](#ties-and-shared-places).
- **Hook points** for modules. Besides the core's (`Hooks::CORE`), `FamilyGame::hooks()` returns the family's own:
  `orders.set` (a side wrote or changed an order) and `orders.resolved` (a turn was settled, with its round and number).
  Both are declared and came in module API 2; `orders.resolved` fires from phase 1 and `orders.set` from phase 2. `orders.set`
  tells a module that a side's orders changed and never what they say, so the payload is `round_id`, `turn_no`, `side_id`,
  `units` (the ids whose order was written, changed or taken back), `slots` (the same for the orders a side gives without a unit: the
  slots that changed, empty when only units did) and `cleared` (true for a take-back), and a rewrite that
  changes nothing fires nothing; orders stay sealed from modules too. The core's `round.daily` also fires after each settled turn when the turn is a day long (`day` is the turn
  number and `empires` lists the ids of the sides in play), so modules written for it keep working.

**Config sections**, normalised and checked by the schema: `turns`, `sides`, `units`, `orders`, `resolution`, `idle`,
`reports`, `map`, `score`, `rankings`, `computer` (optional hints for computer players), and the core's own `round`, `rounds`, `messages`, `navigation`, `paths`, `layout`, `theme` and
`images`. A trimmed sketch of the family's own sections (the values show the shape, not a game):

```php
'turns' => ['hour' => 20, 'length_hours' => 24, 'first_window_hours' => 12, 'lock_seconds' => 0],
'sides' => ['mode' => 'seats', 'rename_units' => false, 'min_to_win' => 2, 'seats' => ['north' => ['start' => ['p01' => 'footsoldier', 'p02' => 'footsoldier']]]],
'units' => ['footsoldier' => ['power' => 1, 'moves' => true, 'terrain' => ['plain', 'forest', 'hill']]],
'orders' => ['support' => ['enabled' => true, 'foreign' => true], 'extra' => ['raise', ['type' => 'muster', 'scope' => 'side', 'place' => 'required', 'per_turn' => 2]]],
'resolution' => ['dislodged' => 'retreat', 'retreat' => ['max_choices' => 3]],
'idle' => ['dormant_after' => 3, 'out_after' => null],
'reports' => ['reveal' => 'seen', 'keep' => 'round'],
'rankings' => ['tiebreak' => 'units'],   // the default; or 'none': sides with the same score are level (either way, sides still level share a rank)
```

## Ties and shared places

Nothing in an Orders round may be decided by who joined first. Sides are ranked by score, then, with `rankings.tiebreak` `units` (the
default), by the units each still has in play. Sides still level after that **share a rank**: two sides on 40 points with the same
units are both rank 1 and the next side is rank 3. The same rule gives the rank in the rankings, the API and the turn reports, and the
`rank` of the final standings and the Hall of Fame's `side` category. Among sides that share a rank the pages keep the order they joined
in, which is only a stable order for the page and gives no place. Sides that are out of play rank below all the others, sharing among
themselves in the same way.

A round has a **minimum of sides** before it can be won, `sides.min_to_win`, 2 by default. A lone side on an empty board has nobody to
beat, and it would win by waiting out the clock, so the settlement does not ask `roundEnd()` while fewer sides are in play; later turns
ask it again as soon as enough sides are back. A round's time limit or an admin ending it still end it as before, and a round that ends
that way with nobody ahead is recorded in the same fair way.

When a round ends and the sides at the top are level, and no winner was declared (the clock ran out, an admin ended it, or `roundEnd()`
answered a reason and no winner), the core records first place as **shared**: every side at the top has rank 1 in the results and the
Hall of Fame, nobody is named the winner, and the news reads "X and 2 more share first place." (`placed.shared`). A winner the ruleset
names stays first, and a side level with it is second. The Hall of Fame's list of past rounds follows the same rule: its winner column names a
single winner only when one side holds rank 1, and otherwise lists the sides that share it with "shared first place" (`hall.shared`). Whether sides
that are level should end a round at all is the ruleset's call,
made in `roundEnd()`.

### Beaten sides

A side that has no units and no way to get any can never act again, but the engine cannot know that from the outside: a ruleset may raise
units from a stored value, a claim or an order, and only its class can tell whether any of that is still possible. Left alone, such a side
writes nothing, is marked dormant after `idle.dormant_after` turns and drops out `idle.out_after` turns after that (if the ruleset sets
them at all). Until then the standings show it as dormant rather than beaten, and it still counts as in play, so it can keep a round from
being held back by `sides.min_to_win` or from being won.

The optional hook `beaten(SideState $side, Board $board): bool` closes that gap. It is a hook of its own, and not a field of `SettleResult`,
because it has to be answered about the round as the turn leaves it: `settle()` runs before its own `create` and `remove` are applied, so a
side whose last unit it removes, or that it gives a fresh one, could not be judged there. The settlement asks it once the changes are made
and the settle hook's news is posted, for every side that is not out, and before the scores are worked out and `roundEnd()` is asked. A side
it answers `true` for is put out at once (`SideStore::retire()`), so it no longer counts towards `sides.min_to_win` in that same turn, and
the round's win is held back or allowed accordingly. The side gets a public news item (`news.orders_beaten`) and a note in its own report
for the turn (`report.note.beaten`); both are lang keys a ruleset may reword. Its units, if any are left, stay where they stand, exactly as
for a side that went out by staying silent. A side is asked every turn until it is beaten, a side already out is never asked, and an out
side is not brought back. A hook that throws is logged and counts as `false` for that side, so a fault in a ruleset never rolls a turn back.

A beaten side has the status `out`, the same as a side that went idle: the rankings leave it out and the final standings put it below all
the others. The engine does not record why a side is out, so the news and the report note are where "beaten" is said. A computer player
needs nothing more, since the existing handling of an `out` side already stops its wakes.

## Units and orders

A **side** is one player's part in one round (a ruleset may call it a dynasty, a clan or a banner through the usual
`term.*` language keys). A side owns **units**, and each unit stands on exactly one place of the map; a place holds at most
one unit. Every unit has a type from the ruleset, and the type gives it a base **power** (1 unless the ruleset says
otherwise), whether it can move at all, and the terrain it may enter.

**The four orders.** Each unit has at most one order per turn.

| Order | Meaning |
|-------|---------|
| `hold` | Stay where you are and defend the place. This is also what a unit does with no order. |
| `move` to a neighbouring place | Try to enter it. One step per turn. |
| `support` a hold at a neighbouring place | Add one to the strength of the unit that holds there. |
| `support` a move, from one place into another | Add one to the strength of the unit moving from the first place into the second. The supporter must neighbour the place being entered. |

In an order the players name **places**, never other players' units, and that matters for two reasons. A supporter can
help any side's unit, including a rival's, since the order is about a place and the support only counts if what happens
there matches (a ruleset may switch that off with `orders.support.foreign`). And fog of war leaks nothing: naming a place
tells the server nothing about who stands on it.

Orders look like this in the API (the unit is the one writing the order):

```json
{"unit": 12, "type": "hold"}
{"unit": 12, "type": "move", "to": "3_4", "retreat": ["2_4", "3_5"]}
{"unit": 13, "type": "support", "at": "3_3"}
{"unit": 14, "type": "support", "from": "2_2", "to": "3_4"}
```

`retreat` is optional and applies only when the ruleset's `resolution.dislodged` is `retreat`: a short list of places the
unit would fall back to if it is pushed out, in order of preference (see [Dislodged units](#dislodged-units)). Place keys
are the core map's (`MapTopology::key()` gives `column_row` for a grid or hex cell; a graph's keys are the ruleset's).

**Sealed and changeable.** An order is private to its side from the moment it is written until the turn is settled, and
the side may replace or clear it any number of times before the deadline. Only the latest order of each unit is kept. No
page, API call, module call or admin view shows another side's orders for the open turn, and the privacy tests check each.
The engine keeps no history of changes, only a revision count and the time of the last one.

**No order means hold.** A unit with no order holds, and so do all the units of a side that wrote nothing. A held unit still
defends and can still be supported by others.

**Standing orders are not a thing in version 1.** An order lasts one turn. Repeating last turn's order for an absent player
would let a player who vanished keep attacking, which is not "idle players hold".

### Orders are checked in two steps

When an order is written, the engine checks only what the writer could know: that the unit is theirs and alive, that the
turn is open, that the order's shape is right, that a move or support names places next to the unit (and that a support does not name the supporter's own place), and
that the unit's type may enter the terrain of the target. A place the writer cannot see is not refused for being empty or occupied, since
the answer would reveal what stands there.

When the turn is settled, orders are checked again against the real board, and an order that cannot be carried out is
**normalised** to a hold, with a reason kept for the report (`not_adjacent`, `blocked_terrain`, `cannot_move`, and so on).
A support that names a place where nothing matching happens is not an error: it is valid but **void**, and the report says
so. Normalising never refuses the whole turn and never changes another side's order.

### Orders a side gives without a unit

Some orders belong to a side as a whole or to a place: calling levies to a town, setting a tax, naming a heir. No unit carries them,
so they cannot live in `ord_orders`, which has one row for each unit. A ruleset declares such a type in `orders.extra` with a list of
settings in place of the plain key, and gives it a **scope**:

```php
'orders' => ['extra' => [
    'raise',                                                                    // a unit's order, as before
    ['type' => 'muster', 'scope' => 'side', 'place' => 'required', 'per_turn' => 2],
    ['type' => 'tithe',  'scope' => 'side', 'place' => 'none'],
]],
```

- `scope` is `unit` (the default: the order is given to a unit, as every extra type was) or `side`. The core types `hold`, `move` and
  `support` are always a unit's, and the schema refuses a side scope on them.
- `place` says whether the order names a place of the map. For side scope it is `required` (the default), `optional` or `none`; a unit's
  order has its own three values, described under [Orders given to a unit that the ruleset adds](#orders-given-to-a-unit-that-the-ruleset-adds).
- `per_turn` (side scope only, a whole number from 1 to 20, default 1) is how many orders of that type a side may give in one turn.
  Putting `per_turn` on a unit-scoped type is an error, since a unit has one order a turn.

A side's orders of this kind are stored in `ord_side_orders` and numbered by **slot**: 1, 2 and so on, in one series for all of the
side's orders of this kind in the turn (a ruleset with `muster` twice and `tithe` once has slots 1 to 3). `per_turn` limits each type,
not the series. They are written, replaced and taken back like the orders of units, with the same guarantees: one transaction, the turn's
row taken `FOR UPDATE`, `turn_closed` once orders are locked or the turn is settling, `no_side` and `side_out`. Writing one makes a
dormant side active and resets its idle count, and a turn in which a side gave only such orders counts as a turn it wrote orders in.

An order is checked in the same two steps as the others. The engine checks first what it can know by itself: that the type is a side
type of the ruleset (else `bad_order`), that a place is named when `place` is `required` (`place_needed`), is on the map when there is one,
and is left out when `place` is `none` (`bad_place`, with the place's name as for the other refusals), and that the side does not go
over `per_turn` (`too_many_orders`). Then the ruleset's `checkOrder()` is asked, as for an extra order of a unit, with these differences:
the `OrderDraft` has `unit` 0 (`OrderDraft::isForSide()` says so), the place in `to` (null for none) and the order's own values in
`extra`; and the `BoardView` has the side, its seat, its values, the whole map and all of the side's units in play (none of them is
the writer's). `ConfigOrdersRuleset` accepts a side order that has no values of its own, since the config says all there is to
check, and refuses one with `extra`, which only a ruleset class can understand.

Writing the same order again in a slot changes nothing, not even its revision. With no slot named, an order goes into the first free
slot, unless the side has this very order already, which is then returned as it is. Naming a slot replaces what it holds (the new
order may be of another type if that type has room). The orders are sealed as the units' are: every read names one side, no other
side's page, answer or module call shows them, and the admin's turn progress counts a side that has only such orders as having written, by
name, with nothing else.

At settlement they reach the ruleset in `TurnOutcome::$orders`, after the orders given to units, with `unit` null and `slot` set, in
order of side id and then slot. The engine does nothing else with them, so what they do is the `settle` hook's. A side's report lists
its own (`side_orders`) and no one else's.

### Orders given to a unit that the ruleset adds

An extra type with no `scope`, or with `scope` `unit`, is an order a unit carries in place of a hold or a move: raising a new unit at a
home place, disbanding the unit that carries it, and the like. It takes the unit's one order a turn, so it replaces whatever the unit was
given. A ruleset says where such an order may name its place with `place`:

```php
'orders' => ['extra' => [
    ['type' => 'rally',   'place' => 'adjacent'],   // a place next to the unit, as a move names one
    ['type' => 'recall',  'place' => 'any'],        // any place of the map
    ['type' => 'disband', 'place' => 'none'],       // no place at all
    'dig',                                          // says nothing: the ruleset's own check decides
]],
```

- `none`: the order names no place. One that arrives with a `to` or an `at` is refused with `bad_place`, as a side order with no place is.
- `adjacent`: the order needs a place (`place_needed` when there is none), and it is checked as a move's is: it exists and is not the unit's
  own (`bad_place`), is next to the unit (`not_adjacent`) and is terrain the unit's type may enter (`blocked_terrain`).
- `any`: the order needs a place, and any place of the map will do, the unit's own and terrain it cannot enter included, as for a side
  order (`bad_place` for one the map does not have).
- With no `place`, the engine checks no place and the order goes to the ruleset's `checkOrder()` as it always did; the order page offers the
  places next to the unit. The ruleset's class decides what is refused, so a class that lets such an order name a place far away needs no change.

The place is written as `to` or `at` (the same place; naming both is `bad_order`) and stored as the order's `place`. These checks come first,
and a refusal there never reaches the ruleset. A ruleset with no class accepts a unit's order that has a `place` setting and no values of its
own, as it does a side order; with no setting, or with values in `extra`, `ConfigOrdersRuleset` still refuses it until a class checks it.
The accessor is `OrdersRulesetInterface::unitOrders()`, `type => {place}` with `place` null for a type that does not say.

The order page lists a unit's extra types after hold, move and the supports, worded from the lang key `order.<type>` or else from the type's
key made readable. A type that takes a place next to the unit uses the unit's place list, one that may name any place has a second list of
every place of the map, and one that takes none needs neither. Each order type on the page lists the fields it reads in a `data-fields` attribute on its option (a place, where a supported unit starts, a place anywhere on the map, and the fall-back places), and a little of `site.js` shows only those and disables the rest, so the browser checks and sends nothing that is hidden. A plain form post still works with no script: every field shows, and the server reads only the ones that belong to the chosen type.

### Narrowing the places an order may name

An order that may name any place of the map, whether a unit's (`place: any`) or one a side gives as a whole, is offered every place of the map by
default. When a ruleset's own rule allows far fewer (a unit raised only at one of the side's homes, say) the list is mostly noise, and a
computer player has no way to know which places count. The ruleset's class may therefore answer the optional hook
`orderPlaces(BoardView $board, string $type): ?array`: the place keys this side may name for that order type, or null for every place, which is
the default and leaves a ruleset without the hook offered and played exactly as before.

- It is a guide and no check. `OrderBook` still checks the place of an order as it did (it exists, and so on) and still asks `checkOrder()`, so a
  place that is not on the list is not refused for that reason alone. A ruleset that wants it refused says so in `checkOrder()`.
- `OrderBook::narrowedPlaces()` asks the hook once for each type that may name any place, with the side's own `BoardView` (the one `checkOrder()`
  gets), and checks the answer: a value that is not the key of a place of the map is dropped, and so is a repeat, and a hook that throws is logged
  and counts as null. `Game::orderPlaces()` gives the lists by type, only for the types the hook narrowed, and does not ask a ruleset that has no hook of its
  own.
- The orders page offers a narrowed unit order its own list, the field `place_any_<type>`, while the types that are not narrowed share `place_any`
  as before. A side's order lists the narrowed places in its place select. An empty list means the order has nowhere to go: a unit's order is
  left out of its Order list, and a side's order that has to name a place is left out of the side's orders.
- The computer players' view gets the same lists as `order_places`, by type. In `OrdersPlan` a place a hint aims at that is not on the list is
  replaced by the listed place the ruleset values most, then the nearest to the side's units, and an empty list leaves a type that needs a place
  ungiven.

### Transport (later)

Moving a unit across a gap it could not walk, with another unit carrying it, is a well-known extension of this kind of game.
It is not in version 1, and not planned for the engine at all until a ruleset needs it. It would be an optional order type
behind a ruleset switch, and it needs its own section here first: it makes the result of a move depend on whether a
carrying unit survives, which can loop back on itself, and the plan would have to say how those loops are broken. The
resolver below is written so that such a rule can be added as one more thing a move waits on, but nothing in it assumes it.

## Turns and the deadline

**One turn is one day** unless the ruleset says otherwise. Turn *n* opens when turn *n − 1* is settled and closes at its
deadline, which falls on the ruleset's fixed hour (`turns.hour`, in UTC, 0 to 23). `turns.length_hours` may be any divisor
of 24 (for a faster game, 12 or 6); the deadlines are then every `length_hours` counted from the fixed hour. The hour
works as the empire family's daily clock does (`DayClock::day()` counts days from `refill_hour`, as
`floor((now - refillHour*3600) / 86400)`), but turns are stored rows rather than numbers derived from the clock, because a
turn is settled exactly once and the next one must wait for it.

**The first turn.** It opens when the round starts. Its deadline is the first fixed hour at least
`turns.first_window_hours` away (a ruleset sets it; the engine's default is half a turn), so a round started at 19:55 does
not give a first deadline five minutes away. In a tournament season (a round that is created with `starts_at` in the future
and takes sign-ups until then, per the core's round rules) the first turn opens at `starts_at`.

**The task.** `Game::schedule()` registers the task `turns` with `Scheduler::register()` (and, for computer players, `computer_orders` and
`computer_players`; see [Computer players](#computer-players)), the same way the empire family registers
`clock`, `nightly` and `orders`: every minute, with `$ownTransactions` true, so the task claims its clock in a short
transaction and then runs outside it. Each run looks for turns of this ruleset's running rounds that are `open` and past
their deadline, and settles each in its own transaction (see [Resolution](#resolution) and
[Data model](#data-model)). Since the task checks a stored deadline and not a count of elapsed intervals, running more often
or less often, or twice at once, changes nothing: the first runner to lock the turn's row settles it, and a second one finds
it already settled.

**Late and missed turns.** If the server was down at the deadline, the overdue turn is settled once when the task next runs,
with the orders that stand. The next turn's deadline is the first fixed hour after the previous deadline, which is the previous
deadline plus one turn length (and is back on the fixed hour when an admin had moved the previous one), unless that has
passed too, in which case it is the first fixed hour after now. Turns are never settled in a rushed burst to catch up, so a
player who was away for two days of downtime does not lose two turns. An admin can also move the open turn's deadline
(earlier to settle now, later to give players more time), from the admin panel, with an entry in the admin log.

**The last moment.** An order is accepted while the Clock says the deadline has not been reached. `turns.lock_seconds`
(default 0) closes order changes that many seconds early, if a ruleset wants the settlement to start from a quiet
database. A write that arrives after the settlement has begun waits for the turn's row lock, then sees the turn is no
longer open and is refused with `turn_closed`; nothing is half-saved.

**Idle players.** An idle player's units hold. The engine counts, per side, the turns in a row in which the side wrote no
order at all. With `idle.dormant_after` set, a side that reaches the count is marked `dormant` (shown so in the rankings and
the report); the first order it writes makes it active again. With
`idle.out_after` set, a dormant side that stays silent that much longer is out of play and its units are removed or left as
the ruleset's `settle` decides. Both are off by default, in which case an idle side simply holds for ever. A side that can never act
again need not wait for the idle count: the ruleset's optional `beaten()` hook puts it out at once ([Beaten sides](#beaten-sides)).

**Early settlement.** Not in version 1. The tempting rule is "settle as soon as every side has said it is done", and it has
real costs: one forgotten side holds everyone up unless dormant sides are skipped, an early settlement leaks that everyone
was ready, and the next deadline has to be chosen (settling at 15:00 and keeping the fixed 20:00 gives a second, very short
turn, while pushing the next deadline a day out turns the game into a two-day turn). See [Open questions](#open-questions).

## Resolution

Settling a turn is one pure function, `Resolver::resolve(Board $board, array $orders): Outcome`. It reads a snapshot (places
and their neighbours, units and where they stand, each unit's side and power, the normalised orders) and returns what
happened to every unit, with no database, no clock and no dice. That is what makes it testable to the last case and what
guarantees that the same turn always settles the same way. Everything below is the contract for it.

### What a unit does and what stops it

Each unit has a **power** (1 by default). The **strength** of a unit's order is its power plus one for every *effective
support* it has. The rest of the section is about telling which supports are effective and how strengths are compared.

**Step 1: normalise.** Orders that cannot be carried out become holds (see above). Every unit now has exactly one valid
order.

**Step 2: find the supports that count.** A support order is *matching* when what it names is really going on:

- a support for a hold at place *p* matches when the unit standing on *p* did not give a move order;
- a support for a move from *a* into *b* matches when the unit standing on *a* gave exactly that move.

A matching support is **cut** when a unit of another side has a valid move order into the supporter's place. A support of a
move has one exception: it is not cut by a move that comes from the place the supported move is going into, since
otherwise the unit under attack could cancel the support against itself just by striking back at the supporter. A side never
cuts its own supports. It does not
matter whether the cutting move succeeds: an attack that bounces still cuts, since cutting depends only on the orders, and
that is what keeps the supports free of any loop.

An *effective* support is matching and not cut. A support of a hold counts for the holder; a support of a move counts for
the mover.

**Step 3: strengths.** Four numbers, all worked out from the effective supports before any move is decided:

- `hold(u)`: for a unit that did not give a move order, its power plus the effective supports of its hold. A unit that gave
  a move and fails to move has only its power (no support of a hold matches it, since it did not hold).
- `full(m)`: for a move *m*, the mover's power plus the effective supports of that move.
- `push(m)`: how hard *m* hits whatever stands in the place it enters. If that place is empty, or its unit is leaving, it is
  `full(m)`. If the unit there is staying, or is moving the other way (a head-to-head, below), it is `0` when that unit is on
  the mover's own side (a side never dislodges its own unit), and otherwise the mover's power plus the effective supports
  that come from sides other than the occupant's. So a side's supports never help to dislodge its own unit, whoever is
  attacking it.
- `block(m)`: how hard *m* keeps other units out of the place it aims at, whether or not it gets in itself: `full(m)`, or
  `0` for a move that loses a head-to-head (below). A move that bounces still blocks, which is what makes two equal units
  that aim at the same empty place leave it empty.

**Step 4: when does a move succeed?** Take a move *m* from *a* into *b*. Call the unit standing on *b* its occupant. Then *m*
succeeds if and only if all of these hold:

1. `push(m)` is **strictly greater** than `block(m')` for every other move *m'* into *b*;
2. and, depending on the occupant:
   - there is none, or it moves away successfully: nothing more;
   - it stays (a hold, a support, or a move that fails): `push(m)` is strictly greater than `hold(occupant)`;
   - it is trying to move into *a* (a **head-to-head**): `push(m)` is strictly greater than `full` of that opposing move.

A tie always favours nobody. Equal strength means both bounce: the places stay as they were and units stay where they are.
Two units that tie at an empty place leave it empty (a **standoff**), and a unit that ties with an occupant leaves the
occupant in place.

**Head-to-head** is the case of two units moving into each other's places. Because one of them must win outright for either
to move, a swap never happens: the stronger side's unit takes the weaker one's place and the weaker one is dislodged; on a
tie, neither moves. The loser of a head-to-head has `block` 0, so it cannot hold a third unit out of the place it was trying
to reach. (Two units that want to trade places without a winner simply stay put. A ruleset that wants swaps would need its
own rule, and none is planned.)

**Step 5: deciding the moves, in any order.** Whether *m* succeeds can depend on whether its occupant gets away, which can
depend on another move, and so on down a chain. The resolver decides this by repeated passes over the undecided moves,
always in the same fixed order (by unit id), and the result never depends on that order, because a decision is only made
once it is certain. In each pass, for every undecided move *m*:

- Work out the outcome *as if the occupant leaves*, the best case for *m*, and *as if the occupant stays*, the worst.
  (Moves into an empty place, or against a unit that does not move, have only one case. Head-to-heads depend on strengths
  alone and are decided in the first pass.)
- If *m* fails even in the best case, it **fails** now. If it succeeds even in the worst case, it **succeeds** now.
  Otherwise it is left for a later pass, after its occupant's move is known.

When a pass decides nothing, every move that is still undecided waits on another undecided move, so they form one or more
rings of three or more units, each moving into the place the next one leaves (a head-to-head is a ring of two and was
already settled). None of them failed even in the best case, so each would go through if the unit ahead of it does. All the
moves in each such ring **succeed together**, a rotation; the other waiting moves are then decided normally. The loop
repeats until nothing is undecided, which takes at most as many passes as there are moves.

The rotation rule is a decision, not a law of nature: a ring where nobody is blocked from outside could also be read as
"everyone waits for everyone, so nobody moves". We choose that it moves, since players who wrote a tidy three-way rotation
expect it to work, and it costs nothing to the others. If any one of the ring is blocked, say by a stronger outsider, that
move fails in the best case, and the others are then decided against a unit that stays: unsupported ones bounce one after
another, and a supported one may even dislodge the unit ahead of it.

### Dislodged units

A unit that stays (holds, supports, or failed to move) is **dislodged** when some move succeeded into its place. Exactly one
can have, because success needs a strictly greater strength than every competitor.

`resolution.dislodged` chooses what happens next:

- **`destroy`** (the first version, and the simplest): the dislodged unit is removed. The report says it was dislodged and by
  whom, as far as the side may know.
- **`retreat`**: each order may carry a `retreat` list of up to `retreat.max_choices` places, written in advance as the
  rest of the order is, so the turn still has one deadline. After movement, each dislodged unit tries its list in order. A
  place is usable if it neighbours the unit, the unit's type may enter it, it is empty at the end of the movement, it is
  not the place the dislodging unit came from, and it was not the scene of a standoff this turn (a place that ended empty
  although two or more valid moves aimed at it with the same highest strength). When two or more dislodged
  units pick the same place, none of them takes it and each moves on to its next choice; this repeats until no choice
  clashes. A unit that runs out of choices is destroyed, as is one with no list at all.

A dislodged unit never takes part in the movement it was dislodged in (its own move failed or it did not move), and its
supports have already been counted or cut at step 2.

### Determinism

- No randomness anywhere in `Resolver`. A ruleset that wants chance in its own rules gets a `Random` in `settle()`, seeded
  from the round and the turn number, so a settlement can be replayed exactly.
- The result is a function of the board and the set of orders. Shuffling the orders, or renumbering the units, gives the
  same outcome (apart from the ids), and a test shuffles them to prove it.
- Where the algorithm must visit things in some order (the passes of step 5, the report), it uses unit id or place key, so
  two runs write the same rows in the same order.
- Every unit ends the turn in exactly one place, or destroyed. No place ends with two units. The tests assert both, for every
  case below and for generated boards.

### The cases the tests must cover

The resolver has no database, so each of these is a short unit test on a hand-made board, and several are repeated with
every order shuffled and on all three map kinds.

1. A lone move into an empty place succeeds; a move into a place that is not next to the unit, or into forbidden terrain,
   becomes a hold with its reason.
2. Two units of different sides move into the same empty place, equal strength: both bounce and the place stays empty; a
   third unit may not retreat into it.
3. The same, with one of the two supported: the supported one enters, the other bounces.
4. A move into a holding unit, equal strength: bounce. With one support: the holder is dislodged. With a supported hold
   against a supported move, equal: bounce.
5. A move into a holding unit of the **same** side bounces, however many supports it has, and still blocks a third unit
   aiming at that place. Supports that come from the occupant's side do not add to a move that would dislodge it.
6. A support is cut by a valid move from another side into the supporter's place, **even if that move bounces**; it is not
   cut by a move of the supporter's own side; and a support for a move into *b* is not cut by a move that comes from *b*.
7. A support whose named place has no matching action is void and changes nothing: for a hold, when the unit there moves;
   for a move, when the unit there holds or moves somewhere else.
8. A support that names a place the supporter does not neighbour is normalised to a hold, with the reason.
9. A move whose own order was normalised to a hold gives its supporters nothing to match, and does not cut anything.
10. Head-to-head with equal strength: both stay (no swap); with one side stronger: it wins and dislodges the loser; the
    loser's block is zero, so a third unit aiming at the place the loser was heading for is not held out by it.
11. A head-to-head winner who meets a third unit aiming at the same place: if the third is as strong, all three bounce and
    nobody is dislodged; if it is stronger, it takes the place and dislodges the head-to-head loser, and the winner fails.
12. A chain (A moves into B's place, B into C's, C into an empty place) all succeed; if the head of the chain is blocked,
    everything behind it fails in turn.
13. A rotation of three, with nobody else involved, all succeed; the same with a stronger outsider aimed at one of the
    places, where the blocked move fails and the other two then bounce against units that stay; and the same again with
    one rotating move supported, where that move dislodges the unit ahead of it.
14. A rotation of four, and two separate rotations in one turn, each decided on its own.
15. A support of a hold at a place whose unit gave a move order is void even if that move then fails; and a unit that
    moves away successfully leaves nothing for a hold support to match.
16. A dislodged unit's own support still counts if it was not cut: being dislodged is not being cut, and the unit whose
    move it supported gets the full strength.
17. Dislodgement with `destroy`: the unit is gone and its place is the attacker's. With `retreat`: a usable first choice; a
    first choice that is the attacker's origin and a second that works; a choice at a standoff place; a choice already
    taken by a unit that did not move; two units choosing the same place (both move on); no choice left (destroyed).
18. Idle sides: no orders at all gives holds; their units still defend, are dislodged like any other, and can be supported
    by other sides.
19. A unit of a type with `moves: false` ordered to move holds, with the reason.
20. Each of the above again with the units given in another order, and on a grid, a hex map and a graph.
21. Property tests over generated boards: no place with two units, no unit in two places, the same result for every
    permutation of the orders, and every move that succeeded has strictly greater strength than each rival.

## The turn report

Every side gets a report for every settled turn. It is built once, at settlement, by `ReportService` from the outcome, and
stored (see [Data model](#data-model)), so it is read the same way next week as today and a later change to fog rules
does not rewrite history.

**What a side always learns about its own units:** the order it gave (or "none", so it held), whether the engine changed
it and why, and what came of it: held, moved, bounced (and whether against a unit it can see, a standoff, or a unit of
its own side), was dislodged and what became of it, retreated, or was destroyed; for a support, whether it was effective,
void or cut, and from which place the cut came when that place is visible.

**What it learns about the rest of the board** depends on fog and on `reports.reveal`:

- An event (a move, a bounce, a dislodgement, a support cut) *touches* every place it involves: where it started and
  where it was aimed. A side sees the event if any touched place was visible to it **at the start or at the end** of the
  turn, taking the map's own fog rules (`GameMap::sight()`, modes `none`, `radius`, `explored` and `custom`) for each of
  its units and joining them. With no fog, that is everything.
- With `reveal: all`, a side also sees the order that caused each event it can see. With `seen` (the default), it sees
  the order only when it saw the unit's start place or the place it aimed at. With `none`, it sees outcomes but never
  orders.
- A unit that moves in from a place the side cannot see is seen arriving, but not where it came from. Something that
  stopped the side's unit but that it cannot see is reported as "something you could not see".

**The report** also has the board as the side now sees it (positions of its own units and the visible others), the
settle hook's notes for this side (as language keys, such as holdings changed, units raised, income), the side's score and
rank, and the next deadline. When the settle hook added units to the side or took some away, the report lists them as `changes`, whatever
the fog; other sides see a unit appear or leave the way they see any other event. It is stored as one JSON body per side per turn, and rendered by the family's views from keys.

**News.** The public feed gets one item per turn (that the turn was settled and what the ruleset's `settle` hook chose to
announce: places that changed hands, units destroyed). A side's own news items point to its report. Everything goes through
`NewsService::post()`, whose parameters are language keys and values.

**How long reports stay.** All reports of a round stay readable while it runs (`reports.keep: round`). At the round's
end the core's purge clears the family's play data, as for every family, and the news and the archived results stay. Whether
past reports should also be archived for a replay is an open question.

## Data model

All tables are InnoDB, utf8mb4, in `database/migrations/orders/0001_orders.sql` (built in phase 1), with foreign keys to the round and `ON DELETE CASCADE`, so
the round's purge clears them with the rest of its play data (`RoundHooks::roundPurge()`).

| Table | Holds |
|-------|-------|
| `ord_sides` | `side_id`, `round_id`, `user_id`, `seat` (the ruleset's key, or null for spawned sides), `name`, `status` (`active`, `dormant`, `out`), `idle_turns`, `joined_at`, `score`, `state` (JSON for the ruleset's own values). Unique on `(round_id, user_id)`, on `(round_id, seat)` and (migration `0002`) on `(round_id, name)`. |
| `ord_units` | `unit_id`, `round_id`, `side_id`, `type`, `name` (optional), `status` (`active` or `destroyed`), `created_turn`, `ended_turn`, `state` (JSON). The unit's position is **not** here: it is the core's `map_occupants` row of kind `unit`. |
| `ord_turns` | `round_id`, `turn_no`, `status` (`open`, `resolving`, `resolved`), `opens_at`, `deadline`, `resolved_at`. Primary key `(round_id, turn_no)`. This row is the lock that serialises a settlement against order writes. |
| `ord_orders` | `round_id`, `turn_no`, `unit_id`, `side_id`, `type` (`hold`, `move`, `support`, or a ruleset's extra type), `place` (a move's target, or the place a support holds or moves into), `from_place` (only for a support of a move: where the supported unit starts), `retreat` (JSON list or null), `extra` (JSON), `revision`, `updated_at`. Primary key `(round_id, turn_no, unit_id)`: one order per unit per turn, replaced in place. |
| `ord_side_orders` | Migration `0003`. `round_id`, `turn_no`, `side_id`, `slot` (1 up), `type` (an extra type with `scope: side`), `place` (or null), `extra` (JSON or null), `revision`, `updated_at`. Primary key `(round_id, turn_no, side_id, slot)`, foreign keys to `ord_turns` and `ord_sides`, both cascading. The orders a side gives as a whole, with no unit to carry them; written, replaced and cleared like `ord_orders`. |
| `ord_results` | `round_id`, `turn_no`, `unit_id`, `start_place`, `end_place` (null if destroyed), `applied` (the order as applied after normalising, JSON; `order` is a reserved word), `outcome`, `detail` (JSON). What happened to each unit, and the source for reports and replays. |
| `ord_events` | `event_id`, `round_id`, `turn_no`, `kind` (`move`, `bounce`, `standoff`, `dislodge`, `retreat`, `destroy`, `cut`, `void`, and `create` and `remove` for the units the settle hook added or took away), `place_a`, `place_b`, `actors` (JSON side ids), `detail` (JSON). The record of what happened, from which each side's report is cut. |
| `ord_reports` | `side_id`, `turn_no`, `round_id`, `body` (JSON), `created_at`. Primary key `(side_id, turn_no)`. |
| `ord_control` | `round_id`, `place_key`, `side_id` (nullable), `since_turn`. Made by migration `0001` and cleared with the round, but the engine neither reads nor writes it: who holds a place is answered by the ruleset's `placeOwners()` hook from the side values it keeps ([Who holds a place](#who-holds-a-place)). It is there for a ruleset class that wants a table for claims of its own. |

The core's tables are used as they are: `rounds`, `news`, `messages`, `users`, and the map's `maps`, `map_places`,
`map_links`, `map_occupants` and `map_seen`. Positions are the only family data that lives in a core table, and only
because the core's map is meant to be the one place that knows where things stand.

**One transaction per settlement.** The task settles one turn like this, and a failure anywhere rolls back the whole turn,
so a turn is never half-applied (the project's rule for every turn or action):

1. `SELECT ... FOR UPDATE` on the turn's `ord_turns` row; stop if it is not `open` or not yet due.
2. Read the board (`MapStore::places()`, `links()`, `occupants()` of kind `unit`), the units and the turn's orders.
3. Run the `Resolver`.
4. Write `ord_results` and `ord_events`; move units with `GameMap::put()`, remove destroyed ones with
   `GameMap::vacate()` and mark them in `ord_units`.
5. Update each side's idle count and status.
6. Run the ruleset's `settle` and apply what it asks for (new values for sides, units taken away, units added); work out the scores and ask its `roundEnd`.
7. Mark the turn `resolved` and open the next with its deadline (unless the round is closing).
8. Build and store the reports (they quote the next deadline, which is why they come after the next turn is opened), post the
   news, and fire `orders.resolved` and `round.daily` for modules, whose listeners run inside the transaction, as the core's
   hooks always do.

Order writes take the same row with `SELECT ... FOR UPDATE`, so a write and a settlement never overlap and the settlement waits
for a writer that is already in (two writers of different sides queue behind each other for the few milliseconds one write
takes; this was `FOR SHARE` in the sketch, and `FOR UPDATE` was chosen so the turn's status and deadline cannot change
under a writer on any engine setting), check that the turn is `open` and the deadline has not passed, then upsert one row per order. A request that writes several
orders (`set_orders`) does so in one transaction, so a bad order refuses the lot and the old orders stay.

## API

The family answers through the core's API ([API.md](API.md)): its state through `FamilyGame::apiState()` (shown in
`GET /api/v1/me`), its lists through `apiLists()` (`GET /api/v1/{name}`) and its actions through `apiActions()`
(`POST /api/v1/actions/{name}`, with the same tokens, limits and `Idempotency-Key` support as the empire family's). The
map is the core's `GET /api/v1/map`, with the units as occupants, under the fog the family gives it.

**Reading**

| Call | Answers |
|------|---------|
| `GET /api/v1/me` | As in the core, with the player's `side` in the running round (null before joining): `side_id`, `name`, `seat`, `status` (`active`, `dormant` or `out`), `score`, `rank`, `units` (each `unit_id`, `type`, `place`, `power`, `moves`: the places it may move to), the open `turn` (`turn_no`, `deadline`, `seconds_left`, `status`) and the side's own `orders` and `side_orders` for it |
| `GET /api/v1/turn` | The open turn, or null: its `turn_no`, `opens_at`, `deadline`, `seconds_left`, how many of the side's units have an order (`ordered`) and how many it has (`units`) |
| `GET /api/v1/orders` | The side's own orders for the open turn: `orders`, one per unit that has one, and `side_orders`, those it gave as a whole (each with its `slot`, `type`, `place` if any, `extra` if any, `revision` and `updated_at`); never another side's |
| `GET /api/v1/reports` | The side's reports, newest first: `turn_no`, `resolved_at` and a summary (counts of moved, bounced, dislodged, destroyed) |
| `GET /api/v1/reports/{turn}` | One full report as described under [The turn report](#the-turn-report): `orders` (with outcomes), `seen` (events), `board`, `notes`, `score`, `rank` and `next_deadline`. An unknown turn is `no_such_turn` |
| `GET /api/v1/rankings` | As the core's, with the side's `status` among the columns |
| `GET /api/v1/map` | The core's map. A side sees its own units and what its fog shows; there is no `you` place, since a side stands in many. In a game whose ruleset says who holds a place, each place also has a `holder` ([Who holds a place](#who-holds-a-place)) |

**Actions**

| Action | Parameters | Does |
|--------|------------|------|
| `join` | `name`, `seat` (when the ruleset has seats) or `choices` | Join the running round as a new side; the ruleset's `startSide()` makes its units, and the side is scored with `score()` at once, so it never shows 0 for want of a settled turn. Refused with `join_closed`, `seat_taken`, `no_such_seat` or `already_joined`. |
| `set_order` | `unit`, `type`, and as the type reads them: `to`, `at`, `from`, `retreat` | Write or replace one order. Answers the order as stored. An order of a ruleset's own type names its place in `to` or `at` as its `place` setting says (see [Orders given to a unit that the ruleset adds](#orders-given-to-a-unit-that-the-ruleset-adds)). |
| `set_orders` | `orders` (a list of the objects above) | Write or replace several in one transaction: all of them or none. Units not named keep their current orders. |
| `clear_order` | `unit` | Take a unit's order back, so it holds |
| `clear_orders` | none | Clear every order of the open turn, those of its units and those it gave as a whole |
| `set_side_order` | `type`, `place`, `extra`, `slot` (the last three optional) | Give an order of a side-scoped type, or replace the one in `slot`. Answers the order as stored, with its `slot`. See [Orders a side gives without a unit](#orders-a-side-gives-without-a-unit). |
| `clear_side_order` | `slot` | Take back the side's order in a slot. Answers `cleared`: 1, or 0 when the slot was empty |
| `rename_unit` | `unit`, `name` | Give a unit a name, if the ruleset allows it |

Refusals use the core's shape (a key and a message). The keys: `no_side`, `side_out`, `turn_closed`, `not_your_unit`,
`unit_gone`, `bad_order`, `bad_place`, `not_adjacent`, `blocked_terrain`, `cannot_move`, `support_off`, `too_many_choices`,
`too_many_orders`, `place_needed` and `no_such_turn`. Orders for a turn that is closed or settling are always refused; there is no way to write an order for a
future turn.

**Pages.** `/orders` lists the side's units, each with a plain form (order type, then a place chosen from the places it
may reach) that works without scripts, with a section of the same kind for the orders the side gives as a whole (a form for each side type, a place chosen from the whole map, and a button to take each order back), and the Map page offers the same through its places; `/reports` and `/reports/{turn}`
show the reports. The ruleset's `paths` section may rename them, as for the other families. For the admin, the turn page shows the
open turn and its deadline, lets an admin move the deadline, and shows how many sides have written orders (a count and the
names of sides that have not, never their orders).

## Rulesets

The first add-on for the family is **Once A Day Dynasty**, a sealed-order game of rival dynasties on a map of domains.
It is a working first game for the engine rather than a faithful copy of anything: each dynasty starts with a few units
on its home places; once a day every dynasty writes a hold, move or support for each unit; the map's places are worth
something to whoever stands on them last, which gives the sides a reason to fight over them; and a dynasty that ends the
round holding the most wins. Beyond the engine's four orders it needs only two ideas from the ruleset side: that holding
a place gives a side the right to raise a unit next turn, and that losing places costs units. Both are `settle` rules
and a small extra order type, so the game is mostly a `config.php` (the map, the terrain, the unit type and its power,
the turn hour) plus a short class. All its names, places and text are written new, and the numbers are chosen when the
game is balanced, not here.

It lives in the add-ons repository, [Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules), as
`rulesets/orders/<key>`, with its own README and a version that names the engine it needs (`^0.7`). It is built on top of the
released family, in its own releases, and it is the family's first bot round: computer players (the core's framework, `ComputerPlayers`
and `ComputerStrategy`, with the family's own host and strategy, see [Computer players](#computer-players)) can fill empty seats and
play a simulated month before a real round. The hooks that game needed came in after phase 4: the settle hook that acts, orders a side gives
without a unit, a minimum of sides before a win, who holds a place, and beaten sides.

The engine ships its own small game for the family, **Reedmere** (`rulesets/reedmere`, a config with painted pictures and no class), the way Hearthvale is the Empire
family's demo, and a server that switches to the family starts with it (`Rulesets::FAMILY_DEMOS`, offered on the admin dashboard's Game family card).
It is a river delta of eight columns by six rows, with reed beds, fen, low hills, a wide channel and staithes (landing stages) where the stream is
shallow: one beside each fen-house and a block of four in the middle, the only place the river can be crossed on foot. Four fen-houses each begin with a
watchtower, a warband and a reed barge. Warbands walk the land and the staithes, barges pole the channel and the
staithes, and a tower never leaves its hill. Turns are settled once a day at 20:00 UTC with orders closing ten minutes before, support may help a rival's
unit, a pushed-out unit retreats, a side that is silent for three turns goes dormant and drops out four turns after that, a side sees two steps around its
units and keeps what it has seen, and each unit standing is worth ten points. It is a
demo, so it uses only what the config offers: the family's own scoring counts units and nothing else, and ground held would need a class
of its own. Its `computer` section says the staithes are the ground worth holding.

The test ruleset of phase 1 is `orderstest` (`tests/rulesets/orders.php`), with made-up numbers: a 4 by 3 grid of plains,
hills and a lake, three unit types and two seats. It lives under `tests/` so the installer never offers it, and, like the
empire family's `test`, `Rulesets::load('orderstest')` reads it and no listing shows it, unless a family has no package at all (the
family switch then falls back to it, labelled as a test game); the Orders tests run on it, and a test server may run it with `game.ruleset` set to
`orderstest`.

## Computer players

A computer player is an account the game plays itself ([#333](https://github.com/Dragonsys/realmforge/issues/333)). The framework is the core's
(`Core\ComputerPlayers`, the admin's Computer players page, the target count and the mix of personalities and difficulties, the daily rhythm,
churn and the optional language-model driver, all described in [CORE_SPEC.md](CORE_SPEC.md#computer-players)); the family supplies the three
things the core cannot know: a host, a strategy and a call before the lock. `Orders\Game::computers()` answers the service, and the family's
scheduler registers two tasks for it, `computer_orders` and `computer_players`.

**The host** (`Orders\Computer\OrdersHost`, a `Core\ComputerHost`). A computer joins through the `join` action a person uses: in a seats
game it picks a free seat by chance and takes the seat's own name, in a spawned game it gives its side a made-up name (the ruleset's
`computer.names.sides` add words). A round that is over or full refuses it as it refuses a person (`join_closed`), the wake reports
`no_empire` and tries again later, and a seat that a person holds is never taken. Retiring a computer (the admin's Remove, a lowered target)
sets its side `out` (`SideStore::retire()`), as a long silence does: its units stay where they stand and its seat stays taken for the rest of
the round, since a seat never frees within a round. Every move goes through `computerPlay()`, which runs the order call in one transaction
and takes it back with `computer_ends_round` if the round was closed inside it. Nothing a player's own calls do closes an Orders round (only
the settlement does), so the guard matters for a ruleset's hooks, but it holds for every move the strategy and the model make.

**What it sees.** The view a strategy or a model is given is what the player's own pages and API show: the open turn, the side with its units (each
with the places it may reach), its own orders for the turn, the map through the side's fog (`GameMap::view()` with the side's viewer), the public
rankings and the counts of its newest report. A rival unit shows only the name its owner gave it, and a rival's kind is taken from the name
only when the name is exactly one unit type's own, so a renamed unit is a unit of unknown strength. No other side's orders, units out of sight
or hidden state is anywhere in it, and a test checks that the view does not change when other sides write orders.

**The strategy** (`Orders\Computer\OrdersStrategy`, planned by `OrdersPlan` on a `Picture` of the board). Each wake writes the orders still missing
for the open turn, one call to `set_order` for every unit, and never changes an order already written, so a second wake the same turn only fills
gaps. The plan runs in this order:

1. Attacks: a unit that can enter a place a visible rival holds, when its strength with the backing of neighbours that cannot be cut beats what the
   rival holds with and what could join it. The attacks possible are weighed together and the one the units can win goes first (valued ground first
   among those, then the one with most to spare), with a spare backer for a player who judges soundly. Once one is mounted, a second is added only
   if the units left can win it as well, so the force is not split into several weak attacks (a player who misjudges still gambles on a short-handed
   attack, but only when nothing better was mounted).
2. Moves toward ground: where the ruleset says who holds a place (`Picture::$owners`), a valued place the side holds is not a destination, and is
   defended instead (a unit standing on it stays, and another may step in) when a rival next to it could take it; valued ground that is unheld or
   held by a rival is a goal. Every place the side does not hold yet pulls a little, so units spread outward from home. A rival it chases and the
   middle of the map pull as well: a grid or hex map has a middle, a graph has none, so there the goal is its most connected place (the known place
   with the fewest steps to the rest, for the terrain the unit may enter). A unit never moves onto a place a rival could push it out of unless the
   player is careless, and never into a place of its own side that stays held.
3. Supports for its own holds that rivals could push out. Then units that only hold, with nothing threatened where they stand, lend their support to
   an attack of their side that they stand next to (one that still needs backers first, then the more valued ground): the personality's `rally` says
   how readily. Then, where the ruleset lets a unit support another side's, a unit backs the weaker side against the leader.
4. The ruleset's own orders where its hints give a weight, and the fall-back list for every order where `resolution.dislodged` is `retreat` (safest
   first, the first choices spread over its units).

The personality sets how willing it is to attack, spread, back, rally and balance; the difficulty sets how often it misjudges (a unit then holds or
goes anywhere it can, and lends less often), how many fall-back places it lists and how carefully it counts what rivals could bring. All of it is dice
from the context's random source, so the same board and dice give the same orders. A refused order is not asked for again in the session: its unit
holds and the units that were to back its move hold with it. These goals and weights are the strategy's own (`OrdersPlan`'s constants and
`OrdersStrategy::TEMPER`); a ruleset steers them through `computer.values` and `computer.aggression`.

**Timing** (`Orders\Computer\LastCall`, the task `computer_orders`). The core's daily rhythm knows nothing of a deadline, but a side that is silent
at the lock loses its turn and drifts toward dormant. So in the last stretch before orders lock (it ends where orders lock, `turns.lock_seconds` before the
deadline, and lasts a twelfth of the turn's length, but never less than five minutes or more than two hours) the task wakes every computer that has fewer
orders than units and has not been woken in that stretch, whatever its play hours say (a player the model plays is queued for the worker instead). A
computer that wrote at least one order is not idle for the turn.

**The model.** `computerLlmActions()` offers `set_order`, `clear_order`, `set_side_order` and `clear_side_order`. The prompts are the shared ones with
Orders versions of `rules.txt` and `persona.txt` in `resources/prompts/computer/orders/`, and the model is shown the same view the strategy reads.
Orders have no player messages, so a computer never answers any.

## Build phases

Each phase ends with passing tests (`php tests/run.php`, in WSL as the project's notes say) and a clean `dev`. The GitHub
issues are the milestone's feature issues, each marked "Part of #239".

1. **The family contract and a test ruleset** ([#246](https://github.com/Dragonsys/realmforge/issues/246)).
   `OrdersRulesetInterface`, `ConfigOrdersRuleset`, `OrdersRulesetSchema`; `OrdersFamily` in `config/families.php` and a
   `Game` that answers `FamilyGame` for the core's pages; migration `0001` with the tables above; the core's two
   additions (the `unit` occupant kind, and a viewer made of several things); the adapters to the core (rounds through
   `RoundHooks`, the map, news, rankings and the scheduler task that opens and closes turns at the fixed hour, which in
   this phase settles every turn as "everything holds"); the clock arithmetic with its tests; the `orderstest` ruleset.
   *Built* (the settlement was filled in by phase 3). A few things came out differently from the sketch. The player's page is served at `/orders`, but the core
   still links to `/empire` in places no family can change (the home page's button, the notice in the layout, and the bar's
   "My empire" entry), so the family answers `/empire` with a 301 to its own page and replaces the bar's entry with an
   Orders link. A settlement posts public news, fires `orders.resolved` (and `round.daily` for day-long turns) and opens the
   next turn; the ruleset's `settle` and `roundEnd` hooks were left for phase 3. A round started as a season, with a
   goal or with round modifiers is refused with the usual `bad_round_*` errors, since the family has none of those yet. The
   messages pages (`/messages`) are still the empire family's own routes, so an Orders game has no inbox until they move
   into the core; `messages()` is read from the ruleset but nothing uses it yet.
2. **Sealed orders per unit until the deadline** ([#247](https://github.com/Dragonsys/realmforge/issues/247)).
   Joining, units, `OrderBook`, the two-step checking, sealing under every route that could leak (pages, API, modules, admin),
   the deadline and lock, idle counting and the dormant status, the order page and the API's reading and writing calls. Every
   order change is one transaction.
   *Built.* Differences from the sketch:
   - The write path locks the turn row `FOR UPDATE` (see the data model), not `FOR SHARE`.
   - A support's place is checked against the terrain the *supporter's* type may enter, so a tower on hills that is allowed to
     support can name only places it could stand on; a support move's `from` must be next to `to` and differ from the
     supporter's own place. Naming the unit's own place is `bad_place`. A place that is empty or occupied is never a reason to refuse.
   - A `retreat` list on a ruleset whose dislodged units are destroyed is `bad_order`; more choices than `max_choices` is
     `too_many_choices`; a repeated place or two orders for one unit in a request is `bad_order`. Writing the same order again
     changes nothing (the revision and time stay).
   - Idle counting runs at settlement. `idle_turns` counts turns with no order row; a side is `dormant` at `idle.dormant_after`
     and `out` `idle.out_after` turns after that (both off by default). A side that joined after the turn opened is not counted
     for it. Any written order makes a dormant side active at once and resets the count; an out side is refused with
     `side_out` and keeps its units on the map. Orders are kept per turn and never carry over.
   - New ruleset key `sides.rename_units` (default false) allows `rename_unit`; the action is refused with `not_allowed` otherwise.
   - Migration `0002_side_names.sql` makes a side's name unique within a round (compared without case), since the names show on
     the rankings and the news. Joining checks the name first and answers `side_name_taken` or `bad_side_name`.
   - `join` refuses in this order: `already_joined`, `no_such_seat`, `bad_side_name`, `join_closed` (the round is over or
     has no open turn, or `why: full` at `sides.max`), `seat_taken`, `side_name_taken`. A late joiner's units are created for the open turn.
   - The page form offers hold, move, support hold and support move; an extra order type of a ruleset was API-only at this point (the page offers a unit's extra types since [#351](https://github.com/Dragonsys/realmforge/issues/351), see [Orders given to a unit that the ruleset adds](#orders-given-to-a-unit-that-the-ruleset-adds)).
   - The core's `GameMap` gained `placeNames()`, so the order page can name places without opening the whole map view.
   - For the admin, this phase gives the numbers only (`Game::turnProgress()`: sides, how many have written, and the names of those
     who have not); the admin's turn page itself is phase 4.
3. **Resolve all orders at once** ([#248](https://github.com/Dragonsys/realmforge/issues/248)).
   `Resolver`, `Board`, `Order` and `Outcome`, with a test for every rule and every case in the list above; the wiring of the
   task to run the settlement in one transaction with the `settle` and `roundEnd` hooks; the retreat rule as the last step
   of the phase (dislodged units are simply destroyed until then). This phase is where most of the effort is.
   *Built.* `Resolver::resolve(Board $board, array $orders, ?ResolveRules $rules = null): Outcome` is pure, as planned, and
   follows the steps above. It reads `Order` values and answers with an `Outcome` that holds a `UnitResult` for every unit
   (where it started and ended, the order as applied, how it went, and the reason when its order was normalised). Each step is a
   small internal class: `OrderNormaliser` (step 1), `SupportMap` (step 2), `MoveSolver` (steps 3 to 5), `Movement` (who ended
   where) and `Dislodgement` (the retreat rule, built last). Some things came out differently from the sketch:
   - The resolver takes a third argument, `ResolveRules`, for the three things a ruleset changes: whether support exists
     (`orders.support.enabled`), whether it may help another side's unit (`orders.support.foreign`, so a foreign support is
     void when it is off), and `resolution.dislodged` with `resolution.retreat.max_choices`. No new config key was needed.
   - `Board` gained `types` (unit type => whether it moves and the terrain it may enter), since step 1 has to check both
     against the real board. A type that is not listed may move and may enter anything.
   - The reasons an order becomes a hold are `cannot_move`, `bad_place` (no such place, or the unit's own), `not_adjacent`,
     `blocked_terrain`, `bad_order` (a shape that is neither a hold, a move nor one of the two supports), `support_off` and
     `unknown_order` (an extra type of the ruleset, which the resolver does not know and holds; the reason is now called `extra_order`
     and the `settle` hook is given those orders, see [After phase 4](#after-phase-4-the-settle-hook-can-act)). A unit with no order holds with no reason.
   - A place counts as a standoff when it ended empty and at least two moves aimed at it with the same highest block
     strength. The clash rule for retreats is played in rounds: every unit picks its first usable choice, the units that
     picked the same place all move on to their next one together, and that repeats until nobody clashes. A place that
     two units clashed over is not closed to a third unit that reaches it later, only to the units that picked it at the same
     moment.
   - A unit that falls back counts in `TurnOutcome::$moved` (its place before the turn and the one it fell back to), and
     `settle()` and `roundEnd()` get the board as it stands after the moves, with the destroyed units gone. After `settle()`,
     each side's score is worked out with the ruleset's `score()` and stored, so the rankings follow the game (a side is scored once already when it joins, and a round that ends before its first settlement scores its sides before the results are cut).
   - The settlement is `Settlement`, called from `TurnService::settle()` inside its one transaction: it reads the board and the
     turn's orders, resolves them, writes one `ord_results` row for each unit (`applied` is the order after normalising, and
     `detail` holds the reason, the strengths, the support state and whether a unit was pushed out and by whom), moves the
     survivors with `GameMap::put()`, removes the destroyed with `GameMap::vacate()` and marks them in `ord_units`, then calls
     `settle()` (with a `Random` seeded from the round and the turn number, its news posted), the scores and `roundEnd()`.
     The idle counts are taken between the moves and the hooks. A failure anywhere, including in a ruleset's hook, rolls the
     whole turn back. A turn's orders are not copied anywhere: they stay in `ord_orders` under their turn number.
   - A ruleset that ends the round closes it with `RoundService::close()` inside the settlement, and `TurnService::run()`
     calls `RoundService::endDue()` once the transaction has committed, since ending a round clears its play data.
   - `ord_events` and the notes of `settle()` are not written yet; phase 4 writes them. No migration was needed.
4. **A turn report per player** ([#249](https://github.com/Dragonsys/realmforge/issues/249)).
   `ReportService`, events, fog filtering, the report pages and API calls, the news items, the admin's turn tools, and the
   reports kept for the round.
   *Built.* A turn is cut into events, each side gets a stored report of it, and players and the admin can read them. Differences
   from the sketch:
   - The events are cut by `TurnEvents::cut()`, which is pure and works from the resolver's outcome alone, and `Settlement` writes
     them to `ord_events` before it moves the units. The kinds are `move`, `bounce`, `standoff`, `cut`, `void`, `dislodge`,
     `retreat` and `destroy`. A bounce names the unit that ended on the target place as its blocker (if there is one), a standoff
     is one event for the place and not one for each mover, and a dislodgement is followed by a `retreat` or a `destroy`. The
     `detail` column holds the unit ids involved, which the report builder needs and the table's other columns do not.
   - What each side could see is worked out at settlement: once before the units move (the start of the turn) and once after
     (the end), from `GameMap::sight()` over the units the side has at that moment. Without fog everything is visible.
   - The report is built by `ReportBuilder` and stored as JSON, with no English in it: place keys, unit types, side names and
     language keys. `ReportWords` words it for the pages, from the `report.*` keys in `lang/engine/en.php`, so a ruleset can
     reword any of it. The notes of the `settle` hook are stored under `notes` and worded from `report.note.<key>`.
   - In a report, `seen` leaves out the events whose parties are all the side's own units, since its `orders` already tell those,
     and leaves out `void` events altogether (a void support shows up in the supporter's own entry). The summary counts what the
     side can see: moves, bounces (a bounce or a standoff), units pushed out and units destroyed.
   - The reports are built after the next turn is opened, so that they can quote its deadline; that moved steps 7 and 8 of the
     settlement around (see above). The public news item of the turn (`orders_turn_settled`) is unchanged and is posted even when
     the settlement closes the round. Each side also gets a news item of its own, `orders_report`, which is not public and which
     the Reports page lists with a link.
   - The pages are `/reports` (the list, with a count of moves, bounces, pushed-out and destroyed units for each turn, and the
     side's own news) and `/reports/{turn}`. They read the signed-in player's own side and nothing else, so no address can show
     another side's report, and a missing turn is a 404. Both can be renamed through `paths.reports`, and the orders page and the
     navigation link to them.
   - The API's `GET /api/v1/reports` answers `{"reports": [...]}` and `GET /api/v1/reports/{turn}` the report itself. To allow the
     turn in the address, an `apiLists()` name may now end in placeholders, written `reports/{turn}`; their values are passed to
     the handler after the user id and the query.
   - The admin's page is `/admin/turn`, for the gamemaster role. The core has no knowledge of any family, so a family adds admin
     pages through the new `FamilyAdminPages` interface (a link list and the routes, handed an `AdminWeb` with the pieces a page
     needs); `Game` implements it. Moving the deadline is `TurnService::moveDeadline()`: one transaction, refused when there is no
     open turn (`no_open_turn`), when the time has passed (`deadline_past`) or when it falls on or after the round's end
     (`deadline_after_round`), and written to the admin log as `turn.deadline`. The form takes UTC, as `2027-01-05 20:00`.
   - `Lang::LITERAL` gained `who` and `Who`, so the words a report builds for a party are not changed by the language filter.
   - Reports stay in `ord_reports` for the round (`reports.keep: round`) and go with the rest of the play data when the round is
     purged. Keeping them for a replay is still an open question.
   - No migration was needed, and no new ruleset key: `reports.reveal` and `reports.keep` were already in the schema.
5. **After 0.7.0.** The Once A Day Dynasty add-on (its own issues, in rf-modules), a bot round on it, and then the open questions
   that need a game to answer them.

### After phase 4: the settle hook can act

Phase 3 let the `settle` hook see what happened in a turn but not act on it: it was given no sides, its extra orders never
reached it, and what it returned was only news and notes. The first ruleset that needs to raise units, keep a count for
each side or take things away from one ([#324](https://github.com/Dragonsys/realmforge/issues/324)) could not be written
like that, so the contract was changed to read as follows. The family had not been released yet, so the interface changed in place.

- `settle(TurnOutcome $outcome, Board $board, Random $random, array $sides)` gets a fourth argument, a `list<SideState>` of every side
  of the round whatever its status, lowest id first. A `SideState` is `sideId`, `name`, `status`, `units` (how many are in play now,
  after the moves), `state` (the values the ruleset keeps for the side, decoded from `ord_sides.state`) and `seat` (the seat's key,
  or null for a spawned side). `score()` and `roundEnd()` get the same class, now with the seat too.
- `TurnOutcome::$orders` lists the turn's orders of the ruleset's own (extra) types, lowest unit id first, each as
  `{unit, side, type, place, from, extra}`: the unit it was given to, that unit's side, the type, the place it names (what the
  player sent as `to` or `at`, or null), `from` (or null) and the decoded `extra` values. The engine still holds those units in
  place while it settles the moves, and says so in the unit's result: the reason is now `extra_order` (it was `unknown_order`),
  so a report tells the player the unit held its place for the moves and that the game's own rules deal with the order.
- `SettleResult` gained `states`, `create` and `remove`, all optional. `states` is `side id => the side's new values`, which replace the
  stored ones as a whole (an empty array stores `{}`). `create` is a list of `{side, type, place, name?}`, and `remove` a list of unit
  ids. The settlement applies them in the same transaction right after the hook returns, before the sides are scored and `roundEnd()` is
  asked: first the values, then the units taken off the board, then the new ones, so a new unit may take the place a removed one
  leaves. A removed unit goes the way a destroyed one does (off the map, `destroyed`, `ended_turn` the turn just settled). A new unit
  is made by `UnitService::create()`, the path a joining side's units take, with `created_turn` the turn after the one that made
  it, so it can be ordered at once, and it is not part of the turn that made it (it has no row in `ord_results`).
- A request the settlement cannot carry out throws `InvalidSettleResult` and the whole turn is rolled back, results, events, reports,
  moves and all, and tried again at the next run: an unknown side, unit type or place, a type on terrain it may not enter, a place
  where a unit stands (or one that an earlier request of the same answer takes), a side over the `limit` of a unit type, a name a
  unit may not have, a unit that is not in play (or named twice), and values that are a list, cannot be encoded as JSON or are too
  big for the column.
- The turn report lists the units added to a side or taken from it as `changes`, always, whatever the fog. Other sides see them
  as events, `create` and `remove`, under the usual rules (a side sees the event if it saw the place at the start or the end of
  the turn; the summary counts, which are about movement, do not change). The events are written to `ord_events` after the
  movement's own, taken-off first, and are worded from `report.event.create`, `report.event.remove`, `report.change.create` and
  `report.change.remove`, which a ruleset may reword. The sides' sight at the end of the turn is worked out again once the units have
  changed, so a new unit sees around it.
- `checkOrder()`'s `BoardView` now says who is writing: `side`, `seat` and `state` of the writer's own side.
- New ruleset key `rankings.tiebreak`: `units` (the default, as the rankings always were) puts the side with more units in play first among equal
  scores, and `none` ranks them by who joined first (since [#337](https://github.com/Dragonsys/realmforge/issues/337) equal sides share a rank instead). It decides the rankings page, the API, the rank in the reports and the order of the final standings.
- Refusals of an order that name a place (`bad_place`, `not_adjacent`, `blocked_terrain`) are worded with the place's name, as
  the map shows it, and not its key. The refusal's parameters keep `place` (the key as the player wrote it) and add `place_name`
  (the name; the key itself for a place the map does not have), so the API's `error` and `message` are unchanged in shape. The language
  keys use `{place_name}`, which `Lang` prints as given, and the refusal of a ruleset's own `checkOrder()` gets the same two
  parameters when the order names a place.
- Orders that belong to a side or to a place rather than to a unit came afterwards, in [#326](https://github.com/Dragonsys/realmforge/issues/326); see below.

### After phase 4: orders a side gives without a unit

Built for [#326](https://github.com/Dragonsys/realmforge/issues/326); the design is under
[Orders a side gives without a unit](#orders-a-side-gives-without-a-unit). The family had not been released yet, so what it changed was changed in place.

- `orders.extra` takes a list of settings (`type`, `scope`, `place`, `per_turn`) as well as a plain key. `OrdersRulesetInterface` gains
  `sideOrders()`, `type => {place, per_turn}` for the side-scoped types; `orderTypes()` still lists every extra type, of both scopes.
- Migration `0003_side_orders.sql` adds `ord_side_orders` (and `SideStore::purge()` clears it, children first).
- `OrderBook::setSide()`, `clearSide()` and `sideOrdersOf()` write, take back and read them; `clearAll()` takes back both kinds. The API gets
  `set_side_order` and `clear_side_order`, and `GET /api/v1/orders` and the side in `GET /api/v1/me` carry `side_orders`. The order page
  has a section with a form for each side type, and a new route, `POST /orders/side-order`, which the `paths` section may rename.
- `TurnOutcome::$orders` entries are now `{unit:?int, side, type, place, from, extra, slot:?int}`: `slot` is null for an order given to a
  unit, and an order a side gave as a whole has `unit` null and `from` null. They come after the orders of units.
- The report body has `side_orders` (the side's own, with `slot`, `type`, `place` and `extra`), shown on the report page under
  "Orders of your side" and worded from `report.side_ordered` and `orders.is_side` / `orders.is_side_at`.
- The hook `orders.set` has a new key, `slots`, always present (empty when only units changed).
- Two refusals are new: `too_many_orders` (with `max`) and `place_needed`. Missing a place is not `bad_place` as first sketched, since that
  wording names the place that was refused and there is none to name.
- The slot numbers are shared by all of a side's orders of this kind (the key is `(round_id, turn_no, side_id, slot)`), while `per_turn`
  counts each type on its own.
- `ConfigOrdersRuleset::checkOrder()` accepts a side order with no values of its own, so a ruleset with no class can use the feature; every
  other extra order was still refused until a class checked it (a unit's order with a `place` setting is accepted too since [#351](https://github.com/Dragonsys/realmforge/issues/351)).
- `orderstest` declares `muster` (a place is needed, two a turn).

### After phase 4: computer players

Built for [#333](https://github.com/Dragonsys/realmforge/issues/333); the design is under [Computer players](#computer-players).

- `OrdersRulesetInterface` gains `computer()` (hints; `ConfigOrdersRuleset` reads the optional `computer` section and `OrdersRulesetSchema` checks it).
- `Orders\Game::computers()` answers the service instead of `null`; `schedule()` registers `computer_orders` and `computer_players`. `SideStore::retire()` is new.
- The core's `LlmPrompts` takes a prompt folder, personality notes and a name for what the player runs per family, `LlmStrategy` reads a `side` view as it
  reads an `empire`, and `LlmTools` takes lists (`retreat`) and maps (`extra`). The admin page and the disclosure line say "side" for an Orders game.
- Reedmere gained a `computer` section (its version 1.2.0).

### After phase 4: ties and the fewest sides

Built for [#337](https://github.com/Dragonsys/realmforge/issues/337); the design is under [Ties and shared places](#ties-and-shared-places).

- `sides.min_to_win` (default 2, `ConfigOrdersRuleset::MIN_TO_WIN`) is part of `OrdersRulesetInterface::sides()`; `Settlement::conclude()` skips
  `roundEnd()` while `SideStore::countInPlay()` is below it. `OrdersRulesetSchema` checks it against the seats and `sides.max`. Reedmere keeps the
  default.
- `SideStore::rankings()` and `standings()` give sides that are level the same `rank`; `RoundRules` hands that rank to the core.
- The core's `RoundHooks` standings and honours may carry `rank`; `RoundService::end()` stores it (migration `core/0023_shared_places` widens the
  key of `round_results`), news says `placed.shared` with `others`, and `round.ended` carries `shared`.
- `rankings.tiebreak: none` now means equal scores are level; it used to rank them by who joined first.

### After phase 4: who holds a place

Built for [#338](https://github.com/Dragonsys/realmforge/issues/338); the design is under [Who holds a place](#who-holds-a-place).

- `OrdersRulesetInterface` gains `placeOwners(Board $board, array $sides): array`, answering `place key => side id`; `ConfigOrdersRuleset` answers
  `[]`. `Settlement::board()` is public so the check can read the board the way a settlement does, and `Orders\PlaceOwners` wraps the hook.
- The core's `MapHooks` gains `holders`, which `Orders\Game` supplies only for a ruleset whose class overrides the hook. `GameMap::view()` gives
  each place a `holder` when it is there, and the Map page's drawing, list, details and key show it (`MapDrawing` cells have `held`, the colour
  of the holder). The engine's lang file has the four new `map.held_*` and `map.holder` keys, and `site.css` the `.map-held` rule.
- `OrdersHost::mapOf()` passes each place's `owner`, and `Picture` keeps them in `$owners`. Reedmere has nothing to hold, so it does not use the hook.

### After phase 4: beaten sides

Built for [#343](https://github.com/Dragonsys/realmforge/issues/343); the design is under [Beaten sides](#beaten-sides).

- `OrdersRulesetInterface` gains `beaten(SideState $side, Board $board): bool`; `ConfigOrdersRuleset` answers `false`, so a ruleset that does not
  override it is settled exactly as before. `Settlement::conclude()` asks it for each side not out once the settle hook's changes and news are
  in, puts a side it names out through `SideStore::retire()` and posts `news.orders_beaten`, and adds a `beaten` note to the side's report
  notes (`report.note.beaten`), all before the scores are kept and before `min_to_win` and `roundEnd()` are looked at. No migration: a beaten
  side has the status `out`.

### After phase 4: orders of a unit that name a place

Built for [#351](https://github.com/Dragonsys/realmforge/issues/351); the design is under
[Orders given to a unit that the ruleset adds](#orders-given-to-a-unit-that-the-ruleset-adds).

- A unit-scoped extra type takes `place`: `none`, `adjacent` or `any`. `OrdersRulesetInterface` gains `unitOrders()`, and the `OrderBook` checks
  the place of an order of such a type before the ruleset's `checkOrder()` is asked.
- The order page offers each unit's extra types in its Order select, with a second place list for the types that may name any place. The
  form's `place_any` field is read for those and `place` for the types that take a neighbour. A unit's order of a ruleset's own type is worded
  with its place (`orders.is_side_at`), in the page and in the reports.
- A computer player never writes a place a type does not take, and gives a type that needs a place only when it has one to aim at (for
  `adjacent`, one next to the unit).
- `orderstest` declares `rally` (adjacent), `recall` (any) and `disband` (none) for its units.

### After phase 4: narrowing the places an order may name

Built for [#359](https://github.com/Dragonsys/realmforge/issues/359); the design is under
[Narrowing the places an order may name](#narrowing-the-places-an-order-may-name).

- `OrdersRulesetInterface` gains `orderPlaces(BoardView $board, string $type): ?array`; `ConfigOrdersRuleset` answers null, so a ruleset that does
  not override it is offered and played as before.
- `OrderBook::narrowedPlaces()` and `Game::orderPlaces()` ask the hook and check its answer. The orders page draws a list of its own
  (`place_any_<type>`) for each narrowed type of a unit and leaves out an order with no place to name; `OrdersHost::computerView()` carries the
  lists as `order_places`, and `OrdersPlan` picks its place from them.

### After phase 4: wording, the Hall of Fame and the map

Built for [#349](https://github.com/Dragonsys/realmforge/issues/349), [#364](https://github.com/Dragonsys/realmforge/issues/364),
[#365](https://github.com/Dragonsys/realmforge/issues/365) and [#374](https://github.com/Dragonsys/realmforge/issues/374).

- `lang/family/orders.php` reads the core's `term.empire` and `term.empires` as the ruleset's `term.side` and `term.sides`, so the core's pages
  name a side as the game does. The Hall of Fame heads an Orders round's list `hall.side` and words every past round with that round's own
  ruleset (`Lang::forRuleset()`); its final standings leave out the Land column when no side has land. The admin dashboard's round box reads
  `family.orders.round_clears`, and the Computer players, Map and Navigation pages call a side `family.orders.thing` (`Lang::thing()`).
- The Hall of Fame's list of past rounds names the sides that share first place together, with the tag `hall.shared`, and a single winner
  only when `RoundService::leaders()` finds one.
- `Orders\Game` gives the core's `MapHooks` a `locked` closure (the round has a side), so an Orders map cannot be made again once a side
  has joined.

The family shipped in engine version 0.7.0 (a new family and additive core changes, so a minor version), with phases 1 to 4 and everything above
released together, apart from the narrowing of order places, which came with 0.8.0, the Saga family's release. That release also lets
every ruleset word how a round ended on the Hall of Fame ([#366](https://github.com/Dragonsys/realmforge/issues/366)), and Reedmere 1.3.0 does.

## Testing

The rules are the same as for the other families: PHPUnit-style tests in `tests/php/`, every rule tested, every action tested
inside a transaction, a repeatable `Random` for the one place dice may appear. In particular:

- **The resolver is tested without a database**, from boards built in the test, with the cases listed above. Most of the
  family's testing effort belongs here.
- **Privacy tests** try to read another side's open orders through every route: pages, each API call, a module's host, the
  admin panel, the news and the reports of a turn that has not yet been settled.
- **Time tests** with a fixed `Clock`: a deadline passing, a late task, a missed turn that must not be caught up in a burst,
  an order refused at the deadline, two runners at once that settle a turn only once, and a settlement that fails and is
  retried with nothing applied twice.
- **Fog tests** for the reports: a unit seen arriving, an event outside any sight, `explored` memory kept by side.
- **A bot round** per ruleset, to catch runaway rules before a real round: `OrdersComputerPlayersTest` runs four computers through six settled turns of Reedmere, and the same can be done on any ruleset with the admin's target count.

## Open questions

- **Early settlement.** Version 1 has none. If it comes, does a side say "done" explicitly, how do dormant sides count, and
  where does the next deadline fall? The simplest consistent rule is that early settlement moves the next deadline to
  `now + turn length`, but that breaks the "fixed hour".
- **Retreats.** The `retreat` list was built in phase 3, behind `resolution.dislodged`. Whether the first game should use it,
  or ship with `destroy` and see whether players want more, is left to that game.
- **Link weights on a graph.** The resolver ignores them. Should a weight above one mean a move takes several turns?
- **Unit power.** Does a unit's power count when it gives support, so a strong unit adds more than one? In version 1 every
  support adds one, whatever the supporter.
- **Alliances.** The empire family's alliances are not used. Do sides need teams, shared victory, or shared sight? None of
  this is in version 1, and messages are enough for the first game.
- **Fixed seats or spawning.** `sides.mode` allows both, but the first game uses seats. How are unfilled seats handled
  (units that hold, or a round that waits for its sign-ups as a tournament does)? Computer players can fill a seat now, and take it for the rest of the round.
- **Reports after the round.** Archive them for a replay page, or drop them with the rest of the play data?
- **Faster turns.** `length_hours` allows turns of 12 or 6 hours. Is the idle count then in turns or in days?
- **Transport.** Whether and when to build it (see above), and what rule breaks the loops it creates.
- **Admin visibility.** Should an admin ever see sealed orders, for support requests? The plan says no; a ruleset could ask
  for a "view as" tool that logs its use.
