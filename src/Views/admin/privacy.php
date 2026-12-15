<?php /** @var array<string,array{body:string, edited:bool, updated:?string, default:string}> $texts @var int $maxBytes @var \RealmForge\Core\Csrf $csrf */ include __DIR__ . '/nav.php'; ?>
<h1>Privacy Policy</h1>
<section class="card">
    <p>The public <a href="/privacy">Privacy Policy</a> says what the game keeps about its players. Until you write your
        own, it shows the engine's default text, which lists what the engine stores and why. Write plain text: a blank
        line starts a new paragraph, and nothing else is formatted (every character is shown as typed, so tags and
        links appear as text). Add how players can reach you. Save an empty text to go back to the default.</p>
    <p class="muted">Add-ons and rulesets may keep more data than the engine does; if yours do, say so here.</p>
</section>
<?php foreach ($texts as $code => $t): ?>
    <section class="card">
        <h2>Language: <?= e($code) ?></h2>
        <p class="muted"><?= $t['edited'] ? 'Your text, saved ' . e($t['updated']) . ' UTC.' : 'No text of your own: the default shows.' ?></p>
        <form method="post" action="/admin/privacy/<?= e($code) ?>" class="stack wide">
            <?= $csrf->field() ?>
            <label for="body-<?= e($code) ?>">Text (up to <?= e($maxBytes) ?> bytes)</label>
            <textarea id="body-<?= e($code) ?>" name="body" rows="16"><?= e($t['body']) ?></textarea>
            <button type="submit">Save</button>
        </form>
        <details>
            <summary>The engine's default text (copy it to start from it)</summary>
            <pre class="code"><?= e($t['default']) ?></pre>
        </details>
    </section>
<?php endforeach; ?>
