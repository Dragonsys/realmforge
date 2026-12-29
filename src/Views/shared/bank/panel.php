<?php
/**
 * The bank (shared feature `bank`): accounts to move resources between, holdings bought for a term, and the interest
 * the bank pays. A family or ruleset may override this view.
 *
 * @var \RealmForge\Shared\Bank\BankService $bank @var \RealmForge\Core\Lang $lang @var \RealmForge\Core\Csrf $csrf
 * @var array<string,int> $resources the owner's resources @var list<array<string,mixed>> $holdings
 * @var array<string,float> $rates today's rate per holding type @var int $now @var string $back the page to return to
 */
$res = static fn(string $k): string => $lang->name($k, 'resource');
$pct = static fn(float $r): string => $lang->number(round($r * 100, 2)) . '%';
?>
<?php if ($bank->accounts() !== [] || $bank->interest() !== []): ?>
<?php $ui->open('bank.accounts'); ?>
    <h2>Accounts</h2>
    <?php if ($bank->interest() !== []): ?>
        <p><?= e(implode(' ', array_map(static fn(string $k, array $i): string => 'The bank pays ' . $pct((float)$i['rate']) . ' on '
            . $res($k) . ' every ' . $lang->number($i['every']) . ' hours' . (isset($i['cap']) ? ', at most ' . $lang->number($i['cap']) . ' at a time' : '') . '.',
            array_keys($bank->interest()), $bank->interest()))) ?></p>
    <?php endif; ?>
    <?php if ($bank->accounts() !== []): ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Account</th><th class="num">Held</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($bank->accounts() as $k => $a): $rate = (float)($a['rate'] ?? 1); $fee = (float)($a['fee'] ?? 0); ?>
            <tr>
                <td><?= e($lang->name($k, 'account')) ?>: <?= e($res($a['from'])) ?> into <?= e($res($a['to'])) ?><?=
                    $rate != 1 ? e(' at ' . $lang->number($rate) . ' each') : '' ?><?= $fee > 0 ? e(', fee ' . $pct($fee)) : '' ?></td>
                <td class="num"><?= e($lang->number($resources[$a['to']] ?? 0)) ?> <?= e($res($a['to'])) ?></td>
                <td>
                    <form method="post" action="<?= e($paths->url('/empire/act/deposit')) ?>" class="row">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="back" value="<?= e($back) ?>">
                        <input type="hidden" name="account" value="<?= e($k) ?>">
                        <input name="amount" type="number" min="1" max="<?= e(max(1, $resources[$a['from']] ?? 0)) ?>" value="1" aria-label="How much <?= e($res($a['from'])) ?> to put in">
                        <button type="submit" class="small"<?= ($resources[$a['from']] ?? 0) < 1 ? ' disabled' : '' ?>>Put in</button>
                    </form>
                    <form method="post" action="<?= e($paths->url('/empire/act/withdraw')) ?>" class="row">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="back" value="<?= e($back) ?>">
                        <input type="hidden" name="account" value="<?= e($k) ?>">
                        <input name="amount" type="number" min="1" max="<?= e(max(1, $resources[$a['to']] ?? 0)) ?>" value="1" aria-label="How much <?= e($res($a['to'])) ?> to take out">
                        <button type="submit" class="small secondary"<?= ($resources[$a['to']] ?? 0) < 1 ? ' disabled' : '' ?>>Take out</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>
<?php if ($bank->holdingTypes() !== []): ?>
<?php $ui->open('bank.holdings'); ?>
    <h2>Holdings</h2>
    <p>Put resources in for a term. A holding cashed in at the end of the term pays its rate on top; cash it in early and you get back only what you put in.</p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Holding</th><th>Term</th><th class="num">Pays</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($bank->holdingTypes() as $k => $h): ?>
            <tr>
                <td><?= e($lang->name($k, 'holding')) ?> (<?= e($res($h['resource'])) ?>)</td>
                <td><?= e($lang->number($h['term'])) ?> days</td>
                <td class="num"><?= e($pct($rates[$k] ?? (float)$h['rate'])) ?></td>
                <td>
                    <form method="post" action="<?= e($paths->url('/empire/act/invest')) ?>" class="row">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="back" value="<?= e($back) ?>">
                        <input type="hidden" name="holding" value="<?= e($k) ?>">
                        <input name="amount" type="number" min="1" max="<?= e(max(1, $resources[$h['resource']] ?? 0)) ?>" value="1" aria-label="How much <?= e($res($h['resource'])) ?> to invest">
                        <button type="submit" class="small"<?= ($resources[$h['resource']] ?? 0) < 1 ? ' disabled' : '' ?>>Invest</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($holdings === []): ?>
        <p>You hold nothing yet.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Yours</th><th class="num">Amount</th><th class="num">Rate</th><th>Due</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($holdings as $h): $early = $now < $h['due_at']; ?>
            <tr>
                <td><?= e($lang->name($h['holding'], 'holding')) ?></td>
                <td class="num"><?= e($lang->number($h['amount'])) ?> <?= e($res($h['resource'])) ?></td>
                <td class="num"><?= e($pct($h['rate'])) ?></td>
                <td><?= e(gmdate('j M H:i', $h['due_at'])) ?> UTC</td>
                <td>
                    <form method="post" action="<?= e($paths->url('/empire/act/cash_in')) ?>" class="row">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="back" value="<?= e($back) ?>">
                        <input type="hidden" name="holding" value="<?= e($h['id']) ?>">
                        <button type="submit" class="small<?= $early ? ' secondary' : '' ?>"><?= $early ? 'Cash in early (no interest)' : 'Cash in' ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>
