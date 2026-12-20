<?php /** @var ?string $error @var ?array{user_id:int, name:string, role:string} $candidate @var \RealmForge\Core\Csrf $csrf */ ?>
<?php $candidate ??= null; ?>
<section class="card narrow">
    <h1>Admin sign-in</h1>
    <?php if ($error !== null): ?>
        <p class="notice error" role="alert"><?= e($error) ?></p>
    <?php endif; ?>
    <?php if ($candidate !== null): ?>
        <h2>Sign in as <?= e($candidate['name']) ?></h2>
        <p class="muted">You are signed in to the game with the admin role <?= e(\RealmForge\Core\AdminRoles::label($candidate['role'])) ?>.
            Type your own password again to open the admin panel.</p>
        <form method="post" action="/admin/login">
            <?= $csrf->field() ?>
            <input type="hidden" name="mode" value="player">
            <label for="own-password">Your password</label>
            <input type="password" id="own-password" name="own_password" autocomplete="current-password" required>
            <button type="submit">Sign in as <?= e($candidate['name']) ?></button>
        </form>
        <h2>Or use the server password</h2>
    <?php else: ?>
        <p class="muted">Admins who play sign in to the game first, then come back here and type their own password again.</p>
    <?php endif; ?>
    <form method="post" action="/admin/login">
        <?= $csrf->field() ?>
        <label for="password">Admin password</label>
        <input type="password" id="password" name="password" autocomplete="current-password" required>
        <button type="submit">Sign in</button>
    </form>
</section>
