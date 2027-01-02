<?php
/**
 * The map as an inline SVG, with the key (the terrain and what stands on it) under it. Every position is an attribute (the
 * Content-Security-Policy forbids inline style); every place is a link to its details with a title. Terrain pictures (the
 * `terrain` kind of the ruleset's images) go in the places that have one; admin pages show none, like every picture.
 * @var array<string,mixed> $view the map (GameMap::view()) @var array<string,mixed> $drawing the numbers behind it (MapDrawing)
 * @var \RealmForge\Core\Lang $lang @var \RealmForge\Core\Images $img
 */
$attrs = static function (array $values): string {
    $out = '';
    foreach ($values as $name => $value) {
        $out .= ' ' . $name . '="' . e($value) . '"';
    }
    return $out;
};
$used = [];
$holders = [];   // who holds a place in sight of this map, by tone, for the key
foreach ($view['places'] as $p) {
    if (is_array($p['holder'] ?? null)) {
        $holders[$p['holder']['tone']] = $p['holder'];
    }
    foreach ($p['occupants'] as $o) {
        $used[$o['kind']] = true;
    }
}
?>
<div class="map-scroll<?= (int)$drawing['width'] > 576 ? ' map-scroll-wide' : '' ?>">
<svg class="map-svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 <?= (int)$drawing['width'] ?> <?= (int)$drawing['height'] ?>"
     width="<?= (int)$drawing['width'] ?>" height="<?= (int)$drawing['height'] ?>"<?= $drawing['dense'] ? ' data-dense="1"' : '' ?> role="group"
     aria-label="<?= e($lang->t('map.label', ['places' => $view['counts']['places']])) ?>">
<?php if ($drawing['path'] !== null): ?>
    <path class="map-link" fill="none" d="<?= e($drawing['path']) ?>"/>
<?php endif; ?>
<?php foreach ($drawing['lines'] as $line): ?>
    <line class="map-link"<?= $attrs(['x1' => $line['x1'], 'y1' => $line['y1'], 'x2' => $line['x2'], 'y2' => $line['y2']]) ?>/>
<?php endforeach; ?>
<?php foreach ($drawing['cells'] as $cell): ?>
    <a href="/map?place=<?= e(rawurlencode($cell['key'])) ?>" class="map-cell map-terrain-<?= e($cell['terrain']) ?><?= $cell['here'] ? ' map-here' : '' ?><?= $cell['selected'] ? ' map-selected' : '' ?><?= $cell['seen'] ? ' map-seen' : '' ?>">
        <title><?= e($cell['title']) ?></title>
        <<?= $cell['shape'] ?> class="map-shape" fill="<?= e($cell['color']) ?>"<?= $attrs($cell['attrs']) ?>/>
<?php $picture = $img->source('terrain', $cell['terrain']); if ($picture !== null): ?>
        <image href="<?= e($picture[0]) ?>"<?= $attrs(['x' => round($cell['cx'] - $cell['box'] / 2, 1), 'y' => round($cell['cy'] - $cell['box'] / 2, 1),
            'width' => $cell['box'], 'height' => $cell['box']]) ?> preserveAspectRatio="xMidYMid meet"/>
<?php endif; ?>
<?php if ($cell['held'] !== null): ?>
        <<?= $cell['shape'] ?> class="map-held-edge"<?= $attrs($cell['attrs']) ?>/>
        <<?= $cell['shape'] ?> class="map-held" fill="<?= e($cell['held']) ?>" stroke="<?= e($cell['held']) ?>"<?= $attrs($cell['attrs']) ?>/>
<?php endif; ?>
<?php foreach ($cell['marks'] as $m): ?>
<?php   $class = 'map-mark map-' . $m['kind'] . ($m['mine'] ? ' map-mine' : ''); ?>
<?php   if ($m['kind'] === 'camp'): ?>
        <rect class="<?= e($class) ?>"<?= $attrs(['x' => round($m['cx'] - $m['r'], 1), 'y' => round($m['cy'] - $m['r'], 1), 'width' => $m['r'] * 2, 'height' => $m['r'] * 2]) ?>/>
<?php   elseif ($m['kind'] === 'item'): ?>
        <polygon class="<?= e($class) ?>" points="<?= e(round($m['cx'], 1) . ',' . round($m['cy'] - $m['r'], 1) . ' ' . round($m['cx'] + $m['r'], 1) . ',' . round($m['cy'] + $m['r'], 1) . ' ' . round($m['cx'] - $m['r'], 1) . ',' . round($m['cy'] + $m['r'], 1)) ?>"/>
<?php   else: ?>
        <circle class="<?= e($class) ?>"<?= $attrs(['cx' => $m['cx'], 'cy' => $m['cy'], 'r' => $m['r']]) ?>/>
<?php   endif; ?>
<?php endforeach; ?>
<?php if ($cell['label'] !== null): ?>
        <text class="map-label"<?= $attrs(['x' => $cell['cx'], 'y' => round($cell['cy'] + 28, 1)]) ?>><?= e($cell['label']) ?></text>
<?php endif; ?>
    </a>
<?php endforeach; ?>
</svg>
</div>
<ul class="map-legend" aria-label="<?= e($lang->t('map.key')) ?>">
<?php foreach ($view['terrain'] as $terrain): ?>
    <li><svg width="14" height="14" viewBox="0 0 14 14" role="presentation"><rect width="14" height="14" fill="<?= e($terrain['color']) ?>"/></svg><?= e($terrain['name']) ?></li>
<?php endforeach; ?>
<?php foreach (array_keys($used) as $kind): ?>
    <li><svg width="14" height="14" viewBox="0 0 14 14" role="presentation"><circle class="map-mark map-<?= e($kind) ?>" cx="7" cy="7" r="5"/></svg><?= e($lang->t('map.occupant.' . $kind)) ?></li>
<?php endforeach; ?>
<?php ksort($holders); foreach ($holders as $h): ?>
    <li><svg width="14" height="14" viewBox="0 0 14 14" role="presentation"><rect class="map-held-edge" x="3" y="3" width="8" height="8"/><rect class="map-held" x="3" y="3" width="8" height="8" fill="<?= e(\RealmForge\Core\MapDrawing::tone($h['tone'])) ?>" stroke="<?= e(\RealmForge\Core\MapDrawing::tone($h['tone'])) ?>"/></svg><?= e($lang->t('map.held_key', ['name' => $h['name']])) ?><?= $h['mine'] ? ' ' . e($lang->t('map.mine')) : '' ?></li>
<?php endforeach; ?>
</ul>
