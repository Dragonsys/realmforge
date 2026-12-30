<?php /** @var ?array $round @var array $rows @var array $fallen the empires out of play, latest first @var string $sort @var list<string> $hideColumns @var array $titles @var \RealmForge\Core\Lang $lang */ ?>
<h1><?= e($lang->page('rankings')) ?></h1>
<?php if ($round === null): ?>
    <p class="muted">No round is running.</p>
<?php elseif ($rows === [] && $fallen === []): ?>
    <p class="muted">No <?= e($lang->term('empires')) ?> yet in <?= e($round['name']) ?>.</p>
<?php else: ?>
    <?php $ui->open('rankings.table'); ?>
        <h2><?= e($round['name']) ?></h2>
        <?php include __DIR__ . '/partials/ranking_table.php'; ?>
    <?php $ui->close(); ?>
    <?php if ($fallen !== []): ?>
    <?php $ui->open('rankings.fallen'); ?>
        <h2>Fallen</h2>
        <div class="table-wrap">
        <table>
            <thead><tr><th><?= e($lang->term('empire', true)) ?></th><th><?= e($lang->name('fallen.fate', 'ranking')) ?></th><th><?= e($lang->name('fallen.cause', 'ranking')) ?></th><th><?= e($lang->name('fallen.when', 'ranking')) ?></th><th class="num"><?= e($lang->name('score', 'ranking')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($fallen as $f): ?>
                <tr>
                    <td><?= e($f['name']) ?></td>
                    <td><?= e($lang->name((string)$f['status'], 'status')) ?></td>
                    <td><?= e($f['reason'] === null ? '' : $lang->name((string)$f['reason'], 'reason')) ?></td>
                    <td><?= $f['at'] === null ? '' : e(gmdate('j M H:i', (int)$f['at'])) ?></td>
                    <td class="num"><?= e($lang->number((int)$f['score'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php $ui->close(); ?>
    <?php endif; ?>
    <?php $sectionKey = 'rankings.titles'; include __DIR__ . '/partials/titles.php'; ?>
<?php endif; ?>
<?= $ui->place('rankings') ?>
