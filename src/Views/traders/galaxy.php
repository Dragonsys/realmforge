<?php
/**
 * The galaxy page of a Traders game: how big the round's universe is and how its zones divide it, a way to find a sector, and the form
 * that signs a player up with a ship (or, with one, where it is).
 * @var ?array $round the running round, or null @var bool $open @var ?array $flash
 * @var ?array{sectors:int, links:int, zones:array<string,int>, radius:int} $summary the round's universe, or null when it has none
 * @var list<\RealmForge\Traders\Zone> $zones @var ?array<string,mixed> $ship the player's ship, described (Traders\Overview::describe()), or null
 * @var ?array{day:int, hundredths:int, text:string} $gsd @var bool $canJoin
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
?>
<section class="card narrow">
    <h1><?= e($lang->page('galaxy')) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
<?php if ($round === null): ?>
    <p class="muted"><?= e($lang->t('traders.none')) ?></p>
<?php elseif ($summary === null): ?>
    <p class="muted"><?= e($lang->t('traders.no_universe')) ?></p>
<?php else: ?>
    <h2><?= e($round['name']) ?></h2>
    <?php if ($gsd !== null): ?><p class="muted"><?= e($lang->t('traders.gsd_is', ['date' => $gsd['text']])) ?></p><?php endif; ?>
    <?php if (!$open): ?><p class="notice error" role="status"><?= e($lang->t('traders.over')) ?></p><?php endif; ?>
    <p><?= e($lang->t('traders.summary', ['sectors' => $lang->number($summary['sectors']), 'links' => $lang->number($summary['links']),
        'radius' => $lang->number($summary['radius'])])) ?></p>
    <dl class="facts">
        <?php foreach ($zones as $zone): ?>
            <dt><?= e($lang->name($zone->value, 'terrain')) ?></dt>
            <dd><?= e($lang->t('traders.sectors', ['n' => $lang->number($summary['zones'][$zone->value] ?? 0)])) ?></dd>
        <?php endforeach; ?>
    </dl>
    <p><a href="/map"><?= e($lang->t('traders.open_map')) ?></a></p>
    <form method="get" action="/map" class="inline">
        <label for="find_sector"><?= e($lang->t('traders.find_sector')) ?></label>
        <input id="find_sector" name="place" type="number" min="1" max="<?= e((string)$summary['sectors']) ?>" required>
        <button type="submit" class="small"><?= e($lang->t('traders.find')) ?></button>
    </form>
    <?php if ($ship !== null): ?>
        <p><a href="/map?place=<?= e((string)$ship['sector']['sector']) ?>"><?= e($lang->t('traders.home_sector', ['sector' => $ship['sector']['name']])) ?></a></p>
    <?php endif; ?>
<?php endif; ?>
</section>

<?php if ($ship !== null): ?>
    <section class="card narrow">
        <h2><?= e($ship['name']) ?></h2>
        <p><?= e($lang->t('traders.you_are_in', ['sector' => $ship['sector']['name'], 'zone' => $lang->name($ship['sector']['zone'], 'terrain')])) ?>
            <?= e($lang->t('traders.turns_held', ['turns' => $lang->number($ship['turns']['held']), 'max' => $lang->number($ship['turns']['max'])])) ?></p>
        <p><a href="<?= e($paths->url('/ship')) ?>"><?= e($lang->page('ship')) ?></a> &middot; <a href="<?= e($paths->url('/navigate')) ?>"><?= e($lang->page('navigate')) ?></a></p>
    </section>
<?php elseif ($canJoin): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('traders.sign_up')) ?></h2>
        <p class="muted"><?= e($lang->t('traders.no_ship')) ?></p>
        <form method="post" action="<?= e($paths->url('/galaxy/join')) ?>">
            <?= $csrf->field() ?>
            <label for="ship_name"><?= e($lang->t('traders.ship_name')) ?></label>
            <input id="ship_name" name="name" type="text" required minlength="3" maxlength="32" autocomplete="off">
            <button type="submit"><?= e($lang->t('traders.launch')) ?></button>
        </form>
    </section>
<?php endif; ?>
