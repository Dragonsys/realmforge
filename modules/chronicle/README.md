# War chronicle

*A public page of the round's latest battles, with a link in the menu.*

| | |
|---|---|
| Name | `chronicle` |
| Version | 1.3.2 |
| Module API | 2 |
| Families | empire |
| Rulesets | all (`*`) |
| License | CC BY-NC-SA 4.0 or later |

## What it does

Every resolved attack is written down: who attacked whom, with which attack type, and who won. The page at
`/m/chronicle` lists the round's latest battles, and the menu links to it. It is the example module in RealmForge's
[MODULES.md](../../docs/MODULES.md), which walks through its files.

The admin panel's **Modules** page holds its settings: the page's title and menu link, how many battles it shows (5 to
200), and whether the menu links to it. Each player's **Preferences** page adds one option, to show only the battles
that player's own empire fought. The module uses two hooks. `empire.attack_resolved` records a battle inside the
attack's transaction, and `nav.links` adds the menu link.

## State

This is version 1.3.2. It shipped with RealmForge 0.1.0 as 1.0.0 and stayed unchanged through 0.4.0, and it now needs
RealmForge 0.8 or 0.9 (`"engine": "^0.8 || ^0.9"`). Version 1.1.0 added a banner at the top of its page, the module's first use of its own
pictures (an `assets/` folder and an `images` section in `module.json`,
[MODULES.md](../../docs/MODULES.md#images)). Pictures came in module API 2, so the module moved from API 1 to API 2,
though it uses nothing else from API 2. Version 1.1.1 reworded this README. Version 1.2.0 swapped the banner for a new
one of a campaign table under lamplight, a slim WebP file in the same shape as the add-on modules' banners. A server
with no picture for it (the file removed, or the module not serving its files) shows the page as it was. Version 1.3.0
adds the `engine` range that every module's `module.json` now has to name, 1.3.1 widened it to take RealmForge 0.8, and 1.3.2 moves it on to 0.9 and drops 0.7.

## Installing

It comes with the engine. On the admin panel's **Modules** page, **Install** it, then **Switch on**.

## Files

| File | What it holds |
|------|---------------|
| `module.json` | The manifest: name, title, version, API, images, class, families, rulesets, hooks, settings and preferences |
| `Chronicle.php` | The module's class: its listener (`recordBattle`), its menu filter (`menuLink`) and the page |
| `migrations/0001_battles.sql` | Its table of battles |
| `views/chronicle.php` | The page's template, which shows the banner with `$modImg` |
| `assets/banner.webp` | The banner, served at `/module/assets/chronicle/banner.webp` |
| `README.md` | This page |

## License

[Creative Commons BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) or any later version: free to
share and adapt, not for commercial use.
