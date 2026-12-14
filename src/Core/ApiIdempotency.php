<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Idempotency keys for the JSON API's actions: a client may send `Idempotency-Key: <key>` with an action, and a
 * repeat with the same key (from the same API token) gets the first answer back instead of running again. Keys are
 * claimed before the action runs, outside its transaction, so a repeat sent while the first still runs is told so.
 * Answers are kept for a day.
 */
final class ApiIdempotency
{
    public const HEADER = 'Idempotency-Key';
    public const KEY_PATTERN = '/^[A-Za-z0-9_.:-]{1,64}$/';
    /** How long an answer is kept, in seconds. */
    public const KEEP = 86400;

    public function __construct(private Database $db, private Clock $clock) {}

    /**
     * Claim a key for an action. Null when this call claimed it (run the action, then finish() or release()); else
     * the earlier claim: its action, and its status and answer (null while it still runs).
     * @return ?array{action:string, status:?int, body:?array<string,mixed>}
     */
    public function claim(int $tokenId, string $key, string $action): ?array
    {
        $now = $this->clock->now();
        $this->db->execute('DELETE FROM api_idempotency WHERE token_id = :t AND created_at < :old',
            ['t' => $tokenId, 'old' => $now - self::KEEP]);
        $claimed = $this->db->execute(
            'INSERT IGNORE INTO api_idempotency (token_id, idem_key, action, created_at) VALUES (:t, :k, :a, :now)',
            ['t' => $tokenId, 'k' => $key, 'a' => $action, 'now' => $now]
        );
        if ($claimed === 1) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT action, status, body FROM api_idempotency WHERE token_id = :t AND idem_key = :k',
            ['t' => $tokenId, 'k' => $key]);
        if ($row === null) {
            return $this->claim($tokenId, $key, $action);   // it expired in between
        }
        return ['action' => (string)$row['action'], 'status' => $row['status'] === null ? null : (int)$row['status'],
            'body' => $row['body'] === null ? null : (array)json_decode((string)$row['body'], true)];
    }

    /** Keep the answer the action gave. @param array<string,mixed> $body */
    public function finish(int $tokenId, string $key, int $status, array $body): void
    {
        $this->db->execute('UPDATE api_idempotency SET status = :s, body = :b WHERE token_id = :t AND idem_key = :k',
            ['s' => $status, 'b' => json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                't' => $tokenId, 'k' => $key]);
    }

    /** Let the key go after the server failed, so the client may try again with it. */
    public function release(int $tokenId, string $key): void
    {
        $this->db->execute('DELETE FROM api_idempotency WHERE token_id = :t AND idem_key = :k AND status IS NULL',
            ['t' => $tokenId, 'k' => $key]);
    }
}
