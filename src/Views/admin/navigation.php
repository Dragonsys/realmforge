<?php
/**
 * The admin's Navigation page.
 * @var list<array{key:string, label:string, audience:string, source:string, shown:bool}> $rows @var bool $overridden
 * @var bool $privacyShown @var list<string> $pagesOff @var \RealmForge\Core\Csrf $csrf
 */
include __DIR__ . '/nav.php';
$who = ['all' => 'Everyone', 'players' => 'Signed-in players', 'empire' => 'Players with an empire', 'admin' => 'The admin'];
?>
<h1>Navigation</h1>
<section class="card">
    <p>The links in the top bar of the player pages. Untick a link to hide it, and number the links to put them in order
        (the lowest number comes first). The sign-in, sign-out and admin controls always follow the bar. What you save
        here replaces the ruleset's own choices for hiding and ordering links; <?= $overridden
            ? 'your choices are in force now.' : 'none are saved, so the ruleset\'s choices are in force.' ?></p>
    <?php if ($pagesOff !== []): ?>
        <p class="muted">This ruleset does not use these pages, so a link to one is left out whatever you choose:
            <?= e(implode(', ', $pagesOff)) ?>.</p>
    <?php endif; ?>
</section>
<section class="card">
    <form method="post" action="/admin/navigation" class="stack wide">
        <?= $csrf->field() ?>
        <table>
            <thead><tr><th>Link</th><th>Key</th><th>Comes from</th><th>Seen by</th><th>Show</th><th>Position</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $i => $row): ?>
                <tr>
                    <td><?= e($row['label']) ?></td>
                    <td><code><?= e($row['key']) ?></code></td>
                    <td><?= e($row['source']) ?></td>
                    <td><?= e($who[$row['audience']] ?? $row['audience']) ?></td>
                    <td><input type="checkbox" name="show[<?= e($row['key']) ?>]" value="1"<?= $row['shown'] ? ' checked' : '' ?>
                        aria-label="Show <?= e($row['label']) ?>"></td>
                    <td><input type="number" name="position[<?= e($row['key']) ?>]" value="<?= e($i + 1) ?>" min="1" max="999"
                        aria-label="Position of <?= e($row['label']) ?>"></td>
                </tr>
            <?php endforeach; ?>
            <tr>
                <td>Privacy (in the footer)</td>
                <td><code>privacy</code></td>
                <td>engine</td>
                <td>Everyone</td>
                <td><input type="checkbox" name="show[privacy]" value="1"<?= $privacyShown ? ' checked' : '' ?> aria-label="Show Privacy"></td>
                <td class="muted">footer</td>
            </tr>
            </tbody>
        </table>
        <p class="muted">A module's links share one key, <code>module:</code> and the module's name; hiding it hides them
            all. The sign-up form keeps its link to the Privacy Policy whatever you choose here.</p>
        <p>
            <button type="submit">Save</button>
            <button type="submit" name="reset" value="1" class="secondary">Go back to the ruleset's choices</button>
        </p>
    </form>
</section>
