<?php /** @var ?array $round @var array $items @var \RealmForge\Core\Lang $lang */ ?>
<h1><?= e($lang->page('news')) ?></h1>
<?php if ($round === null): ?>
    <p class="muted">No round is running.</p>
<?php elseif ($items === []): ?>
    <p class="muted">Nothing has happened yet in <?= e($round['name']) ?>.</p>
<?php else: ?>
    <?php $ui->open('news.list'); ?>
        <ul class="news">
        <?php foreach ($items as $n): ?>
            <li><span class="muted"><?= e(gmdate('j M H:i', $n['created_at'])) ?></span> <?= e($lang->t('news.' . $n['event'], $n['params'])) ?></li>
        <?php endforeach; ?>
        </ul>
    <?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('news') ?>
