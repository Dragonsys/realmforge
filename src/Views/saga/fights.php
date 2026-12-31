<?php
/**
 * @var ?array $round @var bool $open @var ?array $flash
 * @var array<string,mixed> $character the player's character, described (Saga\Overview::describe())
 * @var list<array{fight:array<string,mixed>, asFoe:bool, foe:string, result:string, url:string}> $rows
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
?>
<section class="card narrow">
    <h1><?= e($lang->page('fights')) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if ($character['fight'] !== null): ?><p class="notice error" role="status"><?= e($lang->t('saga.in_fight')) ?> <a href="<?= e($paths->url('/fight')) ?>"><?= e($lang->t('saga.back_to_fight')) ?></a></p><?php endif; ?>
    <?php if ($rows === []): ?>
        <p><?= e($lang->t('saga.no_fights')) ?></p>
    <?php else: ?>
        <div class="table-wrap">
        <table>
            <thead><tr><th><?= e($lang->t('saga.when')) ?></th><th><?= e($lang->t('saga.against')) ?></th><th><?= e($lang->t('saga.how_it_went')) ?></th><th><?= e($lang->t('saga.rounds')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): $f = $row['fight']; ?>
                <tr>
                    <td><a href="<?= e($row['url']) ?>"><?= e(gmdate('j M H:i', $f['started_at'])) ?></a></td>
                    <td><?= e($row['foe']) ?> <span class="muted"><?= e($lang->t($f['kind'] === 'duel' ? ($row['asFoe'] ? 'saga.duel_challenged' : 'saga.duel_challenger') : 'saga.level_n', ['level' => $f['foe_level']])) ?></span></td>
                    <td><?= e($lang->t('saga.result_' . $row['result'])) ?></td>
                    <td><?= e($lang->number($f['rounds'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</section>
