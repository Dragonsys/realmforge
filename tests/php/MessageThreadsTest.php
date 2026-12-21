<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use PDOStatement;
use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Messages;
use RealmForge\Services\Migrator;

/**
 * Every thread the list shows can be opened (#231): a message is saved and given its thread id in two statements, so a reader
 * between them used to find a row with no thread id, which the list showed as thread 0 and no page could open. Against a real
 * database, with a second connection as the reader.
 */
final class MessageThreadsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    /** @var array<string,int> */
    private array $users = [];

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM users');
        foreach (['ann', 'ben'] as $name) {
            $db->execute('INSERT INTO users (username, email, password_hash, created_at) VALUES (:n, :e, :p, :t)',
                ['n' => $name, 'e' => "$name@example.test", 'p' => 'x', 't' => self::T0]);
            $this->users[$name] = $db->lastInsertId();
        }
    }

    /** Messages on a connection of its own, as another request has it. */
    private function reader(): Messages
    {
        return new Messages(new Database(static::$config), new Clock(self::T0));
    }

    /**
     * Messages that, just before it gives a message its thread id, lets a second request read the player's thread list; what that
     * request saw is kept in $seen.
     * @param list<list<array<string,mixed>>> $seen
     */
    private function writerWatchedBy(int $userId, array &$seen): Messages
    {
        $reader = $this->reader();
        $db = new class(static::$config) extends Database {
            /** @var null|callable(): void */
            public $beforeThreadId = null;

            public function query(string $sql, array $params = []): PDOStatement
            {
                if ($this->beforeThreadId !== null && str_starts_with($sql, 'UPDATE messages SET thread_id')) {
                    ($this->beforeThreadId)();
                }
                return parent::query($sql, $params);
            }
        };
        $db->beforeThreadId = static function () use ($reader, $userId, &$seen): void {
            $seen[] = $reader->threads($userId);
        };
        return new Messages($db, new Clock(self::T0));
    }

    /** Every thread the list shows opens. */
    private function assertEveryThreadOpens(Messages $m, int $userId): void
    {
        foreach ($m->threads($userId) as $t) {
            $this->assertTrue($t['thread_id'] > 0, 'a listed thread has an id');
            $this->assertTrue($m->thread($userId, $t['thread_id'])['messages'] !== [], 'the thread opens');
        }
    }

    public function testAMessageIsNotSeenBeforeItsThreadIdIsSet(): void
    {
        $seen = [];
        $m = $this->writerWatchedBy($this->users['ben'], $seen);
        $id = $m->send($this->users['ann'], $this->users['ben'], 'Terms', 'Peace for gold?');
        $this->assertSame([[]], $seen, 'another request saw no half-saved message');
        $threads = $this->reader()->threads($this->users['ben']);
        $this->assertSame([$id], array_column($threads, 'thread_id'));
        $this->assertEveryThreadOpens($this->reader(), $this->users['ben']);
    }

    public function testAFirstNoticeIsNotSeenBeforeItsThreadIdIsSet(): void
    {
        $seen = [];
        $m = $this->writerWatchedBy($this->users['ann'], $seen);
        $m->notify($this->users['ann'], 'Benria poached your cooks.');
        $this->assertSame([[]], $seen, 'another request saw no half-saved notice');
        $m->notify($this->users['ann'], 'Benria poached more cooks.');
        $this->assertSame([[]], $seen, 'a later notice joins the thread and needs no second step');
        $reader = $this->reader();
        $threads = $reader->threads($this->users['ann']);
        $this->assertSame(1, count($threads), 'one notices thread');
        $this->assertTrue($threads[0]['notices'] && $threads[0]['count'] === 2, 'with both notices');
        $this->assertEveryThreadOpens($reader, $this->users['ann']);
    }

    public function testAFailedMessageLeavesNothingBehind(): void
    {
        $m = $this->reader();
        $e = $this->assertThrows(GameError::class, fn() => $m->send($this->users['ann'], $this->users['ben'], 'Hi', ''));
        $this->assertTrue($e instanceof GameError && $e->key === 'bad_message', 'an empty message is refused');
        $this->assertSame(0, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM messages'));
    }

    public function testEveryThreadOpensWhateverCameBefore(): void
    {
        $m = $this->reader();
        $ann = $this->users['ann'];
        $ben = $this->users['ben'];
        $m->notify($ann, 'One');
        $m->send($ben, $ann, 'Hello', 'Hi');
        $m->notify($ann, 'Two');
        $m->reply($ann, $m->threads($ann)[1]['thread_id'], 'Hi back');
        $m->deleteThread($ann, $m->threads($ann)[0]['thread_id']);
        $m->notify($ann, 'Three');
        $m->notify($ben, 'Four');
        foreach ([$ann, $ben] as $user) {
            $this->assertEveryThreadOpens($m, $user);
        }
    }

    public function testTheMigrationGivesAStrandedMessageAThread(): void
    {
        $db = $this->db();
        $now = self::T0;
        $db->execute("INSERT INTO messages (thread_id, sender_id, recipient_id, subject, body, sent_at, sender_deleted)
                      VALUES (NULL, NULL, :r, '', 'A stranded notice', :now, 1)", ['r' => $this->users['ann'], 'now' => $now]);
        $id = $db->lastInsertId();
        $db->execute("INSERT INTO messages (thread_id, sender_id, recipient_id, subject, body, sent_at) VALUES (:id, :s, :r, 'Kept', 'x', :now)",
            ['id' => $id + 100, 's' => $this->users['ben'], 'r' => $this->users['ann'], 'now' => $now]);
        $m = $this->reader();
        $this->assertTrue(in_array(0, array_column($m->threads($this->users['ann']), 'thread_id'), true), 'the stranded notice lists as thread 0');

        $file = __DIR__ . '/../../database/migrations/core/0020_message_thread_ids.sql';
        foreach (Migrator::statements((string)file_get_contents($file)) as $statement) {
            $db->connection()->exec($statement);
        }

        $this->assertSame([$id + 100, $id], array_column($m->threads($this->users['ann']), 'thread_id'));
        $this->assertEveryThreadOpens($m, $this->users['ann']);
        $this->assertSame($id + 100, (int)$db->fetchValue("SELECT thread_id FROM messages WHERE subject = 'Kept'"), 'a message with a thread keeps it');
    }
}
