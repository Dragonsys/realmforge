<?php
/**
 * A tournament's sign-up window, for a player who has founded an empire.
 * @var ?array $flash @var array $round @var \RealmForge\Engine\Empire $empire @var int $now @var \RealmForge\Core\Lang $lang
 */
?>
<section class="card narrow">
    <h1><?= e($empire->name) ?></h1>
    <?php if ($flash !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <p><?= e($lang->t('found.waiting', ['round' => $round['name'], 'starts' => gmdate('j M Y, H:i', $round['starts_at']) . ' UTC',
        'wait' => $lang->duration(max(0, $round['starts_at'] - $now))])) ?></p>
    <p class="muted">See <a href="/round">the round's rules</a>, and the <a href="/rankings"><?= e($lang->term('empires')) ?> signed up</a>.</p>
</section>
