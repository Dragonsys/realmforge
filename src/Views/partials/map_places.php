<?php
/**
 * The places of the map as a table, the text version of the picture: each place's name (a link to its details), its terrain and
 * what stands on it.
 * @var array<string,mixed> $view the map (GameMap::view()) @var \RealmForge\Core\Lang $lang
 */
?>
<table>
    <thead><tr><th><?= e($lang->t('map.place')) ?></th><th><?= e($lang->t('map.terrain')) ?></th><th><?= e($lang->t('map.here')) ?></th></tr></thead>
    <tbody>
<?php foreach ($view['places'] as $p): ?>
        <tr>
            <td><a href="/map?place=<?= e(rawurlencode($p['key'])) ?>"><?= e($p['name']) ?></a></td>
            <td><?= e($p['terrain_name']) ?></td>
            <td><?php if (!($p['visible'] ?? true)): ?><span class="muted"><?= e($lang->t('map.seen')) ?></span><?php else: ?><?= $p['occupants'] === [] ? '<span class="muted">' . e($lang->t('map.nobody')) . '</span>' : e(implode(', ', array_map(
                static fn(array $o): string => ($o['name'] !== '' ? $o['name'] : $lang->t('map.occupant.' . $o['kind'])) . ($o['mine'] ? ' ' . $lang->t('map.mine') : ''),
                $p['occupants']))) ?><?php endif; ?></td>
        </tr>
<?php endforeach; ?>
    </tbody>
</table>
