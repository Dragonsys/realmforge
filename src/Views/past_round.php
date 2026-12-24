<?php /** @var array $round @var array $fame @var array $results @var \RealmForge\Core\Lang $lang */
$pointed = array_filter($results, static fn(array $r): bool => isset($r['details']['title_points'])) !== [];
// a round played without alliances has no alliance tags: the column is left out
$allied = array_filter($results, static fn(array $r): bool => array_key_exists('alliance', $r['details'] ?? [])) !== []; ?>
<h1><?= e((string)$round['name']) ?></h1>
<p class="muted">Played with <?= e($round['ruleset_name']) ?>. Ran from <?= e(gmdate('Y-m-d', $round['starts_at'])) ?> to <?= e(gmdate('Y-m-d', $round['ended_at'])) ?>.
    <a href="/hall-of-fame">All rounds</a></p>
<?php $ui->open('past_round.fame'); ?>
    <h2><?= e($lang->page('hall_of_fame')) ?></h2>
    <?php include __DIR__ . '/partials/fame.php'; ?>
<?php $ui->close(); ?>
<?php $ui->open('past_round.standings'); ?>
    <h2>Final standings</h2>
    <?php if ($results === []): ?>
        <p class="muted">No <?= e($lang->term('empires')) ?> took part.</p>
    <?php else: ?>
    <table>
        <thead><tr><th>#</th><th><?= e($lang->term('empire', true)) ?></th><th>Player</th><?php if ($allied): ?><th><?= e($lang->term('alliance', true)) ?></th><?php endif; ?><th class="num"><?= e($lang->term('land', true)) ?></th><?php if ($pointed): ?><th class="num">Title points</th><?php endif; ?><th class="num">Score</th></tr></thead>
        <tbody>
        <?php foreach ($results as $r): ?>
            <tr>
                <td><?= e($r['rank']) ?></td>
                <td><?= e($r['name']) ?><?= isset($r['details']['note']) ? ' <span class="title-badge">' . e($lang->t((string)$r['details']['note'])) . '</span>' : '' ?></td>
                <td><?= e($r['player'] ?? '') ?></td>
                <?php if ($allied): ?><td><?= e($r['details']['alliance'] ?? '') ?></td><?php endif; ?>
                <td class="num"><?= isset($r['details']['land']) ? e($lang->number((int)$r['details']['land'])) : '' ?></td>
                <?php if ($pointed): ?><td class="num"><?= e($lang->number((int)($r['details']['title_points'] ?? 0))) ?></td><?php endif; ?>
                <td class="num"><?= e($lang->number($r['score'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
<?php $ui->close(); ?>
<?= $ui->place('past_round') ?>
