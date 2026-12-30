<?php
/**
 * @var string $state form, done, manual, installed or error
 * @var ?string $error @var ?string $connectError @var array $old @var array $db @var bool $dbFromEnvironment
 * @var array $rulesets @var \RealmForge\Core\Csrf $csrf
 */
$val = static fn(string $field, mixed $default = ''): string => e($old[$field] ?? $default);
?>
<section class="card narrow">
<?php if ($state === 'installed'): ?>
    <h1>Already installed</h1>
    <p>This game is installed, so the installer will not run again.</p>
    <?php if (($removal ?? '') === 'failed'): ?>
        <p class="notice error">Please delete the <code>public/setup/</code> folder on the server.</p>
    <?php endif; ?>
    <p><a href="/admin">Go to the admin page</a></p>

<?php elseif ($state === 'error'): ?>
    <h1>Database unreachable</h1>
    <p>The environment variables name a database that cannot be reached:</p>
    <p class="notice error"><?= e($connectError ?? '') ?></p>
    <p>Fix the <code>DB_*</code> variables, then reload this page.</p>

<?php elseif ($state === 'manual'): ?>
    <h1>One more step</h1>
    <p>The web server cannot write <code><?= e($path) ?></code>. Create that file with the contents below, then submit
        the installer again. Keep the file private: it holds the database password.</p>
    <pre class="code"><?= e($contents) ?></pre>

<?php elseif ($state === 'done'): ?>
    <h1>Installed</h1>
    <p><strong><?= e($rulesetName) ?></strong> is installed (<?= count($applied) ?> migration(s) applied), and you are
        signed in as the admin.</p>
    <?php if (!$saved['ok']): ?>
        <p class="notice error">The settings could not be saved: <?= e($saved['error'] ?? '') ?> Create
            <code><?= e($path) ?></code> with the contents below.</p>
        <pre class="code"><?= e($saved['contents']) ?></pre>
    <?php endif; ?>
    <h2>Timed tasks</h2>
    <p>Have cron (or the Synology Task Scheduler) call this address every minute. The key is saved in
        <code>config/local.php</code>; keep it private.</p>
    <pre class="code">curl -fsS -o /dev/null -H "X-Cron-Key: <?= e($cronKey) ?>" https://YOUR-SITE/webcron.php</pre>
    <?php if ($removal === 'failed'): ?>
        <p class="notice error">The installer could not delete itself. Please delete the <code>public/setup/</code>
            folder on the server.</p>
    <?php endif; ?>
    <p><a class="button" href="/admin">Go to the admin page</a></p>

<?php else: ?>
    <h1>Install RealmForge</h1>
    <p>Create an empty database (utf8mb4) on MariaDB <?= e(\RealmForge\Core\Database::MIN_MARIADB) ?>+ or
        MySQL <?= e(\RealmForge\Core\Database::MIN_MYSQL) ?>+ and a user that owns it, then fill in this form.</p>
    <?php if ($error !== null): ?>
        <p class="notice error" role="alert"><?= e($error) ?></p>
    <?php elseif ($connectError !== null): ?>
        <p class="notice error">The saved database settings do not work: <?= e($connectError) ?></p>
    <?php endif; ?>
    <form method="post" action="/setup/" autocomplete="off">
        <?= $csrf->field() ?>
        <fieldset>
            <legend>Database</legend>
            <?php if ($dbFromEnvironment): ?>
                <p>Environment variables give the connection: <code><?= e($db['username']) ?>@<?= e($db['host']) ?>:<?= e($db['port']) ?>/<?= e($db['database']) ?></code>.</p>
            <?php else: ?>
                <label for="db_host">Host</label>
                <input id="db_host" name="db_host" value="<?= $val('db_host', $db['host']) ?>" required>
                <label for="db_port">Port</label>
                <input id="db_port" name="db_port" inputmode="numeric" value="<?= $val('db_port', $db['port']) ?>" required>
                <label for="db_name">Database name</label>
                <input id="db_name" name="db_name" value="<?= $val('db_name', $db['database']) ?>" required>
                <label for="db_user">User</label>
                <input id="db_user" name="db_user" value="<?= $val('db_user', $db['username']) ?>" required>
                <label for="db_pass">Password</label>
                <input id="db_pass" name="db_pass" type="password" autocomplete="new-password">
            <?php endif; ?>
        </fieldset>
        <fieldset>
            <legend>Game</legend>
            <p>A server runs one game. The admin panel can switch to another later, which recreates the game world.</p>
            <?php if ($rulesets === []): ?>
                <p class="notice error">There is no ruleset package to install: add one to <code>rulesets/</code>.</p>
            <?php endif; ?>
            <?php foreach ($rulesets as $key => $r): ?>
                <label class="choice">
                    <input type="radio" name="ruleset" value="<?= e($key) ?>" <?= ($old['ruleset'] ?? '') === $key ? 'checked' : '' ?> required>
                    <strong><?= e($r['name']) ?></strong><?php if (\RealmForge\Core\Rulesets::isDemo((string)$key)): ?> <span class="tag">Demo</span><?php endif; ?> <span class="muted"><?= e($r['tagline'] ?? '') ?></span>
                </label>
            <?php endforeach; ?>
            <?php if (array_filter(array_keys($rulesets), static fn(string|int $k): bool => \RealmForge\Core\Rulesets::isDemo((string)$k)) !== []): ?>
                <p class="muted small-note">A demo shows what the engine can do, and it is not meant for a production server. For a live game,
                    copy one of the add-on rulesets from <a href="https://github.com/Dragonsys/rf-modules">Dragonsys/rf-modules</a> into <code>rulesets/</code> and install that instead.</p>
            <?php endif; ?>
            <?php foreach ($rulesetProblems ?? [] as $key => $why): ?>
                <p class="muted small-note"><code><?= e($key) ?></code> cannot be installed: <?= e(implode('; ', $why)) ?>.</p>
            <?php endforeach; ?>
        </fieldset>
        <fieldset>
            <legend>Admin password</legend>
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="new-password" required minlength="8" maxlength="72">
            <label for="password_confirm">Again</label>
            <input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required minlength="8" maxlength="72">
        </fieldset>
        <button type="submit">Install</button>
    </form>
<?php endif; ?>
</section>
