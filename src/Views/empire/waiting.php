<?php
/**
 * A tournament's sign-up window, for a player who has founded an empire.
 * @var ?array $flash @var array $round @var \RealmForge\Engine\Empire $empire @var int $now @var \RealmForge\Core\Lang $lang
 */
?>
<section class="card narrow">
    <h1><?= e($empire->name) ?></h1>
    <?php if ($flash !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <p>Your realm is founded in <?= e($round['name']) ?>, a tournament. It starts <?= e(gmdate('j M Y, H:i', $round['starts_at'])) ?> UTC,
        in <?= e($lang->duration(max(0, $round['starts_at'] - $now))) ?>. Until then nothing runs: your turns, protection and clocks
        begin with the round, and every <?= e($lang->term('empire')) ?> starts equal.</p>
    <p class="muted">See <a href="/round">the round's rules</a>, and the <a href="/rankings"><?= e($lang->term('empires')) ?> signed up</a>.</p>
</section>
