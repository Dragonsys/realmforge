<?php
/**
 * A restore in progress. @var array<string,mixed> $job the job's state @var array{label:string, percent:int, step:int, steps:int} $progress
 * @var bool $failed it stopped on an error @var bool $afterSwap the live data has been replaced already
 * @var \RealmForge\Core\Csrf $csrf
 */
if (($flash ?? null) !== null): ?>
    <p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p>
<?php endif; ?>
<h1>Restoring a backup</h1>
<section class="card">
    <p>Step <?= e($progress['step']) ?> of <?= e($progress['steps']) ?>: <?= e($progress['label']) ?>.</p>
    <p><progress max="100" value="<?= e($progress['percent']) ?>"><?= e($progress['percent']) ?>%</progress> <?= e($progress['percent']) ?>%</p>
    <?php if ($job['pre_backup'] !== null): ?>
        <p>The backup of the live data, taken first: <code><?= e($job['pre_backup']) ?></code></p>
    <?php endif; ?>
    <?php if (!$failed): ?>
        <p class="muted">This page reloads itself and does the work. Keep it open, or let the cron job call <code>/webcron.php</code>.
            The site shows "being updated" to visitors until it is done.</p>
    <?php else: ?>
        <p class="notice error" role="alert">The restore stopped: <?= e($job['error'] ?? 'unknown error') ?></p>
        <?php if (!$afterSwap): ?>
            <p>The live data has not been changed. You can try the step again, or cancel and open the site.</p>
        <?php else: ?>
            <p>The live data has been replaced by the backup, and the site stays in maintenance until this is done.
                <?php if ($job['pre_backup'] !== null): ?>If it cannot be finished, the backup taken before is
                <code><?= e($job['pre_backup']) ?></code>: after it is repaired, restore that one.<?php endif; ?></p>
        <?php endif; ?>
        <form method="post" action="/admin/restore/retry" class="inline">
            <?= $csrf->field() ?>
            <button type="submit">Try again</button>
        </form>
        <?php if (!$afterSwap): ?>
            <form method="post" action="/admin/restore/cancel" class="inline">
                <?= $csrf->field() ?>
                <button type="submit" class="secondary">Cancel the restore</button>
            </form>
        <?php elseif (in_array($job['phase'], ['migrate', 'finish'], true)): ?>
            <form method="post" action="/admin/restore/leave" class="inline">
                <?= $csrf->field() ?>
                <button type="submit" class="secondary">Open the site without the missing migrations</button>
            </form>
            <p class="muted">The migrations then wait on the admin dashboard, and the site shows "being updated" until you apply them.</p>
        <?php endif; ?>
    <?php endif; ?>
</section>
