<?php /** @var ?string $error @var \Realmforge\Core\Csrf $csrf */ ?>
<section class="card narrow">
    <h1>Admin sign-in</h1>
    <?php if ($error !== null): ?>
        <p class="notice error" role="alert"><?= e($error) ?></p>
    <?php endif; ?>
    <form method="post" action="/admin/login">
        <?= $csrf->field() ?>
        <label for="password">Admin password</label>
        <input type="password" id="password" name="password" autocomplete="current-password" required autofocus>
        <button type="submit">Sign in</button>
    </form>
</section>
