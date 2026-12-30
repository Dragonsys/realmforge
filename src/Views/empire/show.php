<?php
/**
 * The empire page: its state and a form for every action.
 *
 * @var \RealmForge\Engine\Empire $empire @var \RealmForge\Rulesets\RulesetInterface $rules @var int $protected
 * @var array $buildable @var array $trainable @var array<string,int> $supply units left in the round's daily supply @var array $turnCosts @var array $releasable @var int $maxAtOnce
 * @var ?array $market @var ?array{total:int, types:array<string,int>} $freeLand acres no building uses (rulesets with acres)
 * @var ?array<string,int> $pools the round pools' amounts (rulesets with pools) @var array<string,array> $poolDefs
 * @var array $news @var ?string $money @var ?array $flash @var array $report @var array $round
 * @var list<string> $night what the nightly runs did since the last visit
 * @var ?array{max:int, warn_at:int, near:bool, full:bool, full_in:int} $turnsCap stored turns against the cap (null when
 *     the turn model banks none) @var bool $reminder whether the player gets the turns reminder in their inbox
 * @var array{buildings:array<string,array{each:array<string,int>, max:int, short:array<string,int>}>,
 *     units:array<string,array{each:array<string,int>, max:int, short:array<string,int>}>,
 *     land:?array{each:array<string,int>, max:int, short:array<string,int>}} $afford what the empire can afford (Engine\Afford)
 * @var array{totals:array<string,float>, sources:list<array<string,mixed>>} $bonuses @var int $now
 * @var ?array{unit:string, left:int, per_day:int, resets_at:int, shows_at:?int} $clock the daily clock (null without one)
 * @var bool $banks whether unspent turns are kept (false: a clock whose turns are lost at the refill) @var bool $ticks
 * whether spending a turn runs an economy tick (false: the economy runs in the nightly run)
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang @var \RealmForge\Core\Images $img
 */
$s = $empire->state;
$fmt = static fn(int $n): string => \RealmForge\Engine\DayClock::format($clock['unit'] ?? 'turns', $n);
$cost = static function (array $price) use ($lang): string {
    $parts = [];
    foreach ($price as $k => $v) {
        $parts[] = $lang->number($v) . ' ' . $lang->name($k, 'resource');
    }
    return $parts === [] ? 'free' : implode(', ', $parts);
};
// what the empire can afford: an "up to" button that fills in the amount, or what it lacks for one
$canAfford = static function (?array $a, string $field) use ($lang, $cost): string {
    if ($a === null) {
        return '';
    }
    if ($a['max'] > 0) {
        return ' <button type="button" class="fill" data-fill="' . e($field) . '" data-value="' . e($a['max']) . '">'
            . e($lang->t('afford.max', ['n' => $lang->number($a['max'])])) . '</button>';
    }
    return $a['short'] === [] ? '' : ' <span class="short">' . e($lang->t('afford.short', ['list' => $cost($a['short'])])) . '</span>';
};
$tax = $rules->population()['tax_rate'] ?? null;
$meters = $rules->meters();
$settings = $rules->empireSettings();
$kind = static fn(string $k): string => isset($rules->units()[$k]) ? 'unit' : 'resource';
$settleable = array_keys(array_filter($rules->landTypes(), static fn(array $t): bool => $t['settle'] ?? true));
?>
<h1><?= e($empire->name) ?></h1>

<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>
<?php if (($night ?? []) !== []): ?>
    <?php $ui->open('empire.since', 'card report'); ?>
        <h2>Since your last visit</h2>
        <ul><?php foreach ($night as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
    <?php $ui->close(); ?>
<?php endif; ?>
<?php if ($report !== []): ?>
    <?php $ui->open('empire.report', 'card report'); ?>
        <h2>Turn report</h2>
        <ul><?php foreach ($report as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
    <?php $ui->close(); ?>
<?php endif; ?>

<?php $ui->open('empire.overview'); ?>
    <h2>Overview</h2>
    <dl class="facts">
        <dt>Turns</dt><dd><?php if ($clock === null): ?><?= e($lang->number($empire->turns)) ?> of <?= e($lang->number($turnsCap['max'] ?? $rules->pace()['max_turns'] ?? 0)) ?> (spent <?= e($lang->number($empire->turnsUsed)) ?>)
            <?php elseif ($banks): ?><?= e($fmt($empire->turns)) ?> of <?= e($fmt((int)($turnsCap['max'] ?? $rules->pace()['max_turns']))) ?> (spent <?= e($fmt($empire->turnsUsed)) ?>)
            <?php else: ?><?= e($fmt($empire->turns)) ?> left today of <?= e($fmt($clock['per_day'])) ?> (used <?= e($fmt(max(0, $clock['per_day'] - $empire->turns))) ?>)
            <?php endif; ?>
            <?php if ($clock !== null): ?>
                <br><span class="muted"><?= $banks ? 'Next ' . e($fmt($clock['per_day'])) : 'A new day' ?> in <?= e($lang->span(max(0, $clock['resets_at'] - $now))) ?>
                    (<?= e(gmdate('H:i', $clock['resets_at'])) ?> UTC).</span>
                <?php if ($clock['shows_at'] !== null): ?><br><span class="muted">In the story it is <?= e(\RealmForge\Engine\DayClock::storyTime($clock['shows_at'])) ?>.</span><?php endif; ?>
            <?php endif; ?>
            <?php if ($turnsCap !== null): ?>
                <br><span class="<?= $turnsCap['full'] ? 'warn' : ($turnsCap['near'] ? 'warn' : 'muted') ?>"><?= $turnsCap['full']
                    ? 'Full: new turns are being lost.' : 'Full in ' . e($lang->span($turnsCap['full_in'])) . '.' ?></span>
                <form method="post" action="<?= e($paths->url('/empire/act/turns_reminder')) ?>" class="inline">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
                    <input type="hidden" name="on" value="<?= $reminder ? '0' : '1' ?>">
                    <button type="submit" class="link"><?= $reminder ? 'Stop the inbox reminder' : 'Remind me in my inbox when nearly full' ?></button>
                </form>
            <?php endif; ?></dd>
        <dt>Protection</dt><dd><?= $protected > 0 ? (($clock === null) ? e($lang->number($protected)) . ' more turns' : e($fmt($protected)) . ' more') : 'over' ?>
            <?php if ($protected > 0 && $rules->combat()['leave_protection']): ?>
                <form method="post" action="<?= e($paths->url('/empire/act/leave_protection')) ?>" class="inline">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
                    <button type="submit" class="small secondary">Leave protection now</button>
                </form>
            <?php endif; ?></dd>
        <?php if ($s->race !== null): ?><dt>Race</dt><dd><?= $img->tag('races', $s->race) ?><?= e($lang->name($s->race, 'race')) ?></dd><?php endif; ?>
        <?php if ($tax !== null): ?><dt>Population</dt><dd><?= e($lang->number($s->population)) ?></dd><?php endif; ?>
        <dt><?= e($lang->term('land', true)) ?></dt><dd><?= e($lang->counted($s->totalLand(), 'acre')) ?></dd>
        <?php if ($rules->unrestLevels() !== []): ?><dt>Mood</dt><dd><?= e($lang->name($s->unrest, 'level')) ?></dd><?php endif; ?>
        <?php foreach ($meters as $k => $m): ?>
            <dt><?= e($lang->name($k, 'meter')) ?></dt><dd><?= e($lang->number(round($s->meters[$k] ?? $m['start'], 1))) ?> of <?= e($lang->number($m['max'])) ?></dd>
        <?php endforeach; ?>
        <dt>Score</dt><dd><?= e($lang->number($empire->score)) ?></dd>
        <?php if ($empire->networth > 0): ?><dt>Net worth</dt><dd><?= e($lang->number($empire->networth)) ?></dd><?php endif; ?>
        <?php foreach ($empire->columns as $k => $v): ?><dt><?= e($lang->name((string)$k, 'ranking')) ?></dt><dd><?= e($lang->number($v)) ?></dd><?php endforeach; ?>
    </dl>
    <?php if ($tax !== null): ?>
    <form method="post" action="<?= e($paths->url('/empire/tax')) ?>" class="row">
        <?= $csrf->field() ?>
        <label for="rate">Tax rate (<?= e($tax['min']) ?>-<?= e($tax['max']) ?>%)</label>
        <input id="rate" name="rate" type="number" min="<?= e($tax['min']) ?>" max="<?= e($tax['max']) ?>" value="<?= e($s->taxRate) ?>">
        <button type="submit" class="small">Set</button>
    </form>
    <?php endif; ?>
<?php $ui->close(); ?>

<?php if ($settings !== []): ?>
<?php $ui->open('empire.settings'); ?>
    <h2>Settings</h2>
    <?php foreach ($settings as $key => $def): $value = $rules->setting($s, $key); ?>
        <form method="post" action="<?= e($paths->url('/empire/act/set_setting')) ?>" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
            <input type="hidden" name="setting" value="<?= e($key) ?>">
            <h3><?= e($lang->name($key, 'setting')) ?></h3>
            <?php if ($def['kind'] === 'shares'): ?>
                <?php foreach ($def['targets'] as $t): ?>
                    <label for="set-<?= e($key . '-' . $t) ?>"><?= e($lang->name((string)$t, $kind((string)$t))) ?> (%)</label>
                    <input id="set-<?= e($key . '-' . $t) ?>" name="value[<?= e((string)$t) ?>]" type="number" min="0" max="100" value="<?= e((int)($value[$t] ?? 0)) ?>">
                <?php endforeach; ?>
                <p class="muted">The rest, <?= e(max(0, 100 - array_sum($value))) ?>% now, goes to <?= e($lang->name((string)$def['rest'], $kind((string)$def['rest']))) ?>.</p>
                <button type="submit" class="small">Set</button>
            <?php elseif ($def['kind'] === 'rate'): ?>
                <label for="set-<?= e($key) ?>"><?= e($def['min']) ?> to <?= e($def['max']) ?></label>
                <input id="set-<?= e($key) ?>" name="value" type="number" min="<?= e($def['min']) ?>" max="<?= e($def['max']) ?>" value="<?= e((int)$value) ?>">
                <button type="submit" class="small">Set</button>
            <?php elseif ($value !== null): ?>
                <p>You chose <?= e($lang->name((string)$value, 'option')) ?>, for good.</p>
            <?php else: ?>
                <label for="set-<?= e($key) ?>">Choose once, for good</label>
                <select id="set-<?= e($key) ?>" name="value" required>
                    <?php foreach (array_keys($def['options']) as $o): ?><option value="<?= e((string)$o) ?>"><?= e($lang->name((string)$o, 'option')) ?></option><?php endforeach; ?>
                </select>
                <button type="submit" class="small">Choose</button>
            <?php endif; ?>
        </form>
    <?php endforeach; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($s->unsettled > 0 && $settleable !== []): ?>
<?php $ui->open('empire.settle'); ?>
    <h2><?= e($lang->term('land', true)) ?> to settle</h2>
    <p><?= e($lang->counted($s->unsettled, 'acre')) ?> <?= $s->unsettled === 1 ? 'waits for you to give it a type' : 'wait for you to give them a type' ?>.</p>
    <form method="post" action="<?= e($paths->url('/empire/act/settle')) ?>" class="stack">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
        <?php foreach ($settleable as $t): ?>
            <label for="settle-<?= e((string)$t) ?>"><?= $img->tag('land_types', (string)$t) ?><?= e($lang->name((string)$t, 'land_type')) ?></label>
            <input id="settle-<?= e((string)$t) ?>" name="land[<?= e((string)$t) ?>]" type="number" min="0" max="<?= e($s->unsettled) ?>" value="0">
        <?php endforeach; ?>
        <button type="submit">Settle</button>
    </form>
<?php $ui->close(); ?>
<?php endif; ?>

<?php $ui->open('empire.stores'); ?>
    <h2>Stores</h2>
    <div class="table-wrap">
    <table>
        <tbody>
        <?php foreach ($rules->resources() as $k => $def): ?>
            <tr><th><?= $img->tag('resources', $k) ?><?= e($lang->name($k, 'resource')) ?></th><td class="num"><?= e($lang->number($s->resource($k))) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php $ui->close(); ?>
<?php if ($pools !== null): ?>
<?php $ui->open('empire.pools'); ?>
    <h2><?= e($lang->page('round')) ?> pools</h2>
    <div class="table-wrap">
    <table>
        <tbody>
        <?php foreach ($pools as $k => $n): ?>
            <tr><th><?= e($lang->name($k, 'pool')) ?></th>
                <td class="num"><?= $img->tag('resources', (string)$poolDefs[$k]['resource']) ?><?= e($lang->number($n)) ?> <?= e($lang->name((string)$poolDefs[$k]['resource'], 'resource')) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($rules->turnModel() === \RealmForge\Rulesets\TurnModel::ContinuousWithActions): ?>
<?php $ui->open('empire.turns'); ?>
    <h2>Turns</h2>
    <p>Your economy runs on its own. Your turns pay for attacks, covert ops and expeditions on the
        <a href="<?= e($paths->url('/empire/war')) ?>"><?= e($lang->page('war')) ?></a> page.</p>
<?php $ui->close(); ?>
<?php elseif ($rules->turnModel() === \RealmForge\Rulesets\TurnModel::WorldCalendar): ?>
<?php $ui->open('empire.turns'); ?>
    <h2>Your days</h2>
    <p>Every in-game day plays your planned actions, or plays itself. Plan the coming days on the
        <a href="<?= e($paths->url('/empire/plans')) ?>"><?= e($lang->page('plans')) ?></a> page.</p>
<?php $ui->close(); ?>
<?php elseif (!$ticks): ?>
<?php $ui->open('empire.turns'); ?>
    <h2>Your turns</h2>
    <p>Spending a turn does not run your economy here. It runs at the nightly run (<?= e(sprintf('%02d:00', (int)$rules->nightlyHour())) ?>
        UTC). Your turns pay for attacks, covert ops and actions.</p>
<?php $ui->close(); ?>
<?php else: ?>
<?php $ui->open('empire.turns'); ?>
    <h2>Spend turns</h2>
    <form method="post" action="<?= e($paths->url('/empire/turns')) ?>" class="row">
        <?= $csrf->field() ?>
        <label for="action">Focus</label>
        <select id="action" name="action">
            <option value="">No focus (<?= e($fmt(1)) ?>)</option>
            <?php foreach ($turnCosts as $a => $turns): ?>
                <?php $price = $rules->actions()[$a]['cost'] ?? []; ?>
                <option value="<?= e($a) ?>"><?= e($lang->name($a, 'action')) ?> (<?= e($fmt($turns)) ?><?= $price === [] ? '' : ', ' . e($cost($price)) ?>)</option>
            <?php endforeach; ?>
        </select>
        <label for="times">Times</label>
        <input id="times" name="times" type="number" min="1" max="<?= e($maxAtOnce) ?>" value="1">
        <button type="submit" class="small"<?= $empire->turns < 1 ? ' disabled' : '' ?>>Go</button>
    </form>
<?php $ui->close(); ?>
<?php endif; ?>

<?php include dirname(__DIR__) . '/partials/bonuses.php'; ?>

<?php $ui->open('empire.land'); ?>
    <h2><?= e($lang->term('land', true)) ?></h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Type</th><th class="num"><?= e($lang->term('acres', true)) ?></th></tr></thead>
        <tbody>
        <?php foreach ($rules->landTypes() as $k => $def): ?>
            <tr><td><?= $img->tag('land_types', $k) ?><?= e($lang->name($k, 'land_type')) ?></td><td class="num"><?= e($lang->number($s->land[$k] ?? 0)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($market !== null): ?>
        <h3><?= e($lang->term('land', true)) ?> market</h3>
        <p>
            <?= e($lang->counted($market['stock'], 'acre')) ?> for sale at <?= e($lang->number($market['price'])) ?>
            <?= e($lang->name((string)$money, 'resource')) ?> each. You may buy <?= e($lang->number($market['allowance'])) ?> more
            <?= $market['resets'] === null ? 'before your next turn' : 'until ' . e(gmdate('j M H:i', $market['resets'])) . ' UTC' ?><?= $market['starter'] > 0 ? ', and ' . e($lang->number($market['starter'])) . ' starter ' . e($lang->plural($market['starter'], 'acre')) . ' even when none are for sale' : '' ?>.
        </p>
        <form method="post" action="<?= e($paths->url('/empire/land')) ?>" class="row">
            <?= $csrf->field() ?>
            <label for="land_type">Type</label>
            <select id="land_type" name="land_type">
                <?php foreach ($rules->landTypes() as $k => $def): ?><option value="<?= e($k) ?>"><?= e($lang->name($k, 'land_type')) ?></option><?php endforeach; ?>
            </select>
            <label for="acres"><?= e($lang->term('acres', true)) ?></label>
            <input id="acres" name="acres" type="number" min="1" value="1">
            <button type="submit" class="small">Buy</button><?= $canAfford($afford['land'], 'acres') ?>
        </form>
    <?php endif; ?>
    <?php if ($releasable !== []): ?>
        <h3>Release <?= e($lang->term('land')) ?></h3>
        <form method="post" action="<?= e($paths->url('/empire/act/release_land')) ?>" class="row">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
            <label for="release_type">Type</label>
            <select id="release_type" name="land_type">
                <?php foreach ($releasable as $k): ?><option value="<?= e($k) ?>"><?= e($lang->name($k, 'land_type')) ?></option><?php endforeach; ?>
            </select>
            <label for="release_acres"><?= e($lang->term('acres', true)) ?></label>
            <input id="release_acres" name="acres" type="number" min="1" value="1">
            <button type="submit" class="small secondary">Release for nothing</button>
        </form>
    <?php endif; ?>
<?php $ui->close(); ?>

<?php if ($rules->buildings() !== []): $queued = $s->queued(); $refund = $rules->construction()['refund']; ?>
<?php $ui->open('empire.buildings'); ?>
    <h2>Buildings</h2>
    <?php if ($freeLand !== null): ?>
        <p>Free <?= e($lang->term('land')) ?>: <?= e($lang->number($freeLand['total'])) ?> of <?= e($lang->counted($s->totalLand(), 'acre')) ?><?php
            // per land type only for the types a building stands on
            $typed = array_intersect_key($freeLand['types'], array_flip(array_column($rules->buildings(), 'land')));
            ?><?= $typed === [] ? '' : ' (' . e(implode(', ', array_map(static fn(string $t, int $n): string => $lang->number($n) . ' ' . $lang->name($t, 'land_type'), array_keys($typed), $typed))) . ')' ?>.</p>
    <?php endif; ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Building</th><th class="num">Owned</th><?= $queued === [] ? '' : '<th class="num">Under way</th>' ?><th>Cost each</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rules->buildings() as $k => $def): ?>
            <tr>
                <td><?= $img->tag('buildings', $k) ?><?= e($lang->name($k, 'building')) ?><?php
                    $notes = [];
                    if (($def['build_turns'] ?? 0) > 0) { $notes[] = $def['build_turns'] . ' turn' . ($def['build_turns'] === 1 ? '' : 's'); }
                    if (($def['acres'] ?? 0) > 0) { $notes[] = $lang->counted($def['acres'], 'acre') . (isset($def['land']) ? ' of ' . $lang->name($def['land'], 'land_type') : ''); }
                    ?><?= $notes === [] ? '' : ' <span class="muted">(' . e(implode(', ', $notes)) . ')</span>' ?></td>
                <td class="num"><?= e($lang->number($s->buildings[$k] ?? 0)) ?></td>
                <?php if ($queued !== []): ?><td class="num"><?= e($lang->number($queued[$k] ?? 0)) ?></td><?php endif; ?>
                <td><?= e($cost($afford['buildings'][$k]['each'])) ?></td>
                <td>
                    <?php if ($buildable[$k] === null): ?>
                        <form method="post" action="<?= e($paths->url('/empire/build')) ?>" class="row">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="building" value="<?= e($k) ?>">
                            <input name="count" type="number" min="1" value="1" aria-label="How many <?= e($lang->name($k, 'building')) ?>">
                            <button type="submit" class="small">Build</button><?= $canAfford($afford['buildings'][$k], 'count') ?>
                        </form>
                    <?php else: ?>
                        <span class="muted"><?= e($lang->t('reason.' . $buildable[$k])) ?></span>
                    <?php endif; ?>
                    <?php if (($s->buildings[$k] ?? 0) > 0): $back = (float)($def['refund'] ?? $refund); ?>
                        <form method="post" action="<?= e($paths->url('/empire/act/demolish')) ?>" class="row">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
                            <input type="hidden" name="building" value="<?= e($k) ?>">
                            <input name="count" type="number" min="1" max="<?= e($s->buildings[$k]) ?>" value="1" aria-label="How many <?= e($lang->name($k, 'building')) ?> to pull down">
                            <button type="submit" class="small secondary">Pull down<?= $back > 0 ? ' (' . e($lang->number(round($back * 100))) . '% back)' : '' ?></button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($s->queue !== []): $slots = $rules->construction()['slots']; ?>
        <h3>Under way<?= $slots !== null ? ' (' . e($lang->number(array_sum($queued))) . ' of ' . e($lang->number($slots)) . ' at once)' : '' ?></h3>
        <div class="table-wrap">
        <table>
            <thead><tr><th>Building</th><th class="num">Count</th><th class="num">Turns left</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($s->queue as $q): ?>
                <tr>
                    <td><?= $img->tag('buildings', $q['building']) ?><?= e($lang->name($q['building'], 'building')) ?></td>
                    <td class="num"><?= e($lang->number($q['count'])) ?></td>
                    <td class="num"><?= e($lang->number(round($q['left'], 2))) ?></td>
                    <td>
                        <form method="post" action="<?= e($paths->url('/empire/act/cancel_build')) ?>" class="inline">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
                            <input type="hidden" name="queue" value="<?= e($q['id']) ?>">
                            <button type="submit" class="small secondary">Cancel (<?= e($cost($q['cost'])) ?> back)</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($rules->debtRules() !== null): $debtRules = $rules->debtRules(); ?>
<?php $ui->open('empire.debt'); ?>
    <h2>Debt</h2>
    <p>Each turn you must pay <?= e($lang->number(round($debtRules['due_share'] * 100, 1))) ?>% of your upkeep; the rest is put off as debt<?=
        $debtRules['interest'] > 0 ? ', which grows by ' . e($lang->number(round($debtRules['interest'] * 100, 2))) . '% a day' : '' ?>.</p>
    <?php if ($s->debt === []): ?>
        <p>You owe nothing.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Resource</th><th class="num">Owed</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($s->debt as $k => $owed): ?>
            <tr>
                <td><?= e($lang->name($k, 'resource')) ?></td>
                <td class="num"><?= e($lang->number($owed)) ?></td>
                <td>
                    <form method="post" action="<?= e($paths->url('/empire/act/pay_debt')) ?>" class="row">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
                        <input type="hidden" name="resource" value="<?= e($k) ?>">
                        <input name="amount" type="number" min="1" max="<?= e($owed) ?>" value="<?= e(min($owed, max(1, $s->resource($k)))) ?>" aria-label="How much <?= e($lang->name($k, 'resource')) ?> to pay">
                        <button type="submit" class="small">Pay</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    <form method="post" action="<?= e($paths->url('/empire/act/auto_pay')) ?>" class="row">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
        <input type="hidden" name="on" value="<?= $s->autoPayDebt ? '0' : '1' ?>">
        <span>Auto-pay is <?= $s->autoPayDebt ? 'on: each turn pays all its upkeep and as much debt as it can' : 'off' ?>.</span>
        <button type="submit" class="small secondary"><?= $s->autoPayDebt ? 'Turn auto-pay off' : 'Turn auto-pay on' ?></button>
    </form>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($rules->jobs() !== []): $idle = max(0, $s->population - $s->totalWorkers()); $people = $rules->population() !== []; ?>
<?php $ui->open('empire.workers'); ?>
    <h2>Workers</h2>
    <?php if ($people): ?><p><?= e($lang->number($idle)) ?> of your <?= e($lang->number($s->population)) ?> people are free to work.</p><?php endif; ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Job</th><th class="num">Workers</th><th class="num">Skill</th><th>Makes each</th><th>Wage each</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rules->jobs() as $k => $def): $skill = $def['skill'] ?? null; ?>
            <tr>
                <td><?= e($lang->name($k, 'job')) ?></td>
                <td class="num"><?= e($lang->number($s->workers[$k] ?? 0)) ?></td>
                <td class="num"><?= $skill === null ? '' : e($lang->number(round($s->skills[$k] ?? $skill['start'], 1))) . ' of ' . e($lang->number($skill['max'])) ?></td>
                <td><?= e(implode(', ', array_map(static fn(string $t, int|float $n): string => $lang->number($n) . ' ' . $lang->name($t, $kind($t)), array_keys($def['produces'] ?? []), $def['produces'] ?? []))) ?></td>
                <td><?= e($cost($def['wage'] ?? [])) ?></td>
                <td>
                    <?php if ($people): ?>
                    <form method="post" action="<?= e($paths->url('/empire/act/hire')) ?>" class="row">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
                        <input type="hidden" name="job" value="<?= e($k) ?>">
                        <input name="count" type="number" min="1" max="<?= e(max(1, $idle)) ?>" value="1" aria-label="How many <?= e($lang->name($k, 'job')) ?> to hire">
                        <button type="submit" class="small"<?= $idle < 1 ? ' disabled' : '' ?>>Hire</button>
                    </form>
                    <?php endif; ?>
                    <?php if (($s->workers[$k] ?? 0) > 0): ?>
                    <form method="post" action="<?= e($paths->url('/empire/act/fire')) ?>" class="row">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="back" value="<?= e($paths->url('/empire')) ?>">
                        <input type="hidden" name="job" value="<?= e($k) ?>">
                        <input name="count" type="number" min="1" max="<?= e($s->workers[$k]) ?>" value="1" aria-label="How many <?= e($lang->name($k, 'job')) ?> to let go">
                        <button type="submit" class="small secondary">Let go</button>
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

<?php $ui->open('empire.forces'); ?>
    <h2>Forces</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Unit</th><th class="num">Owned</th><th class="num">Attack / defence</th><th>Cost each</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rules->units() as $k => $def): ?>
            <?php if (!$trainable[$k] && ($s->units[$k] ?? 0) === 0) { continue; } ?>
            <tr>
                <td><?= $img->tag('units', $k) ?><?= e($lang->name($k, 'unit')) ?></td>
                <td class="num"><?= e($lang->number($s->units[$k] ?? 0)) ?></td>
                <td class="num"><?= e($def['attack']) ?> / <?= e($def['defence']) ?></td>
                <td><?= e($cost($afford['units'][$k]['each'])) ?><?php if (isset($supply[$k])): ?><br><span class="muted"><?= e($lang->t('supply.left', ['left' => $supply[$k]])) ?></span><?php endif; ?></td>
                <td>
                    <?php if ($trainable[$k]): ?>
                        <form method="post" action="<?= e($paths->url('/empire/train')) ?>" class="row">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="unit" value="<?= e($k) ?>">
                            <input name="count" type="number" min="1" value="1" aria-label="How many <?= e($lang->name($k, 'unit')) ?> to train">
                            <button type="submit" class="small">Train</button><?= $canAfford($afford['units'][$k], 'count') ?>
                        </form>
                    <?php endif; ?>
                    <?php if (($s->units[$k] ?? 0) > 0): ?>
                        <form method="post" action="<?= e($paths->url('/empire/release')) ?>" class="row">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="unit" value="<?= e($k) ?>">
                            <input name="count" type="number" min="1" max="<?= e($s->units[$k]) ?>" value="1" aria-label="How many <?= e($lang->name($k, 'unit')) ?> to release">
                            <button type="submit" class="small secondary">Release</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php $ui->close(); ?>

<?php if ($news !== []): ?>
<?php $ui->open('empire.news'); ?>
    <h2>Your news</h2>
    <ul class="news">
    <?php foreach ($news as $n): ?>
        <li><span class="muted"><?= e(gmdate('j M H:i', $n['created_at'])) ?></span> <?= e($lang->t('news.' . $n['event'], $n['params'])) ?></li>
    <?php endforeach; ?>
    </ul>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($rules->defeat()['abdicate'] !== null): ?>
<?php $ui->open('empire.abdicate'); ?>
    <h2>Give up your <?= e($lang->term('empire')) ?></h2>
    <p><?= e($lang->t('abdicate.warning', ['status' => $rules->defeat()['abdicate']])) ?></p>
    <form method="post" action="<?= e($paths->url('/empire/abdicate')) ?>">
        <?= $csrf->field() ?>
        <label class="choice"><input type="checkbox" name="confirm" value="1" required> I want to give up my <?= e($lang->term('empire')) ?></label>
        <button type="submit" class="secondary">Give up</button>
    </form>
<?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('empire') ?>
