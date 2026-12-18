# The game list

The game list is a public directory of running games at **https://games.dragonsys.org**, so players can find a game to
join. It is shared by every Dragonsys game engine: RealmForge, bnt-enhanced, and any engine that adds the feature
later. This page is the protocol every listed game follows, and how RealmForge implements it. Give this page to
anyone adding the list to another engine: everything above [RealmForge's side](#realmforges-side) applies to every
engine.

Until the list has its own repository, this page is where the protocol lives. When it moves, this page will link to
the new place and keep only RealmForge's side.

## Contents

- [How it works](#how-it-works)
- [A game's listing](#a-games-listing)
- [Joining and leaving](#joining-and-leaving)
- [How the list checks games](#how-the-list-checks-games)
- [What players see](#what-players-see)
  - [Views and their looks](#views-and-their-looks)
- [Rules for the list](#rules-for-the-list)
- [Adding the list to an engine](#adding-the-list-to-an-engine)
  - [Serving the listing file](#serving-the-listing-file)
- [RealmForge's side](#realmforges-side)

## How it works

The list reads each game; games never send anything to the list.

1. A game whose admin opts in publishes a small JSON file about itself at a fixed address on its own site.
2. The admin joins by giving the list the game's address. The list reads the file there and adds the game only if the
   file answers and says it is opted in.
3. The list reads every game again on a schedule, and drops a game that stops answering.

**Why it works this way:** only a game's own site can answer at its own address, so a listing proves itself. No
game holds a key or a password for the list, and no game can change another game's entry. A game also never has to
make an outgoing request, so it needs no extra PHP extension and its security headers stay as they are.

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
  "engine": { "key": "realmforge", "name": "RealmForge", "version": "0.5.0" },
  "game": { "key": "baronies", "name": "Ashen Baronies", "family": "empire" },
  "signup_open": true,
  "players": 42,
  "active_players": 17,
  "round": { "name": "Round 1", "starts_at": "2026-12-29T17:09:00Z", "ends_at": "2027-01-28T17:09:00Z" },
  "icon": "https://rf.dragonroost.org/favicon.ico",
  "updated_at": "2026-12-17T10:00:00Z",
  "extra": { "Turns a day": "24" }
}
```

| Field | Needed | What it holds |
|-------|--------|---------------|
| `format` | yes | The version of this protocol, `1`. The list ignores a listing with a format it does not know. |
| `url` | yes | The game's address, the same one the file sits under (no trailing slash). The list refuses a listing whose `url` is not the address it read it from. |
| `name` | yes | The game's name, 1 to 80 characters. |
| `description` | yes | The admin's short description, 1 to 500 characters of plain text (no HTML, no Markdown). |
| `language` | yes | The game's language as a language tag, such as `en` or `de-AT`. |
| `engine` | yes | `key` (lower case letters, digits and dashes, such as `realmforge` or `bnt-enhanced`), `name` (for people) and `version` (the engine's version, `MAJOR.MINOR.PATCH`). |
| `game` | no | Which variant of the engine is being played: `key` and `name` (a RealmForge ruleset, or a BNT modifier set such as `blitz`), and optionally `family` (the engine's kind of game). Leave it out when the engine has only one game: the list then shows the engine's name and uses the engine's view and look. |
| `signup_open` | yes | `true` if a new player can sign up now. |
| `players` | yes | The total number of players in the game, or `null` if the admin hides the player counts. |
| `active_players` | yes | How many of those players played in the last 7 days, or `null` when `players` is `null` (the admin hides both counts together). Never more than `players`. |
| `round` | no | The current round: `name` (optional), `starts_at` and `ends_at` (either may be `null` if not set). Leave the field out if the game has no rounds. |
| `icon` | no | The full address of a square picture (PNG or ICO, at least 16 pixels) on the game's own host. |
| `updated_at` | yes | When the listing's details last changed. |
| `extra` | no | Up to 8 more facts for players, as names and values, both plain text (names up to 32 characters, values up to 100). The list shows them as they are, so an engine can describe what only it has, such as how resets work. |

Times are in UTC, written as ISO 8601 with a `Z`, such as `2027-01-28T17:09:00Z`. All text is UTF-8 plain text: the list
escapes it when showing it, and never shows it as HTML. Leave out what is not set; the list ignores fields it does not
know, so a later format can add fields without breaking older lists.

**No personal data.** A listing never names players or admins, and never gives an email address. The player counts are
the only thing about players, and the admin can hide them.

## Joining and leaving

**Joining:** the game's admin page has a "Join the game list" link to:

```
https://games.dragonsys.org/join?url=<game address, URL-encoded>
```

The list's join page reads the listing at that address. If it answers and is valid, the list shows the admin the entry
as players will see it and a button to add it; if not, it says what is wrong (no file, a field missing, the wrong
`url`). The link is plain navigation: the game sends nothing to the list itself, so no setting, header or extension
changes for it.

**Leaving:** the admin turns the listing off, so the file answers `404`. The list drops the game at its next check. The
admin page can also link to `https://games.dragonsys.org/leave?url=<game address>`, where the list checks at once and
removes the game if the file is gone.

**Changing details:** change them in the game. The list picks them up at its next check; nothing has to be resent.

## How the list checks games

- The list reads every listed game about once an hour, with the user agent `GameList/1 (+https://games.dragonsys.org)`.
- A read succeeds when the file answers `200` with a valid listing whose `url` matches. The time of the last
  successful read is shown as "last checked".
- A game that answers `404` is removed at once: its admin has opted out.
- A game that fails in any other way (no answer, an error, a broken listing) stays listed but is marked as not
  answering; after 3 days of failures it is removed. The admin joins again to come back.
- The list follows no redirects. Reads give up after 10 seconds.

## What players see

- **https://games.dragonsys.org**: every listed game, newest round first, with a filter by engine, game and language,
  and whether sign-up is open.
- **https://games.dragonsys.org/<engine key>**: the same, for one engine (for example `/realmforge`), in that
  engine's own look (see [Views and their looks](#views-and-their-looks)).
- **https://games.dragonsys.org/<engine key>/<game key>**: the games of one game within an engine (for example
  `/realmforge/baronies`), in that game's own look if it has one, else the engine's. Only games that give a `game` are
  in these views.
- **https://games.dragonsys.org/games.json**: the whole list as JSON, the same filters as query parameters. Each entry is
  the game's listing as last read, plus `checked_at` (the last successful read) and `answering` (`true` or `false`).
- Each listed game can link to the list, to the whole list or to its own engine's view.

### Views and their looks

Each engine's view, and each game's view within it, can look like the game it is for. The looks belong to the list,
not to the games: they are files in the list's own repository, chosen by whoever runs the list, so a listed game can
never change how the list looks.

A look is a folder in the list's repository, `looks/<engine key>/` for an engine and `looks/<engine key>/<game key>/` for
one game, holding any of:

| File | What it changes |
|------|-----------------|
| `look.json` | The view's title, a short introduction (plain text), and the order and labels of the columns. |
| `style.css` | The view's stylesheet, loaded after the list's own, so it only has to change what differs (colours, fonts, background, the table's look). |
| `header.png` (or `.jpg`, `.webp`) | A picture across the top of the view. |
| `background.png` (or `.jpg`, `.webp`) | A picture behind the page, used from `style.css`. |
| `icon.png` | The view's icon, in the browser tab and beside the title. |

A game's look falls back to its engine's for anything it leaves out, and an engine's look falls back to the list's
plain look. A view with no look folder uses the plain look. Looks hold no script, and their pictures are served from
the list's own site.

## Rules for the list

These are for the list's own code, and are here so that engine builders know what the list will accept.

- It reads `https` addresses only, on the standard port, and refuses an address that points to a private, local or
  reserved network address.
- It accepts one game per address. Two different addresses are two games, even on one host.
- It stores only what the listing gives, and keeps no history beyond the last good read.
- It shows every text field escaped, and links only to the game's own `url` and `icon`.

## Adding the list to an engine

What an engine needs, in any language:

1. **An opt-in in its admin**, off by default: turn the listing on or off, write the description, and choose whether
   to show the player counts.
2. **The listing file** at `/.well-known/game-listing.json`, built from the game's live state on each request (or
   cached for a few minutes), answering `404` while the listing is off.
3. **A "Join the game list" link** in the admin, to the join page with the game's address, and a "Leave" link.
4. **Optionally**, a link for players to the list (or to its view for the engine).
5. **The list's address as a setting**, defaulting to `https://games.dragonsys.org`, so a test install can point at a
   test list.

Pick an engine `key` that no other engine uses, and keep it the same for good; the list groups games by it.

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
`/.well-known/acme-challenge/` still works, or the next certificate renewal fails.
## RealmForge's side

RealmForge implements format 1 (issue [#72](https://github.com/Dragonsys/realmforge/issues/72)). It makes no outgoing
request and needs no extra PHP extension: the list reads the game, and the admin's links are plain navigation.

### The admin page

**Admin → Game list** (`/admin/game-list`; admin only, with the form token) is there while the server runs a whole
game. It has the four settings below and, once the game is listed, the listing as it will be published (pretty-printed
and escaped) and a "Join the game list" link. A "Leave the game list" link is always there. The page says that the
description and the player counts are public.

| Setting | Default | Rule |
|---------|---------|------|
| List this game | off | While off, the listing file answers `404`. |
| Description | empty | 1 to 500 characters of plain text (line breaks are kept; no other control characters). Needed while the game is listed. |
| Show the player counts | on | When off, `players` and `active_players` are both `null`. |
| The list's address | `https://games.dragonsys.org` | An `https://` address (a port is allowed) with no path beyond `/`, no query, no fragment and no sign-in details. A closing slash is dropped. Empty means the default. |

The four are one server setting, `game_list` in the `settings` table (JSON, no migration). A form with any bad value
stores nothing, and a save runs in one transaction. Resetting the Settings page and switching the ruleset leave it as it
is: it is the admin's own opt-in. After a ruleset switch, check the description.

The links are `<list address>/join?url=<game address, URL-encoded>` and `<list address>/leave?url=<game address,
URL-encoded>`. The Leave link is shown whether the game is listed or not, so the admin can use it after turning the
listing off.

### The listing file

`GET /.well-known/game-listing.json` is built from the live state on every request (`Core\GameListing`). It is answered
before the session starts, so it never sets a cookie, and it never redirects.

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
| `engine` | `key` `realmforge`, `name` `RealmForge`, `version` the engine's version without a pre-release suffix (`0.5.0-dev` is `0.5.0`) |
| `game` | The running ruleset's `key` and `name`, and its family (`empire`) as `family` |
| `signup_open` | `true` while a round is running (or a tournament is taking sign-ups) and the ruleset has not closed joining (`FamilyGame::signupOpen()`); `false` with no round |
| `players` | The empires in play in the running round (`FamilyGame::playerCount()`), `0` with no round, `null` when the admin hides the counts |
| `active_players` | The empires in play whose last turn was spent, or that were founded, in the last 7 days (`GameListing::ACTIVE_DAYS`, `FamilyGame::activePlayerCount()`); the same rule as the War page's idle check (`last_turn_at`, else the founding time). `0` with no round, `null` with `players`, never more than `players` |
| `round` | The running round's `name`, `starts_at` and `ends_at`; left out when no round is running |
| `icon` | The game's address plus the ruleset's favicon (`images.favicon`, with its version in the query); left out when the ruleset has none |
| `updated_at` | The later of the time the admin last saved the Game list settings and the start of the running round (once it has started); the time of the request when neither is known |

`signup_open` and `players` are current on every read, but `updated_at` does not move when they change.

### The game's address

The engine has no address of its own to read, so `url` is the `app.url` setting (`config/config.php`, empty by default)
when it is set, and otherwise the scheme and host of the request. The scheme is `https` when the request came over HTTPS,
directly or through a proxy that sends `X-Forwarded-Proto: https`. Behind a proxy that changes the host, or when the
admin opens the site by another name, set `app.url` in `config/local.php` to the address players use, for example
`https://rf.dragonroost.org`. A value that is not an `https://` address with no path is not used, and the listing then
answers `404` rather than guess; so does a request whose host is not a plain name with an optional port. The admin page
shows the address it gives the list.

### For players

While the game is listed, the page footer has a "Find other games" link to `<list address>/realmforge`, the list's view
for RealmForge, right after the Privacy link. It belongs to the engine, not to a module, so the Navigation page does not
hide or move it: turning the listing off removes it.
