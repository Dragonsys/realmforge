<?php
/**
 * The side's reports of settled turns. @var ?array $round @var ?array $side
 * @var list<array{turn:int, when:string, summary:array<string,int>, url:string}> $rows newest first
 * @var list<array{when:string, text:string, url:?string}> $news the side's own news items
 * @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
?>
<section class="card narrow">
    <h1><?= e($lang->page('reports')) ?></h1>
    <?php if ($round === null): ?>
        <p><?= e($lang->t('reports.none')) ?></p>
    <?php elseif ($side === null): ?>
        <p><?= e($lang->t('reports.no_side')) ?></p>
    <?php else: ?>
        <p class="muted"><?= e($lang->t('reports.intro')) ?></p>
        <?php if ($rows === []): ?>
            <p><?= e($lang->t('reports.empty')) ?></p>
        <?php else: ?>
            <div class="table-wrap">
            <table>
                <thead><tr>
                    <th><?= e($lang->t('reports.col.turn')) ?></th>
                    <th><?= e($lang->t('reports.col.settled')) ?></th>
                    <th class="num"><?= e($lang->t('reports.col.moved')) ?></th>
                    <th class="num"><?= e($lang->t('reports.col.bounced')) ?></th>
                    <th class="num"><?= e($lang->t('reports.col.dislodged')) ?></th>
                    <th class="num"><?= e($lang->t('reports.col.destroyed')) ?></th>
                    <th></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><a href="<?= e($r['url']) ?>"><?= e($lang->t('reports.col.turn')) ?> <?= (int)$r['turn'] ?></a></td>
                        <td><?= e($r['when']) ?></td>
                        <td class="num"><?= (int)$r['summary']['moved'] ?></td>
                        <td class="num"><?= (int)$r['summary']['bounced'] ?></td>
                        <td class="num"><?= (int)$r['summary']['dislodged'] ?></td>
                        <td class="num"><?= (int)$r['summary']['destroyed'] ?></td>
                        <td><a href="<?= e($r['url']) ?>"><?= e($lang->t('reports.read')) ?></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    <?php endif; ?>
    <p><a href="<?= e($paths->url('/orders')) ?>"><?= e($lang->page('orders')) ?></a></p>
</section>
<?php if ($news !== []): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('reports.news')) ?></h2>
        <ul class="news">
            <?php foreach ($news as $n): ?>
                <li><span class="muted"><?= e($n['when']) ?></span> <?= $n['url'] === null ? e($n['text']) : '<a href="' . e($n['url']) . '">' . e($n['text']) . '</a>' ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
