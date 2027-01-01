<?php
/**
 * @var ?array $round @var bool $open @var ?array $flash
 * @var array<string,mixed> $character the player's character, described (Saga\Overview::describe())
 * @var list<array{group:string, name:string, bonus:string}> $bonuses what the character's own picks added to it
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
$c = $character;
?>
<section class="card narrow">
    <h1><?= e($c['name']) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if (!$open): ?><p class="notice error" role="status"><?= e($lang->t('saga.over')) ?></p><?php endif; ?>
    <?php if (!$c['alive']): ?><p class="notice error" role="status"><?= e($lang->t('saga.fallen')) ?></p><?php endif; ?>
    <p class="muted"><?php foreach ($bonuses as $i => $b): ?><?= $i > 0 ? ' · ' : '' ?><?= e($b['name']) ?><?php endforeach; ?></p>
    <dl class="facts">
        <dt><?= e($lang->t('saga.level')) ?></dt>
        <dd><?= e($lang->number($c['level'])) ?><?= $c['top_level'] ? ' ' . e($lang->t('saga.top_level')) : '' ?></dd>
        <dt><?= e($lang->t('saga.xp')) ?></dt>
        <dd><?= e($lang->number($c['xp'])) ?><?= $c['xp_next'] !== null ? ' ' . e($lang->t('saga.xp_next', ['next' => $lang->number($c['xp_next'])])) : '' ?></dd>
        <dt><?= e($lang->t('saga.hp')) ?></dt>
        <dd><?= e($lang->number($c['hp'])) ?> / <?= e($lang->number($c['max_hp'])) ?></dd>
        <dt><?= e($lang->t('saga.gold')) ?></dt>
        <dd><?= e($lang->number($c['gold'])) ?></dd>
        <dt><?= e($lang->t('saga.bank')) ?></dt>
        <dd><?= e($lang->number($c['bank'])) ?></dd>
        <dt><?= e($lang->t('saga.score')) ?></dt>
        <dd><?= e($lang->number($c['score'])) ?><?= $c['rank'] !== null ? ' ' . e($lang->t('saga.rank', ['rank' => $c['rank']])) : '' ?></dd>
        <dt><?= e($lang->t('saga.where')) ?></dt>
        <dd><a href="<?= e($paths->url('/place')) ?>"><?= e($lang->name($c['here']['place'], 'place')) ?></a></dd>
    </dl>
</section>

<section class="card narrow">
    <h2><?= e($lang->t('saga.stats')) ?></h2>
    <?php if ($c['points'] > 0 && $open): ?>
        <p><?= e($lang->t($c['points'] === 1 ? 'saga.points_one' : 'saga.points', ['points' => $c['points']])) ?></p>
        <form method="post" action="<?= e($paths->url('/character/points')) ?>">
            <?= $csrf->field() ?>
            <?php foreach ($c['stats'] as $key => $stat): $id = 'points_' . $key; ?>
                <label for="<?= e($id) ?>"><?= e($lang->name($key, 'stat')) ?> <span class="muted">(<?= e($lang->number($stat['value'])) ?>)</span></label>
                <input id="<?= e($id) ?>" name="points[<?= e($key) ?>]" type="number" min="0" max="<?= e((string)min($c['points'], max(0, $stat['max'] - $stat['value']))) ?>" value="0">
            <?php endforeach; ?>
            <button type="submit"><?= e($lang->t('saga.spend')) ?></button>
        </form>
    <?php else: ?>
        <dl class="facts">
            <?php foreach ($c['stats'] as $key => $stat): ?>
                <dt><?= e($lang->name($key, 'stat')) ?></dt>
                <dd><?= e($lang->number($stat['value'])) ?></dd>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
</section>

<section class="card narrow">
    <h2><?= e($lang->t('saga.budgets')) ?></h2>
    <dl class="facts">
        <?php foreach ($c['budgets'] as $key => $budget): ?>
            <dt><?= e($lang->name($key, 'budget')) ?></dt>
            <dd><?= e($lang->number($budget['left'])) ?><?= $budget['carry'] ? ' <span class="muted">' . e($lang->t('saga.carries', ['max' => $lang->number($budget['max'])])) . '</span>' : '' ?></dd>
        <?php endforeach; ?>
    </dl>
    <p class="muted"><?= e($lang->t('saga.next_day', ['when' => gmdate('j M H:i', $c['next_day_at']) . ' UTC'])) ?></p>
    <?php if ($c['last_day'] !== null && $c['last_day']['notes'] !== []): ?>
        <h3><?= e($lang->t('saga.last_day', ['day' => $c['last_day']['day_no']])) ?></h3>
        <ul>
            <?php foreach ($c['last_day']['notes'] as $note): ?><li><?= e($lang->t('note.' . $note['key'], $note['params'])) ?></li><?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<?php if ($c['news'] !== []): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('saga.news')) ?></h2>
        <ul class="news">
            <?php foreach ($c['news'] as $n): ?>
                <li><span class="muted"><?= e(gmdate('j M H:i', $n['created_at'])) ?></span> <?= e($lang->t('news.' . $n['event'], $n['params'])) ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
