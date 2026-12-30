<?php
/**
 * @var ?array $flash @var string $version @var array $migrations @var array $tasks @var ?int $cronAge
 * @var array $log @var string $phpVersion @var array $ruleset @var array $config @var \RealmForge\Core\Csrf $csrf
 * @var bool $playable @var ?array $round @var ?int $plannedEnd @var array $past
 * @var array<string,?array<string,mixed>> $families family key => the config of the game a switch to it starts with (`test` marks a test ruleset), or null
 * @var list<array{key:string, name:string, description:string}> $modifiers the round modifiers to pick from
 * @var list<array{key:string, name:string, description:string}> $roundModifiers the running round's
 * @var list<array{key:string, name:string, description:string, kind:string, measure:string, target:?int}> $goals the goals to pick from
 * @var list<array{key:string, name:string, description:string, days:?int, modifiers:list<string>, goal:?string, tournament:bool, signup_hours:int}> $seasons
 * @var ?array{key:string, name:string, description:string, kind:string, measure:string, target:?int} $roundGoal the running round's goal
 * @var ?array{key:string, name:string, description:string, tournament:bool, signup_hours:int} $roundSeason the running round's season
 * @var int $now @var string $suggestedName the name offered for a round started by hand @var ?string $nextName the name set for the next round
 */
$pending = array_filter($migrations, static fn(array $m): bool => !$m['applied']);
$changed = array_filter($migrations, static fn(array $m): bool => $m['changed']);
$adminCan ??= static fn(string $path): bool => true;
include __DIR__ . '/nav.php';
?>
<h1>Admin</h1>
<?php if (\RealmForge\Core\Rulesets::isDemo((string)$ruleset['key'])): ?>
    <p class="notice warn" role="status">This server runs <?= e($ruleset['name']) ?>, one of the engine's demos. A demo is for trying the
        engine, not for a production server: add a real ruleset and switch to it on the
        <?php if ($adminCan('/admin/ruleset')): ?><a href="/admin/ruleset">Ruleset page</a><?php else: ?>Ruleset page<?php endif; ?>.</p>
<?php endif; ?>

<section class="card">
    <h2>Server</h2>
    <dl class="facts">
        <dt>Game</dt><dd><?= e($ruleset['name']) ?> (ruleset <code><?= e($ruleset['key']) ?></code>)<?php if (\RealmForge\Core\Rulesets::isDemo((string)$ruleset['key'])): ?> <span class="tag">Demo</span><?php endif; ?></dd>
        <dt>Engine</dt><dd>RealmForge <?= e($version) ?></dd>
        <dt>PHP</dt><dd><?= e($phpVersion) ?></dd>
        <dt>Database</dt><dd><?= e($dbVersion) ?><?php if ($dbUnsupported !== null): ?>
            <span class="notice error"><?= e($dbUnsupported) ?></span><?php endif; ?></dd>
        <dt>Cron</dt><dd><?= $cronAge === null ? 'has never called /webcron.php or bin/scheduler.php' : 'last ran ' . e(round($cronAge / 60, 1)) . ' minutes ago' ?>;
            page loads <?= ($config['scheduler']['run_on_page_load'] ?? true) ? 'also run due tasks' : 'do not run tasks' ?></dd>
    </dl>
</section>

<?php
$runningFamily = (string)($ruleset['family'] ?? \RealmForge\Core\Rulesets::DEFAULT_FAMILY);
$familyName = static fn(string $f): string => isset($lang) && $lang->has("family.$f") ? $lang->t("family.$f") : $f;
// the families a switch could go to: every other one that has a game to start with
$targets = array_filter($families, static fn(?array $start, string|int $f): bool => (string)$f !== $runningFamily && $start !== null, ARRAY_FILTER_USE_BOTH);
?>
<section class="card" id="game-family">
    <h2>Game family</h2>
    <p>Every game belongs to a family, which decides how a round is played. The server runs one game at a time, and it
        runs a <strong><?= e($familyName($runningFamily)) ?></strong> game now. Pick another game of this family on the
        <?php if ($adminCan('/admin/ruleset')): ?><a href="/admin/ruleset">Ruleset page</a><?php else: ?>Ruleset page<?php endif; ?>.</p>
    <ul>
        <?php foreach ($families as $family => $start): ?>
            <li><strong><?= e($familyName((string)$family)) ?></strong><?= (string)$family === $runningFamily ? ' (running)' : '' ?><?php
                if (isset($lang) && $lang->has("family.$family.about")): ?>: <?= e($lang->t("family.$family.about")) ?><?php endif; ?>
                <?php if ((string)$family === $runningFamily): ?>
                <?php elseif ($start === null): ?>
                    <span class="muted">It has no game to start with yet, so the server cannot switch to it.</span>
                <?php elseif (!empty($start['test'])): ?>
                    <span class="muted">Switching starts <?= e($start['name']) ?>, a made-up test game, not a real one.</span>
                <?php elseif (\RealmForge\Core\Rulesets::isDemo((string)$start['key'])): ?>
                    <span class="muted">Switching starts <?= e($start['name']) ?>, the family's demo, which is not meant for a production server.</span>
                <?php else: ?>
                    <span class="muted">Switching starts <?= e($start['name']) ?>.</span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if (!empty($migrating)): ?>
        <p class="muted">The switch is back once the waiting migrations are applied.</p>
    <?php elseif (!$adminCan('/admin/ruleset')): ?>
        <p class="muted">An administrator can switch the server to another family.</p>
    <?php elseif ($targets === []): ?>
        <p>There is no other family to switch to.</p>
    <?php elseif ($round !== null): ?>
        <p>A round is running. End it first, so its results and Hall of Fame are kept; then you can switch to another family.</p>
    <?php else: ?>
        <form method="post" action="/admin/ruleset">
            <?= $csrf->field() ?>
            <input type="hidden" name="from" value="dashboard">
            <label for="family-switch">Switch to the family</label>
            <select id="family-switch" name="family" required>
                <option value="">Choose a family</option>
                <?php foreach ($targets as $family => $start): ?>
                    <option value="<?= e($family) ?>"><?= e($familyName((string)$family)) ?> (starts with <?= e($start['name']) ?><?= !empty($start['test']) ? ', a made-up test game' : (\RealmForge\Core\Rulesets::isDemo((string)$start['key']) ? ', a demo' : '') ?>)</option>
                <?php endforeach; ?>
            </select>
            <p class="muted">Switching recreates the game world: accounts, messages, settings, announcements, API tokens and every
                past round's results are kept, while the empires, alliances, markets and news that are left go. Make
                <a href="/admin/backups">a backup</a> first. Add-ons that do not support the new game are switched off.</p>
            <label class="choice"><input type="checkbox" name="confirm" value="1" required> I understand that the game
                world is recreated and the deleted data cannot be recovered except from a backup</label>
            <button type="submit">Switch family</button>
        </form>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Round</h2>
    <?php if ($pending !== []): ?>
        <p>The round and the game's pages come back once the waiting migrations (below) are applied.</p>
    <?php elseif (!$playable): ?>
        <p>The <code><?= e($ruleset['key']) ?></code> ruleset is not a whole game yet, so no round can start.</p>
    <?php elseif ($round !== null): ?>
        <?php if ($round['starts_at'] > $now): ?>
            <p><strong><?= e((string)$round['name']) ?></strong> is open for sign-up and starts <?= e(gmdate('Y-m-d H:i', $round['starts_at'])) ?> UTC. It
                ends <?= e(gmdate('Y-m-d H:i', $round['ends_at'])) ?> UTC.</p>
        <?php else: ?>
            <p><strong><?= e((string)$round['name']) ?></strong> started <?= e(gmdate('Y-m-d H:i', $round['starts_at'])) ?> UTC and ends
                <?= e(gmdate('Y-m-d H:i', $round['ends_at'])) ?> UTC. It ends on its own then.</p>
        <?php endif; ?>
        <?php if ($roundSeason !== null): ?>
            <p>Season: <strong><?= e($roundSeason['name']) ?></strong><?= $roundSeason['tournament'] ? ' (a tournament: nobody joins after the start, nobody starts again, everyone starts equal)' : '' ?>.</p>
        <?php endif; ?>
        <?php if ($roundGoal !== null): ?>
            <p>Goal: <strong><?= e($roundGoal['name']) ?></strong><?= $roundGoal['kind'] === 'first_to'
                ? ': the first empire to reach ' . e(number_format((int)$roundGoal['target'])) . ' wins the round at once'
                : ': the standings are ranked by it at the end' ?>.</p>
        <?php endif; ?>
        <?php if ($roundModifiers !== []): ?>
            <p>Round modifiers, fixed until it ends:</p>
            <ul>
                <?php foreach ($roundModifiers as $m): ?>
                    <li><strong><?= e($m['name']) ?></strong><?= $m['description'] === '' ? '' : ': ' . e($m['description']) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($adminCan('/admin/rounds/1/rename')): ?>
        <form method="post" action="/admin/rounds/<?= e($round['round_id']) ?>/rename" class="row">
            <?= $csrf->field() ?>
            <label for="round-rename">Rename this round</label>
            <input id="round-rename" name="name" type="text" required maxlength="64" value="<?= e($round['name']) ?>">
            <button type="submit" class="secondary">Rename</button>
        </form>
        <?php endif; ?>
        <?php if ($adminCan('/admin/rounds/1/end')): ?>
        <form method="post" action="/admin/rounds/<?= e($round['round_id']) ?>/end" class="row">
            <?= $csrf->field() ?>
            <label class="choice"><input type="checkbox" name="confirm" value="1" required> I want to end it now</label>
            <button type="submit" class="secondary">End the round now</button>
        </form>
        <?php endif; ?>
        <p class="muted"><?= isset($lang) && $lang->has("family.$runningFamily.round_clears") ? e($lang->t("family.$runningFamily.round_clears"))
            : 'Ending a round keeps its final standings and Hall of Fame, and clears every empire, alliance and market for the next round.' ?></p>
    <?php else: ?>
        <p>No round is running. Players can sign up, but they found their <?= e(isset($lang) ? $lang->thing($runningFamily, true) : 'empires') ?> once a round starts.</p>
        <?php if ($adminCan('/admin/rounds')): ?>
        <form method="post" action="/admin/rounds">
            <?= $csrf->field() ?>
            <label for="round-name">Round name</label>
            <input id="round-name" name="name" type="text" required maxlength="64" value="<?= e($suggestedName) ?>">
            <p class="muted">The next name from the round name settings<?= $nextName !== null ? ' (the name set for the next round)' : '' ?>; type another to use it instead.</p>
            <?php if ($plannedEnd !== null): ?>
                <p>This game's rounds end on a set day of the month. A round started now ends
                    <strong><?= e(gmdate('Y-m-d', $plannedEnd - 1)) ?></strong> (at <?= e(gmdate('Y-m-d H:i', $plannedEnd)) ?> UTC).</p>
            <?php else: ?>
                <label for="round-days">Length in days</label>
                <input id="round-days" name="days" type="number" required min="1" max="365" value="42">
            <?php endif; ?>
            <?php if ($seasons !== []): ?>
                <label for="round-season">Season (optional)</label>
                <select id="round-season" name="season">
                    <option value="">No season: the length, modifiers and goal below</option>
                    <?php foreach ($seasons as $sn): ?>
                        <option value="<?= e($sn['key']) ?>"><?= e($sn['name']) ?><?= $sn['days'] === null ? '' : ', ' . e($sn['days']) . ' days' ?><?= $sn['tournament'] ? ', tournament (sign-up ' . e($sn['signup_hours']) . ' h)' : '' ?><?= $sn['modifiers'] === [] ? '' : ', ' . e(implode(' + ', $sn['modifiers'])) ?><?= $sn['goal'] === null ? '' : ', goal: ' . e($sn['goal']) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="muted">A season sets the round's length, modifiers and goal itself, and labels the round. A tournament opens its sign-up
                    first: empires are founded then, and nothing runs until the round starts.</p>
            <?php endif; ?>
            <?php if ($goals !== []): ?>
                <label for="round-goal">Goal (optional, fixed until the round ends)</label>
                <select id="round-goal" name="goal">
                    <option value="">No goal: the highest score at the end wins</option>
                    <?php foreach ($goals as $g): ?>
                        <option value="<?= e($g['key']) ?>"><?= e($g['name']) ?><?= $g['description'] === '' ? '' : ': ' . e($g['description']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="round-goal-target">Target of a first-to goal</label>
                <input id="round-goal-target" name="goal_target" type="number" min="1" step="1">
            <?php endif; ?>
            <?php if ($modifiers !== []): ?>
                <fieldset>
                    <legend>Round modifiers (optional, fixed until the round ends)</legend>
                    <?php foreach ($modifiers as $m): ?>
                        <label class="choice" for="round-mod-<?= e($m['key']) ?>">
                            <input id="round-mod-<?= e($m['key']) ?>" type="checkbox" name="modifiers[]" value="<?= e($m['key']) ?>">
                            <?= e($m['name']) ?><?= $m['description'] === '' ? '' : ': ' . e($m['description']) ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            <?php endif; ?>
            <button type="submit">Start the round now</button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($pending === [] && $playable && $adminCan('/admin/rounds/next-name')): ?>
        <form method="post" action="/admin/rounds/next-name" class="row">
            <?= $csrf->field() ?>
            <label for="round-next-name">Name of the round that starts next<?= $round !== null ? ' (after this one)' : '' ?></label>
            <input id="round-next-name" name="name" type="text" maxlength="64" value="<?= e($nextName ?? '') ?>">
            <button type="submit" class="secondary">Save</button>
        </form>
        <p class="muted">The next round, started by hand or on its own, takes this name, and the field is then cleared. Leave it empty to take names from the
            lists in Settings, then the ruleset's own, then the pattern.</p>
    <?php endif; ?>
    <?php if ($past !== []): ?>
        <h3>Past rounds</h3>
        <ul>
            <?php foreach ($past as $p): ?>
                <li><a href="/hall-of-fame/<?= e($p['round_id']) ?>"><?= e((string)$p['name']) ?></a> (<?= e($p['ruleset_name']) ?>), ended
                    <?= e(gmdate('Y-m-d H:i', $p['ended_at'])) ?> UTC
                    <?php if ($adminCan('/admin/rounds/1/rename')): ?>
                    <form method="post" action="/admin/rounds/<?= e($p['round_id']) ?>/rename" class="row">
                        <?= $csrf->field() ?>
                        <label for="rename-<?= e($p['round_id']) ?>">Rename to</label>
                        <input id="rename-<?= e($p['round_id']) ?>" name="name" type="text" required maxlength="64" value="<?= e($p['name']) ?>">
                        <button type="submit" class="secondary">Rename</button>
                    </form>
                    <?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
        <p class="muted">The next round starts <?= !empty($config['rounds']['auto_start'])
            ? 'on its own ' . e($config['rounds']['pause_hours'] ?? 24) . ' hour(s) after the last one ended'
            : 'when you start it here (Settings can start rounds on their own)' ?>.</p>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Database</h2>
    <?php if ($pending === []): ?>
        <p>Up to date: <?= count($migrations) ?> migration(s) applied.</p>
    <?php else: ?>
        <p><?= count($pending) ?> migration(s) waiting. Back up the database first.</p>
        <p class="notice warn" role="status">Until they are applied, players and the API see "being updated" (503), and no
            scheduled task runs. Only the admin sign-in and this page work.</p>
        <?php if ($adminCan('/admin/migrate')): ?>
        <form method="post" action="/admin/migrate">
            <?= $csrf->field() ?>
            <button type="submit">Apply <?= count($pending) ?> migration(s)</button>
        </form>
        <?php else: ?>
        <p class="muted">An administrator applies them.</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($changed !== []): ?>
        <p class="notice error">Changed since they were applied: <?= e(implode(', ', array_column($changed, 'name'))) ?>.</p>
    <?php endif; ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Migration</th><th>What it does</th><th>Applied</th></tr></thead>
        <tbody>
        <?php foreach ($migrations as $m): ?>
            <tr>
                <td><code><?= e($m['name']) ?></code></td>
                <td><?= e($m['description']) ?></td>
                <td><?= $m['applied'] ? e($m['applied_at'] . ' UTC') : '<strong>waiting</strong>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</section>

<section class="card">
    <h2>Scheduler</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Task</th><th>Every</th><th>Last run (UTC)</th><th>Next</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($tasks as $name => $t): ?>
            <tr>
                <td><code><?= e($name) ?></code><?= $t['enabled'] ? '' : ' (off)' ?></td>
                <td><?= e($t['interval_minutes']) ?> min</td>
                <td><?= $t['last_run'] === null ? 'never' : e(gmdate('Y-m-d H:i:s', $t['last_run'])) ?></td>
                <td><?= $t['next_run_in'] === 0 ? 'due' : 'in ' . e(round($t['next_run_in'] / 60, 1)) . ' min' ?></td>
                <td>
                    <?php if ($adminCan('/admin/tasks/x/run')): ?>
                    <form method="post" action="/admin/tasks/<?= e(rawurlencode($name)) ?>/run" class="inline">
                        <?= $csrf->field() ?>
                        <button type="submit" class="small">Run now</button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($log !== []): ?>
        <h3>Recent runs</h3>
        <div class="table-wrap">
        <table>
            <thead><tr><th>When (UTC)</th><th>Task</th><th>Result</th><th>ms</th></tr></thead>
            <tbody>
            <?php foreach ($log as $row): ?>
                <tr class="<?= $row['status'] === 'error' ? 'bad' : '' ?>">
                    <td><?= e($row['run_time']) ?></td>
                    <td><code><?= e($row['task_name']) ?></code></td>
                    <td><?= e($row['status'] === 'error' ? 'failed: ' . $row['result'] : $row['result']) ?></td>
                    <td><?= e($row['duration_ms']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</section>
