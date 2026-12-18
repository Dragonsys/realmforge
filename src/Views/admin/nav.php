<?php /** The admin pages' menu. @var string $title */
$adminPages = ['/admin' => 'Admin', '/admin/players' => 'Players', '/admin/announcements' => 'Announcements']
    + (!empty($gameOpen) ? ['/admin/navigation' => 'Navigation'] : [])
    + (!empty($hasMap) ? ['/admin/map' => 'Map'] : [])
    + ['/admin/privacy' => 'Privacy']
    + (!empty($gameOpen) ? ['/admin/game-list' => 'Game list'] : [])
    + ['/admin/settings' => 'Settings', '/admin/backups' => 'Backups', '/admin/modules' => 'Modules',
        '/admin/ruleset' => 'Ruleset'] + array_column($adminLinks ?? [], 1, 0);
?>
<nav class="admin-nav" aria-label="Admin pages">
    <?php foreach (!empty($migrating) ? ['/admin' => 'Admin'] : $adminPages as $href => $name): ?>
        <a href="<?= e($href) ?>"<?= $name === $title ? ' aria-current="page"' : '' ?>><?= e($name) ?></a>
    <?php endforeach; ?>
</nav>
<?php if (($flash ?? null) !== null): ?>
    <p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p>
<?php endif; ?>
