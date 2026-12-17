<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The rows of the admin Modules table: one per module folder, plus one per installed module whose folder is gone. It turns
 * what Modules::available() returns into a status, the texts the columns show, a sort order, groups by category and the
 * summary line above the table (docs/CORE_SPEC.md, "Modules page").
 */
final class ModuleList
{
    /** The columns that sort: key => heading. The others (description, actions) do not. */
    public const COLUMNS = ['title' => 'Module', 'status' => 'Status', 'family' => 'Family', 'engine' => 'Engine',
        'author' => 'Author', 'installed' => 'Installed'];
    /** Shown over the modules that name no category, when others do. */
    public const NO_CATEGORY = 'No category';

    /** The statuses, in the order the Status column sorts them. */
    private const STATUS = [
        'active' => [0, 'Active'],
        'off' => [1, 'Off for this ruleset'],
        'inactive' => [2, 'Inactive'],
        'new' => [3, 'Not installed'],
        'gone' => [4, 'Folder missing'],
    ];

    /**
     * Build the table.
     * @param list<array<string,mixed>> $modules Modules::available()
     * @param array<string,array{version:string, enabled:bool, installed_at?:?int}> $orphans installed modules whose folder is gone
     * @param string $sort a key of COLUMNS (anything else sorts by title)
     * @param string $dir asc or desc (anything else is asc)
     * @return array{groups:list<array{label:?string, rows:list<array<string,mixed>>}>, rows:list<array<string,mixed>>,
     *     sort:string, dir:string, summary:string}
     */
    public static function build(array $modules, array $orphans, string $sort = 'title', string $dir = 'asc'): array
    {
        $sort = isset(self::COLUMNS[$sort]) ? $sort : 'title';
        $dir = $dir === 'desc' ? 'desc' : 'asc';
        $rows = [];
        foreach ($modules as $m) {
            $rows[] = self::row($m);
        }
        foreach ($orphans as $name => $o) {
            $rows[] = self::orphan((string)$name, $o);
        }
        usort($rows, static function (array $a, array $b) use ($sort, $dir): int {
            $c = self::key($a, $sort) <=> self::key($b, $sort);
            return ($dir === 'desc' ? -$c : $c) ?: strcmp((string)$a['name'], (string)$b['name']);
        });
        return ['groups' => self::groups($rows), 'rows' => $rows, 'sort' => $sort, 'dir' => $dir, 'summary' => self::summary($rows)];
    }

    /**
     * The summary line: how many modules are installed, and how many of them are active, inactive and off for this ruleset,
     * then the ones in the folder that are not installed.
     * @param list<array<string,mixed>> $rows
     */
    public static function summary(array $rows): string
    {
        $n = array_count_values(array_column($rows, 'status'));
        $installed = ($n['active'] ?? 0) + ($n['inactive'] ?? 0) + ($n['off'] ?? 0) + ($n['gone'] ?? 0);
        if ($installed === 0) {
            $text = 'No modules are installed';
        } else {
            $parts = [($n['active'] ?? 0) . ' active', ($n['inactive'] ?? 0) . ' inactive'];
            if (($n['off'] ?? 0) > 0) {
                $parts[] = $n['off'] . ' off for this ruleset';
            }
            if (($n['gone'] ?? 0) > 0) {
                $parts[] = $n['gone'] . ' with the folder missing';
            }
            $text = $installed . ($installed === 1 ? ' module is' : ' modules are') . ' installed: ' . implode(', ', $parts);
        }
        $new = $n['new'] ?? 0;
        return $text . '.' . ($new > 0 ? " $new more " . ($new === 1 ? 'is' : 'are') . ' in the modules folder, not installed.' : '');
    }

    /**
     * One row for a module folder.
     * @param array<string,mixed> $m an entry of Modules::available()
     * @return array<string,mixed>
     */
    private static function row(array $m): array
    {
        $man = $m['manifest'] ?? null;
        $d = is_array($man) ? $man : (is_array($m['details'] ?? null) ? $m['details'] : []);
        $text = static fn(string $k): ?string => isset($d[$k]) && is_string($d[$k]) && $d[$k] !== '' ? $d[$k] : null;
        $installed = $m['installed'];
        $note = null;
        if ($installed === null) {
            $status = 'new';
        } elseif ($m['off_reason'] !== null) {
            $status = 'off';
            $note = $m['off_reason'] . ($m['enabled'] ? '. It stays switched on and runs again by itself on a ruleset that supports it' : '');
        } elseif ($m['active']) {
            $status = 'active';
        } else {
            $status = 'inactive';
            if (!$m['enabled']) {
                $note = 'switched off';
            } elseif ($man === null) {
                $note = 'switched on, but not running: ' . implode('; ', (array)$m['problems']);
            } else {
                $note = "switched on, but not running: its files are version {$man['version']} and $installed is installed, so upgrade it";
            }
        }
        return [
            'kind' => 'module', 'name' => (string)$m['name'], 'module' => $m, 'manifest' => $man,
            'title' => $text('title') ?? (string)$m['name'], 'version' => $text('version'),
            'description' => $text('description'), 'category' => $text('category'), 'author' => $text('author'),
            'status' => $status, 'status_label' => self::STATUS[$status][1], 'status_note' => $note,
            'family' => $m['family_support'], 'engine' => $m['engine_support'],
            'installed' => $installed, 'installed_at' => $m['installed_at'] ?? null,
        ];
    }

    /**
     * One row for an installed module whose folder is gone.
     * @param array{version:string, enabled:bool, installed_at?:?int} $o
     * @return array<string,mixed>
     */
    private static function orphan(string $name, array $o): array
    {
        $none = ['ok' => false, 'note' => 'its folder is gone'];
        return [
            'kind' => 'orphan', 'name' => $name, 'module' => null, 'manifest' => null, 'title' => $name, 'version' => null,
            'description' => null, 'category' => null, 'author' => null,
            'status' => 'gone', 'status_label' => self::STATUS['gone'][1],
            'status_note' => 'installed, but its folder is gone, so it is not loaded',
            'family' => $none, 'engine' => $none, 'installed' => $o['version'], 'installed_at' => $o['installed_at'] ?? null,
        ];
    }

    /**
     * What a row sorts by in a column.
     * @param array<string,mixed> $row
     */
    private static function key(array $row, string $column): string|int
    {
        return match ($column) {
            'status' => self::STATUS[$row['status']][0],
            'family', 'engine' => $row[$column]['ok'] ? 0 : 1,
            'installed' => (int)($row['installed_at'] ?? 0),
            'author' => mb_strtolower((string)$row['author']),
            default => mb_strtolower((string)$row['title']),
        };
    }

    /**
     * The rows in groups by category: one group with no label when no module names a category, otherwise a group for each
     * category in alphabetical order, with the modules that name none last. The rows keep their order inside a group.
     * @param list<array<string,mixed>> $rows
     * @return list<array{label:?string, rows:list<array<string,mixed>>}>
     */
    private static function groups(array $rows): array
    {
        if (array_filter(array_column($rows, 'category')) === []) {
            return [['label' => null, 'rows' => $rows]];
        }
        $by = [];
        foreach ($rows as $row) {
            $by[(string)($row['category'] ?? '')][] = $row;
        }
        uksort($by, static fn(string $a, string $b): int => ($a === '') <=> ($b === '') ?: strcasecmp($a, $b));
        $out = [];
        foreach ($by as $label => $list) {
            $out[] = ['label' => $label === '' ? self::NO_CATEGORY : (string)$label, 'rows' => $list];
        }
        return $out;
    }
}
