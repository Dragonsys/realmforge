<?php
/**
 * A battle report from the attacker's side: the outcome and what each side sent, lost and took.
 * @var array<string,mixed> $b the report (CombatService) @var callable $items @var callable $when
 * @var \RealmForge\Core\Lang $lang
 */
?>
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
