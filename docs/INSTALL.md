# Installing Realmforge

- [Requirements](#requirements)
- [Install from the browser](#install-from-the-browser)
- [Web server setup](#web-server-setup)
- [Timed tasks](#timed-tasks)
- [Settings](#settings)
- [Upgrading](#upgrading)
- [Command-line tools](#command-line-tools)

## Requirements

- PHP 8.4 or newer with `pdo_mysql` and `mbstring`.
- MariaDB 10.11 or newer, or MySQL 8.4 or newer, with InnoDB and utf8mb4. The installer refuses older servers, and
  the admin page warns if a server falls behind. On a Synology NAS, check that the MariaDB package is 10.11 or newer
  (it listens on port 3307).

Only versions still maintained upstream are supported: PHP 8.4+, MariaDB 10.11+ and MySQL 8.4+ (MySQL 8.0 and
MariaDB 10.6 reached end of life in 2026). When a version reaches end of life, the next Realmforge release drops it.
- A web server that runs PHP and serves the `public/` folder.

## Install from the browser

1. Create an empty database and a user that may create tables in it:

   ```sql
   CREATE DATABASE realmforge CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'realmforge'@'localhost' IDENTIFIED BY 'choose-a-password';
   GRANT ALL ON realmforge.* TO 'realmforge'@'localhost';
   ```

2. Open the site. A server that is not installed sends every page to **`/setup/`**.
3. Fill in the database details, choose the game this server runs, and pick an admin password (8 to 72 characters).
   The choice of game is permanent for that database.
4. The installer checks the connection, refuses a database that already has tables, applies the migrations and
   saves the settings in `config/local.php`. It also creates a key for the timed tasks and shows it once.
5. It signs you in to **`/admin`** and deletes the `public/setup/` folder. If the web server may not delete it, the
   page says so: delete it by hand.

If the web server cannot write `config/local.php`, the installer shows the file's contents so you can create it
yourself and run the installer again.

## Web server setup

Point the document root at `public/`. Requests for anything that is not a real file go to `public/index.php`.

- **Apache:** `public/.htaccess` does the rewriting (needs `mod_rewrite` and `AllowOverride All`). Where the project
  folder itself must be the document root (Synology Web Station), the `.htaccess` at the top serves everything from
  `public/`, so `config/`, `src/` and the rest stay unreachable.
- **nginx:**

  ```nginx
  root /path/to/realmforge/public;
  location / { try_files $uri /index.php$is_args$args; }
  location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass unix:/run/php/php-fpm.sock; }
  ```

- **Development:** `php -S localhost:8000 -t public public/router.php`.

Behind Cloudflare or another proxy, set `security.client_ip_header` (see [Settings](#settings)) so the admin sign-in
limit counts real visitor addresses.

## Timed tasks

The game runs timed tasks (turn accrual, daily resets and housekeeping). Run them every minute in one of two ways:

- **Over HTTP**, for hosts where cron cannot easily run PHP (on Synology: Control Panel -> Task Scheduler ->
  User-defined script):

  ```bash
  curl -fsS -o /dev/null -H "X-Cron-Key: YOUR-KEY" https://your-site/webcron.php
  ```

  The key is `scheduler.cron_key` in `config/local.php`. The URL answers 404 until a key of 16 or more characters is
  set, and 403 for a wrong key. `?key=...` works too, but the header keeps the key out of access logs. `?list` shows
  the tasks and when each is next due.

- **From cron with a shell:** `* * * * * php /path/to/realmforge/bin/scheduler.php`

Until one of them runs, page loads run due tasks themselves. Once cron is set up, turn that off with
`'scheduler' => ['run_on_page_load' => false]` in `config/local.php`.

A task that fails is rolled back completely and tried again on the next run. Admin -> Scheduler shows each task's
last run and the latest results.

## Settings

`config/config.php` lists every setting with its default. Do not edit it on a server: put your changes in
`config/local.php` (written by the installer, never overwritten by upgrades). Environment variables override both:

| Variable | Setting |
|----------|---------|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | The database (when any is set, the installer does not ask for it) |
| `REALMFORGE_RULESET` | The game this server runs |
| `ADMIN_PASSWORD_HASH` | bcrypt hash of the admin password |
| `CRON_KEY` | Key for `/webcron.php` |
| `APP_DEBUG` | Show error details (never on a public server) |
| `ALLOW_HTTP_SESSIONS` | Sessions over plain HTTP (see below) |

### Sessions over plain HTTP

The session cookie is always marked Secure, so browsers send it only over HTTPS (and to `http://localhost`). A
server reached over plain HTTP at any other address, such as a test site on a home network, cannot keep anyone
signed in, and the installer's forms expire. For such a site only, set
`'security' => ['allow_http_sessions' => true]` in `config/local.php` (or `ALLOW_HTTP_SESSIONS=1`): the cookie then
drops the Secure flag on plain-HTTP requests, while HTTPS requests keep it. Never turn this on for a public server.

## Upgrading

1. Back up the database.
2. Replace the code, keeping `config/local.php`.
3. Sign in to **`/admin`** and apply the waiting migrations, or run `php scripts/migrate.php`.

## Command-line tools

| Command | Does |
|---------|------|
| `php bin/scheduler.php` | Runs the due timed tasks (`--list` shows them, `--run=<task>` runs one now) |
| `php scripts/migrate.php` | Applies waiting migrations (`--status` lists them all) |
| `php scripts/set_admin_password.php` | Sets a new admin password |
