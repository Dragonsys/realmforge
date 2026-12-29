<?php
/**
 * One computer player's calls to the language model. @var int $userId @var string $name @var list<array<string,mixed>> $calls @var int $spent
 */
include __DIR__ . '/nav.php';
?>
<h1>Calls to the model: <?= e($name) ?></h1>
<p><a href="/admin/computer-players">Back to the computer players</a></p>
<section class="card">
    <p class="muted">The latest calls (kept 30 days). An excerpt is what the model answered, cleaned and shortened; the key is never stored here.
        Spent today (UTC): <?= e(\RealmForge\Core\ComputerLlmLog::dollars($spent)) ?>.</p>
    <?php if ($calls === []): ?>
        <p>There are no calls yet.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>When (UTC)</th><th>Kind</th><th>Model</th><th>Result</th><th>Tokens in / out</th><th>Cost</th><th>Moves kept / dropped</th><th>Excerpt</th></tr></thead>
        <tbody>
        <?php foreach ($calls as $c): ?>
            <tr>
                <td><?= e(gmdate('Y-m-d H:i:s', $c['created_at'])) ?></td>
                <td><?= e($c['kind']) ?></td>
                <td><?= e($c['model']) ?></td>
                <td><?= e($c['status'] === 'cutoff' ? 'cut off' : $c['status']) ?></td>
                <td><?= e($c['prompt_tokens']) ?> / <?= e($c['completion_tokens']) ?></td>
                <td><?= e(\RealmForge\Core\ComputerLlmLog::dollars($c['cost_micro'])) ?></td>
                <td><?= e($c['moves']) ?> / <?= e($c['dropped']) ?></td>
                <td><?= e($c['excerpt']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</section>
