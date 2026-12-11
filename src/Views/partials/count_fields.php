<?php
/**
 * Number fields for a group of items, posted as $group[key] (units[soldier]); blank or 0 leaves an item out.
 * @var string $group the field group, e.g. units @var array<string,string> $labels key => label
 * @var array<string,int> $have how many of each the empire holds (shown, and the field's max) @var string $prefix
 */
?>
<div class="counts">
    <?php foreach ($labels as $key => $label): ?>
        <?php $id = $prefix . '-' . $group . '-' . $key; ?>
        <label for="<?= e($id) ?>"><?= e($label) ?><?php if (isset($have[$key])): ?> <span class="muted">(<?= e($lang->number($have[$key])) ?>)</span><?php endif; ?></label>
        <input id="<?= e($id) ?>" name="<?= e($group) ?>[<?= e($key) ?>]" type="number" min="0" value=""<?= isset($have[$key]) && $group === 'units' ? ' max="' . e($have[$key]) . '"' : '' ?>>
    <?php endforeach; ?>
</div>
