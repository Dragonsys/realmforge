<?php
/**
 * The war chronicle's page.
 * @var string $title @var ?array $round @var list<array<string,mixed>> $battles @var bool $mineOnly
 * @var \RealmForge\Core\ModuleImages $modImg the module's own pictures (its banner, assets/banner.webp)
 */
?>
<?= $modImg->tag('banner', 'banner') ?>
<h1><?= e($title) ?></h1>
<?php if ($round === null): ?>
    <p>No round is running.</p>
<?php elseif ($battles === []): ?>
    <p><?= $mineOnly ? 'Your empire has fought no battles this round.' : 'No battles have been fought this round.' ?></p>
<?php else: ?>
    <?php if ($mineOnly): ?>
        <p class="muted">Only your empire's battles are shown. <a href="/account/preferences">Change this</a>.</p>
    <?php endif; ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th scope="col">When</th><th scope="col">Attacker</th><th scope="col">Defender</th><th scope="col">Attack</th><th scope="col">Outcome</th></tr></thead>
        <tbody>
        <?php foreach ($battles as $b): ?>
            <tr>
                <td><?= e(gmdate('Y-m-d H:i', (int)$b['fought_at'])) ?></td>
                <td><?= e($b['attacker']) ?></td>
                <td><?= e($b['defender']) ?></td>
                <td><?= e(str_replace('_', ' ', (string)$b['kind'])) ?></td>
                <td><?= (int)$b['won'] === 1 ? 'Attacker won' : 'Defender held' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
