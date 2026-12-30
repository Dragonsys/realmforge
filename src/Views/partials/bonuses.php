<?php
/**
 * The empire's bonuses in force (#80): each modifier's total and where it comes from; effects other empires put on it
 * listed apart, with the time left.
 *
 * @var array{totals:array<string,float>, sources:list<array<string,mixed>>} $bonuses @var int $now
 * @var \RealmForge\Core\Lang $lang
 */
$from = static function (array $src) use ($lang): string {
    $key = (string)$src['key'];
    if ($src['kind'] === 'effect') {
        [$type, $item] = str_contains($key, ':') ? explode(':', $key, 2) : ['op', $key];
        return match (true) {
            $key === 'daily' => $lang->t('bonus.daily'),
            $type === 'action' => $lang->name($item, 'action'),
            $type === 'attack' => $lang->name($item, 'attack_type'),
            $type === 'title' => $lang->name($item, 'title'),
            default => $lang->name($item, 'op'),
        };
    }
    return match ($src['kind']) {
        'race' => $lang->name($key, 'race'),
        'building' => $lang->number((int)$src['count']) . ' ' . $lang->name($key, 'building'),
        'setting' => $lang->name(explode(':', $key, 2)[1] ?? $key, 'option'),
        // a round modifier's round-wide part: `round:<key>`, named by the ruleset's own words or lang round_modifier.<key>
        'round' => is_string($src['name'] ?? null) ? $src['name'] : $lang->name(explode(':', $key, 2)[1] ?? $key, 'round_modifier'),
        // a ruleset's own rule: lang rule.<key>, else rule.<first part> with the rest named after it
        'rule' => $lang->has("rule.$key") || !str_contains($key, ':') ? $lang->name($key, 'rule')
            : $lang->name(explode(':', $key, 2)[0], 'rule') . ' (' . $lang->name(explode(':', $key, 2)[1]) . ')',
        'treaty' => $lang->t('bonus.with', ['treaty' => $lang->name($key, 'treaty'), 'empire' => (string)$src['partner_name']]),
        default => $lang->name($key),
    };
};
$part = static function (array $src) use ($lang, $from, $now): string {
    $text = $from($src) . ' ' . $lang->change((string)$src['modifier'], (float)$src['value']);
    return $src['expires_at'] === null ? $text : $text . ' (' . $lang->t('bonus.left', ['time' => $lang->span((int)$src['expires_at'] - $now)]) . ')';
};
$good = static fn(string $name, float $v): bool => str_starts_with($name, '+') ? $v > 0 : $v > 1;
$hostile = array_values(array_filter($bonuses['sources'], static fn(array $s): bool => (bool)$s['hostile']));
?>
<?php $ui->open('empire.bonuses'); ?>
    <h2>Bonuses in force</h2>
    <?php if ($bonuses['totals'] === []): ?>
        <p class="muted">Nothing is boosting or hurting your <?= e($lang->term('empire')) ?> right now.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Modifier</th><th class="num">Total</th><th>From</th></tr></thead>
        <tbody>
        <?php foreach ($bonuses['totals'] as $name => $total): $name = (string)$name; ?>
            <tr>
                <td><?= e($lang->modifier($name)) ?></td>
                <td class="num <?= $good($name, $total) ? 'gain' : 'loss' ?>"><?= e($lang->change($name, $total)) ?></td>
                <td><?= e(implode(', ', array_map($part, array_values(array_filter($bonuses['sources'],
                    static fn(array $s): bool => $s['modifier'] === $name && !$s['hostile']))))) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    <?php if ($hostile !== []): ?>
        <h3>Put on you by others</h3>
        <ul>
        <?php foreach ($hostile as $src): ?>
            <li><span class="loss"><?= e($lang->modifier((string)$src['modifier'])) ?></span> <?= e($part($src)) ?></li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
<?php $ui->close(); ?>
