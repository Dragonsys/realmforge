<?php
/**
 * Day plans for a calendar game: what each of the coming days' action slots will do.
 *
 * @var \RealmForge\Engine\Empire $empire @var array $plans @var int $openDay @var int $slots @var int $queueDays
 * @var array<string,array> $choices group => key => settings @var list<array{empire_id:int, name:string}> $others
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang
 */
include dirname(__DIR__) . '/partials/items.php';
$kinds = ['Focus' => 'action', 'Expeditions' => 'order', 'Attacks' => 'attack_type', 'Covert ops and spells' => 'op'];
$kindOf = [];
foreach ($choices as $group => $list) {
    foreach (array_keys($list) as $k) {
        $kindOf[$k] = $kinds[$group];
    }
}
$owned = array_filter($empire->state->units, static fn(int $n): bool => $n > 0);
$unitNames = [];
foreach ($owned as $k => $n) {
    $unitNames[$k] = $lang->name($k, 'unit');
}
$names = array_column($others, 'name', 'empire_id');
?>
<h1>Day plans</h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>
<p>Each in-game day gives you <?= e($slots) ?> action<?= $slots === 1 ? '' : 's' ?>. Plan them up to <?= e($queueDays) ?>
    day<?= $queueDays === 1 ? '' : 's' ?> ahead; a slot with no plan plays itself. Your next open day is day <?= e($openDay + 1) ?>.</p>

<section class="card">
    <h2>Planned</h2>
    <?php if ($plans === []): ?>
        <p>Nothing is planned yet.</p>
    <?php else: ?>
        <table>
            <thead><tr><th>Day</th><th>Slot</th><th>Action</th><th>Forces</th><th>Target</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($plans as $p): ?>
                <tr>
                    <td><?= e($p['day'] + 1) ?></td><td><?= e($p['slot'] + 1) ?></td>
                    <td><?= e($lang->name($p['action'], $kindOf[$p['action']] ?? 'name')) ?></td>
                    <td><?= $p['units'] === [] ? '' : e($items($p['units'], 'unit')) ?></td>
                    <td><?= $p['target'] === null ? '' : e($names[$p['target']] ?? '?') ?></td>
                    <td>
                        <form method="post" action="/empire/act/cancel_plan" class="inline">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="back" value="/empire/plans">
                            <input type="hidden" name="day" value="<?= e($p['day']) ?>">
                            <input type="hidden" name="slot" value="<?= e($p['slot']) ?>">
                            <button type="submit" class="small secondary">Cancel</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Plan an action</h2>
    <form method="post" action="/empire/act/plan" class="stack">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="/empire/plans">
        <label for="plan-day">Day</label>
        <select id="plan-day" name="day">
            <?php for ($d = $openDay; $d < $openDay + $queueDays; $d++): ?><option value="<?= e($d) ?>">Day <?= e($d + 1) ?></option><?php endfor; ?>
        </select>
        <label for="plan-slot">Slot</label>
        <select id="plan-slot" name="slot">
            <?php for ($i = 0; $i < $slots; $i++): ?><option value="<?= e($i) ?>"><?= e($i + 1) ?></option><?php endfor; ?>
        </select>
        <label for="plan-action">Action</label>
        <select id="plan-action" name="action" required>
            <?php foreach ($choices as $group => $list): ?>
                <?php if ($list === []) { continue; } ?>
                <optgroup label="<?= e($group) ?>">
                    <?php foreach ($list as $k => $def): ?><option value="<?= e($k) ?>"><?= e($lang->name($k, $kinds[$group])) ?></option><?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
        <?php $name = 'target'; $id = 'plan-target'; $label = 'Target (for an attack or an op on another empire)'; $optional = true; $options = $others;
        include dirname(__DIR__) . '/partials/empire_select.php'; ?>
        <?php if ($unitNames !== []): ?>
            <fieldset>
                <legend>Forces (for an attack or an expedition)</legend>
                <?php $group = 'units'; $labels = $unitNames; $have = $owned; $prefix = 'plan';
                include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
        <?php endif; ?>
        <button type="submit">Plan it</button>
    </form>
</section>
