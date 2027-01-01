<?php
/**
 * @var ?array $round @var bool $open @var ?array $flash
 * @var array<string,mixed> $character the player's character, described (Saga\Overview::describe())
 * @var ?array<string,mixed> $fight the fight (Saga\FightStore), null when there is no such fight for this character
 * @var bool $asFoe whether the reader is the one a duel was fought against
 * @var string $foe the other side's name
 * @var string $result how it went for the reader
 * @var list<array{round:int, text:string}> $story
 * @var string $outcome what the end paid or cost, in words
 * @var string $list the address of the list of fights
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
?>
<section class="card narrow">
    <?php if ($fight === null): ?>
        <h1><?= e($lang->page('fights')) ?></h1>
        <p class="notice error" role="status"><?= e($lang->t('error.no_such_fight')) ?></p>
        <p><a href="<?= e($paths->url('/fights')) ?>"><?= e($lang->t('saga.all_fights')) ?></a></p>
    <?php else: ?>
        <h1><?= e($lang->t($fight['kind'] === 'duel' ? 'saga.duel_title' : 'saga.fight_title', ['other' => $foe, 'monster' => $fight['foe']])) ?></h1>
        <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
        <p class="muted"><?= e(gmdate('j M H:i', $fight['started_at'])) ?> UTC<?= $fight['place'] !== null ? ', ' . e($lang->name($fight['place'], 'place')) : '' ?>.
            <?= e($lang->t('saga.result_' . $result)) ?>. <?= e($lang->t('saga.rounds_played', ['rounds' => $fight['rounds']])) ?></p>
        <?php if ($outcome !== '' && $fight['status'] !== 'active'): ?><p><?= e($outcome) ?></p><?php endif; ?>
        <?php if ($fight['status'] === 'active'): ?><p><a href="<?= e($paths->url('/fight')) ?>"><?= e($lang->t('saga.back_to_fight')) ?></a></p><?php endif; ?>
        <?php $last = null; ?>
        <?php foreach ($story as $line): ?>
            <?php if ($line['round'] !== $last): ?>
                <?php if ($last !== null): ?></ul><?php endif; ?>
                <h3><?= e($lang->t('saga.round_n', ['round' => $line['round']])) ?></h3><ul>
                <?php $last = $line['round']; ?>
            <?php endif; ?>
            <li><?= e($line['text']) ?></li>
        <?php endforeach; ?>
        <?php if ($last !== null): ?></ul><?php endif; ?>
        <p><a href="<?= e($paths->url('/fights')) ?>"><?= e($lang->t('saga.all_fights')) ?></a></p>
    <?php endif; ?>
</section>
