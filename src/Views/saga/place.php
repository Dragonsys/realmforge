<?php
/**
 * @var ?array $round @var bool $open @var ?array $flash
 * @var array<string,mixed> $character the player's character, described (Saga\Overview::describe())
 * @var array{place:string, for:string, actions:list<string>, exits:list<array{place:string, cost:array<string,int>, may:bool, why:?string}>} $here
 * @var array<string,mixed> $scene what the place offers (Saga\PlaceOffers::of()) and `here`
 * @var array<string,array<string,mixed>> $places the ruleset's places
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
$about = static fn(string $key): ?string => $lang->has("place.$key.about") ? $lang->t("place.$key.about") : null;
$cost = static function (array $spent) use ($lang): string {
    $parts = [];
    foreach ($spent as $budget => $amount) {
        $parts[] = $lang->number($amount) . ' ' . mb_strtolower($lang->name($budget, 'budget'));
    }
    return implode(', ', $parts);
};
$bonus = static function (array $bonuses) use ($lang): string {
    $parts = [];
    foreach ($bonuses as $stat => $amount) {
        $parts[] = sprintf('%+d %s', $amount, $lang->name($stat, 'stat'));
    }
    return implode(', ', $parts);
};
$fight = $scene['fight'];
$shop = $scene['shop'];
$bank = $scene['bank'];
$duel = $scene['duel'];
?>
<section class="card narrow">
    <h1><?= e($lang->name($here['place'], 'place')) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if (!$open): ?><p class="notice error" role="status"><?= e($lang->t('saga.over')) ?></p><?php endif; ?>
    <?php if ($about($here['place']) !== null): ?><p><?= e((string)$about($here['place'])) ?></p><?php endif; ?>
    <?php if ($here['for'] !== 'both'): ?><p class="muted"><?= e($lang->t($here['for'] === 'dead' ? 'saga.for_dead' : 'saga.for_living')) ?></p><?php endif; ?>
    <p class="muted"><?= e($lang->t('saga.you_are', ['name' => $character['name']])) ?>
        <?php foreach ($character['budgets'] as $key => $budget): ?><?= e($lang->name($key, 'budget')) ?>: <?= e($lang->number($budget['left'])) ?>. <?php endforeach; ?></p>
</section>

<?php if ($scene['active'] !== null): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('saga.in_fight')) ?></h2>
        <p><a href="<?= e($paths->url('/fight')) ?>"><?= e($lang->t('saga.back_to_fight')) ?></a></p>
    </section>
<?php endif; ?>

<?php if ($fight !== null): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('saga.fight_here')) ?></h2>
        <?php if ($fight['cost'] !== []): ?><p class="muted"><?= e($lang->t('saga.fight_cost', ['cost' => $cost($fight['cost'])])) ?></p><?php endif; ?>
        <?php if ($fight['why'] !== null): ?><p class="muted"><?= e($lang->t('saga.why_' . $fight['why'])) ?></p><?php endif; ?>
        <ul>
            <?php foreach ($fight['monsters'] as $m): ?>
                <li>
                    <form method="post" action="<?= e($paths->url('/place/fight')) ?>" class="inline">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="monster" value="<?= e($m['monster']) ?>">
                        <button type="submit" class="small" <?= $fight['may'] && $open ? '' : 'disabled' ?>><?= e($lang->t('saga.look_for')) ?></button>
                    </form>
                    <strong><?= e(ucfirst($lang->name($m['monster'], 'monster'))) ?></strong>
                    <span class="muted"><?= e($lang->t('saga.monster_line', ['level' => $m['level'], 'hp' => $m['hp']])) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <form method="post" action="<?= e($paths->url('/place/fight')) ?>">
            <?= $csrf->field() ?>
            <button type="submit" <?= $fight['may'] && $open ? '' : 'disabled' ?>><?= e($lang->t('saga.look_for_any')) ?></button>
        </form>
    </section>
<?php endif; ?>

<?php if ($shop !== null): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('saga.shop')) ?></h2>
        <p class="muted"><?= e($lang->t('saga.gold_in_hand', ['gold' => $character['gold']])) ?></p>
        <div class="table-wrap">
        <table>
            <thead><tr><th><?= e($lang->t('saga.item')) ?></th><th><?= e($lang->t('saga.price')) ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($shop['stock'] as $row): ?>
                <tr>
                    <td><strong><?= e($lang->name($row['item'], 'item')) ?></strong> <span class="muted">(<?= e($lang->name($row['type'], 'itemtype')) ?>)</span>
                        <?php if ($row['bonus'] !== []): ?><br><span class="muted"><?= e($bonus($row['bonus'])) ?></span><?php endif; ?>
                        <?php if ($row['heal'] > 0): ?><br><span class="muted"><?= e($lang->t('saga.heals', ['hp' => $row['heal']])) ?></span><?php endif; ?>
                        <?php if ($row['held'] > 0): ?><br><span class="muted"><?= e($lang->t('saga.you_hold', ['count' => $row['held']])) ?></span><?php endif; ?></td>
                    <td><?= e($lang->number($row['price'])) ?></td>
                    <td>
                        <form method="post" action="<?= e($paths->url('/place/buy')) ?>" class="inline">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="item" value="<?= e($row['item']) ?>">
                            <button type="submit" class="small" <?= $row['may'] && $open ? '' : 'disabled' ?>><?= e($lang->t('saga.buy')) ?></button>
                        </form>
                        <?php if ($row['why'] !== null): ?><span class="muted"><?= e($lang->t('saga.why_' . $row['why'], ['need' => $row['min_level'], 'level' => $row['min_level']])) ?></span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if ($shop['buys'] !== []): ?>
            <h3><?= e($lang->t('saga.shop_buys')) ?></h3>
            <ul>
                <?php foreach ($shop['buys'] as $row): ?>
                    <li>
                        <form method="post" action="<?= e($paths->url('/place/sell')) ?>" class="inline">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="item" value="<?= e($row['item']) ?>">
                            <button type="submit" class="small" <?= $open ? '' : 'disabled' ?>><?= e($lang->t('saga.sell')) ?></button>
                        </form>
                        <strong><?= e($lang->name($row['item'], 'item')) ?></strong>
                        <?php if ($row['quantity'] > 1): ?>&times; <?= e($lang->number($row['quantity'])) ?><?php endif; ?>
                        <span class="muted"><?= e($lang->t('saga.sells_for', ['gold' => $row['worth']])) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($bank !== null): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('saga.bank_counter')) ?></h2>
        <p class="muted"><?= e($lang->t('saga.bank_balance', ['gold' => $bank['gold'], 'bank' => $bank['bank']])) ?></p>
        <?php foreach (['deposit' => 'saga.deposit', 'withdraw' => 'saga.withdraw'] as $way => $label): ?>
            <form method="post" action="<?= e($paths->url('/place/' . $way)) ?>">
                <?= $csrf->field() ?>
                <label for="<?= e($way) ?>"><?= e($lang->t($label)) ?></label>
                <input id="<?= e($way) ?>" name="amount" type="number" min="1" max="<?= e((string)max(1, $way === 'deposit' ? $bank['gold'] : $bank['bank'])) ?>" required>
                <button type="submit" <?= $open ? '' : 'disabled' ?>><?= e($lang->t($label)) ?></button>
            </form>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<?php if ($duel !== null): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('saga.duel_here')) ?></h2>
        <p class="muted"><?= e($lang->t('saga.duel_about')) ?><?= $duel['cost'] !== [] ? ' ' . e($lang->t('saga.fight_cost', ['cost' => $cost($duel['cost'])])) : '' ?></p>
        <?php if ($duel['challengers'] === []): ?>
            <p><?= e($lang->t('saga.no_challengers')) ?></p>
        <?php else: ?>
            <ul>
                <?php foreach ($duel['challengers'] as $row): ?>
                    <li>
                        <form method="post" action="<?= e($paths->url('/place/duel')) ?>" class="inline">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="target" value="<?= e((string)$row['character_id']) ?>">
                            <button type="submit" class="small" <?= $row['why'] === null && $open ? '' : 'disabled' ?>><?= e($lang->t('saga.challenge')) ?></button>
                        </form>
                        <strong><?= e($row['name']) ?></strong> <span class="muted"><?= e($lang->t('saga.level_n', ['level' => $row['level']])) ?></span>
                        <?php if ($row['why'] !== null): ?><span class="muted"><?= e($lang->t('saga.why_' . $row['why'])) ?></span><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>

<section class="card narrow">
    <h2><?= e($lang->t('saga.exits')) ?></h2>
    <?php if ($here['exits'] === []): ?>
        <p><?= e($lang->t('saga.no_exits')) ?></p>
    <?php else: ?>
        <ul>
            <?php foreach ($here['exits'] as $exit): ?>
                <li>
                    <form method="post" action="<?= e($paths->url('/place/move')) ?>" class="inline">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="to" value="<?= e($exit['place']) ?>">
                        <button type="submit" class="small" <?= $exit['may'] && $open && $scene['active'] === null ? '' : 'disabled' ?>><?= e($lang->t('saga.go')) ?></button>
                    </form>
                    <strong><?= e($lang->name($exit['place'], 'place')) ?></strong>
                    <?php if ($exit['cost'] !== []): ?><span class="muted">(<?= e($cost($exit['cost'])) ?>)</span><?php endif; ?>
                    <?php if ($exit['why'] !== null): ?><span class="muted"><?= e($lang->t('saga.why_' . $exit['why'])) ?></span><?php endif; ?>
                    <?php if ($about($exit['place']) !== null): ?><br><span class="muted"><?= e((string)$about($exit['place'])) ?></span><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
