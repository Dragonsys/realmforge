<?php
/**
 * The ship's page of a Traders game: its turns with the warning when they are nearly full, its score and the galactic date.
 * @var ?array $round @var bool $open @var ?array $flash
 * @var array<string,mixed> $ship the player's ship, described (Traders\Overview::describe())
 * @var array{day:int, hundredths:int, text:string} $gsd
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
$turns = $ship['turns'];
?>
<section class="card narrow">
    <h1><?= e($ship['name']) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if (!$open): ?><p class="notice error" role="status"><?= e($lang->t('traders.over')) ?></p><?php endif; ?>
    <?php if ($turns['full']): ?>
        <p class="notice error" role="status"><?= e($lang->t('turns.full', ['max' => $turns['max']])) ?></p>
    <?php elseif ($turns['near']): ?>
        <p class="notice" role="status"><?= e($lang->t('turns.near', ['turns' => $turns['held'], 'max' => $turns['max']])) ?>
            <?= e(strtr($lang->t('turns.full_in'), ['{time}' => $lang->span($turns['full_in'])])) ?></p>
    <?php endif; ?>
    <dl class="facts">
        <dt><?= e($lang->t('traders.gsd')) ?></dt>
        <dd><?= e($lang->t('traders.gsd_is', ['date' => $gsd['text']])) ?></dd>
        <dt><?= e($lang->t('traders.where')) ?></dt>
        <dd><?= e($ship['sector']['name']) ?> <span class="muted">(<?= e($lang->name($ship['sector']['zone'], 'terrain')) ?>)</span></dd>
        <dt><?= e($lang->t('traders.turns')) ?></dt>
        <dd><?= e($lang->t('traders.turns_held', ['turns' => $lang->number($turns['held']), 'max' => $lang->number($turns['max'])])) ?>
            <span class="muted"><?= e($lang->t('traders.turns_rate', ['turns' => $turns['per_tick'], 'minutes' => $turns['tick_minutes']])) ?></span></dd>
        <dt><?= e($lang->t('traders.jump_cost')) ?></dt>
        <dd><?= e($lang->t('traders.turns_a_jump', ['n' => $lang->number($ship['turn_multiplier'])])) ?></dd>
        <dt><?= e($lang->t('traders.turns_used')) ?></dt>
        <dd><?= e($lang->number($ship['turns_used'])) ?></dd>
        <dt><?= e($lang->t('traders.explored')) ?></dt>
        <dd><?= e($lang->number($ship['explored'])) ?></dd>
        <dt><?= e($lang->name('score', 'ranking')) ?></dt>
        <dd><?= e($lang->number($ship['score'])) ?> <span class="muted"><?= e($lang->t('traders.rank_n', ['rank' => $ship['rank']])) ?></span></dd>
    </dl>
    <p><a href="<?= e($paths->url('/navigate')) ?>"><?= e($lang->page('navigate')) ?></a></p>
</section>

<section class="card narrow">
    <h2><?= e($lang->t('traders.reminder')) ?></h2>
    <p class="muted"><?= e($lang->t('traders.reminder_about')) ?></p>
    <form method="post" action="<?= e($paths->url('/ship/reminder')) ?>">
        <?= $csrf->field() ?>
        <input type="hidden" name="on" value="<?= $ship['reminder'] ? '0' : '1' ?>">
        <button type="submit" class="small"><?= e($lang->t($ship['reminder'] ? 'traders.reminder_off' : 'traders.reminder_on')) ?></button>
    </form>
</section>
