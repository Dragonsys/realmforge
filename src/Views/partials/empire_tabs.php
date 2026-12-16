<?php
/**
 * The empire pages' tabs, with how many things wait on each, and the outcome of the last action.
 * @var array<string,string> $tabs path => label @var array<string,int> $counts path => waiting
 * @var ?array $flash
 */
$here = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
$waiting = ['/messages' => 'unread messages', '/empire/market' => 'trade deals waiting for your answer',
    '/empire/diplomacy' => 'invitations and ' . $lang->term('treaty') . ' offers waiting for your answer',
    '/empire/offers' => 'offers waiting for your answer'];
?>
<?php if (isset($tabs)): ?>
<nav class="tabs" aria-label="<?= e($lang->page('your_empire')) ?>">
    <?php foreach ($tabs as $href => $label): ?>
        <?php $n = $counts[$href] ?? 0; ?>
        <a href="<?= e($href) ?>"<?= $here === $href ? ' aria-current="page"' : '' ?>><?= e($label) ?><?php if ($n > 0): ?> <span class="badge" title="<?= e($n . ' ' . ($waiting[$href] ?? '')) ?>"><?= e($n) ?></span><?php endif; ?></a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>
<?php if (($flash ?? null) !== null): ?>
    <p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p>
<?php endif; ?>
