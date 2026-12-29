<?php
/**
 * @var array $rows @var string $search @var int $page @var int $pages @var int $total @var bool $playable
 * @var \RealmForge\Core\Csrf $csrf
 */
include __DIR__ . '/nav.php';
$link = static fn(int $p): string => '/admin/players?' . http_build_query(array_filter(['q' => $search, 'page' => $p > 1 ? $p : null]));
?>
<h1>Players</h1>
<section class="card">
    <form method="get" action="/admin/players" class="row">
        <label for="q">Name or email starts with</label>
        <input id="q" name="q" type="text" maxlength="190" value="<?= e($search) ?>">
        <button type="submit">Search</button>
    </form>
    <p class="muted"><?= e($total) ?> player(s)<?= $search !== '' ? ' found' : '' ?>.</p>
    <?php if ($rows !== []): ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Player</th><th>Email</th><th>Joined (UTC)</th><th>Last sign-in</th><th>Admin role</th><th>Ban</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $p): ?>
            <tr class="<?= $p['banned'] ? 'bad' : '' ?>">
                <td><a href="/admin/players/<?= e($p['user_id']) ?>"><?= e($p['username']) ?></a><?= $p['computer'] ? ' <span class="muted">(computer player)</span>' : '' ?></td>
                <td><?= e($p['email']) ?></td>
                <td><?= e(gmdate('Y-m-d', $p['created_at'])) ?></td>
                <td><?= $p['last_login'] === null ? 'never' : e(gmdate('Y-m-d H:i', $p['last_login'])) ?></td>
                <td><?= $p['admin_role'] === null ? '<span class="muted">none</span>' : e(\RealmForge\Core\AdminRoles::label($p['admin_role'])) ?></td>
                <td>
                    <?php if ($p['banned']): ?>
                        Banned<?= $p['banned_at'] !== null ? ' ' . e(gmdate('Y-m-d', $p['banned_at'])) : '' ?>:
                        <?= e($p['ban_reason'] ?? 'no reason given') ?>
                        <form method="post" action="/admin/players/<?= e($p['user_id']) ?>/unban" class="row">
                            <?= $csrf->field() ?>
                            <label class="muted" for="unban-reason-<?= e($p['user_id']) ?>">Reason</label>
                            <input id="unban-reason-<?= e($p['user_id']) ?>" name="reason" type="text" required maxlength="255">
                            <button type="submit" class="small secondary">Lift ban</button>
                        </form>
                    <?php elseif ($p['locked_until'] !== null): ?>
                        Locked until <?= e(gmdate('Y-m-d H:i', $p['locked_until'])) ?> UTC (<a href="/admin/players/<?= e($p['user_id']) ?>">open</a>)
                    <?php else: ?>
                        <form method="post" action="/admin/players/<?= e($p['user_id']) ?>/ban" class="row">
                            <?= $csrf->field() ?>
                            <label class="muted" for="reason-<?= e($p['user_id']) ?>">Reason</label>
                            <input id="reason-<?= e($p['user_id']) ?>" name="reason" type="text" required maxlength="255">
                            <button type="submit" class="small">Ban</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    <?php if ($pages > 1): ?>
        <p>Page <?= e($page) ?> of <?= e($pages) ?>
            <?php if ($page > 1): ?><a href="<?= e($link($page - 1)) ?>">Newer</a><?php endif; ?>
            <?php if ($page < $pages): ?><a href="<?= e($link($page + 1)) ?>">Older</a><?php endif; ?></p>
    <?php endif; ?>
    <p class="muted">A banned player cannot sign in; their open sessions and API tokens stop working at once. Every ban and every
        lifted ban needs a reason and goes in the player's history. Open a player to rename them, reset their password, lock the account
        for a while, sign them out everywhere or edit their game.</p>
</section>
