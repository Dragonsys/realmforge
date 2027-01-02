# Installing RealmForge

- [Requirements](#requirements)
- [Install from the browser](#install-from-the-browser)
- [Web server setup](#web-server-setup)
- [Timed tasks](#timed-tasks)
- [Settings](#settings)
- [Computer players](#computer-players)
- [Admin roles](#admin-roles)
- [Backups](#backups)
- [JSON API](#json-api)
- [Rulesets](#rulesets)
- [Modules](#modules)
- [Upgrading](#upgrading)
- [Command-line tools](#command-line-tools)

## Requirements

- PHP 8.4 or newer with the `ctype`, `filter`, `mbstring`, `pdo_mysql`, `session` and `zlib` extensions. Every page says which are missing until
  they are enabled. On a Synology NAS, tick them in Web Station's PHP profile for the site.
- MariaDB 10.11 or newer, or MySQL 8.4 or newer, with InnoDB and utf8mb4. The installer refuses older servers, and
  the admin page warns if a server falls behind. On a Synology NAS, check that the MariaDB package is 10.11 or newer
  (it listens on port 3307).
- A web server that runs PHP and serves the `public/` folder.

Only versions still maintained upstream are supported: PHP 8.4+, MariaDB 10.11+ and MySQL 8.4+ (MySQL 8.0 and
MariaDB 10.6 reached end of life in 2026). When a version reaches end of life, the next RealmForge release drops it.

## Install from the browser

1. Create an empty database and a user that may create tables in it:

   ```sql
   CREATE DATABASE realmforge CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'realmforge'@'localhost' IDENTIFIED BY 'choose-a-password';
   GRANT ALL ON realmforge.* TO 'realmforge'@'localhost';
   ```

2. Open the site. A server that is not installed sends every page to **`/setup/`**.
3. Fill in the database details, choose the game this server runs, and pick an admin password (8 to 72 characters).
   The installer offers every ruleset package in `rulesets/` that can run on this engine, meaning its manifest
   is sound, its family is one the engine has and its engine range takes this version (a fresh copy has the
   `hearthvale`, `reedmere`, `brackenmoor` and `emberwake` rulesets, the demos of the Empire, Orders, Saga and Traders families). The admin
   panel can switch to another later. A demo is marked Demo wherever it is offered: it is there to try the engine, not to run a live game,
   so for a production server copy a real game from the add-on rulesets into `rulesets/` and install that.
4. The installer checks the connection, refuses a database that already has tables, applies the migrations and
   saves the settings in `config/local.php`. It also creates a key for the timed tasks and shows it once.
5. It signs you in to **`/admin`** and deletes the `public/setup/` folder. If the web server may not delete it, the
   page says so and you delete it by hand.

If the web server cannot write `config/local.php`, the installer shows the file's contents so you can create it
yourself and run the installer again.

After the install, look at the **Privacy** page in the admin menu. Until you write a Privacy Policy there, the game
shows the engine's default text at `/privacy` (linked from the footer and the sign-up form), which says what the engine
itself stores. If your server, a module or a ruleset keeps anything more, write your own text there, one for each
language the game offers. The **Navigation** page next to it hides and reorders the links of the top bar (and the
footer links modules add). The **Game list** page is where you opt in to the public game list, which is off until you
do ([GAME_LIST.md](GAME_LIST.md)).

## Web server setup

Point the document root at `public/`. Requests for anything that is not a real file go to `public/index.php`.

- **Apache:** `public/.htaccess` does the rewriting (needs `mod_rewrite` and `AllowOverride All`). Where the project
  folder itself must be the document root (Synology Web Station), the `.htaccess` at the top serves everything from
  `public/`, so `config/`, `src/` and the rest stay unreachable.
- **nginx:**

  ```nginx
  root /path/to/realmforge/public;
  index index.php;
  location / { try_files $uri /index.php$is_args$args; }
  location ~ \.php$ {
      try_files $uri /index.php$is_args$args;
      include fastcgi_params;
      fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
      fastcgi_pass unix:/run/php/php-fpm.sock;
  }
  ```

  `index index.php` serves the installer at `/setup/`, and the `try_files` in the PHP block sends `/webcron.php`,
  which is a route and not a file, to `index.php`.

- **Development:** `php -S localhost:8000 -t public public/router.php`.

The game list's file, `/.well-known/game-listing.json`, is a route like the others: the rewrite rules above send it to
`index.php`, because no such file exists. Do not add a rule that blocks paths starting with a dot, or that sends
`/.well-known/` somewhere else (some hosts' certificate tools do), or the list cannot read the game. The file answers
`404` until the admin turns the listing on (admin → **Game list**).

Behind Cloudflare or another proxy, set `'security' => ['client_ip_header' => 'HTTP_CF_CONNECTING_IP']` (the
`$_SERVER` key of the proxy's real-address header) in `config/local.php`, so the sign-in and sign-up limits count
real visitor addresses. Leave it empty without a proxy, since anyone can send that header.

## Timed tasks

The game runs timed tasks: turn accrual or the daily clock (in an Orders game, settling each turn at its fixed hour, and
in a Saga game, giving each character its new day), the daily and nightly runs, offers and events, battles, group
attacks, alliance elections, ops and housekeeping. Run them every minute in one of two ways:

- **Over HTTP**, for hosts where cron cannot easily run PHP (on Synology: Control Panel -> Task Scheduler ->
  User-defined script):

  ```bash
  curl -fsS -o /dev/null -H "X-Cron-Key: YOUR-KEY" https://your-site/webcron.php
  ```

  The key is `scheduler.cron_key` in `config/local.php`. The URL answers 404 until a key of 16 or more characters is
  set, and 403 for a wrong key. `?key=...` works too, but the header keeps the key out of access logs. `?list` shows
  the tasks and when each is next due.

- **From cron with a shell:** `* * * * * php /path/to/realmforge/bin/scheduler.php`

Unless it is turned off, page loads also run due tasks themselves, after the page has been sent (on PHP-FPM) so
visitors do not wait for them. Once cron is set up, turn that off: **Run due tasks during page loads** on the admin
panel's Settings page, or `'scheduler' => ['run_on_page_load' => false]` in `config/local.php` (see
[Settings](#settings) for which one wins).

The `computer_players` task runs every minute and tops the round up about every ten. It keeps the computer players the
admin asked for and plays their turns with the built-in strategy, waking each at its own second so their activity does
not cluster at the moments the task runs. It does nothing until a target is set. The optional language-model worker has
its own cron line ([The language model](#the-language-model-optional)).
An Orders game registers the same task, and a second one, `computer_orders`, that calls every computer that still has orders to write in the
last stretch before the orders lock (between five minutes and two hours, a twelfth of the turn), whatever its own hours say, so no computer's
side goes silent for a turn. A Saga game registers `saga_days`, which gives every character that is owed a new day its
budgets, healing and bank interest, one transaction for each character, and catches up a character that missed days
because the server was down. It is safe to run more often or twice at once. A Traders game registers `traders_reminders`, which sends the
inbox note to each captain who asked to be told when their ship's turns are full; turns themselves are paid when a ship is next seen, so the
game works, minus the reminders, even when the scheduler is not running.

A task that fails is rolled back completely and tried again on the next run. The **Scheduler** section of the admin
dashboard shows each task's last run and the latest results.

## Settings

`config/config.php` lists every setting with its default. Do not edit it on a server: put your changes in
`config/local.php` (written by the installer, never overwritten by upgrades). The admin panel's **Settings** page
changes the round (including the names, modifiers, goal and season of rounds that start on their own), message, turns
warning, report, target list, theme, scheduler, backup and API settings in the
database. Saving that page stores all of them, and from then on they override both files: change those settings there,
or use **Go back to the config files** to forget the stored values.
Environment variables override the files:

| Variable | Setting |
|----------|---------|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | The database (when any is set, the installer does not ask for it) |
| `REALMFORGE_RULESET` | The game this server runs; it wins over the admin panel's ruleset switch (`demo`, the old key of Hearthvale, still works) |
| `ADMIN_PASSWORD_HASH` | bcrypt hash of the admin password |
| `CRON_KEY` | Key for `/webcron.php` |
| `APP_DEBUG` | Show error details (never on a public server) |
| `ALLOW_HTTP_SESSIONS` | Sessions over plain HTTP (see below) |

The game's public address, for the game list, is worked out from each request. Behind a proxy or under a second name,
set `'app' => ['url' => 'https://example.org']` in `config/local.php` (an `https://` address with no path). Set it on a
game that is listed, because the game registers itself with the list under that address and sends nothing without it.
The game then makes one small outgoing request to the list when the admin turns the listing on or off or saves its
settings, and again when a round starts, ends or is renamed or the ruleset is switched (curl, or PHP's http streams
with `openssl`). A list that is down or slow never holds up or undoes the change.

### Sessions over plain HTTP

The session cookie is always marked Secure, so browsers send it only over HTTPS (and to `http://localhost`). A
server reached over plain HTTP at any other address, such as a test site on a home network, cannot keep anyone
signed in, and the installer's forms expire. For such a site only, set
`'security' => ['allow_http_sessions' => true]` in `config/local.php` (or `ALLOW_HTTP_SESSIONS=1`). The cookie then
drops the Secure flag on plain-HTTP requests, while HTTPS requests keep it. Never turn this on for a public server.

## Computer players

A small Empire or Orders game can have rivals the game plays itself (see [Computer players](CORE_SPEC.md#computer-players)).
A Saga game has none yet, and shows no Computer players page. Open **Computer players** in the admin menu
(`/admin/computer-players`):

- **Settings** (administrator): how many to keep in a round (0 is none), the mix of personalities (builder, raider,
  trader, turtle) and difficulties (easy, normal, hard), and whether human players may attack them and cast ops on
  them (off keeps them out of every target list). Other settings decide whether they join and leave during a round,
  whether the front page and the Round page say the game has computer players (on by default, and the line never names
  them), how many are woken per run, and the most moves in one session. A last group sets how much their days vary, so
  a player cannot read a pattern in when they play: the window can open up to so many hours earlier or later, run
  shorter or longer by up to a percentage, and hold more or fewer sessions, with days off and now and then an extra
  session outside the window. The defaults can also be set in the `computer` section of `config/local.php`, and what
  the admin stores overrides them.
- **List and buttons** (gamemaster): the list shows each player's empire, personality, difficulty, last and next wake,
  the day's plan and moves today. **Wake now** plays a session at once, **Remove** makes its empire give itself up (in an Orders game its
  side steps out of play, and its seat stays taken for the rest of the round), and **Add** founds one in the running round (in an Orders game it
  takes a free seat, or joins under a made-up name where sides are not seated). All of this needs the timed tasks (above) to be running.
- A computer account has a normal-looking name, an email ending in `.invalid` and a password nobody can use, so it
  cannot sign in, reset a password or use an API token. The admin's Players list marks them.
- A ruleset may tune how they play with a `computer` section, or supply its own strategy class
  ([RULESETS.md](RULESETS.md#computer-players); for an Orders ruleset [RULESETS.md](RULESETS.md#computer-players-orders)).

### The language model (optional)

By default computer players play with the engine's built-in strategy and nothing here is needed. A player can instead
be played by a language model through any OpenAI-compatible chat endpoint (an aggregator such as OpenRouter by
default). It is off until you do all of this:

1. **Start the worker.** The model is called only by `bin/computer_players.php`, never by a page load, the web cron or
   the scheduler. Add a cron line next to the scheduler's (every minute is right, and it takes a lock, so runs never
   overlap):

   ```
   * * * * * php /path/to/realmforge/bin/computer_players.php
   ```

   It needs PHP's curl extension and a shell. While it is running the page shows "running". If it has not run for 15
   minutes, the scheduler plays the model's players with the built-in strategy until it comes back.
2. **Give it a key and a model.** On the Computer players page, **Language model**, paste the API key, set the default
   model as the provider names it, and tick the master switch. There is no default model, and a player with no model of
   its own plays built-in with a warning on the page. The key is write-only: afterwards only its last four characters
   are shown, it is never written to a log, and **Clear the key** removes it. It is stored in the database **as it is,
   not encrypted, so it is included in database backups**, so keep backups private and **set a spending limit on the
   key at the provider** as well. Instead of typing it, you may put `'computer_llm_key' => '...'` in
   `config/local.php`, though a key typed on the page wins.
3. **Set the budgets** (US dollars; the defaults are 8 calls and $0.25 per session, $1 per player per day and $10 for
   the whole game per day) and, if the provider reports no cost, the price estimate per million tokens (high by
   default). The **most tokens in one answer** (3000 by default) counts a reasoning model's thinking too. Set it too
   low and such a model is cut off before it answers, which the calls view shows as "cut off", and the built-in
   strategy then plays that session. Through OpenRouter the model is also asked to reason briefly.
4. **Switch players on.** Each row has a **model** box and an optional model of its own, and only an administrator can
   change them. **Wake now** queues a model player for the worker. **calls** shows a player's latest calls (kept 30
   days).

A player falls back to the built-in strategy when the master switch is off, there is no key or model, a budget is
spent, three calls in a row failed or were cut off (it is tried again 30 minutes later) or the worker has gone quiet.
Players' messages are answered in character (at most 5 an hour, 280 characters) when **chat** is on. Without the model,
a computer player now and then sends a short stock line. Everything the model asks for is checked by the game like a
person's move, and text from players reaches it only cleaned and marked as data.

## Admin roles

The admin password you chose at install is the **server password**: it opens `/admin` as a full administrator, and it
stays the way in when nothing else works. A player can also hold an admin role, which only the server password can
give or take away, on that player's page (**Players**, then the player's name, the **Admin role** select):

- **Moderator:** the dashboard, the Players list and a player's account part (name, ban, lock, sign out everywhere), and
  announcements.
- **Gamemaster:** all of that, plus the password reset, a player's game fields, starting and ending rounds, the map,
  the **Turn** page of an Orders game (the open turn and its deadline), the computer players (list, add, wake,
  remove) and running a timed task.
- **Administrator:** everything else (settings, naming and renaming rounds, the computer players' settings, key and
  budgets, modules, ruleset and game family, navigation, privacy, game list, backups, migrations).

A player with a role signs in to the game as usual, then opens `/admin/login` (the game header shows an **Admin**
link) and types their own password again. Taking the role away, a ban, a lock or a password reset ends their admin
session at once. Every change an admin makes to a player is written to the admin log with the admin's name and a reason,
and shown in the player's history.

## Backups

The `backup` timed task writes a gzip SQL dump of the whole database to `storage/backups/` (or `backups.dir`) every
`backups.interval_hours` hours while `backups.enabled` is on. It works through a batch of rows (`backups.rows_per_run`)
each minute, so a big database never holds up a request. The admin panel's **Backups** page lists a backup once it is
finished, downloads it, and can start one now, and the newest `backups.keep` are kept. Keep `storage/` outside the web
root (it is, when the root is `public/`).

**Restoring from the admin panel.** The Backups page has a **Restore** link on each backup and a **Restore from a file**
upload. The file must be a `.sql.gz` that RealmForge made, up to `backups.restore_max_mb` (256 MB) and no more than
PHP's `upload_max_filesize` and `post_max_size` allow, so raise those first for a big file. It may expand to at most
`backups.restore_max_uncompressed_mb` (4096 MB) of SQL. The file is checked whole before anything changes: only
RealmForge's own format is taken, and a backup of another ruleset or from a newer version is refused. You confirm on the
next page, which says that all live data is replaced and everyone is signed out. A fresh backup of the live data is
taken first. While the restore runs, the site shows "being updated", and the work goes in steps
(`backups.restore_step_seconds` seconds each) driven by the progress page, which you keep open, or by the cron job
calling `/webcron.php` or `bin/scheduler.php`. An older backup gets the newer migrations afterwards.

To restore one by hand instead, which replaces every table:

```sh
gunzip < realmforge-20270115-080000.sql.gz | mysql -u realmforge -p realmforge
```

## JSON API

Players make personal tokens on their **API tokens** page and send them as `Authorization: Bearer rf_...`; see
[API.md](API.md). Each token may make `api.per_minute` calls a minute; `api.enabled` turns the API off. On Apache,
`public/.htaccess` passes the Authorization header on to PHP; on nginx with PHP-FPM it arrives as it is.

## Rulesets

A ruleset is the game the server runs; [RULESETS.md](RULESETS.md) explains them. The game rulesets are released in
[Dragonsys/rf-modules](https://github.com/Dragonsys/rf-modules). To add one, copy its package into `rulesets/`. The
admin panel's **Ruleset** page lists the games of the family the server runs and switches the server to one of them
between rounds. To run a game of another family (Empire, Orders, Saga or Traders), use the **Game family** card on the admin
dashboard, which starts that family's demo (or its own test game, when it has no package). Either way the game world is
recreated, while accounts, messages and past rounds' Hall of Fame stay (each past round still reads in the words of the
game it was played with), and modules that do not support the new ruleset are switched off. Make a backup first. A
package is accepted when its own manifest is sound, names a family the engine
has and says it runs on this engine, and the engine keeps no list of approved rulesets, so rulesets you write or get
elsewhere work the same way. Rulesets are trusted PHP, so install only rulesets you trust.

## Modules

Modules add features to the game; [MODULES.md](MODULES.md) lists what they can do. Copy a module's folder into
`modules/`, then install it and switch it on from the admin panel's **Modules** page. A module is accepted when its
own manifest names an `engine` range that takes this version and a module API the core offers, and its families and
rulesets take this server's. The engine keeps no list of approved modules. A module written before 0.7.0 needs an
`engine` line in its `module.json`, and before 1.0 a range takes only its own minor release: `"engine": "^0.7"` does not
take 0.8, so a module that runs on both says `"^0.7 || ^0.8"`. Modules are trusted PHP, so install only modules you trust.

## Upgrading

1. Back up the database (Admin, **Backups**, **Start a backup now**, then download it).
2. Replace the code, keeping `config/local.php` and any rulesets and modules you added to `rulesets/` and `modules/`.
3. Sign in to **`/admin`** and apply the waiting migrations, or run `php scripts/migrate.php`.

Until the migrations are applied, the game is closed: players see a "being updated" page (HTTP 503), the API answers
503 `updating`, `/webcron.php` answers 503 and no timed task runs, so nothing runs against the old tables. `/admin`
still works (sign-in, the dashboard and its **Apply** button; its other pages wait), so a code upgrade never locks
you out. Applying them opens the game again at once.

## Command-line tools

| Command | Does |
|---------|------|
| `php bin/scheduler.php` | Runs the due timed tasks (`--list` shows them, `--run=<task>` runs one now) |
| `php scripts/migrate.php` | Applies waiting migrations (`--status` lists them all) |
| `php scripts/set_admin_password.php` | Sets a new admin password |
