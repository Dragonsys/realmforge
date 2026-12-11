<?php
/**
 * The empire's latest news of the page's kind.
 * @var list<array{text:string, at:int}> $recent
 */
?>
<?php if ($recent !== []): ?>
<section class="card">
    <h2>Lately</h2>
    <ul class="recent">
        <?php foreach ($recent as $r): ?><li><span class="muted"><?= e(gmdate('j M H:i', $r['at'])) ?></span> <?= e($r['text']) ?></li><?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
