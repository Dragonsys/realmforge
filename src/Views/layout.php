<?php
/** @var string $content @var string $gameName @var bool $admin @var \Realmforge\Core\Csrf $csrf */
$title = isset($title) && $title !== '' ? $title . ' - ' . $gameName : $gameName;
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
    <link rel="stylesheet" href="/assets/css/site.css">
</head>
<body>
<header class="site-header">
    <a class="brand" href="/"><?= e($gameName) ?></a>
    <nav>
        <?php if (!empty($admin)): ?>
            <a href="/admin">Admin</a>
            <form method="post" action="/admin/logout" class="inline">
                <?= $csrf->field() ?>
                <button type="submit" class="link">Sign out</button>
            </form>
        <?php endif; ?>
    </nav>
</header>
<main class="page">
<?= $content ?>
</main>
<footer class="site-footer">
    Runs on Realmforge <?= e(\Realmforge\Version::VERSION) ?>, free software under the
    <a href="https://www.gnu.org/licenses/old-licenses/gpl-2.0.html">GNU GPL v2</a>.
</footer>
</body>
</html>
