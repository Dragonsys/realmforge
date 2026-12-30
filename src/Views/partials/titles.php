<?php
/**
 * The round's daily titles and who holds each, when the game has any.
 * @var list<array{title:string, owner:?string, name:?string, id:?int, since:?int, days:?int, points:?int}> $titles
 * @var \RealmForge\Core\Lang $lang @var string $sectionKey the section key: home.titles or rankings.titles
 */
$sectionKey ??= 'home.titles';
$titles ??= [];
$counted = array_filter($titles, static fn(array $t): bool => $t['days'] !== null) !== [];
?>
<?php if ($titles !== []): ?>
<?php $ui->open($sectionKey); ?>
    <h2>Titles of the day</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Title</th><th>Held by</th><?php if ($counted): ?><th class="num">Days held</th><th class="num">Points from it</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($titles as $t): ?>
            <tr>
                <td><?= e($lang->name($t['title'], 'title')) ?></td>
                <td><?= $t['name'] === null ? '<span class="muted">nobody yet</span>' : e($t['name']) ?></td>
                <?php if ($counted): ?>
                    <td class="num"><?= $t['name'] === null ? '' : e($lang->number((int)$t['days'])) ?></td>
                    <td class="num"><?= $t['name'] === null ? '' : e($lang->number((int)$t['points'])) ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="muted">Titles change hands shortly after midnight UTC each day.<?= $counted ? '' : ' Days held and points stay hidden until the round ends.' ?></p>
<?php $ui->close(); ?>
<?php endif; ?>
