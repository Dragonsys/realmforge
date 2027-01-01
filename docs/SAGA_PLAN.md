# RealmForge Saga: Design and Build Plan

Status: in progress. Phases 1 to 3, the contract, characters and places, and items, shops and combat, are built ([#256](https://github.com/Dragonsys/realmforge/issues/256), [#257](https://github.com/Dragonsys/realmforge/issues/257), [#258](https://github.com/Dragonsys/realmforge/issues/258)): a round can start, players make characters, walk between places, shop, wear gear and fight monsters and each other, and a new day refills their budgets. Written 2026-12-10. Saga is one of RealmForge's engine families beyond the empire games: browser **character RPGs** played on a
daily turn budget, built on the same core as the empire engine (see [REALMFORGE_PLAN.md](REALMFORGE_PLAN.md),
"Game families"). Phase 4b (core separation), which it needed, is done. On GitHub the
work is filed as two milestones, 0.8.0 Saga base (#241, #256-#258, with #315, its demo game, which starts in phase 1 and grows with each phase) and 0.10.0 Saga parity (#243,
#268-#273), with Traders' 0.9.0 between them (see [ENGINE_PLAN.md](ENGINE_PLAN.md#later)). The Orders family, released in
0.7.0, is the working example of a second family on this core ([ORDERS_PLAN.md](ORDERS_PLAN.md)).

- [Goals](#goals)
- [The games](#the-games)
- [Why not Legend of the Green Dragon](#why-not-legend-of-the-green-dragon)
- [Architecture](#architecture)
- [SagaRulesetInterface](#sagarulesetinterface)
- [Shared data model](#shared-data-model)
- [Modules](#modules)
- [Content: events, quests and scripts](#content-events-quests-and-scripts)
- [Turns and time](#turns-and-time)
- [Ruleset: wyrmhaven](#ruleset-wyrmhaven)
- [Per-game fit](#per-game-fit)
- [Build phases](#build-phases)
- [Testing](#testing)
- [Open questions](#open-questions)
- [References](#references)

## Goals

1. One engine, several RPGs: a server runs one Saga ruleset, chosen at install, exactly like the empire family.
2. Short daily sessions: a day's fights, moves and errands fit in 10-20 minutes, on a phone.
3. Rules and content are data: stats, items, monsters, shops, maps, events and quests live in config and data files,
   not in services.
4. Shared core: accounts, rounds, news, messages, scheduler, admin and Hall of Fame come from `src/Core`, unchanged.
   Since 0.4.0 the core also gives every family the Round settings page, the admin's round start form with round
   modifiers, goals and seasons (through `RoundHooks` and `FamilyGame`), rounds that an action can end
   (`RoundService::close()`), top navigation, page sections and layout, colours and player-selectable themes, names
   for things (`term.*` and `page.*` language keys), the Privacy Policy page, and module API 2 (the `ModuleHost` and
   `Play` interfaces). Since 0.5.0 it adds pictures (the `images` section, with `Images` and the `$img` helper in the
   views), the map (`GameMap`: grid, hex and graph kinds, a `/map` page and `GET /api/v1/map`, with reach rules and
   fog of war), the admin's player editor and admin roles. Since 0.6.0 it also gives them names for rounds
   (`RoundNames`), the paths a ruleset gives its game pages (`GamePaths`, with `ModuleContext::gameUrl()` for modules)
   and the computer players' framework with its optional language-model driver (`ComputerPlayers`,
   `ComputerStrategy`, `ComputerContext`, `ComputerHost` and `LlmTools`). That framework is family-neutral, so a Saga
   family would write its own strategy and host for characters, and a family with none answers null. Since 0.7.0 it also
   gives them a game family switch on the admin dashboard, a family's own admin pages (`FamilyAdminPages`), a map viewer made of
   several things, shared ranks in final standings, and a demo game per family (`Rulesets::FAMILY_DEMOS`). Saga's own small
   demo, Brackenmoor (`rulesets/brackenmoor`), arrives with Saga's first release, 0.8.0, and the switch starts with it. Saga answers the
   family's side of each: `roundInfo()`, `roundModifiers()`, `roundGoals()`, `roundSeasons()`, `navigation()`,
   `layout()`, `theme()`, `images()`, `map()`, `mapSubject()`, `playerEditor()`, `moduleHost()`, `paths()`,
   `computers()` and the rest of `FamilyGame`.

   Shared features (REALMFORGE_PLAN, "Shared features") such as the bank, round pools, daily titles, offers and
   round-wide random events come from `src/Shared` instead of being built again. Saga registers its family in
   `config/families.php` (a `GameFamily` whose game implements `FamilyGame`), which phase 1 did. Using the shared features
   is not built yet: Saga will add itself to `config/features.php` for the features it uses (today each lists only
   `empire`) and write their adapters: `Purse` for the pools and the bank (a character's gold and
   bank as resources), `Ranked` and `Boons` for daily titles, and `Roster`, `Strike` and those same contracts for
   offers and events (each feature's `needs()` lists the contracts it requires). Its owners will be `Owner` values of
   kind `character`. The bank it has today is the character's own account, with the ruleset's daily interest.
5. Same stack and rules as the empire family: PHP 8.4+, MariaDB 10.11+ / MySQL 8.4+, no framework, no third-party
   runtime dependencies, the project's license (CC BY-NC-SA 4.0 or later, see
   [CLEAN_ROOM.md](CLEAN_ROOM.md)), transactions around every action, tests for every formula.

Version 1 does not aim for real-time movement or combat (those games belong to a separate live-world engine in
TypeScript + Node.js) or for graphics beyond simple maps and icons.

## The games

| Ruleset | Remake of | Working name | Main systems beyond the common ones |
|---------|-----------|--------------|-------------------------------------|
| `wyrmhaven` | Legend of the Green Dragon (Eric Stevens and JT Traub), as extended in my Resurrection Enhanced | Wyrmhaven | Forest, village, masters, the dragon reset, inn, graveyard, mounts, companions, clans, PvP, and LotGD-style modules |
| `cafeteria` | Food Fight (Michael Wilson, 1995) | Cafeteria Chaos | Thrown items, protection, lottery, bank and loans, stealing, spies |
| `deckrunner` | NetRunner (Rob Jacob, 1992) | Deckrunner | Grid map of systems, node graphs inside systems, programs as gear, viruses |
| `halvenreach` | Falcon's Honor (John Dailey Software) | Houses of Halvenreach | Quest-giving houses, town places, character classes |
| `wastes` | Operation: Overkill II (Dustin Nulf, 1990), with ideas from Land of Devastation | Crystal Wastes | Wasteland grid map, survival needs, gangs, fortresses, cities |
| `clanhold` | The Clans (Allen Ussher) | Clanhold | A clan of several fighters, a village to build, clan wars |
| `durunghin` (optional) | Usurper (Jakob Dangarden, 1993) | Throne of Durunghin | 100-level dungeon, NPC town simulation, relations, marriage, the throne |

The order is `cafeteria` first, as the smallest, to prove the engine. Next comes `wyrmhaven`, the fullest classic RPG,
whose parts are mostly what `halvenreach` and `wastes` need, then `deckrunner` (which adds maps), `wastes`,
`halvenreach` and `clanhold`. `durunghin` comes last, since it is the largest and may go to the live-world engine
instead.

No original IP: names, text, art and data of the original games are not used. Mechanics and formulas may be
reimplemented; all wording is new. Original data files may be read for private testing only.

## Why not Legend of the Green Dragon

The earlier designs for the Falcon's Honor and Operation: Overkill II remakes started from LotGD (stephenKise
edition). Saga replaces that base. RealmForge is a clean-room rewrite (see [CLEAN_ROOM.md](CLEAN_ROOM.md)), so LotGD
stays a **design reference** for its module hooks, forest and village flow and daily new-day logic, and no code is
copied from it.

## Architecture

```
src/Core/            shared with the empire family
src/Shared/          shared features allowed per family (REALMFORGE_PLAN, "Shared features"): bank, pools, titles,
                     offers, events
src/Saga/            the Saga engine (ruleset-agnostic)
  CharacterService   create, stats, levels, death (built in phase 2)
  DayService         each character's new day and revival, one transaction apiece (built in phase 2)
  CharacterStore, DayClock, Overview, SagaApi, RoundRules, Game   the tables' reader and writer, the arithmetic of game days, what a player
                     sees, the JSON API, the round's hooks and the family's FamilyGame (built in phase 2)
  InventoryService, InventoryStore, Pack   what a character wears and carries: equipment slots, stacking, carry limits, using a remedy (built in phase 3)
  FightService, DuelService, FightRound, FightStore   turn-based fights: a monster fight a round at a time that survives page loads, a duel against
                     another character's saved stats played out at once, the round itself (built in phase 3); group fights come with the groups
  PlaceService, PlaceOffers   menu places (town, shop, inn, bank), who may enter each and what a walk costs (phase 2), and what a place offers
                     the character standing in it (phase 3)
  CharacterTurn      the frame every player action runs in: one transaction, the character locked, the round open, no fight in the way (phase 3)
  MapService         movement and map-bound encounters on the core's map (`GameMap`: grid and graph kinds, fog of war)
  EncounterService   random and scripted encounters (data-driven)
  QuestService       quests, steps, rewards, quest points
  EconomyService     shops (buying, selling, the stock a place offers) and the bank counter, built in phase 3; loans, the lottery and price
                     changes come later (the bank here is the character's own account, and its daily interest is the ruleset's, from phase 2)
  GroupService       teams, gangs, clans; group bonuses and group fights
  RelationService    attitude between characters (players and NPCs); used by usurper
  NpcService         NPC characters that act on scheduler ticks (optional per ruleset)
  ScriptRunner       runs event and quest scripts (see below)
                     (MapService, EncounterService, QuestService, GroupService, RelationService, NpcService and ScriptRunner
                     are planned, with no code yet; loans and the lottery come with the economy extras)
src/Saga/Rulesets/
  SagaRulesetInterface, ConfigSagaRuleset, SagaRulesetSchema
src/Saga/SagaFamily        the GameFamily (registered in config/families.php), and the plain values the hooks pass around:
                     CharacterState, Combatant, CombatState, CombatAction, CombatResult, DayContext, DayReport, RoundOutcome
src/Controllers/SagaPagesController, SagaFightPagesController, src/Views/saga/   the player's pages: the character (made, read, its points
                     spent), the place with its shop, bank, monsters and challengers, the inventory, the fight and the fight log
database/migrations/saga/     the Saga family's tables (`saga_characters`, `saga_stats`, `saga_budgets`, `saga_days` from phase 2,
                     `saga_inventory` and `saga_fights` from phase 3)
rulesets/<key>/               each Saga ruleset is a package (docs/RULESETS.md):
  config.php                  stats, formulas, items, monsters, places, turn budgets
  src/                        its Ruleset class and its own services
  migrations/                 its own tables, prefixed with its key
  content/                    maps, events, quests (JSON), loaded and checked at install and on admin upload
  lang/en.php                 all player-facing text
```

The engine never names a game. Anything one game needs that no other does lives in that ruleset's folder.

## SagaRulesetInterface

Phase 1 ([#256](https://github.com/Dragonsys/realmforge/issues/256)) built the contract, and the `sagatest` ruleset in
`tests/rulesets/saga.php` settles it the way `orderstest` settled the Orders one. Phases 2 and 3 added hooks and filled the value
classes out (below), and `cafeteria` and the later phases may add more; the file's docblock says so. The draft that stood here first named `turnModel()`, `maps()` and
a `groups()` that took no part in anything, and handed the hooks plain arrays. What was built:

```php
interface SagaRulesetInterface
{
    public function key(): string;
    public function name(): string;
    public function family(): string;                // 'saga'
    // data, read from the config with the defaults filled in
    public function day(): array;                    // hour, length_hours, heal_percent, revive
    public function budgets(): array;                // per_day, carry, max: fights, moves, searches, throws...
    public function stats(): array;                  // min, max, start
    public function health(): array;                 // base, per_level, per_stat
    public function classes(): array;                // may be empty
    public function origins(): array;                // other choices at the start: a race, a specialty... (may be empty)
    public function newCharacterChoices(): array;    // choice group => option keys: `class`, then each origin group
    public function levels(): array;                 // xp table, top level, stat points per level
    public function itemTypes(): array;              // slot, stack, limit
    public function items(): array;                  // type, price, min_level, bonus, heal, buff
    public function monsters(): array;               // level, hp, stats, xp, gold range
    public function buffs(): array;                  // rounds, mods, survives_day
    public function places(): array;                 // actions, links, monsters, sells, for
    public function map(): ?array;                   // the core's `map` section, or null
    public function characters(): array;             // where a new character starts, and with how much gold
    public function combat(): array;                 // hit chance and damage from stats, what a fight costs, the chance of getting away
    public function pvp(): ?array;                   // the rules of duels between characters, or null
    public function economy(): array;                // shop, bank (with interest), loans, lottery
    public function death(): array;                  // share of gold and experience lost
    public function cycle(): ?array;                 // a finished cycle and what it adds to the legacy, or null
    public function groups(): ?array;                // team, gang or clan rules, or null
    public function scoring(): array;
    // the core's sections: navigation(), paths(), rankingsHide(), layout(), theme(), images(), messages(), roundNames(), modules()
    // hooks; pure calculations on plain values, run inside the engine's transaction
    public function newCharacter(array $choices): CharacterState;
    public function maxHp(CharacterState $s): int;
    public function advance(CharacterState $s, int $xp): CharacterState;           // experience, and the levels and points it earns (phase 2)
    public function spend(CharacterState $s, array $points): CharacterState;       // stat points put into stats (phase 2)
    public function combatant(CharacterState $s): Combatant;                       // the character as it fights: stats with its gear, hit points, buffs (phase 3)
    public function attack(CombatState $c, CombatAction $a, Random $random): CombatResult;
    public function regen(Combatant $c): int;                                      // hit points the buffs give or take at the start of a round (phase 3)
    public function flee(CombatState $c, Random $random): bool;                   // whether a try at running gets away (phase 3)
    public function reward(CharacterState $s, string $monster, Random $random): array;      // xp and gold for a beaten monster (phase 3)
    public function duelPrize(CharacterState $winner, CharacterState $loser): array;       // gold and xp the winner of a duel takes (phase 3)
    public function daily(CharacterState $s, DayContext $ctx): DayReport;
    public function defeat(CharacterState $s): CharacterState;
    public function restart(CharacterState $s): CharacterState;
    public function score(CharacterState $s): int;
    public function roundEnd(array $characters): ?RoundOutcome;   // by character id; a winner or a reason
}
```

`ConfigSagaRuleset` implements it from config, checked by `SagaRulesetSchema`; a game overrides only what differs. Every number
in the default hooks comes from the config. Randomness goes through an injected `Random` (the core's `src/Core/Random.php`) so
tests are repeatable.

**Where it differs from the draft.**

- `turnModel(): TurnModel` is gone. `TurnModel` is the empire family's (`DailyTurns`, `ContinuousWithActions`, `WorldCalendar`, with
  pace keys of their own), and Saga has one model, daily budgets, so `day()` says when a game day begins and how long it is. A
  `length_hours` of 6 gives four game days to a real day, and `hour` shifts where they start.
- `maps()` is `map()`: the core's own `map` section (`MapSpec`), checked by the core's rules and read as `null` when a ruleset has
  none. What a Saga game puts on the map comes with phase 5.
- The draft's `levels()` and `itemTypes()` returned loose arrays; they are fixed shapes now (the docblocks give them), and the
  stats, health, buffs, combat settings, death and cycle are sections of their own so a hook never invents a number.
- The value classes the draft named are small `final readonly` classes in `src/Saga/`: `CharacterState`, `CombatState` (a party and
  its foes, each a list of `Combatant`), `CombatAction`, `CombatResult`, `DayContext`, `DayReport` and `RoundOutcome`. The core has
  no round outcome that fits (the Orders one names a side), so Saga has its own, naming a character. A character's name, player and
  round are the service's business and not the ruleset's, so `CharacterState` holds none of them.
- `attack()` resolves one blow, for whoever the action names, so one hook serves a fight against one foe, a group, or a party with
  companions. A ruleset class overrides it for actions of its own.
- Added: `maxHp()`, `defeat()` and `restart()` (see below), and `newCharacterChoices()` answers every choice group and not only a
  class.
- Phase 2 added `advance()` and `spend()` (a character gains experience and then levels, and its player puts the points a level gives
  into stats), a `points` value on `CharacterState` for the points not yet spent, and a `cost` for a place: the budgets a walk into it
  spends. `defeat()` and `daily()` now also decide where a character stands, since the dead may only be in places for the dead or for
  both: a character that fell where it may not stay is taken to the first place for the dead alone (else the first for both), and a new
  day that raises it takes it back to the start.
- Phase 3 added what a fight and a shop need. `CharacterState` carries `equipment` (slot => item, read from the inventory and never
  written with the character) so `maxHp()` and `combatant()` count what is worn, and `combatant()` turns a character into the plain
  `Combatant` a hook fights with. `attack()` now applies the buffs' multipliers: the attacker's `attack` and the target's
  `enemy_attack` on the raw blow, the target's `defense` and the attacker's `enemy_defense` on the guard, and the attacker's `damage`
  and the target's `enemy_damage` on what is left, where a scale of 0 means no damage at all (the chance to hit is not touched).
  `regen()` is what the buffs of a fighter heal or cost at the start of a round, `flee()` decides a try at running from the config's
  chance, `reward()` rolls what a monster drops (its `xp`, and a whole number of gold from its range) and `duelPrize()` is a share of the
  loser's gold and experience. Config grew with them: `combat.cost` (the budgets meeting a monster spends), `combat.flee` (the chance
  of getting away, in percent; 0 is no running), `items.<key>.buff` (the buff using the item gives), the `pvp` section (`cost`,
  `level_range`, `min_level`, `protect_seconds`, `max_rounds`, `gold_percent`, `xp_percent`) and the place action `pvp`. `stack` now means
  the most of one item a character may hold, carried and worn together, and `limit` the most items of a kind.

**Room for the parity work (0.10.0).** Wyrmhaven has to reach parity with the game it remakes, so the contract is shaped for what a
full character RPG does, and none of it is built before it is needed:

- *Choices beyond classes.* `origins` is any number of choice groups next to `classes`, each option adding to stats and to the
  day's budgets, so a race and a specialty are two groups. `CharacterState::$choices` remembers what was picked.
- *Timed effects.* A `buffs` section declares them (rounds, multipliers of attack, defense and damage, the enemy's own, regen, and
  whether they survive the night), a character and a `Combatant` carry them, and `daily()` drops the ones that do not last the
  night. Phase 3's combat applies the multipliers, and a buff loses a round at the end of each round of a fight.
- *Companions and groups of foes.* `CombatState` holds a party and a list of foes, and a `CombatAction` names its actor and target,
  so neither needs a change to the contract.
- *Many budgets and several days a real day.* `budgets` is any number of named budgets, each able to carry over up to a cap, and a
  class or origin may add to one. `day.length_hours` sets the length of the game day. A ruleset class adds a random daily bonus or
  penalty to a budget by overriding `daily()`.
- *Interest.* `economy.bank` rolls a rate between a lowest and a highest percent each day, pays nothing on a balance at or over a
  cap or to a character that left too many of a budget unspent, and may charge a negative balance too.
- *Death and coming back.* `death` sets what dying costs, `day.revive` says whether a new day raises the dead, `defeat()` applies it,
  and a place may be `for` the living, the dead or both, which is where a graveyard goes.
- *A cycle with a legacy.* `cycle` and `restart()` begin a finished character again with the same choices, one more cycle and the
  cycle's points added to `CharacterState::$legacy`, which a restart keeps. What is bought with the points is a ruleset class's
  business, in `legacy` and `flags`.
- *Fights against saved stats.* A `Combatant` is only stats and hit points, so another player's saved character fights the same way
  a monster does.

## Shared data model

| Table | Holds |
|-------|-------|
| `saga_characters` | user, round, name, level, xp, hp, gold, bank, place, alive, unspent stat points, score, the game day it last began, when it was last played, and what its player picked, its buffs, legacy and flags (JSON). Built in phase 2; the map position (map, x, y) comes with phase 5 |
| `saga_stats` | character, stat key, value (keeps the schema the same across games). Built in phase 2 |
| `saga_items` | catalogue, when not served from config |
| `saga_inventory` | character, item, slot (empty for what is carried, the slot for what is worn), quantity. Built in phase 3; condition and extras, if a game wants them, come with that game |
| `saga_budgets` | character, budget key, left today. Built in phase 2 |
| `saga_days` | character, the number of its last new day, when it began and the notes it left for the player (JSON). One row for each character, replaced by the next day. Built in phase 2 |
| `saga_fights` | every fight, monster or duel: who fought and who it was against, the place, how it stands or how it ended, the foe's hit points, the blows (JSON) and what it paid or cost (JSON); one open fight to a character is kept by a unique key. Built in phase 3 |
| `saga_events_seen`, `saga_quests` | per-character event and quest progress |
| `saga_groups`, `saga_group_members` | teams, gangs, clans |
| `saga_relations` | pairs of characters with an attitude score |
| `saga_loans` | loans, when a ruleset uses them (bank accounts are the shared bank's tables) |

The tables with no note on their row (`saga_items`, `saga_events_seen`, `saga_quests`, `saga_groups`, `saga_group_members`,
`saga_relations` and `saga_loans`) are planned and not built.

Core tables (`users`, `rounds`, `news`, `messages`, and the map's `maps`, `map_places`, `map_links` and `map_occupants`,
where a character would be an occupant) are shared with the empire family.

## Modules

Each module is switched on by the ruleset's config; a ruleset pays only for what it uses.

| Module | cafeteria | deckrunner | halvenreach | wastes | clanhold | durunghin |
|--------|:---------:|:----------:|:-----------:|:------:|:--------:|:---------:|
| Character, stats, levels | light | yes | yes | yes | yes (several per clan) | yes |
| Inventory and equipment | food, protection | programs, deck | yes | yes | yes | yes |
| Combat | throws | ICE fights | yes | yes | clan fights | yes |
| Places (menus) | yes | brokers, techs, BBS | town | cities | village | town |
| Grid map | no | Net grid + node graphs | no | wasteland | no | dungeon levels |
| Encounters and quests | money search | system runs | house quests | yes | yes | dungeon events |
| Economy: shops, bank, loans, lottery | all | shops | shops, bank | shops, bank | village economy | shops, bank |
| Groups | lunch tables (optional) | crews | houses | gangs, fortresses | clans | teams |
| Relations and NPC ticks | no | no | no | no | no | yes |

## Ruleset: wyrmhaven

This is a clean rewrite of Legend of the Green Dragon's gameplay (decided 2026-12-10), with no LotGD, Resurrection or
module code, text, names, creatures or art. It replaces my LotGD fork, Resurrection Enhanced, once it reaches parity.

For feature parity I write specs from LotGD play and documentation, then a checklist in `docs/WYRM_PARITY.md`. The
parts are:

- **Daily loop:** forest fights from a daily turn budget, game days on a clock (several per real day), new-day bonuses.
- **Village:** weapon and armor shops, healer, bank, inn (rooms, drinks, gossip, bard), stables and mounts, companions
  for hire, gardens, a fortune teller, a veterans' club, a lodge with points earned by play (not by payment: the
  license is non-commercial).
- **Levels:** train with masters, one master per level, to gain a level.
- **The dragon:** at the top level, find and slay the dragon; the character resets to level 1 with a title and dragon
  points to spend on permanent perks.
- **Death:** the graveyard and the land of shades, favor with the death god, haunting, resurrection.
- **Players:** PvP against sleeping players (in the fields or the inn), clans with ranks and clan halls, mail, bios,
  taunts, commentary on every page, news, Hall of Fame, titles.
- **Staff tools:** creature, weapon, armor, mount, companion and title editors; moderation, bans, petitions (help
  desk), game settings, logs.
- **Hosting:** account mail (recovery, confirmation), sign-up and mail limits, security headers, web and shell install
  and numbered upgrades, the same as the rest of RealmForge.

**Modules.** LotGD's strength is its module system, and Resurrection Enhanced adds safe installation of tested modules.
`wyrmhaven` uses the core module system (REALMFORGE_PLAN, "Modules") with LotGD-like hooks (village and forest
navigation, new day, battle, dragon kill, character creation, pages). The 211 community modules converted in
Dragonsys/lotgd-modules belong to their authors and are not copied. I pick which **ideas** to rebuild, and each is
specced and written new as a RealmForge module. Module API 2 lets a module play moves for a player and change an owner
from a hook (`ModuleHost`, `Play`, `ModuleContext::change()`). The empire family implements them, and Saga would
implement the same interfaces for characters, with its own hook points beside the core's.

## Content: events, quests and scripts

Events and quests are JSON: a trigger (place, map cell, random table, item use), conditions, choices and effects.
Effects are a fixed list (give or take item, gold, xp, stat; start fight; move; set flag; post news), so content can't
run arbitrary code. `ScriptRunner` checks every file at load and reports the file and line of any error.

```json
{ "id": "old_man", "trigger": { "random": "forest", "weight": 3 },
  "text": "event.old_man.text",
  "choices": [
    { "label": "event.old_man.help", "if": "gold >= 10",
      "effects": [ { "gold": -10 }, { "xp": 50 }, { "flag": "helped_old_man" } ] },
    { "label": "event.old_man.ignore", "effects": [] } ] }
```

The engine parses a small, safe condition language (`gold >= 10 and level > 3`, flags, item counts) and never uses
`eval`. Admins can upload content packs, and each upload is validated and versioned.

## Turns and time

Version 1 uses daily budgets. Each ruleset defines named budgets (fights, moves, searches, throws, runs) that reset at
the daily tick, which is the Saga counterpart of the empire family's DailyTurns model. A ruleset's `day` section sets the hour a
game day begins and its length (a divisor of 24, so a game may run several days to a real day), and a budget may carry what is left
over, up to a cap. The scheduler also runs the
shared features' tasks (bank interest, daily titles, offers, random events) and ruleset ticks (loan collectors, money
regeneration in NetRunner systems, NPC actions in Usurper). Rounds come from the core.

**How a new day runs (phase 2).** Game days fall on a fixed grid: one begins at `day.hour` UTC and the next every `length_hours` after it
(`DayClock`). Each character keeps the index of the last day it began, so a new day is a comparison of two whole numbers. The
scheduler's `saga_days` task, run every minute, finds the characters of a running round whose last day is behind the clock and gives
each one its next day in a transaction of its own: the ruleset's `daily()` hook gets the character and the day's number, and what it
returns is stored with its notes. A character that is several days behind (a day of six hours, or a server that was down) is given each
day in turn, so a budget that carries over and interest that is paid count every day, and a failure leaves that character owing the day
for the next run without holding up anyone else. When everyone is up to date the modules are told (`round.daily`) and the ruleset's
`roundEnd()` hook may end the round. A character made part-way through a day has begun it already and owes nothing for the days before.

## Per-game fit

- **cafeteria:** characters have a score instead of xp, and items are foods (damage, cost, hit chance) and protections
  (absorb %, points). The budgets are money search and throws per opponent, and the ruleset's own services are the
  lottery, Guido's loans and spies.
- **deckrunner:** the stats are INT/REF/BODY/LUCK, and the inventory holds programs with strength and corruption. The
  Net is a grid map of systems, each one a node graph with ICE, and the budget is moves. Ruleset services are viruses,
  system regeneration and Matrix Mines.
- **halvenreach:** a classic town RPG, where houses give quests and there are places, classes and forest-style
  encounters.
- **wastes:** a wasteland grid map with survival needs (food, water), gangs, fortresses with vaults, tolls and sensors,
  cities, and a machine-parts quest as a second win path.
- **clanhold:** a character leads a clan of several fighters (party combat) and a village with buildings and an
  economy, and clans go to war. It shares the most with the empire family, so reuse that family's formulas where they
  fit.
- **durunghin:** the largest, with a 100-level dungeon as a grid map per level, NPC simulation on scheduler ticks,
  relations, marriage and children, teams and town control, and the throne. It is built last, and the choice between
  Saga and the live-world engine is made then.

## Build phases

Each phase ends with passing tests and, from phase 3 on, a playable state. The GitHub milestones split them: 0.8.0 Saga
base first, and 0.10.0 Saga parity after Traders' 0.9.0. The demo, Brackenmoor, began in phase 1 and each phase after it adds what that
phase builds to its config and wording (places and a first day in phase 2, shops and fights in phase 3, and so on), so it always uses what
the family can do. Its art, like the other demos', comes when the family is complete.

1. **Saga contract** ([#256](https://github.com/Dragonsys/realmforge/issues/256)). `SagaRulesetInterface`, config schema, and a `test` Saga
   ruleset with made-up numbers. *Built.* `SagaFamily` is registered in `config/families.php`, and a ruleset that names `"family": "saga"` now
   loads and is checked: `ConfigSagaRuleset` runs the default hooks from its config and `SagaRulesetSchema` names every problem it
   finds, with the cross-references (a class adds to stats that exist, a place sells items that exist, every place can be reached from
   where a character starts). `sagatest` (`tests/rulesets/saga.php`) is the made-up ruleset, with two classes, a choice of folk, six
   levels, four items, two monsters, four places (one for the dead alone), a bank and a cycle. The family had no `Game` yet, so `start()` answered null, the
   core's word for a game that is not written yet (phase 2 gave it one). The family's demo, **Brackenmoor** (`rulesets/brackenmoor`: a manifest, a config, its wording and a README, with no pictures yet),
   starts here too, as every family's demo does from the moment the family is added, and it is what the Game family card offers; `sagatest`
   is only the fallback for a server whose demo package is gone. The demo grows with each phase, so it always uses what the family can do,
   and its art comes when the family is complete. No tables were needed: the
   `saga_` tables and `database/migrations/saga/` come with phase 2, and `saga` is now a reserved ruleset key so no ruleset's own tables
   can take the prefix. How the contract came out against the draft is under [SagaRulesetInterface](#sagarulesetinterface).
2. **Characters and places** ([#257](https://github.com/Dragonsys/realmforge/issues/257)). Create, stats, levels, budgets, daily reset, menu places,
   news hooks. *Built.* `SagaFamily::start()` now answers a `Game` for any ruleset whose config is a whole game (an identity-only config still
   answers null), so a round can start. A signed-in player makes a character at `/character`: a name and one pick for each choice group the
   ruleset offers, shown with what each adds to the stats and budgets. The same page is the character sheet (level and experience, health,
   gold in hand and in the bank, stats, what is left of each budget, the score and rank, when the next day begins, the notes of the last
   one and its own news) and where a level's stat points are spent. `/place` shows where the character stands, who the place is for and
   its exits, and a walk along a link spends the budgets the place's `cost` names; the dead and the living may only enter the places
   `for` them, and a character that falls is taken to a place for the dead. The same three actions are in the JSON API (`create_character`,
   `spend_points`, `move`) with `character` and `place` lists, and the pages run the actions the API runs. A new day (above) refills
   budgets with their carry-over and cap, heals, raises the dead, pays interest and takes the raised back to the start; several game days
   to a real day work, and so does catching up after a pause. News tells of new characters, levels reached and falls, the rankings
   and Hall of Fame list characters by score with their level, and the round's end clears the characters. A Saga game says *character*
   where the core says *empire*, and the core's own links to `/empire` land on the character page. The tables are `saga_characters`,
   `saga_stats`, `saga_budgets` and `saga_days`. Not in this phase and left out on purpose: fights, items, shops, resting, the bank's deposits
   and withdrawals (the places say what they are for and nothing more), the map, computer players, and round modifiers, goals and seasons
   (a round started with one is refused). Several pieces that Orders had written for itself moved into the core so the two families share
   them: `SharedRanks`, `ClosedModuleHost`, `FamilyGameBasics`, `ApiParams` and the pages' `FormActions`. Brackenmoor 1.1.0 uses it: its
   places cost journeys, and its wake stone is where the fallen wait.
3. **Items, shops, combat** ([#258](https://github.com/Dragonsys/realmforge/issues/258)). Inventory, equipment, turn-based PvE and PvP against saved stats,
   fight log. *Built.* A character wears one item in each slot of the ruleset's item types and carries the rest; what it wears adds
   to its stats and, through vitality, to its hit points. A place with the `shop` action sells its stock at the config's prices and buys
   at the config's share, to the limits the item kinds set, and one with the `bank` action takes gold into the character's account and
   gives it back; both are on the place page, which also lists the monsters to look for and, where the place allows `pvp`, the other
   characters standing there. A fight against a monster costs what `combat.cost` says, then goes a round at a time on `/fight`: the
   player strikes (or runs, if the ruleset lets anyone), the monster answers, the buffs lose a round. It is kept in `saga_fights`, so
   closing the page does not end it, and while it lasts the character can do nothing else. A victory is paid through `award()` (experience
   and gold, and the levels they bring), a defeat goes through `defeat()` with the ruleset's death rules, and the end of either is in the
   same transaction as its last blow. A duel is played out at once against the other character's saved stats, with the gear it wears and
   its full hit points and no buffs, whether its player is there or not; the winner takes a share of the loser's gold and experience and
   the loser falls, and a duel that goes on past `pvp.max_rounds` is a draw that costs only what the challenge cost. The fight log lists a
   character's fights, those it was challenged in too, and each one can be read blow by blow; the winners of duels are named in the public
   news, and the loser and a draw hear of it in private. The same actions are in the JSON API (`buy`, `sell`, `deposit`, `withdraw`, `equip`,
   `unequip`, `use_item`, `fight`, `attack`, `flee`, `pvp`) with `inventory`, `fight`, `fights` and `fights/{id}` lists, and the pages run the
   actions the API runs. The tables are `saga_inventory` and `saga_fights`. Left out on purpose: resting at an inn or a healer and training
   (the config has no price or effect for them yet, so the place actions `rest` and `train` still only say what the place is for), loans
   and the lottery, groups, and clearing a character's things when a finished cycle restarts it. Brackenmoor 1.2.0 uses it: a stall at
   Kettlewick, a bank, poultices and draughts that leave a buff behind, flight from monsters, and duels on the reed track and at Heathrise.
4. **`cafeteria` ruleset.** Proves the engine end to end; first closed test round.
5. **Maps and encounters.** The core's map for a ruleset's grids and node graphs (the core has fog of war), encounter
   tables; the JSON event format.
6. **`deckrunner` ruleset.**
7. **Quests, groups, economy extras.** Quests and quest points, teams, gangs and clans, and loans (the bank is the
   shared feature).
8. **`wastes` ruleset**, then **`halvenreach`**, then **`clanhold`**.
9. **Relations and NPC ticks**, then the **`durunghin`** decision.

## Testing

The rules are the same as for the empire family: PHPUnit-style tests in `tests/php/`, every formula tested, every
action tested inside a transaction, a seeded `Random` for repeatable fights, and a bot round per ruleset (bots play a
simulated month) to catch runaway economies before a real round. The engine's own tests run on `sagatest`, which lives under
`tests/` like `test` and `orderstest`, is never listed by the installer, and may be run by a test server with `game.ruleset` set to
`sagatest`.

## Open questions

- Ruleset keys and working names: keep the ones above?
- `clanhold`: build on Saga (character-first) or as an empire ruleset (village-first)? Saga is the current choice.
- `durunghin`: Saga (PHP) or the live-world engine (TypeScript + Node.js)?
- Content packs: JSON only, or also a small script language later?
- Mobile client: the core JSON API (docs/API.md) covers Saga through the family's `apiState()`, `apiActions()` and
  `apiLists()`; which reads and actions Saga offers is still open.

## References

Design docs: one per game (private).

- LotGD (design reference only, CC BY-NC-SA 2.0): https://github.com/stephenKise/Legend-of-the-Green-Dragon
- Usurper Reborn (C#, GPL-2.0; NPC simulation reference): https://github.com/binary-knight/usurper-reborn
- The Clans source: https://sourceforge.net/projects/theclans/ and http://clans.bbsdev.net/
- Break Into Chat wiki pages for each original game: https://breakintochat.com/wiki/
