<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The admin log (docs/CORE_SPEC.md#admin-panel): one row for every change an admin makes to a player, written in the
 * same transaction as the change. A row says when, which player, what was done (a key such as `player.rename`), what
 * changed (field => {from, to}, never a password or a hash), the reason the admin gave, and the address the admin
 * came from, and the acting admin: `admin_user_id` is the player admin's account, or empty for the server password.
 */
final class AdminLog
{
    public function __construct(private Database $db, private Clock $clock) {}

    /** @param array<string,mixed> $changes field => {from, to} (or another JSON-safe value) */
    public function record(int $userId, string $action, array $changes, string $reason, string $address, ?int $adminUserId = null): int
    {
        $this->db->execute(
            'INSERT INTO admin_log (created_at, admin_user_id, admin_address, user_id, action, changes, reason)
             VALUES (:now, :admin, :address, :user, :action, :changes, :reason)',
            ['now' => $this->clock->now(), 'admin' => $adminUserId, 'address' => mb_substr($address, 0, 45), 'user' => $userId,
                'action' => $action, 'changes' => json_encode($changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'reason' => $reason]
        );
        return $this->db->lastInsertId();
    }

    /**
     * The player's history, newest first.
     * @return list<array{log_id:int, created_at:int, admin_user_id:?int, admin_name:?string, address:string, action:string,
     *     changes:array<string,mixed>, reason:string}>
     */
    public function forPlayer(int $userId, int $limit = 50, int $offset = 0): array
    {
        $rows = $this->db->fetchAll(
            'SELECT l.log_id, l.created_at, l.admin_user_id, a.username AS admin_name, l.admin_address, l.action, l.changes, l.reason
             FROM admin_log l LEFT JOIN users a ON a.user_id = l.admin_user_id
             WHERE l.user_id = :u ORDER BY l.log_id DESC LIMIT ' . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            ['u' => $userId]
        );
        return array_map(static function (array $r): array {
            $changes = json_decode((string)$r['changes'], true);
            return ['log_id' => (int)$r['log_id'], 'created_at' => (int)$r['created_at'],
                'admin_user_id' => $r['admin_user_id'] === null ? null : (int)$r['admin_user_id'],
                'admin_name' => $r['admin_name'] === null ? null : (string)$r['admin_name'],
                'address' => (string)$r['admin_address'], 'action' => (string)$r['action'],
                'changes' => is_array($changes) ? $changes : [], 'reason' => (string)$r['reason']];
        }, $rows);
    }

    public function countForPlayer(int $userId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM admin_log WHERE user_id = :u', ['u' => $userId]);
    }
}
