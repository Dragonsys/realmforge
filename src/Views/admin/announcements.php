<?php /** @var array $rows @var int $now @var \RealmForge\Core\Csrf $csrf */ include __DIR__ . '/nav.php'; ?>
<h1>Announcements</h1>
<section class="card">
    <h2>Post one</h2>
    <form method="post" action="/admin/announcements">
        <?= $csrf->field() ?>
        <label for="message">Message (shown at the top of every page)</label>
        <input id="message" name="message" type="text" required maxlength="500">
        <label for="hours">Show it for this many hours (blank: until you delete it)</label>
        <input id="hours" name="hours" type="number" min="1" max="8760">
        <button type="submit">Post</button>
    </form>
</section>
<section class="card">
    <h2>All announcements</h2>
    <?php if ($rows === []): ?>
        <p class="muted">None yet.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Message</th><th>Posted (UTC)</th><th>Shown until</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $a): ?>
            <tr class="<?= $a['expires_at'] !== null && $a['expires_at'] <= $now ? 'muted' : '' ?>">
                <td><?= e($a['message']) ?></td>
                <td><?= e(gmdate('Y-m-d H:i', $a['created_at'])) ?></td>
                <td><?= $a['expires_at'] === null ? 'deleted by hand' : e(gmdate('Y-m-d H:i', $a['expires_at'])) . ($a['expires_at'] <= $now ? ' (over)' : '') ?></td>
                <td>
                    <form method="post" action="/admin/announcements/<?= e($a['announcement_id']) ?>/delete" class="inline">
                        <?= $csrf->field() ?>
                        <button type="submit" class="small secondary">Delete</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</section>
