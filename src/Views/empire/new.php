<?php /** @var ?array $flash @var array $round @var array $choices @var ?string $closed @var bool $signup a tournament's sign-up window @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang @var \RealmForge\Core\Images $img */ ?>
<section class="card narrow">
    <h1><?= e($lang->page('found')) ?></h1>
    <?php if ($flash !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if ($closed !== null): ?>
    <p class="notice error" role="status"><?= e($closed) ?></p>
    <p class="muted"><?= e($round['name']) ?> is under way and you cannot found <?= e($lang->aTerm('empire')) ?> in it. Watch its
        <a href="/rankings"><?= e(mb_strtolower($lang->page('rankings'))) ?></a> and <a href="/news"><?= e(mb_strtolower($lang->page('news'))) ?></a>, and come back when the next round starts.</p>
    <?php else: ?>
    <?php if ($signup): ?>
    <p class="notice ok" role="status"><?= e($round['name']) ?> is a tournament and starts <?= e(gmdate('j M Y, H:i', $round['starts_at'])) ?> UTC. Found
        your <?= e($lang->term('empire')) ?> now: nobody joins after the start, and everyone starts equal.</p>
    <?php endif; ?>
    <p>Choose a name for your realm in <?= e($round['name']) ?>. You cannot change it later in this round.</p>
    <form method="post" action="<?= e($paths->url('/empire/new')) ?>">
        <?= $csrf->field() ?>
        <label for="name"><?= e($lang->term('empire', true)) ?> name</label>
        <input id="name" name="name" type="text" required minlength="3" maxlength="32">
        <?php foreach ($choices as $choice => $options): ?>
            <fieldset>
                <legend><?= e($lang->name($choice, 'choice')) ?></legend>
                <?php foreach ($options as $i => $option): ?>
                    <label class="choice">
                        <input type="radio" name="<?= e($choice) ?>" value="<?= e($option) ?>" <?= $i === 0 ? 'required' : '' ?>>
                        <?= $choice === 'race' ? $img->tag('races', $option, 'icon') : '' ?><?= e($lang->name($option, $choice)) ?>
                    </label>
                <?php endforeach; ?>
            </fieldset>
        <?php endforeach; ?>
        <button type="submit">Found my <?= e($lang->term('empire')) ?></button>
    </form>
    <?php endif; ?>
</section>
