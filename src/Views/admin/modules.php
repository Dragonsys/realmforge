<?php
/**
 * @var list<array<string,mixed>> $modules Modules::available()
 * @var array<string,array{version:string, enabled:bool, installed_at?:?int}> $orphans installed modules whose folder is gone
 * @var string $sort @var string $dir the column the table sorts by and its direction (the page's ?sort= and ?dir=)
 * @var bool $show_all list the modules that do not fit the running game too (the page's ?show=all)
 * @var array $config @var \RealmForge\Core\Csrf $csrf
 */
use RealmForge\Core\ModuleList;

include __DIR__ . '/nav.php';
$verify = (bool)($config['modules']['verify'] ?? true);
$table = ModuleList::build($modules, $orphans, $sort ?? 'title', $dir ?? 'asc', $show_all ?? false);
/** The page's address with this sort, and with the list of every module when $all. */
$link = static fn(string $by, string $way, bool $all): string => '/admin/modules?sort=' . e($by) . '&amp;dir=' . e($way)
    . ($all ? '&amp;show=' . ModuleList::SHOW_ALL : '');
/** A yes or no with its reason, in words as well as colour. */
$support = static fn(array $s): string => '<span class="' . ($s['ok'] ? 'yes' : 'no') . '">' . ($s['ok'] ? 'Yes' : 'No') . '</span>'
    . '<span class="muted small-note block">' . e($s['note']) . '</span>';
$when = static fn(?int $t): string => $t === null || $t <= 0 ? '' : e(gmdate('Y-m-d H:i', $t)) . ' UTC';
?>
<h1>Modules</h1>
<p class="muted">A module adds a feature without changing the engine. Modules are trusted PHP: install only modules you
    trust. Folders go in <code>modules/</code>; see docs/MODULES.md.
    <?php if ($verify): ?>A module is installed only when every file matches a tested version.
    <?php else: ?><strong>The tested-version check is off</strong> (Settings), so changed files are installed as they are.<?php endif; ?></p>

<?php if ($table['rows'] === [] && $table['hidden'] === 0): ?>
    <p>There are no modules in the modules folder.</p>
<?php else: ?>
<p class="modules-summary" role="status"><?= e($table['summary']) ?></p>
<?php if ($table['hideable'] > 0): ?>
    <p class="modules-fit">
        <?php if ($table['show_all']): ?>
            <a href="<?= $link($table['sort'], $table['dir'], false) ?>">Hide modules that don't fit</a>
        <?php else: ?>
            <a href="<?= $link($table['sort'], $table['dir'], true) ?>">Show all modules (<?= (int)$table['hidden'] ?> hidden)</a>
        <?php endif; ?>
    </p>
<?php endif; ?>
<?php if ($table['rows'] !== []): ?>
<div class="table-scroll" role="region" aria-label="Modules" tabindex="0">
<table class="modules-table">
    <thead>
        <tr>
            <?php foreach (ModuleList::COLUMNS as $key => $label): ?>
                <?php
                $here = $table['sort'] === $key;
                $next = $here && $table['dir'] === 'asc' ? 'desc' : 'asc';
                ?>
                <th scope="col"<?= $here ? ' aria-sort="' . ($table['dir'] === 'asc' ? 'ascending' : 'descending') . '"' : '' ?>>
                    <a href="<?= $link($key, $next, $table['show_all']) ?>"><?= e($label) ?></a><?= $here ? ($table['dir'] === 'asc' ? ' <span aria-hidden="true">&#9650;</span>' : ' <span aria-hidden="true">&#9660;</span>') : '' ?>
                </th>
                <?php if ($key === 'title'): ?><th scope="col">Description</th><?php endif; ?>
            <?php endforeach; ?>
            <th scope="col">Actions</th>
        </tr>
    </thead>
    <?php foreach ($table['groups'] as $group): ?>
        <tbody>
            <?php if ($group['label'] !== null): ?>
                <tr class="group"><th scope="rowgroup" colspan="8"><?= e($group['label']) ?></th></tr>
            <?php endif; ?>
            <?php foreach ($group['rows'] as $row): ?>
                <?php $m = $row['module']; $man = $row['manifest']; $name = $row['name']; ?>
                <tr>
                    <th scope="row" class="module-title">
                        <strong><?= e($row['title']) ?></strong>
                        <span class="muted small-note block"><?= $row['version'] !== null ? e($row['version']) . ', ' : '' ?><?= e($name) ?></span>
                        <?php if ($man !== null): ?>
                            <span class="muted small-note block"><?= e($m['verified'] ? 'Matches a tested version.' : 'Not a tested version.') ?></span>
                        <?php endif; ?>
                    </th>
                    <td>
                        <?php if ($row['description'] !== null): ?><?= e($row['description']) ?><?php endif; ?>
                        <?php if ($m !== null && $man === null && $m['off_reason'] === null): ?>
                            <p class="notice error">It cannot be used: <?= e(implode('; ', $m['problems'])) ?>.</p>
                        <?php endif; ?>
                        <?php if ($m !== null && $m['warnings'] !== []): ?>
                            <p class="notice warn" role="status">Its pictures: <?= e(implode('; ', $m['warnings'])) ?>. The module runs anyway, and shows the text
                                where a picture is missing.</p>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="status status-<?= e($row['status']) ?>"><?= e($row['status_label']) ?></span>
                        <?php foreach ($row['fit'] as $why): ?><span class="small-note block"><?= e($why) ?>.</span><?php endforeach; ?>
                        <?php if ($row['status_note'] !== null): ?><span class="muted small-note block"><?= e($row['status_note']) ?>.</span><?php endif; ?>
                    </td>
                    <?php if ($row['kind'] === 'orphan'): ?>
                        <td class="muted" colspan="3">Not known: its folder is gone.</td>
                    <?php else: ?>
                        <td><?= $support($row['family']) ?></td>
                        <td><?= $support($row['engine']) ?></td>
                        <td><?= $row['author'] !== null ? e($row['author']) : '<span class="muted">Not given</span>' ?></td>
                    <?php endif; ?>
                    <td>
                        <?php if ($row['installed'] === null): ?>
                            Not installed.
                        <?php else: ?>
                            <?= $when($row['installed_at']) ?>
                            <span class="muted small-note block">version <?= e($row['installed']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="actions">
                            <?php if ($man !== null && $row['installed'] !== $man['version']): ?>
                                <form method="post" action="/admin/modules/<?= e($name) ?>/install" class="inline">
                                    <?= $csrf->field() ?>
                                    <button type="submit" class="small"><?= $row['installed'] === null ? 'Install' : 'Upgrade to ' . e($man['version']) ?></button>
                                </form>
                            <?php endif; ?>
                            <?php if ($m !== null && $m['installed'] !== null): ?>
                                <form method="post" action="/admin/modules/<?= e($name) ?>/<?= $m['enabled'] ? 'disable' : 'enable' ?>" class="inline">
                                    <?= $csrf->field() ?>
                                    <button type="submit" class="small<?= $m['enabled'] ? ' secondary' : '' ?>"><?= $m['enabled'] ? 'Switch off' : 'Switch on' ?></button>
                                </form>
                                <?php if ($man !== null && ($man['settings'] ?? []) !== []): ?>
                                    <a href="/admin/modules/<?= e($name) ?>">Settings</a>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($row['installed'] !== null): ?>
                            <?php include __DIR__ . '/module_remove.php'; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    <?php endforeach; ?>
</table>
</div>
<?php endif; ?>
<?php endif; ?>
