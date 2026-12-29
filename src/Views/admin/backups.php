<?php
/**
 * @var array $files @var ?array $running @var ?string $error @var bool $enabled @var array $settings @var int $uploadMb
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
?>
<h1>Backups</h1>
<section class="card">
    <p><?php if ($enabled): ?>A backup of the whole database is made every <?= e($settings['interval_hours'] ?? 24) ?>
        hour(s) in the background; the newest <?= e($settings['keep'] ?? 7) ?> are kept.
        <?php else: ?>Background backups are off (Settings).<?php endif; ?>
        Backups are written a batch at a time by the <code>backup</code> task and appear here once they are finished.</p>
    <?php if ($running !== null): ?>
        <p class="notice ok" role="status">A backup is being written: <?= e(number_format($running['rows_done'])) ?> rows so far,
            table <?= e(min(count($running['tables']), $running['table_index'] + 1)) ?> of <?= e(count($running['tables'])) ?>.</p>
    <?php else: ?>
        <form method="post" action="/admin/backups">
            <?= $csrf->field() ?>
            <button type="submit">Start a backup now</button>
        </form>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <p class="notice error">The last backup failed: <?= e($error) ?></p>
    <?php endif; ?>
</section>
<section class="card">
    <h2>Finished backups</h2>
    <?php if ($files === []): ?>
        <p class="muted">None yet.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>File</th><th>Made (UTC)</th><th class="num">Size</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($files as $f): ?>
            <tr>
                <td><a href="/admin/backups/<?= e(rawurlencode($f['name'])) ?>"><?= e($f['name']) ?></a></td>
                <td><?= e(gmdate('Y-m-d H:i:s', $f['created_at'])) ?></td>
                <td class="num"><?= e($size($f['size'])) ?></td>
                <td>
                    <a href="/admin/restore/file/<?= e(rawurlencode($f['name'])) ?>">Restore</a>
                    <form method="post" action="/admin/backups/<?= e(rawurlencode($f['name'])) ?>/delete" class="inline">
                        <?= $csrf->field() ?>
                        <button type="submit" class="small secondary">Delete</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="muted"><strong>Restore</strong> takes a fresh backup of the live data and then replaces it with the one you picked; you confirm first.
        By hand: <code>gunzip &lt; realmforge-....sql.gz | mysql your_database</code> (or <code>mariadb</code>), which replaces every table.</p>
    <?php endif; ?>
</section>
<section class="card">
    <h2>Restore from a file</h2>
    <p>Upload a <code>.sql.gz</code> backup that RealmForge made (up to <?= e($uploadMb) ?> MB, and no more than your PHP settings
        <code>upload_max_filesize</code> and <code>post_max_size</code> allow). The whole file is checked before anything changes: a file in any
        other format, of another ruleset or from a newer version is refused and deleted. You confirm on the next page.</p>
    <form method="post" action="/admin/restore/upload" enctype="multipart/form-data">
        <?= $csrf->field() ?>
        <label for="f-backup">Backup file</label>
        <input id="f-backup" name="backup" type="file" accept=".gz,.sql.gz" required>
        <button type="submit">Upload and check</button>
    </form>
</section>
