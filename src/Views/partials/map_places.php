<?php
/**
 * The places of the map as a table, the text version of the picture: each place's name (a link to its details), its terrain and
 * what stands on it, and, in a game where places are held, who holds it.
 * @var array<string,mixed> $view the map (GameMap::view()) @var \RealmForge\Core\Lang $lang
 */
$held = array_filter($view['places'], static fn(array $p): bool => is_array($p['holder'] ?? null)) !== [];
?>
<div class="map-places">
<table>
    <thead><tr><th><?= e($lang->t('map.place')) ?></th><th><?= e($lang->t('map.terrain')) ?></th><?php if ($held): ?><th><?= e($lang->t('map.holder')) ?></th><?php endif; ?><th><?= e($lang->t('map.here')) ?></th></tr></thead>
    <tbody>
<?php foreach ($view['places'] as $p): ?>
        <tr>
            <td><a href="/map?place=<?= e(rawurlencode($p['key'])) ?>"><?= e($p['name']) ?></a></td>
            <td><?= e($p['terrain_name']) ?></td>
<?php if ($held): ?>
            <td><?php if (is_array($p['holder'] ?? null)): ?><?= e($p['holder']['name']) ?><?= $p['holder']['mine'] ? ' ' . e($lang->t('map.mine')) : '' ?><?php else: ?><span class="muted"><?= e($lang->t('map.nobody')) ?></span><?php endif; ?></td>
<?php endif; ?>
            <td><?php if (!($p['visible'] ?? true)): ?><span class="muted"><?= e($lang->t('map.seen')) ?></span><?php else: ?><?= $p['occupants'] === [] ? '<span class="muted">' . e($lang->t('map.nobody')) . '</span>' : e(implode(', ', array_map(
                static fn(array $o): string => ($o['name'] !== '' ? $o['name'] : $lang->t('map.occupant.' . $o['kind'])) . ($o['mine'] ? ' ' . $lang->t('map.mine') : ''),
                $p['occupants']))) ?><?php endif; ?></td>
        </tr>
<?php endforeach; ?>
    </tbody>
</table>
</div>
