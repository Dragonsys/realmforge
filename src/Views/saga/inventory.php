<?php
/**
 * @var ?array $round @var bool $open @var ?array $flash
 * @var array<string,mixed> $character the player's character, described (Saga\Overview::describe())
 * @var array{worn:array<string,array<string,mixed>>, carried:list<array<string,mixed>>, slots:list<string>, limits:array<string,array{held:int, limit:?int, stack:int}>} $things
 * @var array<string,array<string,mixed>> $items the ruleset's items
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
$bonus = static function (array $bonuses) use ($lang): string {
    $parts = [];
    foreach ($bonuses as $stat => $amount) {
        $parts[] = sprintf('%+d %s', $amount, $lang->name($stat, 'stat'));
    }
    return implode(', ', $parts);
};
$busy = $character['fight'] !== null || !$open;
?>
<section class="card narrow">
    <h1><?= e($lang->page('inventory')) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if (!$open): ?><p class="notice error" role="status"><?= e($lang->t('saga.over')) ?></p><?php endif; ?>
    <?php if ($character['fight'] !== null): ?><p class="notice error" role="status"><?= e($lang->t('saga.in_fight')) ?> <a href="<?= e($paths->url('/fight')) ?>"><?= e($lang->t('saga.back_to_fight')) ?></a></p><?php endif; ?>
    <p class="muted"><?= e($lang->t('saga.gold_in_hand', ['gold' => $character['gold']])) ?>
        <?= e($lang->t('saga.health_line', ['hp' => $character['hp'], 'max' => $character['max_hp']])) ?></p>
</section>

<section class="card narrow">
    <h2><?= e($lang->t('saga.worn')) ?></h2>
    <?php if ($things['slots'] === []): ?>
        <p><?= e($lang->t('saga.no_slots')) ?></p>
    <?php else: ?>
        <ul>
            <?php foreach ($things['slots'] as $slot): $item = $things['worn'][$slot] ?? null; ?>
                <li>
                    <strong><?= e($lang->name($slot, 'slot')) ?></strong>:
                    <?php if ($item === null): ?>
                        <span class="muted"><?= e($lang->t('saga.nothing_worn')) ?></span>
                    <?php else: ?>
                        <?= e($lang->name($item['item'], 'item')) ?>
                        <?php if ($item['bonus'] !== []): ?><span class="muted">(<?= e($bonus($item['bonus'])) ?>)</span><?php endif; ?>
                        <form method="post" action="<?= e($paths->url('/inventory/unequip')) ?>" class="inline">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="slot" value="<?= e($slot) ?>">
                            <button type="submit" class="small" <?= $busy ? 'disabled' : '' ?>><?= e($lang->t('saga.take_off')) ?></button>
                        </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <h3><?= e($lang->t('saga.stats')) ?></h3>
    <dl class="facts">
        <?php foreach ($character['stats'] as $key => $stat): ?>
            <dt><?= e($lang->name($key, 'stat')) ?></dt>
            <dd><?= e($lang->number($stat['value'] + ($character['gear'][$key] ?? 0))) ?>
                <?php if (($character['gear'][$key] ?? 0) !== 0): ?><span class="muted">(<?= e($lang->number($stat['value'])) ?> <?= e(sprintf('%+d', $character['gear'][$key])) ?>)</span><?php endif; ?></dd>
        <?php endforeach; ?>
    </dl>
</section>

<section class="card narrow">
    <h2><?= e($lang->t('saga.carried')) ?></h2>
    <?php if ($things['carried'] === []): ?>
        <p><?= e($lang->t('saga.nothing_carried')) ?></p>
    <?php else: ?>
        <ul>
            <?php foreach ($things['carried'] as $row): ?>
                <li>
                    <strong><?= e($lang->name($row['item'], 'item')) ?></strong>
                    <?php if ($row['quantity'] > 1): ?>&times; <?= e($lang->number($row['quantity'])) ?><?php endif; ?>
                    <span class="muted">(<?= e($lang->name($row['type'], 'itemtype')) ?><?= $row['bonus'] !== [] ? ', ' . e($bonus($row['bonus'])) : '' ?><?= $row['heal'] > 0 ? ', ' . e($lang->t('saga.heals', ['hp' => $row['heal']])) : '' ?>)</span>
                    <?php if ($row['wearable']): ?>
                        <form method="post" action="<?= e($paths->url('/inventory/equip')) ?>" class="inline">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="item" value="<?= e($row['item']) ?>">
                            <button type="submit" class="small" <?= $busy || $character['level'] < $row['min_level'] ? 'disabled' : '' ?>><?= e($lang->t('saga.put_on')) ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if ($row['usable']): ?>
                        <form method="post" action="<?= e($paths->url('/inventory/use')) ?>" class="inline">
                            <?= $csrf->field() ?>
                            <input type="hidden" name="item" value="<?= e($row['item']) ?>">
                            <button type="submit" class="small" <?= $busy || !$character['alive'] ? 'disabled' : '' ?>><?= e($lang->t('saga.use')) ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if ($character['level'] < $row['min_level']): ?><span class="muted"><?= e($lang->t('saga.why_item_level', ['need' => $row['min_level']])) ?></span><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($character['buffs'] !== []): ?>
        <h3><?= e($lang->t('saga.buffs')) ?></h3>
        <ul>
            <?php foreach ($character['buffs'] as $key => $buff): ?>
                <li><?= e($lang->name($key, 'buff')) ?> <span class="muted"><?= e(($buff['rounds'] ?? -1) < 0 ? $lang->t('saga.buff_lasting') : $lang->t('saga.buff_rounds', ['rounds' => (int)$buff['rounds']])) ?></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
