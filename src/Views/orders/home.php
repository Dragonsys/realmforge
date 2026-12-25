<?php /** @var ?array $round @var bool $open @var ?array $turn @var ?array $side @var \RealmForge\Core\Lang $lang */ ?>
<section class="card narrow">
    <h1><?= e($lang->page('orders')) ?></h1>
    <?php if ($round === null): ?>
        <p><?= e($lang->t('orders.none')) ?></p>
    <?php elseif (!$open || $turn === null): ?>
        <p><?= e($lang->t('orders.over')) ?></p>
    <?php else: ?>
        <p><?= e($lang->t('orders.turn', ['turn' => $turn['turn_no']])) ?>
            <?= e($lang->t('orders.deadline', ['until' => gmdate('j M H:i', $turn['deadline']) . ' UTC'])) ?></p>
        <?php if ($side === null): ?>
            <p class="muted"><?= e($lang->t('orders.no_side')) ?></p>
        <?php else: ?>
            <p><?= e($lang->t('orders.side', ['name' => $side['name'], 'units' => $side['units']])) ?></p>
        <?php endif; ?>
    <?php endif; ?>
</section>
