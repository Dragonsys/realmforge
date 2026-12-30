<?php
/**
 * The ruleset page. @var string $current @var array<string,mixed> $running its config
 * @var string $familyName the running ruleset's family, by name
 * @var array<string,array<string,mixed>> $others the other rulesets of that family the server could switch to
 * @var array<string,list<string>> $problems packages that cannot be used, and why
 * @var list<string> $ownProblems what is wrong with the running ruleset's package now
 * @var list<string> $imageWarnings what is amiss with its pictures (missing, unreadable or over the limits); it still runs
 * @var bool $roundRunning @var ?array{name:string, size:int, created_at:int} $lastBackup
 * @var \RealmForge\Core\Csrf $csrf
 */
include __DIR__ . '/nav.php';
?>
<h1>Ruleset</h1>
<p class="muted">A ruleset is the game the server runs. Ruleset packages go in <code>rulesets/</code>; see
    docs/RULESETS.md. They are trusted PHP code, so add only packages you trust. A package says itself which
    engine versions it runs on, and the server takes it when that includes this one.</p>

<section class="card">
    <h2><?= e($running['name']) ?><?php if (\RealmForge\Core\Rulesets::isDemo($current)): ?> <span class="tag">Demo</span><?php endif; ?> <span class="muted small-note"><?= e($current) ?> <?= e($running['version'] ?? '') ?></span></h2>
    <?php if (($running['tagline'] ?? '') !== ''): ?><p><?= e($running['tagline']) ?></p><?php endif; ?>
    <p>This is the ruleset the server runs.</p>
    <?php if (\RealmForge\Core\Rulesets::isDemo($current)): ?>
        <p class="notice warn" role="status"><?= e($running['name']) ?> is the engine's demo of the <?= e($familyName) ?> family. It is
            there to try the engine and watch each part of the family work, and it is not meant for a production server. For a live game,
            add a real ruleset to <code>rulesets/</code> (the add-on rulesets are in <a href="https://github.com/Dragonsys/rf-modules">Dragonsys/rf-modules</a>) and switch to it.</p>
    <?php endif; ?>
    <?php if ($ownProblems !== []): ?>
        <p class="notice error">Its package has a problem: <?= e(implode('; ', $ownProblems)) ?>.</p>
    <?php endif; ?>
    <?php if ($imageWarnings !== []): ?>
        <p class="notice warn" role="status">Its pictures: <?= e(implode('; ', $imageWarnings)) ?>. The game runs anyway, and shows the text where a
            picture is missing.</p>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Switch to another <?= e($familyName) ?> game</h2>
    <p class="muted">This page lists the games of the family the server runs. To run a game of another family, change the game
        family in the Game family card on the <a href="/admin">Admin</a> page.</p>
    <?php if ($others === []): ?>
        <p>There is no other ruleset to switch to in this family. Add a package to <code>rulesets/</code> first.</p>
    <?php elseif ($roundRunning): ?>
        <p>A round is running. End it on the <a href="/admin">Admin</a> page first, so its results and Hall of Fame are
            kept; then you can switch.</p>
    <?php else: ?>
        <p>Switching recreates the game world for the new ruleset.</p>
        <ul>
            <li><strong>Kept:</strong> player accounts, messages, settings, announcements, API tokens, and every past
                round's results and Hall of Fame.</li>
            <li><strong>Deleted:</strong> what is left of every round's empires, alliances and markets, the news,
                and <?= e($running['name']) ?>'s own tables.</li>
            <li>Modules that do not support the new ruleset are switched off.</li>
        </ul>
        <p><?= $lastBackup === null ? '<strong>There is no backup yet.</strong>'
            : 'The latest backup is from ' . e(gmdate('Y-m-d H:i', $lastBackup['created_at'])) . ' UTC.' ?>
            <a href="/admin/backups">Make a backup first</a>.</p>
        <form method="post" action="/admin/ruleset">
            <?= $csrf->field() ?>
            <?php foreach ($others as $key => $r): ?>
                <label class="choice">
                    <input type="radio" name="ruleset" value="<?= e($key) ?>" required>
                    <strong><?= e($r['name']) ?></strong><?php if (\RealmForge\Core\Rulesets::isDemo((string)$key)): ?> <span class="tag">Demo</span><?php endif; ?> <span class="muted"><?= e($key) ?> <?= e($r['version']) ?>.
                        <?= e($r['tagline'] ?? '') ?></span>
                </label>
            <?php endforeach; ?>
            <label class="choice"><input type="checkbox" name="confirm" value="1" required> I understand that the game
                world is recreated and the deleted data cannot be recovered except from a backup</label>
            <button type="submit">Switch ruleset</button>
        </form>
    <?php endif; ?>
</section>

<?php if ($problems !== []): ?>
    <section class="card">
        <h2>Packages that cannot be used</h2>
        <ul>
            <?php foreach ($problems as $key => $why): ?>
                <li><code><?= e($key) ?></code>: <?= e(implode('; ', $why)) ?>.</li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
