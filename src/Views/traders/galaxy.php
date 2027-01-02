<?php
/**
 * The galaxy page of a Traders game: how big the round's universe is and how its zones divide it.
 * @var ?array $round the running round, or null
 * @var ?array{sectors:int, links:int, zones:array<string,int>, radius:int} $summary the round's universe, or null when it has none
 * @var list<\RealmForge\Traders\Zone> $zones @var \RealmForge\Core\Lang $lang
 */
?>
<section class="card narrow">
    <h1><?= e($lang->page('galaxy')) ?></h1>
<?php if ($round === null): ?>
    <p class="muted"><?= e($lang->t('traders.none')) ?></p>
<?php elseif ($summary === null): ?>
    <p class="muted"><?= e($lang->t('traders.no_universe')) ?></p>
<?php else: ?>
    <h2><?= e($round['name']) ?></h2>
    <p><?= e($lang->t('traders.summary', ['sectors' => $lang->number($summary['sectors']), 'links' => $lang->number($summary['links']),
        'radius' => $lang->number($summary['radius'])])) ?></p>
    <dl class="facts">
        <?php foreach ($zones as $zone): ?>
            <dt><?= e($lang->name($zone->value, 'terrain')) ?></dt>
            <dd><?= e($lang->t('traders.sectors', ['n' => $lang->number($summary['zones'][$zone->value] ?? 0)])) ?></dd>
        <?php endforeach; ?>
    </dl>
    <p><a href="/map"><?= e($lang->t('traders.open_map')) ?></a></p>
<?php endif; ?>
</section>
