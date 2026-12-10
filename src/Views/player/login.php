<?php /** @var ?string $error @var string $old @var \Realmforge\Core\Csrf $csrf */ ?>
<section class="card narrow">
    <h1>Sign in</h1>
    <?php if ($error !== null): ?><p class="notice error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="/login">
        <?= $csrf->field() ?>
        <label for="login">Player name or email</label>
        <input id="login" name="login" type="text" required autocomplete="username" value="<?= e($old) ?>">
        <label for="password">Password</label>
        <input id="password" name="password" type="password" required autocomplete="current-password">
        <button type="submit">Sign in</button>
    </form>
    <p class="muted">New here? <a href="/signup">Sign up</a>.</p>
</section>
