<?php
/**
 * The Map page: the round's map as an inline SVG, a place's details when ?place= names one, and the places as a plain list.
 * @var ?array $round the running round, or null @var ?array<string,mixed> $view the map (GameMap::view()), null without a round
 * @var ?array<string,mixed> $detail the opened place (GameMap::detail()) @var ?array<string,mixed> $drawing the numbers behind the SVG
 * @var ?string $selected the opened place's key @var \RealmForge\Core\Lang $lang @var \RealmForge\Core\Images $img
 */
?>
<h1><?= e($lang->page('map')) ?></h1>
<?php if ($view === null): ?>
    <p class="muted"><?= e($lang->t('map.none')) ?></p>
<?php else: ?>
    <?php $ui->open('map.board', 'card', 'map-board'); ?>
        <p class="muted"><?= e($lang->t('map.summary', ['places' => $view['counts']['places'], 'occupants' => $view['counts']['occupants']])) ?>
        <?php if ($view['you'] !== null): ?>
            <?php foreach ($view['places'] as $p): ?><?php if ($p['key'] === $view['you']): ?>
                <?= e($lang->t('map.you', ['place' => $p['name']])) ?>
            <?php endif; ?><?php endforeach; ?>
        <?php endif; ?></p>
        <?php if ($view['fog']['mode'] !== 'none'): ?>
            <p class="muted"><?= e($lang->t(['radius' => 'map.fog', 'explored' => 'map.fog_explored'][$view['fog']['mode']] ?? 'map.fog_custom',
                ['radius' => $lang->t((int)$view['fog']['radius'] === 1 ? 'map.one_step' : 'map.n_steps', ['n' => (int)$view['fog']['radius']])])) ?></p>
        <?php endif; ?>
        <?php include __DIR__ . '/partials/map_svg.php'; ?>
    <?php $ui->close(); ?>
    <?php if ($detail !== null): ?>
        <?php $ui->open('map.place', 'card', 'map-place'); ?>
            <h2><?= e($lang->t('map.details')) ?>: <?= e($detail['place']['name']) ?></h2>
            <dl class="facts">
                <dt><?= e($lang->t('map.terrain')) ?></dt><dd><?= $img->tag('terrain', $detail['place']['terrain']) ?><?= e($detail['place']['terrain_name']) ?></dd>
                <?php if ($view['kind'] !== 'graph'): ?>
                    <dt><?= e($lang->t('map.position')) ?></dt>
                    <dd><?= e($lang->t('map.position_cell', ['x' => explode('_', $detail['place']['key'])[0], 'y' => explode('_', $detail['place']['key'])[1]])) ?></dd>
                <?php endif; ?>
                <?php if (is_array($detail['place']['holder'] ?? null)): ?>
                    <dt><?= e($lang->t('map.holder')) ?></dt>
                    <dd><?= e($detail['place']['holder']['name']) ?><?= $detail['place']['holder']['mine'] ? ' ' . e($lang->t('map.mine')) : '' ?></dd>
                <?php endif; ?>
                <dt><?= e($lang->t('map.here')) ?></dt>
                <dd><?php if ($detail['place']['occupants'] === []): ?><span class="muted"><?= e($lang->t('map.nobody')) ?></span><?php else: ?>
                    <?= e(implode(', ', array_map(static fn(array $o): string => ($o['name'] !== '' ? $o['name'] : $lang->t('map.occupant.' . $o['kind']))
                        . ($o['mine'] ? ' ' . $lang->t('map.mine') : ''), $detail['place']['occupants']))) ?><?php endif; ?></dd>
                <dt><?= e($lang->t('map.next_to')) ?></dt>
                <dd><?php if ($detail['neighbours'] === []): ?><span class="muted"><?= e($lang->t('map.no_neighbours')) ?></span><?php else: ?>
                    <?php foreach ($detail['neighbours'] as $i => $n): ?><?= $i > 0 ? ', ' : '' ?><a href="/map?place=<?= e(rawurlencode($n['key'])) ?>"><?= e($n['name']) ?></a>
                        <?php if ($view['kind'] === 'graph'): ?><span class="muted">(<?= e($lang->t('map.step', ['weight' => $n['weight']])) ?>)</span><?php endif; ?><?php endforeach; ?><?php endif; ?></dd>
            </dl>
            <p><a href="/map"><?= e($lang->t('map.close')) ?></a></p>
        <?php $ui->close(); ?>
    <?php endif; ?>
    <?php $ui->open('map.places', 'card', 'map-places'); ?>
        <h2><?= e($lang->t('map.places')) ?></h2>
        <?php include __DIR__ . '/partials/map_places.php'; ?>
    <?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('map') ?>
