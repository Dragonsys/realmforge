<?php /** @var ?array $round @var array $rows @var string $sort @var array $titles @var \RealmForge\Core\Lang $lang */ ?>
<h1>Rankings</h1>
<?php if ($round === null): ?>
    <p class="muted">No round is running.</p>
<?php elseif ($rows === []): ?>
    <p class="muted">No empires yet in <?= e($round['name']) ?>.</p>
<?php else: ?>
    <section class="card">
        <h2><?= e($round['name']) ?></h2>
        <?php include __DIR__ . '/partials/ranking_table.php'; ?>
    </section>
    <?php include __DIR__ . '/partials/titles.php'; ?>
<?php endif; ?>
