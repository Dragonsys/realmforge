<?php /** @var \RealmForge\Core\Lang $lang @var list<string> $paragraphs @var ?string $updated the date the admin's text was saved */ ?>
<section class="card privacy">
    <h1><?= e($lang->t('privacy.title')) ?></h1>
    <?php foreach ($paragraphs as $p): ?>
        <p><?= nl2br(e($p), false) ?></p>
    <?php endforeach; ?>
    <?php if ($updated !== null): ?>
        <p class="muted"><?= e(strtr($lang->t('privacy.updated'), ['{date}' => $updated])) ?></p>
    <?php endif; ?>
</section>
