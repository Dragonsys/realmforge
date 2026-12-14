<?php
/**
 * The round's daily titles and who holds each, when the game has any.
 * @var list<array{title:string, owner:?string, name:?string, id:?int, since:?int, days:int, points:int}> $titles
 * @var \RealmForge\Core\Lang $lang
 */
$titles ??= [];
?>
<?php if ($titles !== []): ?>
<section class="card">
    <h2>Titles of the day</h2>
    <table>
        <thead><tr><th>Title</th><th>Held by</th><th class="num">Days held</th><th class="num">Points from it</th></tr></thead>
        <tbody>
        <?php foreach ($titles as $t): ?>
            <tr>
                <td><?= e($lang->name($t['title'], 'title')) ?></td>
                <td><?= $t['name'] === null ? '<span class="muted">nobody yet</span>' : e($t['name']) ?></td>
                <td class="num"><?= $t['name'] === null ? '' : e($lang->number($t['days'])) ?></td>
                <td class="num"><?= $t['name'] === null ? '' : e($lang->number($t['points'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="muted">Titles change hands shortly after midnight UTC each day.</p>
</section>
<?php endif; ?>
