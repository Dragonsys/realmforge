<?php
/**
 * The confirm page of a restore. @var string $source listed or upload @var string $id the backup's name, or the upload's id
 * @var array<string,mixed> $info BackupInspector::inspect() @var list<string> $problems why it cannot be restored
 * @var \RealmForge\Core\Csrf $csrf
 */
include __DIR__ . '/nav.php';
$size = static function (int $bytes): string {
    foreach (['bytes', 'KB', 'MB', 'GB'] as $i => $unit) {
        if ($bytes < 1024 ** ($i + 1) || $unit === 'GB') {
            return $i === 0 ? "$bytes bytes" : round($bytes / 1024 ** $i, 1) . " $unit";
        }
    }
    return "$bytes bytes";
};
$made = $info['created'] === null ? 'at an unknown time' : $info['created'] . ' UTC';
?>
<h1>Restore a backup</h1>
<section class="card">
    <h2><?= $source === 'listed' ? e($id) : 'The uploaded file' ?></h2>
    <div class="table-wrap">
    <table>
        <tbody>
        <tr><th scope="row">Made</th><td><?= e($made) ?></td></tr>
        <tr><th scope="row">Size</th><td><?= e($size((int)$info['size'])) ?> compressed, <?= e($size((int)$info['bytes'])) ?> as text</td></tr>
        <tr><th scope="row">Ruleset</th><td><?= $info['ruleset'] === null ? 'cannot be told' : e($info['ruleset']) ?>
            <?php if ($info['ruleset_from'] !== null && $info['ruleset_from'] !== 'header'): ?>
                <span class="muted">(worked out from the <?= e($info['ruleset_from']) ?> in the backup)</span>
            <?php endif; ?></td></tr>
        <tr><th scope="row">Engine version</th><td><?= $info['engine'] === null ? '<span class="muted">not recorded (a backup from before backups noted it)</span>' : e($info['engine']) ?>
            <span class="muted">(this server: <?= e(\RealmForge\Version::VERSION) ?>)</span></td></tr>
        <tr><th scope="row">Contents</th><td><?= e(number_format(count($info['tables']))) ?> tables, <?= e(number_format((int)$info['total_rows'])) ?> rows</td></tr>
        <tr><th scope="row">Migrations</th><td><?= e(count($info['migrations'])) ?> applied in the backup<?php if ($info['pending'] !== []): ?>;
            <?= e(count($info['pending'])) ?> newer one(s) will be applied after the restore<?php endif; ?></td></tr>
        </tbody>
    </table>
    </div>
</section>

<?php if ($problems !== []): ?>
    <section class="card">
        <h2>This backup cannot be restored</h2>
        <ul>
            <?php foreach ($problems as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?>
        </ul>
        <p>Nothing was changed.</p>
        <?php if ($source === 'upload'): ?>
            <form method="post" action="/admin/restore/upload/<?= e($id) ?>/discard">
                <?= $csrf->field() ?>
                <button type="submit" class="secondary">Delete the uploaded file</button>
            </form>
        <?php endif; ?>
    </section>
<?php else: ?>
    <section class="card">
        <h2>What a restore does</h2>
        <ul>
            <li><strong>All the live data is replaced by this backup.</strong> Everything that happened since <?= e($made) ?> is lost:
                players who signed up, turns and orders, messages, news, rounds and results, settings and module changes, API tokens and
                admin log entries. Only a backup can bring it back.</li>
            <li><strong>Everyone is signed out</strong>, players and admins alike, you too. After the restore the accounts are the ones in the
                backup, and everybody signs in again.</li>
            <li>The site shows "being updated" to visitors while it runs. This page does the work and reloads itself; keep it open (or let
                the cron job call <code>/webcron.php</code>), and a big backup takes a while.</li>
            <li>A <strong>fresh backup of the live data is taken first</strong>. If that fails, nothing is restored. Its name is shown
                afterwards: restore it to undo this.</li>
            <li>The live data is not touched until the very end: the backup is loaded into spare tables and then switched in at once. If
                a step fails before that, you can try again or cancel, and nothing has changed.</li>
            <?php if ($info['pending'] !== []): ?>
                <li>The backup is older than this version of the engine, so the newer migrations are applied after the data is in.</li>
            <?php endif; ?>
        </ul>
        <form method="post" action="/admin/restore/start">
            <?= $csrf->field() ?>
            <input type="hidden" name="source" value="<?= e($source) ?>">
            <input type="hidden" name="id" value="<?= e($id) ?>">
            <label class="choice"><input type="checkbox" name="understood" value="1" required> I understand the live data is replaced</label>
            <div class="field-grid">
                <div class="field span-all">
                    <label for="f-reason">Reason (1 to 255 characters, kept in the admin log)</label>
                    <input id="f-reason" name="reason" type="text" required maxlength="255">
                </div>
            </div>
            <button type="submit">Restore this backup</button>
            <a href="/admin/backups">Cancel</a>
        </form>
        <?php if ($source === 'upload'): ?>
            <form method="post" action="/admin/restore/upload/<?= e($id) ?>/discard">
                <?= $csrf->field() ?>
                <button type="submit" class="small secondary">Delete the uploaded file instead</button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>
