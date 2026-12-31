<?php
/**
 * @var ?array $round @var bool $open @var ?array $flash
 * @var array<string,mixed> $character the player's character, described (Saga\Overview::describe())
 * @var array{place:string, for:string, actions:list<string>, exits:list<array{place:string, cost:array<string,int>, may:bool, why:?string}>} $here
 * @var array<string,array<string,mixed>> $places the ruleset's places
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
$about = static fn(string $key): ?string => $lang->has("place.$key.about") ? $lang->t("place.$key.about") : null;
$cost = static function (array $spent) use ($lang): string {
    $parts = [];
    foreach ($spent as $budget => $amount) {
        $parts[] = $lang->number($amount) . ' ' . mb_strtolower($lang->name($budget, 'budget'));
    }
    return implode(', ', $parts);
};
?>
<section class="card narrow">
    <h1><?= e($lang->name($here['place'], 'place')) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if (!$open): ?><p class="notice error" role="status"><?= e($lang->t('saga.over')) ?></p><?php endif; ?>
    <?php if ($about($here['place']) !== null): ?><p><?= e((string)$about($here['place'])) ?></p><?php endif; ?>
    <?php if ($here['for'] !== 'both'): ?><p class="muted"><?= e($lang->t($here['for'] === 'dead' ? 'saga.for_dead' : 'saga.for_living')) ?></p><?php endif; ?>
    <p class="muted"><?= e($lang->t('saga.you_are', ['name' => $character['name']])) ?>
        <?php foreach ($character['budgets'] as $key => $budget): ?><?= e($lang->name($key, 'budget')) ?>: <?= e($lang->number($budget['left'])) ?>. <?php endforeach; ?></p>
</section>

<section class="card narrow">
    <h2><?= e($lang->t('saga.exits')) ?></h2>
    <?php if ($here['exits'] === []): ?>
        <p><?= e($lang->t('saga.no_exits')) ?></p>
    <?php else: ?>
        <ul>
            <?php foreach ($here['exits'] as $exit): ?>
                <li>
                    <form method="post" action="<?= e($paths->url('/place/move')) ?>" class="inline">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="to" value="<?= e($exit['place']) ?>">
                        <button type="submit" class="small" <?= $exit['may'] && $open ? '' : 'disabled' ?>><?= e($lang->t('saga.go')) ?></button>
                    </form>
                    <strong><?= e($lang->name($exit['place'], 'place')) ?></strong>
                    <?php if ($exit['cost'] !== []): ?><span class="muted">(<?= e($cost($exit['cost'])) ?>)</span><?php endif; ?>
                    <?php if ($exit['why'] !== null): ?><span class="muted"><?= e($lang->t('saga.why_' . $exit['why'])) ?></span><?php endif; ?>
                    <?php if ($about($exit['place']) !== null): ?><br><span class="muted"><?= e((string)$about($exit['place'])) ?></span><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
