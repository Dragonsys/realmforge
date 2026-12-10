<?php /** @var array $rows @var \Realmforge\Core\Lang $lang */ ?>
<table>
    <thead><tr><th>#</th><th>Empire</th><th class="num">Land</th><th class="num">Population</th><th class="num">Score</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td><?= e($r['rank']) ?></td>
            <td><?= e($r['name']) ?><?= $r['race'] !== null ? ' <span class="muted">(' . e($lang->name($r['race'], 'race')) . ')</span>' : '' ?></td>
            <td class="num"><?= e($lang->number($r['land'])) ?></td>
            <td class="num"><?= e($lang->number($r['population'])) ?></td>
            <td class="num"><?= e($lang->number($r['score'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
