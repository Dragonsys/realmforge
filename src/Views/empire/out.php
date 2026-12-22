<?php
/**
 * An empire that is out of play: how it fell, and whether it may start again.
 * @var \RealmForge\Engine\Empire $empire @var array{allowed:bool, reason:?string, at:int, left:int} $restart
 * @var array<string,list<string>> $choices @var array $round @var int $now
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang @var ?array $flash
 */
$wait = $restart['allowed'] && $restart['at'] > $now;
?>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>
<section class="card narrow">
    <h1><?= e($empire->name) ?>: <?= e($lang->name($empire->status, 'status')) ?></h1>
    <p>
        <?= e($lang->t('out.fell', ['reason' => (string)$empire->outReason])) ?>
        <?php if ($empire->outAt !== null): ?><span class="muted"><?= e(gmdate('j M Y H:i', $empire->outAt)) ?> UTC</span><?php endif; ?>
    </p>
    <p>Its last score was <?= e($lang->number($empire->score)) ?>.</p>
    <?php if ($restart['allowed'] && !$wait): ?>
        <h2>Start again</h2>
        <p><?= e($lang->t('out.restart_now', ['left' => $restart['left']])) ?></p>
        <form method="post" action="<?= e($paths->url('/empire/restart')) ?>">
            <?= $csrf->field() ?>
            <?php foreach ($choices as $choice => $options): ?>
                <fieldset>
                    <legend><?= e($lang->name($choice, 'choice')) ?></legend>
                    <?php foreach ($options as $i => $option): ?>
                        <label class="choice">
                            <input type="radio" name="<?= e($choice) ?>" value="<?= e($option) ?>" <?= $i === 0 ? 'required' : '' ?>>
                            <?= e($lang->name($option, $choice)) ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            <?php endforeach; ?>
            <button type="submit">Start again</button>
        </form>
    <?php elseif ($wait): ?>
        <p><?= e($lang->t('error.restart_wait', ['until' => $restart['at']])) ?></p>
    <?php else: ?>
        <p><?= e($lang->t('out.restart_never')) ?></p>
    <?php endif; ?>
</section>
