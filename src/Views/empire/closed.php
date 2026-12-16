<?php /** @var ?array $round @var int $now */ $now ??= 0; ?>
<section class="card narrow">
    <h1><?= e($lang->page('your_empire')) ?></h1>
    <?php if ($round === null): ?>
        <p>No round is running right now. Check back soon.</p>
    <?php elseif ($round['starts_at'] > $now): ?>
        <p><?= e($round['name']) ?> starts <?= e(gmdate('j M Y, H:i', $round['starts_at'])) ?> UTC. Check back then.</p>
    <?php else: ?>
        <p>This round is over.</p>
    <?php endif; ?>
</section>
