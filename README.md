# RealmForge

One PHP engine for four browser empire games in the style of the 1990s BBS door games: build up an empire of land,
people and armies on a daily budget of turns, spy on your neighbours, form alliances, and fight your way to the top
of the Hall of Fame before the round ends.

Each game is a **ruleset** on top of the shared engine, and a server runs one of them:

| Ruleset | Game | Setting |
|---------|------|---------|
| `barren` | Ashen Baronies | Post-apocalyptic baronies |
| `falcon` | The Glass Falcon | Fantasy counties with races, spells and a daily prize |
| `solar` | Sovereign Stars | Space empires built on planets |
| `arcadia` | Shires of Arcady | Medieval shires, one action per in-game day |
| `corner` | Corner Kings | Optional: rival street-food vendors in one city, a smaller business war |
| `seventh` | Seventh Day | Optional: gods competing for followers with miracles, alliances and banishment |

RealmForge is also the planned base for two more engine families on the same core: **Saga** (character RPGs,
[docs/SAGA_PLAN.md](docs/SAGA_PLAN.md)) and **Traders** (space trading,
[docs/TRADERS_PLAN.md](docs/TRADERS_PLAN.md)).

**Status:** early development. The engine is in place and playable on the made-up test ruleset: accounts, empires,
land, units, buildings, all three turn models, combat, spells and covert ops, diplomacy and alliances, messages,
markets and trade, rounds that end into a Hall of Fame, an admin panel with background backups, a JSON API, and
modules that add features without changing the engine. The four games come next, phase by phase, following
[docs/REALMFORGE_PLAN.md](docs/REALMFORGE_PLAN.md).
Changes are listed in [docs/CHANGELOG.md](docs/CHANGELOG.md).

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
[docs/MODULES.md](docs/MODULES.md) how to install and write modules.

To try it locally:

```bash
php -S localhost:8000 -t public public/router.php
```

## License

RealmForge is a clean-room rewrite ([docs/CLEAN_ROOM.md](docs/CLEAN_ROOM.md)): only the concepts of the original
games are used, and the [audit](docs/CLEAN_ROOM_AUDIT.md) checked every file. Everything in it (code, text, art, data
and docs) is licensed under [Creative Commons BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) or any
later version with the same terms: free and non-commercial. See [LICENSE](LICENSE).

The games are new works inspired by the classic SRGames door games. They use none of the originals' names, text,
art or data.
