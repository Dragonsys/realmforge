# RealmForge Traders: Design and Build Plan

Status: planned. Written 2026-12-10. Traders is one of RealmForge's engine families beyond the empire games: browser **space trading and combat**
games in the style of Trade Wars 2002 and BlackNova Traders, built on the same core as the Empire and Saga families
([REALMFORGE_PLAN.md](REALMFORGE_PLAN.md), "Game families"). It is a clean-room rewrite ([CLEAN_ROOM.md](CLEAN_ROOM.md)):
it replaces my bnt-enhanced (AGPL, derived from BlackNova Traders) with code that is wholly mine, under
CC BY-NC-SA 4.0 or later, on MariaDB/MySQL.

- [Goals](#goals)
- [Rulesets](#rulesets)
- [Feature parity with bnt-enhanced](#feature-parity-with-bnt-enhanced)
- [Architecture](#architecture)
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

## Data model

Main tables: `tr_sectors`, `tr_links`, `tr_ports`, `tr_port_stock`, `tr_ships`, `tr_ship_upgrades`, `tr_planets`,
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
2. **Universe:** sectors, layouts, travel, the map. Sectors use the core's map, in its `graph` kind (named places with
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
