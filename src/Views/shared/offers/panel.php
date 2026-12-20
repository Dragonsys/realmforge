<?php
/**
 * The offers (shared feature `offers`): what is on offer to the owner now, each with what it asks and gives, when it
 * closes, and the forms to take it or turn it down. A family or ruleset may override this view.
 *
 * @var list<array{offer_id:int, kind:string, params:array<string,mixed>, price:array<string,int>, gives:array<string,mixed>,
 *     posted_at:int, expires_at:int}> $open
 * @var array<string,int> $resources the owner's resources @var int $now @var \RealmForge\Core\Lang $lang
 * @var \RealmForge\Core\Csrf $csrf
 */
include dirname(__DIR__, 2) . '/partials/items.php';
?>
<?php $ui->open('offers.list', ''); ?>
<?php if ($open === []): ?>
    <p>Nothing is on offer to you now.</p>
<?php endif; ?>
<?php foreach ($open as $o):
    $kind = $o['kind'];
    $fx = $o['gives']['effects'] ?? null;
    $short = [];
    foreach ($o['price'] as $k => $n) {
        if (($resources[$k] ?? 0) < $n) {
            $short[$k] = $n - ($resources[$k] ?? 0);
        }
    }
    $gives = [];
    if (($o['gives']['resources'] ?? []) !== []) {
        $gives[] = $items($o['gives']['resources'], 'resource');
    }
    if ($fx !== null) {
        $gives[] = implode(', ', array_map(static fn(string $m, float $v): string => $lang->modifier($m) . ' ' . $lang->change($m, $v),
            array_keys($fx['modifiers']), $fx['modifiers'])) . ' for ' . $lang->duration((int)$fx['hours'] * 3600);
    }
    ?>
<section class="card">
    <h2><?= e($lang->name($kind, 'offer')) ?></h2>
    <?php if ($lang->has("offer.$kind.desc")): ?><p><?= e($lang->t("offer.$kind.desc")) ?></p><?php endif; ?>
    <dl class="facts">
        <dt>It asks</dt><dd><?= $o['price'] === [] ? 'Nothing' : e($items($o['price'], 'resource')) ?></dd>
        <dt>It gives</dt><dd><?= $gives === [] ? 'Something of the ruleset\'s own' : e(implode('; ', $gives)) ?></dd>
        <dt>Open until</dt><dd><?= e(gmdate('j M H:i', $o['expires_at'])) ?> UTC (<?= e($lang->span($o['expires_at'] - $now)) ?> left)</dd>
    </dl>
    <form method="post" action="<?= e($paths->url('/empire/offers/' . $o['offer_id'] . '/accept')) ?>" class="inline">
        <?= $csrf->field() ?>
        <button type="submit"<?= $short === [] ? '' : ' disabled' ?>>Take it</button>
    </form>
    <form method="post" action="<?= e($paths->url('/empire/offers/' . $o['offer_id'] . '/decline')) ?>" class="inline">
        <?= $csrf->field() ?>
        <button type="submit" class="secondary">Decline</button>
    </form>
    <?php if ($short !== []): ?>
        <p class="short">You are short of <?= e($items($short, 'resource')) ?>.</p>
    <?php endif; ?>
</section>
<?php endforeach; ?>
<?php $ui->close(); ?>
