<?php
/**
 * War: attacks, covert ops and spells, and expeditions.
 *
 * @var \RealmForge\Engine\Empire $empire @var \RealmForge\Rulesets\RulesetInterface $rules @var bool $combat
 * @var array $ops @var array $orders @var array $attackTypes @var array $outgoing @var array $expeditions
 * @var bool $calendar @var list<array{empire_id:int, name:string}> $others @var ?array $outcome
 * @var list<array{empire_id:int, name:string}> $attackTargets @var list<array{name:string, reason:string}> $attackSkipped
 * @var list<array{text:string, at:int}> $recent
 * @var list<array{empire_id:int, name:string}> $opTargets @var list<array{name:string, reason:string}> $opSkipped
 * @var array<string,string> $opBlocked why an op can't be cast (lang error key) @var ?array $opGroups
 * @var int $maxGroups @var list<string> $learned
 * @var list<string> $camps the round's raider camps @var array<string,array> $known what the empire last saw of each
 * @var list<string> $raidTypes attack types that raid camps @var list<string> $scoutOps ops that scout camps
 * @var list<array{kind:string, id:int, at:int, age:int, stale:bool, target:string, report:array}> $reports the
 *     empire's latest battle and op reports @var int $now @var int $staleAfter seconds after which a report is greyed
 * @var list<array{empire_id:int, uid:int, name:string, rank:int, score:int, land:int, protected:bool, range:bool, friend:bool, distance:?int, reach:?bool}> $targets
 *     the other empires the player's filters keep @var array{hide:list<string>, sort:string} $filters @var int $hidden
 *     how many the filters leave out @var string $turnUnit what turns are counted in (turns or minutes) @var bool $hasMap whether the ruleset has a map
 * @var ?array $groups the group attacks (Engine\GroupAttackService::view()), null when the ruleset has none @var list<array{alliance_id:int, name:string, tag:string, members:int, score:int}> $groupAlliances
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang @var \RealmForge\Core\Images $img
 */
include dirname(__DIR__) . '/partials/items.php';
// a cost in turns, a whole number or [lowest, highest], in the unit the game counts them in
$turnCost = static function (mixed $turns) use ($turnUnit): string {
    $t = is_array($turns) ? $turns : [(int)$turns, (int)$turns];
    return \RealmForge\Engine\DayClock::formatRange($turnUnit, (int)$t[0], (int)$t[1]);
};
$s = $empire->state;
$owned = array_filter($s->units, static fn(int $n): bool => $n > 0);
$unitNames = [];
foreach ($owned as $k => $n) {
    $unitNames[$k] = $lang->name($k, 'unit');
}
$when = static fn(int $t): string => gmdate('j M H:i', $t) . ' UTC';
$unitList = static fn(array $keys): string => implode(', ', array_map(static fn(string $k): string => $lang->name($k, 'unit'), $keys));
?>
<h1><?= e($lang->page('war')) ?></h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>

<?php if ($outcome !== null && in_array($outcome['action'], ['attack', 'launch_group_attack'], true) && is_array($outcome['result']['battle'] ?? null)): ?>
    <?php $b = $outcome['result']['battle']; ?>
    <?php $ui->open('war.outcome', 'card report'); ?>
        <h2>Battle report <span class="age">just now</span></h2>
        <?php if ((int)($outcome['result']['turns'] ?? 0) > 0): ?><p class="muted">It cost <?= e($turnCost($outcome['result']['turns'])) ?>.</p><?php endif; ?>
        <?php include dirname(__DIR__) . '/partials/battle_report.php'; ?>
    <?php $ui->close(); ?>
<?php elseif ($outcome !== null && $outcome['action'] === 'raid' && is_array($outcome['result']['battle'] ?? null)): ?>
    <?php $b = $outcome['result']['battle']; ?>
    <?php $ui->open('war.outcome', 'card report'); ?>
        <h2>Raid report <span class="age">just now</span></h2>
        <?php if ((int)($outcome['result']['turns'] ?? 0) > 0): ?><p class="muted">It cost <?= e($turnCost($outcome['result']['turns'])) ?>.</p><?php endif; ?>
        <p><strong><?= $b['won'] ? 'Victory.' : 'Defeat.' ?></strong>
            Your <?= $img->tag('attack_types', (string)$b['type']) ?><?= e($lang->name((string)$b['type'], 'attack_type')) ?> on <?= e($lang->name((string)$b['camp'], 'camp')) ?> struck with
            <?= e($lang->number((float)$b['attack'])) ?> against a defence of <?= e($lang->number((float)$b['defence'])) ?>.</p>
        <dl class="facts">
            <dt>You sent</dt><dd><?= e($items($b['sent'], 'unit')) ?></dd>
            <dt>You lost</dt><dd><?= e($items($b['attacker_losses'], 'unit')) ?></dd>
            <dt>They lost</dt><dd><?= e($items($b['defender_losses'], 'unit')) ?></dd>
            <?php if ($b['gains'] !== []): ?><dt>You took</dt><dd><?= e($items($b['gains'], 'resource')) ?></dd><?php endif; ?>
            <?php if ($b['land'] !== []): ?><dt><?= e($lang->term('land', true)) ?> won</dt><dd><?= e($items($b['land'], 'land_type')) ?></dd><?php endif; ?>
        </dl>
    <?php $ui->close(); ?>
<?php elseif ($outcome !== null && $outcome['action'] === 'scout' && is_array($outcome['result']['result']['camp'] ?? null)): ?>
    <?php $c = $outcome['result']['result']['camp']; ?>
    <?php $ui->open('war.outcome', 'card report'); ?>
        <h2><?= e($lang->name((string)$c['camp'], 'camp')) ?> <span class="age">just now</span></h2>
        <dl class="facts">
            <dt>Forces</dt><dd><?= e($items($c['units'], 'unit')) ?></dd>
            <dt>Loot</dt><dd><?= e($items($c['loot'], 'resource')) ?></dd>
            <dt><?= e($lang->term('land', true)) ?></dt><dd><?= e($items($c['land'], 'land_type')) ?></dd>
        </dl>
    <?php $ui->close(); ?>
<?php elseif ($outcome !== null && $outcome['action'] === 'op_chance' && is_array($outcome['result'] ?? null)): ?>
    <?php $r = $outcome['result']; ?>
    <?php $ui->open('war.outcome', 'card report'); ?>
        <h2><?= $img->tag('ops', (string)$r['op']) ?><?= e($lang->name((string)$r['op'], 'op')) ?> on <?= e((string)$r['target']) ?></h2>
        <p>Your chance: <strong><?= e($lang->t('op_band.' . (int)$r['band'])) ?></strong>.</p>
    <?php $ui->close(); ?>
<?php elseif ($outcome !== null && $outcome['action'] === 'cast' && isset($outcome['result']['result']['queued'])): ?>
    <?php $r = $outcome['result']['result']; ?>
    <?php $ui->open('war.outcome', 'card report'); ?>
        <h2><?= $img->tag('ops', (string)$r['op']) ?><?= e($lang->name((string)$r['op'], 'op')) ?></h2>
        <p>It is under way, and happens at <?= e($when((int)$r['due_at'])) ?>.</p>
        <?php if ((int)($outcome['result']['turns'] ?? 0) > 0): ?><p class="muted">It cost <?= e($turnCost($outcome['result']['turns'])) ?>.</p><?php endif; ?>
    <?php $ui->close(); ?>
<?php elseif ($outcome !== null && $outcome['action'] === 'cast' && is_array($outcome['result']['result'] ?? null)): ?>
    <?php $r = $outcome['result']['result']; ?>
    <?php $ui->open('war.outcome', 'card report'); ?>
        <h2><?= $img->tag('ops', (string)$r['op']) ?><?= e($lang->name((string)$r['op'], 'op')) ?> <span class="age">just now</span></h2>
        <?php if ((int)($outcome['result']['turns'] ?? 0) > 0): ?><p class="muted">It cost <?= e($turnCost($outcome['result']['turns'])) ?>.</p><?php endif; ?>
        <?php include dirname(__DIR__) . '/partials/op_report.php'; ?>
    <?php $ui->close(); ?>
<?php endif; ?>

<?php $sectionKey = 'war.recent'; include dirname(__DIR__) . '/partials/recent.php'; ?>

<?php if ($reports !== []): ?>
<?php $ui->open('war.reports'); ?>
    <h2>Your reports</h2>
    <p class="muted">What your attacks and ops found out, newest first. Each shows how old it is; reports older than
        <?= e($lang->span($staleAfter)) ?> are greyed out, as the figures may have changed since.</p>
    <?php foreach ($reports as $rep): ?>
        <details class="report-entry<?= $rep['stale'] ? ' stale' : '' ?>">
            <summary><?= $rep['kind'] === 'battle'
                ? $img->tag('attack_types', (string)($rep['report']['type'] ?? '')) . e($lang->name((string)($rep['report']['type'] ?? ''), 'attack_type')) . ' on ' . e($rep['target'])
                : $img->tag('ops', (string)($rep['report']['op'] ?? '')) . e($lang->name((string)($rep['report']['op'] ?? ''), 'op')) . ' on ' . e($rep['target']) ?>
                <span class="age"><?= e($lang->ago($rep['age'])) ?></span></summary>
            <?php if ($rep['kind'] === 'battle') { $b = $rep['report']; include dirname(__DIR__) . '/partials/battle_report.php'; }
            else { $r = $rep['report']; include dirname(__DIR__) . '/partials/op_report.php'; } ?>
        </details>
    <?php endforeach; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if (($combat || $ops !== []) && $others !== []): ?>
<?php $ui->open('war.targets'); ?>
    <h2>Targets</h2>
    <form method="post" action="<?= e($paths->url('/empire/act/target_filters')) ?>" class="row filters">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
        <span>Hide:</span>
        <?php foreach (['protected' => 'in protection', 'range' => 'out of attack range', 'reach' => 'out of reach on the map', 'friends' => 'allies and ' . $lang->term('treaty') . ' partners', 'idle' => 'idle'] as $k => $label):
            if ($k === 'range' && !$combat || $k === 'reach' && empty($hasMap)) { continue; } ?>
            <label class="inline"><input type="checkbox" name="hide[]" value="<?= e($k) ?>"<?= in_array($k, $filters['hide'], true) ? ' checked' : '' ?>> <?= e($label) ?></label>
        <?php endforeach; ?>
        <label for="targets-sort">Sort by</label>
        <select id="targets-sort" name="sort">
            <?php foreach (['rank' => 'Rank', 'score' => 'Score', 'land' => $lang->term('land', true)] + (!empty($hasMap) ? ['distance' => $lang->t('map.distance')] : []) as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $filters['sort'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">Apply</button>
    </form>
    <?php if ($targets === []): ?>
        <p class="muted">Your filters hide every <?= e($lang->term('empire')) ?>.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Rank</th><th><?= e($lang->term('empire', true)) ?></th><th>Score</th><th><?= e($lang->term('land', true)) ?></th><?php if (!empty($hasMap)): ?><th><?= e($lang->t('map.distance')) ?></th><?php endif; ?><th></th></tr></thead>
        <tbody>
        <?php foreach ($targets as $t): ?>
            <tr><td><?= e($lang->number($t['rank'])) ?></td><td><?= e($t['name']) ?></td>
                <td><?= e($lang->number($t['score'])) ?></td><td><?= e($lang->number($t['land'])) ?></td>
                <?php if (!empty($hasMap)): ?><td><?= $t['distance'] === null ? '<span class="muted">' . e($lang->t('map.unknown')) . '</span>'
                    : e($lang->t($t['distance'] === 1 ? 'map.one_step' : 'map.n_steps', ['n' => $t['distance']])) ?></td><?php endif; ?>
                <td class="muted"><?= e(implode(', ', array_keys(array_filter(['in protection' => $t['protected'],
                    'out of range' => $t['range'], 'out of reach' => $t['reach'] === false,
                    'ally or ' . $lang->term('treaty') . ' partner' => $t['friend']])))) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    <?php if ($hidden > 0): ?><p class="muted"><?= $hidden === 1 ? '1 ' . e($lang->term('empire')) . ' is' : e($hidden) . ' ' . e($lang->term('empires')) . ' are' ?> hidden by your filters.</p><?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($calendar): ?>
<?php $ui->open('war.calendar'); ?>
    <p>In this game, attacks, covert ops, spells and expeditions are planned as one of your day's actions on
        the <a href="<?= e($paths->url('/empire/plans')) ?>"><?= e($lang->page('plans')) ?></a> page. Below is what is on its way.</p>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($combat && $attackTypes !== [] && !$calendar): ?>
<?php $ui->open('war.attack'); ?>
    <h2>Attack</h2>
    <?php if ($others === []): ?>
        <p>There is no other <?= e($lang->term('empire')) ?> in this round yet.</p>
    <?php elseif ($attackTargets === []): ?>
        <p>No <?= e($lang->term('empire')) ?> can be attacked right now.</p>
        <?php $skipped = $attackSkipped; include dirname(__DIR__) . '/partials/skipped.php'; ?>
    <?php elseif ($owned === []): ?>
        <p>You have no forces to send. Train some on the <a href="<?= e($paths->url('/empire')) ?>"><?= e($lang->page('empire')) ?></a> page.</p>
    <?php else: ?>
        <p class="muted">An attack costs <?= e($turnCost($rules->combat()['turns'])) ?> unless its type says otherwise. <?= e($lang->term('empires', true)) ?> still under protection cannot
            attack or be attacked.</p>
        <form method="post" action="<?= e($paths->url('/empire/act/attack')) ?>" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
            <?php $name = 'target'; $id = 'attack-target'; $label = 'Target'; $optional = false; $options = $attackTargets;
            include dirname(__DIR__) . '/partials/empire_select.php'; ?>
            <?php $skipped = $attackSkipped; include dirname(__DIR__) . '/partials/skipped.php'; ?>
            <label for="attack-type">Attack</label>
            <select id="attack-type" name="type" required>
                <?php foreach ($attackTypes as $k => $def): ?>
                    <option value="<?= e($k) ?>"><?= e($lang->name($k, 'attack_type')) ?>: takes <?= e(str_replace('_', ' ', (string)$def['takes'])) ?>, costs <?= e($turnCost($def['turns'] ?? $rules->combat()['turns'])) ?><?= is_array($def['attackers']) ? ', sends only ' . e($unitList($def['attackers'])) : '' ?></option>
                <?php endforeach; ?>
            </select>
            <fieldset>
                <legend>Forces to send</legend>
                <?php $group = 'units'; $labels = $unitNames; $have = $owned; $prefix = 'attack';
                include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
            <button type="submit">Attack</button>
        </form>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($groups !== null): ?>
<?php $ui->open('war.group'); ?>
    <h2>Group attacks</h2>
    <p class="muted">Allies pool their forces in one attack. The units each commits leave home until it is launched, and it is fought once, with all
        of them together. What it wins is shared out by committed strength, and each member gets <?= e($lang->number((int)round($groups['settings']['share'] * 100))) ?>%
        of its proportion. A group needs <?= e($lang->number($groups['settings']['min_members'])) ?> or more members<?= $groups['settings']['max_members'] !== null ? ' and takes at most ' . e($lang->number($groups['settings']['max_members'])) : '' ?>.
        Joining costs the same as an attack of your own and is not refunded if you leave.</p>
    <?php if ($groups['open'] === []): ?>
        <p>No group attack is open for you to join.</p>
    <?php endif; ?>
    <?php foreach ($groups['open'] as $x): ?>
        <h3><?= $img->tag('attack_types', (string)$x['type']) ?><?= e($lang->name((string)$x['type'], 'attack_type')) ?> on <?= e($x['target']['name']) ?><?= $x['target']['kind'] === 'alliance' ? ' (the ' . e($lang->term('alliance')) . ')' : '' ?></h3>
        <dl class="facts">
            <dt>Opened by</dt><dd><?= e($x['opener']) ?></dd>
            <dt>Launches</dt><dd><?= e($when((int)$x['launch_at'])) ?> (in <?= e($lang->span((int)$x['seconds_left'])) ?>)</dd>
            <dt>Members</dt><dd><?php foreach ($x['members'] as $i => $m): ?><?= $i > 0 ? '; ' : '' ?><?= e($m['name']) ?>: <?= e($items($m['units'], 'unit')) ?><?php endforeach; ?></dd>
            <dt>Together</dt><dd><?= e($items($x['pooled'], 'unit')) ?> (strength <?= e($lang->number((float)$x['strength'])) ?>)</dd>
            <dt>Joining costs</dt><dd><?= e($turnCost($x['cost'])) ?></dd>
        </dl>
        <?php if ($x['joined'] && !$x['mine']): ?>
            <form method="post" action="<?= e($paths->url('/empire/act/leave_group_attack')) ?>" class="inline">
                <?= $csrf->field() ?>
                <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
                <input type="hidden" name="group" value="<?= e($x['group_id']) ?>">
                <button type="submit" class="secondary">Leave</button>
            </form>
        <?php endif; ?>
        <?php if ($x['mine']): ?>
            <?php if ($x['can_launch']): ?>
                <form method="post" action="<?= e($paths->url('/empire/act/launch_group_attack')) ?>" class="inline">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
                    <input type="hidden" name="group" value="<?= e($x['group_id']) ?>">
                    <button type="submit">Launch now</button>
                </form>
            <?php elseif ($groups['settings']['launch_early']): ?>
                <p class="muted">You can launch early once <?= e($lang->number($groups['settings']['min_members'])) ?> are in.</p>
            <?php endif; ?>
            <?php if ($x['can_cancel']): ?>
                <form method="post" action="<?= e($paths->url('/empire/act/cancel_group_attack')) ?>" class="inline">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
                    <input type="hidden" name="group" value="<?= e($x['group_id']) ?>">
                    <button type="submit" class="secondary">Call it off</button>
                </form>
            <?php endif; ?>
        <?php elseif (!$x['joined'] && $x['can_join'] && $owned !== []): ?>
            <form method="post" action="<?= e($paths->url('/empire/act/join_group_attack')) ?>" class="stack">
                <?= $csrf->field() ?>
                <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
                <input type="hidden" name="group" value="<?= e($x['group_id']) ?>">
                <fieldset>
                    <legend>Forces to commit</legend>
                    <?php $group = 'units'; $labels = $unitNames; $have = $owned; $prefix = 'join' . $x['group_id'];
                    include dirname(__DIR__) . '/partials/count_fields.php'; ?>
                </fieldset>
                <button type="submit">Join</button>
            </form>
        <?php elseif (!$x['joined'] && $x['blocked'] !== null): ?>
            <p class="muted">You cannot join it: <?= e($lang->t('error.' . $x['blocked']['key'], $x['blocked']['params'])) ?></p>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($groups['mine'] === null && $owned !== [] && ($attackTargets !== [] || $groupAlliances !== [])): ?>
    <h3>Open a group attack</h3>
    <form method="post" action="<?= e($paths->url('/empire/act/open_group_attack')) ?>" class="stack">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
        <?php $name = 'target'; $id = 'group-target'; $label = $groupAlliances === [] ? 'Target' : 'Target ' . $lang->term('empire'); $optional = $groupAlliances !== []; $options = $attackTargets;
        include dirname(__DIR__) . '/partials/empire_select.php'; ?>
        <?php if ($groupAlliances !== []): ?>
            <label for="group-alliance">Or a whole <?= e($lang->term('alliance')) ?></label>
            <select id="group-alliance" name="alliance">
                <option value="">None</option>
                <?php foreach ($groupAlliances as $al): ?><option value="<?= e($al['alliance_id']) ?>"><?= e($al['name']) ?> [<?= e($al['tag']) ?>]</option><?php endforeach; ?>
            </select>
        <?php endif; ?>
        <label for="group-type">Attack</label>
        <select id="group-type" name="type" required>
            <?php foreach ($groups['types'] as $k): $def = $attackTypes[$k] ?? null; if ($def === null) { continue; } ?>
                <option value="<?= e($k) ?>"><?= e($lang->name($k, 'attack_type')) ?>: takes <?= e(str_replace('_', ' ', (string)$def['takes'])) ?></option>
            <?php endforeach; ?>
        </select>
        <fieldset>
            <legend>Forces to commit</legend>
            <?php $group = 'units'; $labels = $unitNames; $have = $owned; $prefix = 'gopen';
            include dirname(__DIR__) . '/partials/count_fields.php'; ?>
        </fieldset>
        <button type="submit">Open</button>
    </form>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($outgoing !== []): ?>
<?php $ui->open('war.outgoing'); ?>
    <h2>Attacks on their way</h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Attack</th><th>Target</th><th>Forces</th><th>Strikes</th></tr></thead>
        <tbody>
        <?php foreach ($outgoing as $a): ?>
            <tr><td><?= $img->tag('attack_types', $a['type']) ?><?= e($lang->name($a['type'], 'attack_type')) ?></td>
                <td><?= e(array_column($others, 'name', 'empire_id')[$a['target']] ?? '?') ?></td>
                <td><?= e($items($a['units'], 'unit')) ?></td><td><?= e($when($a['arrives_at'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($camps !== [] && !$calendar): ?>
<?php $ui->open('war.camps'); ?>
    <h2>Raider camps</h2>
    <p class="muted">Bands that belong to no <?= e($lang->term('empire')) ?>. What you know of each is from your last scout or raid.</p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Camp</th><th>Forces</th><th>Loot</th><th><?= e($lang->term('land', true)) ?></th><th>Seen</th></tr></thead>
        <tbody>
        <?php foreach ($camps as $k): $seen = $known[$k] ?? null; ?>
            <tr<?= $seen !== null && $now - $seen['seen_at'] >= $staleAfter ? ' class="stale"' : '' ?>><td><?= e($lang->name($k, 'camp')) ?></td>
                <?php if ($seen === null): ?><td colspan="4" class="muted">Not scouted yet</td>
                <?php else: ?><td><?= e($items($seen['units'], 'unit')) ?></td><td><?= e($items($seen['loot'], 'resource')) ?></td>
                    <td><?= e($items($seen['land'], 'land_type')) ?></td>
                    <td><span class="age"><?= e($lang->ago($now - $seen['seen_at'])) ?></span> (<?= $seen['source'] === 'raid' ? 'raid' : 'scouts' ?>)</td><?php endif; ?></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($raidTypes !== [] && $owned !== []): ?>
    <h3>Raid a camp</h3>
    <form method="post" action="<?= e($paths->url('/empire/act/raid')) ?>" class="stack">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
        <label for="raid-camp">Camp</label>
        <select id="raid-camp" name="camp" required>
            <?php foreach ($camps as $k): ?><option value="<?= e($k) ?>"><?= e($lang->name($k, 'camp')) ?></option><?php endforeach; ?>
        </select>
        <label for="raid-type">Raid</label>
        <select id="raid-type" name="type" required>
            <?php foreach ($raidTypes as $k): $def = $rules->attackTypes()[$k]; ?>
                <option value="<?= e($k) ?>"><?= e($lang->name($k, 'attack_type')) ?>: takes <?= e($lang->number((int)round((float)$def['share'] * 100))) ?>% of the loot and <?= e($lang->term('land')) ?><?= is_array($def['attackers'] ?? 'all') ? ', sends only ' . e($unitList($def['attackers'])) : '' ?></option>
            <?php endforeach; ?>
        </select>
        <fieldset>
            <legend>Forces to send</legend>
            <?php $group = 'units'; $labels = $unitNames; $have = $owned; $prefix = 'raid';
            include dirname(__DIR__) . '/partials/count_fields.php'; ?>
        </fieldset>
        <button type="submit">Raid</button>
    </form>
    <?php endif; ?>
    <?php if ($scoutOps !== []): ?>
    <h3>Scout a camp</h3>
    <form method="post" action="<?= e($paths->url('/empire/act/scout')) ?>" class="stack">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
        <label for="scout-camp">Camp</label>
        <select id="scout-camp" name="camp" required>
            <?php foreach ($camps as $k): ?><option value="<?= e($k) ?>"><?= e($lang->name($k, 'camp')) ?></option><?php endforeach; ?>
        </select>
        <label for="scout-op">With</label>
        <select id="scout-op" name="op" required>
            <?php foreach ($scoutOps as $k): $def = $rules->ops()[$k]; ?>
                <option value="<?= e($k) ?>"><?= e($lang->name($k, 'op')) ?> (needs <?= e($lang->name((string)$def['agent'], isset($rules->units()[$def['agent']]) ? 'unit' : 'job')) ?><?= max((array)($def['turns'] ?? 1)) > 0 ? ', uses ' . e($turnCost($def['turns'] ?? 1)) : '' ?><?= ($def['cost'] ?? []) !== [] ? ', costs ' . e($items($def['cost'], 'resource')) : '' ?>)</option>
            <?php endforeach; ?>
        </select>
        <button type="submit">Scout</button>
    </form>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($ops !== [] && !$calendar): ?>
<?php $ui->open('war.ops'); ?>
    <h2>Covert ops and spells</h2>
    <form method="post" action="<?= e($paths->url('/empire/act/cast')) ?>" class="stack">
        <?= $csrf->field() ?>
        <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
        <label for="op">Op</label>
        <select id="op" name="op" required>
            <?php foreach ($ops as $k => $def): $blocked = $opBlocked[$k] ?? null; ?>
                <option value="<?= e($k) ?>"<?= $blocked !== null ? ' disabled' : '' ?>><?= e($lang->name($k, 'op')) ?> (<?= e($def['family']) ?>, <?= e($def['target'] === 'self' ? 'on your own ' . $lang->term('empire') : 'on another ' . $lang->term('empire')) ?>, needs <?= e($lang->name((string)$def['agent'], isset($rules->units()[$def['agent']]) ? 'unit' : 'job')) ?><?= ($def['cost'] ?? []) !== [] ? ', costs ' . e($items($def['cost'], 'resource')) : '' ?><?= isset($def['delay_minutes']) ? ', takes ' . (int)$def['delay_minutes'] . ' minutes' : '' ?><?= match ($blocked) { 'not_learned' => ', book not learned', 'tier_locked' => ', tier not reached', null => '', default => ', not now' } ?>)</option>
            <?php endforeach; ?>
        </select>
        <?php $name = 'target'; $id = 'op-target'; $label = 'Target (for ops on another ' . $lang->term('empire') . ')'; $optional = true; $options = $opTargets;
        include dirname(__DIR__) . '/partials/empire_select.php'; ?>
        <?php $skipped = $opSkipped; include dirname(__DIR__) . '/partials/skipped.php'; ?>
        <button type="submit">Cast</button>
        <button type="submit" formaction="<?= e($paths->url('/empire/act/op_chance')) ?>" class="secondary">Check the chance</button>
    </form>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($ops !== [] && $opGroups !== null): ?>
<?php $ui->open('war.books'); ?>
    <h2>Books</h2>
    <p>You have learned <?= count($learned) ?> of the <?= $maxGroups ?> books you may learn. A book is learned for good.</p>
    <ul>
    <?php foreach ($opGroups['groups'] as $g => $gdef):
        $spells = array_keys(array_filter($ops, static fn(array $d): bool => ($d['group'] ?? null) === $g)); ?>
        <li><strong><?= e($lang->name((string)$g, 'op_group')) ?></strong>:
            <?= implode(', ', array_map(fn($k) => $img->tag('ops', (string)$k) . e($lang->name((string)$k, 'op')), $spells)) ?>
            <?php if (in_array($g, $learned, true)): ?> (learned)
            <?php elseif ($gdef['races'] !== [] && !in_array($s->race, $gdef['races'], true)): ?> (not for your people)
            <?php elseif (count($learned) < $maxGroups): ?>
                <form method="post" action="<?= e($paths->url('/empire/act/learn_group')) ?>" class="inline">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
                    <input type="hidden" name="group" value="<?= e((string)$g) ?>">
                    <button type="submit">Learn</button>
                </form>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ul>
<?php $ui->close(); ?>
<?php endif; ?>

<?php if ($orders !== []): ?>
<?php $ui->open('war.expeditions'); ?>
    <h2>Expeditions</h2>
    <?php if (!$calendar): ?>
        <form method="post" action="<?= e($paths->url('/empire/act/send_order')) ?>" class="stack">
            <?= $csrf->field() ?>
            <input type="hidden" name="back" value="<?= e($paths->url('/empire/war')) ?>">
            <label for="order">Expedition</label>
            <select id="order" name="order" required>
                <?php foreach ($orders as $k => $def): ?>
                    <option value="<?= e($k) ?>"><?= e($lang->name($k, 'order')) ?> (<?= e($turnCost($def['turns'] ?? 1)) ?>, away <?= e($def['travel_minutes']) ?> minutes, sends <?= e($def['units'] === 'all' ? 'any units' : $unitList($def['units'])) ?>)</option>
                <?php endforeach; ?>
            </select>
            <fieldset>
                <legend>Forces to send</legend>
                <?php $group = 'units'; $labels = $unitNames; $have = $owned; $prefix = 'order';
                include dirname(__DIR__) . '/partials/count_fields.php'; ?>
            </fieldset>
            <button type="submit">Send</button>
        </form>
    <?php endif; ?>
    <?php if ($expeditions !== []): ?>
        <h3>On their way</h3>
        <ul>
            <?php foreach ($expeditions as $x): ?>
                <li><?= e($lang->name($x['order'], 'order')) ?>: <?= e($items($x['units'], 'unit')) ?>, back <?= e($when($x['arrives_at'])) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
<?php $ui->close(); ?>
<?php endif; ?>
<?= $ui->place('war') ?>
