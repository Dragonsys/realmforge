<?php
/**
 * The markets: the world market's prices, the players' market, and trade deals between two empires.
 *
 * @var \RealmForge\Engine\Empire $empire @var \RealmForge\Rulesets\RulesetInterface $rules @var array $prices
 * @var array<string,array{each:array<string,int>, max:int, short:array<string,int>}> $afford the goods the empire can buy (Engine\Afford)
 * @var ?array $trade @var array $listings @var array $myListings @var array $deals @var ?string $money
 * @var list<array{empire_id:int, name:string}> $others @var list<array{text:string, at:int}> $recent
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang @var \RealmForge\Core\Images $img
 */
include dirname(__DIR__) . '/partials/items.php';
$when = static fn(int $t): string => gmdate('j M H:i', $t) . ' UTC';
$moneyName = $lang->name((string)$money, 'resource');
$s = $empire->state;
$goods = [];
foreach ($rules->resources() as $k => $r) {
    // a resource that says `trade: false` is kept off the markets and out of deals
    if (($r['trade'] ?? true) !== false) {
        $goods[$k] = $lang->name((string)$k, 'resource');
    }
}
// units with `trade: true` are bought, sold and traded like goods
$held = $s->resources;
foreach ($rules->units() as $k => $u) {
    if (($u['trade'] ?? false) === true) {
        $goods[(string)$k] = $lang->name((string)$k, 'unit');
        $held[(string)$k] = $s->units[$k] ?? 0;
    }
}
$tradeable = array_diff_key($goods, [(string)$money => true]);
// the picture beside a good's name: a unit's, or a resource's
$pic = static fn(string $k): string => isset($rules->units()[$k]) ? $img->tag('units', $k) : $img->tag('resources', $k);
$button = static function (string $action, array $fields, string $label, bool $secondary = false) use ($csrf, $paths): string {
    $hidden = '';
    foreach ($fields as $k => $v) {
        $hidden .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    return '<form method="post" action="' . e($paths->url('/empire/act/' . $action)) . '" class="inline">' . $csrf->field()
        . '<input type="hidden" name="back" value="' . e($paths->url('/empire/market')) . '">' . $hidden
        . '<button type="submit" class="small' . ($secondary ? ' secondary' : '') . '">' . e($label) . '</button></form>';
};
?>
<h1><?= e($lang->page('market')) ?></h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>
<?php $offered = array_filter($deals, static fn(array $d): bool => !$d['mine']); ?>
<?php if ($offered !== []): ?>
<?php $ui->open('market.waiting', 'card waiting'); ?>
    <h2>Waiting for your answer</h2>
    <ul>
        <?php foreach ($offered as $d): ?>
            <li><strong><?= e($d['other']) ?></strong> offers <?= e($items($d['gives'], 'resource')) ?> for your
                <?= e($items($d['wants'], 'resource')) ?> (until <?= e($when($d['expires_at'])) ?>)
                <?= $button('accept_deal', ['deal' => $d['deal_id']], 'Accept') ?>
                <?= $button('decline_deal', ['deal' => $d['deal_id']], 'Decline', true) ?></li>
        <?php endforeach; ?>
    </ul>
<?php $ui->close(); ?>
<?php endif; ?>
<?php $sectionKey = 'market.recent'; include dirname(__DIR__) . '/partials/recent.php'; ?>
<p>You have <?= e($lang->number($s->resource((string)$money))) ?> <?= e($moneyName) ?>.</p>

<?php if ($prices !== []): ?>
<?php $ui->open('market.world'); ?>
    <h2>World market</h2>
    <p class="muted">Prices are in <?= e($moneyName) ?> a unit. They rise as stock runs low and fall as it refills.</p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Goods</th><th class="num">In stock</th><th class="num">You have</th><th class="num">Buy at</th><th class="num">Sell at</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($prices as $k => $p): ?>
            <tr>
                <td><?= $pic((string)$k) ?><?= e($goods[$k] ?? $k) ?></td>
                <td class="num"><?= e($lang->number($p['stock'])) ?> / <?= e($lang->number($p['max_stock'])) ?></td>
                <td class="num"><?= e($lang->number($s->resource($k))) ?></td>
                <td class="num"><?= e($lang->number($p['buy'])) ?></td>
                <td class="num"><?= $p['sell'] > 0 ? e($lang->number($p['sell'])) : '<span class="muted">not bought</span>' ?></td>
                <td>
                    <form method="post" action="<?= e($paths->url('/empire/act/market_buy')) ?>" class="row">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="back" value="<?= e($paths->url('/empire/market')) ?>">
                        <input type="hidden" name="resource" value="<?= e($k) ?>">
                        <input name="amount" type="number" min="1" value="1" aria-label="How much <?= e($goods[$k] ?? $k) ?> to buy">
                        <button type="submit" class="small">Buy</button><?php $a = $afford[$k] ?? null; if ($a !== null && $a['max'] > 0): ?>
                            <button type="button" class="fill" data-fill="amount" data-value="<?= e($a['max']) ?>"><?= e($lang->t('afford.max', ['n' => $lang->number($a['max'])])) ?></button>
                        <?php elseif ($a !== null && $a['short'] !== []): ?>
                            <span class="short"><?= e($lang->t('afford.short', ['list' => $lang->number(array_sum($a['short'])) . ' ' . $moneyName])) ?></span>
                        <?php endif; ?>
                    </form>
                    <?php if ($p['sell'] > 0): ?>
                        <form method="post" action="<?= e($paths->url('/empire/act/market_sell')) ?>" class="row">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="back" value="<?= e($paths->url('/empire/market')) ?>">
                            <input type="hidden" name="resource" value="<?= e($k) ?>">
                            <input name="amount" type="number" min="1" value="1" aria-label="How much <?= e($goods[$k] ?? $k) ?> to sell">
                            <button type="submit" class="small secondary">Sell</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($trade !== null): ?>
<?php $ui->open('market.players'); ?>
    <h2>Players' market</h2>
    <p class="muted">Listings stay up for <?= e($trade['listing_hours']) ?> hours; you may have <?= e($trade['max_listings']) ?> at a time.
        The seller pays a fee of <?= e(round($trade['fee'] * 100)) ?>%.<?= $trade['withdraw'] ? '' : ' A listing stays up until it sells or runs out.' ?></p>
    <?php if ($listings === []): ?>
        <p>Nothing is for sale.</p>
    <?php else: ?>
        <div class="table-wrap">
        <table>
            <thead><tr><th>Seller</th><th>Goods</th><th class="num">Amount</th><th class="num">Price each</th><th>Until</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($listings as $l): ?>
                <tr>
                    <td><?= e($l['seller']) ?></td><td><?= $pic((string)$l['resource']) ?><?= e($goods[$l['resource']] ?? $l['resource']) ?></td>
                    <td class="num"><?= e($lang->number($l['amount'])) ?></td><td class="num"><?= e($lang->number($l['price'])) ?></td>
                    <td><?= e($when($l['expires_at'])) ?></td>
                    <td>
                        <?php if ($l['seller_id'] === $empire->id): ?>
                            <?= $trade['withdraw'] ? $button('cancel_listing', ['order' => $l['order_id']], 'Take down', true) : '<span class="muted">yours</span>' ?>
                        <?php else: ?>
                            <form method="post" action="<?= e($paths->url('/empire/act/buy_listing')) ?>" class="row">
                                <?= $csrf->field() ?>
                                <input type="hidden" name="back" value="<?= e($paths->url('/empire/market')) ?>">
                                <input type="hidden" name="order" value="<?= e($l['order_id']) ?>">
                                <input name="amount" type="number" min="1" max="<?= e($l['amount']) ?>" value="<?= e($l['amount']) ?>" aria-label="How much to buy">
                                <button type="submit" class="small">Buy</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
    <?php if ($tradeable !== []): ?>
        <form method="post" action="<?= e($paths->url('/empire/act/list_goods')) ?>" class="row">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire/market')) ?>">
            <label for="list-resource">Sell</label>
            <select id="list-resource" name="resource">
                <?php foreach ($tradeable as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
            </select>
            <label for="list-amount">amount</label>
            <input id="list-amount" name="amount" type="number" min="1" value="1">
            <label for="list-price">at <?= e($moneyName) ?> each</label>
            <input id="list-price" name="price" type="number" min="1" value="1">
            <button type="submit" class="small">List</button>
        </form>
    <?php endif; ?>
<?php $ui->close(); ?>

<?php $ui->open('market.deals'); ?>
    <h2>Trade deals</h2>
    <p class="muted">Offer goods for goods to one <?= e($lang->term('empire')) ?>. What you give is held until the deal is taken, declined or runs
        out after <?= e($trade['deal_hours']) ?> hours. You may have <?= e($trade['max_deals']) ?> offers out at a time.</p>
    <?php $sent = array_filter($deals, static fn(array $d): bool => $d['mine']); ?>
    <?php if ($sent !== []): ?>
        <h3>Your offers</h3>
        <div class="table-wrap">
        <table>
            <thead><tr><th>To</th><th>You give</th><th>You get</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($sent as $d): ?>
                <tr>
                    <td><?= e($d['other']) ?></td>
                    <td><?= e($items($d['gives'], 'resource')) ?></td>
                    <td><?= e($items($d['wants'], 'resource')) ?></td>
                    <td>waiting for their answer, until <?= e($when($d['expires_at'])) ?></td>
                    <td><?= $button('withdraw_deal', ['deal' => $d['deal_id']], 'Withdraw', true) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
    <?php if ($others !== []): ?>
        <form method="post" action="<?= e($paths->url('/empire/act/offer_deal')) ?>" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire/market')) ?>">
            <?php $name = 'target'; $id = 'deal-target'; $label = 'Offer to'; $optional = false; $options = $others; include dirname(__DIR__) . '/partials/empire_select.php'; ?>
            <fieldset>
                <legend>You give</legend>
                <?php $group = 'gives'; $labels = $goods; $have = $held; $prefix = 'deal'; include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
            <fieldset>
                <legend>You want</legend>
                <?php $group = 'wants'; $have = []; include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
            <button type="submit">Offer the deal</button>
        </form>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('market') ?>
