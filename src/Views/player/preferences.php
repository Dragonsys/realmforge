<?php
/**
 * @var array<string,array{title:string, fields:array, values:array}> $sections by module
 * @var array<string,array<string,string>> $problems by module @var \RealmForge\Core\Csrf $csrf
 * @var list<string> $themes the keys of the themes to choose from (empty: no choice to show) @var ?string $theme the one in use
 */
?>
<h1><?= e($lang->page('preferences')) ?></h1>
<?php if (($flash ?? null) !== null): ?>
    <p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p>
<?php endif; ?>
<?php $themes ??= []; ?>
<?php if ($themes !== []): ?>
    <form method="post" action="/account/theme" class="card">
        <h2><?= e($lang->t('preferences.theme')) ?></h2>
        <p class="muted"><?= e($lang->t('preferences.theme_help')) ?></p>
        <?= $csrf->field() ?>
        <?php foreach ($themes as $key): ?>
            <label class="choice theme-choice" for="theme-<?= e($key) ?>">
                <input id="theme-<?= e($key) ?>" type="radio" name="theme" value="<?= e($key) ?>"<?= $key === $theme ? ' checked' : '' ?>>
                <span class="swatch swatch-<?= e($key) ?>" aria-hidden="true"></span>
                <?= e($lang->name($key, 'theme')) ?>
            </label>
        <?php endforeach; ?>
        <button type="submit"><?= e($lang->t('preferences.theme_save')) ?></button>
    </form>
<?php endif; ?>
<?php if ($sections === [] && $themes === []): ?>
    <p>Nothing here has preferences to set yet.</p>
<?php endif; ?>
<?php $allProblems = $problems; ?>
<?php foreach ($sections as $name => $s): ?>
    <form method="post" action="/account/preferences/<?= e($name) ?>" class="card">
        <h2><?= e($s['title']) ?></h2>
        <?php if (isset($allProblems[$name])): ?>
            <p class="notice error" role="alert">Nothing was saved. Fix the preferences marked below.</p>
        <?php endif; ?>
        <?= $csrf->field() ?>
        <?php $fields = $s['fields']; $values = $s['values']; $problems = $allProblems[$name] ?? []; $prefix = 'pref-' . $name;
        include dirname(__DIR__) . '/partials/module_fields.php'; ?>
        <button type="submit">Save</button>
    </form>
<?php endforeach; ?>
