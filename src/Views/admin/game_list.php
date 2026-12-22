<?php
/**
 * @var array{enabled:bool, description:string, show_players:bool, show_active_players:bool, address:string} $values @var array<string,string> $problems
 * @var int $max @var string $defaultAddress @var ?string $gameUrl @var bool $listed @var ?string $json
 * @var ?string $joinUrl @var ?string $leaveUrl @var ?string $skipReason @var ?array{ok:bool, text:string} $result @var ?string $onListUrl
 * @var \RealmForge\Core\Csrf $csrf
 */
include __DIR__ . '/nav.php';
?>
<h1>Game list</h1>
<section class="card">
    <p>The game list is a public directory of running games, so players can find one to join. Your game is never listed
        unless you turn it on here. When you turn it on, the game tells the list its own address, and the list reads a small file
        from this site. The game sends no key and nothing else. Turn the listing off and the game tells the list, which takes
        the game off its list.</p>
    <p><strong>The description and the player counts you choose to show are public.</strong> The listing never names players or admins.</p>
</section>
<?php if ($problems !== []): ?>
    <p class="notice error" role="alert">Nothing was saved. Fix what is marked below.</p>
<?php endif; ?>
<section class="card">
    <form method="post" action="/admin/game-list" class="stack wide">
        <?= $csrf->field() ?>
        <label class="choice" for="gl-enabled">
            <input id="gl-enabled" name="enabled" type="checkbox" value="1"<?= $values['enabled'] ? ' checked' : '' ?>>
            List this game on the game list
        </label>
        <label for="gl-description">Description (1 to <?= e($max) ?> characters, plain text)</label>
        <textarea id="gl-description" name="description" rows="5" maxlength="<?= e($max) ?>"><?= e($values['description']) ?></textarea>
        <?php if (isset($problems['description'])): ?>
            <span class="notice error"><?= e($problems['description']) ?></span>
        <?php endif; ?>
        <label class="choice" for="gl-players">
            <input id="gl-players" name="show_players" type="checkbox" value="1"<?= $values['show_players'] ? ' checked' : '' ?>>
            Show the player count (everyone in the round)
        </label>
        <label class="choice" for="gl-active">
            <input id="gl-active" name="show_active_players" type="checkbox" value="1"<?= $values['show_active_players'] ? ' checked' : '' ?>>
            Show the active player count (those who played in the last 7 days)
        </label>
        <label for="gl-address">The list's address (an https:// address with no path; http:// only for a list on this computer)</label>
        <input id="gl-address" name="address" type="text" maxlength="255" value="<?= e($values['address']) ?>"
            placeholder="<?= e($defaultAddress) ?>">
        <?php if (isset($problems['address'])): ?>
            <span class="notice error"><?= e($problems['address']) ?></span>
        <?php endif; ?>
        <button type="submit">Save</button>
    </form>
</section>

<section class="card">
    <h2>Registering with the list</h2>
    <?php if ($gameUrl === null): ?>
        <p class="notice error">This request does not show the game's address, so the listing cannot be built. Open the admin
            from the address players use, or set <code>app.url</code> in <code>config/local.php</code>.</p>
    <?php else: ?>
        <p>The game's address, as the listing gives it: <code><?= e($gameUrl) ?></code>.
            <?php if (!str_starts_with($gameUrl, 'https://')): ?>
                <span class="notice error">The list reads <code>https</code> addresses only.</span>
            <?php endif; ?>
            If it is not the address players use, open the admin from that address, or set <code>app.url</code> in
            <code>config/local.php</code>.</p>
        <?php if ($listed): ?>
            <?php if ($skipReason !== null): ?>
                <p class="notice error" role="alert"><?= e($skipReason) ?></p>
            <?php elseif ($result === null): ?>
                <p class="muted">The game has not told the list about itself yet. Use "Register again".</p>
            <?php else: ?>
                <p class="notice <?= $result['ok'] ? 'ok' : 'error' ?>" role="status"><?= e($result['text']) ?>
                    <?php if ($onListUrl !== null): ?>
                        <a href="<?= e($onListUrl) ?>">See the game on the list</a>
                    <?php endif; ?></p>
            <?php endif; ?>
            <form method="post" action="/admin/game-list/register" class="stack">
                <?= $csrf->field() ?>
                <button type="submit">Register again</button>
            </form>
            <p class="muted">Turning the listing on, and saving it while it is on, registers the game by itself. So does a round that
                starts, ends or is renamed, and switching to another ruleset, so the list learns of it at once. The button tries
                again, for example after the list was down.</p>
        <?php elseif ($result !== null): ?>
            <p class="notice <?= $result['ok'] ? 'ok' : 'error' ?>" role="status"><?= e($result['text']) ?></p>
        <?php else: ?>
            <p class="muted">Turn the listing on and save it. The game then registers itself with the list.</p>
        <?php endif; ?>
        <h3>By hand</h3>
        <?php if ($joinUrl !== null): ?>
            <p><a href="<?= e($joinUrl) ?>">Join the game list</a>: the list's join page reads the listing from this site and
                shows you the entry before it adds the game.</p>
        <?php endif; ?>
        <p><a href="<?= e((string)$leaveUrl) ?>">Leave the game list</a>: after you have turned the listing off, this asks
            the list to check at once and remove the game.</p>
    <?php endif; ?>
</section>

<?php if ($json !== null): ?>
    <section class="card">
        <h2>The listing as it is published</h2>
        <p class="muted">Built from the game's state on every request, at <code><?= e(\RealmForge\Core\GameListing::PATH) ?></code>.</p>
        <pre class="code"><?= e($json) ?></pre>
    </section>
<?php endif; ?>
