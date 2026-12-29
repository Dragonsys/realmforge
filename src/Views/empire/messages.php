<?php
/**
 * The player's conversations, the latest reply first, and a form to start one.
 *
 * @var list<array{thread_id:int, other_id:?int, other:string, subject:string, last_at:int, count:int, unread:int,
 *     notices:bool}> $threads
 * @var array<int,string> $names user id => empire name @var list<array{empire_id:int, name:string, user_id:int}> $recipients
 * @var bool $canWrite whether players may write to each other (messages.players); off, only the game's notices come
 * @var \RealmForge\Core\Csrf $csrf
 */
$when = static fn(int $t): string => gmdate('j M H:i', $t) . ' UTC';
?>
<h1><?= e($lang->page('messages')) ?></h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>

<?php $ui->open('messages.list'); ?>
    <?php if ($threads === []): ?>
        <p><?= $canWrite ? 'No messages yet.' : $lang->t('messages.empty_notices') ?></p>
    <?php else: ?>
        <div class="table-wrap">
        <table class="threads">
            <thead><tr><th>With</th><th>Subject</th><th class="num"><?= e($lang->page('messages')) ?></th><th>Last</th></tr></thead>
            <tbody>
            <?php foreach ($threads as $t): ?>
                <?php
                $with = $t['notices'] ? $lang->t('messages.realm') : ($names[$t['other_id']] ?? null);
                $with = $with === null ? $t['other'] : ($t['notices'] ? $with : $with . ' (' . $t['other'] . ')');
                $subject = '<a href="' . e($paths->url('/messages/' . $t['thread_id'])) . '">' . e($t['notices'] ? 'Notices' : $t['subject']) . '</a>';
                ?>
                <tr<?= $t['unread'] > 0 ? ' class="unread"' : '' ?>>
                    <td><?= e($with) ?></td>
                    <td><?= $t['unread'] > 0 ? '<strong>' . $subject . '</strong> <span class="badge" title="' . e($t['unread']) . ' unread">' . e($t['unread']) . '</span>' : $subject ?></td>
                    <td class="num"><?= e($t['count']) ?></td>
                    <td><?= e($when($t['last_at'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
<?php $ui->close(); ?>

<?php if ($canWrite): ?>
<?php $ui->open('messages.new'); ?>
    <h2>New message</h2>
    <?php if ($recipients === []): ?>
        <p>There is no one else in this round to write to yet.</p>
    <?php else: ?>
        <form method="post" action="<?= e($paths->url('/empire/act/send_message')) ?>" class="stack wide">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/messages')) ?>">
            <label for="message-to">To</label>
            <select id="message-to" name="to" required>
                <option value="">Choose <?= e($lang->aTerm('empire')) ?></option>
                <?php foreach ($recipients as $r): ?>
                    <option value="<?= e($r['user_id']) ?>"><?= e($r['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <label for="message-subject">Subject</label>
            <input id="message-subject" name="subject" maxlength="100" required>
            <label for="message-body">Message</label>
            <textarea id="message-body" name="body" rows="12" maxlength="5000" required></textarea>
            <button type="submit">Send</button>
        </form>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php else: ?>
<?php $ui->open('messages.new', ''); ?>
    <p class="muted"><?= e($lang->t('messages.notices_only')) ?></p>
<?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('messages') ?>
