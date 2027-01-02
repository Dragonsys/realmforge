<?php
/**
 * The admin's Universe page of a Traders game. @var ?array $round the running round, or null
 * @var ?array{sectors:int, links:int, zones:array<string,int>, radius:int} $summary the round's universe, or null when it has none
 * @var bool $canRegenerate @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang
 */
include __DIR__ . '/nav.php';
?>
<h1>Universe</h1>
<?php if ($round === null): ?>
    <p class="muted">No round is running, so there is no universe.</p>
<?php elseif ($summary === null): ?>
    <section class="card">
        <p class="muted"><?= e($round['name']) ?> has no universe yet. It is made when a round starts, so this is a round that began before the
            ruleset had one.</p>
        <form method="post" action="/admin/universe/create" class="stack">
            <?= $csrf->field() ?>
            <p class="muted">The universe is made from the ruleset's settings, in one step, and the change is written in the admin log.</p>
            <button type="submit">Make the universe</button>
        </form>
    </section>
<?php else: ?>
    <section class="card">
        <h2><?= e($round['name']) ?></h2>
        <dl class="facts">
            <dt>Sectors</dt><dd><?= e($lang->number($summary['sectors'])) ?></dd>
            <dt>Warp links</dt><dd><?= e($lang->number($summary['links'])) ?></dd>
            <dt>Radius</dt><dd><?= e($lang->number($summary['radius'])) ?> light-years</dd>
            <?php foreach ($summary['zones'] as $zone => $count): ?>
                <dt><?= e($lang->name($zone, 'terrain')) ?></dt><dd><?= e($lang->number($count)) ?> sectors</dd>
            <?php endforeach; ?>
        </dl>
        <p><a href="/admin/map">The whole universe on the map</a></p>
        <?php if ($canRegenerate): ?>
            <form method="post" action="/admin/universe/regenerate" class="stack">
                <?= $csrf->field() ?>
                <p class="muted">No ship has joined this round yet, so you can still make the universe again from the ruleset's settings. Its
                    sectors, links and zones are thrown away and new ones made in their place, in one step, and the change is written in the admin
                    log. The button goes away once a ship exists.</p>
                <button type="submit">Make the universe again</button>
            </form>
        <?php else: ?>
            <p class="muted">A ship has joined this round, so the universe can no longer be made again.</p>
        <?php endif; ?>
    </section>
<?php endif; ?>
