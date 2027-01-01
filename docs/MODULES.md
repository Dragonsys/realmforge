# Modules

A module adds a feature to a RealmForge game without changing the engine: a new page, something that happens on an
event, a link in the menus. Every game family shares the module system. The design is in
[REALMFORGE_PLAN.md](REALMFORGE_PLAN.md#modules); this page is for admins who install modules and for people who
write them.

The example module, [`modules/chronicle`](../modules/chronicle), keeps a public page of the round's battles. It uses
most of the API 1 parts described below (not forms or the admin menu), and from API 2 only its banner
([Images](#images)).

## Contents

- [For admins](#for-admins)
- [A module's folder](#a-modules-folder)
- [The manifest](#the-manifest)
- [The class and its hooks](#the-class-and-its-hooks)
- [Hook points](#hook-points)
- [API versions](#api-versions)
- [The host](#the-host)
- [State between moves](#state-between-moves)
- [The map](#the-map)
- [Settings and preferences](#settings-and-preferences)
- [Tables](#tables)
- [Pages](#pages)
- [Images](#images)
- [Trust](#trust)

## For admins

Modules live in `modules/<name>/` in the project folder (or in `modules.dir`, if you set it). To add one, copy its
folder there. The admin panel's **Modules** page then lists it. The page is one table with a row for each module. A
line above it counts the modules installed and how many of them are active and inactive (and how many are off for this
ruleset, or have lost their folder), then how many more are in the folder and not installed, how many installed
modules do not fit this game, and how many modules are hidden. The columns are:

| Column | What it shows |
|--------|---------------|
| Module | The module's title, with its version and name under it. |
| Description | The manifest's `description`, and the module's problems or its pictures' warnings. |
| Status | **Active** (installed, switched on, running), **Inactive** (switched off, or switched on but not running, with the reason), **Off for this ruleset** (with the reason), **Not installed**, or **Folder missing** (installed, but its folder is gone). Each is a word with its own colour. A module that does not fit this game also says why in words under its status (see below). |
| Family | Yes or No, with the reason: whether the manifest's `families` lists this server's family (or `*`). |
| Engine | Yes or No, with the reason: whether the module's `api` is one this core offers (1 up to its API version, 2). The manifest's `engine` range must take this engine too; if it does not, the column says so. |
| Author | The manifest's `author`. |
| Installed | When it was installed (UTC), and the version installed. |
| Actions | The buttons below. |

By default the page hides the modules that do not fit the game you are running: a module that is not installed and is
not for this server's family ("Needs the saga family"), needs a newer module API than this engine offers ("Needs engine
module API 3"), or is off for the running ruleset ("Off for this ruleset: works with baronies, shires"). A link above
the table, **Show all modules (n hidden)**, lists them too, and **Hide modules that don't fit** goes back; both keep the
sort, and the choice is part of the address (`/admin/modules?show=all`), so it works without JavaScript. A module you
have installed is never hidden, even when it no longer fits (after you switch the ruleset): it stays listed with the
reasons, so you can switch it off or remove it. A module that fits has no such line.

Click a column heading to sort by it (Module, Status, Family, Engine, Author or Installed); click it again to reverse the
order. The sort is part of the address (`/admin/modules?sort=status&dir=desc`), so it works without JavaScript. When any
module gives a `category`, the table is grouped by category, in alphabetical order, with the modules that give none
last under "No category". On a narrow screen the table scrolls sideways.

- **Install** checks the module, creates its tables and records it. A module starts switched off.
- A module that cannot be used, such as one on API 1 that names a hook point from API 2, shows the reason instead of
  Install.
- **Switch on** loads it on every page, API call and timed task; **Switch off** stops it. Its data stays. A module
  whose folder holds another version than the installed one cannot be switched on until it is upgraded.
- **Settings** appears for a module that has any.
- A module with pictures ([Images](#images)) may show **Its pictures** in its Description cell: a missing file or a passed limit.
  It is only a warning, and the module runs.
- **Remove** deletes the module's record, settings and players' preferences. You choose whether its tables
  (`mod_<name>_...`) and the state it kept through the host ([State between moves](#state-between-moves)) are kept, so
  that installing it again finds its data, or dropped, which cannot be undone.
- To **upgrade**, replace the folder with the new version's files. The page then offers "Upgrade to x.y.z", which
  runs the new version's migrations. Until then the module is not loaded, so old data never meets new code.

The engine keeps no list of modules it approves. A module is installed, upgraded and switched on when its manifest is sound
and fits this server: its `engine` range takes this engine, it names a module API this core offers, its `families` list this
server's family, and its `rulesets` list the running ruleset. That is the module's own say, so a module of your own, or one from anybody else, goes in
`modules/` and installs the same way as the ones that come with the engine. Nothing has to be registered or hashed first.

Switching the server to another ruleset switches off the modules that do not support it.

### Off for this ruleset

A module can be switched on and still not run on the server's ruleset. Such a module is left out of the game: it
adds no hook, no menu link and no page (`/m/<name>/` answers "not found"), and nothing is written to the error log,
because it is an expected case. The Modules page shows it as **Off for this ruleset** with the reason:

- "Off for this ruleset: works with baronies, shires" or "Needs the saga family": the manifest's `rulesets` or
  `families` does not list the server's (the list says which it does work with);
- "Off for this ruleset: this ruleset gives it no entry under modules": the manifest says `"needs_ruleset_entry": true` (see
  [The host](#the-host)) and the ruleset has no entry for the module in its `modules` section.

The module's switch is not touched, and Switch off still works. The module is loaded again as soon as the ruleset
supports it (an admin switches to a ruleset that has the entry, or the ruleset gains it), with no need to switch it
on again. A module with a real problem, such as a missing class file, is not "off for this ruleset": the page lists
its problems and the error log names it.

Players set a switched-on module's preferences on their **Preferences** page.

## A module's folder

```
modules/chronicle/
    module.json                 the manifest
    Chronicle.php               the class the manifest names
    migrations/0001_battles.sql its tables, applied in name order
    views/chronicle.php         its page templates
    assets/banner.webp          its pictures, served at /module/assets/chronicle/ (Images)
    README.md                   what it does, its state, how to install it, its files, its license
```

The folder's name is the module's name: 2 to 32 lower-case letters, digits or `_`, starting with a letter. The class
is in the namespace `RealmForge\Modules\<Name>`, where `<Name>` is the module name in StudlyCase (`war_log` gives
`RealmForge\Modules\WarLog`). A module may have more PHP files; its class loads them itself.

## The manifest

`module.json`:

```json
{
    "name": "chronicle",
    "title": "War chronicle",
    "description": "A public page of the round's latest battles, with a link in the menu. The example module in docs/MODULES.md.",
    "version": "1.3.1",
    "author": "Dragonsys",
    "license": "CC BY-NC-SA 4.0",
    "engine": "^0.7 || ^0.8",
    "api": 2,
    "images": {"banner": "banner.webp"},
    "class": "Chronicle",
    "families": ["empire"],
    "rulesets": ["*"],
    "hooks": [
        {"hook": "empire.attack_resolved", "method": "recordBattle"},
        {"hook": "nav.links", "method": "menuLink", "priority": 20}
    ],
    "settings": {
        "title": {"type": "string", "label": "The page's title and menu link", "min": 1, "max": 40, "default": "War chronicle"},
        "shown": {"type": "int", "label": "Battles shown on the page", "min": 5, "max": 200, "default": 25},
        "in_menu": {"type": "bool", "label": "Link to the page from the menu", "default": true}
    },
    "preferences": {
        "mine_only": {"type": "bool", "label": "On the war chronicle, show only battles my empire fought", "default": false}
    }
}
```

| Key | What it is |
|-----|------------|
| `name` | The folder's name. |
| `title`, `description` | Shown in the admin panel. `description` is optional, 1 to 300 characters; the Modules table shows it. |
| `category` | Optional, 1 to 32 characters. The Modules table groups modules by it. It needs no `api`, since it only labels the module. |
| `version` | `major.minor.patch`, with an optional `-label`. |
| `author`, `license` | Who wrote it and its license. |
| `engine` | Required. The engine versions it works with, written as a ruleset's is: caret ranges as in Composer, `^0.7` taking 0.7.x (before 1.0 a minor release may break), and up to 8 of them joined by `\|\|`, such as `^0.7 \|\| ^0.8`. A module with no `engine`, a malformed one or one that does not take this engine is refused, and the Modules page says why. Modules written before 0.7.0 need this line added. |
| `api` | The module API version it was written for, 1 or 2. This core offers up to version 2; see [API versions](#api-versions). |
| `class` | The class in `<class>.php`, which extends `RealmForge\Core\Module`. |
| `families`, `rulesets` | Where it runs: lists of family and ruleset keys, or `["*"]` for all. |
| `images` | Optional, and only on `"api": 2`: the module's pictures, key => file name in its `assets/` folder (`banner`, `icon` and keys of its own). See [Images](#images). |
| `needs_ruleset_entry` | Optional, `true` or `false` (default `false`), and only on `"api": 2`. A module that works only where the ruleset gives it an entry under `modules` (see [Limits in the ruleset](#limits-in-the-ruleset)) says `true`: without that entry it is not loaded, so it adds no hooks, menu link or pages. See [Off for this ruleset](#off-for-this-ruleset). |
| `hooks` | The hook points it joins: `hook`, the class's public `method`, and an optional `priority` (default 10). |
| `settings`, `preferences` | Typed fields, see [Settings and preferences](#settings-and-preferences). |

The admin panel shows every problem with a manifest, and a module with any problem cannot be installed. `description`
and `category`, when present, must be text of the length above; a module without them is fine.

## The class and its hooks

```php
namespace RealmForge\Modules\Chronicle;

use RealmForge\Core\Module;

final class Chronicle extends Module
{
    public function recordBattle(array $event): void { /* a listener */ }

    public function menuLink(array $links, array $context): array { return $links; /* a filter */ }
}
```

`$this->module` is a `ModuleContext`. It gives the module:

- `name` and `manifest`, and `api()`, the module API version the manifest names;
- `host()`, the module host, for a module on API 2 ([The host](#the-host)); on API 1 it throws a `ModuleError`;
- `change($event)`, this module's part of the `change` that an `empire.turn_ended` event carries, for a module on API 2
  ([below](#changing-an-empire-from-a-hook)); on API 1 it throws a `ModuleError`;
- `image($key, $size, $alt)` and `images()`, the module's own pictures, for a module on API 2 ([Images](#images)); on
  API 1 both throw a `ModuleError`;
- `random()`, the game's dice (a `Random`), and `limits()`, the ruleset's entry for the module, for a module on API 2
  ([Dice and limits](#dice-and-limits-for-a-listener)); on API 1 both throw a `ModuleError`;
- `map()`, a read-only reader of the running round's map, for a module on API 2 ([The map](#the-map)); on API 1 it throws
  a `ModuleError`;
- `db` (the database) and `clock`;
- `game`, the running game (`FamilyGame`: `rounds()`, `rankings()`, `roundInfo()` and so on);
- `settings()`, `setting($key)` and `preferences($userId)`;
- `table('battles')`, which gives `mod_chronicle_battles`;
- `path('x')`, which gives `/m/chronicle/x`;
- `gameUrl('/empire/bank')`, the address of a page of the game itself as the running ruleset names it (a ruleset may
  rename `/empire` and `/messages`; see [RULESETS.md](RULESETS.md#paths)). Link to a game page with it, never with a
  hand-written path. A module's templates get the same as `$paths->url(...)`.

A hook point either lets handlers **listen** or **filter**:

- A listener gets the event as an array and returns nothing.
- A filter gets the value and a context array, and returns the value, changed or not.

Handlers run by priority, lowest first, and equal priorities run in the order the modules were loaded. A handler that
throws is logged and skipped, and the page or turn goes on. A filter that throws leaves the value as it was.
Listeners of game events (the family's points, `news.posted`, `offer.posted`, `offer.accepted` and `round.ended`) run
inside the action's database transaction, so what they write is kept or rolled back with the action. `player.signup`
and `player.login` run after the account change is saved, and in the Empire family `round.daily` runs outside any
transaction (a module changes each empire in a transaction of its own,
[below](#changing-an-empire-from-a-hook)); in an Orders game it runs inside the settlement's, and in a Saga game outside any, as in the
Empire family.

## Hook points

Core points, in every family:

| Point | Kind | Event or value |
|-------|------|----------------|
| `player.signup` | listen | `user_id`, `username` |
| `player.login` | listen | `user_id` |
| `news.posted` | listen | `round_id`, `subject_id`, `event`, `params`, `public` |
| `round.ended` | listen | `round_id`, `name`, `winner` (the first place's name, or null; also null when first place was shared), `reason` (`time`, `admin`, `remaining`, `goal` or the key the game gave), and `shared` (the names that share first place) only when it was shared |
| `round.daily` (API 2) | listen | `round_id`, `day` (the round's day number: 1 on the day it started), `empires` (the ids of the empires in play, lowest first): the game's daily run is done. In the Empire family it fires outside any transaction, and a module changes each empire with `host()->forEmpire()`. An Orders game fires it only when its turns are a day long (`turns.length_hours` 24), after each settled turn, inside the settlement's transaction: `day` is then the turn's number and `empires` the ids of the sides in play, and there is no `forEmpire()` to use there. A Saga game fires it when a round's characters have all been given a game day, outside any transaction: `day` is the round's day number and `empires` the ids of its characters, and `forEmpire()` refuses there too |
| `offer.posted` (API 2) | listen | `round_id`, `owner` (key), `owner_kind`, `owner_id`, `offer_id`, `kind`, `expires_at`: a shared offer was posted (inside the action's transaction) |
| `offer.accepted` (API 2) | listen | `round_id`, `owner` (key), `owner_kind`, `owner_id`, `offer_id`, `kind`, `paid`, `gave` (resources), `effects` (or null): an offer was taken |
| `nav.links` | filter | a list of `[path, label]` links for the site menu; context `player` (or null) |
| `footer.links` (API 2) | filter | a list of `[path, label]` links for the page footer, printed after Privacy; context `player` (or null) |
| `admin.menu` | filter | a list of `[path, label]` links for the admin panel's menu |

The Orders family adds two listen points (module API 2). Neither carries an order: orders stay sealed from modules until the turn is settled.

| Point | Kind | Event |
|-------|------|-------|
| `orders.set` | listen | `round_id`, `turn_no`, `side_id`, `units` (the ids of the units whose order was written, changed or taken back), `slots` (the slots of the orders a side gave as a whole, with no unit, that were written, changed or taken back; empty when only units changed), `cleared` (true when they were taken back). It fires inside the write's transaction, once for each call, and not when a rewrite changed nothing |
| `orders.resolved` | listen | `round_id`, `turn_no`: a turn was settled. Its moves are made, the ruleset's `settle` hook has run and what it asked for (new side values, units added or taken away) is done, the next turn is open and each side's report is written; it fires inside the settlement's transaction |

Links must be paths on this site (starting with one `/`); anything else is dropped.

**A module's links in the top bar.** All the links one module adds to `nav.links` share the navigation key
`module:<name>` (the module's name), and sit after the engine's public links and before the ruleset's own links and
My empire. The ruleset's `navigation` section and the admin's Navigation page may hide the key (all of that module's
links at once) or move it (see [RULESETS.md](RULESETS.md#navigation)); the module does not have to do anything. A
module still decides who sees a link, through the `player` in the hook's context. The list a handler returns is read as
before (`[path, label]`). Which handler added each entry is worked out by comparing the list before and after each
handler, so a handler that rewrites the list takes ownership of the entries it adds or changes.

**A module's links in the footer.** `footer.links` works like `nav.links`: a handler adds `[path, label]` pairs, and
the context holds the signed-in `player` (null for a visitor). The footer prints them after Privacy, with the same bars
between the items, on every page that shows the footer, the admin's pages too. All the links one module adds share the
key `module:<name>`, as in the top bar, but the footer keeps its own list: the Navigation page has a Footer links table
(shown only while a module adds footer links) with a Show box and a position for each module, and what the admin saves
there is stored apart from the bar's (`footer_hide` and `footer_order`). Hiding a module's key in the footer leaves its
links in the bar, and the other way round. A ruleset's `navigation` section has no say over the footer's module links. A
module that is switched off or that no longer returns a link has none in the footer. A module on API 1 cannot name the
point (see [API versions](#api-versions)).

```php
public function footerLinks(array $links, array $context): array
{
    $links[] = ['/m/chronicle/rules', 'Chronicle rules'];
    if ($context['player'] !== null) {
        $links[] = ['/m/chronicle/mine', 'My battles'];
    }
    return $links;
}
```

```json
{"hook": "footer.links", "method": "footerLinks"}
```

The empire family's points:

| Point | Kind | Event |
|-------|------|-------|
| `empire.founded` | listen | `round_id`, `empire_id`, `user_id`, `name` |
| `empire.turns_spent` | listen | `empire_id`, `action` (null for a plain turn), `turns`, `events` (the ticks' events, added up) |
| `empire.attack_resolved` | listen | `attack_id`, `attacker_id`, `defender_id`, `type`, `won`, `report` (a group attack runs it once per member, with its `group_id` as well) |
| `empire.turn_ended` (API 2) | listen | `kind` (`turn`, `economy`, `day` or `nightly`), `empire_id`, `round_id`, `action` (the focus action the tick ran with, or null), `events` (the tick's own events, not added up) and `change` (what the listeners change the empire with: see [below](#changing-an-empire-from-a-hook)); fires once for each tick, inside the empire's transaction |
| `empire.defeated` (API 2) | listen | `empire_id`, `round_id`, `state` (`dead` or `out`), `reason` (a key the ruleset words as `reason.<key>`), `by` (the empire that brought it down, or null); fires in the transaction of the change that brought the empire down, after its status is saved |

A module that names a point its game does not have is not loaded. The Saga family has no points of its own yet
(it fires the core's, with `round.daily` as its new day), and the Traders family is still to come; each will add points of its
own (battle rounds and so on; moves, trades and port visits), as the Orders family has added its two.

## API versions

A manifest's `api` says which module API the module was written for. This core offers versions 1 and 2, and a
module on version 1 sees exactly what it saw before: nothing is taken away from it.

- **API 1:** the hook points, `ModuleContext`, settings, preferences, tables and pages described above.
- **API 2** adds the [host](#the-host) (`$this->module->host()`) with `Play`, the ruleset's limits for a module,
  [dice and limits for a listener](#dice-and-limits-for-a-listener) (`random()`, `limits()`) and
  [state between moves](#state-between-moves), [changing an empire from a hook](#changing-an-empire-from-a-hook) and
  the points marked (API 2) above: `empire.defeated`, `empire.turn_ended`, `round.daily`, `offer.posted`,
  `offer.accepted` and `footer.links`, and the Orders family's `orders.set` and `orders.resolved`. `Hooks::SINCE` lists the API version each of those points came in, and every
  other point is in API 1. API 2 also adds the module's own [pictures](#images) (`images` in the manifest,
  `$this->module->image()`, `$modImg` in its views, the `/module/assets/` route), which came in RealmForge 0.5. Also
  from 0.5 it adds read-only access to the game's [map](#the-map) (`$this->module->map()`) and the `choice`
  [setting and preference type](#settings-and-preferences) (a drop-down list).

A module on API 1 that calls the host gets a `ModuleError`. One that names a point from API 2 is not loaded: its
manifest has a problem, which the admin's Modules page shows (`hooks[0]: empire.defeated came in module API 2, so
the module must say "api": 2 to use it`). To use the new points, the host or pictures, the module raises its `api` to 2.
The example module, `chronicle`, moved to API 2 with version 1.1.0 for its banner, and uses nothing else from it.

## The host

A module on API 2 changes a player's game through the host, never by writing to the engine's tables. It reaches it
as `$this->module->host()`, already bound to the module, and has one entry:

```php
$result = $this->module->host()->play($userId, 'slots', function (Play $play): array {
    $roll = (int)$play->random()->between(1, 100);
    $play->settle($roll > 90 ? $play->stake() * 5 : -$play->stake(), ['event' => 'slots', 'public' => $roll > 99]);
    return ['roll' => $roll];
}, ['stake' => $bet, 'turns' => 1]);
```

`play(int $userId, string $kind, callable $move, array $options = []): array` runs `$move(Play $play)` in **one
database transaction**, after checking that

- a round is running and open (`no_round`, `round_closed`),
- the player has an empire in it, in play (`no_empire`, `empire_out`),
- the ruleset allows the module (`module_off`, below), and that the day's count is not used up (`daily_limit`).

The empire's row is locked for the whole move. A refusal, or any exception from the move, rolls back everything
together: the turn cost, the stake, whatever the move settled, the state it kept and the day's count.

This is the Empire family's host. An Orders game has no stake or turn cost to charge, and a side plays by writing sealed
orders, which a module may not write for a player, so there `play()` and `forEmpire()` both refuse with `module_off`, which
is also what any module without an entry in the ruleset's `modules` section gets. A module in an Orders game listens to its
two points and reads the map; it does not play. A Saga game has no host calls yet either: its characters act through the family's
own pages and actions, so `play()` and `forEmpire()` refuse with `module_off` there as well, and a module listens to the core's points
only (Saga has no map yet, so `map()` answers null).

`$kind` is a short lower-case word for the sort of move (`slots`, `ticket`); the move reads it as `$play->kind()`.
The options are:

| Option | What it is |
|--------|------------|
| `stake` | A whole number, at least 1, of the ruleset's `resource` for the module. It is refused with `stake_too_high` above the cap and with `not_enough` above the balance (`bad_stake` for anything below 1). |
| `turns` | The turn cost: a number, or a range `[lowest, highest]` rolled once with the game's dice and paid as an action's turns are. It replaces the ruleset's default for the module. A game that does not count turns (WorldCalendar) ignores it. `no_turns` when the player cannot pay. |

`play()` answers `kind`, `stake`, `resource`, `net` (what the move settled), `balance` (of `resource`, afterwards),
`turns` (charged) and `result` (what the move returned, an array, or empty).
Like `forEmpire()`, it starts a change of its own, so it cannot run inside another one (a `ModuleError`): call it from
the module's own page or action, never from a listener inside a turn.

### Play

What `$move` gets (`RealmForge\Core\Play`):

| Method | What it does |
|--------|--------------|
| `stake()`, `resource()`, `kind()` | What the player put up, already checked against the cap (0 when there is none); the resource the ruleset names for the module (a `ModuleError` when it names none); the kind. |
| `balance(?string $resource = null)` | The player's balance of a resource now, with what the move has settled: the stake's resource by default. Read only. |
| `random()` | The game's `Random`, so a test can fix the dice. |
| `state()`, `keep(array $values)` | State between moves, below. |
| `settle(int $net, array $notice = [])` | The one way to pay or take: the net change of the stake's resource, above 0 to pay the player and below 0 to take. Refused with `not_enough` when it would take the player below nothing. It is saved in the move's transaction. A `notice` with an `event` (a lower-case word of up to 24 characters) posts news `module.<name>.<event>`: `params` and `public` (the public feed) are the notice's, and `net`, `stake`, `kind` and `resource` are added to its parameters. The ruleset words it in its language file as `news.module.<name>.<event>`. |
| `pool(string $key, int $amount)` | Pays a positive amount from the player into a round pool, or a negative one out of the pool to the player, in the pool's own resource, and answers what the pool holds. Neither side goes below empty: `not_enough` (the player) or `pool_short` (the pool). Only for a pool the ruleset's `allow` lists as `pool.<key>`, otherwise `module_not_allowed`. A lottery pays part of a prize from the overseer's pool this way. |

Everything a move does to the player goes through `Play`, so it is applied once, with the turn cost, in the empire's
own transaction.

### Limits in the ruleset

What a module may do is the ruleset's decision, not the module's: the ruleset's `modules` section
([RULESETS.md](RULESETS.md#the-config-file)) has an entry for each module that may use the host.

```php
'modules' => [
    'casino' => ['resource' => 'gold', 'max_stake' => 500, 'max_stake_share' => 0.025, 'daily' => 20, 'turns' => 1,
        'allow' => ['pool.jackpot']],
],
```

- `resource`: what the module stakes and settles in.
- `max_stake` and `max_stake_share`: the most one move may stake, as a number and as a share of the player's balance of
  `resource`. The cap is the lower of the two (a fortieth of the cash, and never more than 500); with neither, only
  the balance limits a stake.
- `daily`: moves a day for each player. A day is a UTC day; only moves that went through are counted.
- `turns`: the default turn cost of a move, a number or a range.
- `allow`: what the module may change besides its stake's resource: resource keys, meter keys, round pools as
  `pool.<key>`, and for [changes from a hook](#changing-an-empire-from-a-hook) also timed effects as
  `effect.<modifier>` and `notice`. A resource or meter listed here may be changed from a hook; the stake's resource is
  not allowed there unless it is listed too.

A module with no entry gets no host rights: every `play()` is refused with `module_off`, so rulesets and modules that
know nothing of the host are unchanged. An entry may be empty, which allows moves with no stake and no resource.
The schema checks the section, so a bad entry is named when the ruleset is loaded.

A module whose pages and hooks make no sense without an entry (a lottery that can only play through the host) says
`"needs_ruleset_entry": true` in its manifest. On a ruleset with no entry for it, even an empty one, it is not loaded
at all. Otherwise it would show a menu link and a page that can only say "not available in this game", and run its
hooks for nothing. The admin's Modules page shows it as [off for this ruleset](#off-for-this-ruleset), and it comes
back by itself on a ruleset that has the entry. A module that works without an entry (one that only listens, for
example) leaves the key out. The key is refused on `"api": 1`, which has no host.

### Changing an empire from a hook

Two points let a module act on an empire when the game, not the player, moves it on: `empire.turn_ended` (after every
tick) and `round.daily` (after the daily run). Both go through one object, an `EmpireChange`
(`RealmForge\Core\EmpireChange`), which says what the module wants and leaves the doing to the engine.

**`empire.turn_ended`.** It fires from `TurnService::apply()`, which every tick of every turn model goes through, so it
covers each turn spent and each plain tick that an attack, op or module move pays its turns with (`kind` `turn`), each
economy tick of a ContinuousWithActions game (`economy`), each slot of a WorldCalendar day (`day`) and the nightly run
(`nightly`). A spend of three turns fires three times; `empire.turns_spent` is unchanged and fires once, after them.
The event carries `change`; the listener asks its own context for the module's part of it:

```php
public function onTurnEnded(array $event): void
{
    $change = $this->module->change($event);          // this module's EmpireChange
    if ($event['kind'] === 'economy' && $change->balance('gold') > 5000) {
        $change->take('gold', 100);                    // a tax on the rich
        $change->notice('levy', ['amount' => 100]);
    }
}
```

**`round.daily`.** The empire family fires it after its daily run (the daily prize, the ruleset's `daily()` items and
the rest), only when the round is still open. The module changes each empire it chooses through
`$this->module->host()->forEmpire(int $empireId, callable $change)`:

```php
public function onDaily(array $event): void
{
    $empires = $event['empires'];
    $draw = $this->module->random()->between(0.0, 1.0);
    $winner = $empires[min(count($empires) - 1, (int)floor($draw * count($empires)))];
    $this->module->host()->forEmpire($winner, fn(EmpireChange $c) => $c->add('gold', 1000));
}
```

`forEmpire()` takes the empire's row lock, runs the callable, applies what it asked for and saves, in **one transaction
for that empire**, not one for all of them, since the daily run has none. A failure rolls back that empire only and is
thrown again to the module, which may catch it and go on with the next empire. It refuses with `no_round`,
`round_closed`, `no_empire`, `empire_out` and `module_off`, and cannot run inside another change (a `ModuleError`; a
listener of `empire.turn_ended` uses the `EmpireChange` of its event instead). A module on API 1 has no host and so no
`forEmpire()`.

**What an `EmpireChange` does.** Nothing happens while the module asks. The engine applies everything after the last
listener has run (for `forEmpire()`, after the callable returns), in the same transaction, in the order asked, so a turn
that fails takes the changes with it.

| Method | What it asks for |
|--------|------------------|
| `empireId()` | The empire's id. |
| `balance($resource)`, `meterValue($meter)` | What the empire holds as the change started. Read only; not limited by `allow`. |
| `add($resource, $amount)`, `take($resource, $amount)` | Give or take a whole number (at least 1) of a resource. A `take` is clamped to what the empire holds: a resource never goes below nothing. |
| `moveMeter($meter, $by)` | Move a meter up or down; it stays between its lowest and highest value. |
| `setEffect($modifier, $value, $minutes)` | A timed effect for 1 to 43200 minutes from now: a multiplier above 0 (1.1 is +10%), or for a `+` name a number to add. It is stored as source `mod:<name>` and replaces the module's earlier effect on the same modifier, so a listener that sets it every tick does not pile them up. |
| `notice($event, $params = [], $public = false)` | News for the empire, `module.<name>.<event>` (the event is a lower-case word of up to 24 characters), worded by the ruleset as `news.module.<name>.<event>`. It is not mailed. |

Each of the five asking methods answers `true` when the change will be applied and `false` when the ruleset does not
allow it. Bad input (a resource or meter the ruleset does not have, an amount below 1, a bad event name, a number that
is not finite) is a programming error and throws `InvalidArgumentException`.

**`allow` decides.** A change is made only when the ruleset's `modules.<name>.allow` lists its key: the resource or
meter key, `effect.<modifier>` or `notice`. A module with no entry changes nothing. What is not allowed is left out, not
thrown: the method answers `false`, the rest of the change goes on, and the server log gets one line for each module and
key (not one a tick), so an admin sees that the ruleset forgot it. Nothing is thrown into the turn for it.

**Who made the change.** A listener only gets the event, so the module's identity comes from its context: the event's
`change` is the set of everything every listener asks for, and `$this->module->change($event)` hands this module its own
part, bound to its name. Calling it on API 1 is a `ModuleError`.

**A listener that fails.** As at every point, a listener that throws is logged and skipped and the turn goes on.
For this point it also loses what it had asked for in that event (changes asked before the throw would otherwise be
half of something), while the other modules' changes are applied. A change that cannot be applied (a database error)
is logged and the rest go on.

**The cost when nobody listens.** Firing is checked first: when no module listens to `empire.turn_ended`, a tick builds
no event and no change; it costs one array lookup. `round.daily` loads the empires' ids only when a module listens.

### Dice and limits for a listener

A listener has no `Play`, so its context gives it the two things a move gets from one:

- `$this->module->random()` is the game's dice, the very `Random` that `Play::random()` gives a move (the one the game
  was built with), so a test that fixes the game's dice fixes a daily draw too. A listener draws from it, not from
  `random_int()` or the engine's internals, and so stays testable. `between($min, $max)` gives a float from `$min` to
  `$max`, both included; to pick from a list, draw from 0 to 1 and scale it, as the example below does.
- `$this->module->limits()` is the module's entry in the ruleset's `modules` section as a read-only `ModuleLimits`, or
  `null` when the ruleset has none (no host rights, nothing allowed). Its fields are `module`, `resource`, `maxStake`
  (`max_stake`), `maxShare` (`max_stake_share`), `daily`, `turns` (a number, a `[lowest, highest]` pair or null) and
  `allow` (a list of keys); each is null (`allow` empty) when the entry leaves it out. `allows($key)`,
  `allowsPool($pool)` and `cap($balance)` answer the common questions. A listener reads it to size a prize to the
  `resource` or to skip a ruleset that has not allowed the change it wants.

Both are API 2 only; a module on API 1 gets a `ModuleError` that says so. A context always has a game (the loader
builds it when the game boots), so neither can fail for want of one.

```php
public function onDaily(array $event): void
{
    $limits = $this->module->limits();
    if ($limits === null || !$limits->allows('gold') || $event['empires'] === []) {
        return;
    }
    $n = count($event['empires']);
    $pick = min($n - 1, (int)floor($this->module->random()->between(0.0, 1.0) * $n));
    $this->module->host()->forEmpire($event['empires'][$pick], fn(EmpireChange $c) => $c->add('gold', 1000));
}
```

### State between moves

A move reads and keeps its own state, such as a streak or an unfinished game. `$play->state()` answers what the module
kept for this player in this round (name => value), and `$play->keep(['streak' => 3, 'last' => null])` stores each
name given (`null` forgets it) and leaves the rest. A name is lower-case letters, digits and `_`, starting with a
letter, up to 64 characters, and a value is plain data (up to 60,000 bytes as JSON). It lives in the core table
`module_state` (`database/migrations/core/0011_module_state.sql`): module, owner key (`empire:12`), round, name, value
and update time. Only `Play` reads and writes it, and a module has its own state apart from any other module's.

The engine keeps its count of the day's moves in the same table, under a name that starts with `_`, out of the
module's sight; it is saved and rolled back with the move, and the count restarts each UTC day.

State goes with the round's purge when the round ends. When the admin removes a module it is dropped or kept as the
module's tables are, and a module installed again finds the kept state.

## The map

A module on API 2 may read the running round's map, when the ruleset has one (the `map` section,
[RULESETS.md](RULESETS.md#the-map)). `$this->module->map()` answers a read-only `MapReader`, or null when the ruleset has
no map; on API 1 it throws a `ModuleError`, like the other API 2 helpers. The reader has no way to place, move or remove
anything, though writes may come in a later API. It reads the round that is running now, through the same view as the
Map page and `GET /api/v1/map`, so what a module sees is what the game shows. With fog of war (`map.rules.fog`, see
[RULESETS.md](RULESETS.md#map-rules)) the reader of a module sees nothing by itself, since it has no player. Call
`$map->as($userId)` for the reader of what that player sees, from their own empire's place. A ruleset with no fog
shows every reader the whole map.

| Method | Answers |
|--------|---------|
| `kind()` | `grid`, `hex` or `graph`, from the ruleset |
| `view()` | The map as the page reads it: `round_id`, `kind`, `width`, `height`, `neighbours`, `terrain`, `places` (each with `visible`), `links`, `you`, `fog` and `counts`; null when no round is running or it has no map yet |
| `places()` | Every place: `key`, `seq`, `x`, `y`, `terrain`, `name`, `terrain_name`, `visible` and `occupants`, and, in an Orders game whose ruleset says who holds places (`placeOwners()`), `holder`: null, or the holder's `kind`, `ref`, `name`, `mine`, `tone` and `label`. Holding is public, so fog does not hide it |
| `place($key)` | One place with the places next to it (each with its step cost), or null |
| `occupants($place = null)` | What stands on the map, in one place or all: `kind` (`empire`, `camp`, `item` or, in an Orders game, `unit`), `ref` (its id), `place` (the key) and `name` |
| `whereIs($kind, $ref)` | The place a thing stands on (`key`, `name`, `terrain`, `terrain_name`, `x`, `y`), or null: also when fog hides it |
| `as($userId)` | The same reader, for what that player sees (their fog); with no fog it changes nothing |

```php
$map = $this->module->map();
if ($map !== null) {
    $where = $map->whereIs('empire', $event['empire_id']);   // null when it is not on the map
}
```

## Settings and preferences

Settings are set by the admin, on the module's settings page. Preferences are set by each player, on their
Preferences page. Both are declared in the manifest as fields:

| Key | What it is |
|-----|------------|
| `type` | `bool`, `int`, `string` or `choice`. A `choice` needs `"api": 2`. |
| `label` | The form's label. |
| `min`, `max` | For `int`, the range (default 0 up to the form's limit, 999,999,999; set `min` to allow negative values); for `string`, the length (default 0 to 255). |
| `options` | Only for `choice`, and required there: an object of `"key": "label"` pairs, at least two. Each key is 1 to 64 lower-case letters, digits or `_`, starting with a letter; each label is text shown in the list. |
| `default` | Used until a value is saved. It must fit the type and range; for a `choice` it must be one of the keys. |
| `help` | Optional text shown after the field. |

A `choice` is shown as a drop-down list of the labels, and the module reads the saved key as a string:

```json
"settings": {
    "placement": {"type": "choice", "label": "Where the link goes", "default": "header",
        "options": {"header": "Top bar", "footer": "Footer"}}
}
```

```php
$where = $this->module->setting('placement');   // "header" or "footer"
```

Values are checked against the type on save; nothing is saved while any value is wrong, and a `choice` accepts only one
of its keys. An unticked `bool` box saves `false`. A stored value that no longer fits the manifest (after an upgrade,
or a `choice` whose key was dropped) falls back to the default.

## Tables

A module's migrations in `migrations/*.sql` run on install and on upgrade, in name order, once each. They are
recorded in `schema_migrations` as `module/<name>/<file name without .sql>`. Each statement may only create, change,
fill or drop the module's own tables, named `mod_<name>_...`. `CREATE TABLE`, `ALTER TABLE` (no renames), `DROP TABLE`,
`CREATE INDEX`, `INSERT`, `UPDATE` and `DELETE` are allowed; anything else stops the install before any statement
of that file runs (earlier files stay applied). A module's PHP code may read the engine's tables (the chronicle reads
`empires`), but should write only its own.

A module on API 2 that only needs a few values per player (a streak, a half-played game) keeps them as
[state between moves](#state-between-moves) and needs no table.

## Pages

A module adds pages in its class's `routes()` method. Every path is put under `/m/<name>/`:

```php
public function routes(ModuleRoutes $routes, Web $web): void
{
    $routes->get('', fn(): string => $web->view->render('chronicle', ['title' => 'War chronicle']));
    $routes->post('vote', fn(): string => $this->vote($web));
}
```

`$web` has the views (with the module's `views/` folder searched first, inside the site's layout), CSRF tokens, the
session, the language strings, the signed-in player (`$web->players`) and the server settings. A form must carry
`$csrf->field()` and its handler must check `$web->csrf->validRequest()`. Templates escape every value with `e()`.
The module API has no admin sign-in check, so a page meant only for admins must do its own check.
The field also carries a one-time token, so a module's form runs once however often it is sent (a double click, a
reload), and a repeat goes to the page the first one redirected to, with its message. For that, the handler ends in a
redirect and leaves its message with `$web->session->flash()`, while a handler that shows a page keeps nothing.

A module's page sits inside the site's layout, so it takes the ruleset's page width, stylesheet and the player's theme
like every player page (see [RULESETS.md](RULESETS.md#layout-and-style) and
[RULESETS.md](RULESETS.md#colours-and-themes)). It has no sections of its own: the section keys (`empire.stores` and
the rest) belong to the engine's pages, a ruleset's `layout` cannot place a module's content, and a module's template
does not call `$ui->open()`. Its content fills the page, and running text should stay readable on a wide window: put
it in a `.card` (direct paragraphs and lists in a card stop at 75 characters) or give a table the room it needs.

## Images

A module may show pictures of its own: a banner across the top of its page, an icon, and any others it wants. As with a
ruleset's pictures ([RULESETS.md](RULESETS.md#images)), a picture sits beside the text and never replaces it, so a
module with no pictures looks exactly as before. Pictures need module API 2 (`"api": 2`) and RealmForge 0.5 or later;
the module's `engine` range says which engine versions it runs on.

```
modules/chronicle/
    module.json         "images": {"banner": "banner.webp"}
    assets/banner.webp  the file
```

- **Files.** They go in the module's own `assets/` folder, one folder with no sub-folders. A name is plain: up to 64
  letters, digits, dots, dashes and underscores, ending in `.png`, `.jpg`, `.jpeg`, `.webp` or `.gif`. SVG is not
  accepted, because it is a document that can carry script, and a module has no stylesheet route. The same file may be
  used for several keys.
- **`images` in `module.json`.** An object of key => file name. `banner` (across the module's page) and `icon` (the
  module's own, beside its name) are the usual two; any other key is free for the module to use itself, written as a
  short lower-case word (1 to 32 letters, digits and `_`, starting with a letter). The manifest check refuses
  `images` that is not an object, a key that is not such a word, a file name that is not a plain name with one of those
  extensions (SVG and `.css` included), and `images` with files on API 1. A module with such a problem cannot be
  installed, like any manifest problem.
- **Limits and warnings.** At most 300 files, each at most 512 KB and 1024 pixels on a side (2400 for a file used only
  as the `banner`), the same limits as a ruleset's. They are warnings, not refusals: the admin's **Modules** page shows,
  in the module's row, a file that is missing, one that is not a readable image and a limit that is passed, and the module
  runs anyway, with the text where a picture is missing.
- **Serving.** `GET /module/assets/{module}/{file}` sends the file with its image type, `Cache-Control: public,
  max-age=31536000, immutable`, its length and `nosniff`, like a ruleset's picture. The address carries a version taken
  from the file's content (`?v=` and the first 12 digits of its SHA-256), so a changed file has a new address. The
  Content-Security-Policy (`img-src 'self'`) is unchanged. It serves a file only when the module is installed, switched
  on and running on this server (the same conditions as its pages under `/m/<name>/`, so not while it is [off for this
  ruleset](#off-for-this-ruleset)), when the installed version is the one in the folder, when the name is a valid image
  name of a file inside `assets/` (a link that leads out of it does not count). Everything else, including an unknown
  module, a missing file, `..` and any other path trick, is a plain 404 that says nothing about why.
- **In the module's class.** `$this->module->image('banner', 'banner')` returns an `<img>` tag, or an empty string when
  there is nothing to show: no such key, a file that is missing or cannot be read, or a module that is not serving its
  files. The text then stays alone. The arguments are the key, the size (`icon`, the default, `card` or `banner`, the
  classes `img-icon`, `img-card` and `img-banner` of the engine's stylesheet) and the alt text. The alt text is empty
  unless given, since the page prints the words beside a picture; the `banner`'s default is the module's title. The tag
  has the file's own width and height, `loading="lazy"` and no inline style, the same as a ruleset's. A module on API 1
  that calls it gets a `ModuleError`. `$this->module->images()` gives the `ModuleImages` object that both use.
- **In the module's views.** A template gets the module's own pictures as `$modImg`, with the same arguments:
  `<?= $modImg->tag('banner', 'banner') ?>`. `$img` stays the ruleset's pictures, so a module's page can show both.
  Admin pages show no pictures at all, and an admin template of a module gets none.
- **The menu.** A menu link is a `[path, label]` pair, so a module's icon beside its link is not offered.
- **Art.** Pictures belong to the module's author and carry the module's license, never an original game's art
  ([CLEAN_ROOM.md](CLEAN_ROOM.md)). The chronicle's banner is a painted campaign table under lamplight, a slim WebP
  file of 2172 by 434 pixels, about 5:1 like the add-on modules' banners.

The example module's banner is the first use: `module.json` says `"images": {"banner": "banner.webp"}`, and its template
starts with `<?= $modImg->tag('banner', 'banner') ?>`.

## Trust

Modules are trusted PHP, not sandboxed: a module can do anything the game can. The engine keeps no list of modules
it has reviewed, and the migration check keeps a module's tables apart, but neither makes untrusted code safe. Install only
modules you have read or whose author you trust.

Modules shipped with RealmForge are written new under its license, CC BY-NC-SA 4.0 or later. A third-party module
states its own license in its manifest.
