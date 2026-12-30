<?php
/**
 * Diplomacy: what waits for the player's answer, the empire's alliance, treaties, wars and aid.
 *
 * @var \RealmForge\Engine\Empire $empire @var \RealmForge\Rulesets\RulesetInterface $rules @var array $treatyTypes
 * @var array $treaties @var array $wars @var ?array $alliance @var array $members @var array $invitations
 * @var bool $alliancesOn (diplomacy.alliances) @var array $invited @var array $allianceRankings @var ?int $allianceSize
 * @var int $now @var bool $nationsOn (diplomacy.nations) @var bool $votingOn (the members elect their leader) @var bool $relationsOn (relations between alliances)
 * @var string $leaderTitle @var ?array $nation the alliance's election and term (NationService::status()) @var array $electionHistory
 * @var array $relations the alliance's wars and treaties @var list<array{alliance_id:int, name:string, tag:string, members:int, score:int}> $relatable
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
$leaderNow = $alliance !== null && $alliance['leader_id'] === $empire->id;
$relationOffers = $leaderNow ? array_filter($relations, static fn(array $r): bool => $r['status'] === 'pending' && !$r['proposed_by_me']) : [];
$title = $nationsOn ? $leaderTitle : 'leader';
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

<?php if ($invitations !== [] || $offers !== [] || $relationOffers !== []): ?>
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
        <?php foreach ($relationOffers as $r): ?>
            <li>Your <?= e($lang->term('alliance')) ?> is offered <?= e($lang::article($lang->name((string)$r['type'], 'treaty'))) ?> by
                <strong><?= e($r['other']) ?></strong> [<?= e($r['other_tag']) ?>]
                <?= $button('accept_alliance_treaty', ['relation' => $r['relation_id']], 'Accept') ?>
                <?= $button('decline_alliance_treaty', ['relation' => $r['relation_id']], 'Decline', true) ?></li>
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
        <p>You are in <strong><?= e($alliance['name']) ?></strong> [<?= e($alliance['tag']) ?>]<?= $leader ? ($nationsOn ? ', and you are its ' . e($title) : ', and you lead it') : '' ?>.
            Members never fight each other.</p>
        <div class="table-wrap">
        <table>
            <thead><tr><th>Member</th><th class="num">Score</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($members as $m): ?>
                <tr><td><?= e($m['name']) ?><?= $m['empire_id'] === $alliance['leader_id'] ? ' (' . e($title) . ')' : '' ?></td>
                    <td class="num"><?= e($lang->number($m['score'])) ?></td>
                    <td><?= $leader && $m['empire_id'] !== $empire->id ? $button('remove_member', ['empire' => $m['empire_id']], 'Remove', true) : '' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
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
        <?php if ($nation !== null && $votingOn): ?>
            <h3>Choosing the <?= e($title) ?></h3>
            <?php $election = $nation['election']; ?>
            <?php if ($election === null): ?>
                <p>The <?= e($title) ?> has led since <?= e($when($nation['leader_since'])) ?><?= $nation['term_ends'] !== null ? '; the next election is called on ' . e($when($nation['term_ends'])) : '' ?>.</p>
            <?php else: ?>
                <p>An election is open until <?= e($when($election['closes_at'])) ?> (<?= e($lang->span(max(0, $election['closes_at'] - $now))) ?> left).
                    <?= e($election['voted']) ?> of <?= e($election['members']) ?> members have voted. Until it ends, the <?= e($title) ?> keeps the powers.</p>
                <?php if ($election['candidates'] !== []): ?>
                    <div class="table-wrap">
                    <table>
                        <thead><tr><th>Candidate</th><th class="num">Votes</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($election['candidates'] as $c): ?>
                            <tr><td><?= e($c['name']) ?><?= $election['my_vote'] === $c['empire_id'] ? ' (your vote)' : '' ?></td>
                                <td class="num"><?= e($c['votes']) ?></td>
                                <td><?= $election['my_vote'] === $c['empire_id'] ? '' : $button('vote_leader', ['empire' => $c['empire_id']], 'Vote') ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                <?php else: ?>
                    <p class="muted">No one is standing yet.</p>
                <?php endif; ?>
                <?php if (!$election['standing']): ?>
                    <p><?= $button('stand_for_leader', [], 'Stand for ' . $title) ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($nation['motions'] !== null && $election === null && !$leader): ?>
                <p><?= e($nation['motions']['filed']) ?> of the <?= e($nation['motions']['needed']) ?> motions of no confidence it takes to call an election are filed.
                    <?= $nation['motions']['mine'] ? '' : $button('no_confidence', [], 'File a motion of no confidence', true) ?></p>
            <?php endif; ?>
            <?php if ($electionHistory !== []): ?>
                <p class="muted">Past elections:
                    <?= e(implode('; ', array_map(static fn(array $h): string => gmdate('j M', $h['closed_at']) . ' '
                        . ($h['result'] === 'failed' ? 'no winner' : ($h['winner'] ?? '?') . ($h['result'] === 'kept' ? ' stayed' : ' elected')), $electionHistory))) ?>.</p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($relationsOn): ?>
            <h3>Relations with other <?= e($lang->term('alliances')) ?></h3>
            <?php if ($relations === []): ?>
                <p>Your <?= e($lang->term('alliance')) ?> is at war with no one and holds no <?= e($lang->term('treaty')) ?>.</p>
            <?php else: ?>
                <div class="table-wrap">
                <table>
                    <thead><tr><th>With</th><th>Relation</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($relations as $r): ?>
                        <tr><td><?= e($r['other']) ?> [<?= e($r['other_tag']) ?>]</td>
                            <td><?= $r['kind'] === 'war' ? e($lang->page('war')) : e($lang->name((string)$r['type'], 'treaty')) ?></td>
                            <td><?php if ($r['kind'] === 'war'): ?><?= $r['proposed_by_me'] ? 'you declared it' : 'they declared it' ?>, since <?= e($when((int)$r['started_at'])) ?>
                                <?php elseif ($r['status'] === 'active'): ?>in force<?= $r['binding_until'] !== null && $r['binding_until'] > 0 && $r['binding_until'] !== $r['started_at'] ? ', binding until ' . e($when($r['binding_until'])) : '' ?>
                                <?php else: ?><?= $r['proposed_by_me'] ? 'offered, waiting for their answer' : 'offered to you' ?><?php endif; ?></td>
                            <td><?php if ($leader): ?>
                                <?php if ($r['kind'] === 'war' && $r['proposed_by_me']): ?><?= $button('end_alliance_war', ['alliance' => $r['other_id']], 'Call it off', true) ?>
                                <?php elseif ($r['kind'] === 'treaty' && $r['status'] === 'active'): ?><?= $button('end_alliance_treaty', ['relation' => $r['relation_id']], 'End', true) ?>
                                <?php elseif ($r['kind'] === 'treaty' && $r['proposed_by_me']): ?><?= $button('withdraw_alliance_treaty', ['relation' => $r['relation_id']], 'Withdraw', true) ?>
                                <?php endif; ?>
                            <?php endif; ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
            <?php if ($leader && $relatable !== []): ?>
                <form method="post" action="<?= e($paths->url('/empire/act/declare_alliance_war')) ?>" class="row">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="back" value="<?= e($paths->url('/empire/diplomacy')) ?>">
                    <label for="relation-war"><?= e($lang->term('alliance', true)) ?></label>
                    <select id="relation-war" name="alliance">
                        <?php foreach ($relatable as $a): ?><option value="<?= e($a['alliance_id']) ?>"><?= e($a['name']) ?> [<?= e($a['tag']) ?>]</option><?php endforeach; ?>
                    </select>
                    <button type="submit" class="small">Declare war</button>
                </form>
                <?php if ($treatyTypes !== []): ?>
                    <form method="post" action="<?= e($paths->url('/empire/act/propose_alliance_treaty')) ?>" class="row">
                        <?= $csrf->field() ?>
                        <input type="hidden" name="back" value="<?= e($paths->url('/empire/diplomacy')) ?>">
                        <label for="relation-treaty"><?= e($lang->term('alliance', true)) ?></label>
                        <select id="relation-treaty" name="alliance">
                            <?php foreach ($relatable as $a): ?><option value="<?= e($a['alliance_id']) ?>"><?= e($a['name']) ?> [<?= e($a['tag']) ?>]</option><?php endforeach; ?>
                        </select>
                        <label for="relation-type"><?= e($lang->term('treaty', true)) ?></label>
                        <select id="relation-type" name="type">
                            <?php foreach ($treatyTypes as $k => $def): ?><?php if (!isset($def['requires'])): ?><option value="<?= e($k) ?>"><?= e($lang->name($k, 'treaty')) ?></option><?php endif; ?><?php endforeach; ?>
                        </select>
                        <button type="submit" class="small">Offer</button>
                    </form>
                <?php endif; ?>
            <?php elseif ($leader): ?>
                <p class="muted">There is no other <?= e($lang->term('alliance')) ?> to deal with.</p>
            <?php else: ?>
                <p class="muted">Only the <?= e($title) ?> sets these.</p>
            <?php endif; ?>
        <?php endif; ?>
        <p><?= $button('leave_alliance', [], 'Leave the ' . $lang->term('alliance'), true) ?></p>
    <?php else: ?>
        <form method="post" action="<?= e($paths->url('/empire/act/create_alliance')) ?>" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire/diplomacy')) ?>">
            <p>Found <?= e($lang->aTerm('alliance')) ?><?= $allianceSize !== null ? ' of up to ' . e($allianceSize) . ' ' . e($lang->term('empires')) : '' ?>. You lead it and invite the others.</p>
            <label for="alliance-name">Name</label>
            <input id="alliance-name" name="name" maxlength="32" required>
            <label for="alliance-tag">Tag</label>
            <input id="alliance-tag" name="tag" maxlength="5" required>
            <button type="submit">Found it</button>
        </form>
    <?php endif; ?>
    <?php if ($allianceRankings !== []): ?>
        <h3><?= e($lang->term('alliances', true)) ?></h3>
        <div class="table-wrap">
        <table>
            <thead><tr><th><?= e($lang->term('alliance', true)) ?></th><th class="num">Members</th><th class="num">Score</th></tr></thead>
            <tbody>
            <?php foreach ($allianceRankings as $a): ?>
                <tr><td><?= e($a['name']) ?> [<?= e($a['tag']) ?>]</td><td class="num"><?= e($a['members']) ?></td><td class="num"><?= e($lang->number($a['score'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($treatyTypes !== []): ?>
<?php $ui->open('diplomacy.treaties'); ?>
    <h2><?= e($lang->term('treaties', true)) ?></h2>
    <?php $mineOrActive = array_filter($treaties, static fn(array $t): bool => $t['status'] === 'active' || $t['proposed_by_me']); ?>
    <?php if ($mineOrActive !== []): ?>
        <div class="table-wrap">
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
        </div>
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
        <p>No <?= e($lang->term('empire')) ?> can receive aid from you yet. First sign <?= e($lang->aTerm('treaty')) ?> that allows it.</p>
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
