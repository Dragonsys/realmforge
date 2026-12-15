<?php
/**
 * @var string $content @var string $gameName @var bool $admin @var \RealmForge\Core\Csrf $csrf
 * @var ?array $player the signed-in player, or null @var bool $gameOpen true when the ruleset is a whole game
 * @var array $announcements the admin's notices to show now
 */
$player ??= null;
$announcements ??= [];
$title = isset($title) && $title !== '' ? $title . ' - ' . $gameName : $gameName;
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
    <link rel="stylesheet" href="<?= e(asset('/assets/css/site.css')) ?>">
    <script src="<?= e(asset('/assets/js/site.js')) ?>" defer></script>
</head>
<body>
<header class="site-header">
    <a class="brand" href="/"><?= e($gameName) ?></a>
    <nav>
        <?php if (!empty($gameOpen)): ?>
        <a href="/rankings">Rankings</a>
        <a href="/news">News</a>
        <a href="/round"><?= e(isset($lang) ? $lang->t('round.menu') : 'Round') ?></a>
        <a href="/hall-of-fame">Hall of Fame</a>
        <?php foreach ($moduleLinks ?? [] as [$href, $label]): ?>
            <a href="<?= e($href) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
        <?php if ($player !== null): ?>
            <a href="/empire">My empire</a>
            <a href="/account/tokens">API tokens</a>
            <a href="/account/preferences">Preferences</a>
            <span class="muted"><?= e($player['username']) ?></span>
            <form method="post" action="/logout" class="inline">
                <?= $csrf->field() ?>
                <button type="submit" class="link">Sign out</button>
            </form>
        <?php else: ?>
            <a href="/login">Sign in</a>
            <a href="/signup">Sign up</a>
        <?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($admin)): ?>
            <a href="/admin">Admin</a>
            <form method="post" action="/admin/logout" class="inline">
                <?= $csrf->field() ?>
                <button type="submit" class="link">Admin sign-out</button>
            </form>
        <?php endif; ?>
    </nav>
</header>
<main class="page">
<?php foreach ($playerNotes ?? [] as $n): ?>
    <p class="notice warn" role="status"><a href="/empire"><?= e($n) ?></a></p>
<?php endforeach; ?>
<?php foreach ($announcements as $a): ?>
    <p class="notice announcement" role="note"><?= e($a['message']) ?></p>
<?php endforeach; ?>
<?= $content ?>
</main>
<footer class="site-footer">
    <span>Runs on RealmForge <?= e(\RealmForge\Version::VERSION) ?>, free and non-commercial under
    <a href="https://creativecommons.org/licenses/by-nc-sa/4.0/">CC BY-NC-SA 4.0</a> or later.</span>
</footer>
</body>
</html>
