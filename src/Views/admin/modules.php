<?php
/**
 * @var list<array{name:string, manifest:?array, problems:list<string>, installed:?string, enabled:bool, active:bool,
 *     off_reason:?string, verified:bool, warnings:list<string>}> $modules
 * @var array<string,array{version:string, enabled:bool}> $orphans installed modules whose folder is gone
 * @var array $config @var \RealmForge\Core\Csrf $csrf
 */
include __DIR__ . '/nav.php';
$verify = (bool)($config['modules']['verify'] ?? true);
?>
<h1>Modules</h1>
<p class="muted">A module adds a feature without changing the engine. Modules are trusted PHP: install only modules you
    trust. Folders go in <code>modules/</code>; see docs/MODULES.md.
    <?php if ($verify): ?>A module is installed only when every file matches a tested version.
    <?php else: ?><strong>The tested-version check is off</strong> (Settings), so changed files are installed as they are.<?php endif; ?></p>

<?php if ($modules === [] && $orphans === []): ?>
    <p>There are no modules in the modules folder.</p>
<?php endif; ?>

<?php foreach ($modules as $m): ?>
    <?php $man = $m['manifest']; $name = $m['name']; ?>
    <section class="card">
        <h2><?= e($man['title'] ?? $name) ?> <span class="muted small-note"><?= e($name) ?><?= $man !== null ? ' ' . e($man['version']) : '' ?></span></h2>
        <?php if ($man !== null): ?>
            <?php if (isset($man['description']) && is_string($man['description'])): ?><p><?= e($man['description']) ?></p><?php endif; ?>
            <p class="muted small-note">By <?= e($man['author']) ?>, <?= e($man['license']) ?>. Module API <?= (int)$man['api'] ?>.
                <?= $m['verified'] ? 'Matches a tested version.' : 'Not a tested version.' ?></p>
        <?php elseif ($m['off_reason'] === null): ?>
            <p class="notice error">It cannot be used: <?= e(implode('; ', $m['problems'])) ?>.</p>
        <?php endif; ?>
        <?php if ($m['off_reason'] !== null): ?>
            <p class="notice"><strong>Off for this ruleset:</strong> <?= e($m['off_reason']) ?>.
                <?= $m['enabled'] ? 'It stays switched on and runs again by itself on a ruleset that supports it.' : '' ?></p>
        <?php endif; ?>
        <?php if ($m['warnings'] !== []): ?>
            <p class="notice warn" role="status">Its pictures: <?= e(implode('; ', $m['warnings'])) ?>. The module runs anyway, and shows the text
                where a picture is missing.</p>
        <?php endif; ?>
        <p>
            <?php if ($m['installed'] === null): ?>
                Not installed.
            <?php else: ?>
                Installed <?= e($m['installed']) ?>, <strong><?= $m['enabled'] ? 'on' : 'off' ?></strong><?= $m['enabled'] && $m['off_reason'] !== null ? ' (not running here)' : '' ?>.
            <?php endif; ?>
        </p>
        <div class="actions">
            <?php if ($man !== null && $m['installed'] !== $man['version']): ?>
                <form method="post" action="/admin/modules/<?= e($name) ?>/install" class="inline">
                    <?= $csrf->field() ?>
                    <button type="submit"><?= $m['installed'] === null ? 'Install' : 'Upgrade to ' . e($man['version']) ?></button>
                </form>
            <?php endif; ?>
            <?php if ($m['installed'] !== null): ?>
                <form method="post" action="/admin/modules/<?= e($name) ?>/<?= $m['enabled'] ? 'disable' : 'enable' ?>" class="inline">
                    <?= $csrf->field() ?>
                    <button type="submit"<?= $m['enabled'] ? ' class="secondary"' : '' ?>><?= $m['enabled'] ? 'Switch off' : 'Switch on' ?></button>
                </form>
                <?php if ($man !== null && ($man['settings'] ?? []) !== []): ?>
                    <a href="/admin/modules/<?= e($name) ?>">Settings</a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ($m['installed'] !== null): ?>
            <?php include __DIR__ . '/module_remove.php'; ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php foreach ($orphans as $name => $row): ?>
    <section class="card">
        <h2><?= e($name) ?> <span class="muted small-note"><?= e($row['version']) ?></span></h2>
        <p class="notice error">Installed, but its folder is gone, so it is not loaded.</p>
        <?php include __DIR__ . '/module_remove.php'; ?>
    </section>
<?php endforeach; ?>
