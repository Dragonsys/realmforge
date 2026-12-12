<?php
/**
 * The empire page: its state and a form for every action.
 *
 * @var \RealmForge\Engine\Empire $empire @var \RealmForge\Rulesets\RulesetInterface $rules @var int $protected
 * @var array $buildable @var array $trainable @var array $turnCosts @var array $releasable @var int $maxAtOnce
 * @var ?array $market
 * @var array $news @var ?string $money @var ?array $flash @var array $report @var array $round
 * @var list<string> $night what the nightly runs did since the last visit
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang
 */
$s = $empire->state;
$cost = static function (array $price) use ($lang): string {
    $parts = [];
    foreach ($price as $k => $v) {
        $parts[] = $lang->number($v) . ' ' . $lang->name($k, 'resource');
    }
    return $parts === [] ? 'free' : implode(', ', $parts);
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
    <section class="card report">
        <h2>Since your last visit</h2>
        <ul><?php foreach ($night as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
    </section>
<?php endif; ?>
<?php if ($report !== []): ?>
    <section class="card report">
        <h2>Turn report</h2>
        <ul><?php foreach ($report as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
    </section>
<?php endif; ?>

<div class="grid">
<section class="card">
    <h2>Overview</h2>
    <dl class="facts">
        <dt>Turns</dt><dd><?= e($lang->number($empire->turns)) ?> of <?= e($lang->number($rules->pace()['max_turns'] ?? 0)) ?> (spent <?= e($lang->number($empire->turnsUsed)) ?>)</dd>
        <dt>Protection</dt><dd><?= $protected > 0 ? e($lang->number($protected)) . ' more turns' : 'over' ?>
            <?php if ($protected > 0 && $rules->combat()['leave_protection']): ?>
                <form method="post" action="/empire/act/leave_protection" class="inline">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="back" value="/empire">
                    <button type="submit" class="small secondary">Leave protection now</button>
                </form>
            <?php endif; ?></dd>
        <?php if ($s->race !== null): ?><dt>Race</dt><dd><?= e($lang->name($s->race, 'race')) ?></dd><?php endif; ?>
        <?php if ($tax !== null): ?><dt>Population</dt><dd><?= e($lang->number($s->population)) ?></dd><?php endif; ?>
        <dt>Land</dt><dd><?= e($lang->number($s->totalLand())) ?> acres</dd>
        <?php if ($rules->unrestLevels() !== []): ?><dt>Mood</dt><dd><?= e($lang->name($s->unrest, 'level')) ?></dd><?php endif; ?>
        <?php foreach ($meters as $k => $m): ?>
            <dt><?= e($lang->name($k, 'meter')) ?></dt><dd><?= e($lang->number(round($s->meters[$k] ?? $m['start'], 1))) ?> of <?= e($lang->number($m['max'])) ?></dd>
        <?php endforeach; ?>
        <dt>Score</dt><dd><?= e($lang->number($empire->score)) ?></dd>
        <?php if ($empire->networth > 0): ?><dt>Net worth</dt><dd><?= e($lang->number($empire->networth)) ?></dd><?php endif; ?>
        <?php foreach ($empire->columns as $k => $v): ?><dt><?= e($lang->name((string)$k, 'ranking')) ?></dt><dd><?= e($lang->number($v)) ?></dd><?php endforeach; ?>
    </dl>
    <?php if ($tax !== null): ?>
    <form method="post" action="/empire/tax" class="row">
        <?= $csrf->field() ?>
        <label for="rate">Tax rate (<?= e($tax['min']) ?>-<?= e($tax['max']) ?>%)</label>
        <input id="rate" name="rate" type="number" min="<?= e($tax['min']) ?>" max="<?= e($tax['max']) ?>" value="<?= e($s->taxRate) ?>">
        <button type="submit" class="small">Set</button>
    </form>
    <?php endif; ?>
</section>

<?php if ($settings !== []): ?>
<section class="card">
    <h2>Settings</h2>
    <?php foreach ($settings as $key => $def): $value = $rules->setting($s, $key); ?>
        <form method="post" action="/empire/act/set_setting" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="/empire">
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
</section>
<?php endif; ?>

<?php if ($s->unsettled > 0 && $settleable !== []): ?>
<section class="card">
    <h2>Land to settle</h2>
    <p><?= e($lang->number($s->unsettled)) ?> acres wait for you to give them a type.</p>
    <form method="post" action="/empire/act/settle" class="stack">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="/empire">
        <?php foreach ($settleable as $t): ?>
            <label for="settle-<?= e((string)$t) ?>"><?= e($lang->name((string)$t, 'land_type')) ?></label>
            <input id="settle-<?= e((string)$t) ?>" name="land[<?= e((string)$t) ?>]" type="number" min="0" max="<?= e($s->unsettled) ?>" value="0">
        <?php endforeach; ?>
        <button type="submit">Settle</button>
    </form>
</section>
<?php endif; ?>

<section class="card">
    <h2>Stores</h2>
    <table>
        <tbody>
        <?php foreach ($rules->resources() as $k => $def): ?>
            <tr><th><?= e($lang->name($k, 'resource')) ?></th><td class="num"><?= e($lang->number($s->resource($k))) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
</div>

<?php if ($rules->turnModel() === \RealmForge\Rulesets\TurnModel::ContinuousWithActions): ?>
<section class="card">
    <h2>Turns</h2>
    <p>Your economy runs on its own. Your turns pay for attacks, covert ops and expeditions on the
        <a href="/empire/war">War</a> page.</p>
</section>
<?php elseif ($rules->turnModel() === \RealmForge\Rulesets\TurnModel::WorldCalendar): ?>
<section class="card">
    <h2>Your days</h2>
    <p>Every in-game day plays your planned actions, or plays itself. Plan the coming days on the
        <a href="/empire/plans">Day plans</a> page.</p>
</section>
<?php else: ?>
<section class="card">
    <h2>Spend turns</h2>
    <form method="post" action="/empire/turns" class="row">
        <?= $csrf->field() ?>
        <label for="action">Focus</label>
        <select id="action" name="action">
            <option value="">No focus (1 turn)</option>
            <?php foreach ($turnCosts as $a => $turns): ?>
                <?php $price = $rules->actions()[$a]['cost'] ?? []; ?>
                <option value="<?= e($a) ?>"><?= e($lang->name($a, 'action')) ?> (<?= e($turns) ?> turn<?= $turns === 1 ? '' : 's' ?><?= $price === [] ? '' : ', ' . e($cost($price)) ?>)</option>
            <?php endforeach; ?>
        </select>
        <label for="times">Times</label>
        <input id="times" name="times" type="number" min="1" max="<?= e($maxAtOnce) ?>" value="1">
        <button type="submit" class="small"<?= $empire->turns < 1 ? ' disabled' : '' ?>>Go</button>
    </form>
</section>
<?php endif; ?>

<section class="card">
    <h2>Land</h2>
    <table>
        <thead><tr><th>Type</th><th class="num">Acres</th></tr></thead>
        <tbody>
        <?php foreach ($rules->landTypes() as $k => $def): ?>
            <tr><td><?= e($lang->name($k, 'land_type')) ?></td><td class="num"><?= e($lang->number($s->land[$k] ?? 0)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if ($market !== null): ?>
        <h3>Land market</h3>
        <p>
            <?= e($lang->number($market['stock'])) ?> acres for sale at <?= e($lang->number($market['price'])) ?>
            <?= e($lang->name((string)$money, 'resource')) ?> each. You may buy <?= e($lang->number($market['allowance'])) ?> more
            before your next turn<?= $market['starter'] > 0 ? ', and ' . e($lang->number($market['starter'])) . ' starter acres even when none are for sale' : '' ?>.
        </p>
        <form method="post" action="/empire/land" class="row">
            <?= $csrf->field() ?>
            <label for="land_type">Type</label>
            <select id="land_type" name="land_type">
                <?php foreach ($rules->landTypes() as $k => $def): ?><option value="<?= e($k) ?>"><?= e($lang->name($k, 'land_type')) ?></option><?php endforeach; ?>
            </select>
            <label for="acres">Acres</label>
            <input id="acres" name="acres" type="number" min="1" value="1">
            <button type="submit" class="small">Buy</button>
        </form>
    <?php endif; ?>
    <?php if ($releasable !== []): ?>
        <h3>Release land</h3>
        <form method="post" action="/empire/act/release_land" class="row">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="/empire">
            <label for="release_type">Type</label>
            <select id="release_type" name="land_type">
                <?php foreach ($releasable as $k): ?><option value="<?= e($k) ?>"><?= e($lang->name($k, 'land_type')) ?></option><?php endforeach; ?>
            </select>
            <label for="release_acres">Acres</label>
            <input id="release_acres" name="acres" type="number" min="1" value="1">
            <button type="submit" class="small secondary">Release for nothing</button>
        </form>
    <?php endif; ?>
</section>

<?php if ($rules->buildings() !== []): ?>
<section class="card">
    <h2>Buildings</h2>
    <table>
        <thead><tr><th>Building</th><th class="num">Owned</th><th>Cost each</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rules->buildings() as $k => $def): ?>
            <tr>
                <td><?= e($lang->name($k, 'building')) ?></td>
                <td class="num"><?= e($lang->number($s->buildings[$k] ?? 0)) ?></td>
                <td><?= e($cost($def['cost'])) ?></td>
                <td>
                    <?php if ($buildable[$k] === null): ?>
                        <form method="post" action="/empire/build" class="row">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="building" value="<?= e($k) ?>">
                            <input name="count" type="number" min="1" value="1" aria-label="How many <?= e($lang->name($k, 'building')) ?>">
                            <button type="submit" class="small">Build</button>
                        </form>
                    <?php else: ?>
                        <span class="muted"><?= e($lang->t('reason.' . $buildable[$k])) ?></span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
<?php endif; ?>

<section class="card">
    <h2>Forces</h2>
    <table>
        <thead><tr><th>Unit</th><th class="num">Owned</th><th class="num">Attack / defence</th><th>Cost each</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rules->units() as $k => $def): ?>
            <?php if (!$trainable[$k] && ($s->units[$k] ?? 0) === 0) { continue; } ?>
            <tr>
                <td><?= e($lang->name($k, 'unit')) ?></td>
                <td class="num"><?= e($lang->number($s->units[$k] ?? 0)) ?></td>
                <td class="num"><?= e($def['attack']) ?> / <?= e($def['defence']) ?></td>
                <td><?= e($cost($def['cost'])) ?></td>
                <td>
                    <?php if ($trainable[$k]): ?>
                        <form method="post" action="/empire/train" class="row">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="unit" value="<?= e($k) ?>">
                            <input name="count" type="number" min="1" value="1" aria-label="How many <?= e($lang->name($k, 'unit')) ?> to train">
                            <button type="submit" class="small">Train</button>
                        </form>
                    <?php endif; ?>
                    <?php if (($s->units[$k] ?? 0) > 0): ?>
                        <form method="post" action="/empire/release" class="row">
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
</section>

<?php if ($news !== []): ?>
<section class="card">
    <h2>Your news</h2>
    <ul class="news">
    <?php foreach ($news as $n): ?>
        <li><span class="muted"><?= e(gmdate('j M H:i', $n['created_at'])) ?></span> <?= e($lang->t('news.' . $n['event'], $n['params'])) ?></li>
    <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
