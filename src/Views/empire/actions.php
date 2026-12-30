<?php
/**
 * The ruleset's own actions offered on one page, each with a form, and the actions waiting in the queue. A ruleset
 * may give a page its own template, views/empire/actions-<page>.php.
 *
 * @var \RealmForge\Engine\Empire $empire @var string $page @var string $back
 * @var array<string,array<string,mixed>> $actions @var list<array<string,mixed>> $queued @var bool $protected
 * @var list<array{empire_id:int, name:string}> $others @var string $turnUnit what turns are counted in (turns or minutes)
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang
 */
include dirname(__DIR__) . '/partials/items.php';
$names = array_column($others, 'name', 'empire_id');
$turnWord = static fn(array $t): string => \RealmForge\Engine\DayClock::formatRange($turnUnit, $t[0], $t[1]);
?>
<h1><?= e($title) ?></h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>

<?php if ($actions !== []): $ui->open('actions.list', ''); ?>
<?php foreach ($actions as $key => $a): ?>
    <?php
    $id = 'ra_' . $key;
    $hint = $lang->has('hint.' . $key) ? $lang->t('hint.' . $key) : null;
    $wantsTarget = in_array('target', $a['params'], true);
    $blocked = $protected && !$a['in_protection'];
    ?>
    <section class="card">
        <h2><?= e($lang->name($key, 'action')) ?></h2>
        <?php if ($hint !== null): ?><p><?= e($hint) ?></p><?php endif; ?>
        <p class="muted">
            Costs <?= e($turnWord($a['turns'])) ?><?php if ($a['cost'] !== []): ?> and <?= e($items($a['cost'], 'resource')) ?><?= in_array('amount', $a['params'], true) ? ' each' : '' ?><?php endif; ?>.
            <?php if ($a['queue'] === 'nightly'): ?>It takes effect at the next nightly run.<?php elseif ($a['queue'] !== null): ?>It takes effect <?= e($a['queue']) ?> minutes after you give the order.<?php endif; ?>
        </p>
        <?php if ($blocked): ?>
            <p class="muted">Not while your <?= e($lang->term('empire')) ?> is under protection.</p>
        <?php elseif ($wantsTarget && $others === []): ?>
            <p class="muted">There is no other <?= e($lang->term('empire')) ?> to choose.</p>
        <?php else: ?>
            <form method="post" action="<?= e($paths->url('/empire/act/act')) ?>" class="row">
                <?= $csrf->field() ?>
                <input type="hidden" name="back" value="<?= e($back) ?>">
                <input type="hidden" name="action" value="<?= e($key) ?>">
                <?php if ($wantsTarget): ?>
                    <label for="<?= e($id) ?>_target"><?= e($lang->term('empire', true)) ?></label>
                    <select id="<?= e($id) ?>_target" name="target">
                        <?php foreach ($others as $o): ?><option value="<?= e($o['empire_id']) ?>"><?= e($o['name']) ?></option><?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <?php if (in_array('item', $a['params'], true)): ?>
                    <label for="<?= e($id) ?>_item">Choice</label>
                    <select id="<?= e($id) ?>_item" name="item">
                        <?php foreach ($a['items'] as $item): ?><option value="<?= e($item) ?>"><?= e($lang->name($item, 'item')) ?></option><?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <?php if (in_array('amount', $a['params'], true)): ?>
                    <label for="<?= e($id) ?>_amount">How many</label>
                    <input id="<?= e($id) ?>_amount" name="amount" type="number" min="1" max="<?= e($a['max_amount']) ?>" value="1">
                <?php endif; ?>
                <button type="submit" class="small"><?= e($lang->name($key, 'action')) ?></button>
            </form>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
<?php $ui->close(); endif; ?>

<?php if ($queued !== []): ?>
<?php $ui->open('actions.waiting'); ?>
    <h2>Waiting</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Action</th><th><?= e($lang->term('empire', true)) ?></th><th>Takes effect</th></tr></thead>
        <tbody>
        <?php foreach ($queued as $q): ?>
            <tr>
                <td><?= e($lang->name($q['action'], 'action')) ?></td>
                <td><?= e($q['target_id'] === null ? '' : ($names[$q['target_id']] ?? '')) ?></td>
                <td><?= e($q['due_at'] === null ? 'at the nightly run' : gmdate('j M H:i', $q['due_at']) . ' UTC') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('actions') ?>
