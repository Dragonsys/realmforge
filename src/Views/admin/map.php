<?php
/**
 * The admin's Map page. @var ?array $round the running round, or null @var ?array<string,mixed> $view the whole map, null without a round
 * @var ?array<string,mixed> $drawing the numbers behind the SVG @var bool $canRegenerate @var string $kind grid, hex or graph
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang @var \RealmForge\Core\Images $img
 */
include __DIR__ . '/nav.php';
?>
<h1>Map</h1>
<?php if ($view === null): ?>
    <p class="muted">No round is running, so there is no map to show.</p>
<?php else: ?>
    <section class="card">
        <p class="muted">The <?= e($kind) ?> map of <?= e($round['name']) ?>: <?= (int)$view['counts']['places'] ?> places, with
            <?= (int)$view['counts']['occupants'] ?> on the map. This is the whole map, whatever a player's fog of war hides from them.</p>
        <?php if ($canRegenerate): ?>
            <form method="post" action="/admin/map/regenerate" class="stack">
                <?= $csrf->field() ?>
                <p class="muted">No empire has been founded in this round yet, so the map may be made again: it is generated anew from the
                    ruleset's settings. Once an empire exists this button is gone.</p>
                <button type="submit">Regenerate the map</button>
            </form>
        <?php else: ?>
            <p class="muted">An empire has been founded in this round, so the map can no longer be made again.</p>
        <?php endif; ?>
    </section>
    <section class="card">
        <?php include dirname(__DIR__) . '/partials/map_svg.php'; ?>
    </section>
    <section class="card">
        <h2>Places</h2>
        <?php include dirname(__DIR__) . '/partials/map_places.php'; ?>
    </section>
<?php endif; ?>
