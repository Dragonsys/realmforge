<?php /** @var array $round @var array $fame @var array $results @var ?string $endLine how the round ended @var \RealmForge\Core\Lang $lang @var ?\RealmForge\Core\Lang $fameLang the words of the ruleset the round was played with */
$words = $fameLang ?? $lang;
// an Orders round has no land to show: the column is left out when no side has any
$landed = array_filter($results, static fn(array $r): bool => isset($r['details']['land'])) !== [];
$pointed = array_filter($results, static fn(array $r): bool => isset($r['details']['title_points'])) !== [];
// a round played without alliances has no alliance tags: the column is left out
$allied = array_filter($results, static fn(array $r): bool => array_key_exists('alliance', $r['details'] ?? [])) !== []; ?>
<h1><?= e((string)$round['name']) ?></h1>
<p class="muted">Played with <?= e($round['ruleset_name']) ?>. Ran from <?= e(gmdate('Y-m-d', $round['starts_at'])) ?> to <?= e(gmdate('Y-m-d', $round['ended_at'])) ?>.
    <a href="/hall-of-fame">All rounds</a></p>
<?php if ($endLine !== null): ?>
    <p class="round-end"><?= e($endLine) ?></p>
<?php endif; ?>
<?php $ui->open('past_round.fame'); ?>
    <h2><?= e($lang->page('hall_of_fame')) ?></h2>
    <?php include __DIR__ . '/partials/fame.php'; ?>
<?php $ui->close(); ?>
<?php $ui->open('past_round.standings'); ?>
    <h2>Final standings</h2>
    <?php if ($results === []): ?>
        <p class="muted">No <?= e($words->term('empires')) ?> took part.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>#</th><th><?= e($words->term('empire', true)) ?></th><th>Player</th><?php if ($allied): ?><th><?= e($words->term('alliance', true)) ?></th><?php endif; ?><?php if ($landed): ?><th class="num"><?= e($words->term('land', true)) ?></th><?php endif; ?><?php if ($pointed): ?><th class="num"><?= e($words->name('title_points', 'ranking')) ?></th><?php endif; ?><th class="num"><?= e($words->name('score', 'ranking')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($results as $r): ?>
            <tr>
                <td><?= e($r['rank']) ?></td>
                <td><?= e($r['name']) ?><?= isset($r['details']['note']) ? ' <span class="title-badge">' . e(($words->has($noteKey = (string)$r['details']['note']) ? $words : $lang)->t($noteKey)) . '</span>' : '' ?></td>
                <td><?= e($r['player'] ?? '') ?></td>
                <?php if ($allied): ?><td><?= e($r['details']['alliance'] ?? '') ?></td><?php endif; ?>
                <?php if ($landed): ?><td class="num"><?= isset($r['details']['land']) ? e($lang->number((int)$r['details']['land'])) : '' ?></td><?php endif; ?>
                <?php if ($pointed): ?><td class="num"><?= e($lang->number((int)($r['details']['title_points'] ?? 0))) ?></td><?php endif; ?>
                <td class="num"><?= e($lang->number($r['score'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
<?php $ui->close(); ?>
<?= $ui->place('past_round') ?>
