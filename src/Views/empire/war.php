<?php
/**
 * War: attacks, covert ops and spells, and expeditions.
 *
 * @var \RealmForge\Engine\Empire $empire @var \RealmForge\Rulesets\RulesetInterface $rules @var bool $combat
 * @var array $ops @var array $orders @var array $attackTypes @var array $outgoing @var array $expeditions
 * @var bool $calendar @var list<array{empire_id:int, name:string}> $others @var ?array $outcome
 * @var list<array{empire_id:int, name:string}> $attackTargets @var list<array{name:string, reason:string}> $attackSkipped
 * @var list<array{text:string, at:int}> $recent
 * @var list<array{empire_id:int, name:string}> $opTargets @var list<array{name:string, reason:string}> $opSkipped
 * @var array<string,string> $opBlocked why an op can't be cast (lang error key) @var ?array $opGroups
 * @var int $maxGroups @var list<string> $learned
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang
 */
include dirname(__DIR__) . '/partials/items.php';
$s = $empire->state;
$owned = array_filter($s->units, static fn(int $n): bool => $n > 0);
$unitNames = [];
foreach ($owned as $k => $n) {
    $unitNames[$k] = $lang->name($k, 'unit');
}
$when = static fn(int $t): string => gmdate('j M H:i', $t) . ' UTC';
$unitList = static fn(array $keys): string => implode(', ', array_map(static fn(string $k): string => $lang->name($k, 'unit'), $keys));
?>
<h1>War</h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>

<?php if ($outcome !== null && $outcome['action'] === 'attack' && is_array($outcome['result']['battle'] ?? null)): ?>
    <?php $b = $outcome['result']['battle']; ?>
    <section class="card report">
        <h2>Battle report</h2>
        <p><strong><?= $b['won'] ? 'Victory.' : 'Defeat.' ?></strong>
            Your <?= e($lang->name((string)$b['type'], 'attack_type')) ?> struck with <?= e($lang->number((float)$b['attack'])) ?>
            against a defence of <?= e($lang->number((float)$b['defence'])) ?>.</p>
        <dl class="facts">
            <dt>You sent</dt><dd><?= e($items($b['sent'], 'unit')) ?></dd>
            <dt>You lost</dt><dd><?= e($items($b['attacker_losses'], 'unit')) ?></dd>
            <dt>They lost</dt><dd><?= e($items($b['defender_losses'], 'unit')) ?></dd>
            <?php if ($b['gains'] !== []): ?><dt>You took</dt><dd><?= e($items($b['gains'], 'land_type')) ?></dd><?php endif; ?>
            <?php if (($b['destroyed'] ?? []) !== []): ?><dt>You destroyed</dt><dd><?= e($items($b['destroyed'], 'building')) ?></dd><?php endif; ?>
            <?php foreach ($b['effects'] ?? [] as $fx): ?>
                <dt><?= $fx['side'] === 'attacker' ? 'On you' : 'On them' ?></dt>
                <dd><?= e($lang->name((string)$fx['modifier'], 'modifier')) ?> &times;<?= e($lang->number((float)$fx['value'])) ?>
                    until <?= e($when((int)$fx['until'])) ?></dd>
            <?php endforeach; ?>
            <?php if ($b['helpers'] !== []): ?><dt>Their allies</dt><dd>helped defend</dd><?php endif; ?>
        </dl>
    </section>
<?php elseif ($outcome !== null && $outcome['action'] === 'op_chance' && is_array($outcome['result'] ?? null)): ?>
    <?php $r = $outcome['result']; ?>
    <section class="card report">
        <h2><?= e($lang->name((string)$r['op'], 'op')) ?> on <?= e((string)$r['target']) ?></h2>
        <p>Your chance: <strong><?= e($lang->t('op_band.' . (int)$r['band'])) ?></strong>.</p>
    </section>
<?php elseif ($outcome !== null && $outcome['action'] === 'cast' && isset($outcome['result']['result']['queued'])): ?>
    <?php $r = $outcome['result']['result']; ?>
    <section class="card report">
        <h2><?= e($lang->name((string)$r['op'], 'op')) ?></h2>
        <p>It is under way, and happens at <?= e($when((int)$r['due_at'])) ?>.</p>
    </section>
<?php elseif ($outcome !== null && $outcome['action'] === 'cast' && is_array($outcome['result']['result'] ?? null)): ?>
    <?php $r = $outcome['result']['result'];
    $kinds = ['units' => 'unit', 'buildings' => 'building', 'workers' => 'job', 'resources' => 'resource']; ?>
    <section class="card report">
        <h2><?= e($lang->name((string)$r['op'], 'op')) ?></h2>
        <p><strong><?= $r['success'] ? 'It worked.' : 'It failed.' ?></strong>
            <?php if ($r['lost'] > 0): ?>You lost <?= e($lang->number((int)$r['lost'])) ?> agents.<?php endif; ?>
            <?php if ($r['exposed']): ?>Your agents were seen.<?php endif; ?></p>
        <?php if (isset($r['report'])): $t = $r['report']; ?>
            <dl class="facts">
                <dt>Empire</dt><dd><?= e($t['name']) ?>, score <?= e($lang->number((int)$t['score'])) ?></dd>
                <?php if ((int)($t['networth'] ?? 0) > 0): ?><dt>Net worth</dt><dd><?= e($lang->number((int)$t['networth'])) ?></dd><?php endif; ?>
                <dt>Population</dt><dd><?= e($lang->number((int)$t['population'])) ?></dd>
                <dt>Stores</dt><dd><?= e($items($t['resources'], 'resource')) ?></dd>
                <dt>Land</dt><dd><?= e($items($t['land'], 'land_type')) ?></dd>
                <dt>Buildings</dt><dd><?= e($items($t['buildings'], 'building')) ?></dd>
                <dt>Forces</dt><dd><?= e($items($t['units'], 'unit')) ?></dd>
            </dl>
        <?php elseif (isset($r['worth'])): ?>
            <p><?= e((string)$r['worth']['name']) ?> is worth <?= e($lang->number((int)$r['worth']['networth'])) ?> (score <?= e($lang->number((int)$r['worth']['score'])) ?>).</p>
        <?php elseif (isset($r['treaties'])): ?>
            <?php if ($r['treaties'] === []): ?><p><?= e((string)$r['of']) ?> has no treaties.</p>
            <?php else: ?><p><?= e((string)$r['of']) ?> has treaties with:</p><ul>
                <?php foreach ($r['treaties'] as $x): ?><li><?= e((string)$x['with']) ?> (<?= e($lang->name((string)$x['type'], 'treaty')) ?>)</li><?php endforeach; ?>
            </ul><?php endif; ?>
        <?php elseif (isset($r['stolen'])): ?><p>You took <?= ($r['what'] ?? '') === 'population'
            ? e($lang->number((int)$r['stolen']['population'])) . ' people' : e($items($r['stolen'], $kinds[$r['what'] ?? 'resources'] ?? 'resource')) ?>.</p>
        <?php elseif (isset($r['destroyed'])): ?><p>It destroyed <?= ($r['what'] ?? '') === 'population'
            ? e($lang->number((int)$r['destroyed']['population'])) . ' people' : e($items($r['destroyed'], $kinds[$r['what'] ?? 'resources'] ?? 'resource')) ?>.</p>
        <?php elseif (isset($r['granted'])): ?><p>You gained <?= e($items($r['granted'], 'resource')) ?>.</p>
        <?php elseif (isset($r['dispelled'])): ?><p>It ended <?= e($lang->number((int)$r['dispelled'])) ?> effects set by enemies.</p>
        <?php elseif (isset($r['unrest'])): ?><p>Their unrest is now <?= e($lang->name((string)$r['unrest'], 'unrest')) ?>.</p>
        <?php elseif (isset($r['meters'])): ?><p>It moved <?= e(implode(', ', array_map(fn($k, $v) => $lang->name((string)$k, 'meter') . ' ' . ($v > 0 ? '+' : '') . $lang->number((float)$v), array_keys($r['meters']), $r['meters']))) ?>.</p>
        <?php elseif (isset($r['until'])): ?><p>It lasts until <?= e($when((int)$r['until'])) ?>.</p>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php include dirname(__DIR__) . '/partials/recent.php'; ?>

<?php if ($calendar): ?>
    <p class="card">In this game, attacks, covert ops, spells and expeditions are planned as one of your day's actions on
        the <a href="/empire/plans">Day plans</a> page. Below is what is on its way.</p>
<?php endif; ?>

<?php if ($combat && !$calendar): ?>
<section class="card">
    <h2>Attack</h2>
    <?php if ($others === []): ?>
        <p>There is no other empire in this round yet.</p>
    <?php elseif ($attackTargets === []): ?>
        <p>No empire can be attacked right now.</p>
        <?php $skipped = $attackSkipped; include dirname(__DIR__) . '/partials/skipped.php'; ?>
    <?php elseif ($owned === []): ?>
        <p>You have no forces to send. Train some on the <a href="/empire">Empire</a> page.</p>
    <?php else: ?>
        <p class="muted">An attack costs <?= e($rules->combat()['turns']) ?> turns. Empires still under protection cannot
            attack or be attacked.</p>
        <form method="post" action="/empire/act/attack" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="/empire/war">
            <?php $name = 'target'; $id = 'attack-target'; $label = 'Target'; $optional = false; $options = $attackTargets;
            include dirname(__DIR__) . '/partials/empire_select.php'; ?>
            <?php $skipped = $attackSkipped; include dirname(__DIR__) . '/partials/skipped.php'; ?>
            <label for="attack-type">Attack</label>
            <select id="attack-type" name="type" required>
                <?php foreach ($attackTypes as $k => $def): ?>
                    <option value="<?= e($k) ?>"><?= e($lang->name($k, 'attack_type')) ?>: takes <?= e(str_replace('_', ' ', (string)$def['takes'])) ?><?= is_array($def['attackers']) ? ', sends only ' . e($unitList($def['attackers'])) : '' ?></option>
                <?php endforeach; ?>
            </select>
            <fieldset>
                <legend>Forces to send</legend>
                <?php $group = 'units'; $labels = $unitNames; $have = $owned; $prefix = 'attack';
                include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
            <button type="submit">Attack</button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($outgoing !== []): ?>
<section class="card">
    <h2>Attacks on their way</h2>
    <table>
        <thead><tr><th>Attack</th><th>Target</th><th>Forces</th><th>Strikes</th></tr></thead>
        <tbody>
        <?php foreach ($outgoing as $a): ?>
            <tr><td><?= e($lang->name($a['type'], 'attack_type')) ?></td>
                <td><?= e(array_column($others, 'name', 'empire_id')[$a['target']] ?? '?') ?></td>
                <td><?= e($items($a['units'], 'unit')) ?></td><td><?= e($when($a['arrives_at'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
<?php endif; ?>

<?php if ($ops !== [] && !$calendar): ?>
<section class="card">
    <h2>Covert ops and spells</h2>
    <form method="post" action="/empire/act/cast" class="stack">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="/empire/war">
        <label for="op">Op</label>
        <select id="op" name="op" required>
            <?php foreach ($ops as $k => $def): $blocked = $opBlocked[$k] ?? null; ?>
                <option value="<?= e($k) ?>"<?= $blocked !== null ? ' disabled' : '' ?>><?= e($lang->name($k, 'op')) ?> (<?= e($def['family']) ?>, <?= $def['target'] === 'self' ? 'on your own empire' : 'on another empire' ?>, needs <?= e($lang->name((string)$def['agent'], isset($rules->units()[$def['agent']]) ? 'unit' : 'job')) ?><?= ($def['cost'] ?? []) !== [] ? ', costs ' . e($items($def['cost'], 'resource')) : '' ?><?= isset($def['delay_minutes']) ? ', takes ' . (int)$def['delay_minutes'] . ' minutes' : '' ?><?= match ($blocked) { 'not_learned' => ', book not learned', 'tier_locked' => ', tier not reached', null => '', default => ', not now' } ?>)</option>
            <?php endforeach; ?>
        </select>
        <?php $name = 'target'; $id = 'op-target'; $label = 'Target (for ops on another empire)'; $optional = true; $options = $opTargets;
        include dirname(__DIR__) . '/partials/empire_select.php'; ?>
        <?php $skipped = $opSkipped; include dirname(__DIR__) . '/partials/skipped.php'; ?>
        <button type="submit">Cast</button>
        <button type="submit" formaction="/empire/act/op_chance" class="secondary">Check the chance</button>
    </form>
</section>
<?php endif; ?>

<?php if ($ops !== [] && $opGroups !== null): ?>
<section class="card">
    <h2>Books</h2>
    <p>You have learned <?= count($learned) ?> of the <?= $maxGroups ?> books you may learn. A book is learned for good.</p>
    <ul>
    <?php foreach ($opGroups['groups'] as $g => $gdef):
        $spells = array_keys(array_filter($ops, static fn(array $d): bool => ($d['group'] ?? null) === $g)); ?>
        <li><strong><?= e($lang->name((string)$g, 'op_group')) ?></strong>:
            <?= e(implode(', ', array_map(fn($k) => $lang->name((string)$k, 'op'), $spells))) ?>
            <?php if (in_array($g, $learned, true)): ?> (learned)
            <?php elseif ($gdef['races'] !== [] && !in_array($s->race, $gdef['races'], true)): ?> (not for your people)
            <?php elseif (count($learned) < $maxGroups): ?>
                <form method="post" action="/empire/act/learn_group" class="inline">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="back" value="/empire/war">
                    <input type="hidden" name="group" value="<?= e((string)$g) ?>">
                    <button type="submit">Learn</button>
                </form>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($orders !== []): ?>
<section class="card">
    <h2>Expeditions</h2>
    <?php if (!$calendar): ?>
        <form method="post" action="/empire/act/send_order" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="/empire/war">
            <label for="order">Expedition</label>
            <select id="order" name="order" required>
                <?php foreach ($orders as $k => $def): ?>
                    <option value="<?= e($k) ?>"><?= e($lang->name($k, 'order')) ?> (<?= e($def['turns'] ?? 1) ?> turns, away <?= e($def['travel_minutes']) ?> minutes, sends <?= e($def['units'] === 'all' ? 'any units' : $unitList($def['units'])) ?>)</option>
                <?php endforeach; ?>
            </select>
            <fieldset>
                <legend>Forces to send</legend>
                <?php $group = 'units'; $labels = $unitNames; $have = $owned; $prefix = 'order';
                include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
            <button type="submit">Send</button>
        </form>
    <?php endif; ?>
    <?php if ($expeditions !== []): ?>
        <h3>On their way</h3>
        <ul>
            <?php foreach ($expeditions as $x): ?>
                <li><?= e($lang->name($x['order'], 'order')) ?>: <?= e($items($x['units'], 'unit')) ?>, back <?= e($when($x['arrives_at'])) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
<?php endif; ?>
