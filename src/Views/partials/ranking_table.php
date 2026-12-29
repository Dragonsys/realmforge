<?php
/**
 * @var array $rows @var \RealmForge\Core\Lang $lang
 * @var ?string $sort when set, the column headings link to /rankings sorted by them, and this one is marked
 * @var list<string> $hideColumns the engine columns the ruleset hides (rankings.hide: land, population, networth, title_points)
 */
$sort ??= null;
$hideColumns ??= [];
$shows = static fn(string $key): bool => !in_array($key, $hideColumns, true);
$worth = $shows('networth') && array_filter($rows, static fn(array $r): bool => ($r['networth'] ?? 0) > 0) !== [];
$titled = $shows('title_points') && array_filter($rows, static fn(array $r): bool => array_key_exists('title_points', $r)) !== [];
$cols = [];
foreach ($rows as $r) {
    $cols += array_fill_keys(array_keys($r['columns'] ?? []), true);
}
$head = static function (string $key, string $label) use ($sort): string {
    if ($sort === null) {
        return e($label);
    }
    $mark = $sort === $key ? ' aria-sort="descending"' : '';
    return '<a href="/rankings?sort=' . e(rawurlencode($key)) . '"' . $mark . '>' . e($label) . '</a>' . ($sort === $key ? ' ▼' : '');
};
?>
<div class="table-wrap">
<table>
    <thead><tr><th>#</th><th><?= e($lang->term('empire', true)) ?></th>
        <?php if ($shows('land')): ?><th class="num"><?= $head('land', $lang->term('land', true)) ?></th><?php endif; ?>
        <?php if ($shows('population')): ?><th class="num"><?= $head('population', $lang->name('population', 'ranking')) ?></th><?php endif; ?>
        <?php foreach (array_keys($cols) as $k): ?><th class="num"><?= $head((string)$k, $lang->name((string)$k, 'ranking')) ?></th><?php endforeach; ?>
        <?php if ($worth): ?><th class="num"><?= $head('networth', $lang->name('networth', 'ranking')) ?></th><?php endif; ?>
        <?php if ($titled): ?><th class="num"><?= $head('points', $lang->name('title_points', 'ranking')) ?></th><?php endif; ?>
        <th class="num"><?= $head('score', $lang->name('score', 'ranking')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td><?= e($r['rank']) ?></td>
            <td><?= e($r['name']) ?><?= $r['race'] !== null ? ' <span class="muted">(' . e($lang->name($r['race'], 'race')) . ')</span>' : '' ?><?php foreach ($r['titles'] ?? [] as $t): ?> <span class="title-badge"><?= e($lang->name($t, 'title')) ?></span><?php endforeach; ?></td>
            <?php if ($shows('land')): ?><td class="num"><?= e($lang->number($r['land'])) ?></td><?php endif; ?>
            <?php if ($shows('population')): ?><td class="num"><?= e($lang->number($r['population'])) ?></td><?php endif; ?>
            <?php foreach (array_keys($cols) as $k): ?><td class="num"><?= e($lang->number($r['columns'][$k] ?? 0)) ?></td><?php endforeach; ?>
            <?php if ($worth): ?><td class="num"><?= e($lang->number($r['networth'] ?? 0)) ?></td><?php endif; ?>
            <?php if ($titled): ?><td class="num"><?= e($lang->number($r['title_points'] ?? 0)) ?></td><?php endif; ?>
            <td class="num"><?= e($lang->number($r['score'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
