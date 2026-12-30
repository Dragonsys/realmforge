<?php
/**
 * Why some empires are not offered as a choice.
 * @var list<array{name:string, reason:string}> $skipped
 */
?>
<?php if ($skipped !== []): ?>
    <details class="skipped">
        <summary><?= count($skipped) === 1 ? 'Why is 1 ' . e($lang->term('empire')) . ' not listed?' : 'Why are ' . e(count($skipped)) . ' ' . e($lang->term('empires')) . ' not listed?' ?></summary>
        <ul>
            <?php foreach ($skipped as $skip): ?><li><strong><?= e($skip['name']) ?>:</strong> <?= e($skip['reason']) ?></li><?php endforeach; ?>
        </ul>
    </details>
<?php endif; ?>
