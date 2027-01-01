<?php
/**
 * @var ?array $round @var bool $open @var ?array $flash
 * @var list<array{group:string, question:string, options:list<array{key:string, name:string, about:?string, bonus:string}>}> $groups the choices a new character makes
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
?>
<section class="card narrow">
    <h1><?= e($lang->page('character')) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if ($round === null): ?>
        <p><?= e($lang->t('saga.none')) ?></p>
    <?php elseif (!$open): ?>
        <p><?= e($lang->t('saga.over')) ?></p>
    <?php else: ?>
        <p class="muted"><?= e($lang->t('saga.no_character')) ?></p>
        <form method="post" action="<?= e($paths->url('/character/create')) ?>">
            <?= $csrf->field() ?>
            <label for="character_name"><?= e($lang->t('saga.character_name')) ?></label>
            <input id="character_name" name="name" type="text" required minlength="3" maxlength="32" autocomplete="off">
            <?php foreach ($groups as $g): ?>
                <fieldset>
                    <legend><?= e($g['question']) ?></legend>
                    <?php foreach ($g['options'] as $i => $o): $id = 'choice_' . $g['group'] . '_' . $o['key']; ?>
                        <label class="choice" for="<?= e($id) ?>">
                            <input id="<?= e($id) ?>" type="radio" name="choice[<?= e($g['group']) ?>]" value="<?= e($o['key']) ?>" <?= $i === 0 ? 'required' : '' ?>>
                            <span>
                                <strong><?= e($o['name']) ?></strong><?= $o['bonus'] !== '' ? ' <span class="muted">(' . e($o['bonus']) . ')</span>' : '' ?>
                                <?php if ($o['about'] !== null): ?><br><span class="muted"><?= e($o['about']) ?></span><?php endif; ?>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            <?php endforeach; ?>
            <button type="submit"><?= e($lang->t('saga.create')) ?></button>
        </form>
    <?php endif; ?>
</section>
