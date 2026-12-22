# RealmForge

<p align="center"><img src="docs/images/realmforge-logo.webp" alt="RealmForge" width="462"></p>

A PHP engine for browser games in the style of the 1990s BBS door games. Its first family is the empire games: build
up an empire of land, people and armies on a daily budget of turns, spy on your neighbours, form alliances, and fight
your way to the top of the Hall of Fame before the round ends.

RealmForge ships as an engine. Each game is a **ruleset**, an add-on package that runs on it; a server runs one at a
time and the admin can switch to another between rounds. The engine comes with the `demo` ruleset, Hearthvale, a
small realm that uses every feature. The game rulesets are released on their own in
[Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules):

| Ruleset | Game | Setting |
|---------|------|---------|
| `baronies` | Ashen Baronies | Post-apocalyptic baronies |
| `glassfalcon` | The Glass Falcon | Fantasy counties with races, spells and a daily prize |
| `sovereign` | Sovereign Stars | Space empires built on planets |
| `shires` | Shires of Arcady | Medieval shires, one action per in-game day |
| `cornerkings` | Corner Kings | Optional: rival street-food vendors in one city, a smaller business war |
| `seventh` | Seventh Day | Optional: gods competing for followers with miracles, alliances and banishment |

RealmForge is also the planned base for two more engine families on the same core: **Saga** (character RPGs,
[docs/SAGA_PLAN.md](docs/SAGA_PLAN.md)) and **Traders** (space trading,
[docs/TRADERS_PLAN.md](docs/TRADERS_PLAN.md)).

**Status:** version 0.6.0. The engine is complete for the empire family and playable on the demo ruleset: accounts,
empires, land, units, buildings, all three turn models, combat, spells and covert ops, diplomacy and alliances,
messages, markets and trade, rounds that end into a Hall of Fame, an admin panel with background backups, a JSON API,
and modules that add features without changing the engine. Version 0.2.0 added the hooks the game rulesets need:
meters and bonuses, a ruleset's own actions, pages and nightly run, more kinds of attack and battle, spell books and
tiers for ops, empire settings, and land that changes type or arrives unsettled. Version 0.3.0 added economy,
diplomacy and management: net worth and ranking columns, workers and a building queue, upkeep debt, round pools, a
shared tax and a bank, raider camps, uneven treaties and tribute, trade carried by units, turn costs for managing an
empire, daily titles, and player pages that warn before turns overflow, filter targets, show what can be afforded and
the bonuses in force, and never run a form twice. Version 0.3.1 fixed the docs and one API detail. Version 0.4.0 adds
pace, round shapes and module reach: a daily clock, defeat and starting over, rounds that players end, a Round
settings page with round modifiers, goals and seasons, offers and round-wide random events, a second module API in
which modules play moves and change an empire, switches for alliances, aid and player messages, and a look a ruleset
can shape (names for things, top navigation, a full-width layout with columns, colours and player-selectable themes,
and a Privacy Policy page). Version 0.5.0 adds names, images and maps: a ruleset can rename the land and the acre,
show pictures (a logo, a banner, a favicon and an icon for each thing) and a map of grid, hex or named places with rules
for reach, travel and fog, and modules can show pictures, add footer links and offer drop-down settings. The admin panel
gains a player editor, admin roles that players can hold (moderator, gamemaster and admin), restoring a backup, and a
Modules table that hides what does not fit the game; a game can list itself on the public game list; and the engine has a
logo, favicon and app icons of its own. Version 0.6.0 adds computer players, nations and paths: players the game plays
itself, so a small game has rivals (with an optional language-model driver), alliance leaders the members elect and wars
and treaties between alliances, group attacks in which allies pool their armies, names for rounds, web paths that a
ruleset can give to the game's own pages, and a game list that shows each player count on its own and learns of a new
round at once. The game rulesets come next, one at a time, in the add-ons repository, following
[docs/REALMFORGE_PLAN.md](docs/REALMFORGE_PLAN.md). Changes are listed in [docs/CHANGELOG.md](docs/CHANGELOG.md).

## Requirements

- PHP 8.4 or newer with `ctype`, `filter`, `mbstring`, `pdo_mysql`, `session` and `zlib`
- MariaDB 10.11 or newer, or MySQL 8.4 or newer
- A web server pointed at `public/` (Apache, nginx, Synology Web Station), or PHP's built-in server for development
- No Composer and no third-party packages

Only versions that still get security fixes upstream are supported. When one reaches end of life, the next release
drops it.

## Quick start

1. Create an empty database (utf8mb4) and a user that owns it.
2. Open the site in a browser. It sends you to the installer at **`/setup/`**, which asks for the database, the game
   this server runs, and an admin password. It installs the database and then deletes itself.
3. Have cron call `/webcron.php` every minute with the key the installer showed you (or run `bin/scheduler.php`).

[docs/INSTALL.md](docs/INSTALL.md) has the details; [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) explains the code
layout and the tests; [docs/API.md](docs/API.md) describes the JSON API for players' own tools, and
[docs/RULESETS.md](docs/RULESETS.md) and [docs/MODULES.md](docs/MODULES.md) how to install and write rulesets and
modules. [docs/GAME_LIST.md](docs/GAME_LIST.md) explains the optional public game list, which an admin turns on in the
admin panel. [docs/ENGINE_PLAN.md](docs/ENGINE_PLAN.md) plans the engine releases after 0.1.0.

To try it locally:

```bash
php -S localhost:8000 -t public public/router.php
```

## License

RealmForge is a clean-room rewrite ([docs/CLEAN_ROOM.md](docs/CLEAN_ROOM.md)): only the concepts of the original games
are used, the [audit](docs/CLEAN_ROOM_AUDIT.md) checked every file at the relicense, and later code is written under
the same policy. Everything in it (code, text, art, data and docs) is licensed under
[Creative Commons BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) or any later version with the same
terms: free and non-commercial. See [LICENSE](LICENSE).

The games are new works inspired by the classic SRGames door games. They use none of the originals' names, text,
art or data.

### Art credits

The RealmForge logo, the favicon and the app icons are images I generated, credited as generated by Dragonsys, and
licensed under CC BY-NC-SA 4.0 like the rest of the repository. The engine's copies are `public/assets/logo.png`,
`public/assets/favicon.png`, `public/favicon.ico`, `public/assets/apple-touch-icon.png` and
`public/assets/icon-192.png` and `icon-512.png`; the README's banner is `docs/images/realmforge-logo.webp`.
