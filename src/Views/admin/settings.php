<?php
/**
 * @var array $editable @var array $values @var array $stored @var array $problems @var \RealmForge\Core\Csrf $csrf
 * @var list<string> $themeKeys the keys of the running ruleset's themes
 */
include __DIR__ . '/nav.php';
// Every editable setting gets a field, in a section for its key's prefix, in the order Settings::EDITABLE lists them:
// a setting left off the form would be sent empty and refused, so nothing could be saved.
$headings = ['rounds' => 'Rounds', 'messages' => 'Messages', 'turns' => 'Turns', 'targets' => 'War page',
    'themes' => 'Themes', 'reports' => 'Reports', 'scheduler' => 'Scheduler', 'backups' => 'Backups',
    'modules' => 'Modules', 'rulesets' => 'Rulesets', 'api' => 'JSON API'];
$sections = [];
foreach (array_keys($editable) as $name) {
    $prefix = (string)strstr((string)$name, '.', true);
    $sections[$prefix] ??= $headings[$prefix] ?? ucfirst($prefix);
}
?>
<h1>Settings</h1>
<?php if ($problems !== []): ?>
    <p class="notice error" role="alert">Nothing was saved. Fix the settings marked below.</p>
<?php endif; ?>
<form method="post" action="/admin/settings" class="card">
    <?= $csrf->field() ?>
    <p class="muted">These override config/config.php and config/local.php. Database details, passwords and the cron key
        stay in config/local.php.</p>
    <?php foreach ($sections as $section => $heading): ?>
        <fieldset>
            <legend><?= e($heading) ?></legend>
            <?php if ($section === 'rounds'): ?>
                <p class="muted">A round that starts on its own takes the next name left from these: the name set for the next round
                    (on the Admin dashboard), the names below, the ruleset's own names, and then the pattern.</p>
            <?php endif; ?>
            <?php if ($section === 'themes'): ?>
                <p class="muted"><?= $themeKeys === [] ? 'This ruleset has no themes to choose from.'
                    : 'The ruleset\'s themes: ' . e(implode(', ', $themeKeys)) . '.' ?></p>
            <?php endif; ?>
            <?php foreach ($editable as $name => [$type, $min, $max, $what]): ?>
                <?php if (!str_starts_with($name, $section . '.')) { continue; } ?>
                <?php $field = str_replace('.', '__', $name); $id = 'set-' . str_replace(['.', '_'], '-', $name); ?>
                <?php if ($name === 'rounds.names'): ?>
                    <label for="<?= e($id) ?>"><?= e($what) ?></label>
                    <textarea id="<?= e($id) ?>" name="<?= e($field) ?>" rows="6" maxlength="<?= e($max) ?>"><?= e((string)($values[$name] ?? '')) ?></textarea>
                <?php elseif ($name === 'rounds.name_order'): ?>
                    <label for="<?= e($id) ?>"><?= e($what) ?></label>
                    <select id="<?= e($id) ?>" name="<?= e($field) ?>">
                        <?php foreach (['in_order' => 'In the order written', 'random' => 'At random'] as $mode => $modeLabel): ?>
                            <option value="<?= e($mode) ?>"<?= \RealmForge\Core\RoundNames::order($values[$name] ?? null) === $mode ? ' selected' : '' ?>><?= e($modeLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php elseif ($type === 'bool'): ?>
                    <label class="choice" for="<?= e($id) ?>">
                        <input id="<?= e($id) ?>" name="<?= e($field) ?>" type="checkbox" value="1"<?= !empty($values[$name]) ? ' checked' : '' ?>>
                        <?= e($what) ?>
                    </label>
                <?php else: ?>
                    <label for="<?= e($id) ?>"><?= e($what) ?></label>
                    <input id="<?= e($id) ?>" name="<?= e($field) ?>" type="<?= $type === 'int' ? 'number' : 'text' ?>"
                        <?= $type === 'int' ? 'min="' . e($min) . '" max="' . e($max) . '"' : 'maxlength="' . e($max) . '"' ?>
                        value="<?= e((string)($values[$name] ?? '')) ?>"<?= $type === 'string' && $min === 0 ? '' : ' required' ?>>
                <?php endif; ?>
                <?php if (isset($problems[$name])): ?>
                    <span class="notice error"><?= e($problems[$name]) ?></span>
                <?php endif; ?>
                <?php if (array_key_exists($name, $stored)): ?><span class="muted small-note">(set here)</span><?php endif; ?>
            <?php endforeach; ?>
        </fieldset>
    <?php endforeach; ?>
    <button type="submit">Save settings</button>
    <?php if ($stored !== []): ?>
        <button type="submit" name="reset" value="1" class="secondary">Go back to the config files</button>
    <?php endif; ?>
</form>
