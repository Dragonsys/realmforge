<?php
/**
 * @var array{user_id:int, username:string, email:string, created_at:int, last_login:?int, banned:bool, ban_reason:?string,
 *     banned_at:?int, locked_until:?int, lock_reason:?string, locked_at:?int} $player
 * @var int $tokens @var ?array $game @var ?string $newPassword @var list<array<string,mixed>> $history @var int $page @var int $pages
 * @var string $noGame @var int $now @var int $maxLockDays @var \RealmForge\Core\Csrf $csrf
 */
include __DIR__ . '/nav.php';
$base = '/admin/players/' . $player['user_id'];
$when = static fn(?int $t): string => $t === null ? 'never' : gmdate('Y-m-d H:i', $t) . ' UTC';
// the family's field names are posted under `game`: amount[land][plains] becomes game[amount][land][plains]
$gameName = static fn(string $name): string => (string)preg_replace('/^([^\[]+)/', 'game[$1]', $name);
?>
<h1>Player: <?= e($player['username']) ?></h1>
<p><a href="/admin/players">Back to the players</a></p>

<?php if ($newPassword !== null): ?>
    <section class="card">
        <h2>New password</h2>
        <p class="notice warn" role="alert">This is the only time the password is shown. It is not kept anywhere in the clear: copy it
            now and pass it on to the player. Their sessions and API tokens have ended.</p>
        <p><code><?= e($newPassword) ?></code></p>
    </section>
<?php endif; ?>

<section class="card">
    <h2>Edit the player</h2>
    <p class="muted">Change what you need and save once, with one reason. Only what differs from what is shown is changed, and if any
        part is refused nothing is saved. Times are UTC.</p>
    <form method="post" action="<?= e($base) ?>" class="stack full">
        <?= $csrf->field() ?>

        <fieldset>
            <legend>Account</legend>
            <div class="field-grid facts-grid">
                <div><span class="muted">Email (personal information: not editable here)</span><br><?= e($player['email']) ?></div>
                <div><span class="muted">Joined</span><br><?= e($when($player['created_at'])) ?></div>
                <div><span class="muted">Last sign-in</span><br><?= e($when($player['last_login'])) ?></div>
                <div><span class="muted">API tokens</span><br><?= e($tokens) ?></div>
                <div class="span-all"><span class="muted">Standing</span><br>
                    <?php if ($player['banned']): ?>
                        <strong>Banned</strong><?= $player['banned_at'] !== null ? ' ' . e(gmdate('Y-m-d H:i', $player['banned_at'])) . ' UTC' : '' ?>:
                        <?= e($player['ban_reason'] ?? 'no reason given') ?>
                    <?php elseif ($player['locked_until'] !== null): ?>
                        <strong>Locked until <?= e(gmdate('Y-m-d H:i', $player['locked_until'])) ?> UTC</strong>:
                        <?= e($player['lock_reason'] ?? 'no reason given') ?>
                    <?php else: ?>
                        In good standing
                    <?php endif; ?>
                </div>
            </div>
            <div class="field-grid">
                <div class="field">
                    <label for="f-username">Player name</label>
                    <input id="f-username" name="username" type="text" maxlength="24" value="<?= e($player['username']) ?>">
                </div>
                <div class="field">
                    <label for="f-locked-until">Locked until (UTC, up to <?= e($maxLockDays) ?> days)</label>
                    <input id="f-locked-until" name="locked_until" type="datetime-local"
                        value="<?= $player['locked_until'] !== null ? e(gmdate('Y-m-d\TH:i', $player['locked_until'])) : '' ?>">
                </div>
                <label class="choice" for="f-banned">
                    <input type="hidden" name="banned" value="0">
                    <input id="f-banned" name="banned" type="checkbox" value="1"<?= $player['banned'] ? ' checked' : '' ?>> Banned
                </label>
                <?php if ($player['locked_until'] !== null): ?>
                    <label class="choice" for="f-unlock"><input id="f-unlock" name="unlock" type="checkbox" value="1"> Lift the lock</label>
                <?php endif; ?>
                <label class="choice" for="f-reset-password">
                    <input id="f-reset-password" name="reset_password" type="checkbox" value="1"> Reset the password
                </label>
                <label class="choice" for="f-sign-out">
                    <input id="f-sign-out" name="sign_out" type="checkbox" value="1"> Sign out everywhere
                </label>
            </div>
            <p class="muted">The name follows the sign-up rule and must be free. A ban or a lock shuts the player out at once, ends their
                sessions and stops their API tokens; untick Banned to lift a ban, and a lock opens by itself when it runs out. A new
                password is shown once after saving and also signs the player out; signing out everywhere revokes the API tokens too.</p>
        </fieldset>

        <?php if ($game !== null): ?>
            <?php
            // The family's fields in runs of the same group, each run laid out as one grid.
            $runs = [];
            foreach ($game['fields'] as $i => $f) {
                $g = (string)($f['group'] ?? '');
                if ($runs === [] || $runs[count($runs) - 1]['group'] !== $g) {
                    $runs[] = ['group' => $g, 'fields' => []];
                }
                $runs[count($runs) - 1]['fields'][$i] = $f;
            }
            ?>
            <fieldset>
                <legend><?= e($game['heading']) ?></legend>
                <div class="field-grid facts-grid">
                    <?php foreach ($game['facts'] as $label => $text): ?>
                        <div><span class="muted"><?= e($label) ?></span><br><?= e($text) ?></div>
                    <?php endforeach; ?>
                </div>
                <?php foreach ($runs as $run): ?>
                    <?php if ($run['group'] !== ''): ?>
                        <h3><?= e($run['group']) ?></h3>
                    <?php endif; ?>
                    <div class="field-grid">
                    <?php foreach ($run['fields'] as $i => $f): ?>
                        <?php if ($f['type'] === 'note'): ?>
                            <p class="muted span-all"><?= e($f['label']) ?></p>
                        <?php elseif ($f['type'] === 'checkbox'): ?>
                            <label class="choice" for="g<?= e($i) ?>">
                                <input id="g<?= e($i) ?>" name="<?= e($gameName($f['name'])) ?>" type="checkbox" value="1"<?= $f['value'] === '1' ? ' checked' : '' ?>>
                                <?= e($f['label']) ?><?= isset($f['note']) ? ' (' . e($f['note']) . ')' : '' ?>
                            </label>
                        <?php else: ?>
                            <div class="field">
                                <label for="g<?= e($i) ?>"><?= e($f['label']) ?></label>
                                <input id="g<?= e($i) ?>" name="<?= e($gameName($f['name'])) ?>" value="<?= e($f['value']) ?>"
                                    type="<?= $f['type'] === 'text' ? 'text' : 'number' ?>"
                                    <?php if ($f['type'] !== 'text'): ?> step="<?= $f['type'] === 'decimal' ? 'any' : '1' ?>"<?php endif; ?>
                                    <?= isset($f['min']) ? ' min="' . e($f['min']) . '"' : '' ?><?= isset($f['max']) ? ' max="' . e($f['max']) . '"' : '' ?>>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </fieldset>
        <?php else: ?>
            <p class="muted"><?= e($noGame) ?></p>
        <?php endif; ?>

        <div class="field-grid">
            <div class="field span-all">
                <label for="f-reason">Reason (1 to 255 characters, kept in the log with every change in this save)</label>
                <input id="f-reason" name="reason" type="text" required maxlength="255">
            </div>
        </div>
        <button type="submit">Save changes</button>
    </form>
</section>

<section class="card">
    <h2>History</h2>
    <?php if ($history === []): ?>
        <p class="muted">No admin has changed this player yet.</p>
    <?php else: ?>
    <div class="table-scroll">
    <table>
        <thead><tr><th>When (UTC)</th><th>What</th><th>Changes</th><th>Reason</th><th>From</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
            <tr>
                <td><?= e(gmdate('Y-m-d H:i', $h['created_at'])) ?></td>
                <td><?= e($h['label']) ?></td>
                <td><?php foreach ($h['lines'] as $line): ?><?= e($line) ?><br><?php endforeach; ?></td>
                <td><?= e($h['reason']) ?></td>
                <td><?= e($h['address']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    <?php if ($pages > 1): ?>
        <p>Page <?= e($page) ?> of <?= e($pages) ?>
            <?php if ($page > 1): ?><a href="<?= e($base) ?>?h=<?= e($page - 1) ?>">Newer</a><?php endif; ?>
            <?php if ($page < $pages): ?><a href="<?= e($base) ?>?h=<?= e($page + 1) ?>">Older</a><?php endif; ?></p>
    <?php endif; ?>
</section>
