<?php
/**
 * @var array<string,array{title:string, fields:array, values:array}> $sections by module
 * @var array<string,array<string,string>> $problems by module @var \RealmForge\Core\Csrf $csrf
 */
?>
<h1><?= e($lang->page('preferences')) ?></h1>
<?php if (($flash ?? null) !== null): ?>
    <p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p>
<?php endif; ?>
<?php if ($sections === []): ?>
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
