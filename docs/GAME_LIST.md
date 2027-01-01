# The game list in RealmForge

The game list is a public directory of running games at **https://games.dragonsys.org**, where players can find a game
to join. Every Dragonsys game engine can take part, and in RealmForge it is an opt-in that the admin turns on. The
protocol itself is written in the [games-list repository][games-list], in [its docs/GAME_LIST.md][protocol]: the
listing's fields and limits, `/register` and `/unregister`, the join and leave pages, how the list checks games, how a
game's page on the list is styled, the reserved engine keys, and what another engine needs to add the list. This page
covers only RealmForge's side: the admin page, the settings, and how the game builds its listing and tells the list about
it. The list's own server needs (PHP, MariaDB, cPanel) are in that repository's `docs/INSTALL.md`.

RealmForge implements format 1 (issues [#72](https://github.com/Dragonsys/realmforge/issues/72), the listing, and
[#199](https://github.com/Dragonsys/realmforge/issues/199), registering itself). It needs no extra PHP extension: it
registers with curl when that extension is loaded, and with PHP's http stream wrapper (which needs `openssl` for `https`)
when it is not.

## Contents

- [The admin page](#the-admin-page)
- [Registering with the list](#registering-with-the-list)
- [The listing file](#the-listing-file)
- [The game's address](#the-games-address)
- [For players](#for-players)

## The admin page

**Admin → Game list** (`/admin/game-list`; admin only, with the form token) is there while the server runs a whole
game. It has the five settings below, the registration status with a **Register again** button while the game is listed,
and, once the game is listed, the listing as it will be published (pretty-printed and escaped). The links "Join the
game list" and "Leave the game list" stay under "By hand" (see [the join and leave pages][by-hand] in the protocol). The
page says that the description and the player counts the admin chooses to show are public.

| Setting | Default | Rule |
|---------|---------|------|
| List this game | off | While off, the listing file answers `404`. |
| Description | empty | 1 to 500 characters of plain text (line breaks are kept; no other control characters). Needed while the game is listed. |
| Show the player count | on | When off, `players` is `null`. |
| Show the active player count | on | When off, `active_players` is `null`. The two switches are independent: either count can be shown while the other is hidden (see [the player counts][counts]). |
| The list's address | `https://games.dragonsys.org` | An `https://` address (a port is allowed) with no path beyond `/`, no query, no fragment and no sign-in details. A plain `http://` address is allowed only when its host is this computer (`localhost`, a name ending in `.localhost` or `.test`, or an address in `127.0.0.0/8`), for a test list. A closing slash is dropped. Empty means the default. |

The five are one server setting, `game_list` in the `settings` table (JSON, no migration; the two switches are the keys
`show_players` and `show_active_players`). A setting saved before the active player count had its own switch has only
`show_players`, and then that one switch turns both counts on or off, exactly as it did, until the admin saves the page
again. Nothing is rewritten when the game is updated. A form with any bad value stores nothing, and a save runs in one
transaction. Resetting the Settings page and switching the ruleset leave it as it is, since it is the admin's own
opt-in. After a ruleset switch, check the description.

The manual links are `<list address>/join?url=<game address, URL-encoded>` and `<list address>/leave?url=<game address,
URL-encoded>`. The Leave link is shown whether the game is listed or not.

## Registering with the list

`Core\GameListRegistrar` sends the requests the protocol calls [register][register] and [unregister][unregister].

| What the admin does | What the game sends, after the save has committed |
|---------------------|---------------------------------------------------|
| Turns the listing on | `POST <list>/register`, `url=<app.url>` |
| Saves the settings while it is on | The same, so the list refreshes the entry |
| Turns it off | `POST <list>/unregister` to the list it was on (the file now answers `404`) |
| Saves with it off and it was off | Nothing |
| Presses **Register again** (`POST /admin/game-list/register`, admin only, with the form token) | `POST <list>/register`; refused with a note when the game is not listed |
| Starts a round, ends one or renames one (by hand), or switches the ruleset or the game family | `POST <list>/register`, an update (see below), when the game is listed |
| Nothing: the scheduler ends a round whose time is up, or starts the next one on its own | the same update, once for both |

- **The address sent** is the `app.url` setting. With `app.url` empty, or not an `https://` address with no path, the
  game sends nothing and the page says to set it: the request's host is not guessed for this, since a wrong address
  would be registered under the admin's name. The listing file itself still falls back to the request's host.
- **The request** is a form post with the body `url=<address>` and the headers `User-Agent: RealmForge/<version>
  (+<app.url>)`, `Accept: application/json` and `Content-Type: application/x-www-form-urlencoded`. It has no cookie, no
  token and no key. It goes to `https` only; `http` only when the list's address is a local one (see the table
  above). It follows no redirect, gives up after 10 seconds (5 for an update after a change), and reads at most 16 KB of
  the answer.
- **The transport** is behind the small interface `Core\ListTransport`: `CurlListTransport` when the curl extension is
  loaded, `StreamListTransport` otherwise. Tests use a fake. The curl transport uses options libcurl 7.61 has, and the
  protocol limit in whichever form (`CURLOPT_PROTOCOLS_STR` or `CURLOPT_PROTOCOLS`) the server's libcurl knows.
- **The result** is kept in a second row of the `settings` table, `game_list_result` (JSON; no migration), so saving
  the choices never overwrites it and the listing's `updated_at` does not move. It holds the action (`register` or
  `unregister`), the time, the list's address, whether it worked, the kind (`answered`, `refused`, `unreachable` or
  `skipped`), the list's `status`, the game's `name` as the list read it and the reason. The Settings page's reset
  keeps it.
- **What the page says** (the list's own text is escaped, cleaned to one line and cut to 300 characters; the
  `status` values are the ones the protocol's [register][register] and [unregister][unregister] answers carry):

  | The list's answer | The page says |
  |-------------------|---------------|
  | `added` or `updated` | "Listed on games.dragonsys.org (added 2026-12-18 05:10 UTC)" with a link "See the game on the list" to `<list>/realmforge/<ruleset key>` |
  | `removed`, `still-listed`, `not-listed` | "Removed from games.dragonsys.org (...)", "games.dragonsys.org still lists the game, because its listing still answers (...)", "The game was not on games.dragonsys.org (...)" |
  | `"ok":false` with a reason, whatever the HTTP status | "The list refused it: <reason> (...)" |
  | No answer, a timeout, an answer that is not the list's JSON or has an unknown status | "Could not reach the list: <reason> (...)" |
  | Nothing sent (no good `app.url`) | The reason |

- **Updates after a change.** A listed game does not wait for the list's next visit when something in its listing
  changes. A round that starts, ends or is renamed (`RoundService`, whether the admin did it or the scheduler's `rounds`
  task, or a round that ends because a goal was reached) and a switch to another ruleset or game family (`RulesetSwitch`) each send the
  same `POST <list>/register`. It goes out through one hook point, `GameListRegistrar::changed()`, which the round
  service calls through `RoundService::onChange()` and the ruleset switch calls itself. The update waits for the change
  to commit (`Database::afterCommit()`), so it is never sent inside the change's transaction, it is dropped when the
  change rolls back, and several changes in one transaction send one update. The scheduler's `rounds` task holds its
  updates until it is done (`Database::hold()`), so ending a round and starting the next sends one. Nothing is sent
  while the game is not listed or has no good `app.url`. The wait for the list is 5 seconds
  (`GameListRegistrar::CHANGE_TIMEOUT`), shorter than the admin's own save or button, since an admin or the scheduler is
  waiting on it. The result is kept exactly as for a save, so the Game list page shows it. A list that is down or slow
  never undoes or fails the change. Anything that moves **without** a change the game can see, such as a tournament's
  sign-up window passing its start or the days left running out, is not sent, because the list reads the listing again
  on its own schedule. The game's language and its favicon change only with the ruleset or the ruleset package, so a
  switch covers them.
- **A failure never blocks saving.** The choices are saved first and in their own transaction; the registration
  comes after, never throws, and only leaves a result and a note under the page's heading. The admin retries with
  **Register again**, or uses the Join link by hand.
- **Changing the list's address while the listing is on** registers with the new list and leaves the old list as it was:
  it keeps the game while the file answers. To leave the old list, turn the listing off first, with the old address
  still saved, then change the address.
- While the PHP built-in server (one request at a time) serves both the admin and the listing, the list's read of the
  listing waits for the admin's request, and the registration times out. A real web server (Apache, nginx with PHP-FPM)
  handles both.

## The listing file

`GET /.well-known/game-listing.json` is built from the live state on every request (`Core\GameListing`), in the shape
the protocol describes under [A game's listing][listing]. It is answered before the session starts, so it never sets a
cookie, never waits on the admin's session, and never redirects.

- **Listed** (the admin turned it on and there is a description): `200`, `Content-Type: application/json; charset=utf-8`,
  `Access-Control-Allow-Origin: *`, `Cache-Control: public, max-age=300`. The JSON is written with unescaped slashes and
  UTF-8 text. The description limit keeps it far below 16 KB.
- **Otherwise**, and for any method but `GET` or `HEAD`: a plain `404` with the text "Not found", with no layout and no
  cookie. While migrations are waiting, every page says `503` "being updated", this one included; the list treats that as
  a failed read, not as leaving.

The fields are defined in [the protocol][fields]. This is where RealmForge takes each one from:

| Field | Where it comes from |
|-------|---------------------|
| `format` | `1` |
| `url` | The game's address with no closing slash (see below) |
| `name` | The ruleset's name (at most 80 characters) |
| `description` | The admin's description |
| `language` | The language the pages are in (`Lang::locale()`, `en` today) |
| `engine` | `key` `realmforge`, `name` `RealmForge`, `version` the engine's version without a pre-release suffix (`0.8.0-dev` is `0.8.0`) |
| `game` | The running ruleset's `key` and `name`, and its family (`empire`, `orders` or `saga`) as `family` |
| `signup_open` | `true` while a round is running (or a tournament is taking sign-ups) and the ruleset has not closed joining (`FamilyGame::signupOpen()`); `false` with no round |
| `players` | The empires in play in the running round, the sides in an Orders game or the characters in a Saga game (`FamilyGame::playerCount()`), `0` with no round, `null` when the admin hides the player count |
| `active_players` | The empires in play whose last turn was spent, or that were founded, in the last 7 days (`GameListing::ACTIVE_DAYS`, `FamilyGame::activePlayerCount()`); the same rule as the War page's idle check (`last_turn_at`, else the founding time). `0` with no round, `null` when the admin hides the active player count (it does not depend on `players`), never more than `players` when both are sent. In an Orders game a side counts when it joined, or wrote an order, in those days, and in a Saga game a character counts when it was made, or acted, in those days |
| `round` | The running round's `name`, `starts_at` and `ends_at`; left out when no round is running |
| `icon` | The game's address plus the ruleset's favicon (`images.favicon`, with its version in the query, so a new favicon is a new address for the list; see [the icon][icon]); left out when the ruleset has none |
| `updated_at` | The later of the time the admin last saved the Game list settings and the start of the running round (once it has started); the time of the request when neither is known |
| `extra` | Not sent |

`signup_open` and `players` are current on every read, but `updated_at` does not move when they change.

**The web server.** RealmForge serves the file through its front controller, like any other route, so the rewrite rules
in [INSTALL.md](INSTALL.md) already cover it, as long as no rule blocks paths that start with a dot or sends
`/.well-known/` somewhere else. The protocol's notes on [serving the listing file][serving] explain why, and how to
check it.

## The game's address

The listing's `url` is the `app.url` setting (`config/config.php`, empty by default) when it is set, and otherwise the
scheme and host of the request. The scheme is `https` when the request came over HTTPS, directly or through a proxy that
sends `X-Forwarded-Proto: https`. Behind a proxy that changes the host, or when the admin opens the site by another name,
set `app.url` in `config/local.php` to the address players use, for example `https://rf.dragonroost.org`. A value that
is not an `https://` address with no path is not used, and the listing then answers `404` rather than guess; so does a
request whose host is not a plain name with an optional port. The admin page shows the address it gives the list.
**Registering needs `app.url`** (see above): set it on any game that is listed.

## For players

While the game is listed, the page footer has a "Find other games" link to `<list address>/realmforge`, the list's view
for RealmForge, right after the Privacy link. It belongs to the engine, not to a module, so the Navigation page does not
hide or move it: turning the listing off removes it.

[games-list]: https://github.com/Dragonsys/games-list
[protocol]: https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md
[listing]: https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md#a-games-listing
[fields]: https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md#fields
[counts]: https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md#the-player-counts
[icon]: https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md#the-icon
[register]: https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md#registering-post-register
[unregister]: https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md#leaving-post-unregister
[by-hand]: https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md#by-hand-join-and-leave-pages
[serving]: https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md#serving-the-listing-file
