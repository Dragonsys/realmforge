<?php
/**
 * The navigation page of a Traders game: the ways out of the sector, the course plotter and autopilot, free flight and the scans.
 * @var ?array $round @var bool $open @var ?array $flash
 * @var array<string,mixed> $ship the player's ship, described (Traders\Overview::describe())
 * @var string $to the sector the plotter was asked about @var ?array<string,mixed> $plot the plotted course (Traders\TravelService::plot())
 * @var ?string $problem why there is no course @var ?array<string,mixed> $scan what the last scan found (Traders\ScanService)
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
$zone = static fn(string $key): string => $lang->name($key, 'terrain');
$canAct = $open;
?>
<section class="card narrow">
    <h1><?= e($lang->page('navigate')) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if (!$open): ?><p class="notice error" role="status"><?= e($lang->t('traders.over')) ?></p><?php endif; ?>
    <p><?= e($lang->t('traders.you_are_in', ['sector' => $ship['sector']['name'], 'zone' => $zone($ship['sector']['zone'])])) ?>
        <?= e($lang->t('traders.turns_held', ['turns' => $lang->number($ship['turns']['held']), 'max' => $lang->number($ship['turns']['max'])])) ?></p>
    <h2><?= e($lang->t('traders.ways_out')) ?></h2>
    <?php if ($ship['links'] === []): ?>
        <p><?= e($lang->t('traders.no_ways_out')) ?></p>
    <?php else: ?>
        <ul>
            <?php foreach ($ship['links'] as $link): ?>
                <li>
                    <form method="post" action="<?= e($paths->url('/navigate/move')) ?>" class="inline">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="to" value="<?= e((string)$link['sector']) ?>">
                        <button type="submit" class="small" <?= $canAct ? '' : 'disabled' ?>><?= e($lang->t('traders.jump')) ?></button>
                    </form>
                    <strong><?= e($link['name']) ?></strong> <span class="muted">(<?= e($zone($link['zone'])) ?>)</span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section class="card narrow">
    <h2><?= e($lang->t('traders.plotter')) ?></h2>
    <p class="muted"><?= e($lang->t('traders.plotter_about', ['max' => $ship['max_jumps']])) ?></p>
    <form method="get" action="<?= e($paths->url('/navigate')) ?>">
        <label for="plot_to"><?= e($lang->t('traders.destination')) ?></label>
        <input id="plot_to" name="to" type="number" min="1" value="<?= e($to) ?>" required>
        <button type="submit"><?= e($lang->t('traders.plot')) ?></button>
    </form>
    <?php if ($problem !== null): ?>
        <p class="notice error" role="status"><?= e($problem) ?></p>
    <?php elseif ($plot !== null): ?>
        <p><?= e($lang->t('traders.course', ['jumps' => $plot['jumps'], 'turns' => $lang->number($plot['turns']), 'have' => $lang->number($plot['have'])])) ?></p>
        <ol>
            <?php foreach ($plot['route'] as $step): ?>
                <li><?= e($step['name']) ?> <span class="muted">(<?= e($zone($step['zone'])) ?>)</span></li>
            <?php endforeach; ?>
        </ol>
        <?php if (!$plot['enough']): ?><p class="muted"><?= e($lang->t('traders.course_short')) ?></p><?php endif; ?>
        <form method="post" action="<?= e($paths->url('/navigate/autopilot')) ?>">
            <?= $csrf->field() ?>
            <input type="hidden" name="to" value="<?= e((string)$plot['to']) ?>">
            <button type="submit" <?= $canAct ? '' : 'disabled' ?>><?= e($lang->t('traders.autopilot')) ?></button>
        </form>
    <?php endif; ?>
</section>

<?php if ($ship['free_flight']): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('traders.free_flight')) ?></h2>
        <p class="muted"><?= e($lang->t('traders.free_flight_about')) ?></p>
        <form method="post" action="<?= e($paths->url('/navigate/fly')) ?>">
            <?= $csrf->field() ?>
            <label for="fly_to"><?= e($lang->t('traders.destination')) ?></label>
            <input id="fly_to" name="to" type="number" min="1" required>
            <button type="submit" <?= $canAct ? '' : 'disabled' ?>><?= e($lang->t('traders.fly')) ?></button>
        </form>
    </section>
<?php endif; ?>

<section class="card narrow">
    <h2><?= e($lang->t('traders.scans')) ?></h2>
    <form method="post" action="<?= e($paths->url('/navigate/scan')) ?>" class="inline">
        <?= $csrf->field() ?>
        <button type="submit" class="small" <?= $canAct ? '' : 'disabled' ?>><?= e($lang->t('traders.local_scan')) ?></button>
    </form>
    <span class="muted"><?= e($lang->t('traders.local_scan_about')) ?></span>
    <?php if ($ship['long_range_scan']): ?>
        <form method="post" action="<?= e($paths->url('/navigate/longscan')) ?>" class="inline">
            <?= $csrf->field() ?>
            <button type="submit" class="small" <?= $canAct ? '' : 'disabled' ?>><?= e($lang->t('traders.long_scan')) ?></button>
        </form>
        <span class="muted"><?= e($lang->t('traders.long_scan_about')) ?></span>
    <?php endif; ?>
    <?php if ($scan !== null && $scan['kind'] === 'local'): ?>
        <h3><?= e($lang->t('traders.scan_of', ['sector' => $scan['sector']['name']])) ?></h3>
        <p><?= e($lang->t('traders.scan_links', ['links' => implode(', ', array_column($scan['links'], 'name'))])) ?></p>
        <p><?= $scan['ships'] === [] ? e($lang->t('traders.scan_alone')) : e($lang->t('traders.scan_ships', ['ships' => implode(', ', array_column($scan['ships'], 'name'))])) ?></p>
    <?php elseif ($scan !== null): ?>
        <h3><?= e($lang->t('traders.scan_around', ['reach' => $scan['reach']])) ?></h3>
        <div class="table-wrap">
        <table>
            <thead><tr><th><?= e($lang->t('traders.sector')) ?></th><th><?= e($lang->t('traders.zone')) ?></th><th class="num"><?= e($lang->t('traders.jumps_away')) ?></th><th class="num"><?= e($lang->t('traders.links')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($scan['sectors'] as $row): ?>
                <tr>
                    <td><?= e($row['name']) ?></td>
                    <td><?= e($zone($row['zone'])) ?></td>
                    <td class="num"><?= e((string)$row['jumps']) ?></td>
                    <td class="num"><?= e((string)$row['links']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</section>
