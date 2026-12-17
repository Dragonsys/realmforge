<?php
/**
 * A module's typed fields (settings or preferences), as form inputs.
 * @var array<string,array<string,mixed>> $fields @var array<string,mixed> $values @var array<string,string> $problems
 * @var string $prefix makes the input ids unique on the page
 */
foreach ($fields as $key => $f):
    $type = (string)$f['type'];
    $id = $prefix . '-' . str_replace('_', '-', (string)$key);
    $min = (int)($f['min'] ?? 0);
    $max = (int)($f['max'] ?? ($type === 'int' ? PHP_INT_MAX : 255));
?>
    <?php if ($type === 'bool'): ?>
        <label class="choice" for="<?= e($id) ?>">
            <input id="<?= e($id) ?>" name="<?= e($key) ?>" type="checkbox" value="1"<?= !empty($values[$key]) ? ' checked' : '' ?>>
            <?= e($f['label']) ?>
        </label>
    <?php elseif ($type === 'choice'): ?>
        <label for="<?= e($id) ?>"><?= e($f['label']) ?></label>
        <select id="<?= e($id) ?>" name="<?= e($key) ?>">
            <?php foreach ((array)($f['options'] ?? []) as $optKey => $optLabel): ?>
                <option value="<?= e($optKey) ?>"<?= (string)($values[$key] ?? '') === (string)$optKey ? ' selected' : '' ?>><?= e($optLabel) ?></option>
            <?php endforeach; ?>
        </select>
    <?php else: ?>
        <label for="<?= e($id) ?>"><?= e($f['label']) ?></label>
        <input id="<?= e($id) ?>" name="<?= e($key) ?>" type="<?= $type === 'int' ? 'number' : 'text' ?>"
            <?= $type === 'int' ? 'min="' . e($min) . '" max="' . e($max) . '"' : 'maxlength="' . e($max) . '"' ?>
            value="<?= e(is_scalar($values[$key] ?? null) ? (string)$values[$key] : '') ?>"<?= $type === 'int' || $min > 0 ? ' required' : '' ?>>
    <?php endif; ?>
    <?php if (isset($f['help']) && is_string($f['help'])): ?><span class="muted small-note"><?= e($f['help']) ?></span><?php endif; ?>
    <?php if (isset($problems[$key])): ?><span class="notice error"><?= e($problems[$key]) ?></span><?php endif; ?>
<?php endforeach; ?>
