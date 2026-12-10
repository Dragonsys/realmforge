<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Counts hits per key in fixed time windows (docs/CORE_SPEC.md#rate-limiter), for things like failed sign-ins. A key
 * is stored only as its SHA-256 hash. Counting is one atomic statement, so requests arriving together can't both slip
 * under the limit.
 */
class RateLimiter
{
    public function __construct(private Database $db) {}

    /** True while $key has had fewer than $limit hits in this window. Counts nothing. */
    public function allowed(string $key, int $limit, int $windowSeconds): bool
    {
        return $this->count($key, self::windowStart($windowSeconds)) < max(1, $limit);
    }

    /** Count one hit for $key. @return int the hits in this window, this one included */
    public function hit(string $key, int $windowSeconds): int
    {
        $start = self::windowStart($windowSeconds);
        // A row from an older window starts again at 1. (No VALUES() here: MySQL deprecates it, and MariaDB has no
        // row aliases, MySQL's replacement.)
        $this->db->execute(
            'INSERT INTO rate_limits (bucket, window_start, hits) VALUES (:bucket, :start, 1)
             ON DUPLICATE KEY UPDATE hits = CASE WHEN window_start = :current THEN hits + 1 ELSE 1 END,
                                     window_start = :moved',
            ['bucket' => self::bucket($key), 'start' => $start, 'current' => $start, 'moved' => $start]
        );
        return $this->count($key, $start);
    }

    public function clear(string $key): void
    {
        $this->db->execute('DELETE FROM rate_limits WHERE bucket = :bucket', ['bucket' => self::bucket($key)]);
    }

    private function count(string $key, int $start): int
    {
        return (int)$this->db->fetchValue(
            'SELECT hits FROM rate_limits WHERE bucket = :bucket AND window_start = :start',
            ['bucket' => self::bucket($key), 'start' => $start]
        );
    }

    /** The start of the current window: now, rounded down to a whole number of windows. */
    private static function windowStart(int $windowSeconds): int
    {
        $length = max(1, $windowSeconds);
        $now = time();
        return $now - $now % $length;
    }

    private static function bucket(string $key): string
    {
        return hash('sha256', $key);
    }
}
