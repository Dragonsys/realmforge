<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\BackupInspector;
use RealmForge\Core\BackupService;
use RealmForge\Core\Clock;
use RealmForge\Core\DumpError;
use RealmForge\Core\DumpReader;
use RealmForge\Core\Settings;
use RealmForge\Services\Migrator;

/**
 * The one reader of RealmForge's own backups (DumpReader) and the check of a whole file (BackupInspector): it accepts exactly what
 * BackupService writes, and refuses every other kind of statement, any table that is not the engine's, a file that is not complete
 * and one that is not gzip.
 */
final class DumpReaderTest extends DbTestCase
{
    private string $dir = '';
    /** A small, valid backup (the format BackupService writes), the base of the files below. */
    private const GOOD = <<<'SQL'
-- RealmForge backup, 2026-12-18 12:00:00 UTC
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `announcements`;
CREATE TABLE `announcements` (
  `announcement_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `message` varchar(500) NOT NULL,
  `note` text DEFAULT NULL,
  PRIMARY KEY (`announcement_id`),
  KEY `idx_message` (`message`(20))
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO `announcements` (`announcement_id`, `message`, `note`) VALUES
(1, 'hello', NULL),
(2, 'it\'s \"quoted\"\nline; with a semicolon;', 'back\\slash'' and 1.5e3');

SET FOREIGN_KEY_CHECKS = 1;

SQL;

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rf_dump_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    public function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    private function gz(string $sql, string $name = 'x'): string
    {
        $path = "$this->dir/$name.sql.gz";
        file_put_contents($path, (string)gzencode($sql));
        return $path;
    }

    /** @return list<array<string,mixed>> */
    private function read(string $sql, ?\Closure $known = null): array
    {
        $gz = DumpReader::open($this->gz($sql));
        $reader = new DumpReader($known ?? static fn(string $t): bool => $t === 'announcements' || $t === 'users');
        try {
            return iterator_to_array($reader->events($gz), false);
        } finally {
            gzclose($gz);
        }
    }

    private function refused(string $sql, string $about, ?\Closure $known = null): void
    {
        try {
            $this->read($sql, $known);
        } catch (DumpError $e) {
            $this->assertContains($about, $e->getMessage());
            return;
        }
        throw new AssertionFailed("Expected the file to be refused for: $about");
    }

    private function with(string $find, string $replace): string
    {
        $this->assertTrue(str_contains(self::GOOD, $find), "the template holds $find");
        return str_replace($find, $replace, self::GOOD);
    }

    // ------------------------------------------------------------------ what it accepts

    public function testItReadsATableAndItsRowsAsValuesNotAsSql(): void
    {
        $events = $this->read(self::GOOD);
        $this->assertSame(['set', 'set', 'drop', 'create', 'insert', 'end'], array_column($events, 'type'));
        $create = $events[3];
        $this->assertSame(['announcement_id', 'message', 'note'], $create['columns']);
        $this->assertSame('CREATE TABLE `rfr_announcements` (', explode("\n", $create['ddl'])[0], 'the definition is for the spare table');
        $this->assertSame([], $create['deferred']);
        $insert = $events[4];
        $this->assertSame(['announcement_id', 'message', 'note'], $insert['columns']);
        $this->assertSame([['1', 'hello', null], ['2', "it's \"quoted\"\nline; with a semicolon;", "back\\slash' and 1.5e3"]], $insert['rows']);
    }

    public function testItReadsBackAWholeBackupOfARealDatabase(): void
    {
        $backups = new BackupService($this->db(), new Clock(1_800_000_000), ['dir' => $this->dir, 'rows_per_run' => 50], 'hearthvale');
        $this->db()->execute("INSERT INTO announcements (message, created_at) VALUES ('It''s \"fine\"\nreally', 5)");
        $backups->start();
        for ($i = 0; $i < 500 && $backups->running() !== null; $i++) {
            $backups->step();
        }
        $file = (string)$backups->path($backups->list()[0]['name']);
        $inspector = new BackupInspector('hearthvale', fn(): array => array_keys((new Migrator($this->db(), 'hearthvale', null, 'empire'))->files()));
        $info = $inspector->inspect($file);
        $this->assertSame('hearthvale', $info['ruleset']);
        $this->assertSame('header', $info['ruleset_from']);
        $this->assertSame(\RealmForge\Version::VERSION, $info['engine']);
        $this->assertTrue(count($info['tables']) > 40, 'every table is in it');
        $this->assertTrue(in_array('schema_migrations', $info['tables'], true));
        $this->assertSame((int)$this->db()->fetchValue('SELECT COUNT(*) FROM schema_migrations'), $info['rows']['schema_migrations']);
        $this->assertSame([], $info['pending'], 'it was made at this version');
        $this->assertSame([], $inspector->problems($info), 'and this server may restore it');
        $this->assertTrue($info['total_rows'] > 20);
        $this->assertTrue(in_array('core/0001_core', $info['migrations'], true));
    }

    // ------------------------------------------------------------------ what it refuses

    /** @return array<string,array{0:string,1:string}> a line put in the body, and what the refusal says */
    private static function forbiddenStatements(): array
    {
        return [
            'GRANT' => ["GRANT ALL PRIVILEGES ON *.* TO 'evil'@'%';", 'not part of a RealmForge backup'],
            'CREATE USER' => ["CREATE USER 'evil'@'%' IDENTIFIED BY 'x';", 'not part of a RealmForge backup'],
            'CREATE FUNCTION' => ["CREATE FUNCTION f() RETURNS INT RETURN 1;", 'not part of a RealmForge backup'],
            'CREATE PROCEDURE' => ["CREATE PROCEDURE p() SELECT 1;", 'not part of a RealmForge backup'],
            'CREATE TRIGGER' => ["CREATE TRIGGER t BEFORE INSERT ON users FOR EACH ROW SET NEW.x = 1;", 'not part of a RealmForge backup'],
            'CREATE EVENT' => ["CREATE EVENT e ON SCHEDULE EVERY 1 DAY DO DELETE FROM users;", 'not part of a RealmForge backup'],
            'LOAD DATA' => ["LOAD DATA INFILE '/etc/passwd' INTO TABLE users;", 'not part of a RealmForge backup'],
            'INTO OUTFILE' => ["SELECT * FROM users INTO OUTFILE '/tmp/x';", 'not part of a RealmForge backup'],
            'USE' => ['USE mysql;', 'not part of a RealmForge backup'],
            'DROP DATABASE' => ['DROP DATABASE realmforge;', 'not part of a RealmForge backup'],
            'SET GLOBAL' => ["SET GLOBAL general_log = 'ON';", 'not part of a RealmForge backup'],
            'SET variable' => ["SET @x = 1;", 'not part of a RealmForge backup'],
            'SET sql_mode' => ["SET sql_mode = '';", 'not part of a RealmForge backup'],
            'SET PASSWORD' => ["SET PASSWORD = 'x';", 'not part of a RealmForge backup'],
            'DELETE' => ['DELETE FROM users;', 'not part of a RealmForge backup'],
            'UPDATE' => ["UPDATE users SET admin_role = 'admin';", 'not part of a RealmForge backup'],
            'TRUNCATE' => ['TRUNCATE TABLE users;', 'not part of a RealmForge backup'],
            'DROP another table' => ['DROP TABLE IF EXISTS `mysql_user`;', 'does not belong to RealmForge'],
            'a second statement on the line' => ['DROP TABLE IF EXISTS `users`; DROP TABLE `x`;', 'not part of a RealmForge backup'],
            'a comment' => ['-- DROP DATABASE x', 'not part of a RealmForge backup'],
            'a version comment' => ['/*!50000 GRANT ALL ON *.* TO x */;', 'not part of a RealmForge backup'],
            'a table of another database' => ['DROP TABLE IF EXISTS `mysql`.`user`;', 'not part of a RealmForge backup'],
            'a DELIMITER' => ['DELIMITER //', 'not part of a RealmForge backup'],
        ];
    }

    public function testEveryOtherKindOfStatementIsRefused(): void
    {
        foreach (self::forbiddenStatements() as $what => [$line, $about]) {
            $this->refused($this->with("\nDROP TABLE IF EXISTS `announcements`;", "\n$line\nDROP TABLE IF EXISTS `announcements`;"), $about);
            $this->assertTrue(true, $what);
        }
    }

    public function testTablesThatAreNotTheEnginesAreRefused(): void
    {
        $this->refused(self::GOOD, 'does not belong to RealmForge', static fn(string $t): bool => false);
        $this->refused($this->with('announcements', 'mysql_user'), 'does not belong to RealmForge', static fn(string $t): bool => $t === 'announcements');
        $this->refused($this->with('`announcements`;', '`rfr_announcements`;'), 'cannot be restored', static fn(): bool => true);
        $this->refused($this->with('`announcements`;', '`' . str_repeat('a', 60) . '`;'), 'cannot be restored', static fn(): bool => true);
    }

    public function testRowsForAnotherTableOrWithOtherColumnsAreRefused(): void
    {
        $this->refused($this->with('INSERT INTO `announcements`', 'INSERT INTO `users`'), "rows for users outside the table's own definition");
        $this->refused($this->with('(`announcement_id`, `message`, `note`) VALUES', '(`announcement_id`, `evil`, `note`) VALUES'), "not the table's columns");
        $this->refused($this->with('(`announcement_id`, `message`, `note`) VALUES', '(`announcement_id`, `message`, `message`) VALUES'), "not the table's columns");
        $this->refused($this->with('INSERT INTO `announcements` (`announcement_id`, `message`, `note`) VALUES', 'INSERT INTO `announcements` SELECT * FROM `users`'), 'not part of a RealmForge backup');
        $this->refused($this->with('INSERT INTO `announcements`', 'INSERT IGNORE INTO `announcements`'), 'not part of a RealmForge backup');
        $this->refused($this->with('INSERT INTO `announcements`', 'REPLACE INTO `announcements`'), 'not part of a RealmForge backup');
    }

    public function testOnlyPlainValuesAreRows(): void
    {
        foreach (["(1, NOW(), NULL),", "(1, 0x41, NULL),", "(1, (SELECT 1), NULL),", "(1, 'a' 'b', NULL),", "(1, 'a', NULL), (2, 'b', NULL),", "(1, 'a'),",
            "(1, 'a', NULL, 4),", "(1, 'a', null),", "(1,'a',NULL),", "(1, 'a', NULL)", "(1, 'a', 1 + 1),", "(1, 'a', @x),", "(1, \"a\", NULL),",
            "(1, 'a\\", "(1, 'a', NULL)); DROP TABLE x;"] as $row) {
            $this->refused($this->with("(1, 'hello', NULL),", $row), '');
        }
        // a string with a raw newline is no row: the writer escapes every newline
        $this->refused($this->with("(1, 'hello', NULL),", "(1, 'hel\nlo', NULL),"), 'a row');
        // as many rows as an INSERT of the writer holds, and one more
        $many = static fn(int $n): string => substr(self::GOOD, 0, (int)strpos(self::GOOD, 'INSERT INTO'))
            . "INSERT INTO `announcements` (`announcement_id`, `message`, `note`) VALUES\n"
            . implode(",\n", array_map(static fn(int $i): string => "($i, 'm', NULL)", range(1, $n))) . ';'
            . substr(self::GOOD, (int)strpos(self::GOOD, "\n\nSET FOREIGN_KEY_CHECKS = 1;"));
        $this->assertCount(BackupService::ROWS_PER_INSERT, $this->read($many(BackupService::ROWS_PER_INSERT))[4]['rows']);
        $this->refused($many(BackupService::ROWS_PER_INSERT + 1), 'too many rows');
    }

    /** @return array<string,string> */
    private static function badDefinitions(): array
    {
        return [
            'a data directory' => ") ENGINE=InnoDB DATA DIRECTORY='/tmp' DEFAULT CHARSET=utf8mb4;",
            'a federated engine' => ") ENGINE=FEDERATED CONNECTION='mysql://u:p@host/db/t';",
            'another engine' => ') ENGINE=CSV;',
            'a select' => ') ENGINE=InnoDB AS SELECT * FROM users;',
            'a second statement' => ') ENGINE=InnoDB; DROP TABLE users;',
            'a union' => ') ENGINE=MRG_MyISAM UNION=(users);',
            'a partition' => ') ENGINE=InnoDB PARTITION BY HASH(announcement_id) PARTITIONS 4;',
            'a tablespace' => ') ENGINE=InnoDB TABLESPACE=x;',
            'a comment with a quote break' => ") ENGINE=InnoDB COMMENT='x'; DROP TABLE users; --';",
        ];
    }

    public function testATableDefinitionIsOnlyWhatShowCreateTablePrints(): void
    {
        $close = ') ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;';
        foreach (self::badDefinitions() as $what => $options) {
            $this->refused($this->with($close, $options), 'the options of announcements');
            $this->assertTrue(true, $what);
        }
        foreach ([
            "  `message` varchar(500) NOT NULL DEFAULT (sleep(100)),",
            "  `message` varchar(500) GENERATED ALWAYS AS (concat('a', 'b')) STORED,",
            "  `message` varchar(500) NOT NULL REFERENCES `users` (`user_id`),",
            "  `message` varchar(500) NOT NULL; DROP TABLE `users`,",
            "  `message` varchar(500) NOT NULL -- evil",
            "  `message` varchar(500) NOT NULL DEFAULT 'a'; DROP TABLE users; --',",
            "  `mes\"sage` varchar(500) NOT NULL,",
            "  `me`ssage` varchar(500) NOT NULL,",
            "  CONSTRAINT `c` FOREIGN KEY (`a`) REFERENCES `other_db`.`users` (`user_id`),",
            "  INDEX `x` (`message`),",
            "  `message` varchar(500) NOT NULL INVISIBLE SELECT,",
            "message varchar(500) NOT NULL,",
        ] as $line) {
            $this->refused($this->with("  `message` varchar(500) NOT NULL,", $line), 'definition of announcements');
        }
    }

    public function testForeignKeysAreKeptBackForLaterNotRun(): void
    {
        $sql = $this->with("  PRIMARY KEY (`announcement_id`),", "  PRIMARY KEY (`announcement_id`),\n  KEY `fk_a` (`note`(10)),\n"
            . "  CONSTRAINT `fk_a` FOREIGN KEY (`note`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,");
        $create = $this->read($sql)[3];
        $this->assertSame(['CONSTRAINT `fk_a` FOREIGN KEY (`note`) REFERENCES `users` (`user_id`) ON DELETE CASCADE'], $create['deferred']);
        $this->assertSame(['users'], $create['refs']);
        $this->assertTrue(!str_contains($create['ddl'], 'FOREIGN KEY'), 'the spare table has none yet');
        $this->assertTrue(str_contains($create['ddl'], "KEY `idx_message`"), 'but its keys');
    }

    public function testAFileThatIsNotACompleteBackupIsRefused(): void
    {
        $this->refused($this->with("\nSET FOREIGN_KEY_CHECKS = 1;\n", "\n"), 'ends before the backup is complete');
        $this->refused(substr(self::GOOD, 0, 300), 'cut short');
        $this->refused(substr(self::GOOD, 0, 395), 'cut short');
        $this->refused($this->with("-- RealmForge backup, 2026-12-18 12:00:00 UTC\n", ''), 'not a RealmForge backup');
        $this->refused($this->with("-- RealmForge backup, 2026-12-18 12:00:00 UTC\n", "-- Dump by mysqldump\n"), 'not a RealmForge backup');
        $this->refused($this->with('SET NAMES utf8mb4;', 'SET NAMES latin1;'), 'expected SET NAMES utf8mb4;');
        $this->refused($this->with('SET FOREIGN_KEY_CHECKS = 0;', 'SET FOREIGN_KEY_CHECKS = 1;'), 'expected SET FOREIGN_KEY_CHECKS = 0;');
        $this->refused(self::GOOD . "DROP TABLE IF EXISTS `users`;\n", 'there is more after the end');
        $this->refused($this->with('DROP TABLE IF EXISTS `announcements`;', 'DROP TABLE IF EXISTS `users`;'), 'expected the CREATE TABLE of users');
        $this->refused($this->with("\nDROP TABLE IF EXISTS `announcements`;", "\nDROP TABLE IF EXISTS `announcements`;\nDROP TABLE IF EXISTS `announcements`;"), 'expected the CREATE TABLE');
    }

    public function testHeaderLinesAreCheckedToo(): void
    {
        $sql = $this->with("UTC\n", "UTC\n-- engine: 0.5.0-dev\n-- ruleset: hearthvale\n-- migrations: core/0001_core core/0002_players\n");
        $gz = DumpReader::open($this->gz($sql));
        $reader = new DumpReader(static fn(): bool => true);
        iterator_to_array($reader->events($gz), false);
        gzclose($gz);
        $this->assertSame(['time' => '2026-12-18 12:00:00', 'engine' => '0.5.0-dev', 'ruleset' => 'hearthvale',
            'migrations' => ['core/0001_core', 'core/0002_players']], $reader->header());
        foreach (["-- engine: 0.5.0-dev\n-- engine: 0.5.1\n", "-- ruleset: hearthvale\n-- engine: 1.0.0\n", "-- ruleset: Bad Key\n", "-- engine: ; DROP TABLE x\n",
            "-- migrations: core/0001_core; evil\n", "-- migrations: ../../etc/passwd x\n", "-- note: hello\n"] as $bad) {
            $this->refused($this->with("UTC\n", "UTC\n$bad"), '');
        }
    }

    public function testAFileThatIsNotGzipIsRefusedBeforeItIsRead(): void
    {
        $plain = "$this->dir/plain.sql.gz";
        file_put_contents($plain, self::GOOD);
        $this->assertThrows(DumpError::class, fn() => DumpReader::open($plain));
        file_put_contents($plain, '');
        $this->assertThrows(DumpError::class, fn() => DumpReader::open($plain));
        $this->assertThrows(DumpError::class, fn() => DumpReader::open("$this->dir/missing.sql.gz"));
        file_put_contents($plain, "\x1f\x8b\x08 not really");
        $gz = DumpReader::open($plain);   // the header is right; reading it finds no backup
        gzclose($gz);
        $this->assertTrue(true);
    }

    public function testAFileThatExpandsWithoutEndIsStopped(): void
    {
        $gz = DumpReader::open($this->gz(self::GOOD));
        $reader = new DumpReader(static fn(): bool => true, 200);
        try {
            iterator_to_array($reader->events($gz), false);
            throw new AssertionFailed('Expected the size limit to stop the reading');
        } catch (DumpError $e) {
            $this->assertContains('expands to more than the limit', $e->getMessage());
        } finally {
            gzclose($gz);
        }
    }

    public function testAnOldBackupWithoutAHeaderIsPlacedFromItsData(): void
    {
        $settings = new Settings($this->db(), new Clock());
        $old = static fn(): array => ['core/0001_core'];
        $inspector = new BackupInspector('hearthvale', $old);
        $base = "-- RealmForge backup, 2026-12-18 12:00:00 UTC\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n"
            . "DROP TABLE IF EXISTS `schema_migrations`;\nCREATE TABLE `schema_migrations` (\n  `name` varchar(190) NOT NULL,\n  `checksum` char(40) NOT NULL,\n"
            . "  `applied_at` datetime NOT NULL,\n  PRIMARY KEY (`name`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n"
            . "INSERT INTO `schema_migrations` (`name`, `checksum`, `applied_at`) VALUES\n('core/0001_core', 'abc', '2026-01-01 00:00:00');\n";
        $none = $this->gz($base . "\nSET FOREIGN_KEY_CHECKS = 1;\n", 'none');
        $info = $inspector->inspect($none);
        $this->assertNull($info['ruleset']);
        $this->assertNull($info['engine']);
        $this->assertContains('cannot be told', $inspector->problems($info)[0]);

        $settingsTable = "\nDROP TABLE IF EXISTS `settings`;\nCREATE TABLE `settings` (\n  `name` varchar(64) NOT NULL,\n  `value` text NOT NULL,\n"
            . "  PRIMARY KEY (`name`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\nINSERT INTO `settings` (`name`, `value`) VALUES\n('game.ruleset', '\"hearthvale\"');\n";
        $info = $inspector->inspect($this->gz($base . $settingsTable . "\nSET FOREIGN_KEY_CHECKS = 1;\n", 'setting'));
        $this->assertSame(['hearthvale', 'settings'], [$info['ruleset'], $info['ruleset_from']]);
        $this->assertSame([], $inspector->problems($info));
        $this->assertSame('hearthvale', $settings->ruleset() ?? 'hearthvale');

        $own = str_replace("('core/0001_core', 'abc', '2026-01-01 00:00:00');", "('core/0001_core', 'abc', '2026-01-01 00:00:00'),\n('baronies/0001_x', 'abc', '2026-01-01 00:00:00');", $base);
        $info = $inspector->inspect($this->gz($own . "\nSET FOREIGN_KEY_CHECKS = 1;\n", 'folder'));
        $this->assertSame(['baronies', 'migrations'], [$info['ruleset'], $info['ruleset_from']]);
        $this->assertContains('Switch the server to that ruleset', implode(' ', $inspector->problems($info)));
        $this->assertContains('newer RealmForge', implode(' ', $inspector->problems($info)), 'a migration this code does not have');
    }
}
