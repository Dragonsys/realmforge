<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Messages between players, in threads (docs/CORE_SPEC.md#messages). A new message starts a thread with a subject;
 * replies join it, and the thread sorts by its last reply. Each side sees its own copy of every message and deletes
 * on its own; a row goes once both sides have deleted it. A player may send at most $perHour messages in any hour.
 *
 * Notices from the game (an attack, a treaty, a deal) have no sender; each player's notices gather in one thread,
 * which can be read and deleted but not answered.
 *
 * A family may switch off messages between players (allowPlayers(false), from its ruleset's `messages.players`):
 * send() and reply() are then refused with `messages_off`. What is not between players stays: notify() still adds to
 * the notices thread, and the inbox, threads, unread count, reading and deleting work as before, so earlier messages
 * can still be read.
 */
final class Messages
{
    public const MAX_SUBJECT = 100;
    public const MAX_BODY = 5000;

    private bool $players = true;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private int $perHour = 20,
    ) {}

    /** Whether players may write to each other (the family sets it when it builds the game; on by default). */
    public function allowPlayers(bool $on): void
    {
        $this->players = $on;
    }

    /** Can players write to each other? */
    public function playersAllowed(): bool
    {
        return $this->players;
    }

    /**
     * Start a thread with another player.
     * @return int the message's id, which is also the thread's
     * @throws GameError messages_off, no_recipient, message_self, bad_message, message_limit
     */
    public function send(int $senderId, int $recipientId, string $subject, string $body): int
    {
        $this->needPlayers();
        $subject = trim($subject);
        if ($subject === '' || mb_strlen($subject) > self::MAX_SUBJECT) {
            throw new GameError('bad_message', ['subject' => self::MAX_SUBJECT, 'body' => self::MAX_BODY]);
        }
        // one transaction: until the thread id is set, no other request may see the message (it would list as thread 0)
        return $this->db->transaction(function () use ($senderId, $recipientId, $subject, $body): int {
            $id = $this->insert($senderId, $recipientId, $subject, $body, null);
            $this->db->execute('UPDATE messages SET thread_id = message_id WHERE message_id = :id', ['id' => $id]);
            return $id;
        });
    }

    /**
     * Answer a thread: the message goes to the other player in it.
     * @return int the message's id
     * @throws GameError messages_off, no_message, no_reply, no_recipient, bad_message, message_limit
     */
    public function reply(int $userId, int $threadId, string $body): int
    {
        $this->needPlayers();
        $last = $this->lastOf($userId, $threadId) ?? throw new GameError('no_message');
        if ($last['sender_id'] === null) {
            throw new GameError('no_reply');
        }
        $other = $last['sender_id'] === $userId ? $last['recipient_id'] : $last['sender_id'];
        return $this->insert($userId, $other, $last['subject'], $body, $threadId);
    }

    /** A notice from the game, added to the player's notices thread. */
    public function notify(int $userId, string $text): void
    {
        $text = mb_substr(trim($text), 0, self::MAX_BODY);
        if ($text === '') {
            return;
        }
        // one transaction: a first notice has no thread id until the update below, and no other request may see it before then
        $this->db->transaction(function () use ($userId, $text): void {
            $thread = $this->db->fetchValue(
                'SELECT MAX(thread_id) FROM messages WHERE sender_id IS NULL AND recipient_id = :u AND recipient_deleted = 0',
                ['u' => $userId]
            );
            $this->db->execute(
                "INSERT INTO messages (thread_id, sender_id, recipient_id, subject, body, sent_at, sender_deleted)
                 VALUES (:t, NULL, :r, '', :body, :now, 1)",
                ['t' => $thread, 'r' => $userId, 'body' => $text, 'now' => $this->clock->now()]
            );
            if ($thread === null) {
                $this->db->execute('UPDATE messages SET thread_id = message_id WHERE message_id = :id', ['id' => $this->db->lastInsertId()]);
            }
        });
    }

    /**
     * The player's threads, the latest reply first. other_id is null for the notices thread.
     * @return list<array{thread_id:int, other_id:?int, other:string, subject:string, last_at:int, count:int,
     *     unread:int, notices:bool}>
     */
    public function threads(int $userId, int $limit = 50): array
    {
        $rows = $this->db->fetchAll(
            'SELECT t.thread_id, t.last_id, t.n, t.unread, m.sender_id, m.recipient_id, m.subject, m.sent_at,
                    s.username AS sender, r.username AS recipient
             FROM (SELECT thread_id, MAX(message_id) AS last_id, COUNT(*) AS n,
                          SUM(recipient_id = :u1 AND read_at IS NULL) AS unread
                   FROM messages
                   WHERE (sender_id = :u2 AND sender_deleted = 0) OR (recipient_id = :u3 AND recipient_deleted = 0)
                   GROUP BY thread_id) t
             JOIN messages m ON m.message_id = t.last_id
             LEFT JOIN users s ON s.user_id = m.sender_id JOIN users r ON r.user_id = m.recipient_id
             ORDER BY t.last_id DESC LIMIT ' . max(1, min(200, $limit)),
            ['u1' => $userId, 'u2' => $userId, 'u3' => $userId]
        );
        return array_map(static function (array $r) use ($userId): array {
            $notices = $r['sender_id'] === null;
            $sentByMe = !$notices && (int)$r['sender_id'] === $userId;
            return ['thread_id' => (int)$r['thread_id'],
                'other_id' => $notices ? null : ($sentByMe ? (int)$r['recipient_id'] : (int)$r['sender_id']),
                'other' => $notices ? '' : (string)($sentByMe ? $r['recipient'] : $r['sender']),
                'subject' => (string)$r['subject'], 'last_at' => (int)$r['sent_at'], 'count' => (int)$r['n'],
                'unread' => (int)$r['unread'], 'notices' => $notices];
        }, $rows);
    }

    /**
     * Open a thread: its messages, oldest first. Opening it marks the player's received messages in it read.
     * @return array{thread_id:int, other_id:?int, other:string, subject:string, notices:bool,
     *     messages:list<array{message_id:int, mine:bool, body:string, sent_at:int}>}
     * @throws GameError no_message
     */
    public function thread(int $userId, int $threadId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT m.*, s.username AS sender, r.username AS recipient FROM messages m
             LEFT JOIN users s ON s.user_id = m.sender_id JOIN users r ON r.user_id = m.recipient_id
             WHERE m.thread_id = :t AND ((m.sender_id = :u1 AND m.sender_deleted = 0) OR (m.recipient_id = :u2 AND m.recipient_deleted = 0))
             ORDER BY m.message_id',
            ['t' => $threadId, 'u1' => $userId, 'u2' => $userId]
        );
        if ($rows === []) {
            throw new GameError('no_message');
        }
        $this->db->execute('UPDATE messages SET read_at = :now WHERE thread_id = :t AND recipient_id = :u AND read_at IS NULL',
            ['now' => $this->clock->now(), 't' => $threadId, 'u' => $userId]);
        $last = $rows[array_key_last($rows)];
        $notices = $last['sender_id'] === null;
        $sentByMe = !$notices && (int)$last['sender_id'] === $userId;
        return ['thread_id' => $threadId,
            'other_id' => $notices ? null : ($sentByMe ? (int)$last['recipient_id'] : (int)$last['sender_id']),
            'other' => $notices ? '' : (string)($sentByMe ? $last['recipient'] : $last['sender']),
            'subject' => (string)$last['subject'], 'notices' => $notices,
            'messages' => array_map(static fn(array $r): array => ['message_id' => (int)$r['message_id'],
                'mine' => $r['sender_id'] !== null && (int)$r['sender_id'] === $userId, 'body' => (string)$r['body'],
                'sent_at' => (int)$r['sent_at']], $rows)];
    }

    /** Delete the player's copy of a whole thread. @throws GameError no_message */
    public function deleteThread(int $userId, int $threadId): void
    {
        $changed = $this->db->execute(
            'UPDATE messages SET recipient_deleted = 1 WHERE thread_id = :t AND recipient_id = :u AND recipient_deleted = 0',
            ['t' => $threadId, 'u' => $userId]
        ) + $this->db->execute(
            'UPDATE messages SET sender_deleted = 1 WHERE thread_id = :t AND sender_id = :u AND sender_deleted = 0',
            ['t' => $threadId, 'u' => $userId]
        );
        if ($changed === 0) {
            throw new GameError('no_message');
        }
        $this->db->execute('DELETE FROM messages WHERE thread_id = :t AND sender_deleted = 1 AND recipient_deleted = 1',
            ['t' => $threadId]);
    }

    /**
     * The player's received messages, newest first, without bodies. Notices have no sender name.
     * @return list<array{message_id:int, thread_id:int, other:string, subject:string, sent_at:int, read:bool}>
     */
    public function inbox(int $userId, int $limit = 50): array
    {
        return $this->list(
            "SELECT m.message_id, m.thread_id, COALESCE(u.username, '') AS other, m.subject, m.sent_at, m.read_at FROM messages m
             LEFT JOIN users u ON u.user_id = m.sender_id
             WHERE m.recipient_id = :id AND m.recipient_deleted = 0 ORDER BY m.message_id DESC LIMIT " . max(1, min(200, $limit)),
            $userId
        );
    }

    /**
     * The player's sent messages, newest first, without bodies; read says whether the recipient has opened it.
     * @return list<array{message_id:int, thread_id:int, other:string, subject:string, sent_at:int, read:bool}>
     */
    public function sent(int $userId, int $limit = 50): array
    {
        return $this->list(
            'SELECT m.message_id, m.thread_id, u.username AS other, m.subject, m.sent_at, m.read_at FROM messages m
             JOIN users u ON u.user_id = m.recipient_id
             WHERE m.sender_id = :id AND m.sender_deleted = 0 ORDER BY m.message_id DESC LIMIT ' . max(1, min(200, $limit)),
            $userId
        );
    }

    /**
     * Open one message the player sent or received; opening a received one marks it read. A notice has sender_id 0.
     * @return array{message_id:int, thread_id:int, sender_id:int, recipient_id:int, sender:string, recipient:string,
     *     subject:string, body:string, sent_at:int, read_at:?int}
     * @throws GameError no_message
     */
    public function read(int $userId, int $messageId): array
    {
        $row = $this->db->fetchOne(
            "SELECT m.*, COALESCE(s.username, '') AS sender, r.username AS recipient FROM messages m
             LEFT JOIN users s ON s.user_id = m.sender_id JOIN users r ON r.user_id = m.recipient_id
             WHERE m.message_id = :id", ['id' => $messageId]
        );
        $mine = $row !== null && (((int)$row['recipient_id'] === $userId && (int)$row['recipient_deleted'] === 0)
            || ($row['sender_id'] !== null && (int)$row['sender_id'] === $userId && (int)$row['sender_deleted'] === 0));
        if (!$mine) {
            throw new GameError('no_message');
        }
        $readAt = $row['read_at'] === null ? null : (int)$row['read_at'];
        if ((int)$row['recipient_id'] === $userId && $readAt === null) {
            $readAt = $this->clock->now();
            $this->db->execute('UPDATE messages SET read_at = :now WHERE message_id = :id', ['now' => $readAt, 'id' => $messageId]);
        }
        return ['message_id' => (int)$row['message_id'], 'thread_id' => (int)$row['thread_id'],
            'sender_id' => (int)$row['sender_id'], 'recipient_id' => (int)$row['recipient_id'], 'sender' => (string)$row['sender'],
            'recipient' => (string)$row['recipient'], 'subject' => (string)$row['subject'], 'body' => (string)$row['body'],
            'sent_at' => (int)$row['sent_at'], 'read_at' => $readAt];
    }

    /** Delete the player's copy of one message; the row goes once both sides have. @throws GameError no_message */
    public function delete(int $userId, int $messageId): void
    {
        $changed = $this->db->execute(
            'UPDATE messages SET recipient_deleted = 1 WHERE message_id = :id AND recipient_id = :u AND recipient_deleted = 0',
            ['id' => $messageId, 'u' => $userId]
        ) + $this->db->execute(
            'UPDATE messages SET sender_deleted = 1 WHERE message_id = :id AND sender_id = :u AND sender_deleted = 0',
            ['id' => $messageId, 'u' => $userId]
        );
        if ($changed === 0) {
            throw new GameError('no_message');
        }
        $this->db->execute(
            'DELETE FROM messages WHERE message_id = :id AND sender_deleted = 1 AND recipient_deleted = 1', ['id' => $messageId]
        );
    }

    /** How many received messages (notices included) the player has not opened. */
    public function unread(int $userId): int
    {
        return (int)$this->db->fetchValue(
            'SELECT COUNT(*) FROM messages WHERE recipient_id = :id AND recipient_deleted = 0 AND read_at IS NULL',
            ['id' => $userId]
        );
    }

    /** @throws GameError messages_off */
    private function needPlayers(): void
    {
        if (!$this->players) {
            throw new GameError('messages_off');
        }
    }

    /**
     * Check and store one message from a player.
     * @throws GameError no_recipient, message_self, bad_message, message_limit
     */
    private function insert(int $senderId, int $recipientId, string $subject, string $body, ?int $threadId): int
    {
        $body = trim($body);
        if ($recipientId === $senderId) {
            throw new GameError('message_self');
        }
        if ($this->db->fetchValue('SELECT 1 FROM users WHERE user_id = :id AND banned = 0', ['id' => $recipientId]) === null) {
            throw new GameError('no_recipient');
        }
        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw new GameError('bad_message', ['subject' => self::MAX_SUBJECT, 'body' => self::MAX_BODY]);
        }
        $now = $this->clock->now();
        $sent = (int)$this->db->fetchValue(
            'SELECT COUNT(*) FROM messages WHERE sender_id = :id AND sent_at > :since',
            ['id' => $senderId, 'since' => $now - 3600]
        );
        if ($sent >= $this->perHour) {
            throw new GameError('message_limit', ['max' => $this->perHour]);
        }
        $this->db->execute(
            'INSERT INTO messages (thread_id, sender_id, recipient_id, subject, body, sent_at)
             VALUES (:t, :s, :r, :subject, :body, :now)',
            ['t' => $threadId, 's' => $senderId, 'r' => $recipientId, 'subject' => $subject, 'body' => $body, 'now' => $now]
        );
        return $this->db->lastInsertId();
    }

    /** @return array{sender_id:?int, recipient_id:int, subject:string}|null the thread's last message the player can see */
    private function lastOf(int $userId, int $threadId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT sender_id, recipient_id, subject FROM messages
             WHERE thread_id = :t AND ((sender_id = :u1 AND sender_deleted = 0) OR (recipient_id = :u2 AND recipient_deleted = 0))
             ORDER BY message_id DESC LIMIT 1',
            ['t' => $threadId, 'u1' => $userId, 'u2' => $userId]
        );
        return $row === null ? null : ['sender_id' => $row['sender_id'] === null ? null : (int)$row['sender_id'],
            'recipient_id' => (int)$row['recipient_id'], 'subject' => (string)$row['subject']];
    }

    /** @return list<array{message_id:int, thread_id:int, other:string, subject:string, sent_at:int, read:bool}> */
    private function list(string $sql, int $userId): array
    {
        return array_map(static fn(array $r): array => ['message_id' => (int)$r['message_id'], 'thread_id' => (int)$r['thread_id'],
            'other' => (string)$r['other'], 'subject' => (string)$r['subject'], 'sent_at' => (int)$r['sent_at'],
            'read' => $r['read_at'] !== null], $this->db->fetchAll($sql, ['id' => $userId]));
    }
}
