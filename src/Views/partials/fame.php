<?php
/**
 * One round's Hall of Fame. @var array<string,list<array<string,mixed>>> $fame by category
 * @var \RealmForge\Core\Lang $lang
 * @var ?\RealmForge\Core\Lang $fameLang the words of the ruleset the round was played with, when the page has them
 */
// a round reads in its own ruleset's words: a past Empire round still says "empire" on a server that now runs an Orders game
$words = $fameLang ?? $lang;
$label = static function (string $category) use ($words): string {
    if (str_starts_with($category, 'title.')) {
        return $words->name(substr($category, 6), 'title');
    }
    $text = $words->t('hall.' . $category);
    return $text !== 'hall.' . $category ? $text : ucfirst(str_replace('_', ' ', (string)preg_replace('/^honour\./', '', $category)));
};
$order = array_unique(array_merge(array_intersect(['winner', 'empire', 'alliance'], array_keys($fame)), array_keys($fame)));
?>
<?php if ($fame === []): ?>
    <p class="muted">Nobody made the <?= e($words->page('hall_of_fame')) ?> in this round.</p>
<?php endif; ?>
<div class="grid">
<?php foreach ($order as $category): ?>
    <section>
        <h3><?= e($label($category)) ?></h3>
        <div class="table-wrap">
        <table>
            <thead><tr><th>#</th><th>Name</th><th class="num"><?= match (true) {
                str_starts_with($category, 'honour.') => 'Amount',
                str_starts_with($category, 'title.') => 'Days held',
                ($fame[$category][0]['details']['ranked_by'] ?? '') === 'points' => $words->name('title_points', 'ranking'),
                // a round played for a best goal is ranked by its measure
                ($fame[$category][0]['details']['ranked_by'] ?? '') !== '' => match ((string)$fame[$category][0]['details']['ranked_by']) {
                    'networth' => $words->name('networth', 'ranking'), 'land' => $words->term('land', true), 'population' => $words->name('population', 'ranking'),
                    default => $words->name((string)$fame[$category][0]['details']['ranked_by'], 'ranking'),
                },
                default => $words->name('score', 'ranking'),
            } ?></th></tr></thead>
            <tbody>
            <?php foreach ($fame[$category] as $f): ?>
                <tr>
                    <td><?= e($f['rank']) ?></td>
                    <td><?= e($f['name']) ?><?= isset($f['details']['note']) ? ' <span class="title-badge">' . e(($words->has($noteKey = (string)$f['details']['note']) ? $words : $lang)->t($noteKey)) . '</span>' : '' ?><?= $f['player'] !== null ? ' <span class="muted">(' . e($f['player']) . ')</span>' : '' ?></td>
                    <td class="num"><?= e($words->number($f['value'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>
<?php endforeach; ?>
</div>
