# RealmForge Traders: Design and Build Plan

Status: in build for 0.9.0. Written 2026-12-10; phase 1 (the parity checklist) is done and phase 2 (the universe, and the captain's ship with its turns and travel) is built, as described under [What is built](#what-is-built). Traders is one of RealmForge's engine families beyond the empire games: browser **space trading and combat**
games in the style of Trade Wars 2002 and BlackNova Traders, built on the same core as the Empire and Saga families
([REALMFORGE_PLAN.md](REALMFORGE_PLAN.md), "Game families"). It is a clean-room rewrite ([CLEAN_ROOM.md](CLEAN_ROOM.md)):
it replaces my bnt-enhanced (AGPL, derived from BlackNova Traders) with code that is wholly mine, under
CC BY-NC-SA 4.0 or later, on MariaDB/MySQL.

- [Goals](#goals)
- [Rulesets](#rulesets)
- [Feature parity with bnt-enhanced](#feature-parity-with-bnt-enhanced)
- [Architecture](#architecture)
- [What is built](#what-is-built)
- [Data model](#data-model)
- [Moving players from bnt-enhanced](#moving-players-from-bnt-enhanced)
- [Build phases](#build-phases)
- [Open questions](#open-questions)

## Goals

1. Everything bnt-enhanced does today, rebuilt from specs: no BlackNova Traders or bnt-enhanced code, text or data.
2. Rounds that end, with game modes, map layouts and modifiers as data, so a round is set up in the admin panel.
3. Shared core with the other families: accounts, rounds, news, messages, scheduler, admin, API and modules. Since
   0.4.0 the core also gives the Round settings page, round modifiers, goals and seasons, navigation, layout and
   themes, names for things and the Privacy Policy page. Since 0.5.0 it adds pictures (the `images` section), the map,
   the admin's player editor and admin roles, and since 0.6.0 names for rounds, the paths a ruleset gives its pages
   and the computer players' framework. Since 0.7.0 it also has a game family switch on the admin dashboard, a family's own admin pages
   (`FamilyAdminPages`), a map viewer made of several things and a demo game per family (`Rulesets::FAMILY_DEMOS`; #316 is
   Traders'). Each of these has a family side that Traders answers (`FamilyGame`, including `paths()` and `computers()`).
4. Same stack and rules as the rest of RealmForge: PHP 8.4+, MariaDB 10.11+ / MySQL 8.4+, no framework.

## Rulesets

| Ruleset | Remake of | Working name | Notes |
|---------|-----------|--------------|-------|
| `starlane` | Trade Wars 2002, by way of BlackNova Traders Enhanced Edition (bnt-enhanced) | Starlane Traders | The main game, with every mode and modifier below |
| `frontier` | Planets: The Exploration of Space (Seth Robinson) | Frontier | Exploration rounds: star systems, an exploration modifier, encounters, daily turns |

The engine also ships a small demo ruleset, `emberwake` (Emberwake, the family's entry in `Rulesets::FAMILY_DEMOS`): a frontier cluster of 120 sectors
that grows with the family, so that it always uses every feature built so far. It is a demonstration, not one of the games above.

`frontier` follows my Exploration Rounds design (bnt-enhanced `docs/EXPLORATION_ROUNDS_DESIGN.md`, my
own design, so it may be reused as a design). It could also be a game mode of `starlane` rather than its own ruleset,
which I'll decide when I build it.

## Feature parity with bnt-enhanced

I write the specs for each item from bnt-enhanced's documentation and from play (spec work), never from its code.
Names that come from the original BlackNova Traders (its alien race, its bank, its federation) get new names, while
names I invented for bnt-enhanced may be kept.

**Ships and captains.** Ship classes (scout, merchant, warship, balanced, stealth, detection) each have their own
cargo, combat, escape, starting resources and upgrade limits. There are upgrades and devices, and skills earned through
play (trading, combat, engineering, leadership).

**Travel and trade.** Sectors have real positions and warps, and there is a galaxy map and a navigation computer with
autopilot. Ports and commodities, trading routes and a bank cover the trade side.

**Planets.** Players settle planets, which produce, have defences and run a planet economy on scheduler ticks.

**Combat.** Ships and planets fight, sectors can have defences, and ships can escape or be salvaged.

**Alignment and the law.** A scale from paragon to pirate decides protected space, starbase prices, Wanted status,
fines and police pursuit. Around it sit starbases, new-player protection, contraband and customs, and a public bounty
board that allows anonymous bounties.

**A living galaxy.** NPC factions (traders, police, raiders, free captains) play by the players' rules. An optional
LLM driver for NPCs comes with prompt-injection defences and spend budgets. The core's 0.6.0 computer-player framework
already has a family-neutral driver of this kind (`ComputerLlm`, `LlmTools` and `LlmText`), with limits per session,
player and day, tool calls checked against the game's own action list, and player text cleaned before the model sees
it, so Traders can write its own strategy and host for it rather than a second driver. There is also an NPC news
writer, port rumours that may be true, stale or false, galactic events (plagues, storms, meteor swarms, booms, trade
booms, turn surges) and milestone news with filters.

**Rounds and modes.** Rounds can be won and feed a Hall of Fame. The modes are Standard, Blitz, Citadel Control (king
of the hill), a co-op swarm mode (hive planets, or a last stand against waves), Cold War (a gate or an upgrade race
under a ceasefire), Pirate Havens (infamy or biggest bounty) and Asymmetric Factions. Map layouts are random web,
concentric rings, gauntlet and dead-end tycoon. The modifiers are Living Galaxy, Smuggling, Scarcity, Wreck Fields,
Fuel-Starved and Sudden Death / Ironman. Teams win, and rounds end.

**Running a server.** The admin panel covers the web installer, migrations, universe creation and reset, about 70
gameplay settings, bans, announcements, maintenance mode, performance metrics, and backup and restore. A REST API
reaches every action, with token login and rate limits.

The full checklist is kept in [TRADERS_PARITY.md](TRADERS_PARITY.md) (written in phase 1), with one line per bnt-enhanced feature
giving its spec and its status.

## Architecture

```
src/Core/              shared, including modules
src/Shared/            shared features allowed per family (REALMFORGE_PLAN, "Shared features"): the bank, round
                       pools, daily titles, offers, random events. Traders will register in
                       config/families.php and config/features.php and write adapters: Purse (credits) for
                       the pools and the bank, Ranked and Boons for daily titles, and Roster and Strike for
                       offers and events. Its owners are Owner values of kind ship or player
src/Traders/           the Traders engine
  UniverseService      sectors, links, layouts (generators), regions, protected space
  ShipService          classes, upgrades, devices, cargo, fuel
  TravelService        moves, warp paths, autopilot, turn costs
  TradeService         ports, commodities, prices, regeneration
  PlanetService        settle, produce, defend, economy ticks
  CombatService        ship, planet and sector-defence combat
  LawService           alignment, Wanted, fines, police, bounties, contraband
  NpcService           factions, decision loop, optional LLM driver
  EventService         galactic events, rumours, news writer
  ModeService          game modes, win conditions, modifiers (each a class + config)
src/Traders/Rulesets/  TradersRulesetInterface, ConfigTradersRuleset
database/migrations/traders/   the Traders family's tables
rulesets/starlane/, rulesets/frontier/   packages (docs/RULESETS.md): config.php, src/, migrations/, lang/
```

Game modes and modifiers are pluggable. Each is a small class with config, registered like a module, so new ones can
be added without touching the engine. They reach the admin through the core. The round start form lists a family's
round modifiers, goals and seasons (`FamilyGame::roundModifiers()`, `roundGoals()` and `roundSeasons()`, checked by
`RoundHooks`), a win condition ends the round with `RoundService::close()` and a declared winner, and the Round
settings page shows what `FamilyGame::roundInfo()` returns. The empire family's `Engine\RoundInfo` and its
`round_modifiers`, `round_goals` and `seasons` ruleset sections are the working example, and Traders' modes, layouts
and modifiers (the `ModeService` above) fill the same contracts.

## What is built

**Phase 2, part 1: the universe** ([#260](https://github.com/Dragonsys/realmforge/issues/260), part of #242). The family is registered in
`config/families.php` as `traders`, with `TradersRulesetInterface`, `ConfigTradersRuleset` and `TradersRulesetSchema`. A server switched to a
Traders ruleset gives a working site (home page, rankings, Round settings, the galaxy map and the admin pages); before part 2 nobody could join a round,
since ships came with it.

- **Config.** Two sections, each checked by the schema with a message for every mistake: `universe` (`sectors`, `radius`, `layout`, `extra_links`,
  `max_links`, and the `name` template of a sector) and `zones` (the size of the free-port and conflict zones, and their colours). The defaults are a
  thousand sectors in a disc of 1,000 light-years, two to five extra links for each sector, at most ten links from any sector, and zones of 8 percent
  of the sectors with at least three. Only the `web` layout is accepted; the others come with the round modes in phase 8.
- **The universe.** `UniverseService` makes a round's universe in one transaction, from the game's dice (so a seed gives the same universe): sectors
  numbered 1 to N with sector 1 at the centre of the disc, the chain closed into a loop with extra two-way links added towards nearby sectors, every
  sector reachable from sector 1, and the four zones (open space, Concord Space, the free-port zone and the conflict zone, each of the last two in one
  connected piece). `UniverseGenerator` is pure code, and a ruleset class may replace it through `makeUniverse()`. It runs when the round starts
  (`RoundHooks::roundStarted`), and the admin can make it, or make it again before a ship has joined, on the Universe page.
- **Where the data lives.** The sectors are places of the core's `graph` map, so the galaxy map, the API and the admin's map page work with no code of the
  family's own: a place's key is the sector number, its terrain is its zone, and each link is stored both ways. The family's own table, `tr_sectors`
  (`database/migrations/traders/0001_sectors.sql`), keeps the zone of each sector, which is what the game's rules will ask; there is no `tr_links`,
  because the map holds the links. One-way links cannot be stored on the core's map, so a layout that needs them will add a table of the family's own.
- **The map cap.** The core limits a graph map to 500 places. `MapSpec` takes a higher cap for a family that asks, up to 5,000, and Traders asks for it;
  every other family stays at 500. A graph of more than 150 places is drawn larger, with smaller circles and all its links in one path, and a 2,000-sector
  universe is a page of about 0.85 MB (0.5 MB of it the drawing), which the server makes in about a third of a second.
- **Admin.** The Universe page (`/admin/universe`) shows what the round's universe is and has a button to make it (when the round has none) and one to make
  it again (until a ship stands in it). Each is one transaction and writes the admin log (`universe.create`, `universe.regenerate`) in the same transaction.
  The core's Map page now writes the log too (`map.regenerate`).
- **Rulesets.** `traderstest` (`tests/rulesets/traders.php`) is the made-up ruleset of the tests, and `emberwake` is the demo.

**Phase 2, part 2: the captain's ship** ([#260](https://github.com/Dragonsys/realmforge/issues/260)). A player can now sign up, and the game is playable as far as
flying about and exploring goes. Ship classes, cargo, ports and trade are phase 3.

- **Sign-up and the ship.** `ShipService::create()` gives a player one ship per round, with a name, in sector 1, holding the ruleset's `ship.start_turns`. It
  needs a running, open round with a universe (`Game::signupOpen()`), and a ship in the universe locks it against being made again. The ship is one row
  of `tr_ships` (`database/migrations/traders/0002_ships.sql`), which holds its sector, its turns and where the next tick counts from, its turn multiplier in
  hundredths, the fraction of a turn carried, the turns it has used and its score (the sectors it has explored).
- **Turns.** `Turns` is the arithmetic and touches no database: a ship earns `turns.per_tick` every `turns.tick_minutes`, held at `turns.cap`, and only
  while its captain has been seen in the last `turns.active_days`. Turns are paid lazily: every action on a ship (`ShipTurn::run()`, which is one transaction
  with the ship's row locked) first pays the ticks since the last one, so a captain who comes back after a day gets what was earned and a server that
  was down owes nothing. The bnt-enhanced rule that missed time is caught up at most 24 hours at once existed for a cron job that might not run; here the cap
  is the only limit. The ship's page and the note under every page's header warn from `turns.warn_percent` of the cap (`Turns::status()`); the opt-in inbox
  reminder (player setting `traders.turns_reminder`) is sent by the `traders_reminders` task, once each time the ship fills.
- **Travel.** `TravelService`: `jump()` (along a link, for a turn times the ship's multiplier, with the half-turns carried), `fly()` (free flight, a
  ruleset switch, for `Turns::flight()` turns), `plot()` (the shortest route of at most `travel.max_jumps`, found by `Plotter`, with its true turn cost and no
  change to anything) and `autopilot()` (follows the route one jump at a time in one transaction). The autopilot asks `AutopilotStops` before each jump, and
  running out of turns is the first reason; mines, defences, customs and threatening ships are added to the same list by the phases that build them.
- **Scans and the explored record.** `ScanService::local()` is free and lists the sector's links and the other ships in it; `long()` is a ruleset switch,
  costs `travel.long_range_scan.cost` turns and lists every sector within the reach (nearest first, at most the limit) with its distance in jumps, its zone
  and its link count. `Exploration` writes `tr_explored`, one row per ship and sector, with when it was first and last seen and whether the ship has been there;
  a sector new to a ship is a point of its score. `SectorMap` is how the services read the universe off the core's map.
- **Rankings and the end of a round.** Ships are ranked by sectors explored and then by fewer turns used (`?sort=turns_used` lists the most turns used first);
  `RoundRules` hands the final standings and the Hall of Fame (category `ship`) to the core and clears the ships at the round's end. A reset is the core's: a new
  round makes a new universe, and a captain signs up again in sector 1; accounts, news, the final standings and the Hall of Fame carry over, and ships do not.
  The admin's end-round and start-round safeguards (a confirmation box on the dashboard, the admin log) already serve every family.
- **The galaxy page and the map.** The galaxy page signs a player up, searches for a sector by number (it opens the core's map page on that sector) and links to
  the ship's own sector. The ship's page (`/ship`) and the navigation page (`/navigate`) run every form as the API runs the same action (`FormActions`), and
  the pages need no script. Pan and zoom on the map are not built: the core's map page has no script, and they need one static file of its own.
- **Fog.** `travel.fog: explored` puts the ship on the core's map as an occupant and marks what it has explored as seen there, which the map's `explored` fog
  mode reads; with no fog the ships are not on the map at all.
- **The API.** `TradersApi` (see [API.md](API.md#traders-games)) has `create_ship`, `move`, `free_flight`, `autopilot`, `local_scan`, `long_range_scan` and
  `turns_reminder`, and the reads `ship`, `plot` and `explored`; `GET /api/v1/me` gives the universe, the round, the galactic date and the ship.
- **Rulesets.** The `turns`, `ship` and `travel` sections are in [RULESETS.md](RULESETS.md#the-config-of-a-traders-ruleset). `emberwake` is 0.2.0.

## Data model

Main tables: `tr_sectors`, `tr_links` (not built: the core's map holds the links), `tr_ports`, `tr_port_stock`, `tr_ships`, `tr_ship_upgrades`, `tr_planets`,
`tr_planet_stock`, `tr_defences`, `tr_bounties`, `tr_npcs`, `tr_events`, `tr_rumours`, `tr_modes`
(round mode and modifier state). The bank is the shared `bank` feature. Accounts, rounds, news and messages come
from the core; teams are Traders' own (alliances belong to the empire family).

## Moving players from bnt-enhanced

Code is not shared, but **data** that players made can move. A one-off export from bnt-enhanced (PostgreSQL) to JSON,
read by a Traders import script, carries over accounts and Hall of Fame entries. Rounds in progress finish on
bnt-enhanced and the next round starts on Traders. bnt-enhanced keeps running, under its AGPL license, until Traders
reaches parity.

## Build phases

1. **Parity checklist and specs** (spec work): `docs/TRADERS_PARITY.md` from bnt-enhanced's docs and play.
2. **Universe** (part 1 is built, see [What is built](#what-is-built)): sectors, layouts, travel, the map. Sectors use the core's map, in its `graph` kind (named places with
   weighted links, [ENGINE_PLAN.md](ENGINE_PLAN.md#050-names-images-and-maps)), so Traders does not build a second map
   store, and a layout generator may fill it through the map's class hook.
3. **Ships, ports and trade**; the Purse adapter for the shared bank.
4. **Planets** and the planet economy.
5. **Combat**, defences, salvage.
6. **Law:** alignment, Wanted, police, bounties, contraband, protection.
7. **NPCs, events, rumours, news writer**, optional LLM driver.
8. **Rounds, modes, layouts and modifiers.**
9. **`frontier`.**
10. **Data import** from bnt-enhanced; first public round; bnt-enhanced retired.

Phase 4b, which Traders needed, is done, and the Orders family (0.7.0) and the Saga base (0.8.0) already run on the core, so
Traders can start at any time. On GitHub the work is filed as the milestone 0.9.0 Traders (#242, #259-#267, and #316 for its demo game), after 0.8.0 Saga
base and before 0.10.0 Saga parity (see [ENGINE_PLAN.md](ENGINE_PLAN.md#later)). Orders, released in 0.7.0, is the
working example of a second family on the core ([ORDERS_PLAN.md](ORDERS_PLAN.md)).

## Open questions

- Working names: Starlane Traders and Frontier?
- `frontier`: its own ruleset or a `starlane` game mode?
- Keep bnt-enhanced's invented names (its news writer, its contraband), or rename everything?
