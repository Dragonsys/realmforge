<?php /** @var array $past @var ?array $latest @var array $fame @var ?\RealmForge\Core\Lang $fameLang the latest round's own words @var ?string $endLine how the latest round ended @var \RealmForge\Core\Lang $lang */ ?>
<h1><?= e($lang->page('hall_of_fame')) ?></h1>
<?php if ($past === []): ?>
    <p class="muted">No round has ended yet. The best <?= e($lang->term('empires')) ?> of each round are remembered here.</p>
<?php else: ?>
    <?php $ui->open('hall_of_fame.latest'); ?>
        <h2><?= e((string)$latest['name']) ?> <span class="muted">(<?= e($past[0]['ruleset_name']) ?>)</span></h2>
        <p class="muted">Ended <?= e(gmdate('Y-m-d', $latest['ended_at'])) ?>.
            <a href="/hall-of-fame/<?= e($latest['round_id']) ?>">Final standings</a></p>
        <?php if ($endLine !== null): ?>
            <p class="round-end"><?= e($endLine) ?></p>
        <?php endif; ?>
        <?php include __DIR__ . '/partials/fame.php'; ?>
    <?php $ui->close(); ?>
    <?php $ui->open('hall_of_fame.past'); ?>
        <h2>Past rounds</h2>
        <div class="table-wrap">
        <table>
            <thead><tr><th><?= e($lang->page('round')) ?></th><th>Ruleset</th><th>Ran</th><th>Winner</th><th class="num"><?= e($lang->t('hall.past_score')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($past as $r): ?>
                <tr>
                    <td><a href="/hall-of-fame/<?= e($r['round_id']) ?>"><?= e((string)$r['name']) ?></a></td>
                    <td><?= e($r['ruleset_name']) ?></td>
                    <td><?= e(gmdate('Y-m-d', $r['starts_at'])) ?> to <?= e(gmdate('Y-m-d', $r['ended_at'])) ?></td>
                    <td><?= $r['shared'] !== [] ? e($lang->andList(array_column($r['shared'], 'name'))) . ' <span class="title-badge">' . e($lang->t('hall.shared')) . '</span>'
                        : ($r['winner'] === null ? '<span class="muted">nobody</span>' : e($r['winner']['name'])
                        . (isset($r['winner']['details']['note']) ? ' <span class="title-badge">' . e($lang->t((string)$r['winner']['details']['note'])) . '</span>' : '')
                        . ($r['winner']['player'] !== null ? ' <span class="muted">(' . e($r['winner']['player']) . ')</span>' : '')) ?></td>
                    <td class="num"><?= $r['shared'] !== [] ? e($lang->number($r['shared'][0]['score'])) : ($r['winner'] === null ? '' : e($lang->number($r['winner']['score']))) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('hall_of_fame') ?>
