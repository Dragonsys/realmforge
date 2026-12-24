<?php
/**
 * One round's Hall of Fame. @var array<string,list<array<string,mixed>>> $fame by category
 * @var \RealmForge\Core\Lang $lang
 */
$label = static function (string $category) use ($lang): string {
    if (str_starts_with($category, 'title.')) {
        return $lang->name(substr($category, 6), 'title');
    }
    $text = $lang->t('hall.' . $category);
    return $text !== 'hall.' . $category ? $text : ucfirst(str_replace('_', ' ', (string)preg_replace('/^honour\./', '', $category)));
};
$order = array_unique(array_merge(array_intersect(['winner', 'empire', 'alliance'], array_keys($fame)), array_keys($fame)));
?>
<?php if ($fame === []): ?>
    <p class="muted">Nobody made the <?= e($lang->page('hall_of_fame')) ?> in this round.</p>
<?php endif; ?>
<div class="grid">
<?php foreach ($order as $category): ?>
    <section>
        <h3><?= e($label($category)) ?></h3>
        <table>
            <thead><tr><th>#</th><th>Name</th><th class="num"><?= match (true) {
                str_starts_with($category, 'honour.') => 'Amount',
                str_starts_with($category, 'title.') => 'Days held',
                ($fame[$category][0]['details']['ranked_by'] ?? '') === 'points' => 'Title points',
                // a round played for a best goal is ranked by its measure
                ($fame[$category][0]['details']['ranked_by'] ?? '') !== '' => match ((string)$fame[$category][0]['details']['ranked_by']) {
                    'networth' => 'Net worth', 'land' => $lang->term('land', true), 'population' => 'Population',
                    default => $lang->name((string)$fame[$category][0]['details']['ranked_by'], 'ranking'),
                },
                default => 'Score',
            } ?></th></tr></thead>
            <tbody>
            <?php foreach ($fame[$category] as $f): ?>
                <tr>
                    <td><?= e($f['rank']) ?></td>
                    <td><?= e($f['name']) ?><?= isset($f['details']['note']) ? ' <span class="title-badge">' . e($lang->t((string)$f['details']['note'])) . '</span>' : '' ?><?= $f['player'] !== null ? ' <span class="muted">(' . e($f['player']) . ')</span>' : '' ?></td>
                    <td class="num"><?= e($lang->number($f['value'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
<?php endforeach; ?>
</div>
