<?php
/** A restore finished. @var array<string,mixed> $result RestoreService::step()'s result */
?>
<h1>The backup is restored</h1>
<section class="card">
    <p>The live data is now the backup's: <?= e(number_format((int)($result['tables'] ?? 0))) ?> tables, <?= e(number_format((int)($result['rows'] ?? 0))) ?> rows.
        Everyone is signed out, you too.</p>
    <?php if (!empty($result['pre_backup'])): ?>
        <p>The data as it was before is in the backup <code><?= e($result['pre_backup']) ?></code>; restore it to undo this.</p>
    <?php endif; ?>
    <?php if (!empty($result['skipped_migrations'])): ?>
        <p class="notice warn" role="status">Migrations are waiting: sign in and apply them on the admin dashboard.</p>
    <?php elseif (($result['applied'] ?? []) !== []): ?>
        <p><?= e(count($result['applied'])) ?> newer migration(s) were applied to bring the data up to this version.</p>
    <?php endif; ?>
    <p><a href="/admin/login">Sign in to the admin panel</a></p>
</section>
