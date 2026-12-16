<?php
/**
 * The empire's latest news of the page's kind.
 * @var list<array{text:string, at:int}> $recent @var string $sectionKey the section key: war.recent, diplomacy.recent or market.recent
 */
$sectionKey ??= 'war.recent';
?>
<?php if ($recent !== []): ?>
<?php $ui->open($sectionKey); ?>
    <h2>Lately</h2>
    <ul class="recent">
        <?php foreach ($recent as $r): ?><li><span class="muted"><?= e(gmdate('j M H:i', $r['at'])) ?></span> <?= e($r['text']) ?></li><?php endforeach; ?>
    </ul>
<?php $ui->close(); ?>
<?php endif; ?>
