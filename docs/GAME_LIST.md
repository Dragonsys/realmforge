# The game list

The game list is a public directory of running games at **https://games.dragonsys.org**, so players can find a game to
join. It is shared by every Dragonsys game engine: RealmForge, bnt-enhanced, and any engine that adds the feature
later. This page is the protocol every listed game follows, and how RealmForge implements it. Give this page to
anyone adding the list to another engine: everything above [RealmForge's side](#realmforges-side) applies to every
engine.

The list's own code lives in its own repository, [Dragonsys/games-list](https://github.com/Dragonsys/games-list). The
protocol stays on this page until it moves there. The list's server needs (PHP, MariaDB, cPanel) are in that
repository's `docs/INSTALL.md`, not here.

## Contents

- [How it works](#how-it-works)
- [A game's listing](#a-games-listing)
  - [Fields](#fields)
  - [Limits](#limits)
  - [The icon](#the-icon)
- [Registering, joining and leaving](#registering-joining-and-leaving)
  - [Registering: POST /register](#registering-post-register)
  - [Leaving: POST /unregister](#leaving-post-unregister)
  - [By hand: join and leave pages](#by-hand-join-and-leave-pages)
- [How the list checks games](#how-the-list-checks-games)
- [What players see](#what-players-see)
- [Styling a game's own page](#styling-a-games-own-page)
- [Rules for the list](#rules-for-the-list)
- [Adding the list to an engine](#adding-the-list-to-an-engine)
  - [Serving the listing file](#serving-the-listing-file)
- [RealmForge's side](#realmforges-side)

## How it works

The list reads each game. A game sends the list one small request, with its own address, to say it is there or gone.

1. A game whose admin opts in publishes a small JSON file about itself at a fixed address on its own site.
2. The game tells the list its address: one `POST` to the list's `/register`. The list reads the file at that address
   and adds the game only if the file answers and says it is opted in. (An engine that cannot make an outgoing
   request can send the admin to the list's join page instead.)
3. The list reads every game again on a schedule, and drops a game that stops answering.
4. When the admin turns the listing off, the game tells the list with a `POST` to `/unregister`. The list removes the
   game only if the file now answers `404`.

**Why it works this way:** only a game's own site can answer at its own address, so a listing proves itself. The
list trusts only what it reads from the game, never what a request says. So the request carries nothing but the
address, and no game holds a key or a password for the list. Nobody can add a game that has not opted in, change
another game's entry, or remove a game that is still opted in. A game needs no extra PHP extension for it: curl, or
PHP's own http stream wrapper, is enough.

**Opting in is the admin's choice.** A game is never listed unless its admin turns the listing on, and turning it off
takes the game off the list.

## A game's listing

The game publishes its listing at:

```
<game address>/.well-known/game-listing.json
```

`<game address>` is the address players open, with no trailing slash, for example
`https://rf.dragonroost.org/.well-known/game-listing.json`. A game in a sub-folder publishes under that folder:
`https://example.org/game/.well-known/game-listing.json`.

- **While the admin has opted in:** answer `200` with `Content-Type: application/json; charset=utf-8`, the listing
  below, and `Access-Control-Allow-Origin: *` (so anyone may read the feed from a browser).
- **Otherwise:** answer `404`. Do not say why: an unlisted game looks like any site without the file.
- The listing must not need a sign-in, a cookie or a redirect to another host.
- Keep it under 16 KB. The list ignores anything larger.

### Fields

```json
{
  "format": 1,
  "url": "https://rf.dragonroost.org",
  "name": "Ashen Baronies at Dragonroost",
  "description": "A fast post-apocalyptic round: 30 days, new players welcome.",
  "language": "en",
  "engine": { "key": "realmforge", "name": "RealmForge", "version": "0.6.0" },
  "game": { "key": "baronies", "name": "Ashen Baronies", "family": "empire" },
  "signup_open": true,
  "players": 42,
  "active_players": 17,
  "round": { "name": "Round 1", "starts_at": "2026-12-29T17:09:00Z", "ends_at": "2027-01-28T17:09:00Z" },
  "icon": "https://rf.dragonroost.org/favicon.png?v=3",
  "updated_at": "2026-12-17T10:00:00Z",
  "extra": { "Turns a day": "24" }
}
```

| Field | Needed | What it holds |
|-------|--------|---------------|
| `format` | yes | The version of this protocol, `1`. The list ignores a listing with a format it does not know. |
| `url` | yes | The game's address, the same one the file sits under (no trailing slash). The list refuses a listing whose `url` is not the address it read it from. |
| `name` | yes | The game's name, 1 to 80 characters. |
| `description` | yes | The admin's short description, 1 to 500 characters of plain text (no HTML, no Markdown; line breaks are kept). |
| `language` | yes | The game's language as a language tag, such as `en` or `de-AT` (up to 35 characters). |
| `engine` | yes | `key` (lower case letters, digits and dashes, 1 to 40 characters, such as `realmforge` or `bnt-enhanced`; not one of the [reserved keys](#rules-for-the-list)), `name` (for people, up to 80 characters) and `version` (the engine's version, `MAJOR.MINOR.PATCH`). |
| `game` | no | Which variant of the engine is being played: `key` (the same rules as the engine's, but any key is allowed) and `name` (a RealmForge ruleset, or a BNT modifier set such as `blitz`), and optionally `family` (the engine's kind of game, up to 40 characters). Leave it out when the engine has only one game: the list then shows the engine's name and uses the engine's view and look. |
| `signup_open` | yes | `true` if a new player can sign up now. |
| `players` | yes | The total number of players in the game (a whole number from 0 to 1,000,000,000), or `null` if the admin hides the player count. |
| `active_players` | yes | How many players played in the last 7 days, or `null` if the admin hides the active player count. It is independent of `players`: either may be a number while the other is `null`. When both are numbers, it is never more than `players`. |
| `round` | no | The current round: `name` (optional, up to 80 characters), `starts_at` and `ends_at` (either may be `null` if not set). Leave the field out if the game has no rounds. |
| `icon` | no | The full `https` address of the game's picture, on the game's own host. See [The icon](#the-icon). |
| `updated_at` | yes | When the listing's details last changed. |
| `extra` | no | Up to 8 more facts for players, as names and values, both plain text (names up to 32 characters, values up to 100). The list shows them as they are, so an engine can describe what only it has, such as how resets work. |

Times are in UTC, written as ISO 8601 with a `Z`, such as `2027-01-28T17:09:00Z`. All text is UTF-8 plain text, which
the list escapes when showing it and never shows as HTML. Leave out what is not set. The list ignores fields it does
not know, so a later format can add fields without breaking older lists.

**No personal data.** A listing never names players or admins, and never gives an email address. The player counts are
the only thing about players, and the admin can hide each of them.

### Limits

The list refuses a listing that breaks one of these, and says which field. Check them in the engine, so the admin hears
about a bad value when it is saved and not from the list.

- The listing is JSON, no larger than 16 KB, and its `url` is the address it was read from (at most 255 characters).
- Text fields have no control characters and no text-direction overrides, and are not blank. Only `description` may
  have line breaks (and tabs).
- Keys (`engine.key`, `game.key`) are 1 to 40 characters: lower case letters, digits and dashes, starting with a
  letter or digit.
- `engine.version` is three whole numbers with dots, `1.2.3`. A suffix such as `-dev` is not allowed.
- The counts are whole numbers, never negative, never more than 1,000,000,000.
- Times are UTC with a `Z`.

### The icon

`icon` is optional. When it is there, the list downloads it once and shows its own copy, because showing a game's icon
from the game's own server would tell that server about every visitor of the list.

The address is a full `https` address on the game's own host, on the standard port, up to 255 characters. The picture
is up to 64 KB and at most 1024 by 1024 pixels. PNG, JPEG, GIF, WebP, BMP and ICO are read, while SVG and anything that
is not a picture are refused. The list makes a new 64 by 64 PNG from it (a picture that is not square is centred, and
transparency is kept) and keeps nothing of the original.

The list fetches it when the game joins, when the `icon` address in the listing changes (or the list's copy is
missing), and about once a week as a conditional request with the stored `ETag` and `Last-Modified`. A failed fetch is
tried again a day later and never stops a game from joining or being checked.

**Put a version in the icon address** (`.../favicon.png?v=3`) and change it whenever the picture changes. The list asks
again only when the address changes or the weekly recheck comes round, so without a version a new picture can take a
week to show.

## Registering, joining and leaving

An admin turns the listing on in the game; the game then registers itself. Turning it off unregisters. The list also
has plain join and leave pages for the admin to use by hand.

### Registering: POST /register

```
POST https://games.dragonsys.org/register
Content-Type: application/x-www-form-urlencoded

url=https%3A%2F%2Frf.dragonroost.org
```

- The body is one form field, `url`: the game's address, as in its listing (no trailing slash).
- Send no cookie, token or key, but do send a clear user agent, such as
  `RealmForge/0.6.0 (+https://rf.dragonroost.org)`.
- Send it from the game's server, not from the admin's browser.
- Send it when the admin turns the listing on, and again whenever the listing's details change while it is on: the
  admin saves the listing's settings, a round starts, ends or is renamed, or the game switches to another ruleset.
  Send it **after** the game has saved the change, so the file the list reads already answers. The list reads the game
  at once, while the request waits, so allow it up to 10 seconds.
- Only `POST` is answered, and a read of the address gets `405`. The answers are JSON with `Cache-Control: no-store`.
- Do not follow a redirect, and use `https` (an engine may allow plain `http` for a test list on the same computer).

The list answers JSON, and it counts each request against the same limit as its join page.

| When | HTTP | Body |
|------|------|------|
| The game is new on the list | `201` | `{"ok":true,"status":"added","name":"Ashen Baronies at Dragonroost"}` |
| The game was listed; its entry is refreshed | `200` | `{"ok":true,"status":"updated","name":"..."}` |
| The address is missing or not one the list reads (not `https`, a port, a query, sign-in details, not an address at all) | `400` | `{"ok":false,"error":"<plain reason>"}` |
| The game's listing answers `404` (the admin has not opted in, or the file is not served) | `404` | `{"ok":false,"error":"..."}` |
| The listing came but is not valid (not JSON, over 16 KB, a field missing or wrong, a `url` that is not the game's address) | `422` | `{"ok":false,"error":"..."}` |
| Too many requests from this address | `429` | `{"ok":false,"error":"..."}` |
| The game could not be read (no answer, a refused connection, a redirect, any status other than `200` and `404`, or a host that does not resolve to a public address) | `502` | `{"ok":false,"error":"..."}` |
| The list is full and the game is new (a listed game can still be refreshed) | `503` | `{"ok":false,"error":"..."}` |

`name` is the game's name from its listing. `error` is a plain sentence for the admin, and it can name a field of the
listing. Show it as text, escaped: it comes from outside the game.

**What the list does:** it reads the listing at `<game address>/.well-known/game-listing.json` exactly as it does every
hour (see [How the list checks games](#how-the-list-checks-games)), checks every field, and adds or refreshes the
entry with what it read. It fetches the icon once. Nothing from the request, except the address, is used.

**Why this is safe:** the list trusts only what it reads from the game's own address. A request for an address whose
listing is not there, or is not valid, adds nothing. A request for someone else's game can only make the list read
what that game already publishes, and the entry is the one the game itself gave. The list limits how many requests one
address may make, and reads only public `https` hosts, so it cannot be used to reach private addresses. Neither request
needs or sets a cookie.

### Leaving: POST /unregister

```
POST https://games.dragonsys.org/unregister
Content-Type: application/x-www-form-urlencoded

url=https%3A%2F%2Frf.dragonroost.org
```

Send it when the admin turns the listing off, after the game has saved the setting, so the listing already answers
`404`. The list reads the game's listing at once and removes the game **only if the listing now answers `404`**. So
only the game itself can take itself off the list, and a request for a game that is still opted in removes nothing.

| When | HTTP | Body |
|------|------|------|
| The game was listed and its listing answers `404`: it and its icon are removed | `200` | `{"ok":true,"status":"removed"}` |
| The game still publishes a valid listing: it stays and its entry is refreshed | `200` | `{"ok":true,"status":"still-listed"}` |
| The game was not on the list (the list reads nothing) | `200` | `{"ok":true,"status":"not-listed"}` |
| Not an address the list can read | `400` | `{"ok":false,"error":"..."}` |
| Too many requests | `429` | `{"ok":false,"error":"..."}` |
| The listing could not be read or is not valid: the game stays, and the hourly check decides later | `502` | `{"ok":false,"error":"..."}` |

A failed or missing unregister is not a problem: with the listing off the file answers `404`, so the list removes the
game itself at its next check.

### By hand: join and leave pages

An engine that cannot make an outgoing request keeps the manual way. The admin page has a "Join the game list" link to:

```
https://games.dragonsys.org/join?url=<game address, URL-encoded>
```

The list's join page reads the listing at that address. If it answers and is valid, the list shows the admin the entry
as players will see it and a button to add it; if not, it says what is wrong (no file, a field missing, the wrong
`url`). The link is plain navigation: the game sends nothing to the list itself, so no setting, header or extension
changes for it. It also refreshes an entry that is already there.

The admin turns the listing off, so the file answers `404`, and the list drops the game at its next check. The admin
page can also link to `https://games.dragonsys.org/leave?url=<game address>`, where the list checks at once and
removes the game if the file is gone.

**Changing details:** change them in the game. The list picks them up at its next check; nothing has to be resent.

## How the list checks games

- The list reads every listed game about once an hour, with the user agent `GameList/1 (+https://games.dragonsys.org)`.
  Registering, joining and leaving read the game the same way, at once.
- A read succeeds when the file answers `200` with a valid listing whose `url` matches. The time of the last
  successful read is shown as "last checked".
- A game that answers `404` is removed at once: its admin has opted out.
- A game that fails in any other way (no answer, an error, a broken listing) stays listed but is marked as not
  answering; after 3 days of failures it is removed. The game registers again (or the admin joins again) to come back.
- The list follows no redirects. Reads give up after 10 seconds.

## What players see

- **https://games.dragonsys.org**: the "Complete Games List", every listed game as one row of a table, newest round
  first (a game with no round start counts from when it joined), with a filter by engine, game, language and whether
  sign-up is open. The filters are plain GET forms; the pages use no script.
- **https://games.dragonsys.org/<engine key>**: the same, for one engine (for example `/realmforge`), in that
  engine's own look (see [Styling a game's own page](#styling-a-games-own-page)).
- **https://games.dragonsys.org/<engine key>/<game key>**: the games of one game within an engine (for example
  `/realmforge/baronies`), in that game's own look if it has one, else the engine's. Only games that give a `game` are
  in these views.
- **https://games.dragonsys.org/games.json**: the whole list as JSON, `{"format": 1, "games": [...]}`, with the same
  filters as query parameters. Each entry is the game's listing as last read, plus `checked_at` (the last successful
  read), `answering` (`true` or `false`) and, when the list holds a copy of the game's icon, `icon_local` (the list's
  own path to it; `icon` stays the game's address).
- Each listed game can link to the list, to the whole list or to its own engine's view.

The table has one row for each game. Its columns are the game (its name as a link, with the icon before it, the
description under it in small text, and a "not answering" mark when it fails), the engine and game with the engine's
version, whether sign-up is open, the players and the active players (each a number, or "hidden"), the round (its
name, start and end), the language, when it was last checked, and the game's own `extra` facts. A look can reorder,
relabel or drop columns.

## Styling a game's own page

For engine and game builders. Each engine's view, and each game's view within it, can look like the game it is for. The
looks belong to the list, not to the games: they are files in the list's own repository, chosen by whoever runs the
list, so a listed game can never change how the list looks, and nothing in a game's listing styles anything. A look
is a pull request to [Dragonsys/games-list](https://github.com/Dragonsys/games-list). The full reference is that
repository's [docs/LOOKS.md](https://github.com/Dragonsys/games-list/blob/dev/docs/LOOKS.md); this section is what
you need to start.

**Where it goes:** a folder in the repository's `looks/` folder, named by the keys from the listing.

```
looks/<engine key>/                  the engine's view      /realmforge
looks/<engine key>/<game key>/       one game's view        /realmforge/baronies
```

Every file is optional.

| File | What it does |
|------|--------------|
| `look.json` | The view's `title` (up to 80 characters), a short `intro` (up to 1000 characters of plain text, escaped), and the `columns`: the table's columns in order, each with a `key` and a `label` (the header text, up to 40 characters). |
| `style.css` | The view's stylesheet. It loads after the list's own, so it only has to change what differs. |
| `header.png` (or `.jpg`, `.webp`) | A picture across the top of the view. |
| `background.png` (or `.jpg`, `.webp`) | A picture behind the page, which `style.css` uses. |
| `icon.png` | The view's icon, in the browser tab and beside the title. |

```json
{
  "title": "Ashen Baronies",
  "intro": "A post-apocalyptic round of baronies. New players welcome.",
  "columns": [
    { "key": "name", "label": "Game" },
    { "key": "signup", "label": "Sign-up" },
    { "key": "players", "label": "Barons" },
    { "key": "round", "label": "Round" }
  ]
}
```

The column keys are `name`, `description`, `game`, `signup`, `players`, `round`, `language`, `checked` and `extra`. A
column left out is not shown; with no `columns`, every column shows. The description sits under the game's name.

**Colours.** The list's look is built on custom properties, so `style.css` can recolour a whole view by setting a few:

| Property | What it colours |
|----------|-----------------|
| `--bg` | The page background |
| `--panel` | The filter bar and other panels |
| `--line` | Lines between rows |
| `--row-alt` | Every other row of the table |
| `--text` | Body text |
| `--muted` | Secondary text |
| `--star` | Headings |
| `--accent` | Links, the buttons and the focus ring |
| `--accent-hover` | A link or button under the pointer |

```css
:root {
    --bg: #001645;
    --panel: #0c2563;
    --accent: #e0a526;
    --accent-hover: #f3c964;
}
h1, .game-link { font-family: Georgia, serif; }
```

There are more properties (for the "Open" and "Closed" pills, the "not answering" badge and form borders), and the
markup's class names, in LOOKS.md. Keep the page background at `#001645`, so every view sits with the list's logo, and
keep every text and background pair at a contrast ratio of at least 4.5:1 (3:1 for large text).

**Pictures.** Name them from `style.css` with a path relative to the look's folder:

```css
body { background: var(--bg) url("background.webp") center top / cover fixed; }
```

Pictures are generated or supplied by the person who adds the look; the list's code makes none. The page allows
pictures and stylesheets from the list's own site only, so a look cannot load anything from another site, and a look
holds no script. The files are served by the list from `/look/<engine key>/<file>` and
`/look/<engine key>/<game key>/<file>`, and nothing else in the folder is served.

**Fallback.** A game's look falls back to its engine's for anything it leaves out, field by field: its own `title`,
`intro` and `columns` win, then the engine's, then the list's plain defaults. The stylesheets stack: the plain look,
then the engine's `style.css`, then the game's, so a game's `style.css` only changes what differs from its engine's. A
header picture and an icon come from the game's folder if it has one, else the engine's. A view with no look folder
uses the plain look. A `look.json` that is not valid is ignored, and a column with an unknown key is left out.

**Trying it.** Run the list locally, as the repository's `docs/DEVELOPMENT.md` says: set up the database,
`php scripts/seed_demo.php` (demo games for four RealmForge rulesets and a bnt-enhanced game), then
`php -S 127.0.0.1:8080 -t public public/router.php`, and open `http://127.0.0.1:8080/realmforge/baronies`. Edit the files
and reload.

**Shipping it.** A look ships with the list's next release: open a pull request to the games-list repository. The
release deploys it. A game's admin does nothing.

## Rules for the list

These are for the list's own code, and are here so that engine builders know what the list will accept.

- It reads `https` addresses only, on the standard port, and refuses an address that points to a private, local or
  reserved network address. It never follows a redirect, connects to the address it checked, gives up after 10 seconds
  and ignores a listing over 16 KB (an icon over 64 KB).
- It accepts one game per address. Two different addresses are two games, even on one host.
- It stores only what the listing gives, the list's own 64 by 64 copy of the icon, and the state of the last reads. It
  keeps no history beyond the last good read.
- It shows every text field escaped, and links only to the game's own `url`. A game's icon is shown from the list's
  own copy, so visitors' browsers never load anything from a game's server.
- Each client address (an IPv6 address counts by its /64) may start 20 reads in 10 minutes from the join, leave,
  register and unregister requests (one use for each request, whatever the answer); past that it gets `429` and the list
  makes no outgoing request. The list holds at most 2000 games. The numbers are settings of the list.
- **Reserved engine keys:** `join`, `leave`, `register`, `unregister`, `privacy`, `look`, `looks`, `assets`, `cron`, `icon`,
  `public`, `src`, `config`, `scripts`, `database`, `storage`, `tests` and `docs` cannot be an engine's key, since the engine
  could not have a page. The list refuses a listing that uses one.

## Adding the list to an engine

What an engine needs, in any language:

1. **An opt-in in its admin**, off by default: turn the listing on or off, write the description, and choose whether
   to show the player counts.
2. **The listing file** at `/.well-known/game-listing.json`, built from the game's live state on each request (or
   cached for a few minutes), answering `404` while the listing is off.
3. **Self-registration, the recommended way:**
   - When the admin turns the listing on, and when the admin saves its settings while it is on, `POST` the game's
     address to the list's `/register` ([the request](#registering-post-register)). Do it after the settings are saved.
   - When the admin turns it off, `POST` to `/unregister`, again after the save.
   - Use the game's public address (a setting for it, such as RealmForge's `app.url`), not whatever address the
     admin's request came in on.
   - Make the request from the server: `https` only, no redirects, a timeout of 10 seconds, a clear user agent
     (`<Engine>/<version> (+<game address>)`). Use curl if it is loaded, else PHP's http stream wrapper, behind a small
     interface so tests can fake it. Use only curl options old libcurl versions have; a server's libcurl may be older
     than 7.85.
   - Keep the last result (when, ok or not, the list's `status` or `error`) and show it on the admin page: for
     example "Listed on games.dragonsys.org (added 2026-12-18 05:10 UTC)", "The list refused it: <reason>" or "Could not
     reach the list: <reason>". Escape the list's text.
   - **Never let a failed request block saving the settings.** The listing is saved; the result says what the list
     said.
   - Add a **Register again** button (a POST with the admin's form token, like any admin form) that tries again.
   - Without a public address, send nothing and show why.
4. **Join and leave links, the manual way**, for an engine that cannot make the requests above: a "Join the game list"
   link to the join page with the game's address, and a "Leave" link. Engines that register themselves can keep
   them as a fallback.
5. **Optionally**, a link for players to the list (or to its view for the engine).
6. **The list's address as a setting**, defaulting to `https://games.dragonsys.org`, so a test install can point at a
   test list.
7. **A version in the icon address**, if the listing has an `icon`, changed whenever the picture changes
   ([The icon](#the-icon)).

Pick an engine `key` that no other engine uses and that is not reserved, and keep it the same for good, because the
list groups games by it. To give the engine's page on the list its own look, see [Styling a game's own page](#styling-a-games-own-page).

### Serving the listing file

The listing has to be built by the game's PHP on each request (it answers `404` while the listing is off), but
`/.well-known/` starts with a dot and is shared with other tools, so the web server needs to send just that one address
to PHP:

- **Leave the rest of `/.well-known/` alone.** cPanel and other hosts use `/.well-known/acme-challenge/` to renew HTTPS
  certificates. Route only `/.well-known/game-listing.json`, never the whole folder.
- **Watch for rules that block dot-paths.** Many `.htaccess` files and server configs refuse every path with a part
  starting with a dot (a rule such as `RewriteRule (^|/)\. - [F]`, or nginx's `location ~ /\.`). The listing rule must
  come before such a rule, or the rule must make an exception for `.well-known`.
- **Don't put a real file there.** A static `game-listing.json` would be served even while the listing is off.
- **Answer it without starting a session.** The list reads the file while the admin's own request, which registers the
  game, is still waiting. A listing that waits on the admin's session would wait until the register request timed out.

**Apache (`.htaccess`), a game with a front controller** (every request that is not a file goes to `index.php`, as in
RealmForge): nothing to add, as long as no rule blocks dot-paths first. The game's router then answers the address.

**Apache, a game with one PHP file per page** (as in BNT): send the address to a small script, near the top of the
`.htaccess` in the game's folder:

```apache
RewriteEngine On
RewriteRule ^\.well-known/game-listing\.json$ game_listing.php [L]
```

`game_listing.php` builds the listing, sends the headers in [A game's listing](#a-games-listing), and answers `404`
while the listing is off. For a game in a sub-folder, the rule goes in that folder's `.htaccess`, so it matches
`<folder>/.well-known/game-listing.json`.

**nginx:**

```nginx
location = /.well-known/game-listing.json {
    rewrite ^ /game_listing.php last;
}
```

**To check it:** with the listing off, `curl -i https://<game>/.well-known/game-listing.json` should give `404` from
the game (not the host's error page, and no `403`); turn it on and it should give `200` and the JSON. Then check that
`/.well-known/acme-challenge/` still works, or the next certificate renewal fails. Then try the whole thing:
`curl -i -d url=https://<game> https://games.dragonsys.org/register` should answer `201` or `200` with `"ok":true`.

## RealmForge's side

RealmForge implements format 1 (issues [#72](https://github.com/Dragonsys/realmforge/issues/72), the listing, and
[#199](https://github.com/Dragonsys/realmforge/issues/199), registering itself). It needs no extra PHP extension: it
registers with curl when that extension is loaded, and with PHP's http stream wrapper (which needs `openssl` for
`https`) when it is not.

### The admin page

**Admin → Game list** (`/admin/game-list`; admin only, with the form token) is there while the server runs a whole
game. It has the five settings below, the registration status with a **Register again** button while the game is listed,
and, once the game is listed, the listing as it will be published (pretty-printed and escaped). The links "Join the
game list" and "Leave the game list" stay under "By hand". The page says that the description and the player counts
the admin chooses to show are public.

| Setting | Default | Rule |
|---------|---------|------|
| List this game | off | While off, the listing file answers `404`. |
| Description | empty | 1 to 500 characters of plain text (line breaks are kept; no other control characters). Needed while the game is listed. |
| Show the player count | on | When off, `players` is `null`. |
| Show the active player count | on | When off, `active_players` is `null`. The two switches are independent: either count can be shown while the other is hidden. |
| The list's address | `https://games.dragonsys.org` | An `https://` address (a port is allowed) with no path beyond `/`, no query, no fragment and no sign-in details. A plain `http://` address is allowed only when its host is this computer (`localhost`, a name ending in `.localhost` or `.test`, or an address in `127.0.0.0/8`), for a test list. A closing slash is dropped. Empty means the default. |

The five are one server setting, `game_list` in the `settings` table (JSON, no migration; the two switches are the keys
`show_players` and `show_active_players`). A setting saved before the active player count had its own switch has only
`show_players`, and then that one switch turns both counts on or off, exactly as it did, until the admin saves the page
again. Nothing is rewritten when the game is updated. A form with any bad value stores nothing, and a save runs in one
transaction. Resetting the Settings page and switching the ruleset leave it as it is, since it is the admin's own
opt-in. After a ruleset switch, check the description.

The manual links are `<list address>/join?url=<game address, URL-encoded>` and `<list address>/leave?url=<game address,
URL-encoded>`. The Leave link is shown whether the game is listed or not.

### Registering with the list

`Core\GameListRegistrar` sends the request described in [Registering: POST /register](#registering-post-register).

| What the admin does | What the game sends, after the save has committed |
|---------------------|---------------------------------------------------|
| Turns the listing on | `POST <list>/register`, `url=<app.url>` |
| Saves the settings while it is on | The same, so the list refreshes the entry |
| Turns it off | `POST <list>/unregister` to the list it was on (the file now answers `404`) |
| Saves with it off and it was off | Nothing |
| Presses **Register again** (`POST /admin/game-list/register`, admin only, with the form token) | `POST <list>/register`; refused with a note when the game is not listed |
| Starts a round, ends one or renames one (by hand), or switches the ruleset | `POST <list>/register`, an update (see below), when the game is listed |
| Nothing: the scheduler ends a round whose time is up, or starts the next one on its own | the same update, once for both |

- **The address sent** is the `app.url` setting. With `app.url` empty, or not an `https://` address with no path, the
  game sends nothing and the page says to set it: the request's host is not guessed for this, since a wrong address
  would be registered under the admin's name. The listing file itself still falls back to the request's host.
- **The request** is a form post with the body `url=<address>` and the headers `User-Agent: RealmForge/<version>
  (+<app.url>)`, `Accept: application/json` and `Content-Type: application/x-www-form-urlencoded`. It has no cookie, no
  token and no key. It goes to `https` only; `http` only when the list's address is a local one (see the table
  above). It follows no redirect and gives up after 10 seconds (5 for an update after a change), and it reads at most 16 KB of the answer.
- **The transport** is behind the small interface `Core\ListTransport`: `CurlListTransport` when the curl extension is
  loaded, `StreamListTransport` otherwise. Tests use a fake. The curl transport uses options libcurl 7.61 has, and the
  protocol limit in whichever form (`CURLOPT_PROTOCOLS_STR` or `CURLOPT_PROTOCOLS`) the server's libcurl knows.
- **The result** is kept in a second row of the `settings` table, `game_list_result` (JSON; no migration), so saving
  the choices never overwrites it and the listing's `updated_at` does not move. It holds the action (`register` or
  `unregister`), the time, the list's address, whether it worked, the kind (`answered`, `refused`, `unreachable` or
  `skipped`), the list's `status`, the game's `name` as the list read it and the reason. The Settings page's reset
  keeps it.
- **What the page says** (the list's own text is escaped, cleaned to one line and cut to 300 characters):

  | The list's answer | The page says |
  |-------------------|---------------|
  | `added` or `updated` | "Listed on games.dragonsys.org (added 2026-12-18 05:10 UTC)" with a link "See the game on the list" to `<list>/realmforge/<ruleset key>` |
  | `removed`, `still-listed`, `not-listed` | "Removed from games.dragonsys.org (...)", "games.dragonsys.org still lists the game, because its listing still answers (...)", "The game was not on games.dragonsys.org (...)" |
  | `"ok":false` with a reason, whatever the HTTP status | "The list refused it: <reason> (...)" |
  | No answer, a timeout, an answer that is not the list's JSON or has an unknown status | "Could not reach the list: <reason> (...)" |
  | Nothing sent (no good `app.url`) | The reason |

- **Updates after a change.** A listed game does not wait for the list's next visit when something in its listing
  changes. A round that starts, ends or is renamed (`RoundService`, whether the admin did it or the scheduler's `rounds`
  task, or a round that ends because a goal was reached) and a switch to another ruleset (`RulesetSwitch`) each send the same
  `POST <list>/register`. It goes out through one hook point, `GameListRegistrar::changed()`, which the round service calls
  through `RoundService::onChange()` and the ruleset switch calls itself. The update waits for the change to commit
  (`Database::afterCommit()`), so it is never sent inside the change's transaction, it is dropped when the change rolls
  back, and several changes in one transaction send one update. The scheduler's `rounds` task holds its updates until it
  is done (`Database::hold()`), so ending a round and starting the next sends one. Nothing is sent while the game is not
  listed or has no good `app.url`. The wait for the list is 5 seconds (`GameListRegistrar::CHANGE_TIMEOUT`), shorter
  than the admin's own save or button, since an admin or the scheduler is waiting on it. The result is kept exactly as
  for a save, so the Game list page shows it. A list that is down or slow never undoes or fails the change. Anything
  that moves **without** a change the game can see, such as a tournament's sign-up window passing its start or the days
  left running out, is not sent, because the list reads the listing again on its own schedule. The game's language and
  its favicon change only with the ruleset or the ruleset package, so a switch covers them.
- **A failure never blocks saving.** The choices are saved first and in their own transaction; the registration
  comes after, never throws, and only leaves a result and a note under the page's heading. The admin retries with
  **Register again**, or uses the Join link by hand.
- **Changing the list's address while the listing is on** registers with the new list and leaves the old list as it was:
  it keeps the game while the file answers. To leave the old list, turn the listing off first, with the old address
  still saved, then change the address.
- While the PHP built-in server (one request at a time) serves both the admin and the listing, the list's read of the
  listing waits for the admin's request, and the registration times out. A real web server (Apache, nginx with PHP-FPM)
  handles both.

### The listing file

`GET /.well-known/game-listing.json` is built from the live state on every request (`Core\GameListing`). It is answered
before the session starts, so it never sets a cookie, never waits on the admin's session, and never redirects.

- **Listed** (the admin turned it on and there is a description): `200`, `Content-Type: application/json; charset=utf-8`,
  `Access-Control-Allow-Origin: *`, `Cache-Control: public, max-age=300`. The JSON is written with unescaped slashes and
  UTF-8 text. The description limit keeps it far below 16 KB.
- **Otherwise**, and for any method but `GET` or `HEAD`: a plain `404` with the text "Not found", with no layout and no
  cookie. While migrations are waiting, every page says `503` "being updated", this one included; the list treats that as
  a failed read, not as leaving.

| Field | Where it comes from |
|-------|---------------------|
| `format` | `1` |
| `url` | The game's address with no closing slash (see below) |
| `name` | The ruleset's name (at most 80 characters) |
| `description` | The admin's description |
| `language` | The language the pages are in (`Lang::locale()`, `en` today) |
| `engine` | `key` `realmforge`, `name` `RealmForge`, `version` the engine's version without a pre-release suffix (`0.6.0-dev` is `0.6.0`) |
| `game` | The running ruleset's `key` and `name`, and its family (`empire`) as `family` |
| `signup_open` | `true` while a round is running (or a tournament is taking sign-ups) and the ruleset has not closed joining (`FamilyGame::signupOpen()`); `false` with no round |
| `players` | The empires in play in the running round (`FamilyGame::playerCount()`), `0` with no round, `null` when the admin hides the player count |
| `active_players` | The empires in play whose last turn was spent, or that were founded, in the last 7 days (`GameListing::ACTIVE_DAYS`, `FamilyGame::activePlayerCount()`); the same rule as the War page's idle check (`last_turn_at`, else the founding time). `0` with no round, `null` when the admin hides the active player count (it does not depend on `players`), never more than `players` when both are sent |
| `round` | The running round's `name`, `starts_at` and `ends_at`; left out when no round is running |
| `icon` | The game's address plus the ruleset's favicon (`images.favicon`, with its version in the query, so a new favicon is a new address for the list); left out when the ruleset has none |
| `updated_at` | The later of the time the admin last saved the Game list settings and the start of the running round (once it has started); the time of the request when neither is known |

`signup_open` and `players` are current on every read, but `updated_at` does not move when they change.

### The game's address

The listing's `url` is the `app.url` setting (`config/config.php`, empty by default) when it is set, and otherwise the
scheme and host of the request. The scheme is `https` when the request came over HTTPS, directly or through a proxy that
sends `X-Forwarded-Proto: https`. Behind a proxy that changes the host, or when the admin opens the site by another name,
set `app.url` in `config/local.php` to the address players use, for example `https://rf.dragonroost.org`. A value that
is not an `https://` address with no path is not used, and the listing then answers `404` rather than guess; so does a
request whose host is not a plain name with an optional port. The admin page shows the address it gives the list.
**Registering needs `app.url`** (see above): set it on any game that is listed.

### For players

While the game is listed, the page footer has a "Find other games" link to `<list address>/realmforge`, the list's view
for RealmForge, right after the Privacy link. It belongs to the engine, not to a module, so the Navigation page does not
hide or move it: turning the listing off removes it.
