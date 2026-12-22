<?php
/**
 * @var string $content @var string $gameName @var ?string $adminWho who is signed in to the admin panel ("server password", or the player and role)
 * @var bool $admin @var \RealmForge\Core\Csrf $csrf @var bool $adminCandidate a signed-in player with an admin role, not yet in the admin panel
 * @var ?array $player the signed-in player, or null @var bool $gameOpen true when the ruleset is a whole game
 * @var array $announcements the admin's notices to show now
 * @var ?\RealmForge\Core\Navigation $navigation the top bar (the engine's own when not given)
 * @var list<array{0:string,1:string,2?:string}> $moduleLinks links modules add: path, label and the module's name
 * @var list<array{0:string,1:string,2?:string}> $footerLinks links modules add to the footer: path, label and the module's name
 * @var \RealmForge\Core\GamePaths $paths the ruleset's web paths for the game's pages: url('/empire') is where the empire page is
 * @var ?callable $hasEmpire whether the signed-in player has an empire in the running round
 * @var bool $adminPage true for an admin template, which always gets the engine's own width and style
 * @var string $pageWidth the page width class (narrow, normal, wide, full) @var ?string $rulesetStyle URL of the ruleset's stylesheet
 * @var ?string $themeStyle URL of the generated theme stylesheet @var ?string $themeSheet URL of the theme's own stylesheet
 * @var \RealmForge\Core\Images $img the ruleset's pictures (none on admin pages)
 * @var ?string $gameListUrl the footer's "Find other games" link, set while the game is listed (GameListSettings::footerUrl())
 * @var ?string $faviconUrl URL of the ruleset's favicon (the engine's own icon, touch icon and web app manifest when null or not given)
 * The header shows the ruleset's logo ($img) at the header's height, or the engine's own logo where there is none (admin pages,
 * the installer), with the game's name beside it unless the ruleset's logo carries the name (images.logo_has_name)
 */
$player ??= null;
$lang ??= new \RealmForge\Core\Lang('engine');
$navigation ??= new \RealmForge\Core\Navigation();
$navLinks = empty($gameOpen) ? [] : $navigation->links($lang, $player, $hasEmpire ?? static fn(): bool => false, !empty($admin),
    $moduleLinks ?? []);
$footerNav = empty($gameOpen) ? [] : $navigation->footerLinks($footerLinks ?? []);
$pageWidth ??= \RealmForge\Core\Sections::DEFAULT_WIDTH;
$rulesetStyle ??= null;
$themeStyle ??= null;
$themeSheet ??= null;
$announcements ??= [];
$ownIcon = ($faviconUrl ?? null) !== null;
$faviconUrl ??= asset('/assets/favicon.png');
$touchUrl = $ownIcon ? $faviconUrl : asset('/assets/apple-touch-icon.png');
$logo = $img->headerLogo();
$title = isset($title) && $title !== '' ? $title . ' - ' . $gameName : $gameName;
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
    <link rel="icon" type="image/png" href="<?= e($faviconUrl) ?>">
    <link rel="apple-touch-icon" href="<?= e($touchUrl) ?>">
<?php if (!$ownIcon): ?>
    <link rel="manifest" href="<?= e(asset('/site.webmanifest')) ?>">
<?php endif; ?>
    <link rel="stylesheet" href="<?= e(asset('/assets/css/site.css')) ?>">
<?php if ($themeStyle !== null): ?>
    <link rel="stylesheet" href="<?= e($themeStyle) ?>">
<?php endif; ?>
<?php if ($rulesetStyle !== null): ?>
    <link rel="stylesheet" href="<?= e($rulesetStyle) ?>">
<?php endif; ?>
<?php if ($themeSheet !== null): ?>
    <link rel="stylesheet" href="<?= e($themeSheet) ?>">
<?php endif; ?>
    <script src="<?= e(asset('/assets/js/site.js')) ?>" defer></script>
</head>
<body>
<header class="site-header">
    <a class="brand" href="/"><?php if ($logo !== ''): ?><?= $logo ?><?= $img->logoHasName() ? '' : e($gameName) ?><?php else: ?><?= \RealmForge\Core\Images::engineLogo() ?><?= $gameName === \RealmForge\Core\Images::ENGINE_NAME ? '' : e($gameName) ?><?php endif; ?></a>
    <nav>
        <?php if (!empty($gameOpen)): ?>
        <?php foreach ($navLinks as $link): ?>
            <a href="<?= e($link['href']) ?>"<?= $link['external'] ? ' rel="noopener noreferrer"' : '' ?>><?= e($link['label']) ?></a>
        <?php endforeach; ?>
        <?php if ($player !== null): ?>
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
            <?php if (($adminWho ?? null) !== null): ?><span class="muted">(<?= e($adminWho) ?>)</span><?php endif; ?>
            <form method="post" action="/admin/logout" class="inline">
                <?= $csrf->field() ?>
                <button type="submit" class="link">Admin sign-out</button>
            </form>
        <?php elseif (!empty($adminCandidate)): ?>
            <a href="/admin/login">Admin</a>
        <?php endif; ?>
    </nav>
</header>
<main class="page w-<?= e($pageWidth) ?>">
<?php foreach ($playerNotes ?? [] as $n): ?>
    <p class="notice warn" role="status"><a href="<?= e($paths->url('/empire')) ?>"><?= e($n) ?></a></p>
<?php endforeach; ?>
<?php foreach ($announcements as $a): ?>
    <p class="notice announcement" role="note"><?= e($a['message']) ?></p>
<?php endforeach; ?>
<?= $content ?>
</main>
<?php
$footerLang = $lang;
$footerYear = gmdate('Y', ($footerClock ?? new \RealmForge\Core\Clock())->now());
$bar = '<span class="bar" aria-hidden="true">|</span>';
$sourceLink = '<a href="' . e(\RealmForge\Version::SOURCE_URL) . '">' . e($footerLang->t('footer.source')) . '</a>';
$licenceLink = '<a href="' . e(\RealmForge\Version::LICENCE_URL) . '">' . e($footerLang->t('footer.licence')) . '</a>';
?>
<footer class="site-footer">
    <p>
        <?= e(strtr($footerLang->t('footer.version'), ['{version}' => \RealmForge\Version::VERSION])) ?>
        <?= $bar ?>
        <?= e(strtr($footerLang->t('footer.copyright'), ['{year}' => $footerYear])) ?>
        <?= $bar ?>
        <?= strtr(e($footerLang->t('footer.source_licence')), ['{source}' => $sourceLink, '{licence}' => $licenceLink]) ?>
        <?php if (!empty($privacyPage) && $navigation->showsPrivacy()): ?>
        <?= $bar ?>
        <a href="/privacy"><?= e($footerLang->page('privacy')) ?></a>
        <?php endif; ?>
        <?php if (!empty($gameListUrl)): ?>
        <?= $bar ?>
        <a href="<?= e($gameListUrl) ?>" rel="noopener noreferrer"><?= e($footerLang->t('footer.find_games')) ?></a>
        <?php endif; ?>
        <?php foreach ($footerNav as $link): ?>
        <?= $bar ?>
        <a href="<?= e($link['href']) ?>"><?= e($link['label']) ?></a>
        <?php endforeach; ?>
    </p>
</footer>
</body>
</html>
