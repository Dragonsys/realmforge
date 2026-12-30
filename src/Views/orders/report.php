<?php
/**
 * One turn report. @var ?array $round @var ?array $side @var bool $missing no report of that turn exists for the side
 * @var ?array{turn:int, settled:string, counts:array<string,int>, units:list<array{label:string, where:string, given:string, why:?string, result:string}>,
 *     side_orders:list<string>, seen:list<string>, board:list<array{place:string, units:list<string>}>, notes:list<string>, changes:list<string>, standing:string, next:string} $report
 * @var ?string $previous the address of the report before it @var ?string $next the one after it @var string $list the address of all reports
 * @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
?>
<?php if ($report === null): ?>
    <section class="card narrow">
        <h1><?= e($lang->page('reports')) ?></h1>
        <p><?= e($lang->t($round === null ? 'reports.none' : ($side === null ? 'reports.no_side' : 'reports.missing'))) ?></p>
        <p><a href="<?= e($paths->url('/reports')) ?>"><?= e($lang->t('report.all')) ?></a></p>
    </section>
<?php else: ?>
    <section class="card narrow">
        <h1><?= e($lang->t('report.title', ['turn' => $report['turn']])) ?></h1>
        <p><?= e($report['settled']) ?> <?= e($report['standing']) ?> <?= e($report['next']) ?></p>
        <p>
            <?php if ($previous !== null): ?><a href="<?= e($previous) ?>"><?= e($lang->t('report.previous')) ?></a> | <?php endif; ?>
            <a href="<?= e($list) ?>"><?= e($lang->t('report.all')) ?></a>
            <?php if ($next !== null): ?> | <a href="<?= e($next) ?>"><?= e($lang->t('report.later')) ?></a><?php endif; ?>
        </p>
    </section>
    <?php if ($report['notes'] !== []): ?>
        <section class="card narrow">
            <h2><?= e($lang->t('report.h.notes')) ?></h2>
            <ul>
                <?php foreach ($report['notes'] as $note): ?><li><?= e($note) ?></li><?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
    <?php if ($report['side_orders'] !== []): ?>
        <section class="card narrow">
            <h2><?= e($lang->t('report.h.side_orders')) ?></h2>
            <ul>
                <?php foreach ($report['side_orders'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
    <?php if ($report['units'] !== []): ?>
        <section class="card narrow">
            <h2><?= e($lang->t('report.h.units')) ?></h2>
            <?php foreach ($report['units'] as $u): ?>
                <h3><?= e($u['label']) ?> <span class="muted">(<?= e($u['where']) ?>)</span></h3>
                <p><?= e($u['given']) ?><?= $u['why'] === null ? '' : ' ' . e($u['why']) ?></p>
                <p><strong><?= e($u['result']) ?></strong></p>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <?php if ($report['changes'] !== []): ?>
        <section class="card narrow">
            <h2><?= e($lang->t('report.h.changes')) ?></h2>
            <ul>
                <?php foreach ($report['changes'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
    <section class="card narrow">
        <h2><?= e($lang->t('report.h.seen')) ?></h2>
        <?php if ($report['seen'] === []): ?>
            <p class="muted"><?= e($lang->t('report.seen_none')) ?></p>
        <?php else: ?>
            <ul>
                <?php foreach ($report['seen'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section class="card narrow">
        <h2><?= e($lang->t('report.h.board')) ?></h2>
        <?php if ($report['board'] === []): ?>
            <p class="muted"><?= e($lang->t('report.board_none')) ?></p>
        <?php else: ?>
            <ul>
                <?php foreach ($report['board'] as $row): ?>
                    <li><strong><?= e($row['place']) ?>:</strong> <?= e(implode('; ', $row['units'])) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>
