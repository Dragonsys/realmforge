<?php
/**
 * A choice of another empire in the round.
 * @var list<array{empire_id:int, name:string}> $options the empires to offer @var string $name the field
 * @var string $id @var string $label @var bool $optional whether "none" is a choice
 */
?>
<label for="<?= e($id) ?>"><?= e($label) ?></label>
<select id="<?= e($id) ?>" name="<?= e($name) ?>"<?= empty($optional) ? ' required' : '' ?>>
    <option value=""><?= e(empty($optional) ? 'Choose ' . $lang->aTerm('empire') : 'None') ?></option>
    <?php foreach ($options as $o): ?>
        <option value="<?= e($o['empire_id']) ?>"><?= e($o['name']) ?></option>
    <?php endforeach; ?>
</select>
