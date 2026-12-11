<?php
/**
 * @var array $manifest @var array $fields @var array $values @var array $problems @var \RealmForge\Core\Csrf $csrf
 */
include __DIR__ . '/nav.php';
?>
<h1><?= e($manifest['title']) ?> settings</h1>
<p><a href="/admin/modules">Back to modules</a></p>
<?php if ($problems !== []): ?>
    <p class="notice error" role="alert">Nothing was saved. Fix the settings marked below.</p>
<?php endif; ?>
<form method="post" action="/admin/modules/<?= e($manifest['name']) ?>" class="card">
    <?= $csrf->field() ?>
    <?php $prefix = 'set'; include dirname(__DIR__) . '/partials/module_fields.php'; ?>
    <button type="submit">Save settings</button>
</form>
