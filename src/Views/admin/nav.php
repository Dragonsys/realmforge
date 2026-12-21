<?php /** The admin pages' menu: only the pages the signed-in admin's role may open. @var string $title */
$adminCan ??= static fn(string $path): bool => true;
$adminPages = ['/admin' => 'Admin', '/admin/players' => 'Players', '/admin/announcements' => 'Announcements']
    + (!empty($gameOpen) ? ['/admin/navigation' => 'Navigation'] : [])
    + (!empty($hasMap) ? ['/admin/map' => 'Map'] : [])
    + (!empty($hasComputers) ? ['/admin/computer-players' => 'Computer players'] : [])
    + ['/admin/privacy' => 'Privacy']
    + (!empty($gameOpen) ? ['/admin/game-list' => 'Game list'] : [])
    + ['/admin/settings' => 'Settings', '/admin/backups' => 'Backups', '/admin/modules' => 'Modules',
        '/admin/ruleset' => 'Ruleset'] + array_column($adminLinks ?? [], 1, 0);
$adminPages = array_filter($adminPages, static fn(string $href): bool => $adminCan($href), ARRAY_FILTER_USE_KEY);
?>
<nav class="admin-nav" aria-label="Admin pages">
    <?php foreach (!empty($migrating) ? ['/admin' => 'Admin'] : $adminPages as $href => $name): ?>
        <a href="<?= e($href) ?>"<?= $name === $title ? ' aria-current="page"' : '' ?>><?= e($name) ?></a>
    <?php endforeach; ?>
</nav>
<?php if (($flash ?? null) !== null): ?>
    <p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p>
<?php endif; ?>
