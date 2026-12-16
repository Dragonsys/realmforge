<?php
/**
 * @var array $rows @var \RealmForge\Core\Lang $lang
 * @var ?string $sort when set, the column headings link to /rankings sorted by them, and this one is marked
 */
$sort ??= null;
$worth = array_filter($rows, static fn(array $r): bool => ($r['networth'] ?? 0) > 0) !== [];
$titled = array_filter($rows, static fn(array $r): bool => array_key_exists('title_points', $r)) !== [];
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
<table>
    <thead><tr><th>#</th><th><?= e($lang->term('empire', true)) ?></th><th class="num"><?= $head('land', $lang->term('land', true)) ?></th><th class="num"><?= $head('population', 'Population') ?></th>
        <?php foreach (array_keys($cols) as $k): ?><th class="num"><?= $head((string)$k, $lang->name((string)$k, 'ranking')) ?></th><?php endforeach; ?>
        <?php if ($worth): ?><th class="num"><?= $head('networth', 'Net worth') ?></th><?php endif; ?>
        <?php if ($titled): ?><th class="num"><?= $head('points', 'Title points') ?></th><?php endif; ?>
        <th class="num"><?= $head('score', 'Score') ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td><?= e($r['rank']) ?></td>
            <td><?= e($r['name']) ?><?= $r['race'] !== null ? ' <span class="muted">(' . e($lang->name($r['race'], 'race')) . ')</span>' : '' ?><?php foreach ($r['titles'] ?? [] as $t): ?> <span class="title-badge"><?= e($lang->name($t, 'title')) ?></span><?php endforeach; ?></td>
            <td class="num"><?= e($lang->number($r['land'])) ?></td>
            <td class="num"><?= e($lang->number($r['population'])) ?></td>
            <?php foreach (array_keys($cols) as $k): ?><td class="num"><?= e($lang->number($r['columns'][$k] ?? 0)) ?></td><?php endforeach; ?>
            <?php if ($worth): ?><td class="num"><?= e($lang->number($r['networth'] ?? 0)) ?></td><?php endif; ?>
            <?php if ($titled): ?><td class="num"><?= e($lang->number($r['title_points'] ?? 0)) ?></td><?php endif; ?>
            <td class="num"><?= e($lang->number($r['score'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
