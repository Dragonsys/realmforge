<?php /** @var ?string $error @var array $old @var \RealmForge\Core\Csrf $csrf @var array $config @var \RealmForge\Core\Lang $lang */ ?>
<section class="card narrow">
    <h1>Sign up</h1>
    <?php if ($error !== null): ?><p class="notice error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="/signup">
        <?= $csrf->field() ?>
        <label for="username">Player name</label>
        <input id="username" name="username" type="text" required minlength="3" maxlength="24" autocomplete="username" value="<?= e($old['username'] ?? '') ?>">
        <label for="email">Email</label>
        <input id="email" name="email" type="email" required maxlength="190" autocomplete="email" value="<?= e($old['email'] ?? '') ?>">
        <label for="password">Password</label>
        <input id="password" name="password" type="password" required minlength="<?= e($config['security']['password_min_length'] ?? 8) ?>" maxlength="<?= e($config['security']['password_max_length'] ?? 72) ?>" autocomplete="new-password">
        <label for="password_confirm">Password again</label>
        <input id="password_confirm" name="password_confirm" type="password" required autocomplete="new-password">
        <button type="submit">Create my account</button>
    </form>
    <p class="muted"><a href="/privacy"><?= e($lang->t('privacy.signup_link')) ?></a></p>
    <p class="muted">Already playing? <a href="/login">Sign in</a>.</p>
</section>
