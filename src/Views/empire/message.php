<?php
/**
 * One conversation, oldest message first, with a reply form at the end. The notices thread has no reply form, and
 * neither does any thread when players may not write to each other ($canWrite is false).
 *
 * @var array{thread_id:int, other_id:?int, other:string, subject:string, notices:bool,
 *     messages:list<array{message_id:int, mine:bool, body:string, sent_at:int}>} $thread
 * @var bool $canWrite @var array<int,string> $names user id => empire name @var string $me @var \RealmForge\Core\Csrf $csrf
 */
$other = $thread['notices'] ? $lang->t('messages.realm') : ($names[$thread['other_id']] ?? $thread['other']);
?>
<h1><?= e($thread['notices'] ? 'Notices' : $thread['subject']) ?></h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>
<p class="muted"><?= $thread['notices'] ? 'Things that happened to your ' . e($lang->term('empire')) . ' and need your attention.' : 'A conversation with ' . e($other) . '.' ?>
    <a href="<?= e($paths->url('/messages')) ?>">Back to messages</a></p>

<?php $ui->open('messages.thread', 'thread'); ?>
    <?php foreach ($thread['messages'] as $m): ?>
        <article class="card message<?= $m['mine'] ? ' mine' : '' ?>">
            <p class="muted"><?= e($m['mine'] ? 'You' : $other) ?>, <?= e(gmdate('j M Y H:i', $m['sent_at'])) ?> UTC</p>
            <div class="message-body"><?= nl2br(e($m['body'])) ?></div>
        </article>
    <?php endforeach; ?>
<?php $ui->close(); ?>

<?php if (!$thread['notices'] && $canWrite): ?>
<?php $ui->open('messages.reply'); ?>
    <form method="post" action="<?= e($paths->url('/empire/act/reply_message')) ?>" class="stack wide">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="<?= e($paths->url('/messages/' . $thread['thread_id'])) ?>">
        <input type="hidden" name="thread" value="<?= e($thread['thread_id']) ?>">
        <label for="reply-body">Reply</label>
        <textarea id="reply-body" name="body" rows="8" maxlength="5000" required></textarea>
        <button type="submit">Send</button>
    </form>
<?php $ui->close(); ?>
<?php endif; ?>

<?php $ui->open('messages.delete', ''); ?>
<form method="post" action="<?= e($paths->url('/empire/act/delete_thread')) ?>">
    <?= $csrf->field() ?>
    <input type="hidden" name="back" value="<?= e($paths->url('/messages')) ?>">
    <input type="hidden" name="thread" value="<?= e($thread['thread_id']) ?>">
    <button type="submit" class="small secondary">Delete this conversation</button>
</form>
<?php $ui->close(); ?>
<?= $ui->place('messages') ?>
