<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The one reader of RealmForge's own backups (docs/CORE_SPEC.md#backups), for the files on the Backups page and for uploaded
 * ones alike. It accepts only the format BackupService writes, line by line, and nothing else:
 *
 *   -- RealmForge backup, <date> UTC          (then optional "-- engine:", "-- ruleset:" and "-- migrations:" lines)
 *   SET NAMES utf8mb4;
 *   SET FOREIGN_KEY_CHECKS = 0;
 *   DROP TABLE IF EXISTS `t`;                  (for each table, then the table's CREATE TABLE, then its INSERTs)
 *   CREATE TABLE `t` ( ... ) ENGINE=...;
 *   INSERT INTO `t` (`a`, `b`) VALUES          (up to BackupService::ROWS_PER_INSERT rows, one per line)
 *   (1, 'x'),
 *   (2, NULL);
 *   SET FOREIGN_KEY_CHECKS = 1;
 *
 * The writer escapes every newline inside a value, so a statement never has a raw newline in a string. A line that is not one
 * of these forms is an error: no other statement kind, no comment, no table that is not the engine's or an installed module's
 * (the $isKnown test), no word in a table definition that is not on the list of what SHOW CREATE TABLE prints for ordinary
 * tables. The reader never hands the database any text from the file as a statement to run: it gives back the table
 * definition (checked word by word) and the rows as PHP values, to be bound as parameters.
 *
 * Events, from events(): `set`, `drop` {table}, `create` {table, columns, ddl, deferred, refs}, `insert` {table, columns,
 * rows} and `end` (the closing `SET FOREIGN_KEY_CHECKS = 1;`). `ddl` is the definition for the shadow table (named with
 * SHADOW) without its CONSTRAINT lines, which come back in `deferred` to be added once the tables are in place; `refs` are the
 * tables the foreign keys point to. A file that stops before `end` is an error: the backup is incomplete.
 */
final class DumpReader
{
    /** The prefix of the tables a restore loads the backup into, and of the live tables it sets aside (RestoreService). */
    public const SHADOW = 'rfr_';
    public const OLD = 'rfo_';
    /** The longest table name: SHADOW and OLD must still fit in MySQL's 64 characters. */
    public const MAX_TABLE_NAME = 56;

    private const MAX_LINE = 67108864;
    private const MAX_CREATE_LINES = 2000;
    private const MAX_STATEMENT = 134217728;

    /** The words an ordinary table definition may hold (lower case): column types, their attributes and the table options. */
    private const WORDS = [
        'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'dec', 'float', 'double', 'real',
        'precision', 'bit', 'bool', 'boolean', 'char', 'varchar', 'binary', 'varbinary', 'tinytext', 'text', 'mediumtext',
        'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'enum', 'set', 'date', 'datetime', 'time', 'timestamp',
        'year', 'json', 'uuid', 'unsigned', 'signed', 'zerofill', 'not', 'null', 'default', 'auto_increment', 'character',
        'charset', 'collate', 'comment', 'on', 'update', 'current_timestamp', 'primary', 'key', 'unique', 'check', 'json_valid',
        'constraint', 'using', 'btree', 'hash', 'fulltext', 'spatial', 'asc', 'desc', 'invisible', 'visible', 'b', 'engine',
        'row_format', 'dynamic', 'compact', 'redundant', 'compressed', 'fixed', 'key_block_size', 'stats_persistent',
        'stats_auto_recalc', 'stats_sample_pages', 'min_rows', 'max_rows', 'avg_row_length', 'pack_keys', 'checksum',
        'delay_key_write',
    ];
    private const ENGINES = ['innodb', 'myisam', 'memory', 'aria'];

    /** A foreign key line as SHOW CREATE TABLE prints it. */
    private const FOREIGN_KEY = '/^CONSTRAINT `[A-Za-z0-9_$]{1,64}` FOREIGN KEY \(`[A-Za-z0-9_$]{1,64}`(?:, ?`[A-Za-z0-9_$]{1,64}`)*\)'
        . ' REFERENCES `([A-Za-z0-9_$]{1,64})` \(`[A-Za-z0-9_$]{1,64}`(?:, ?`[A-Za-z0-9_$]{1,64}`)*\)'
        . '(?: ON DELETE (?:RESTRICT|CASCADE|SET NULL|NO ACTION))?(?: ON UPDATE (?:RESTRICT|CASCADE|SET NULL|NO ACTION))?$/';

    private const ESCAPES = ['0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'Z' => "\x1a"];

    private int $offset = 0;
    private int $line = 0;
    private string $stage = 'start';
    private ?string $expectCreate = null;
    private ?string $table = null;
    /** @var list<string> */
    private array $columns = [];
    /** @var array<string,true> */
    private array $seen = [];
    /** @var array{time:?string, engine:?string, ruleset:?string, migrations:?list<string>} */
    private array $header = ['time' => null, 'engine' => null, 'ruleset' => null, 'migrations' => null];

    /**
     * @param \Closure(string):bool $isKnown true for a table that belongs to the engine or an installed module
     * @param int $maxBytes the most uncompressed bytes to read (0: no limit), against a file that expands without end
     */
    public function __construct(private \Closure $isKnown, private int $maxBytes = 0) {}

    /**
     * Open a .sql.gz for reading. PHP's gzopen() would read a plain file as it is, so the gzip header is checked first.
     * @return resource
     * @throws DumpError
     */
    public static function open(string $path)
    {
        $head = is_file($path) ? (string)file_get_contents($path, false, null, 0, 3) : '';
        if (strlen($head) < 3 || $head[0] !== "\x1f" || $head[1] !== "\x8b" || $head[2] !== "\x08") {
            throw new DumpError('The file is not a gzip file (a .sql.gz made by a RealmForge backup).');
        }
        $gz = gzopen($path, 'rb');
        if ($gz === false) {
            throw new DumpError('The file could not be opened.');
        }
        return $gz;
    }

    /**
     * Go on from where a restore stopped: $offset uncompressed bytes were read, at the end of a statement, and $table
     * (with its $columns) was the table being loaded.
     * @param list<string> $columns
     */
    public function resume(int $offset, ?string $table, array $columns): void
    {
        $this->offset = $offset;
        $this->stage = 'body';
        $this->table = $table;
        $this->columns = $columns;
        $this->seen = $table === null ? [] : [$table => true];
    }

    /** Uncompressed bytes read so far: after an event, the end of its statement. */
    public function offset(): int
    {
        return $this->offset;
    }

    /** @return array{time:?string, engine:?string, ruleset:?string, migrations:?list<string>} what the header lines said */
    public function header(): array
    {
        return $this->header;
    }

    /**
     * The shadow table's name for a table of the backup.
     */
    public static function shadow(string $table): string
    {
        return self::SHADOW . $table;
    }

    /**
     * Read the file, one event per statement.
     * @param resource $gz from open()
     * @return \Generator<int, array<string,mixed>>
     * @throws DumpError
     */
    public function events($gz): \Generator
    {
        while (($line = $this->readLine($gz)) !== null) {
            if ($this->stage === 'ended') {
                if ($line !== '') {
                    $this->fail('there is more after the end of the backup');
                }
                continue;
            }
            if ($line === '' && $this->stage === 'body') {
                continue;
            }
            switch ($this->stage) {
                case 'start':
                    if (preg_match('/^-- RealmForge backup, (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) UTC$/', $line, $m) !== 1) {
                        $this->fail('this is not a RealmForge backup (its first line is not the backup header)');
                    }
                    $this->header['time'] = $m[1];
                    $this->stage = 'header';
                    break;
                case 'header':
                    if ($this->headerLine($line)) {
                        break;
                    }
                    if ($line !== 'SET NAMES utf8mb4;') {
                        $this->fail('expected SET NAMES utf8mb4;');
                    }
                    $this->stage = 'checks';
                    yield ['type' => 'set'];
                    break;
                case 'checks':
                    if ($line !== 'SET FOREIGN_KEY_CHECKS = 0;') {
                        $this->fail('expected SET FOREIGN_KEY_CHECKS = 0;');
                    }
                    $this->stage = 'body';
                    yield ['type' => 'set'];
                    break;
                default:
                    yield from $this->statement($gz, $line);
            }
        }
        if ($this->stage !== 'ended') {
            throw new DumpError('The file ends before the backup is complete (the closing line is missing), so it is cut short or not a RealmForge backup.');
        }
    }

    /**
     * One statement of the body.
     * @param resource $gz
     * @return \Generator<int, array<string,mixed>>
     */
    private function statement($gz, string $line): \Generator
    {
        if ($this->expectCreate !== null) {
            if ($line !== 'CREATE TABLE `' . $this->expectCreate . '` (') {
                $this->fail('expected the CREATE TABLE of ' . $this->expectCreate);
            }
            $name = $this->expectCreate;
            $this->expectCreate = null;
            $made = $this->create($gz, $name);
            $this->table = $name;
            $this->columns = $made['columns'];
            yield ['type' => 'create', 'table' => $name] + $made;
            return;
        }
        if ($line === 'SET FOREIGN_KEY_CHECKS = 1;') {
            $this->stage = 'ended';
            yield ['type' => 'end'];
            return;
        }
        if (preg_match('/^DROP TABLE IF EXISTS `([A-Za-z0-9_]{1,64})`;$/', $line, $m) === 1) {
            $this->checkTable($m[1]);
            $this->seen[$m[1]] = true;
            $this->expectCreate = $m[1];
            yield ['type' => 'drop', 'table' => $m[1]];
            return;
        }
        if (preg_match('/^INSERT INTO `([A-Za-z0-9_]{1,64})` \((`[A-Za-z0-9_$]{1,64}`(?:, `[A-Za-z0-9_$]{1,64}`)*)\) VALUES$/', $line, $m) === 1) {
            if ($m[1] !== $this->table) {
                $this->fail("rows for {$m[1]} outside the table's own definition");
            }
            $columns = array_map(static fn(string $c): string => substr($c, 1, -1), explode(', ', $m[2]));
            if (array_diff($columns, $this->columns) !== [] || count(array_unique($columns)) !== count($columns)) {
                $this->fail("the columns of the rows for {$m[1]} are not the table's columns");
            }
            yield ['type' => 'insert', 'table' => $m[1], 'columns' => $columns, 'rows' => $this->rows($gz, count($columns))];
            return;
        }
        $this->fail('this line is not part of a RealmForge backup: ' . self::excerpt($line));
    }

    /**
     * The header lines after the first one: engine, ruleset, migrations, each at most once and in that order.
     */
    private function headerLine(string $line): bool
    {
        if (preg_match('/^-- (engine|ruleset|migrations): (.+)$/', $line, $m) !== 1) {
            return false;
        }
        $order = ['engine' => 1, 'ruleset' => 2, 'migrations' => 3];
        $last = 0;
        foreach (['engine', 'ruleset', 'migrations'] as $key) {
            if ($this->header[$key] !== null) {
                $last = $order[$key];
            }
        }
        if ($order[$m[1]] <= $last) {
            $this->fail("the header line \"{$m[1]}\" is repeated or out of order");
        }
        if ($m[1] === 'engine' && preg_match('/^[0-9A-Za-z.+\-]{1,40}$/', $m[2]) === 1) {
            $this->header['engine'] = $m[2];
        } elseif ($m[1] === 'ruleset' && preg_match(Rulesets::KEY_PATTERN, $m[2]) === 1) {
            $this->header['ruleset'] = $m[2];
        } elseif ($m[1] === 'migrations' && preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-/]+(?: [A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-/]+)*$#', $m[2]) === 1) {
            $this->header['migrations'] = explode(' ', $m[2]);
        } else {
            $this->fail("the header line \"{$m[1]}\" is not in the form the backup writes");
        }
        return true;
    }

    private function checkTable(string $name): void
    {
        if (strlen($name) > self::MAX_TABLE_NAME || str_starts_with($name, self::SHADOW) || str_starts_with($name, self::OLD)) {
            $this->fail("the table name $name cannot be restored");
        }
        if (isset($this->seen[$name])) {
            $this->fail("the table $name is in the file twice");
        }
        if (!($this->isKnown)($name)) {
            $this->fail("the table $name does not belong to RealmForge or to an installed module");
        }
    }

    /**
     * A table's CREATE TABLE, after its first line. @param resource $gz
     * @return array{columns:list<string>, ddl:string, deferred:list<string>, refs:list<string>}
     */
    private function create($gz, string $table): array
    {
        $body = [];
        $closing = null;
        while (($line = $this->readLine($gz)) !== null) {
            if ($line !== '' && $line[0] === ')') {
                $closing = $line;
                break;
            }
            $body[] = $line;
            if (count($body) > self::MAX_CREATE_LINES) {
                $this->fail("the definition of $table is too long");
            }
        }
        if ($closing === null || !str_ends_with($closing, ';') || $body === []) {
            $this->fail("the definition of $table is not complete");
        }
        $problem = self::ddlProblem(substr($closing, 1, -1));
        if ($problem !== null) {
            $this->fail("the options of $table: $problem");
        }
        $columns = [];
        $kept = [];
        $deferred = [];
        $refs = [];
        foreach ($body as $i => $line) {
            $last = $i === count($body) - 1;
            if (!str_starts_with($line, '  ') || str_ends_with($line, ',') === $last) {
                $this->fail("a line in the definition of $table is not in the form SHOW CREATE TABLE prints");
            }
            $def = substr($line, 2, $last ? null : -1);
            if ($def === '') {
                $this->fail("an empty line in the definition of $table");
            }
            if (preg_match(self::FOREIGN_KEY, $def, $fk) === 1) {
                $deferred[] = $def;
                $refs[] = $fk[1];
                continue;
            }
            $problem = self::ddlProblem($def);
            if ($problem !== null) {
                $this->fail("the definition of $table: $problem");
            }
            if (str_starts_with($def, 'CONSTRAINT `')) {
                $deferred[] = $def;
            } elseif ($def[0] === '`') {
                preg_match('/^`([A-Za-z0-9_$]{1,64})` /', $def, $c);
                if ($c === []) {
                    $this->fail("a column of $table has no plain name");
                }
                $columns[] = $c[1];
                $kept[] = $def;
            } elseif (preg_match('/^(?:PRIMARY KEY \(|UNIQUE KEY `|KEY `|FULLTEXT KEY `|SPATIAL KEY `)/', $def) === 1) {
                $kept[] = $def;
            } else {
                $this->fail("a line in the definition of $table is not a column, a key or a constraint");
            }
        }
        if ($columns === []) {
            $this->fail("$table has no columns");
        }
        $ddl = 'CREATE TABLE `' . self::SHADOW . $table . "` (\n  " . implode(",\n  ", $kept) . "\n" . substr($closing, 0, -1);
        return ['columns' => $columns, 'ddl' => $ddl, 'deferred' => $deferred, 'refs' => $refs];
    }

    /**
     * The row lines of an INSERT, up to its closing `;`. @param resource $gz
     * @return list<list<?string>>
     */
    private function rows($gz, int $width): array
    {
        $rows = [];
        $bytes = 0;
        while (true) {
            $line = $this->readLine($gz) ?? $this->fail('the file ends inside an INSERT');
            $bytes += strlen($line);
            if ($line === '' || $line[0] !== '(' || count($rows) >= BackupService::ROWS_PER_INSERT || $bytes > self::MAX_STATEMENT) {
                $this->fail('a row is not in the form the backup writes, or the INSERT has too many rows');
            }
            $end = $line[strlen($line) - 1];
            $last = strlen($line) > 1 ? $line[strlen($line) - 2] : '';
            if (($end !== ',' && $end !== ';') || $last !== ')') {
                $this->fail('a row does not end in ")," or ");"');
            }
            $row = $this->row(substr($line, 0, -1));
            if (count($row) !== $width) {
                $this->fail('a row has ' . count($row) . " values, not $width");
            }
            $rows[] = $row;
            if ($end === ';') {
                return $rows;
            }
        }
    }

    /**
     * One row, "(v, v, v)": each value a quoted string (with the escapes MySQL's own quoting makes), NULL or a number.
     * @return list<?string>
     */
    private function row(string $text): array
    {
        $end = strlen($text) - 1;
        $at = 1;
        $out = [];
        while (true) {
            $c = $text[$at] ?? '';
            if ($c === "'") {
                [$value, $at] = $this->quoted($text, $at);
                $out[] = $value;
            } elseif ($c === 'N' && substr($text, $at, 4) === 'NULL') {
                $out[] = null;
                $at += 4;
            } elseif (preg_match('/\G-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/', $text, $m, 0, $at) === 1) {
                $out[] = $m[0];
                $at += strlen($m[0]);
            } else {
                $this->fail('a value in a row is not a string, a number or NULL');
            }
            if ($at === $end) {
                return $out;
            }
            if ($at > $end || substr($text, $at, 2) !== ', ') {
                $this->fail('the values of a row are not separated by ", "');
            }
            $at += 2;
        }
    }

    /**
     * A quoted string starting at $at, unescaped. @return array{0:string, 1:int} the value and the position after it
     */
    private function quoted(string $text, int $at): array
    {
        $length = strlen($text);
        $i = $at + 1;
        $out = '';
        while (true) {
            $run = strcspn($text, "'\\", $i);
            $out .= substr($text, $i, $run);
            $i += $run;
            if ($i >= $length) {
                $this->fail('a string in a row is not closed');
            }
            if ($text[$i] === "'") {
                if (($text[$i + 1] ?? '') === "'") {
                    $out .= "'";
                    $i += 2;
                    continue;
                }
                return [$out, $i + 1];
            }
            $e = $text[$i + 1] ?? '';
            if ($e === '') {
                $this->fail('a string in a row ends with a backslash');
            }
            $out .= self::ESCAPES[$e] ?? ($e === '%' || $e === '_' ? '\\' . $e : $e);
            $i += 2;
        }
    }

    /**
     * Why a piece of a table definition is not plain, or null: it may hold only names in backticks, quoted strings, numbers,
     * the characters ( ) , = and the words in WORDS (and a character set, collation or engine name where one belongs).
     */
    private static function ddlProblem(string $text): ?string
    {
        $i = 0;
        $n = strlen($text);
        $name = null;   // what the next word is: a character set or collation, or an engine
        $previous = '';
        while ($i < $n) {
            $c = $text[$i];
            if ($c === ' ') {
                $i++;
            } elseif ($c === '`') {
                $close = strpos($text, '`', $i + 1);
                if ($close === false || preg_match('/^[A-Za-z0-9_$]{1,64}$/', substr($text, $i + 1, $close - $i - 1)) !== 1) {
                    return 'a name that is not plain';
                }
                $i = $close + 1;
            } elseif ($c === "'") {
                $i++;
                while (true) {
                    $i += strcspn($text, "'\\", $i);
                    if ($i >= $n) {
                        return 'a string that is not closed';
                    }
                    if ($text[$i] === '\\') {
                        $i += 2;
                    } elseif (($text[$i + 1] ?? '') === "'") {
                        $i += 2;
                    } else {
                        $i++;
                        break;
                    }
                }
            } elseif ($c === '(' || $c === ')' || $c === ',' || $c === '=') {
                $i++;
            } elseif (preg_match('/\G-?\d+(?:\.\d+)?/', $text, $m, 0, $i) === 1) {
                $i += strlen($m[0]);
            } elseif (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $text, $m, 0, $i) === 1) {
                $word = strtolower($m[0]);
                $i += strlen($m[0]);
                if ($name === 'engine') {
                    if (!in_array($word, self::ENGINES, true)) {
                        return "the engine $word";
                    }
                    $name = null;
                } elseif ($name === 'charset') {
                    $name = null;   // a character set or collation name: letters, digits and underscores, as matched
                } elseif (!in_array($word, self::WORDS, true)) {
                    return "the word $m[0]";
                } elseif ($word === 'engine') {
                    $name = 'engine';
                } elseif ($word === 'charset' || $word === 'collate' || ($word === 'set' && $previous === 'character')) {
                    $name = 'charset';
                }
                $previous = $word;
                continue;
            } else {
                return 'the character ' . (ctype_print($c) ? $c : bin2hex($c));
            }
        }
        return null;
    }

    /** The next line, without its newline; null at the end of the file. @param resource $gz */
    private function readLine($gz): ?string
    {
        $line = '';
        while (true) {
            $part = gzgets($gz, 65536);
            if ($part === false) {
                if ($line !== '') {
                    $this->fail('the last line is cut short');
                }
                return null;
            }
            $line .= $part;
            if (strlen($line) > self::MAX_LINE) {
                $this->fail('a line is longer than a backup writes');
            }
            if (str_ends_with($part, "\n")) {
                break;
            }
        }
        $this->offset += strlen($line);
        $this->line++;
        if ($this->maxBytes > 0 && $this->offset > $this->maxBytes) {
            throw new DumpError('The backup expands to more than the limit (backups.restore_max_uncompressed_mb).');
        }
        return substr($line, 0, -1);
    }

    private static function excerpt(string $line): string
    {
        $text = mb_substr(preg_replace('/[^\x20-\x7e]/', '?', $line) ?? '', 0, 60);
        return '"' . $text . '"';
    }

    private function fail(string $why): never
    {
        throw new DumpError("Line {$this->line}: $why.");
    }
}
