# War chronicle

*A public page of the round's latest battles, with a link in the menu.*

| | |
|---|---|
| Name | `chronicle` |
| Version | 1.0.0 |
| Module API | 1 |
| Families | empire |
| Rulesets | all (`*`) |
| License | CC BY-NC-SA 4.0 or later |

## What it does

Every resolved attack is written down: who attacked whom, with which attack type, and who won. The page at
`/m/chronicle` lists the round's latest battles, and the menu links to it. It is the example module in RealmForge's
[MODULES.md](../../docs/MODULES.md), which walks through its files.

- **Settings** (admin panel, **Modules**): the page's title and menu link, how many battles it shows (5 to 200), and
  whether the menu links to it.
- **Preference** (each player's **Preferences** page): show only the battles my empire fought.
- **Hooks:** `empire.attack_resolved` records a battle inside the attack's transaction; `nav.links` adds the menu
  link.

## State

Version 1.0.0, shipped with RealmForge since 0.1.0 and unchanged through 0.4.0. It stays on module API 1: the engine
now offers API 2 as well, but a module on API 1 loads and runs exactly as before, and this one needs nothing from
API 2.

## Installing

It comes with the engine. On the admin panel's **Modules** page, **Install** it, then **Switch on**. Its tested-version
entry is in `config/modules.php`.

## Files

| File | What it holds |
|------|---------------|
| `module.json` | The manifest: name, title, version, API, class, families, rulesets, hooks, settings and preferences |
| `Chronicle.php` | The module's class: its listener (`recordBattle`), its menu filter (`menuLink`) and the page |
| `migrations/0001_battles.sql` | Its table of battles |
| `views/chronicle.php` | The page's template |
| `README.md` | This page |

## License

[Creative Commons BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) or any later version: free to
share and adapt, not for commercial use.
