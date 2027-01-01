<?php
/**
 * @var ?array $round @var bool $open @var ?array $flash
 * @var array<string,mixed> $character the player's character, described (Saga\Overview::describe())
 * @var array<string,mixed> $fight the fight the character is in (Saga\FightStore)
 * @var array<string,mixed> $monster the monster's entry in the ruleset
 * @var bool $canFlee
 * @var list<array{round:int, text:string}> $story what happened in the last round
 * @var list<string> $buffs the keys of the buffs on the character
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
?>
<section class="card narrow">
    <h1><?= e(ucfirst($lang->name($fight['foe'], 'monster'))) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if (!$open): ?><p class="notice error" role="status"><?= e($lang->t('saga.over')) ?></p><?php endif; ?>
    <dl class="facts">
        <dt><?= e($lang->t('saga.foe_health', ['level' => $fight['foe_level']])) ?></dt>
        <dd><?= e($lang->number($fight['foe_hp'])) ?> / <?= e($lang->number($fight['foe_max_hp'])) ?></dd>
        <dt><?= e($character['name']) ?></dt>
        <dd><?= e($lang->number($character['hp'])) ?> / <?= e($lang->number($character['max_hp'])) ?></dd>
        <dt><?= e($lang->t('saga.round_n', ['round' => $fight['rounds'] + 1])) ?></dt>
        <dd><?= $buffs === [] ? '' : e(implode(', ', array_map(fn(string $k): string => $lang->name($k, 'buff'), $buffs))) ?></dd>
    </dl>
</section>

<section class="card narrow">
    <?php if ($story === []): ?>
        <p><?= e($lang->t('saga.fight_begins', ['monster' => $fight['foe']])) ?></p>
    <?php else: ?>
        <h2><?= e($lang->t('saga.last_round', ['round' => $fight['rounds']])) ?></h2>
        <ul>
            <?php foreach ($story as $line): ?><li><?= e($line['text']) ?></li><?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <form method="post" action="<?= e($paths->url('/fight/attack')) ?>" class="inline">
        <?= $csrf->field() ?>
        <button type="submit" <?= $open ? '' : 'disabled' ?>><?= e($lang->t('saga.attack')) ?></button>
    </form>
    <?php if ($canFlee): ?>
        <form method="post" action="<?= e($paths->url('/fight/flee')) ?>" class="inline">
            <?= $csrf->field() ?>
            <button type="submit" <?= $open ? '' : 'disabled' ?>><?= e($lang->t('saga.flee')) ?></button>
        </form>
    <?php endif; ?>
</section>
