# RealmForge

<p align="center"><img src="docs/images/realmforge-logo.webp" alt="RealmForge" width="462"></p>

RealmForge is a PHP engine for browser games in the style of the 1990s BBS door games. Its first family is the empire
games, where you build up an empire of land, people and armies on a daily budget of turns, spy on your neighbours, form
alliances, and fight your way to the top of the Hall of Fame before the round ends.

It ships as an engine, and each game is a **ruleset**, an add-on package that runs on it. A server runs one ruleset at a
time, and the admin can switch to another between rounds. The engine comes with four demo rulesets, one for each family
that has a game to show: `hearthvale`, Hearthvale, a small realm that uses nearly every feature of the empire family; `reedmere`,
Reedmere, a small river delta for the Orders family; `brackenmoor`, Brackenmoor, a small moorland adventure for the
Saga family; and `emberwake`, Emberwake, a frontier cluster of 120 sectors for the Traders family. The game rulesets are released on their own in
[Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules):

| Ruleset | Game | Setting |
|---------|------|---------|
| `baronies` | Ashen Baronies | Post-apocalyptic baronies |
| `glassfalcon` | The Glass Falcon | Fantasy counties with races, spells and a daily prize |
| `sovereign` | Sovereign Stars | Space empires built on planets |
| `shires` | Shires of Arcady | Medieval shires, one action per in-game day |
| `cornerkings` | Corner Kings | Optional: rival street-food vendors in one city, a smaller business war |
| `seventh` | Seventh Day | Optional: gods competing for followers with miracles, alliances and banishment |

RealmForge is also the base for more engine families on the same core. **Orders** (sealed orders settled together at a
fixed hour, [docs/ORDERS_PLAN.md](docs/ORDERS_PLAN.md)) is built and shipped in 0.7.0, with Reedmere as its demo. **Saga**
(character RPGs, [docs/SAGA_PLAN.md](docs/SAGA_PLAN.md)) has its base in 0.8.0: the contract, characters, places, the daily
reset, gear, shops, the bank and fights against monsters and other characters are in the code, and its demo ruleset,
Brackenmoor, can be played that far. The rest of what a full character game needs comes in the Saga parity release (0.10.0).
**Traders** (space trading, [docs/TRADERS_PLAN.md](docs/TRADERS_PLAN.md)) is being built for 0.9.0: so far it has its
universe, the numbered sectors with their warp links and zones, made at the start of a round and drawn on the galaxy map, and a captain's
ship that earns turns, jumps along the links, flies a plotted course and explores; its demo ruleset, Emberwake, can be played that far. Ship classes,
ports and trade follow. Manager (running a sports club) is filed for 0.11.0.

**Status:** version 0.8.0. The engine is complete for the empire family and playable on the Hearthvale ruleset, and the
Orders family is complete and playable on Reedmere. The Saga family is playable on Brackenmoor as far as its base goes:
making a character, walking the places, shops and the bank, gear, fights and duels. The engine has accounts, empires,
sides or characters, land, units, buildings, all three turn models of the empire family, sealed orders, combat, spells
and covert ops, diplomacy and alliances, messages, markets and trade, rounds that end into a Hall of Fame, an admin
panel with background backups, a JSON API, and modules that add features without changing the engine.

Version 0.2.0 added the hooks the game rulesets need: meters and bonuses, a ruleset's own actions, pages and nightly
run, more kinds of attack and battle, spell books and tiers for ops, empire settings, and land that changes type or
arrives unsettled.

Version 0.3.0 added economy, diplomacy and management: net worth and ranking columns, workers and a building queue,
upkeep debt, round pools, a shared tax and a bank, raider camps, uneven treaties and tribute, trade carried by units,
turn costs for managing an empire, daily titles, and player pages that warn before turns overflow, filter targets, show
what can be afforded and the bonuses in force, and never run a form twice. Version 0.3.1 fixed the docs and one API
detail.

Version 0.4.0 added pace, round shapes and module reach. That meant a daily clock, defeat and starting over, rounds
that players end, a Round settings page with round modifiers, goals and seasons, offers and round-wide random events,
and a second module API in which modules play moves and change an empire. It also brought switches for alliances, aid
and player messages, and a look a ruleset can shape: names for things, top navigation, a full-width layout with
columns, colours and player-selectable themes, and a Privacy Policy page.

Version 0.5.0 added names, images and maps. A ruleset can now rename the land and the acre, show pictures (a logo, a
banner, a favicon and an icon for each thing), and draw a map of grid, hex or named places with rules for reach,
travel and fog. Modules can show pictures, add footer links and offer drop-down settings. The admin panel gained a
player editor, admin roles that players can hold (moderator, gamemaster and admin), restoring a backup, and a Modules
table that hides what does not fit the game. A game can list itself on the public game list, and the engine has a logo,
favicon and app icons of its own.

Version 0.6.0 added computer players, nations and paths. Computer players are played by the game itself, so a small
game has rivals (with an optional language-model driver). Alliance leaders are elected by the members, alliances can
go to war and sign treaties with each other, and allies can pool their armies in group attacks. Rounds now have names,
a ruleset can give the game's own pages their own web paths, and the game list shows each player count on its own and
learns of a new round at once.

Version 0.7.0 added the Orders family. In an Orders game every player writes sealed orders for their units, and the
server settles all of them together at a fixed hour, so logging in first gains nothing. The family has the orders and
their settlement (moves, clashes and support), a report of each turn for every side, computer players, a map that can
show who holds each place, and Reedmere, a small demo game. A round is no longer won by a lone side, sides that tie
share a rank (the Hall of Fame then shows a shared first place instead of one winner), and a ruleset can declare a side
beaten. The engine's own pages, the Hall of Fame and the admin pages included, call a side what the ruleset calls it, and
every table scrolls in a box of its own on a phone. The admin dashboard has a Game family card that switches the
server between the empire and orders families. The empire demo is now called Hearthvale, and `demo` still works as its
old key. Rulesets and modules now say in their own manifests which engine versions they run on, so the engine keeps no
list of tested ones, and every module has to name an `engine` range.

Version 0.8.0 added the base of the Saga family. In a Saga game every player makes one character, from a calling and a
place of origin the ruleset offers, and plays it through a day's budget of fights, duels and journeys that a new day
refills. A character walks between places, wears gear, buys and sells at a shop, keeps gold in a bank that pays
interest, and fights monsters a round at a time on a page of its own. It can also challenge another character standing
in the same place to a duel, and every fight, duels included, is kept in a log to read blow by blow. The family has its
own pages (`/character`, `/place`, `/inventory` and `/fight`), its own API calls, a daily task that gives each character
its new days, and Brackenmoor as its demo; the admin dashboard's Game family card now switches between all three
families. The Orders family learned to offer an order only the places it may name, and the Hall of Fame now says how a
round ended. Hearthvale, Reedmere and the War Chronicle run on 0.8 as well.

More game rulesets follow, one at a time, in the add-ons repository, and the plan for the engine is in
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

[docs/INSTALL.md](docs/INSTALL.md) has the details, and [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) explains the code
layout and the tests. [docs/API.md](docs/API.md) describes the JSON API for players' own tools, while
[docs/RULESETS.md](docs/RULESETS.md) and [docs/MODULES.md](docs/MODULES.md) cover how to install and write rulesets
and modules. [docs/GAME_LIST.md](docs/GAME_LIST.md) explains the optional public game list, which an admin turns on in
the admin panel, and [docs/ENGINE_PLAN.md](docs/ENGINE_PLAN.md) plans the engine releases after 0.1.0.

To try it locally:

```bash
php -S localhost:8000 -t public public/router.php
```

## License

RealmForge is a clean-room rewrite ([docs/CLEAN_ROOM.md](docs/CLEAN_ROOM.md)). Only the concepts of the original games
are used, the [audit](docs/CLEAN_ROOM_AUDIT.md) checked every file at the relicense, and later code is written under
the same policy. Everything in it (code, text, art, data and docs) is licensed under
[Creative Commons BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) or any later version with the same
terms, which makes it free and non-commercial. See [LICENSE](LICENSE).

The games are new works inspired by the classic SRGames door games. They use none of the originals' names, text,
art or data.

### Art credits

The RealmForge logo, the favicon and the app icons are images I generated, credited as generated by Dragonsys, and
licensed under CC BY-NC-SA 4.0 like the rest of the repository. The engine's copies are `public/assets/logo.png`,
`public/assets/favicon.png`, `public/favicon.ico`, `public/assets/apple-touch-icon.png` and
`public/assets/icon-192.png` and `icon-512.png`; the README's banner is `docs/images/realmforge-logo.webp`.
