<?php
/**
 * @var array $ruleset @var string $gameName @var bool $playable @var ?array $round @var array $top @var list<string> $hideColumns @var array $titles
 * @var ?array $player @var bool $pending the round has not started yet (a tournament's sign-up) @var \RealmForge\Core\Lang $lang
 * @var \RealmForge\Core\Images $img
 */
?>
<?php $ui->open('home.hero', 'hero'); ?>
    <?= $img->tag('banner', null, 'banner') ?>
    <h1><?= e($gameName) ?></h1>
    <p class="lead"><?= e($ruleset['tagline'] ?? '') ?></p>
    <?php if (!$playable): ?>
        <p class="muted">This realm is being forged. Sign-up opens once the first round is ready.</p>
    <?php elseif ($round === null): ?>
        <p class="muted">No round is running right now. Check back soon.</p>
    <?php else: ?>
        <?php if ($pending): ?>
            <p><?= e($round['name']) ?> opens for sign-up now and starts <?= e(gmdate('j M Y, H:i', $round['starts_at'])) ?> UTC.
                Found your <?= e($lang->term('empire')) ?> before then. <a href="/round">The round's rules</a> explain how it works.</p>
        <?php else: ?>
            <p><?= e($round['name']) ?> ends at <?= e(gmdate('j M Y, H:i', $round['ends_at'])) ?> UTC.</p>
        <?php endif; ?>
        <?php if ($player === null): ?>
            <p><a class="button" href="/signup">Sign up and found <?= e($lang->aTerm('empire')) ?></a> <a class="button secondary" href="/login">Sign in</a></p>
        <?php else: ?>
            <p><a class="button" href="<?= e($paths->url('/empire')) ?>">Go to your <?= e($lang->term('empire')) ?></a></p>
        <?php endif; ?>
    <?php endif; ?>
<?php $ui->close(); ?>

<?php $computerNote = isset($computerNote) ? $computerNote() : null; ?>
<?php if ($computerNote !== null): ?><p class="muted computer-note"><?= e($computerNote) ?></p><?php endif; ?>

<?php $sectionKey = 'home.titles'; include __DIR__ . '/partials/titles.php'; ?>

<?php if ($top !== []): ?>
<?php $ui->open('home.top'); ?>
    <h2>Top <?= e($lang->term('empires')) ?></h2>
    <?php $rows = $top; include __DIR__ . '/partials/ranking_table.php'; ?>
    <p><a href="/rankings">All <?= e(mb_strtolower($lang->page('rankings'))) ?></a> · <a href="/news"><?= e($lang->page('news')) ?></a></p>
<?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('home') ?>
