<?php /** @var ?array $flash @var array $tokens @var ?string $newToken @var int $max @var \RealmForge\Core\Csrf $csrf */ ?>
<h1><?= e($lang->page('tokens')) ?></h1>
<?php if ($flash !== null): ?>
    <p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p>
<?php endif; ?>
<?php if ($newToken !== null): ?>
    <?php $ui->open('tokens.new', 'card report'); ?>
        <h2>Your new token</h2>
        <pre class="code"><?= e($newToken) ?></pre>
        <p>Programs send it in a header: <code>Authorization: Bearer <?= e($newToken) ?></code>. Keep it secret, because it can
            do anything you can do in the game. Only a fingerprint of it is stored, so it cannot be shown again.</p>
    <?php $ui->close(); ?>
<?php endif; ?>
<?php $ui->open('tokens.list'); ?>
    <h2>Your tokens</h2>
    <p>A token lets a program or app of your own play through the game's JSON API at <code>/api/v1</code>. You may
        have <?= e($max) ?> at a time.</p>
    <?php if ($tokens === []): ?>
        <p class="muted">You have no tokens.</p>
    <?php else: ?>
        <div class="table-wrap">
        <table>
            <thead><tr><th>Name</th><th>Made (UTC)</th><th>Last used (UTC)</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($tokens as $t): ?>
                <tr>
                    <td><?= e($t['name']) ?></td>
                    <td><?= e(gmdate('Y-m-d H:i', $t['created_at'])) ?></td>
                    <td><?= $t['last_used_at'] === null ? 'never' : e(gmdate('Y-m-d H:i', $t['last_used_at'])) ?></td>
                    <td>
                        <form method="post" action="/account/tokens/<?= e($t['token_id']) ?>/delete" class="inline">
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
    <?php if (count($tokens) < $max): ?>
        <form method="post" action="/account/tokens" class="row">
            <?= $csrf->field() ?>
            <label for="token-name">New token named</label>
            <input id="token-name" name="name" type="text" required maxlength="64" placeholder="my phone">
            <button type="submit">Make a token</button>
        </form>
    <?php endif; ?>
<?php $ui->close(); ?>
<?= $ui->place('tokens') ?>
