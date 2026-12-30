<?php
/**
 * The admin's Turn page of an Orders game. @var ?array $round the running round, or null
 * @var ?array{turn_no:int, status:string, opens_at:int, deadline:int, seconds_left:int, orders_open:bool} $turn the open turn, or null
 * @var string $deadline the open turn's deadline as the form writes it (UTC) @var int $now
 * @var ?array{sides:int, written:int, waiting:list<string>} $progress how many sides have written orders, never the orders
 * @var \RealmForge\Core\Csrf $csrf
 */
include __DIR__ . '/nav.php';
?>
<h1>Turn</h1>
<?php if ($round === null): ?>
    <p class="muted">No round is running.</p>
<?php elseif ($turn === null): ?>
    <p class="muted">No turn is open in <?= e($round['name']) ?>.</p>
<?php else: ?>
    <section class="card">
        <h2>Turn <?= (int)$turn['turn_no'] ?> of <?= e($round['name']) ?></h2>
        <dl class="facts">
            <dt>Opened</dt><dd><?= e(gmdate('Y-m-d H:i', $turn['opens_at'])) ?> UTC</dd>
            <dt>Settled at</dt><dd><?= e(gmdate('Y-m-d H:i', $turn['deadline'])) ?> UTC, in <?= e(round($turn['seconds_left'] / 3600, 1)) ?> hours</dd>
            <dt>Orders</dt><dd><?= $turn['orders_open'] ? 'open' : 'closed: the lock before the deadline has begun' ?></dd>
        </dl>
        <form method="post" action="/admin/turn/deadline" class="stack">
            <?= $csrf->field() ?>
            <label for="deadline">New deadline (UTC, as year-month-day hour:minute)</label>
            <input id="deadline" name="deadline" type="text" value="<?= e($deadline) ?>" required pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}" placeholder="2027-01-05 20:00">
            <p class="muted">An earlier time settles the turn sooner and a later one gives the players longer. The time must be in the future, so to
                settle the turn now, choose a minute or two ahead and the next run of the task settles it. The change is written in the admin log.</p>
            <button type="submit">Move the deadline</button>
        </form>
    </section>
    <section class="card">
        <h2>Orders so far</h2>
        <p><?= (int)$progress['written'] ?> of <?= (int)$progress['sides'] ?> <?= e($lang->term('sides')) ?> have written orders for this turn.</p>
        <?php if ($progress['waiting'] !== []): ?>
            <p>Not yet: <?= e(implode(', ', $progress['waiting'])) ?>.</p>
        <?php endif; ?>
        <p class="muted">The orders themselves stay sealed until the turn is settled.</p>
    </section>
<?php endif; ?>
