<?php
/**
 * Diplomacy: what waits for the player's answer, the empire's alliance, treaties, wars and aid.
 *
 * @var \RealmForge\Engine\Empire $empire @var \RealmForge\Rulesets\RulesetInterface $rules @var array $treatyTypes
 * @var array $treaties @var array $wars @var ?array $alliance @var array $members @var array $invitations
 * @var bool $alliancesOn (diplomacy.alliances) @var array $invited @var array $allianceRankings @var ?int $allianceSize
 * @var array $aidTypes (empty when diplomacy.aid is off)
 * @var list<array{empire_id:int, name:string}> $others @var list<array{empire_id:int, name:string}> $aidTargets
 * @var list<array{name:string, reason:string}> $aidSkipped @var list<array{empire_id:int, name:string}> $inviteTargets
 * @var list<array{empire_id:int, name:string}> $treatyTargets @var list<array{empire_id:int, name:string}> $warTargets
 * @var list<array{text:string, at:int}> $recent @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang
 */
include dirname(__DIR__) . '/partials/items.php';
$when = static fn(int $t): string => gmdate('j M H:i', $t) . ' UTC';
$calendar = $rules->turnModel() === \RealmForge\Rulesets\TurnModel::WorldCalendar;
$button = static function (string $action, array $fields, string $label, bool $secondary = false) use ($csrf, $paths): string {
    $hidden = '';
    foreach ($fields as $k => $v) {
        $hidden .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    return '<form method="post" action="' . e($paths->url('/empire/act/' . $action)) . '" class="inline">' . $csrf->field()
        . '<input type="hidden" name="back" value="' . e($paths->url('/empire/diplomacy')) . '">' . $hidden
        . '<button type="submit" class="small' . ($secondary ? ' secondary' : '') . '">' . e($label) . '</button></form>';
};
$offers = array_filter($treaties, static fn(array $t): bool => $t['status'] === 'pending' && !$t['proposed_by_me']);
// a custom treaty's terms in words: "30% of the army defends, 10% tribute, binding 48 hours"
$termWords = static function (?array $terms): string {
    $parts = [];
    foreach ($terms ?? [] as $k => $v) {
        $parts[] = match ($k) {
            'defend' => round($v * 100) . '% of the army defends',
            'covert' => round($v * 100) . '% of the agents guard',
            'tribute' => round($v * 100) . '% of the acceptor\'s income as tribute',
            'binding_hours' => 'binding ' . (int)$v . ' hours',
            default => $k,
        };
    }
    return implode(', ', $parts);
};
$termLabels = ['defend' => 'Army that defends (share)', 'covert' => 'Agents that guard (share)',
    'tribute' => 'Tribute from the acceptor (share)', 'binding_hours' => 'Binding (hours)'];
?>
<h1><?= e($lang->page('diplomacy')) ?></h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>

<?php if ($invitations !== [] || $offers !== []): ?>
<?php $ui->open('diplomacy.waiting', 'card waiting'); ?>
    <h2>Waiting for your answer</h2>
    <ul>
        <?php foreach ($invitations as $i): ?>
            <li>An invitation to join the <?= e($lang->term('alliance')) ?> <strong><?= e($i['name']) ?></strong> [<?= e($i['tag']) ?>]
                <?= $button('join_alliance', ['alliance' => $i['alliance_id']], 'Join') ?>
                <?= $button('decline_invite', ['alliance' => $i['alliance_id']], 'Decline', true) ?></li>
        <?php endforeach; ?>
        <?php foreach ($offers as $t): ?>
            <li><strong><?= e($t['other']) ?></strong> offers you <?= e($lang::article($lang->name($t['type'], 'treaty'))) ?>
                <?= $t['terms'] !== null ? '(' . e($termWords($t['terms'])) . ')' : '' ?>
                <?= $button('accept_treaty', ['treaty' => $t['treaty_id']], 'Accept') ?>
                <?= $button('decline_treaty', ['treaty' => $t['treaty_id']], 'Decline', true) ?></li>
        <?php endforeach; ?>
    </ul>
<?php $ui->close(); ?>
<?php endif; ?>

<?php $sectionKey = 'diplomacy.recent'; include dirname(__DIR__) . '/partials/recent.php'; ?>

<?php if ($alliancesOn): ?>
<?php $ui->open('diplomacy.alliance'); ?>
    <h2><?= e($lang->term('alliance', true)) ?></h2>
    <?php if ($alliance !== null): ?>
        <?php $leader = $alliance['leader_id'] === $empire->id; ?>
        <p>You are in <strong><?= e($alliance['name']) ?></strong> [<?= e($alliance['tag']) ?>]<?= $leader ? ', and you lead it' : '' ?>.
            Members never fight each other.</p>
        <table>
            <thead><tr><th>Member</th><th class="num">Score</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($members as $m): ?>
                <tr><td><?= e($m['name']) ?><?= $m['empire_id'] === $alliance['leader_id'] ? ' (leader)' : '' ?></td>
                    <td class="num"><?= e($lang->number($m['score'])) ?></td>
                    <td><?= $leader && $m['empire_id'] !== $empire->id ? $button('remove_member', ['empire' => $m['empire_id']], 'Remove', true) : '' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($invited !== []): ?>
            <p>Invited, waiting for an answer: <?= e(implode(', ', array_column($invited, 'name'))) ?>.</p>
        <?php endif; ?>
        <?php if ($leader && $inviteTargets !== []): ?>
            <form method="post" action="<?= e($paths->url('/empire/act/invite')) ?>" class="row">
                <?= $csrf->field() ?>
                <input type="hidden" name="back" value="<?= e($paths->url('/empire/diplomacy')) ?>">
                <?php $name = 'empire'; $id = 'invite-empire'; $label = 'Invite'; $optional = false; $options = $inviteTargets;
                include dirname(__DIR__) . '/partials/empire_select.php'; ?>
                <button type="submit" class="small">Invite</button>
            </form>
        <?php elseif ($leader): ?>
            <p class="muted">Every other <?= e($lang->term('empire')) ?> is in <?= e($lang->aTerm('alliance')) ?> or already invited.</p>
        <?php endif; ?>
        <p><?= $button('leave_alliance', [], 'Leave the ' . $lang->term('alliance'), true) ?></p>
    <?php else: ?>
        <form method="post" action="<?= e($paths->url('/empire/act/create_alliance')) ?>" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire/diplomacy')) ?>">
            <p>Found <?= e($lang->aTerm('alliance')) ?><?= $allianceSize !== null ? ' of up to ' . e($allianceSize) . ' ' . e($lang->term('empires')) : '' ?>; you lead it and invite the others.</p>
            <label for="alliance-name">Name</label>
            <input id="alliance-name" name="name" maxlength="32" required>
            <label for="alliance-tag">Tag</label>
            <input id="alliance-tag" name="tag" maxlength="5" required>
            <button type="submit">Found it</button>
        </form>
    <?php endif; ?>
    <?php if ($allianceRankings !== []): ?>
        <h3><?= e($lang->term('alliances', true)) ?></h3>
        <table>
            <thead><tr><th><?= e($lang->term('alliance', true)) ?></th><th class="num">Members</th><th class="num">Score</th></tr></thead>
            <tbody>
            <?php foreach ($allianceRankings as $a): ?>
                <tr><td><?= e($a['name']) ?> [<?= e($a['tag']) ?>]</td><td class="num"><?= e($a['members']) ?></td><td class="num"><?= e($lang->number($a['score'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($treatyTypes !== []): ?>
<?php $ui->open('diplomacy.treaties'); ?>
    <h2><?= e($lang->term('treaties', true)) ?></h2>
    <?php $mineOrActive = array_filter($treaties, static fn(array $t): bool => $t['status'] === 'active' || $t['proposed_by_me']); ?>
    <?php if ($mineOrActive !== []): ?>
        <table>
            <thead><tr><th><?= e($lang->term('treaty', true)) ?></th><th>With</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($mineOrActive as $t): ?>
                <tr>
                    <td><?= e($lang->name($t['type'], 'treaty')) ?>
                        <?php if (isset($treatyTypes[$t['type']]['proposer']) || isset($treatyTypes[$t['type']]['acceptor'])): ?>
                            <br><span class="muted"><?= $t['role'] === 'proposer' ? 'you proposed it' : 'you accepted it' ?></span>
                        <?php endif; ?></td><td><?= e($t['other']) ?></td>
                    <td><?php if ($t['status'] === 'active'): ?>in force<?= $t['binding_until'] !== null ? ', binding until ' . e($when($t['binding_until'])) : '' ?>
                        <?php else: ?>offered, waiting for their answer<?php endif; ?>
                        <?php if ($t['terms'] !== null): ?><br><span class="muted"><?= e(ucfirst($termWords($t['terms']))) ?></span><?php endif; ?>
                        <?php if ($t['paid'] !== []): ?><br><span class="muted">Tribute paid so far: <?= e($items($t['paid'], 'resource')) ?></span><?php endif; ?>
                        <?php if ($t['received'] !== []): ?><br><span class="muted">Tribute received so far: <?= e($items($t['received'], 'resource')) ?></span><?php endif; ?></td>
                    <td><?php if ($t['status'] === 'active'): ?>
                            <?php foreach ($treatyTypes as $k => $def): ?>
                                <?php if (($def['requires'] ?? null) === $t['type']): ?>
                                    <?= $button('propose_treaty', ['target' => $t['other_id'], 'type' => $k], 'Offer ' . $lang::article($lang->name($k, 'treaty'))) ?>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?= $button('end_treaty', ['treaty' => $t['treaty_id']], 'End', true) ?>
                        <?php else: ?><?= $button('withdraw_treaty', ['treaty' => $t['treaty_id']], 'Withdraw', true) ?><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php elseif ($offers === []): ?>
        <p>You have no <?= e($lang->term('treaties')) ?>.</p>
    <?php endif; ?>
    <?php if ($treatyTargets !== []): ?>
        <form method="post" action="<?= e($paths->url('/empire/act/propose_treaty')) ?>" class="row">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire/diplomacy')) ?>">
            <?php $name = 'target'; $id = 'treaty-target'; $label = 'Offer'; $optional = false; $options = $treatyTargets;
            include dirname(__DIR__) . '/partials/empire_select.php'; ?>
            <label for="treaty-type"><?= e($lang->term('treaty', true)) ?></label>
            <select id="treaty-type" name="type">
                <?php foreach ($treatyTypes as $k => $def): ?><option value="<?= e($k) ?>"><?= e($lang->name($k, 'treaty')) ?></option><?php endforeach; ?>
            </select>
            <button type="submit" class="small">Offer</button>
        </form>
        <?php foreach ($treatyTypes as $k => $def): ?>
            <?php if (!is_array($def['custom'] ?? null)) { continue; } ?>
            <form method="post" action="<?= e($paths->url('/empire/act/propose_treaty')) ?>" class="row">
                <?= $csrf->field() ?>
                <input type="hidden" name="back" value="<?= e($paths->url('/empire/diplomacy')) ?>">
                <input type="hidden" name="type" value="<?= e($k) ?>">
                <?php $name = 'target'; $id = 'custom-target-' . $k; $label = 'Offer ' . $lang::article($lang->name($k, 'treaty')) . ' to'; $optional = false;
                $options = $treatyTargets; include dirname(__DIR__) . '/partials/empire_select.php'; ?>
                <?php foreach ($def['custom'] as $term => [$low, $high]): ?>
                    <label for="term-<?= e($k . '-' . $term) ?>"><?= e($termLabels[$term] ?? $term) ?></label>
                    <input type="number" id="term-<?= e($k . '-' . $term) ?>" name="terms[<?= e($term) ?>]"
                        min="<?= e($low) ?>" max="<?= e($high) ?>" step="<?= $term === 'binding_hours' ? '1' : '0.01' ?>"
                        placeholder="<?= e($low . '–' . $high) ?>">
                <?php endforeach; ?>
                <button type="submit" class="small">Offer</button>
            </form>
        <?php endforeach; ?>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php $ui->open('diplomacy.wars'); ?>
    <h2>Wars</h2>
    <?php if ($wars === []): ?>
        <p>You are at war with no one.</p>
    <?php else: ?>
        <ul>
            <?php foreach ($wars as $w): ?>
                <li><?= $w['declared_by_me'] ? 'You declared war on ' : '' ?><?= e($w['other']) ?><?= $w['declared_by_me'] ? '' : ' declared war on you' ?>
                    (<?= e($when($w['declared_at'])) ?>)
                    <?= $w['declared_by_me'] ? $button('end_war', ['target' => $w['other_id']], 'Call it off', true) : '' ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($warTargets !== []): ?>
        <form method="post" action="<?= e($paths->url('/empire/act/declare_war')) ?>" class="row">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire/diplomacy')) ?>">
            <?php $name = 'target'; $id = 'war-target'; $label = 'Declare war on'; $optional = false; $options = $warTargets;
            include dirname(__DIR__) . '/partials/empire_select.php'; ?>
            <button type="submit" class="small">Declare war</button>
        </form>
    <?php endif; ?>
<?php $ui->close(); ?>

<?php if ($aidTypes !== [] && !$calendar && $others !== []): ?>
<?php $ui->open('diplomacy.aid'); ?>
    <h2>Send aid</h2>
    <p class="muted">Aid goes to <?= e($lang->aTerm('empire')) ?> whose <?= e($lang->term('treaty')) ?> with you allows it (<?= e(implode(', ', array_map(fn(string $k): string => $lang->name($k, 'treaty'), array_keys($aidTypes)))) ?>).
        It costs <?= e($rules->diplomacy()['aid_turns']) ?> turn<?= $rules->diplomacy()['aid_turns'] === 1 ? '' : 's' ?>.</p>
    <?php if ($aidTargets === []): ?>
        <p>No <?= e($lang->term('empire')) ?> can receive aid from you yet: first sign <?= e($lang->aTerm('treaty')) ?> that allows it.</p>
    <?php else: ?>
        <form method="post" action="<?= e($paths->url('/empire/act/send_aid')) ?>" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire/diplomacy')) ?>">
            <?php $name = 'target'; $id = 'aid-target'; $label = 'To'; $optional = false; $options = $aidTargets;
            include dirname(__DIR__) . '/partials/empire_select.php'; ?>
            <fieldset>
                <legend>Stores</legend>
                <?php $group = 'resources'; $labels = []; foreach (array_keys($rules->resources()) as $k) { $labels[$k] = $lang->name($k, 'resource'); }
                $have = $empire->state->resources; $prefix = 'aid'; include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
            <fieldset>
                <legend>Forces</legend>
                <?php $group = 'units'; $have = array_filter($empire->state->units, static fn(int $n): bool => $n > 0); $labels = [];
                foreach (array_keys($have) as $k) { $labels[$k] = $lang->name($k, 'unit'); }
                include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
            <button type="submit">Send aid</button>
        </form>
    <?php endif; ?>
    <?php $skipped = $aidSkipped; include dirname(__DIR__) . '/partials/skipped.php'; ?>
<?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('diplomacy') ?>
