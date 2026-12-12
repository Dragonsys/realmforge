<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** Notices from the admin, shown at the top of every page until they expire. */
final class Announcements
{
    public function __construct(private Database $db, private Clock $clock) {}

    /**
     * Post a notice; $hours null keeps it until it is deleted.
     * @throws GameError bad_announcement (1 to 500 characters), bad_hours (1 to 8760)
     */
    public function post(string $message, ?int $hours = null): int
    {
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 500) {
            throw new GameError('bad_announcement');
        }
        if ($hours !== null && ($hours < 1 || $hours > 8760)) {
            throw new GameError('bad_hours');
        }
        $now = $this->clock->now();
        $this->db->execute(
            'INSERT INTO announcements (message, created_at, expires_at) VALUES (:m, :now, :until)',
            ['m' => $message, 'now' => $now, 'until' => $hours === null ? null : $now + $hours * 3600]
        );
        return $this->db->lastInsertId();
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM announcements WHERE announcement_id = :id', ['id' => $id]);
    }

    /**
     * The notices to show now, newest first; none before the table exists.
     * @return list<array{announcement_id:int, message:string, created_at:int, expires_at:?int}>
     */
    public function active(int $limit = 5): array
    {
        try {
            return $this->rows('WHERE expires_at IS NULL OR expires_at > :now', ['now' => $this->clock->now()], $limit);
        } catch (\PDOException) {
            return [];
        }
    }

    /** Every notice, expired ones too, newest first. @return list<array{announcement_id:int, message:string, created_at:int, expires_at:?int}> */
    public function all(int $limit = 100): array
    {
        return $this->rows('', [], $limit);
    }

    private function rows(string $where, array $params, int $limit): array
    {
        $rows = $this->db->fetchAll(
            "SELECT announcement_id, message, created_at, expires_at FROM announcements $where
             ORDER BY created_at DESC, announcement_id DESC LIMIT " . max(1, min(500, $limit)),
            $params
        );
        return array_map(static fn(array $r): array => ['announcement_id' => (int)$r['announcement_id'],
            'message' => (string)$r['message'], 'created_at' => (int)$r['created_at'],
            'expires_at' => $r['expires_at'] === null ? null : (int)$r['expires_at']], $rows);
    }
}
