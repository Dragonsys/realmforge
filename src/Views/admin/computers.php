<?php
/**
 * The admin's Computer players page. @var list<array<string,mixed>> $rows the computer players, @var array<string,mixed> $settings
 * @var list<string> $personalities @var list<string> $difficulties @var bool $canSettings @var \RealmForge\Core\Csrf $csrf
 * @var array<string,mixed> $llm the language-model settings, @var array{set:bool, source:string, tail:string} $key, @var ?int $beat the worker's last heartbeat
 * @var bool $workerHealthy @var int $spentToday millionths of a dollar spent today @var int $noModel players on the model with no model to use
 */
include __DIR__ . '/nav.php';
$when = static fn(?int $t): string => $t === null ? 'never' : gmdate('Y-m-d H:i', $t) . ' UTC';
?>
<h1>Computer players</h1>
<section class="card">
    <p class="muted">Computer players are accounts the game plays itself, so a small game has rivals. They use the same actions a person has
        and nothing else, they play at hours of their own, and they show up in the rankings, news and Hall of Fame like anyone else.
        Their emails end in .invalid and their passwords cannot be used, so nobody can sign in as one.</p>
    <?php if ($rows === []): ?>
        <p>There are no computer players yet.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Player</th><th>In this round</th><th>Personality</th><th>Difficulty</th><th>Last woke (UTC)</th><th>Next wake (UTC)</th>
            <th>Plan (its own time)</th><th>Today</th><th>Language model</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><a href="/admin/players/<?= e($r['user_id']) ?>"><?= e($r['username']) ?></a><?= $r['manual'] ? ' <span class="muted">(added by hand)</span>' : '' ?></td>
                <td><?= $r['place'] === null ? '<span class="muted">no ' . e($word ?? $thing ?? 'empire') . '</span>' : e($r['place']['name'] . ' (' . $r['place']['status'] . ')') ?></td>
                <td><?= e($r['personality']) ?></td>
                <td><?= e($r['difficulty']) ?></td>
                <td><?= e($when($r['last_wake_at'])) ?></td>
                <td><?= e($when($r['next_wake_at'])) ?></td>
                <td><?= $r['plan'] === null ? '<span class="muted">none yet; it rolls one at its next wake</span>'
                    : e(\RealmForge\Core\ComputerSchedule::describe($r['plan'], $r['timezone'])) ?></td>
                <td><?= e($r['actions_today']) ?> moves, <?= e($r['wakes_today']) ?> session(s)<?= $r['refused_today'] > 0 ? ', ' . e($r['refused_today']) . ' refused' : '' ?></td>
                <td>
                    <?php
                    $why = ['off' => 'the language model is switched off for the game', 'no_key' => 'no API key is set',
                        'no_model' => 'no model is set', 'player_budget' => 'its daily budget is spent',
                        'global_budget' => 'the game\'s daily budget is spent', 'retry' => 'its last calls failed, so it tries again later'];
                    $modelName = $r['model'] ?? ($llm['model'] !== '' ? $llm['model'] . ' (the game\'s default)' : 'the game\'s default model, which is not set');
                    ?>
                    <?php if (!$r['llm']): ?>
                        Plays with the built-in strategy.
                    <?php elseif ($r['llm_blocked'] === null): ?>
                        Plays with the language model: <?= e($modelName) ?>.<?= $r['llm_queued'] ? ' A session is queued for the worker.' : '' ?>
                    <?php else: ?>
                        Set to the language model (<?= e($modelName) ?>), but plays with the built-in strategy for now:
                        <?= e($why[$r['llm_blocked']] ?? $r['llm_blocked']) ?>.
                    <?php endif; ?>
                    <br>Spent on the model today: <?= e(\RealmForge\Core\ComputerLlmLog::dollars($r['llm_spent'])) ?><?= $r['llm_failures'] > 0 ? ' (' . e($r['llm_failures']) . ' failed calls in a row)' : '' ?>
                    · <a href="/admin/computer-players/<?= e($r['user_id']) ?>/calls">See its model calls</a>
                    <?php if ($canSettings): ?>
                    <form method="post" action="/admin/computer-players/<?= e($r['user_id']) ?>/llm" class="row">
                        <?= $csrf->field() ?>
                        <label class="choice" for="p-llm-<?= e($r['user_id']) ?>"><input id="p-llm-<?= e($r['user_id']) ?>" name="llm" type="checkbox" value="1"<?= $r['llm'] ? ' checked' : '' ?>> Play with the language model</label>
                        <label for="p-model-<?= e($r['user_id']) ?>">Model</label>
                        <input id="p-model-<?= e($r['user_id']) ?>" name="model" type="text" maxlength="96" size="22" placeholder="blank: the game's default" value="<?= e($r['model'] ?? '') ?>">
                        <button type="submit" class="small secondary">Save</button>
                    </form>
                    <?php endif; ?>
                </td>
                <td>
                    <form method="post" action="/admin/computer-players/<?= e($r['user_id']) ?>/wake" class="row">
                        <?= $csrf->field() ?>
                        <button type="submit" class="small secondary">Wake now</button>
                    </form>
                    <form method="post" action="/admin/computer-players/<?= e($r['user_id']) ?>/remove" class="row">
                        <?= $csrf->field() ?>
                        <button type="submit" class="small">Remove</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="muted"><?= (($thing ?? 'empire') === 'empire') ? 'Removing one makes its empire abdicate, the way a person\'s may; the name stays in the standings and the history.' : 'Removing one takes its ' . e($word ?? $thing) . ' out of play, the way a long silence does; its units stay and its seat stays taken, and the name stays in the standings and the history.' ?>
        Wake now plays a session at once, whatever its hours.</p>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Add one</h2>
    <form method="post" action="/admin/computer-players/add" class="stack">
        <?= $csrf->field() ?>
        <div class="row">
            <label for="add-personality">Personality</label>
            <select id="add-personality" name="personality">
                <option value="random">Random, from the mix</option>
                <?php foreach ($personalities as $p): ?><option value="<?= e($p) ?>"><?= e(ucfirst($p)) ?></option><?php endforeach; ?>
            </select>
            <label for="add-difficulty">Difficulty</label>
            <select id="add-difficulty" name="difficulty">
                <option value="random">Random, from the mix</option>
                <?php foreach ($difficulties as $d): ?><option value="<?= e($d) ?>"><?= e(ucfirst($d)) ?></option><?php endforeach; ?>
            </select>
            <button type="submit">Add a computer player</button>
        </div>
        <p class="muted">It is founded in the running round at once and is not counted in the target below.</p>
    </form>
</section>

<?php if ($canSettings): ?>
<section class="card">
    <h2>Settings</h2>
    <form method="post" action="/admin/computer-players/settings" class="stack">
        <?= $csrf->field() ?>
        <div class="row">
            <label for="c-target">How many to keep in a round</label>
            <input id="c-target" name="target" type="number" min="0" max="500" value="<?= e($settings['target']) ?>">
        </div>
        <p class="muted">0 means none. The game founds this many when a round starts; with joining and leaving on it brings them in over the
            first hours instead, and replaces one that falls.</p>
        <fieldset>
            <legend>Mix of personalities (weights)</legend>
            <?php foreach ($personalities as $p): ?>
                <label for="c-mix-<?= e($p) ?>"><?= e(ucfirst($p)) ?></label>
                <input id="c-mix-<?= e($p) ?>" name="mix_<?= e($p) ?>" type="number" min="0" max="100" value="<?= e($settings['mix'][$p]) ?>">
            <?php endforeach; ?>
        </fieldset>
        <fieldset>
            <legend>Mix of difficulties (weights)</legend>
            <?php foreach ($difficulties as $d): ?>
                <label for="c-dif-<?= e($d) ?>"><?= e(ucfirst($d)) ?></label>
                <input id="c-dif-<?= e($d) ?>" name="difficulties_<?= e($d) ?>" type="number" min="0" max="100" value="<?= e($settings['difficulties'][$d]) ?>">
            <?php endforeach; ?>
        </fieldset>
        <label class="choice" for="c-attackable"><input id="c-attackable" name="attackable" type="checkbox" value="1"<?= $settings['attackable'] ? ' checked' : '' ?>>
            Human players may attack them and cast ops on them</label>
        <label class="choice" for="c-churn"><input id="c-churn" name="churn" type="checkbox" value="1"<?= $settings['churn'] ? ' checked' : '' ?>>
            They join and leave during a round (a fallen one is replaced)</label>
        <label class="choice" for="c-disclosure"><input id="c-disclosure" name="disclosure" type="checkbox" value="1"<?= $settings['disclosure'] ? ' checked' : '' ?>>
            Say on the front page and the Round page that the game has computer players</label>
        <div class="row">
            <label for="c-batch">Players woken per run (every minute)</label>
            <input id="c-batch" name="batch" type="number" min="1" max="50" value="<?= e($settings['batch']) ?>">
            <label for="c-max">Most moves in one session</label>
            <input id="c-max" name="max_actions" type="number" min="5" max="200" value="<?= e($settings['max_actions']) ?>">
        </div>
        <fieldset>
            <legend>No two days alike</legend>
            <div class="row">
                <label for="c-drift">Window opens up to (hours earlier or later)</label>
                <input id="c-drift" name="drift_hours" type="number" min="0" max="6" value="<?= e($settings['drift_hours']) ?>">
                <label for="c-length">Window runs shorter or longer by up to (%)</label>
                <input id="c-length" name="length_percent" type="number" min="0" max="80" value="<?= e($settings['length_percent']) ?>">
                <label for="c-sdrift">Sessions more or fewer by up to</label>
                <input id="c-sdrift" name="session_drift" type="number" min="0" max="4" value="<?= e($settings['session_drift']) ?>">
            </div>
            <div class="row">
                <label for="c-off">Days off (% of days)</label>
                <input id="c-off" name="day_off_percent" type="number" min="0" max="50" value="<?= e($settings['day_off_percent']) ?>">
                <label for="c-extra">Days with one extra session outside the window (% of days)</label>
                <input id="c-extra" name="extra_percent" type="number" min="0" max="100" value="<?= e($settings['extra_percent']) ?>">
            </div>
            <p class="muted">Each player keeps the hours it was given as its usual rhythm. Every day in its own time zone it rolls a fresh plan from
                them with the game's dice, so nobody can read its hours from the clock or the calendar. An extra session never falls in the dead
                of the night (1:00 to 5:00) unless the player's usual hours do.</p>
        </fieldset>
        <button type="submit">Save the settings</button>
    </form>
</section>
<?php else: ?>
    <p class="muted">The settings need the administrator role.</p>
<?php endif; ?>

<section class="card">
    <h2>Language model (optional)</h2>
    <p class="muted">A computer player can be played by a language model instead of the built-in strategy. It is off until you switch it on
        here, give it a key and a model, and switch it on for a player below. The model never runs during a page load: a worker started by
        cron (<code>php bin/computer_players.php</code>, see INSTALL.md) makes the calls. Every move it asks for still goes through the game's
        own actions, so it can do nothing a person could not. If the model is off, has no key or model, has spent a budget, fails three
        calls in a row or the worker stops, the player simply plays with the built-in strategy.</p>
    <p>
        Worker: <?= $workerHealthy ? '<strong>running</strong> (last seen ' . e(gmdate('H:i:s', (int)$beat)) . ' UTC)'
            : ($beat === null ? '<strong>never seen</strong>: add the cron line from INSTALL.md' : '<strong>not running</strong> (last seen ' . e(gmdate('Y-m-d H:i', $beat)) . ' UTC); its players play with the built-in strategy') ?>.
        Spent today (UTC): <?= e(\RealmForge\Core\ComputerLlmLog::dollars($spentToday)) ?> of <?= e(number_format($llm['global_day'], 2)) ?> allowed.
        API key: <?= $key['set']
            ? '<strong>set' . ($canSettings && $key['tail'] !== '' ? ', ending ••••' . e($key['tail']) : '') . '</strong>' . ($key['source'] === 'file' ? ' (from config/local.php)' : '')
            : '<strong>not set</strong>' ?>.
    </p>
    <?php if ($llm['enabled'] && $llm['model'] === '' && $noModel > 0): ?>
        <p class="error">There is no default model, and <?= e($noModel) ?> player(s) switched to the language model have none of their own: they play with the built-in strategy until you set one.</p>
    <?php endif; ?>
    <?php if ($canSettings): ?>
    <form method="post" action="/admin/computer-players/llm" class="stack" autocomplete="off">
        <?= $csrf->field() ?>
        <label class="choice" for="l-enabled"><input id="l-enabled" name="enabled" type="checkbox" value="1"<?= $llm['enabled'] ? ' checked' : '' ?>>
            The language model may play (the master switch: turn it off to stop every call at once)</label>
        <div class="row">
            <label for="l-url">Endpoint (an OpenAI-compatible address)</label>
            <input id="l-url" name="base_url" type="text" maxlength="200" size="40" value="<?= e($llm['base_url']) ?>">
            <label for="l-model">Default model</label>
            <input id="l-model" name="model" type="text" maxlength="96" size="30" placeholder="provider/model-name" value="<?= e($llm['model']) ?>">
        </div>
        <div class="row">
            <label for="l-key">API key</label>
            <input id="l-key" name="api_key" type="password" maxlength="300" size="40" autocomplete="new-password" placeholder="<?= $key['set'] ? 'leave empty to keep the key' : 'paste the key' ?>">
            <?php if ($key['source'] === 'admin'): ?>
                <label class="choice" for="l-clear"><input id="l-clear" name="clear_key" type="checkbox" value="1"> Clear the key</label>
            <?php endif; ?>
        </div>
        <p class="muted">The key is write-only: it is never shown again, only its last four characters, and it is never written to a log. It is stored in
            the database <strong>as it is (not encrypted) and is included in database backups</strong>, so keep backups private. Set a spending limit
            on the key at the provider as well. You can instead put <code>'computer_llm_key' =&gt; '...'</code> in config/local.php; a key typed here wins.</p>
        <label class="choice" for="l-chat"><input id="l-chat" name="chat" type="checkbox" value="1"<?= $llm['chat'] ? ' checked' : '' ?>>
            Computer players answer messages in character (a few minutes after, at most 5 an hour each)</label>
        <fieldset>
            <legend>Budgets (US dollars)</legend>
            <div class="row">
                <label for="l-steps">Most calls in one session</label>
                <input id="l-steps" name="steps" type="number" min="1" max="30" value="<?= e($llm['steps']) ?>">
                <label for="l-tokens">Most tokens in one answer</label>
                <input id="l-tokens" name="max_tokens" type="number" min="300" max="32000" value="<?= e($llm['max_tokens']) ?>">
                <label for="l-wake">Most spent in one session</label>
                <input id="l-wake" name="wake_cost" type="text" size="6" value="<?= e($llm['wake_cost']) ?>">
            </div>
            <div class="row">
                <label for="l-player">Most per player per day</label>
                <input id="l-player" name="player_day" type="text" size="6" value="<?= e($llm['player_day']) ?>">
                <label for="l-global">Most for the whole game per day</label>
                <input id="l-global" name="global_day" type="text" size="6" value="<?= e($llm['global_day']) ?>">
            </div>
            <div class="row">
                <label for="l-in">Price estimate, per million tokens in</label>
                <input id="l-in" name="price_in" type="text" size="6" value="<?= e($llm['price_in']) ?>">
                <label for="l-out">and out</label>
                <input id="l-out" name="price_out" type="text" size="6" value="<?= e($llm['price_out']) ?>">
            </div>
            <p class="muted">The answer limit counts a reasoning model's thinking too: too small and such a model is cut off before it answers (the calls
                view then shows "cut off" and the built-in strategy plays on). Through OpenRouter the model is also asked to reason briefly.</p>
            <p class="muted">The provider's own cost figure is used when it gives one; the price estimate (set it high to be safe) covers the rest.</p>
        </fieldset>
        <button type="submit">Save the language-model settings</button>
    </form>
    <?php else: ?>
        <p class="muted">The language-model settings, the key and the budgets need the administrator role.</p>
    <?php endif; ?>
</section>
