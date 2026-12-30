<?php
/**
 * Day plans for a calendar game: what each of the coming days' action slots will do.
 *
 * @var \RealmForge\Engine\Empire $empire @var array $plans @var int $openDay @var int $slots @var int $queueDays
 * @var array<string,array> $choices group => key => settings @var list<array{empire_id:int, name:string}> $others
 * @var array<string,array> $management group => plan key => settings, for steps that cost turns
 * @var array{build:int, train:int, trade:int, treaty:int} $costs @var array<string,string> $goods tradable key => kind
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
// a management plan's name: "Build: Farm", "Train: Mage", "Treaty: Pact", "Trade deal"
$planName = static function (string $key) use ($lang, $kindOf): string {
    [$kind, $item] = str_contains($key, ':') ? explode(':', $key, 2) : [$key, ''];
    return match ($kind) {
        'build' => 'Build: ' . $lang->name($item, 'building'),
        'train' => 'Train: ' . $lang->name($item, 'unit'),
        'treaty' => $lang->term('treaty', true) . ': ' . $lang->name($item, 'treaty'),
        'deal' => 'Trade deal',
        default => $lang->name($key, $kindOf[$key] ?? 'name'),
    };
};
// how many slots a choice fills, when more than one
$span = static function (string $key, array $def) use ($costs): int {
    $kind = explode(':', $key, 2)[0];
    return match ($kind) {
        'build', 'train', 'treaty' => max(1, $costs[$kind]),
        'deal' => max(1, $costs['trade']),
        default => max(1, (int)($def['days'] ?? 1)),
    };
};
$goodNames = [];
foreach ($goods as $k => $kind) {
    $goodNames[$k] = $lang->name($k, $kind);
}
$owned = array_filter($empire->state->units, static fn(int $n): bool => $n > 0);
$unitNames = [];
foreach ($owned as $k => $n) {
    $unitNames[$k] = $lang->name($k, 'unit');
}
$names = array_column($others, 'name', 'empire_id');
?>
<h1><?= e($lang->page('plans')) ?></h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>
<p>Each in-game day gives you <?= e($slots) ?> action<?= $slots === 1 ? '' : 's' ?>, and you can plan them up to <?= e($queueDays) ?>
    day<?= $queueDays === 1 ? '' : 's' ?> ahead. A slot with no plan plays itself. Your next open day is day <?= e($openDay + 1) ?>.
    A plan that takes several slots starts at the slot you pick, runs on into the next day if it must, and happens in
    its last slot.</p>

<?php $ui->open('plans.planned'); ?>
    <h2>Planned</h2>
    <?php if ($plans === []): ?>
        <p>Nothing is planned yet.</p>
    <?php else: ?>
        <div class="table-wrap">
        <table>
            <thead><tr><th>Day</th><th>Slot</th><th>Action</th><th>Forces</th><th>Target</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($plans as $p): ?>
                <tr>
                    <td><?= e($p['day'] + 1) ?></td><td><?= e($p['slot'] + 1) ?></td>
                    <?php if ($p['part_of'] !== null): ?>
                        <td class="muted"><?= e($planName($p['action'])) ?> (under way; done on day <?= e($p['part_of'][0] + 1) ?>, slot <?= e($p['part_of'][1] + 1) ?>)</td>
                        <td></td>
                    <?php else: ?>
                    <td><?= e($planName($p['action'])) ?><?= $p['count'] > 0 ? ' × ' . e($lang->number($p['count'])) : '' ?></td>
                    <td><?php if ($p['units'] !== []): ?><?= e($items($p['units'], 'unit')) ?><?php elseif ($p['gives'] !== []): ?>gives <?= e(implode(', ', array_map(static fn(string $k, int $n): string => $lang->number($n) . ' ' . ($goodNames[$k] ?? $k), array_keys($p['gives']), $p['gives']))) ?>; wants <?= e(implode(', ', array_map(static fn(string $k, int $n): string => $lang->number($n) . ' ' . ($goodNames[$k] ?? $k), array_keys($p['wants']), $p['wants']))) ?><?php endif; ?></td>
                    <?php endif; ?>
                    <td><?= $p['target'] === null ? '' : e($names[$p['target']] ?? '?') ?></td>
                    <td>
                        <form method="post" action="<?= e($paths->url('/empire/act/cancel_plan')) ?>" class="inline">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="back" value="<?= e($paths->url('/empire/plans')) ?>">
                            <input type="hidden" name="day" value="<?= e($p['day']) ?>">
                            <input type="hidden" name="slot" value="<?= e($p['slot']) ?>">
                            <button type="submit" class="small secondary">Cancel</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
<?php $ui->close(); ?>

<?php $ui->open('plans.plan'); ?>
    <h2>Plan an action</h2>
    <form method="post" action="<?= e($paths->url('/empire/act/plan')) ?>" class="stack">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="<?= e($paths->url('/empire/plans')) ?>">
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
            <?php foreach ($choices + $management as $group => $list): ?>
                <?php if ($list === []) { continue; } ?>
                <optgroup label="<?= e($group) ?>">
                    <?php foreach ($list as $k => $def): ?><?php $n = $span($k, $def); ?><option value="<?= e($k) ?>"><?= e($planName($k)) ?><?= $n > 1 ? ' (' . e($n) . ' slots)' : '' ?></option><?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
        <?php if (array_filter([$management['Build'] ?? [], $management['Train'] ?? []]) !== []): ?>
            <label for="plan-count">How many (to build or train)</label>
            <input id="plan-count" name="count" type="number" min="1" value="">
        <?php endif; ?>
        <?php $name = 'target'; $id = 'plan-target'; $label = 'Target (for an attack, an op on another ' . $lang->term('empire') . ', a deal or ' . $lang->aTerm('treaty') . ')'; $optional = true; $options = $others;
        include dirname(__DIR__) . '/partials/empire_select.php'; ?>
        <?php if ($goodNames !== []): ?>
            <fieldset>
                <legend>A trade deal gives (taken when it is offered, at the end of its day)</legend>
                <?php $group = 'gives'; $labels = $goodNames; $have = []; $prefix = 'plan';
                include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
            <fieldset>
                <legend>…and wants in return</legend>
                <?php $group = 'wants'; $labels = $goodNames; $have = []; $prefix = 'plan';
                include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
        <?php endif; ?>
        <?php if ($unitNames !== []): ?>
            <fieldset>
                <legend>Forces (for an attack or an expedition)</legend>
                <?php $group = 'units'; $labels = $unitNames; $have = $owned; $prefix = 'plan';
                include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
        <?php endif; ?>
        <button type="submit">Plan it</button>
    </form>
<?php $ui->close(); ?>
<?= $ui->place('plans') ?>
