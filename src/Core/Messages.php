<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Messages between players (docs/CORE_SPEC.md#messages): a subject and a body from one account to another. Each side
 * sees its own copy, in the inbox or among the sent messages, and deletes it on its own; the row goes once both have.
 * A player may send at most $perHour messages in any hour.
 */
final class Messages
{
    public const MAX_SUBJECT = 100;
    public const MAX_BODY = 5000;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private int $perHour = 20,
    ) {}

    /**
     * @return int the message's id
     * @throws GameError no_recipient, message_self, bad_message, message_limit
     */
    public function send(int $senderId, int $recipientId, string $subject, string $body): int
    {
        $subject = trim($subject);
        $body = trim($body);
        if ($recipientId === $senderId) {
            throw new GameError('message_self');
        }
        if ($this->db->fetchValue('SELECT 1 FROM users WHERE user_id = :id AND banned = 0', ['id' => $recipientId]) === null) {
            throw new GameError('no_recipient');
        }
        if ($subject === '' || mb_strlen($subject) > self::MAX_SUBJECT || $body === '' || mb_strlen($body) > self::MAX_BODY) {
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
            'INSERT INTO messages (sender_id, recipient_id, subject, body, sent_at) VALUES (:s, :r, :subject, :body, :now)',
            ['s' => $senderId, 'r' => $recipientId, 'subject' => $subject, 'body' => $body, 'now' => $now]
        );
        return $this->db->lastInsertId();
    }

    /**
     * The player's received messages, newest first, without bodies.
     * @return list<array{message_id:int, other:string, subject:string, sent_at:int, read:bool}>
     */
    public function inbox(int $userId, int $limit = 50): array
    {
        return $this->list(
            'SELECT m.message_id, u.username AS other, m.subject, m.sent_at, m.read_at FROM messages m
             JOIN users u ON u.user_id = m.sender_id
             WHERE m.recipient_id = :id AND m.recipient_deleted = 0 ORDER BY m.message_id DESC LIMIT ' . max(1, min(200, $limit)),
            $userId
        );
    }

    /**
     * The player's sent messages, newest first, without bodies; read says whether the recipient has opened it.
     * @return list<array{message_id:int, other:string, subject:string, sent_at:int, read:bool}>
     */
    public function sent(int $userId, int $limit = 50): array
    {
        return $this->list(
            'SELECT m.message_id, u.username AS other, m.subject, m.sent_at, m.read_at FROM messages m
             JOIN users u ON u.user_id = m.recipient_id
             WHERE m.sender_id = :id AND m.sender_deleted = 0 ORDER BY m.message_id DESC LIMIT ' . max(1, min(200, $limit)),
            $userId
        );
    }

    /**
     * Open a message the player sent or received; opening a received one marks it read.
     * @return array{message_id:int, sender_id:int, recipient_id:int, sender:string, recipient:string, subject:string,
     *     body:string, sent_at:int, read_at:?int}
     * @throws GameError no_message
     */
    public function read(int $userId, int $messageId): array
    {
        $row = $this->db->fetchOne(
            'SELECT m.*, s.username AS sender, r.username AS recipient FROM messages m
             JOIN users s ON s.user_id = m.sender_id JOIN users r ON r.user_id = m.recipient_id
             WHERE m.message_id = :id', ['id' => $messageId]
        );
        $mine = $row !== null && (((int)$row['recipient_id'] === $userId && (int)$row['recipient_deleted'] === 0)
            || ((int)$row['sender_id'] === $userId && (int)$row['sender_deleted'] === 0));
        if (!$mine) {
            throw new GameError('no_message');
        }
        $readAt = $row['read_at'] === null ? null : (int)$row['read_at'];
        if ((int)$row['recipient_id'] === $userId && $readAt === null) {
            $readAt = $this->clock->now();
            $this->db->execute('UPDATE messages SET read_at = :now WHERE message_id = :id', ['now' => $readAt, 'id' => $messageId]);
        }
        return ['message_id' => (int)$row['message_id'], 'sender_id' => (int)$row['sender_id'],
            'recipient_id' => (int)$row['recipient_id'], 'sender' => (string)$row['sender'],
            'recipient' => (string)$row['recipient'], 'subject' => (string)$row['subject'], 'body' => (string)$row['body'],
            'sent_at' => (int)$row['sent_at'], 'read_at' => $readAt];
    }

    /** Delete the player's copy; the message goes once both sides have deleted it. @throws GameError no_message */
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

    /** How many received messages the player has not opened. */
    public function unread(int $userId): int
    {
        return (int)$this->db->fetchValue(
            'SELECT COUNT(*) FROM messages WHERE recipient_id = :id AND recipient_deleted = 0 AND read_at IS NULL',
            ['id' => $userId]
        );
    }

    /** @return list<array{message_id:int, other:string, subject:string, sent_at:int, read:bool}> */
    private function list(string $sql, int $userId): array
    {
        return array_map(static fn(array $r): array => ['message_id' => (int)$r['message_id'], 'other' => (string)$r['other'],
            'subject' => (string)$r['subject'], 'sent_at' => (int)$r['sent_at'], 'read' => $r['read_at'] !== null],
            $this->db->fetchAll($sql, ['id' => $userId]));
    }
}
