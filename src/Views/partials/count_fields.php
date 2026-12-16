<?php
/**
 * Number fields for a group of items, posted as $group[key] (units[soldier]); blank or 0 leaves an item out.
 * @var string $group the field group, e.g. units @var array<string,string> $labels key => label
 * @var array<string,int> $have how many of each the empire holds (shown, and the field's max) @var string $prefix
 * @var \RealmForge\Core\Images $img the picture beside a unit's or a resource's name, when the ruleset has one
 */
// units and resources have pictures; a group of goods (a deal, a plan) holds both, told apart by the ruleset's units
$pictureKind = static fn(string $key): ?string => match (true) {
    $group === 'units' => 'units',
    $group === 'resources' => 'resources',
    default => isset($rules) && isset($rules->units()[$key]) ? 'units' : 'resources',
};
?>
<div class="counts">
    <?php foreach ($labels as $key => $label): ?>
        <?php $id = $prefix . '-' . $group . '-' . $key; ?>
        <label for="<?= e($id) ?>"><?= $img->tag($pictureKind((string)$key), (string)$key) ?><?= e($label) ?><?php if (isset($have[$key])): ?> <span class="muted">(<?= e($lang->number($have[$key])) ?>)</span><?php endif; ?></label>
        <input id="<?= e($id) ?>" name="<?= e($group) ?>[<?= e($key) ?>]" type="number" min="0" value=""<?= isset($have[$key]) && $group === 'units' ? ' max="' . e($have[$key]) . '"' : '' ?>>
    <?php endforeach; ?>
</div>
