<?php
/**
 * What a covert op or spell found or did.
 * @var array<string,mixed> $r the result (OpService) @var callable $items @var callable $when
 * @var \RealmForge\Core\Lang $lang
 */
$kinds = ['units' => 'unit', 'buildings' => 'building', 'workers' => 'job', 'resources' => 'resource'];
?>
    <p><strong><?= $r['success'] ? 'It worked.' : 'It failed.' ?></strong>
        <?php if ($r['lost'] > 0): ?>You lost <?= e($lang->number((int)$r['lost'])) ?> agents.<?php endif; ?>
        <?php if ($r['exposed']): ?>Your agents were seen.<?php endif; ?></p>
    <?php if (isset($r['report'])): $t = $r['report']; ?>
        <dl class="facts">
            <dt><?= e($lang->term('empire', true)) ?></dt><dd><?= e($t['name']) ?>, score <?= e($lang->number((int)$t['score'])) ?></dd>
            <?php if ((int)($t['networth'] ?? 0) > 0): ?><dt>Net worth</dt><dd><?= e($lang->number((int)$t['networth'])) ?></dd><?php endif; ?>
            <dt>Population</dt><dd><?= e($lang->number((int)$t['population'])) ?></dd>
            <dt>Stores</dt><dd><?= e($items($t['resources'], 'resource')) ?></dd>
            <dt><?= e($lang->term('land', true)) ?></dt><dd><?= e($items($t['land'], 'land_type')) ?></dd>
            <dt>Buildings</dt><dd><?= e($items($t['buildings'], 'building')) ?></dd>
            <dt>Forces</dt><dd><?= e($items($t['units'], 'unit')) ?></dd>
        </dl>
    <?php elseif (isset($r['worth'])): ?>
        <p><?= e((string)$r['worth']['name']) ?> is worth <?= e($lang->number((int)$r['worth']['networth'])) ?> (score <?= e($lang->number((int)$r['worth']['score'])) ?>).</p>
    <?php elseif (isset($r['treaties'])): ?>
        <?php if ($r['treaties'] === []): ?><p><?= e((string)$r['of']) ?> has no <?= e($lang->term('treaties')) ?>.</p>
        <?php else: ?><p><?= e((string)$r['of']) ?> has <?= e($lang->term('treaties')) ?> with:</p><ul>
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
