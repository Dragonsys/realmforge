<?php
/**
 * @var ?array $round the running round, or null @var list<array{key:string, title:string, note:?string, rows:list<array>}> $sections
 * @var \RealmForge\Core\Lang $lang @var \RealmForge\Core\Images $img
 */
?>
<?= $img->tag('banner', null, 'banner') ?>
<h1><?= e($lang->t('round.page_title')) ?></h1>
<?php $computerNote = isset($computerNote) ? $computerNote() : null; ?>
<?php if ($computerNote !== null): ?><p class="muted computer-note"><?= e($computerNote) ?></p><?php endif; ?>
<?php if ($round === null): ?>
    <p class="muted"><?= e($lang->t('round.none')) ?> <a href="/hall-of-fame"><?= e($lang->t('round.past_link')) ?></a></p>
<?php elseif ($sections === []): ?>
    <p class="muted"><?= e($lang->t('round.empty')) ?></p>
<?php else: ?>
    <?php foreach ($sections as $section): ?>
        <?php $ui->open('round.' . $section['key'], 'card', 'round-' . $section['key']); ?>
            <h2><?= e($section['title']) ?></h2>
            <?php if ($section['note'] !== null): ?><p class="muted"><?= e($section['note']) ?></p><?php endif; ?>
            <dl class="facts">
            <?php foreach ($section['rows'] as $row): ?>
                <dt><?= e($row['label']) ?></dt><dd><?= e($row['value']) ?></dd>
            <?php endforeach; ?>
            </dl>
        <?php $ui->close(); ?>
    <?php endforeach; ?>
<?php endif; ?>
<?= $ui->place('round') ?>
