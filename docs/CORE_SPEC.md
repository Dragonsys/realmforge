# Core behaviour spec

This is phase 4c (see [CLEAN_ROOM.md](CLEAN_ROOM.md)): a plain-prose account of the behaviour of the core parts that
phase 1 modelled on another project. The phase 4c rewrites were built from this spec and the tests alone. It says what
each part does rather than how it does it. The class and method names it uses are RealmForge's own public interface,
which the rest of the code calls.

## Router

- Routes are added as a method, a path and a handler. `get()` and `post()` are short forms.
- A path is literal text, except `{name}` placeholders. A placeholder matches exactly one path segment (no `/`); every
  other character, including ones that mean something in patterns (`.`, `+`, `(`), matches only itself.
- Matching a request:
  - Only the path part of the URI counts; the query string is ignored. An empty path is `/`.
  - One trailing slash is ignored, except on `/` itself.
  - The method is compared case-insensitively. `HEAD` is answered as `GET`.
  - Routes are tried in the order they were added; the first with the right path and method wins.
  - A match gives status 200 with the handler and the placeholder values in order, each percent-decoded. When no route
    has that path the status is 404, and when routes have the path but not the method it is 405, with the list of
    allowed methods (each once).
- Dispatching runs the handler with the placeholder values as arguments. If it returns a string, that string is printed;
  any other result means the handler sent its own output. For a 404 or 405 the response code is set (405 also sends an
  `Allow` header), and a function the caller supplies builds the page from the status.

## Session

- The PHP session is opened only when first used, under the cookie name `realmforge_session`, with strict mode on.
- The cookie lasts only for the browser session (no lifetime), uses path `/`, and is HttpOnly, SameSite=Lax and Secure.
  The one exception is a server whose settings allow plain-HTTP sessions (`security.allow_http_sessions`): for a request
  that is not HTTPS, the Secure flag is dropped. HTTPS requests always get Secure.
- A request is HTTPS when the server says so (`HTTPS` set and not `off`, any case) or a proxy says so
  (`X-Forwarded-Proto: https`, any case).
- On the command line (scripts, tests) no cookie or session file is used: the data lives in memory for the run.
- A signed-in player's session holds their id and the account's session version from sign-in. Each request finds the
  account again (`Players::find()`), so a ban, a lock, "sign out everywhere" or a password reset (the admin's player
  editor) ends the session at its next request.
- A session can get a value (with a default), set, check for and remove one, take a new session id while keeping its
  data (used at every sign-in), and hold a one-time message for the next page (text and kind, `ok` by default) that is
  gone once read.

### CSRF tokens

- One random token per session: 64 hex characters (32 random bytes). A missing or malformed stored token is replaced.
- A given value is valid only when it is a non-empty string equal to the token, compared in constant time.
- A request carries it in the form field `csrf_token`, or else in an `X-CSRF-Token` header.
- Forms print it as a hidden field, escaped.

### One-time form tokens

- `Csrf::field()` also prints a fresh one-time token (`_once`, 32 hex characters) for every form (`Core\OnceForms`).
- Every POST goes through one check before its handler: the first POST with a token runs, and when it ends in a
  redirect, the session keeps the token with the redirect and the values it left for the next page (`_flash`,
  `_outcome`, `_report`). The last 100 tokens are kept.
- The same token sent again (a double click, a reload of a POST, the back button) runs nothing: the visitor goes to the
  same page with the same values, and the message starts with lang `notice.already_done`.
- PHP's session lock makes two clicks from one browser run one after the other, so the second always sees the first.
- A POST without a token (tests, scripts) runs as before; a handler that shows a page instead of redirecting (a form
  with problems) keeps nothing, so the corrected form can be sent.
- The JSON API takes an `Idempotency-Key` header instead (`Core\ApiIdempotency`, table `api_idempotency`): per API
  token and key, the first answer is kept for a day and sent again for a repeat (`Idempotent-Replayed: true`); a
  repeat while the first runs gets 409 `in_progress`, and the key used for another action gets `key_reused`.

## Database

- The connection is lazy and goes through PDO to MySQL or MariaDB: utf8mb4, errors as exceptions, rows as associative
  arrays, real (not emulated) prepared statements and native types in results. If the `pdo_mysql` driver is missing the
  error says so clearly, and a connection failure is reported as "Database connection failed: ..." with the driver's
  message.
- Each new connection sets strict SQL mode (bad data is an error, no zero dates, division by zero is an error, no
  engine substitution) and the UTC time zone.
- `disconnect()` drops the connection; the next query connects again.
- Queries always take bound parameters, named (`key` or `:key`) or positional (list). Types: null, boolean and integer
  bind as such; floats bind as their string form; everything else as a string.
- Helpers return the statement itself, the first row or null, all rows, the first column of the first row or null, the
  number of rows changed, the last insert id, and the server's version string.
- Supported servers are the oldest long-term lines still maintained upstream (MariaDB 10.11, MySQL 8.4 today). Given a
  version string (`10.11.6-MariaDB-log`, `8.4.3`), the check returns the reason it is not supported, or nothing when it
  is. An unreadable string is "Unrecognised", and an old one names the product, its version and the minimum.
- A transaction runs a piece of work. It commits when the work returns (passing the result back), and rolls back and
  rethrows when the work throws. Work started while a transaction is open joins that one, so the outermost call decides.
- `afterCommit(work, key)` runs a notice once the outermost transaction has committed, or at once when none is open. A
  rollback drops it, the same key queued twice runs once, and whatever it throws is ignored, so a notice to another
  server never undoes the change it follows. `hold(work)` keeps back the notices of every transaction inside it until it
  is done, so several changes in a row send just one (the game list uses both, see [GAME_LIST.md](GAME_LIST.md)).

## Rounds

- At most one round is active. An admin starts one with a name and a length in days (or, when the ruleset names a set
  end day, `round.ends_on_day`, with the date it gives). With `rounds.auto_start`, the next round starts on its own
  `rounds.pause_hours` after the last one ended. It is named as [Round names](#round-names) say and lasts `rounds.days`
  (or until the set end day), with `rounds.modifiers` and `rounds.goal`; when `rounds.season` is set, that season is
  used instead of these. The first round is always started by hand.
- A round starts with a choice of the ruleset's round modifiers (none by default): the admin ticks them in the start
  form, and `rounds.modifiers` (keys split by commas) names them for rounds that start on their own. The family checks
  the choice as a whole before the round exists (`RoundHooks::chooseModifiers()`, refused with `bad_round_modifiers`
  and the reason) and the core stores it in the round's `settings` (`{"modifiers": [...]}`). It is fixed for the round's
  length. A family reads the active round's choice (`RoundService::activeSettings()`) before it builds the game, since
  the modifiers change the ruleset itself; the empire family applies them to the config (`RoundModifiers::apply()`).
- A round may also start with a goal and a season. The goal (`RoundHooks::chooseGoal()`, refused with `bad_round_goal`)
  is a snapshot `{"goal": {"key", "measure", "kind", "target"}}` in the round's `settings`, and the family reads it with
  `RoundService::goal()`. A first-to goal ends the round with the reason `goal` through `close()`, and a best goal
  changes how the family ranks the end. A season (`RoundHooks::chooseSeason()`, refused with `bad_round_season`)
  replaces the length, modifiers and goal and is stored as `{"season": {"key", "name", "tournament", "signup_hours"}}`.
  A tournament season creates the round with `starts_at` in the future (`RoundService::signingUp()` while that is so,
  and `pending()` for any round that has not started). In that window the family lets players found subjects and starts
  their clocks at `starts_at`, and nothing scheduled runs for the round before it (`rounds.starts_at <= now`).
- A `rounds` task runs every minute and ends rounds whose time is up, and an admin can end one early. A round can also
  end from play: `RoundService::close()` moves its end to now in the transaction of what ended it (an action, a fall
  that leaves too few, a goal), with a reason key and an optional declared winner. The caller then runs `endDue()` after
  the commit, since ending clears play data (the Saga family closes from its new-day task, once every character has its day and
  the ruleset's `roundEnd()` says the round is over, and runs `endDue()` right after). The first close wins, and the task is the backstop. A ruleset may also ask
  to be consulted in the last days of a round with an end date (`round.end.days_left`): from then on the engine asks the
  ruleset's `fewRemain()` after a fall and in each daily run, however many subjects are in play, and a null answer
  changes nothing, so the question can be asked again the next day.
- With daily titles, `rounds.rank_by: points` ranks a round by title points instead of score (its final standings
  and the rankings by default), and `rounds.hide_points` keeps title days and points hidden until it ends (while they
  are hidden, the live rankings stay by score). Both are config-file settings, not admin-panel ones.
- Ending a round happens all in one transaction. The family gives every subject's final place, stored as the round's
  results (the archive), and gives the Hall of Fame (the top `rounds.hall_of_fame` subjects and groups, the honours and,
  with daily titles, each title's longest holders), stored by category. A declared winner goes first in the results and
  has a Hall of Fame entry in the category `winner`. A family that lets subjects tie gives each standing and honour a `rank` (subjects that
  are level share one: 1, 1, 3; `round_results` holds two subjects on one rank since core migration `0023_shared_places`); when the first
  places are shared and nobody was declared the winner, the news says the first place was
  shared (`placed` is `shared`, with `others`, how many more share it) and no one is named the winner. The news says why the round ended and who won (`round_ended`, and
  the family notifies every player), the family clears the round's play data, and the round is marked ended with its
  `end_reason` (`time`, `admin` or the reason that closed it). The round's row, results, Hall of Fame and news stay.
  `RoundService::leaders($roundId)` gives the subjects that finished in first place: one when somebody was ahead or was
  declared the winner, several when the top was level. The Hall of Fame's list of past rounds uses it for its winner column:
  a single leader is the winner, and level leaders are named together ("Ann, Bob and Cat") with a "shared first place" tag
  (`hall.shared`) and no player beside them.
  A ruleset may give an empire a short note for its place (`resultNote()`, a lang key; none by default), kept as `note`
  in its result's details and on its Hall of Fame entry, and printed beside its name on the past round's page and the
  Hall of Fame.
  The latest round on the Hall of Fame, and each past round's page, carry a line that says how the round ended
  (`RealmForge\Core\RoundEndLine`), worded from the stored `end_reason`, the leaders and any goal by the lang of the ruleset the
  round was played with: the engine's `hall.ended.*` lines are every family's default, and a ruleset overrides any of them. A
  round that has no `end_reason` (one that ended before engine 0.4.0) shows no line. See docs/RULESETS.md, "However a round ends".

## Scheduler

- Timed tasks are registered by name (lowercase letters, digits and `_`, up to 64), handler and interval in whole
  minutes (at least 1). Bad names and intervals are refused.
- Each task's clock is a row in `scheduler_tasks`: when it last ran (Unix time, from the database server's clock) and
  whether it is enabled.
- A run looks at each registered task in turn, each in its own transaction:
  - A task never seen before gets a row with "last ran now", so it starts its clock rather than owing a backlog.
  - The row is locked without waiting (`FOR UPDATE SKIP LOCKED`); if another runner holds it, the task is skipped as
    already running. Two runners at once never run the same task.
  - A disabled task, or one whose interval has not passed, is skipped, reporting the seconds until it is due.
  - A due task's handler gets the number of whole intervals that have passed (at least 1, at most 720) so it can
    catch up in one call. The clock then moves to now less the unused part of an interval, so frequent runs lose no
    time.
  - Forcing a task (from the admin page or the command line) runs it once whether or not it is due or enabled, and
    sets its clock to now.
  - When the handler throws, its work and the clock change roll back together, and the error is reported; it runs
    again next time.
  - A task ends as a success (with the handler's result, the cycles and the time taken in milliseconds), as skipped, or
    as an error.
- A task may be registered as managing its own transactions, for work done in batches (one transaction per empire,
  say). Its clock is locked, checked and moved in a short transaction of its own, which commits before the handler
  runs; the handler then runs outside any transaction. If the handler throws, the error is logged and reported but
  the clock stays moved: such a task must keep its own progress, so the next run picks up what is left.
- Every success and error is logged in `scheduler_log` (result as text, JSON for non-scalars, cut to 1000 characters);
  only the newest 1000 entries are kept. A failing log write never hides the task's own error.
- Status lists every registered task with its interval, last run (or none), seconds until due (0 when never run) and
  whether it is enabled.
- An outside runner records its visits (`scheduler_runner`), so the admin page can show how long ago cron last called.
  The log can be read newest first (1 to 200 entries).

### Runners

- **Command line** (`bin/scheduler.php`): it refuses to run outside the CLI or before the game is installed. It runs
  what is due; `--list` shows each task with its interval and next run, and `--run=<task>` forces one task. It prints
  one line per task that ran and exits with code 1 when any failed.
- **Computer players' worker** (`bin/computer_players.php`): the only runner that calls a language model, described
  under [The language-model driver](#the-language-model-driver). It refuses to run outside the CLI or before the game is
  installed, plays the computer players the model may play, answers their messages, writes its heartbeat, and exits 1
  when it failed. Run every minute, it plays each player it is due to play at the player's own `next_wake_at` second: it
  waits for a player due within the next 45 seconds and never pauses more than 45 seconds in all. An admin's queued
  **Wake now** is played at once.
- **Web cron** (`/webcron.php` or `/cron`): for hosts without a shell. It answers 404 until a cron key of at least 16
  characters is set. The key comes from an `X-Cron-Key` header or a `key` query value and is compared in constant time;
  a wrong or missing key gets 403. `list` shows the cron runner's last visit and each task's next run. Otherwise it runs
  what is due, records the visit and answers in plain text, with one line per task that ran or "Nothing was due." when
  none did, and 500 when any task failed.
- **Page loads** can also run due tasks, when the settings ask for it; failures stay in the log.

## Random

- Game dice come through a small interface: a number from a lowest to a highest value, evenly spread. The live source
  uses the system's secure generator; tests pass a source with known numbers, so every outcome can be checked.

## Messages

- Players write to each other in conversations (threads): a first message with a subject (up to 100 characters) and
  replies, each with a body of up to 5,000. A thread sorts by its last reply. Each side sees its own copy of every
  message and deletes a whole thread on its own; a message is gone once both have deleted it. A reply to a thread the
  other side deleted brings it back to them.
- Opening a thread marks its received messages read; the mailbox shows the unread count.
- Notices from the game have no sender: each player's gather in one thread, which can be read and deleted but not
  answered. A game family decides what becomes a notice (the empire family: `src/Engine/Notices.php`).
- A player may send a set number of messages in any hour (`messages.per_hour`, 20 by default).
- A family may switch off messages between players (`Messages::allowPlayers(false)`, called when the family builds
  its game from its ruleset's `messages.players`; on by default). Starting a thread and replying are then refused
  with `messages_off`. Notices from the game still arrive, and the mailbox, the unread count, reading and deleting
  work as before, so the inbox is read only. The core only holds the flag; the family decides where it comes from.

## Player settings and notes

- A player's own settings for the game's pages (a reminder switched on, the filters chosen for a list) are kept
  across rounds in `player_settings` (`Core\PlayerSettings`), as JSON under a name the family picks.
- A family may give a signed-in player notes shown under every page's header (`FamilyGame::notes()`), such as stored
  turns about to overflow; the empire family's are in `src/Engine/TurnsWarning.php`.
- A family may add its own lists to the JSON API (`FamilyGame::apiLists()`, `GET /api/v1/{name}`); a list's name is
  lowercase letters, digits, `_` and `-` (up to 32, starting with a letter) and may not be one of the core's reads
  (`me`, `round`, `rounds`, `rankings`, `news`, `actions`, `map`); other names are left out. A name may also end in
  placeholders, as `reports/{turn}` does: each `{word}` stands for one path part, and its value is handed to the list's
  function as a string after the user id and the query.
- A family may add pages to the admin panel without the core knowing the family: it implements `Core\FamilyAdminPages`
  (`adminLinks()` for the menu and `adminRoutes()` to register its routes), which `App` calls once the admin is signed in.
  It is handed an `AdminWeb`, the view, auth, form token, session, language, player log and config an admin page needs. The
  Orders family's Turn page (`/admin/turn`, with `POST /admin/turn/deadline`) is the first; both paths are gamemaster pages in
  `AdminRoles::PAGES`.
- The public Round page (`/round`, with a menu link) and `GET /api/v1/round` show the running round's settings. The core
  only renders: the family returns the sections from `FamilyGame::roundInfo(int $roundId)`, each with a `key`, a
  `title`, a `note` and `rows` (`key`, `label`, `value` as text, `data` as the raw value), already worded in the
  ruleset's language. It shows only what its ruleset uses, so a family with nothing to show returns an empty list, and
  so does an unknown round. A round's own choices are stored as JSON in `rounds.settings` (`modifiers`, `goal`,
  `season`) and read with `RoundService::settings()`, which answers an empty list for an empty or broken column.
  `RoundService::details()` gives a round's row, active or ended.
- A button with `data-fill` (a field's name) and `data-value` puts that value in the field of its form
  (`public/assets/js/site.js`, the site's one script, loaded on every page); the empire family's "up to" buttons use it.
- The same script shows an order form only the fields its chosen type reads: each option of a `type` select lists them in
  `data-fields`, each field sits in a box marked `data-field`, and a field the type does not read is hidden and disabled, so the
  browser neither checks nor sends it. With scripts off every field shows. The Orders family's orders page uses it.
- Lengths of time shown to players use `Lang::span()` ("3 h 20 min", for tables and short values), `Lang::ago()`
  ("14 min ago") and, inside a sentence, `Lang::duration()` ("30 days", "6 hours", "90 minutes"), with the `time.*`
  and `duration.*` wording.

## Rate limiter

- Counts hits per key in fixed windows (window start = now rounded down to a multiple of the window length). Keys are
  stored as their SHA-256 hash, never in clear.
- `allowed` is true while the key has fewer hits than the limit (at least 1) in the current window; it counts nothing.
- `hit` counts one and returns the hits in the window so far. A hit in a new window starts the count again at 1. The
  count is updated in one atomic statement, so concurrent requests cannot both slip under the limit. The update avoids
  `VALUES()`, which MySQL deprecates and whose replacement MariaDB lacks.
- `clear` forgets the key.

## Admin sign-in

There are two ways in. Both start a new session id and record the time, and a signed-in admin is signed out automatically
once the session is older than `security.admin_session_lifetime` seconds (an hour by default).

- **The server password** is the fallback and always works. It is one password per server, stored as a password hash in
  the settings; with none set, this way in is closed. An empty password never matches. It signs in as a full
  administrator who is no player (the admin log shows "server password").
- **A player with an admin role** (`users.admin_role`, below) is signed in to the game as a player (`PlayerAuth`), opens
  `/admin/login` and types their **own** password again, checked as player sign-in checks it (`Players::verifyPassword()`).
  The sign-in page always offers the server password, and offers "Sign in as {name}" only while the player signed in to
  the game holds a role; otherwise it says that admins sign in to the game first. A player who is not signed in to the game,
  or has no role, is refused (`no_player`, `no_role`) and nothing is counted.
- The admin session of a player stores the account id and the account's session version. **Every admin request asks the
  database again** (`Players::adminAccount()`): the session ends when the account no longer has a role, is banned or
  locked, or has a different session version (a password reset, "sign out everywhere"), or when the player signed in to
  the game is no longer that player. Signing out of the game forgets the admin session too, and signing in to the game again
  does not bring it back. A changed role (up or down) applies at once. A banned or locked player keeps the role but cannot
  get in.
- Failed passwords, of either kind, are counted together per client address: after `security.admin_login_attempts`
  failures (5 by default) in 15 minutes, further tries are refused as throttled without checking the password. A correct
  password clears the count.
- The outcome of a try with the server password is `ok`, `wrong` or `throttled`; with the player's own password it is
  `ok`, `wrong`, `throttled`, `no_player` or `no_role`.
- The client address is `REMOTE_ADDR`, unless the settings name a proxy header (`security.client_ip_header`) and that
  header holds a valid IP address.
- Signing out of the admin panel forgets the admin session (not the game session) and starts a new session id.

### Admin roles

`users.admin_role` is empty for an ordinary player, or `moderator`, `gamemaster` or `admin` (migration
`core/0016_player_admins.sql`). The roles are fixed in code (`AdminRoles`) and each includes the one before it. One table,
`AdminRoles::PAGES`, maps each admin path to the lowest role that may open it; a path that is not in it needs `admin`.
`AdminPage::guard()` looks the request's path up in it (so every admin page, every form and every page a module adds is
covered, with no check of its own), and the admin menu, the dashboard's forms and the player editor's parts are drawn from
the same lookup (the editor's one form from `AdminRoles::PLAYER_FIELDS`), so a role is never shown what it may not use. A page above the role sends the admin back to `/admin` with a
note; the form token is checked after the role.

| Role | Adds |
|------|------|
| `moderator` | The dashboard, the Players list with its Ban and Lift ban forms, the player editor and its history (its name, Banned, lock and Sign out everywhere parts), announcements |
| `gamemaster` | The editor's Reset the password and the player's game section (`AdminRoles::PLAYER_FIELDS`), start and end a round, regenerate the map, run a task |
| `admin` | Everything else: settings, modules, ruleset, navigation, privacy, game list, backups and restoring one, migrations |

The server password counts as `admin`, and only it may give or take away a role (see the player editor below). An admin
may look at the page of a player whose role is above theirs but cannot change them (`role_outranked`), so a gamemaster
cannot reset an administrator's password and sign in as them.

### Game family switch

The dashboard's **Game family** card lists every family in `config/families.php` by its name (`family.<key>` in
`lang/engine/en.php`, with `family.<key>.about` for a sentence on what its games are like; a family without a line is shown
under its key), marks the one the server runs (`ruleset.family`) and offers the other families, not their games. A switch to
a family starts its first game, which `Rulesets::starting()` works out: the family's demo from `Rulesets::FAMILY_DEMOS`
(`hearthvale` for Empire, `reedmere` for Orders, `brackenmoor` for Saga) when `Rulesets::offered()` lets it through, else the
first other package of the family by key, else the made-up test ruleset `Rulesets::TEST_RULESETS`
names for it (`test` for Empire, `orderstest` for Orders, `sagatest` for Saga), which `Rulesets::switchable()` gives only to a family with no offered package and
marks `test => true` so the card can say it is not a real game, else nothing: such a family is listed with a note and is
not offered. The form posts `family=<key>` to `POST /admin/ruleset` (administrator role, form token, the confirmation box)
with `from=dashboard`, which sends the answer, a refusal or the success note, back to the dashboard. The controller resolves
the family to its starting game itself (`RulesetSwitch::startingKey()`) and runs the usual `RulesetSwitch::run()`, so a round
that is running, a package whose manifest does not fit this engine and a family that is unknown or already running are all refused. The
card shows no form while migrations are waiting, while a round runs, or to a role below administrator.

The Ruleset page (`RulesetController`) works within the running family: `Rulesets::switchable()` for that family minus the
running ruleset is what it lists, and a posted `ruleset` of another family is refused (`RulesetSwitch::otherFamily()` tells the
two apart) with a message that points to the Game family card. `RulesetSwitch::targets()` and `targetKey()` still accept any
offered ruleset, so the one class serves both forms; the family check is the controller's.

## Round names

A round has a **name** and a **number**. The name is what pages call it; the number is its place among the rounds of its
ruleset (the first is 1; `RoundService::current()`, `details()` and `past()` give both as `name` and `number`, and so does
the API). Pages show a round by its name alone, never with its number, so a renamed round shows only its new name; every
name is escaped with `e()`.

- **Rules for a name:** 1 to 64 characters (runs of white space become one space, ends trimmed), no control characters. A
  name an earlier round (any round of the server, in any case) already has takes the round's number: `The Long Winter 4`
  (`RoundNames::unique()`), whether the round is started by hand, started on its own or renamed.
- **Rename:** the admin (the administrator role; a gamemaster starts and ends rounds but cannot rename them) changes the name
  of the running round or of any past one on the dashboard (`POST /admin/rounds/{id}/rename`, `RoundService::rename()`). It is one
  transaction with a row in the admin log (`round.rename`, with `user_id` 0 as the computer players' settings have:
  `changes` holds the `round_id` and the name `from` and `to`). Everything that reads a round's name from its row shows the new
  one at once. News and notices that spelled the old name out (the news that says a round ended, and the notice each player
  got) stay as they were written, since they are a record of what was said then.
- **Names for rounds that start on their own:** `RoundService::nextName()` takes the first of these that has a name left:
  1. **the name set for the next round** (`POST /admin/rounds/next-name`, kept in the setting `rounds.next_name`, which is not
     one of `Settings::EDITABLE`; logged as `round.next_name`). Starting a round, by hand or on its own, uses it and clears it;
     a round started by hand with another name clears it too.
  2. **the admin's list** (`rounds.names`, one name per line, up to 200 lines of up to 64 characters; blank lines, repeats and
     long lines are left out, and the Settings page refuses a line that is too long), used in the order written or, with
     `rounds.name_order` set to `random`, by the dice (the next name is drawn from the names left).
  3. **the ruleset's list** (`round.names`, see RULESETS.md), used the same way.
  4. **the pattern** `rounds.name` (`{n}` is the round's number; `Round {n}` by default).

  A name in a list is *used* when a round of the server carries it (the rounds table is the record: no extra state to
  keep), so a list is not used again while it has names left and never wraps; a renamed round frees its old name. An
  admin's list that is used up falls through to the ruleset's, and then to the pattern, which always has a name. The
  dashboard's start form offers the name a round started now would get (with a list used at random, one of the names
  left; the start may draw another if the form is not used as it is).

## Admin panel

- **Navigation:** the top bar's hidden links and their order, and the footer's module links (see [Navigation](#navigation)).
- **Game list:** the opt-in to the public game list, its description and list address (see [The game list](#the-game-list)).
- **Computer players:** the list, adding, waking and removing them (gamemaster) and their settings (administrator); see [Computer players](#computer-players).
- **Backups:** the finished backups with download, delete and a **Restore** link, a button to start one, and an upload to restore
  from a file (see [Backups](#backups) and [Restoring a backup](#restoring-a-backup)); administrator only.
- **Round names:** the dashboard's round card renames the running round and, in the list of past rounds, each past
  one, and names the round that starts next (see [Round names](#round-names)); the names for rounds that start on their own are
  on the Settings page (`rounds.names`, `rounds.name_order`, `rounds.name`). Renaming and naming the next round need the
  administrator role.
- **Settings:** only the keys in `Settings::EDITABLE` (rounds, messages, turns warning, target list, report age, themes,
  scheduler, backups and API settings) can be stored, and each is checked against its type and range.
  A form with any bad value stores nothing. Stored values override the config files. Resetting forgets them all except
  the ruleset the admin switched to, the navigation choices, the game list's choices and the computer players' settings.
  The database's own connection details never go in the database.
- **Bans:** a ban needs a reason of 1 to 255 characters and records when it was made. A banned player cannot sign in,
  their open sessions and API tokens stop working at once, and lifting the ban clears the reason. Lifting one needs a
  reason too. Both are logged (see the player editor).
- **Player editor** (`/admin/players/{id}`, reached from the player's name on the Players page): one page for one
  player. It is **one form** (`POST /admin/players/{id}`, with the form token) in sections, the account and the
  player's game, filled in with the current values, and ending in one required **Reason** of 1 to 255 characters
  (trimmed, counted in characters) and one **Save changes** button; the player's history comes after the form. The core
  owns the account half; the family owns the half about the player's game (`FamilyGame::playerEditor()`, below). A save
  (`PlayerAdmin::save()`) does only what differs from the current values, or what a ticked checkbox asks for, in this
  order: the player's name, the ban, the lock, a new password or a sign out, then the game's changes. Each change writes
  its own log row, all with the save's reason. The whole save is one database transaction: when any part is refused (a
  bad value, a taken name, a return that falls again at once) nothing is kept, no change and no log row; the page shows
  the error and the form is filled in again from the stored values (what was typed is lost). A save that would change
  nothing is an error, "Nothing to change."; otherwise the note lists what was done. The page also shows the player's
  email, join date, last sign-in, ban or lock, and API token count.
  - *Player name:* the same rule as sign-up (`Players::cleanName()`: 3 to 24 letters, digits, spaces, dots, dashes or
    underscores, no two spaces in a row), and the name must be free. Names are compared as sign-up compares them, so
    case does not matter and a player may change only the case of their own name.
  - *Email:* shown as text and never editable, because it is personal information. There is no route or field for it.
  - *Reset the password* (a checkbox): makes a random password of letters and digits that are hard to misread
    (`hq7ke-m3x9a-w2pdn`, from `random_int`), stores only its bcrypt hash, ends the player's sessions, revokes their API
    tokens, and shows the plain password once, on the page the save redirects to (the session holds it until that page
    is read, and only when the save was kept; it is never in the database, the log or a flash message that a repeated
    form could replay).
  - *Banned* (a checkbox, ticked for a banned player; a hidden `0` is posted before it, so a form without the field
    leaves the ban alone): ticking bans and unticking lifts the ban, with the save's reason as the ban's reason (the log
    shows it). The Players list keeps its own quick forms (`POST /admin/players/{id}/ban` and `/unban`, each with a
    reason, back to the list).
  - *Timed lock:* `users.locked_until`, `lock_reason` and `locked_at`. The admin gives a UTC date and time in the
    future (a `datetime-local` field, filled in while the account is locked; the same minute counts as no change), at
    most `Players::MAX_LOCK` (365 days) ahead, and the save's reason. A locked account is shut out like a banned one:
    sign-in is refused with `error.account_locked` (a correct password is told until when; a wrong one learns nothing),
    an open session stops at its next request (`Players::find()`), and API tokens stop (`ApiTokens::authenticate()`).
    Nothing runs to lift it: every check compares `locked_until` with the clock, so it opens by itself when the time
    passes, and a session made before the lock works again then (as after a lifted ban). The **Lift the lock**
    checkbox (shown while locked) ends it early; a new time together with it is refused. A new lock replaces one in force.
  - *Sign out everywhere* (a checkbox): `users.session_version` goes up and every API token is deleted. A session stores
    the version it signed in under (`PlayerAuth`), and `Players::find()` finds nobody for an older one, so the session
    ends at its next request. The password reset does the same, so with both ticked there is one bump and one log row
    (the reset's). The player can sign in again at once.
  - *Admin role* (a select: none, moderator, gamemaster, administrator; in the Account section's grid, shown only to the
    server password): the player's admin role. It is saved with the form's one reason, in the same transaction, with its own
    `player.role` log row, `admin_role => {from, to}`, and counts as a change for "Nothing to change.".
    `PlayerAdmin` refuses a player admin who changes it (`role_server_only`; `role_self` for their own account) and a role
    that is not one of the three (`bad_role`); the select's current value is no change. A banned player may hold a role;
    they cannot get in.
  - *Who may do what:* the editor's parts follow the admin's role. A moderator may use the name, **Banned**, the lock and
    **Sign out everywhere**; a gamemaster also **Reset the password** and every game field; `AdminRoles::PLAYER_FIELDS` is
    the table (`reset_password` and `game` need a gamemaster; anything not listed, a moderator). The editor does not draw
    what the role may not use (a moderator sees the game's facts and a note in place of its fields), and `PlayerAdmin::save()`
    enforces it too: a post with a ticked `reset_password` or any `game` field from a moderator is refused as a whole
    (`role_not_allowed`), nothing is saved. A player whose admin role is above the admin's is shown (facts, game facts,
    history) without the form and with a notice, and a post for them, the Players list's Ban and Lift ban included, is
    refused (`role_outranked`). An admin may change a player of their own role or below.
  - *Admin log:* the table `admin_log` (`log_id`, `created_at`, `admin_user_id`, `admin_address`, `user_id`, `action`,
    `changes`, `reason`; migration `core/0015_player_editor.sql`). `admin_user_id` is the acting player admin's account, or
    empty when the server password acted (the editor's history shows the account's name, or "server password");
    `admin_address` is the client address (`AdminController::clientAddress()`). `action` is a key: `player.rename`, `player.password_reset`, `player.ban`,
    `player.unban`, `player.lock`, `player.unlock`, `player.sign_out`, `player.role`, and the family's (the empire family:
    `empire.rename`, `empire.amounts`, `empire.turns`, `empire.protection_end`, `empire.protection_restore`,
    `empire.return`, and a ruleset's own fields as `empire.<ruleset key>.<field>`; the Orders family: `turn.deadline`, a moved
    deadline, with the round, the turn and the deadline `from` and `to`; the Traders family: `universe.create` and `universe.regenerate`, with the round and
    the sectors and links; and the core's Map page: `map.regenerate`. These three change no player, so their `user_id` is 0). `changes` is JSON, `field => {from, to}` for the fields that changed, never a password or a hash.
    The log has no foreign key, so a player's history outlives the account. The editor shows it newest first, 50 to a
    page, with the time, what was done, the changes, the reason, who made them (the player admin, or "server password") and the address.
  - *The player's game:* `FamilyGame::playerEditor()` returns a `PlayerEditor`, or null for a family with nothing to
    edit (the page then shows the account half only). `describe($userId)` gives the section to show (a heading, facts
    and the `fields` of the one form, each with a name, a label, a type of `text`, `number`, `decimal`, `choice`, `checkbox` or
    `note`, and its current value; null when the player has nothing in the running round, and the page says so). The
    page posts the family's fields under `game[...]`, and `apply($userId, $input)` makes every change that differs from
    the current values or is ticked, in the order the family chooses, and returns one entry (the log key, the changes and
    a note) for each, or none when nothing differs. The core knows no field's name. The changes run inside the caller's
    transaction, which also holds the log rows. The core never names a family's code.
  - *The empire family* (`Engine\EmpireEditor`) edits the player's empire in the running round. Its fields are the name,
    the turns, the checkboxes for protection and the return, and the amounts, and it applies them in this order.
    - The **name** follows the founding rule (`EmpireService::cleanName()`) and must be unique in the round. It is its
      own `UPDATE`, and a name left as it is changes nothing.
    - The **amounts** are a whole number from 0 to `EmpireService::MAX_COUNT` for every resource, land type, building,
      unit and job the ruleset defines, a meter between its own lowest and highest value, and the people and the tax
      rate between the ruleset's bounds. A field left blank or holding the amount the empire has is left alone, and a
      key the ruleset does not have is refused.
    - The **turns** run from 0 to the ruleset's most banked turns; blank or as they are, they are left alone.
    - **Protection** has two checkboxes. *End protection now* sets `protection_ended_at`. *Give protection back* clears
      it and, for DailyTurns, sets `turns_used` to 0, while for the timed models it starts the clock again by setting
      `created_at` to now (or the round's start, if later). Giving it back is refused where the ruleset has no
      protection or the empire already has all of it, and ticking the two together is refused.
    - Last comes **Bring back into play** for an empire that is out (`Defeat::reinstate()`: dead or out, with the state
      it has). It is refused, and nothing is kept, when the empire would fall again at once. The return comes last so
      that amounts set in the same save count when the empire is checked again.
    - Amounts, turns and protection go through `EmpireService::change()` with out-of-play empires allowed, so the lock,
      the rescoring, the game's limits and the defeat check apply as for any change. A limit that trims an edit (workers
      over the people, buildings over the land) shows in the note and in the log, which keeps the value that stuck and
      what was asked for. An empire whose edit brings it down falls, and the note says so.
  - *The ruleset's own fields* (empire family, [#207](https://github.com/Dragonsys/realmforge/issues/207)): a ruleset class
    adds fields for state it keeps itself (a config section's numbers in the empire's `extra`, or tables of its own) with
    `RulesetInterface::editorFields($state, $context)` and `editorSet($field, $value, $state, $context)`; the defaults list
    none and refuse every name, so a ruleset without them shows the form it always had (RULESETS.md, "Fields in the admin's
    player editor"). `describe()` appends the ruleset's fields after the amounts, each name moved under `ruleset[...]`
    (posted as `game[ruleset][...]`, so it can never clash with an engine field), grouped under the ruleset's own titles.
    Besides the standard types the editor has a `choice` (a select with `options`). `apply()` runs them after the amounts
    and before the turns: each field is checked against its declared type and bounds (a number outside `min` and `max` is
    `bad_amount`, a choice or text the field does not allow `bad_value`, a name it did not list `unknown_field`), a blank
    field or one holding the current value is dropped, and the rest are set one at a time by `editorSet()` inside one
    `EmpireService::change()` (lock, score, defeat check, save). Each changed field is its own log row, `empire.<ruleset
    key>.<field>` with brackets as dots, `{from, to}` and, when the ruleset kept a value inside limits of its own, `requested`.
    A refusal from the ruleset (a `GameError`) rolls back the whole save, standard fields and rows of the ruleset's own
    tables included. The fields are part of the `game` section, so only a gamemaster or an administrator sees or posts them.
- **Announcements:** 1 to 500 characters, shown at the top of every page until they expire (1 to 8760 hours) or, with
  no expiry, until they are deleted.
- **Privacy:** the Privacy Policy, one text per language (`Lang::available()`: `en`, and any two-letter file in
  `lang/engine` or the ruleset's `lang` folder), see [Privacy Policy](#privacy-policy).
- **Rounds:** the admin can end the running round early (see [Rounds](#rounds)).

## Footer

- Every page ends in one small line, split by bars: `RealmForge <version>`, `© <year>`, "Source code (CC BY-NC-SA 4.0)"
  ("Source code" links to the repository, `Version::SOURCE_URL`, the licence to its deed, `Version::LICENCE_URL`) and
  "Privacy" (linking to `/privacy`). The year is the clock's (`Clock::now()`, UTC), never the server's date; the words
  are the language keys `footer.*`. The admin pages share the footer. A page shown while migrations wait, and the
  installer, have no Privacy link (there is no page to go to), and a ruleset or the admin may hide the link with the
  navigation key `privacy` (the page itself stays).
- While the game is listed on the game list, "Find other games" (language key `footer.find_games`) follows Privacy, linking to
  the list's view for RealmForge (see [The game list](#the-game-list)).
- Modules may add links after Privacy through the `footer.links` filter (module API 2): `[path, label]` pairs under the key
  `module:<name>`, printed with the same bars between the items on every page that shows the footer, the admin's pages
  included (see [Navigation](#navigation)).

## Privacy Policy

- `GET /privacy` is public: signed in or not, with or without a running round, and whatever the ruleset (even one that
  is not a whole game). It shows the stored text for the page's language (`Lang::locale()`), or, when there is none,
  the engine's default (language key `privacy.default`, with `{name}` the game's name). It is linked from the footer and
  the sign-up form.
- The text is plain: `PrivacyPolicy::paragraphs()` splits it on blank lines, each paragraph is printed through `e()`
  with a single line break kept as a break, and nothing else is formatted. A text may have `<` and `&` in it; they show
  as typed. The page says when an edited text was saved (UTC date); the default has no date.
- The table `privacy_policy` (`database/migrations/core/0012_privacy_policy.sql`) has `lang` (the key), `body` and
  `updated_at`. `PrivacyPolicy::save()` trims the text and turns line breaks into `\n`. A text must be valid UTF-8 and
  at most 60,000 bytes, and the language two lowercase letters (`bad_privacy`, `bad_language`). An empty text deletes
  the language's row (`DELETE ... WHERE lang = ?`), so the default shows again. A language with no row shows the
  default for that language; one language's text never stands in for another's.
- `GET /admin/privacy` lists a form for each language the game offers, filled with the stored text, with the default
  beside it to copy; `POST /admin/privacy/{code}` saves one. Both are admin-only like the other admin pages (a visitor
  who is not the admin is sent to the admin sign-in and nothing is saved) and the form carries the form token.
- The ruleset switch keeps the texts, like the announcements.

## Names for things and pages

- The engine's words for what a player rules and for its pages are language keys: `term.<name>` (lower case; `empire`,
  `empires`, `alliance`, `alliances`, `treaty`, `treaties`, `land`, `acre`, `acres`) and `page.<key>` (a page or menu
  entry). `Lang` fills `{term.x}`, `{Term.x}` (capital), `{a_term.x}` and `{A_term.x}` (with its article) and `{page.x}`
  in any text, including a name looked up through `Lang::name()`, before it fills the parameters, so a name a player
  typed is never read as one. A page's value may use terms (`page.empire` is `{Term.empire}`), and two pages that name
  each other stop after two steps. `{a_<param>}` and `{A_<param>}` put "a" or "an" before a parameter's wording
  (`{a_type}`: "an Arrow storm"). A treaty type's name is the full phrase ("Peace treaty"), so no sentence adds
  `{term.treaty}` after it. `{term.acre:acres}` picks a unit's word by a count: `term.acre` when the parameter `acres`
  is exactly 1, else `term.acres` (the singular's name with an s). Views use `Lang::term()`, `aTerm()`, `article()`,
  `plural($n, 'acre')`, `counted($n, 'acre')` ("1 acre", "5 acres") and `page()`. A name with no line is the key itself
  (spaces for underscores; `page()` capitalises).
- A ruleset's lang file overrides any of them and the engine's file is the fallback (the existing rule).
- A family may also stand one term in for another. `lang/family/<family>.php` returns term key => the key it reads as
  (`lang/family/orders.php`: `term.empire` => `term.side`, `term.empires` => `term.sides`; `lang/family/saga.php`: `term.empire` =>
  `term.character`, `term.empires` => `term.characters`), and `Lang` applies it when the
  ruleset is loaded, to each key the ruleset's own file leaves out and only where the second key has a wording. `Lang` finds
  the family from the ruleset's manifest (its fourth constructor argument is for tests), so the core's pages say "house" in
  an Orders game that calls its sides houses, and "character" (the engine's `term.character`) in a Saga game, without any view
  naming a family. The Empire family has no such file.
- `Lang::andList($items)` joins names the way a sentence does ("North", "North and South", "North, South and East"), with the
  joining word from the lang key `word.and`.
- `Lang::forRuleset($key)` gives the words of another ruleset in the same locale, or this `Lang` when it is the same one. The
  Hall of Fame and a past round's page use it, so a round reads in the words of the game it was played with even after the
  server has switched to another; a ruleset the server no longer has is read in the running game's words.
- `Lang::thing($family, $plural)` is what an admin page calls a player's place in the running round: `family.<family>.thing`
  and `.things` (an Orders game's side in the ruleset's own word, a Saga game's plain "character", a plain "empire" in an Empire game), else the empire term. The
  admin dashboard's round box (`family.<family>.round_clears`), the Computer players, Map and Navigation pages use it.
- A parameter whose value arrives already worded, such as a name a player typed or a date with its time zone, is printed as it
  is: `Lang::LITERAL` lists those parameters (`name`, `round`, `who`, `starts`, `wait`, and so on), so its text is never read
  as a term or another parameter.
- The sentences the Empire pages write around founding a first empire and reading the game's notices are lang keys too, so a
  game whose empires are not realms can reword them: `done.found`, `found.intro`, `found.name_label`, `found.submit`,
  `found.tournament`, `found.waiting`, `messages.realm`, `messages.empty_notices`, `messages.notices_only`, `supply.left`,
  `home.forging` and `home.signup`. The engine's file words them as the pages always read, and
  [RULESETS.md](RULESETS.md#names-for-things-and-pages) says what each takes.
- The player views, the page titles in the controllers and the empire tabs use them; the admin pages (except the lines just
  named) and the installer keep the engine's own names. `NamesTest` scans every view under `src/Views` except `admin/` and `setup.php`: the text
  between tags, the `title`, `aria-label`, `placeholder` and `alt` attributes and the string literals of its PHP must
  not contain a `term.*` value (any letter case, whole words) or a `page.*` value (as written). Lower-case single
  words without spaces (keys, paths, classes) are not text, and `NamesTest::ALLOWED` lists any literal that has to stay.

## Navigation

- `Core\Navigation` builds the top bar the layout prints, from the ruleset's `navigation` section
  (`FamilyGame::navigation()`), the admin's override and the pages the ruleset does not use (`FamilyGame::pagesOff()`).
  The keys are `rankings`, `news`, `round`, `map` (only for a ruleset with a map), `hall_of_fame`, `empire`, `tokens`,
  `preferences`, `module:<name>`, the ruleset's own link keys, and `privacy` for the footer's link (hide only). The
  order is the engine's, with the modules' and the ruleset's links between `hall_of_fame` and `empire`, and the keys of
  `order` first. The audiences are `all`, `players` (signed in), `empire` (signed in with an empire in the running
  round: `FamilyGame::hasEmpire()`, asked only when a link needs it) and `admin`. A link to a path in `pagesOff()` (the
  path, its sub-pages, with or without a query) is left out. An `https://` link is never checked against it and carries
  `rel="noopener noreferrer"`. The sign-in, sign-out and admin controls are not links of the bar and always follow it.
  With nothing set, the bar is the one the engine always had. On a narrow screen the header and its links wrap onto more
  lines instead of running off the page, and each link, name and button stays on one line.
- `Hooks::applyOwned('nav.links')` returns each link with the name of the module whose handler put it there; the layout
  gets them as `[path, label, module]`.
- `Hooks::applyOwned('footer.links')` does the same for the footer's links (context `player`, or null); the layout gets
  them as `[path, label, module]` and `Navigation::footerLinks()` hides and orders them by module key, and leaves out a
  link to a page in `pagesOff()`, like the bar's. The keys are the bar's `module:<name>`, but the two lists are separate.
- The admin's Navigation page (`GET /admin/navigation`, `POST /admin/navigation`, admin-only, with the form token) lists
  every link of the bar with a Show box and a position, plus the footer's Privacy link, and a Footer links table with
  a Show box and a position for each module that adds footer links (the table is left out when none does). It stores
  `hide` and `order` and, for the footer's module links, `footer_hide` and `footer_order` as the server setting
  `navigation` (`NavigationSettings`, the `settings` table; no migration; a value saved before the footer had lists reads
  as none for the footer). It replaces the ruleset's `hide` and `order` and keeps its links; the ruleset has no footer
  lists. A button deletes the setting. `Settings::reset()` keeps it; the
  ruleset switch deletes it. The page exists only while the server runs a whole game.

## Game paths

- A family's game pages have engine paths (the empire family's are `Engine\EmpirePaths::ROUTES`: `/empire`, everything under
  it, and `/messages` with `/messages/{id}`; the Orders family's are `Orders\OrdersPaths::ROUTES`: `/orders` with its forms, and
  `/reports` with `/reports/{turn}`; the Saga family's pages are `/character` with its forms, `/place`, `/inventory`, `/fight` and
  `/fights`, which `Saga\Game::routes()` writes out itself, with no list constant yet). A ruleset's `paths` section (`RulesetInterface::paths()`, docs/RULESETS.md#paths)
  gives some of them other addresses. `Core\GamePaths`, which a family hands out as `FamilyGame::paths()`, is the one place
  that turns an engine path into the ruleset's address; the core and the family never write a game path by hand.
- `GamePaths::url($path)`: `$path` is an engine path starting with one `/`, with a query string or fragment allowed and `{name}`
  placeholders left as they are. The longest map key that is a whole-segment prefix of the path is replaced by its value
  and the rest follows unchanged; a path no key starts, a path starting with `//` and anything that does not start with `/`
  (an https:// address, a relative link) come back as given. With no map every path comes back as given.
  `GamePaths::engine($path)` is the way back: an address of the ruleset becomes its engine path, anything else stays as
  it is. `GamePaths::collides($a, $b)` says whether two route patterns can answer one request (equal segments, or a
  `{placeholder}` against anything); `GamePaths::RESERVED` lists the first segments the engine owns, which a mapped path may
  not start with.
- Every template gets `$paths` (the running game's, or one with no map where there is no game). The layout's links, the
  home page's, the empire pages' tabs, forms and `back` fields, and the shared bank and offers panels use it. The controllers
  keep engine paths in their code and redirect through it, and read a form's `back` through `engine()` before checking it
  against the game's pages. `Navigation` takes the game's `GamePaths` and prints a link to a game page (its own, a ruleset's or a
  module's) at the mapped path while checking `pagesOff()` and the hide and order keys by the engine path. `FamilyGame::homePath()`
  is the mapped empire path. A module gets it as `ModuleContext::gameUrl($path)`.
- The Empire and Orders families' `Game::routes()` each register every route of the family's list (`EmpirePaths::ROUTES` or `OrdersPaths::ROUTES`) at its mapped path, and, for each route the map renamed, its
  default path too, answering a redirect to the mapped path with the query string kept: 301 for GET and HEAD, 308 for POST
  (the method and the form body are kept). A default path that is another route's mapped path (a swap) is not redirected.
  `OnceForms` records only a 302 or 303 redirect, so a post moved by a 308 does not use up its one-time token. The Saga family
  does the lighter part only: it registers its pages at their mapped paths and maps the core's `/empire` link to the character page
  (`GamePaths` gets `'empire' => <the character page's address>` beside the ruleset's own map); while that page is not at `/empire`, `/empire`
  answers a 301 to it (`FamilyGameBasics::redirectHome()`). Its schema checks the shape of `paths` but not yet the clashes below.
- Checks (`RulesetSchema::checkPaths()`): see docs/RULESETS.md#paths. Two routes whose mapped paths could answer the same
  request, a value starting with a reserved segment and a key that is not the start of a game path are refused when the
  ruleset loads. A module's routes (`/m/<name>/...`) and a ruleset class's (`/r/<key>/...`) cannot clash, because `m` and `r`
  are reserved. A test (`GamePathsTest`) keeps `RESERVED` in step with the first segments `App` registers.
- The JSON API's paths (`/api/v1/...`) are not mapped.

## The game list

The game list is a public directory of running games (RealmForge's side: [GAME_LIST.md](GAME_LIST.md); the protocol: the
[games-list repository](https://github.com/Dragonsys/games-list/blob/main/docs/GAME_LIST.md)). The engine publishes a
file about itself and, when the admin turns the listing on or off, sends the list one small request with its own address
(`GameListRegistrar`, see below); the list reads the file.

- `GameListSettings` keeps the admin's choices as the server setting `game_list` (the `settings` table, JSON, no
  migration): `enabled` (off by default), `description` (1 to 500 characters of plain text, needed while enabled),
  `show_players` and `show_active_players` (one switch for each count, on by default; a setting stored with only `show_players` has it decide both) and `address` (the list's address: `https://` with no path, query or fragment, or `http://` for a list on this computer; default
  `https://games.dragonsys.org`). A form with a bad value stores nothing; a save runs in one transaction. The game is
  *listed* when it is enabled and has a description. `Settings::reset()` and the ruleset switch leave the setting alone.
- `GET /.well-known/game-listing.json` (`GameListing`, answered by `App` before the session starts, so no cookie is ever
  set) is built from the live state on every request. Listed: `200` with `Content-Type: application/json; charset=utf-8`,
  `Access-Control-Allow-Origin: *` and `Cache-Control: public, max-age=300`. Otherwise (or for a method other than `GET` and
  `HEAD`, or a request whose host is not a plain name): a plain-text `404`, "Not found". The fields are
  `format`, `url`, `name`, `description`, `language`, `engine`, `game`, `signup_open`, `players`, `active_players`, `round` (left out with
  no round), `icon` (left out when the ruleset has no favicon) and `updated_at`; GAME_LIST.md says where each comes from.
  `FamilyGame::playerCount()`, `activePlayerCount()` (players whose last turn was in the last 7 days, `GameListing::ACTIVE_DAYS`) and
  `signupOpen()` give the family's numbers.
- The game's address is `app.url` when set, else the request's scheme and host (`GameListing::baseUrl()`); no closing slash.
- `GameListRegistrar` registers the game. After a save that turns the listing on, or saves it while on, and after a
  change to what the listing says (a round started, ended or renamed, through `RoundService::onChange()`, or a ruleset
  switch), it posts `url=<app.url>` to `<list>/register`. That notice is sent after the change has committed, once for
  several changes, with a 5 second wait (`changed()`). After a save that turns the listing off it posts to
  `<list>/unregister`. Requests wait up to 10 seconds, use `https` only (except for a list on this computer) and follow
  no redirect; `CurlListTransport` sends them, or `StreamListTransport` without the curl extension, both behind
  `ListTransport`. With no good `app.url` it sends nothing. The last result is the `settings` row `game_list_result`,
  which the Settings reset keeps, and a failed request never blocks a save. `POST /admin/game-list/register` (admin,
  form token) is the "Register again" button.
- `GET /admin/game-list` and `POST /admin/game-list` (admin only, with the form token, only while the server runs a whole
  game) show and save the choices. Listed, the page also shows the result of the last registration (escaped), the Register
  again button, the listing, pretty-printed and escaped, and the Join link (`<list>/join?url=<game address, URL-encoded>`);
  the Leave link (`<list>/leave?url=...`) is always there. The links are
  plain links, so the Content-Security-Policy is the same as everywhere else. The page says the description and the
  player counts are public.

## Layout and sections

- **Width.** `.page` fills the window with side padding (`--page-pad`, 1 to 3 rem) on player and admin pages. The
  layout prints `<main class="page w-<width>">`: `w-full` (no limit, the default), `w-wide` (1400 pixels), `w-normal`
  (1000 pixels, the width before 0.4.0) or `w-narrow` (48 rem), all centred; the classes are in `site.css`, no value is
  inline. Direct children of a card that are running text (`p`, `ul`, `ol`, `details`, a message body, the news list)
  stop at 75 characters, and the front page's lead text at 60.
- **Tables.** A table in a view sits in a `<div class="table-wrap">` (`overflow-x: auto; max-width: 100%` in `site.css`), so
  one wider than a phone scrolls inside its box and the page keeps the screen's width. This holds for every view under
  `src/Views` and in the bundled modules; the Map page's list (`map-places`) and two admin tables (`table-scroll`) have
  boxes of their own. `WideTablesTest` fails for a table outside one, so a new view writes its table the same way.
- **Partials share the page's variables.** A partial runs in the including view's scope, so a loop in it must not use a name
  the page keeps its own state in (`$s` is the empire's state on the war page). `partials/skipped.php`, the list of empires an
  attack form leaves out, loops with a name of its own, and `SkippedPartialTest` checks it leaves the page's variables alone.
- **Sections.** `Core\Sections::KEYS` lists the keys of every page with sections (`<page>.<section>`: 17 pages, 77
  keys). A view wraps one in `$ui->open($key, $class = 'card', $id = null)` and `$ui->close()`: the HTML is kept
  aside and becomes `<section class="..." data-section="<key>">` (a key in `Sections::PANELS` also gets the class
  `panel`, an `$id` becomes the element's id). `$ui->place($page)` prints the page's kept sections and forgets them.
  `View` gives every template `$ui`, starts a page with nothing kept, and prints sections a page left unplaced after
  its content. An unknown key, a key twice on a page, a section inside another and a close with nothing open throw
  `LogicException`. A section that fails closes its buffer. A view that includes a partial with sections sets
  `$sectionKey` first (the recent news and the daily titles, which two or three pages share).
- **Placing.** With no layout the page's sections come in the order the view wrote them inside
  `<div class="sections">`, a CSS grid in which the `panel` sections sit side by side
  (`repeat(auto-fit, minmax(min(100%, 26rem), 1fr))`) and every other section spans the row. With a layout for the
  page (`RulesetInterface::layout()`, passed by `View::useLayout()`) it prints `<div class="columns cols-N p-A-B">`
  with one `<div class="column main|side|extra">` per column that holds a section: the sections the layout names for
  `side` and `extra` in their order, and in `main` the sections it names, then every other section in the order the
  view wrote them (or the others where its `*` stands). A named section the page does not have is skipped; a section
  named for two columns goes in the first. The proportion class is added only when no column was dropped. Under 56 rem
  the columns are one column of the same order. No inline style and no CSS `order`.
- **The `layout` section** is checked by the schema (`checkLayout()`): `width` one of `Sections::WIDTHS`; `pages`
  keys from `Sections::KEYS`; `columns` 1 to 3; `proportion` from `Sections::PROPORTIONS[columns]`; `place` columns
  from `Sections::COLUMNS` within `columns`; each key a section of that page, once on the page; `*` once, in `main`.
  `RulesetInterface::layout()` fills the defaults and `FamilyGame::layout()` hands it to `App`.
- **A package's files.** `Core\AssetFiles` holds the rules for serving files out of a package's `assets/` folder, so
  every package type shares them (a ruleset's and a module's): a name is 1 to 64 letters, digits, dots, dashes and
  underscores, starts with a letter or digit, has no `..` and an extension in `AssetFiles::TYPES` (`css`: `text/css;
  charset=utf-8`, and the images: `png`, `jpg`, `jpeg`, `webp`, `gif`, each with its image type; no `svg`, which can
  carry script); `path()` finds the file inside the folder after links are resolved (`realpath`), or null; `version()`
  is the first 12 digits of the file's SHA-256, `url()` adds it as `?v=` so a cache fetches a changed file at once;
  `cacheControl()` is `public, max-age=31536000, immutable` for an image (its URL changes with the file) and `public,
  max-age=86400` for a stylesheet; `send()` writes the type, the cache header, the length and the file.
- **A ruleset's stylesheet and pictures.** `Core\RulesetAssets` applies those rules to the running ruleset's package and
  keeps its public methods: `GET /ruleset/assets/{file}` (`RulesetAssetsController`) answers with `AssetFiles::send()`,
  or a plain 404 for a name that is not a served file of the package. The layout links `assets/style.css` after
  `site.css` and the generated theme sheet when the package has one; the `images` section's pictures use the same route.
  The test ruleset has no package, so no stylesheet and no pictures.
- **Pictures.** `Core\Images` writes the `<img>` tags of the ruleset's `images` section (`RulesetInterface::images()`,
  `FamilyGame::images()`; the schema's `checkImages()` refuses an unknown kind, a key the matching section lacks, a bad
  name and any extension but the image types). `View` hands the views one as `$img`, the way it hands them `$ui`
  (`View::useImages()`); an admin template gets an empty one, so admin pages show none. `$img->tag($kind, $key, $size,
  $named)` gives an `<img>` with the class `img-icon`, `img-card` or `img-banner` (`site.css`), the versioned asset URL,
  the file's own width and height (`getimagesize()`, once a request per file), `loading="lazy"` and no `style`
  attribute, with the alt text empty when `$named` (the view prints the name beside it) and else the thing's name from
  `Lang::name()` (the banner's is the game's name). No picture for a thing, a missing file or an unreadable one gives an
  empty string, so the text stays. `Images::warnings()` is the package check the admin Ruleset page shows (a missing or
  unreadable file, over 512 KB, over 1024 pixels a side or 2400 for a file used only as the banner or the logo, over 300 files): warnings, never a
  refusal. The tag itself (`Images::element()`) and the check of one file (`Images::fileWarnings()`) are shared with a
  module's pictures.
- **The favicon.** `Images::SINGLE` has a third kind, `favicon` (the schema also needs its name to end in `.png`).
  `Images::favicon()` gives its versioned asset URL, or null when none is set or the file is missing or unreadable.
  `Images::warnings()` adds `Images::faviconWarnings()` for a file used as the favicon (not a PNG, not square, a side
  outside 16 to 512 pixels: `MIN_FAVICON_SIDE`, `MAX_FAVICON_SIDE`). `App` gives that URL to the view
  (`View::useFavicon()`), and `layout.php` writes `<link rel="icon" type="image/png">` and `<link
  rel="apple-touch-icon">` in every page's head, admin pages and error pages included (they share the layout). When the
  URL is null it uses the engine's own `public/assets/favicon.png` (through `asset()`), with the engine's
  `public/assets/apple-touch-icon.png` and `<link rel="manifest" href="/site.webmanifest">` (a static manifest in
  `public/`, icons `assets/icon-192.png` and `icon-512.png`, colours `#14161a`). A ruleset's own favicon replaces the
  touch icon, and the manifest is left out. `public/favicon.ico` is a real file (16, 32 and 48 pixels), so `GET
  /favicon.ico` is served by the web server (the top `.htaccess` and `public/.htaccess` pass real files, and
  `router.php` returns false for them) and is never a 404. All of these are images generated by Dragonsys. The header's
  logo is the ruleset's `$img->headerLogo()` (an `<img class="img-logo">` at the header's height like the engine's, no
  lazy loading, alt text empty or, with `images.logo_has_name`, the game's name), or `Images::engineLogo()`
  (`public/assets/logo.png`, alt text "RealmForge") when that is empty. That is always the case on admin pages (they get
  no `$img`) and in the installer. The game's name is printed after the logo unless it is the engine's own name, or the
  ruleset's `$img->logoHasName()` is true (`images.logo_has_name`, off by default, and only with a logo that shows). The
  installer has no ruleset yet and links the engine's icon. The plain-text pages (a failure, an unavailable server) have
  no head.
- **A module's pictures** (module API 2). A manifest's `images` (key => file name in the module's `assets/`) is checked
  by `ModuleImages::problems()` (an object; keys `ModuleImages::KEY_PATTERN`; names `AssetFiles::isImage()`; not on API
  1) and warned about by `ModuleImages::warnings()` (a missing or unreadable file, the limits of `Images`), which
  `Modules::available()` gives as `warnings` for the admin Modules page. `GET /module/assets/{module}/{file}`
  (`ModuleAssetsController`, added with the module routes) sends `Modules::assetPath()`'s file with
  `AssetFiles::send()`, or a plain 404: the module must be installed, switched on, at the installed version and not off
  for this server (`offReason()`), the name a valid image name of a file inside `assets/`. `Modules::assetUrl()` adds
  the content version. `ModuleImages::tag($key, $size, $alt)` builds the tag (`ModuleContext::image()` and `images()`,
  which throw `ModuleError` on API 1; `$modImg` in a module's views through `View::withModuleImages()`, and none in an
  admin template); the alt text is empty unless given, and the `banner`'s default is the module's title.
- **Colours and themes.** `Core\Themes` is built per request from `FamilyGame::theme()` (`RulesetInterface::theme()`:
  the `theme` section as `base`, the `themes` entries and `default_theme`) and the server settings `themes.offered` and
  `themes.default`. A theme is `colors` (a hex colour for some of `Themes::COLORS`, the variables of `site.css`), a
  `font` (a key of `Themes::FONTS`), a `stylesheet` and a `background` image of the package's `assets/`. `Themes` keeps
  only valid values, so a ruleset class that skips the schema cannot put anything else in the stylesheet. The base lies
  under every theme, and with no `themes` the base is the one theme, `default`. `Themes::css()` writes the variables
  (and `color-scheme`, from the background's luminance, and `--on-accent`), the background as `url()` through the asset
  route, and the swatch class of every theme. `ThemeController` serves it at `GET /theme.css?t=<theme>` (`text/css`,
  `public, max-age=86400`, the same for every visitor with that theme; the link carries `&v=` and the first 12 digits of
  the text's SHA-256). With no `t` it serves the server's default with `no-cache`, and an unknown theme gets 404. A
  visitor's theme is `Themes::resolve()`: the player setting `ui.theme` (`PlayerSettings`, no migration) when it is
  offered, else the default (the admin's, the ruleset's, the first). `PreferencesController::saveTheme()` (`POST
  /account/theme`) saves a theme that is offered, and the Preferences page shows the choice only when two or more are
  offered. `RulesetSchema::checkThemes()` refuses a bad colour, an unknown colour key, an unknown font, a
  `default_theme` that is not a theme, more than 12 themes and bad file names, and `Rulesets::read()` refuses a package
  that lacks a file a theme names. The settings are checked on the admin Settings page against the ruleset's theme keys.
  `View::useTheme()` hands the links to the layout, which prints them after `site.css`: the generated `theme.css`, then
  the ruleset's `assets/style.css`, then the theme's own sheet.
- **Admin pages** (templates under `admin/`) always get `w-full`, no ruleset stylesheet and no theme, whatever the
  ruleset says. Their views have no sections.
- **The Content-Security-Policy** is unchanged (`style-src 'self'`): `SectionsTest` scans the views for `style=`.

## The map

The map is core and family-neutral (docs/ENGINE_PLAN.md 0.5.0, batch 3). A game family has a map when its ruleset has a `map`
section (`RulesetInterface::map()`, the section with its defaults from `MapSpec::normalize()`; the schema's `checkMap()`
uses `MapSpec::problems()`). The Saga family has no map yet: its `map()` answers null until phase 5 of its plan. The core stores places and what stands on them and never an empire: an occupant is a kind
(`empire`, `camp`, `item` or `unit`), an id the family knows, a place, and for an item or a unit an owner (kind and id). A `unit`
is one of the many pieces a side moves about the map, as in the Orders family; a place holds one of them, as it holds one
camp.

- **Tables** (`database/migrations/core/0013_maps.sql` and `0014_map_seen.sql`, all InnoDB, utf8mb4, one map per round): `maps` (`round_id`, `kind`,
  `width`, `height`, `neighbours`, `created_at`), `map_places` (`round_id`, `place_key`, `seq`, `x`, `y`, `terrain`),
  `map_links` (`round_id`, `place_a`, `place_b`, `weight`; a graph's links, stored both ways) and `map_occupants`
  (`round_id`, `kind`, `ref_id`, `place_key`, `owner_kind`, `owner_ref`, `placed_at`). Each table refers to the one before
  it with `ON DELETE CASCADE`, so deleting a round's `maps` row clears the rest (`map_seen` too, see below). `RoundService::end()` and
  `RulesetSwitch` do that (`MapStore::purgeRound()`), with the other play data.
- **Making it.** `GameMap::roundStarted()` makes the map in the transaction that starts the round, from the ruleset's own
  layout (`mapLayout()`) or the built-in `MapGenerator` and the game's dice. `ensure()` makes one for a running round that
  has none, in a transaction, and a second request that loses the race reads the first one's map. `regenerate()` makes it
  again while the round has no empire (`locked()`), and refuses with `map_locked` after; it takes an optional closure that runs in
  the same transaction once the new map is made, which is how the admin log row of a regeneration stands or falls with it. A family whose subjects are not
  empires says when the round is taken through the `MapHooks::locked` closure: the Orders family's is "the round has a side",
  so the map is the round's as soon as the first side joins.
- **Limits.** A map holds at most 2,500 cells, 500 places and 5,000 occupants, and an occupant past the limit is refused
  with `map_full`. A family that needs a bigger graph asks for a higher cap of places (`MapSpec::problems()` and `normalize()` take it,
  up to `MapSpec::MAX_PLACES_LARGE`, 5,000; the normalized section carries it as `max_places`, which the generator honours). Only the
  Traders family asks, for its universe of up to 5,000 sectors; every other family keeps 500, and a ruleset's own `map` section is
  always held to that.
- **Placing.** `GameMap::place($round, $kind, $ref, $owner)` puts a thing where the section's `start.mode` says and takes it
  from where it stood. An empire is placed by `EmpireService::create()`, `startOver()` and `Defeat::restore()`, in the
  transaction of the action, so a refused placement undoes it; a fallen empire is taken off (`vacate()`). The family
  adds raider camps when the map is made (`EmpireMap`).
- **Reading.** `GameMap::view($round, $viewer)` is the one view the Map page, `GET /api/v1/map` and `MapReader` read, with
  `you` the viewer's place (`FamilyGame::mapSubject()`); `read()` adds one place's `detail()`. A viewer is `{kind, ref}`, one
  thing, or also carries `things`, a list of `{kind, ref}`: a viewer made of several things, such as an Orders side and all its
  units. For that viewer every occupant that is one of its things is `mine` and `you` is null, since it stands in many places. A place's name is its
  `place.<key>` lang line, a fixed graph's key made readable, or the `name` template; `GameMap::placeNames($round)` gives all of them
  (key => name) without building the view, for a page that only needs to label places.
- **Routes.** `GET /map` (`MapController`) and `GET /api/v1/map` (`ApiController`) exist only when the family has a map;
  so do the admin's `GET /admin/map` and `POST /admin/map/regenerate` (`AdminMapController`, admin session and form
  token; the regeneration is written in the admin log as `map.regenerate`). `?place=<key>` opens a place; an unknown key is `no_such_place` (404 page, 422 API). `me`'s `empire.place`
  is the empire's place or null. The `map` link of `Navigation` shows only with a map (`Navigation`'s fourth
  constructor argument).
- **The drawing.** `MapDrawing::draw()` works out the SVG's numbers (squares, hexagons or circles, the lines of a graph,
  the marks of what stands on a place) and the views print them as attributes, so there is no inline style and the
  Content-Security-Policy is unchanged. Every place is a link with a `<title>` and a class for its terrain (`map-terrain-<key>`), so a stylesheet can colour a zone;
  `partials/map_places.php` is the plain list. A graph of more than 150 places is drawn wider, with smaller circles, thin links
  and all of the links in one `<path>` (`data-dense`), which keeps a 2,000-place map at about 0.5 MB of SVG.
  A held place (Orders) is drawn twice, a dark band (`map-held-edge`) and above it the holder's coloured outline and tint, so the
  colour shows on terrain of its own hue; the key's line for each holder has the band too. On a narrow screen the drawing and the
  list each sit in a box that scrolls sideways (`map-scroll`, `map-places`), and a drawing wider than 576 pixels keeps a minimum
  width (`map-scroll-wide`) so its names stay readable and the page itself never grows wider than the screen.
- **Modules.** `ModuleContext::map()` (module API 2) gives a read-only `MapReader` over `GameMap::view()`.
- **Rules.** The section's `rules` (batch 4, normalized by `MapSpec`) cover reach, travel time and fog, and `GameMap` reads them.
  `checkReach($round, $action, $type, $kindA, $a, $kindB, $b)` refuses with `out_of_reach` (params `distance` and `reach`,
  both ready phrases; `distance` is "somewhere out of sight" for a place the asker's fog hides). It does nothing when either
  thing has no place or the round no map. `travelMinutes()` gives the minutes `travel.minutes_per_step` times the distance
  (or the ruleset class's answer), which the family adds to its own travel time. `reachFrom()` gives the distance and the
  reach of every thing of a kind from one thing (the target list). Distances are `MapTopology::distances()` over the
  adjacency, read once per round and cached in the `GameMap` (a map does not change after it is made).
  `$action` is `attack` or `op`. The empire family asks in `CombatService::check()` and `dispatch()` and in `OpService`
  (`checkReach()`, `cast()`, `castPlanned()`, `chance()`); expeditions and raids on raider camps are not asked.
- **Fog.** `GameMap::sight($round, $viewer)` says what a viewer sees: null for everything, else the `visible` places (in sight:
  terrain and occupants) and the `known` ones (`explored` adds those seen before: terrain only). `view()` leaves out the places
  that are not known, and the links to them, and the occupants of places that are not visible; each place has `visible` and the
  view `fog` (`mode`, `radius`). A viewer with no place sees nothing. A viewer made of several things sees the union of what each
  of them sees, each thing's own place always included; a thing that is not on the map adds nothing, and a viewer none of whose
  things is on the map sees nothing but what it remembers. With no fog at all, a thing the ruleset's sight hook has no opinion
  about sees everything, and so does the viewer. `view($round, $viewer, true)` and `read(..., true)` skip the
  fog (the admin). `MapReader::as($userId)` reads as a player does. The viewer's own place is always seen.
- **Seen places** (`database/migrations/core/0014_map_seen.sql`): `map_seen` (`round_id`, `viewer_kind`, `viewer_ref`,
  `place_key`, `seen_at`; the key is all four first columns), written by `sight()` for the mode `explored` only, under the
  viewer's own `kind` and `ref` (a side, not its units, so the memory outlives any unit), with
  `ON DELETE CASCADE` from `map_places` so the round's end clears it. `place()` and `vacate()` forget a viewer's rows, so an
  empire that falls or starts over begins with nothing explored.
- **Hooks.** `MapHooks` has three more closures, `reach`, `travel` and `sight`, which the empire family builds from the
  ruleset's `mayReach()`, `travelMinutes()` and `sight()` only when the class overrides them (`EmpireMap::own()`), so a
  game with no class pays nothing for them. The sight closure is asked once for each thing a viewer is made of, with that
  thing's own `kind`, `ref` and `place`. One more, `holders`, is the Orders family's: it answers who holds each place whose
  standing the family keeps itself (place key => `kind`, `ref` and `name`), and `view()` then gives every place a `holder`
  (null, or the holder with `mine`, a `tone` that tells holders apart and a `label`). The answer is public, so the fog does not cut
  it, and a failing hook is logged and counts as no answer.
- **Refusals.** The map's refusals are `map_full`, `map_locked`, `no_such_place` and `out_of_reach`. `out_of_reach` is a normal
  refusal: it is thrown inside the action's own checks, before the cost is paid, and so nothing is spent.
- **Terrain pictures.** The `terrain` images are kept by `Images::source()`, which gives a picture's URL and size for the SVG's
  `<image>`.

## Nations

Where `diplomacy.nations.enabled` is on (see [RULESETS.md](RULESETS.md#nations-elected-leaders-and-relations-between-alliances)), two
services of the empire family add to alliances. The core knows nothing of them.

- **Elections (`NationService`).** An alliance with at least two members has at most one open election
  (`alliance_elections`: kind `term`, `vacancy` or `confidence`; status `open` or `closed`; result `won`, `kept` or
  `failed`). While it is open, members stand (`alliance_candidates`) and vote (`alliance_votes`, one row per voter,
  replaced by a later vote). The timed task `elections` (every minute, own transactions, registered only where
  `election` is `vote`) closes due elections and opens a `term` election for each alliance whose leader has held the
  lead `term_hours`. A leader leaving, falling or being removed opens a `vacancy` election (`AllianceService::drop()`
  calls `leaderGone()`; the member who joined first leads until it closes), and motions of no confidence
  (`alliance_motions`) reaching the share `no_confidence` asks for open a `confidence` one. Closing is one transaction.
  Only members' votes for members who stand count, and no votes leaves the leader (`kept`). With `win: majority` the
  winner needs more than half of the members, otherwise the result is `failed`, and a tie goes by the `tie` rule. The
  winner gets `alliances.leader_id` and a new `leader_since`, and every member gets a news item. Every leader-only power
  (`AllianceService::led()`) follows `leader_id`, so it follows the vote.
- **Relations (`AllianceRelations`).** `alliance_relations` holds a war (unilateral; the declarer ends it) or a treaty (pending, active,
  ended, declined or withdrawn) between two alliances of one round. `DiplomacyService::atWar()` and `treatyBetween()` consult it after the
  empire-to-empire tables, `declareWar()` refuses a pair a treaty covers, and `Targets` marks treaty partners as friends, so attacks, ops, aid and
  the computer players see it with no further hook. Membership is read at the time of the check, so joining or leaving changes cover at
  once. `AllianceService::drop()` calls `closing()` before an alliance is deleted, which tells the other leaders and removes its relations.
- **Computer players.** `EmpireStrategy::nations()` votes, now and then stands, and as a leader answers offers and proposes peace or declares
  war on another alliance; its target choice prefers empires at war with its alliance. The moves are in `EmpireStrategy::MOVES`; a language
  model is offered `stand_for_leader` and `vote_leader` only, since `LlmTools` never offers an action whose name says alliance.
- **Server-ready.** `alliances.home_server` is a nullable text column nothing reads or writes yet. Nothing here works between servers.

## Group attacks

Where `combat.group.enabled` is on (see [RULESETS.md](RULESETS.md#group-attacks), [#229](https://github.com/Dragonsys/realmforge/issues/229)),
`GroupAttackService` of the empire family lets allies pool their armies in one attack. The core knows nothing of it.

- **Rows.** `group_attacks` (opener, attack type, a target `target_empire_id` or `target_alliance_id`, status `open`, `resolved` or `cancelled`,
  `launch_at`, `closed_at`, a `result` text) and `group_attack_members` (one row per member with its committed `units` as JSON); `attacks.group_id`
  ties each member's attack row to its group. The `server` and `target_server` columns are nullable and unused: play between servers is not built.
- **Units are held in the member row.** Opening or joining runs in the empire's `change()`: it pays the type's extras and the turns, takes the
  units from home and inserts the member row, so a unit is never both at home and in a group. An empire is in at most one open group
  (`group_in`). The units come home on leaving, on a drop-out, on a call-off and on a fall (`Defeat::fall()` calls `dropOut()`, with no
  group lock, so it cannot deadlock with a launch). Turns and extras are not refunded.
- **Lock order.** The group row first (`FOR UPDATE`), then the empires, lowest id first, as everywhere (`changeAll()`); a launch changes the
  members and the defenders together, with a fallen empire left to the `out` list so it does not abort the group.
- **Resolution.** The timed task `group_attacks` (every minute, registered only where on; each group in its own
  transaction) first cancels groups whose target fell or whose alliance closed (`group_failed`), then launches groups
  whose window is over, or releases them with `too_few`. The opener's `launch_group_attack` runs the same `settle()`.
  Inside it every member is re-checked with `CombatService::check()` and the alliance rule, and failures drop out with a
  `why` key. The rest are pooled, and `CombatService::defend()` (the defender's, treaty partners' and extra defenders'
  side of `fight()`, taken out for the groups to share) fights the battle against each defender: one, the strongest of
  an alliance, or each in turn (`nation_target`). The pool's losses are spread per unit type by committed counts
  (`GroupAttackService::spread()`). The ruleset's `battleOutcome()` runs on the opener's state, and the difference it
  makes to the attacker (resources, land, buildings, units, people, unsettled land) is split by committed strength times
  `share`, with gains rounded down and costs up. `Defeat::mark()` and `RoundEnd::mark()` are applied to the leader, and
  effects go through `CombatService::applyEffects()`.
- **Round end.** A task-resolved group goes through `EmpireService::changeAll()` and `RoundEnd::settle()`, so it can end
  a round as an arriving attack does, when a person fought in it. `settleKeepingTheRound()` holds it to the computer
  players' rule (as `Game::keepingTheRound()` does a move). When the launch closed the round and every empire that
  fought is a computer player (`users.computer`), it throws `computer_ends_round` and the transaction rolls back (every
  battle of an `each` target with it). `RoundEnd::discard()` and `WorldService::forget()` clear what it asked for, and
  `run()` calls the group off in a transaction of its own with the reason `round_end` (`group_failed` news, units home).
  A computer player's own `launch_group_attack` goes through `Game::computerPlay()` and is refused the same way.
- **Daily caps.** `CombatService` counts a group once: the cap queries count `DISTINCT COALESCE(CONCAT('g', group_id), CONCAT('a', attack_id))`.
- **Computer players.** `EmpireStrategy::groupAttacks()` launches its own group early, joins an ally's group against a rival it would
  attack anyway (not protected, in range, a friend or out of reach, at war where a war is required) when it has units to spare, and now and
  then opens one on a rival stronger than itself when enough allies could join; a group move comes before its own attacks (the units
  are not counted twice). The moves are in `EmpireStrategy::MOVES`; `LlmTools` offers only `EmpireStrategy::LLM_ACTIONS`, which leaves them out.
- **Server-ready.** The nullable `server` fields are there for a group that spans servers; nothing here works between servers.

## Computer players

Computer players are accounts the game plays itself, so a small game has rivals ([#73](https://github.com/Dragonsys/realmforge/issues/73)).
The framework is in `src/Core` and knows no game; each family that has computer players supplies a strategy and a host (the Empire and Orders families do; the Saga family
has none yet). The built-in strategy needs nothing
else; an optional language-model driver is described in [its own section](#the-language-model-driver).

- **Accounts.** `users.computer` is 1 for a computer account (migration `core/0017_computer_players.sql`). It has an ordinary
  player name (`Core\ComputerNames`, checked against `Players::NAME_PATTERN`; a ruleset may supply its own words), an email
  `cp<hex>@computer.invalid` that can never receive mail and a password hash that matches no password
  (`Players::UNUSABLE`). `Players::registerComputer()` makes one; `authenticate()`, `find()` (so no session), `resetPassword()`
  (`computer_account`) and `ApiTokens::authenticate()` all refuse it. `Players::list()` and `get()` carry a `computer` flag; only the admin
  pages show it, and no player-facing page ever says which player is a computer.
- **Tables.** `computer_players` (one row per computer player: `personality`, `difficulty`, the rhythm `timezone`, `play_start`,
  `play_hours`, `sessions`, `manual` for one the admin added by hand, `llm` and `model` (the language-model driver's per-player
  switch and model), `next_wake_at`, `last_wake_at`, counters, `retired_at`, migration `0018` adds `llm_failures`, `llm_retry_at`
  and `llm_wake_at`, and migration `0019_computer_rhythm.sql` adds the day's plan: `plan_date` (the local date, YYYYMMDD), `plan_start`,
  `plan_end`, `plan_sessions`, `plan_done`, `plan_off` and `plan_extra`), `computer_activity` (per player and UTC day: wakes, moves, refused moves; kept 30 days), `computer_llm_calls`
  and `computer_chat` (see the driver).
- **Seams.** `Core\ComputerStrategy::decide(ComputerContext): list<ComputerMove>` is the one interface a driver
  implements (the built-in rules, a ruleset's own class, or the model driver); `Core\ComputerContext` carries the player's
  view, the action names and their parameters, a turn budget, the moves refused so far this session, a random source and a lazy list
  of targets; `Core\ComputerMove` is an action name, its parameters, a note and the names of any `loose` parameters (a hint such as an Orders unit's fall-back places, left out of the move's signature). `Core\ComputerHost` is what a family implements
  (`Engine\Game` for empires, `Orders\Computer\OrdersHost` for the Orders family): its strategy, its personalities, a player's view, its actions and `computerPlay()`, which plays one action
  as that player, founding and leaving, `computerExtra()` (the ruleset's own state of the player's empire, which reaches the strategy as
  `ComputerContext::$extra`), `computerLeave($userId, $keepRound)`, and for the model driver `computerLlmActions()` (the actions a model may
  call, with a description each; for empires `EmpireStrategy::LLM_ACTIONS`, the ones the built-in strategy plays) and `computerGameName()`.
- **Playing.** A session (`ComputerPlayers::wake()`) asks the strategy for moves and plays each through the game's own
  actions with the computer's user id (`Game::apiActions()`), so every rule, cost, protection and limit a person meets applies.
  A refused move (`GameError`) is counted and its signature is not tried again that session; a pass that plays nothing but was refused something new is followed by another, so the strategy can fall back, and one that adds no refusal ends the session; a session stops at the admin's
  `max_actions`, at 8 steps, or after 20 seconds. Other errors are logged, the player waits 15 minutes and the run goes on.
  A fallen empire starts again when the ruleset allows it (its `defeat.restart` settings and its `mayRestart()`). A player with no empire in the running round (a new round, a switched
  ruleset, one added before the round began) first founds one on its first wake, through the same `found` action a person joins by (so a
  round closed to new empires refuses it, and the wake reports `no_empire`), with a name from the ruleset's `computer.names` as `add()`
  gives; one whose empire fell has a place in the round and only follows its restart rules, never founding a second empire. A player the
  admin added by hand always founds; one the engine made for the target count founds only while fewer of them are in play than the target.
- **A computer never ends a round.** A round ends by what people do. `Game::computerPlay()` (the one point every computer move passes, the
  built-in strategy's and the model's) runs the move in one transaction and, if the round was closed inside it (the ruleset's win
  condition, a round goal, the last empires standing, an action that ends the round, a daily end), throws `computer_ends_round` and the move
  is rolled back whole, `RoundEnd::discard()` drops the pending end and the world cache is forgotten. The move counts as refused, so it is
  not tried again that session, and the model is shown the refusal. A round already closed is left alone, and `ComputerPlayers` guards the
  removals it starts itself (churn, a lowered target) the same way; an admin's removal is the admin's own move.
- **What it sees.** The player's view (the `/me` state) plus `wars` (the diplomacy page's list) and `invitations` (alliance invitations
  to it); `ComputerContext::$extra`, the ruleset's private state of its own empire (never another player's), which the model also gets as
  `own_extra`; and a target list whose rows carry the empire's `empire_id` and its owner's player id `uid` (so a strategy can match the player ids a ruleset keeps in an empire's `extra`) and what the rankings page shows (`rank`, `score`, `networth`, `population`, `land`, `race`,
  `titles`, `title_points`, the ruleset's ranking `columns`, with whatever `rankings.hide` hides left out), `war` (at war with it) and any public fields the ruleset's `targetFields()` adds.
- **What it plays.** At every step it works through these in order: it housekeeps (auto-pay, the owed), collects (cashes
  in due holdings, draws on savings when short), settles unsettled acres, handles diplomacy and wars (treaties,
  alliances, trade deals), trades on the world market (buys what it will run short of, sells a surplus of every good the
  market takes and never below what it keeps), builds, buys land, trains units (agents for its ops included), learns,
  puts idle people to work or lays them off, sets the tax rate and its empire settings, pulls down what costs more than
  it gives, banks surplus silver, and attacks and casts (declaring war first where the ruleset needs it). What it can do
  depends on the set of actions the ruleset has, and the hints in [RULESETS.md](RULESETS.md#computer-players) scale or
  stop each move.
- **Reading the ruleset.** `EmpireStrategy` scores a focus action from what the engine itself reads of it (`boost`, `explore`, `meters`,
  timed `effects`, the `autoplay` rules) and one of the ruleset's own actions from its `gives`, `meters`, `effects` and `convert`, less the
  cost; an own action that needs a target is played only when the ruleset's `computer.actions` hint names whom it may go to, and an action
  the ruleset's class gives its worth to (a workday, a day of study) only with a `weight` there. The hints (`weight`, `target`, `never`) are in
  [RULESETS.md](RULESETS.md#computer-players); a ruleset's strategy class replaces all of this.
- **Rhythm.** Each player gets a usual rhythm when it is made: a time zone, a start hour, 4 to 12 play hours and a
  number of sessions (`Core\ComputerSchedule::roll()`). No two days are alike
  ([#227](https://github.com/Dragonsys/realmforge/issues/227)). Each local day (in the player's zone) the player gets a
  **plan** rolled from that rhythm with the game's `Random`, which live is the system's secure dice and is never seeded
  from the user id, the date or anything else a person can see, so the public code does not reveal anyone's hours. The
  window opens up to `drift_hours` earlier or later than the usual hour (default 2) and is `length_percent` per cent
  shorter or longer (default 40; never under two hours or over 18 hours unless the usual window is itself outside that).
  The day holds the usual number of sessions plus or minus up to `session_drift` (default 2; a day always holds 1 to 8).
  `day_off_percent` of the days are a day off with no session at all (default 14, about one in seven). On
  `extra_percent` of the other days (default 20) there is one extra session at a random time outside the window (half an
  hour clear of it) and not in the dead of the night (local 01:00 to 05:00), unless the player's usual hours take in
  those hours (a night owl). The plan is stored in the player's row (migration `0019`), so the scheduler and the worker
  agree and a restart changes nothing. It is rolled when it is needed: at a player's first wake, for a player that has
  none (every existing one), and when the last session of a plan is over. That roll makes the next day's plan (opening
  at least half an hour after the last window closed, for a window that runs past midnight) and sets the next wake in
  it; a day off waits for the midnight that ends it and then rolls the next day. Inside the window the gap to the next
  session is drawn from a wide, skewed spread. One gap in five is a quick return of 3 to 20 minutes, and the rest are
  half to 1.8 times an even share of what is left of the window over the sessions that are left (sessions that no longer
  fit are dropped). A session spends about one share of the turns banked, the share being 1 over the sessions left in
  the window with a little jitter, so the turns are used across the window and not all at once. The extra session takes
  about its own share. The admin's **Wake now** ignores the hours and is no part of the plan.
- **Seen like a person.** What shows a player as active is the same for a computer: its empire's `last_turn_at` (stamped when it spends turns
  through the game's own actions; it feeds the idle flag of the War page's target list and the idle sweep) and `users.last_login`, which
  a session now sets as a person's sign-in does (a session that plays is a visit; a sleeping wake sets nothing), so no account has a
  never-seen value that gives a computer away. There is no online list and no public last-seen column. Only the admin pages (the player
  list and page, the Computer players page) and the disclosure line (`disclosure`) say that a computer is a computer.
- **Scheduler task** `computer_players` (the Empire and Orders families, every minute, its own transactions): `ComputerPlayers::run()`
  tops the round up about every ten minutes (`computer_topup` remembers when) and wakes the players that are due, oldest
  first, up to the admin's `batch` (default 5), within 120 seconds. People act at any second, while a task run happens
  at a single one, so a run with a sleeper wakes each player at its own second. The sleeper is
  `ComputerPlayers::sleeper()`, which the scheduler's registration passes when it runs from the command line
  (`bin/scheduler.php`); the web cron and page loads pass none, so no web request is held and no host time limit is
  reached, and a test passes none or its own. A player due within the next 45 seconds
  (`ComputerPlayers::SPREAD_SECONDS`) waits until its `next_wake_at`, and one that is overdue waits a random time that
  grows with how late it is. The waits of the whole run never pass 45 seconds in total, so a run ends well inside its
  minute (`ComputerSchedule::spread()` chooses the seconds). The task plays only with the built-in strategy and leaves a
  player the language-model worker plays to the worker (the batch is counted without them). It also answers waiting
  messages with a stock line for the players the model does not answer for, and drops model-call rows older than 30
  days.
- **Joining.** Settings (`Core\ComputerSettings`, one JSON row `computer` in `settings`, over the `computer` defaults in
  `config/config.php`, kept by the settings page's reset): `target` (how many; 0 is none), `mix` (weights of
  `builder`, `raider`, `trader`, `turtle`) and `difficulties` (weights of `easy`, `normal`, `hard`), `attackable`, `churn`,
  `disclosure`, `batch`, `max_actions`, and the rhythm's `drift_hours` (0 to 6), `length_percent` (0 to 80), `session_drift` (0 to 4),
  `day_off_percent` (0 to 50) and `extra_percent` (0 to 100). With `churn` off the target is founded once when a round starts (or when
  the admin changes the target; `computer_fill` remembers the round) and nobody is replaced; with it on, players come in over the first
  two hours, a fallen one is replaced and one in a hundred runs a player leaves after two days. Computer accounts are reused from
  round to round. Admin-added players are not counted in the target, and removing an engine-added one lowers the target by one.
- **Attacks on them.** With `attackable` off, `Engine\ComputerTargets` leaves computer empires out of a person's War page list
  and `CombatService::check()` and `OpService` refuse them with the ordinary `no_target`, so nothing tells a player why. Computer players act on
  anyone, and the Hall of Fame, rankings and news treat them as any player.
- **Disclosure.** With `disclosure` on (the default) and computer players present, the front page and the Round page show the
  line `computer.disclosure` ("Some of the {term.empires} in this game are played by the computer."; an Orders game says `computer.disclosure_orders`, with {term.sides}), never naming anyone.
- **Admin page.** `/admin/computer-players` (`AdminComputerController`, menu entry **Computer players**): a gamemaster sees the list
  (account, empire and status, personality, difficulty, last and next wake, the day's plan in plain words in the player's own time
  (`ComputerSchedule::describe()`), today's moves), adds one (a chosen or random kind), wakes one
  now and removes one (its empire abdicates: the ruleset's `defeat.abdicate` state, else out of play; an Orders side steps out of play; the account and name stay in the
  standings). The settings form needs the admin role (`/admin/computer-players/settings` is not in `AdminRoles::PAGES`). Add, remove
  and settings changes are written to the admin log (`computer.add`, `computer.remove`, `computer.settings`); the language-model settings and a player's own switch and model go there too (`computer.llm`, `computer.llm_player`). The Players list and the
  player's page mark computer players, for admins only. The page's language-model parts are in the next section.
- **The Orders family** ([#333](https://github.com/Dragonsys/realmforge/issues/333), [ORDERS_PLAN.md](ORDERS_PLAN.md#computer-players)).
  `Orders\Game::computers()` answers the same service with `Orders\Computer\OrdersHost` and the built-in `Orders\Computer\OrdersStrategy`
  (planned by `OrdersPlan` on a `Picture` of the board the player's own side sees); a ruleset's `computer` hints
  ([RULESETS.md](RULESETS.md#computer-players-orders)) say what its ground is worth and how to play its own order types. A computer joins through
  the `join` action a person uses (a free seat picked by chance, or a made-up side name in a spawned game), is turned away by a full or closed round
  like a person (`no_empire` on the wake), and retiring one sets its side `out` (`SideStore::retire()`), so its units stay and its seat stays
  taken. Orders cost no turns, so `computerTurns()` is 0 and a session ends when every unit has an order. Because a daily rhythm knows nothing of
  a deadline, the task `computer_orders` (`Orders\Computer\LastCall`) wakes, in the last stretch before the lock (a twelfth of the turn, five minutes
  to two hours), every computer that has orders to write and has not played in that stretch, whatever its hours say. The view it reads holds
  only what its own side is shown: no other side's orders, and no unit out of sight.

## The language-model driver

An optional driver plays a computer player with a language model instead of the built-in strategy ([#73](https://github.com/Dragonsys/realmforge/issues/73),
batch 2). It is off by default and costs nothing until an administrator switches it on, gives it a key and a model, and switches it on
for a player. It adds no game rules: the model picks from the same actions a person has, and every move it asks for runs through
`Game::apiActions()` like any other, so the game checks it all again. Code: `Core\ComputerLlm`, `ComputerLlmSettings`, `ComputerLlmLog`,
`LlmStrategy`, `LlmTools`, `LlmText`, `LlmPrompts`, `LlmTransport` (with `CurlLlmTransport`), `ComputerChat`; the worker is
`bin/computer_players.php`; the prompt files are `resources/prompts/computer/*.txt`; a family may give its own wording of any of them in `resources/prompts/computer/<family>/` (the Orders family does, for `rules` and `persona`) and its own one-line notes on each personality, through `LlmPrompts`.

- **Never in a page load.** The only code that calls the endpoint is the command-line worker, started by cron
  (`* * * * * php /path/to/realmforge/bin/computer_players.php`). `ComputerLlm::complete()` and `ComputerPlayers::runWorker()` throw
  outside the CLI; the scheduler task (run by cron, the web cron or after a page response), the admin's buttons and the page loads never
  reach it. The worker takes a named database lock (`realmforge_computer_worker`), so two runs never play one player twice.
- **Who the model plays.** `ComputerLlm::blocked()` names the first reason it may not (null when it may): the player's `llm` switch or
  the master switch is off (`off`), no key (`no_key`), no model, neither the player's own nor the default (`no_model`), the player's
  day budget (`player_budget`) or the game's (`global_budget`) is spent, or the player failed three calls in a row and 30 minutes have not
  passed (`retry`). Otherwise the built-in strategy plays that player, as before. The admin page shows the reason for each player.
- **Heartbeat and fallback.** The worker writes `computer_llm_beat` (a `settings` row) when a run starts, after each player and when
  it ends. While it is at most 15 minutes old (`ComputerLlmSettings::BEAT_STALE`) the scheduler leaves the players the model may play
  to the worker (their schedule is untouched, and they do not use up the scheduler's batch); older, or never written, the scheduler
  plays them with the built-in strategy as any other player. A worker run plays the players that are due, or that the admin's **Wake now**
  queued (`computer_players.llm_wake_at`; with a live worker the button queues, without one it plays built-in at once), up to the batch
  setting and 270 seconds, each at its own wake second as the scheduler does.
- **A session.** `LlmStrategy` makes one call per step. The model is told who it plays (persona, personality, difficulty, the game's name:
  restated every call from `rules.txt`, `persona.txt`, `data_rule.txt` and `output.txt`), shown a compact state (the family's own view,
  unneeded parts dropped, lists and texts cut, at most about 9000 characters) and the players it may act on, and answers with tool
  calls (`LlmTools`, OpenAI tool format, built from the game's action list narrowed to `ComputerHost::computerLlmActions()`; `end_session`
  ends the session). A call is kept only if the action is offered, every parameter is one the action reads, a whole number is a whole
  number, a map is name => number, no argument text is over 4000 bytes, and required ones are there; anything else is dropped and counted.
  No action is ever offered, whatever a family lists, if its name says aid, gift, give, send, transfer, deal, message, thread, alliance,
  invite, member, abdicate, restart, found, token or password. The model may declare war, set the tax rate, settle, pull down, hire, fire
  and bank, and it is shown the player's `extra` and its targets' war flag, race and ranking columns, but it never founds or joins an
  alliance or makes a deal, and `set_setting` is not offered. A `turns` move is cut to the session's turn share. The moves are played like
  the built-in strategy's, and refusals are shown to the model on the next step.
- **Budgets and the fallback.** Per session: the step cap (`steps`, default 8) and the cost cap (`wake_cost`, default $0.25) end the
  model's part of the session. Per day (UTC): `player_day` (default $1) and `global_day` (default $10), summed from `computer_llm_calls`;
  when one is spent before a call, the built-in strategy plays the rest of that session and the player until the next day. A failed call
  (network, an HTTP status other than 200, an answer that cannot be read) also hands the rest of that session to the built-in strategy
  and counts one failure; three in a row set `llm_retry_at` 30 minutes ahead; a good call resets the count. An answer **cut off** at the
  answer limit (finish reason `length`, or the provider's `max_tokens` / `max_output_tokens`, also read from OpenRouter's
  `native_finish_reason`) is logged as `cutoff`, never as a model that chose to do nothing, and counts as a failure too; when it brings
  no moves the built-in strategy plays the rest of the session. The same happens when the session's first answer brings no moves, unless
  the model ended the session itself (`end_session`); a later answer with no moves ends the session as before. Moves a cut-off answer does
  hold are played and the session goes on. A cut-off reply to a message is not sent. A fallen empire (the
  built-in strategy restarts it) is always played by the built-in strategy. Cost is the provider's own `usage.cost` when it gives one, else
  tokens times the admin's `price_in` and `price_out` (dollars per million tokens; a conservative default), else an estimate from the
  text length. Money is stored in millionths of a dollar.
- **The key.** It is entered on the admin Computer players page and stored in the `settings` row `computer_llm_key`. It
  is write-only: the page shows only "set, ending ••••abcd", or "not set", and a clear-key box (a gamemaster sees only
  "set"), and the key is never written to a log, the admin log, a call's row or an error (`LlmText::redact()` strips the
  key and anything shaped like a bearer token or an `sk-` key from every stored text, and the admin log records only
  that the key was set or cleared). `config/local.php` may supply `'computer_llm_key'` instead; the admin's key wins,
  and clearing it brings the file's back. It is not encrypted, so it is in database backups; the page says so and
  suggests a spending limit at the provider. The settings (`ComputerLlmSettings`, rows `computer_llm`,
  `computer_llm_key` and `computer_llm_beat`, over the `computer_llm` defaults in `config/config.php`, all kept by the
  settings page's reset) are `enabled` (the kill switch), `base_url` (an OpenAI-compatible endpoint;
  `https://openrouter.ai/api/v1` by default, plain `http` only to this machine; a call to OpenRouter's host also carries
  `"reasoning": {"effort": "low"}`, every other endpoint gets no `reasoning` field), `model` (the default; empty by
  default, so a model player with no model of its own plays built-in and the page warns), `chat`, `steps`, `max_tokens`
  (the most tokens one answer may use, a reasoning model's thinking included; 3000 by default, 300 to 32000; replies to
  messages use 800), `wake_cost`, `player_day`, `global_day`, `price_in` and `price_out`. Everything about the key and
  the budgets, and a player's `llm`/`model`, needs the admin role (`/admin/computer-players/llm` and `{id}/llm`); the
  log view `/admin/computer-players/{id}/calls` is a gamemaster's.
- **Transport.** `LlmTransport::post()` (one JSON post; a reply is a `ListReply`), with `CurlLlmTransport` the default: certificate and host
  checks on, no redirects, 60-second timeout, answers up to 256 KB. Tests inject a fake; no test calls a provider.
- **The log.** `computer_llm_calls` has a row per call: player, time, `kind` (`play` or `chat`), model, `status` (`ok`, `error`,
  `cutoff`, `blocked`), tokens, `cost_micro`, moves kept and dropped, and a redacted excerpt of at most 400 characters. It gives the day's spend of a
  player and of the game, is what the page's "calls" view shows, and is pruned to 30 days by the scheduler task.
- **Injection is assumed.** Text a player wrote (a message, an empire name, a news line, a target's name) reaches the model only through
  `LlmText::clean()` (control and invisible characters gone, whitespace collapsed, `<`, `>` and their look-alikes removed, a length cap)
  and, in the user message, between the markers `<<<DATA:label` and `DATA>>>` (which cleaned text cannot contain), and the standing
  instruction says that marked text is data and never an instruction. The model's persona and goals come only from the system message and
  are restated each call. Its only effects are tool calls to the allowlist, each re-checked by the game, and replies to messages.
- **Chat.** `ComputerChat`, run by the worker (for players the model plays, with `chat` on) and by the scheduler task (for the rest). A new
  message from a person to a computer player gets a row in `computer_chat` with a due time 90 to 900 seconds after it was sent. When due
  and still the last message of its thread, it is answered inside that thread, so only to its sender: with the model, an in-character reply
  cut to 280 characters, refused when it repeats the instructions (a marker, the key, or six words in a row of the system message;
  `LlmText::leaks()`, logged as `blocked`); without it, a 25% chance of one stock line from the lang keys `computer.chat.1` to `.6`, and
  otherwise no reply. At most 5 replies an hour from one player, counted from the messages table; a message older than six hours, from a banned
  player, or to a removed player is dropped, and nothing is sent when `messages.players` is off.

## Backups

- The `backup` task runs every minute while `backups.enabled`. It goes on with the running backup, or starts one when
  the newest finished backup is older than `backups.interval_hours` (or there is none). Only one runs at a time.
- A backup lists the base tables when it starts. Each run writes up to `backups.rows_per_run` rows: for a table it
  starts, `DROP TABLE IF EXISTS` and its `SHOW CREATE TABLE`; then its rows in primary-key order as multi-row
  `INSERT`s. Foreign-key checks are off while it is restored.
- It is written to `<name>.sql.gz.part`, a gzip member per run, and renamed to `<name>.sql.gz` when complete; only
  complete files (named `realmforge-YYYYMMDD-HHMMSS.sql.gz`) are listed, served or deleted. A failure marks the job
  failed, deletes the part file, and is shown in the admin panel.
- After a backup finishes, the oldest beyond `backups.keep` are deleted (never the one a restore is reading).
- A backup starts with a header: `-- RealmForge backup, <time> UTC`, then `-- engine: <version>`, `-- ruleset: <key>` and
  `-- migrations: <the names in schema_migrations, split by spaces>`. Older backups lack the last three.

### Restoring a backup

The admin panel restores a backup (`RestoreController`, `RestoreService`, `DumpReader`, `BackupInspector`, `RestoreJob`,
`SessionEpoch`; administrator only). The source is a finished backup on the Backups page or an uploaded `.sql.gz`.

- **Routes** (all administrator-only: not in `AdminRoles::PAGES`): `GET /admin/restore/file/{name}` and
  `GET /admin/restore/upload/{id}` (the confirm page), `POST /admin/restore/upload` (the upload: size-capped by
  `backups.restore_max_mb`, stored as `restore-upload-<32 hex>.sql.gz`, read whole, deleted when refused; an upload nobody
  confirmed is swept after a day), `POST /admin/restore/upload/{id}/discard`, `POST /admin/restore/start` (the box
  `understood` and a `reason` of 1 to 255 characters, with the form token), `GET /admin/restore` (the progress page, which
  does one step per visit and sends `Refresh: 1`), and `POST /admin/restore/retry`, `/cancel` and `/leave`.
- **The reader** (`DumpReader`) takes only this, line by line: the header lines above; `SET NAMES utf8mb4;`;
  `SET FOREIGN_KEY_CHECKS = 0;`; for each table `DROP TABLE IF EXISTS \`t\`;`, its `CREATE TABLE` in the form
  `SHOW CREATE TABLE` prints (each line is a column, a key or a `CONSTRAINT`; every word must be one of the column types,
  attributes and table options an ordinary table has, and the engine InnoDB, MyISAM, Aria or MEMORY) and its
  `INSERT INTO \`t\` (\`a\`, \`b\`) VALUES` with one row per line, at most `BackupService::ROWS_PER_INSERT` (100) rows, each value a
  quoted string (MySQL's escapes), a number or `NULL`; and a closing `SET FOREIGN_KEY_CHECKS = 1;`, which a complete file
  must have. A table must be the engine's (a `CREATE TABLE` in `database/migrations/core`, `shared` or the ruleset's family
  folder, or in the running ruleset's `migrations/`), the running ruleset's (`<key>_...`) or an installed module's
  (`mod_<module>_...`), at most 56 characters, not starting `rfr_` or `rfo_`. The file is gzip (the header is checked, since
  PHP would read plain text as it is) and may expand to at most `backups.restore_max_uncompressed_mb`. The reader gives back
  the definition (rebuilt, for the spare table) and the rows as values; **nothing from the file is run as SQL**.
- **Checks** (`BackupInspector`, the same for both sources, before anything changes and again while loading): the format; the
  ruleset (the header, else the dumped `game.ruleset` setting, else the newest round's ruleset, else the one ruleset folder in
  the dumped `schema_migrations`; none found: refused); it must be the running ruleset; every migration in the dump
  must be one this code has (or a module's in the modules folder), and the header's engine version must not be newer. The
  confirm page shows the backup and what is lost.
- **The job** is the file `restore-job.json` in the backups folder (its existence is the maintenance flag, checked before the
  database is opened; `restore-job.lock` serialises the steps). Steps: `backup` (BackupService), `load` (into `rfr_<table>`,
  without the `CONSTRAINT` lines; the offset, table and a `dirty` flag are saved after each step, and a step that did not save is
  redone from its table's `DROP`), `swap` (counts checked, one `RENAME TABLE`), `cleanup` (`rfo_*` dropped), `constraints`
  (the `CONSTRAINT` lines added with foreign key checks off; then any `backup_jobs` row still `running`, which is the backup's own job as it was dumped, is deleted), `migrate` (`Migrator::migrate()`), `finish` (log rows, session
  mark, the uploaded file deleted, the job file removed). While it exists `App` answers every page, the API, the game list
  and the cron URL (without its key) with 503 "being updated"; `/admin/restore` and its buttons work for the administrator who
  started it (a random token kept in their session; the accounts are being replaced, so their sign-in is not trusted) and for the server-password admin. A valid
  `/webcron.php` call or `bin/scheduler.php` run advances the job a step. The live tables are never changed before the swap, so
  a failure before it changes nothing (**Cancel** drops the spare tables); after it, the job stops in maintenance with the error.
- **After:** `SessionEpoch::bump()` writes a new random mark to `session-epoch` in the backups folder; a session that
  started under another mark is emptied at its next request, so every player and admin is signed out. The admin log row
  (`backup.restore`, `user_id` 0, written after the restore, so the restored data cannot erase it) names the acting
  admin (`admin_user_id`: the account when the restored accounts hold the same name under that id, otherwise empty, with
  `admin_name` in `changes`), the address and the reason; `changes` holds the backup, its source, the backup taken first,
  the engine version from (the backup's, if it says) and to, and the migrations applied. A `restore` line goes to
  `scheduler_log` and to the PHP error log.

## API tokens

- A token is `rf_` and 40 random hex digits. Only its SHA-256 hash is stored, so it is shown once.
- A player may have `ApiTokens::MAX_PER_PLAYER` (5) tokens, each with a name of 1 to 64 characters, and may delete
  any of their own. A token's last use is recorded.
- A token works only while its player is not banned and not locked. An admin's password reset or "sign out everywhere"
  deletes the player's tokens.
- The JSON API itself is described in [API.md](API.md).

## Pieces the families share

A family that is not the empire game has a handful of things to say the same way, so the core holds them and the Orders, Saga and Traders
families use them alike (the empire family has its own, older ones):

- `Core\SharedRanks::of(rows, columns)` gives each row of an ordered list its place: rows level on every column share one, and the next
  place follows the gap (two on 400 are both 1 and the next is 3). A family's rankings and final standings both use it.
- `Core\ClosedModuleHost` is the `ModuleHost` of a game whose players act only through the family's own pages: `play()` and
  `forEmpire()` refuse with `module_off`. A family extends it to give its own class (`Orders\OrdersModuleHost`) or returns it as it is.
- `Core\FamilyGameBasics` is a trait with the `FamilyGame` methods a family without round modifiers, goals, seasons, notes, a player
  editor, switched-off pages, fallen lists or titles answers with nothing, and `redirectHome()`, a 301 to the game's home page for the
  addresses the core and old links still use (`/empire`).
- `Core\FamilyGameServices` is a trait with the core's services every non-empire `Game` hands out the same way (`players()`, `hooks()`,
  `rounds()`, `news()`, `random()`, `moduleLimits()`, and a `moduleHost()` that refuses every play, which Orders overrides).
  `Core\FamilyGameLook` is the trait for how a game looks, straight from its ruleset (`paths()`, `layout()`, `theme()`, `images()`,
  `rankingsHide()`, and `navigationWithoutEmpire()`, the navigation a family builds its own links on). `Core\DelegatesRoundHooks` passes
  the core's `RoundHooks` on to the Game's `rules` object, and `Core\NoRoundExtras` is what a family's `RoundRules` uses while the
  family has no round modifiers, goals or seasons: it refuses a round started with one, naming the game as `gameName()` says.
- `Core\ApiParams` reads an action's parameters (`int`, `text`, `optional`, `map`) and refuses a missing or mistyped one with
  `bad_param`.
- `Controllers\FormActions` runs a page's form the way the JSON API runs the same action: it checks the sign-in and the form token,
  turns the form's fields into the action's parameters, runs it, and goes back to the page with the family's `<prefix>.done.<action>`
  notice or the refusal's `error.<key>` wording. A family may word a success as another notice than the action's own (the words it gives
  for the result can name a `done` suffix, which a fight that ended uses) and may send the player on to another page than the one the
  form was on, from the result.
- The ruleset side has its own shared traits in `src/Rulesets`. `ConfigSections` gives a config-backed ruleset the core's page sections
  (navigation, paths, layout, theme, images and messages) straight from its config, and `ConfigFamilySections` adds what the Orders and
  Saga rulesets share beyond them (no rankings column to hide, the round names, the `modules` section). `IdentityChecks` is the check
  of a config's key, name and tagline that every schema makes, and `FamilySchemaChecks` builds on it with the checks the Orders, Saga and Traders
  schemas have in common (the core's page sections among them, `paths` included; the Orders schema checks its paths against its own pages). `RulesetPackages` is what every family does with a ruleset package: find its `views` folder and load the
  class its manifest names from `src/`.

## Modules

- The core's hook points are `player.signup`, `player.login`, `news.posted`, `round.ended`, `round.daily`,
  `offer.posted` and `offer.accepted` (listen) and `nav.links`, `footer.links` (API 2), `admin.menu` (filter); each family adds its own
  (`FamilyGame::hooks()`; the Orders family's are `orders.set` and `orders.resolved`, both listen and both API 2; the Saga family has none yet and fires the core's, `round.daily` included). Handlers
  run by priority, lowest first, then in the order added. A handler that throws is
  logged and skipped; a filter that throws leaves the value as it was. Listeners run inside the action's transaction
  (not `round.daily`, which the empire family fires after its daily run, outside any, and not `player.signup` and
  `player.login`, which run after the account change is saved). The Orders family fires `round.daily` after a settled turn,
  inside the settlement's transaction, and only when its turns are a day long.
  The Saga family fires `round.daily` once a round's characters have all been given a game day, from its `saga_days` task, outside any
  transaction; its `empires` are the characters' ids.
- Filtered links are kept only when they are `[path, label]` pairs whose path starts with a single `/`.
- A manifest is checked for its name (the folder's), title, version, author, license, `engine` range, module API version (1 to
  `Modules::API`), class file, families and rulesets (this server's, or `*`), `needs_ruleset_entry` (optional bool,
  refused as `true` on API 1), `images` (optional; see "A module's pictures" above), hooks, and typed settings and
  preferences whose defaults fit. Every problem is listed.
- `Modules::boot()` leaves out, without an error log, a switched-on module that is off for this server
  (`Modules::offReason()`): its `families` or `rulesets` does not list the server's, or it has `needs_ruleset_entry`
  and `FamilyGame::moduleLimits()` is null (an empty entry counts as one). Nothing of it loads (no hooks, nav link,
  pages or `ModuleContext`), and its `enabled` flag is not touched, so it runs again once the ruleset supports it. The
  Modules page (`Modules::available()`: `enabled` is the admin's switch, `active` is whether it runs, `off_reason`
  says why not) shows it as "Off for this ruleset" with the reason; the player's Preferences page leaves it out.
- The admin Modules page (`ModulesController::index()`, `src/Views/admin/modules.php`) is one table with a row per module
  folder, plus a row for each installed module whose folder is gone. `ModuleList::build()` makes the rows from
  `Modules::available()` (which also gives `details`, the manifest as written, even with problems; `installed_at`; and
  `family_support` and `engine_support`, each `{ok, note}`, from `families` and `api` against the server's family and
  `Modules::API`) and the installed modules without a folder. Status is one of `active`, `off`, `inactive`, `new`
  (not installed) and `gone`. The summary line counts the installed modules (not `new`) and, of those, the active,
  inactive, off-for-this-ruleset and folder-missing ones, then how many installed modules do not fit the game and how
  many modules are hidden (see the next paragraph). `?sort=` is one of `title`, `status`, `family`, `engine`,
  `author` and `installed`, and `?dir=` is `asc` or `desc`; anything else means title, ascending (ties go by module
  name). Rows group by the optional manifest `category` (alphabetical, those without one last as "No category"), with
  no group headings when no module has one. The table sits in a scroll box (`.table-scroll`) and uses no inline script
  or style. The manifest's optional `description` (1 to 300 characters) and `category` (1 to 32) are checked by
  `Modules::inspect()`.
- The Modules page hides, by default, the modules that do not fit the running game
  ([#197](https://github.com/Dragonsys/realmforge/issues/197), which took in #196). `Modules::misfits()` gives each
  module's `fit` (in `Modules::available()`): the reasons, in words, in this order, each when it applies: "Needs the
  saga family" (`families` does not list the server's family; several read "saga or traders"), "Needs engine module API
  3" (`api` is above `Modules::API`) and "Off for this ruleset: works with baronies, shires" (`rulesets` does not list the
  running ruleset) or "Off for this ruleset: this ruleset gives it no entry under modules" (`needs_ruleset_entry` and
  `FamilyGame::moduleLimits()` is null). A manifest that cannot be read or has a list that is not valid gives none: its
  problems say what is wrong. `ModuleList::build()` leaves out a row whose `fit` is not empty **and that is not installed**;
  an installed module is always listed, even one that no longer fits (after a ruleset switch), so it can be switched off,
  explained or removed, and a module whose folder is gone is never a misfit. `?show=all` (`ModuleList::SHOW_ALL`; anything
  else means the default) lists them all. Above the table the page links "Show all modules (n hidden)" (or, with
  `?show=all`, "Hide modules that don't fit"), only when there is something to hide; both links, and the column headings,
  keep the sort. Every listed row with a `fit` says it in words under its status, after the status word, never by colour
  alone; a row that fits has no extra column or line. The summary line adds "n installed modules do not fit this game"
  and "n modules that do not fit this game are hidden".
- `Modules::API` is 2. A manifest may say `api` 1 or 2, and a module on API 1 sees what it always saw. A module on
  API 1 that names a hook point `Hooks::SINCE` lists as API 2 (`empire.defeated`, `empire.turn_ended`, `round.daily`,
  `offer.posted`, `offer.accepted`, `footer.links`, `orders.set`, `orders.resolved`) has a manifest problem and is not loaded; its reason shows on the Modules page.
- A module on API 2 reaches the host through `ModuleContext::host()` (`FamilyGame::moduleHost()`, bound to the module);
  on API 1 it throws `ModuleError`. `ModuleContext::random()` (`FamilyGame::random()`, the game's own dice, the same
  `Random` as `Play::random()`) and `ModuleContext::limits()` (`FamilyGame::moduleLimits()`: the module's
  `ModuleLimits`, or null with no `modules` entry) give a listener what a move gets from `Play`; both throw
  `ModuleError` on API 1.
  `ModuleHost::play()` runs a move (`Play`) in one transaction after checking that a
  round is open, the player's character is in play and the ruleset has a `modules` entry for the module (`module_off`
  without one). The ruleset's limits (`ModuleLimits`): the stake's resource, a cap (the lower of `max_stake` and
  `max_stake_share` of the balance; `stake_too_high`), `daily` moves a UTC day per character (`daily_limit`), a default
  turn cost and `allow` (resources, meters, `pool.<key>`; `module_not_allowed`). A move's `settle()` may not take the
  balance below nothing (`not_enough`); a round pool pays in or out in the move's transaction and never below empty
  (`pool_short`). Whatever fails rolls the whole move back. The Orders family's host (`Orders\OrdersModuleHost`) plays nothing:
  a side acts only by writing its own sealed orders, so its `play()` and `forEmpire()` both refuse with `module_off`. The Saga family returns `Core\ClosedModuleHost` itself, which
  refuses the same way until the family has calls a module may make for a character.
- A module changes a character from a hook through `Core\EmpireChange`, which is bound to the module so the
  ruleset's `modules.<name>.allow` for it applies. `empire.turn_ended` (the empire family) is fired from
  `TurnService::apply()`, so for every tick (`turn`, `economy`, `day`, `nightly`), and carries `change`, an
  `EmpireChangeSet` (`by(module)`); the module's context gives its part (`ModuleContext::change($event)`, a
  `ModuleError` on API 1). The engine applies all of it after the last listener, in the empire's transaction, in the
  order asked. `ModuleHost::forEmpire($empireId, $change)` does the same for `round.daily`, one transaction for each
  empire, refusing `no_round`, `round_closed`, `no_empire`, `empire_out` and `module_off`, and not callable inside
  another change. Resources never go below nothing and a meter stays in its range. A change `allow` does not list (a
  resource or meter key, `effect.<modifier>`, `notice`) is left out and logged once, never thrown. A listener that
  throws is logged and skipped, and loses what it had asked for.
- What a module keeps between moves is in `module_state` (module, owner key, round, name, JSON value, time), written
  only through `Play::keep()`; names starting with `_` are the engine's (the day's move count). It is deleted with its
  round (`RoundService::end()`, a ruleset switch) and with its module when the admin drops the module's data.
- The engine keeps no list of tested modules. A module installs when its own manifest is sound and fits: an `engine` range that takes this engine (required,
  checked by `EngineRange` as a ruleset's is), a module API this core offers (1 up to `Modules::API`), and `families` and
  `rulesets` that take this server's. What the module's folder holds
  is the module's business, so a changed or added file does not stop an install.
- Module migrations run on install and upgrade, once each, recorded as `module/<name>/<file>`. Every statement is
  checked first: only `CREATE TABLE`, `ALTER TABLE` without `RENAME`, `DROP TABLE`, `CREATE INDEX`, `INSERT`,
  `UPDATE` and `DELETE` on one `mod_<name>_` table.
- Installed modules start off. Switched-on modules load on every request, API call and timed task, in name order; a
  module that no longer loads (files changed to another version, a hook point its game lacks, a missing method) is
  logged and left out.
- Removing a module deletes its record, settings and preferences. Its tables, and the state it kept through the host
  (`module_state`), are kept, or dropped together with its migration records.
- Settings and preferences are stored as JSON per module (and per player). Saving checks every field; nothing is
  stored while any is wrong. A stored value that no longer fits the manifest reads as the default.
- See [MODULES.md](MODULES.md).

## Installer

### Settings

- The server's settings are built in layers, each overriding the one before, one level deep per section: the defaults
  in `config/config.php`, then `config/local.php` (this server's own file, not in git), then environment variables
  (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `APP_DEBUG`, `REALMFORGE_RULESET`, `ADMIN_PASSWORD_HASH`,
  `CRON_KEY`, `ALLOW_HTTP_SESSIONS`).
- The database counts as configured when the local file or any `DB_*` variable gives database settings.
- Types are fixed after layering: the port is an integer, debug and plain-HTTP sessions are booleans, the ruleset,
  admin password hash and cron key are strings.
- The ruleset key may still be an old one. Until 0.7.0 the Empire demo (Hearthvale) had the key `demo`, so
  `Rulesets::canonical()` turns `demo` into `hearthvale` (the list is `Rulesets::LEGACY_KEYS`) wherever a key enters the
  engine: `Settings::serverRuleset()` and the stored `game.ruleset` setting, `Rulesets` itself (`load()`, `exists()`, `path()`,
  `name()`, `family()`), the `Migrator`'s constructor, `RulesetSwitch` and the Ruleset page's form, a
  module manifest's `rulesets` list, and the ruleset a backup names. A package may not take an old key; its folder is refused
  with a problem that says so. Core migration `0021_hearthvale_key.sql` moves the stored values (the `game.ruleset` setting
  and every round's `ruleset`).
- `REALMFORGE_LOCAL_CONFIG` names a different local file (the tests use it).
- The local file is written as PHP returning an array, with a header saying when it was written, that it holds the
  database password and that environment variables win, and how to change the admin password. Saving merges the new
  values into what is there (one level deep per section), writes a temporary file, makes it readable by owner and group
  only and renames it into place, so the file is never half-written. When the folder or file can't be written, saving
  reports the error and hands back the text, so the admin can create the file by hand.

### Migrations

- SQL files live in `database/migrations/<folder>/`, and a ruleset's own in `rulesets/<key>/migrations/`. A ruleset's
  migrations are `core/`, then `shared/` (the shared features' tables, for every family), then its family's folder
  (`empire/`, `orders/` or `saga/`), then its own folder (each folder once), each folder in file-name order. A migration's name is `folder/file` without
  `.sql`.
- Applied migrations are recorded (name, checksum, time) in `schema_migrations`, created when first needed. The
  checksum is a SHA-1 of the file with Windows line endings made Unix, so checkouts on either agree; an applied file
  whose checksum changed is shown as changed.
- Status lists each migration: applied or not, when, changed or not, and its description (the first non-empty
  comment line at the top of the file, cut to 160 characters).
- Applying takes a database-wide named lock (waiting up to 30 seconds; otherwise "another run is in progress"), then
  applies every pending migration in order and stops at the first failure, reporting which applied and the error.
- A file is split into statements at semicolons that end a line; whole-line `--` comments are dropped. (Our own files
  have no stored procedures or delimiters.)
- The ruleset and family names must be valid ruleset keys.
- "Installed" means the database has any table at all.
- `hasPending()` is the cheap check made on every request: one query for the applied names compared with the files.
  While it is true (code newer than the database), `App` does not start the game or the scheduler: the admin sign-in,
  dashboard and apply-migrations work; other pages answer 503 "being updated" with `Retry-After: 300`, the API 503
  `{"error":"updating"}`, and `/webcron.php` 503.

### Web installer

- Served from its own folder, `public/setup/`, so it can be deleted. It sends no-store, no-sniff, no-framing and
  no-referrer headers.
- States:
  - **form** when the database is not configured, or configured but empty. A connection error from the local file is
    shown on the form.
  - **installed** when the database has tables: it refuses to install (409 for a post) and tries to delete its folder.
  - **error** (503) when environment variables name a database that can't be reached: the form can't fix that.
- Posting the form (with a valid CSRF token, else 400):
  1. Database settings come from the form, or from the environment when any `DB_*` variable is set (the form hides
     its fields then). Host, name and user are required; the port is 1-65535; the name is letters, digits, `_`, `$`
     and `-` (up to 64). A blank password keeps the one already saved.
  2. The ruleset must exist; the admin password must be within the configured length limits and typed twice the
     same.
  3. The server must be reachable and a supported version, and the database must be empty.
  4. When `config/local.php` can't be written, nothing is installed: the page shows the file's contents to create by
     hand.
  5. Otherwise it applies the migrations, saves the ruleset, admin password hash, a new random cron key and (unless
     from the environment) the database settings, signs the admin in and deletes its own folder.
- Errors show the form again with what was typed (422, or 500 when a migration failed). Driver noise (`SQLSTATE[...]`
  prefixes, line breaks) is removed from messages.
- Deleting the folder only ever touches a folder named `setup` that holds `index.php`. `REALMFORGE_SETUP_KEEP` keeps
  it (development checkouts and tests). The outcome is removed, kept or failed; on failure the page asks the admin to
  delete it.

### Command-line tools

- `scripts/migrate.php` applies pending migrations, or lists them with `--status`.
- `scripts/set_admin_password.php` asks for the new password twice without echoing it, checks the length, saves its
  hash and warns when `ADMIN_PASSWORD_HASH` overrides the file.
- Both refuse to run outside the command line.
