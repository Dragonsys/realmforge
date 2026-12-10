<?php

declare(strict_types=1);

namespace Realmforge\Core;

/**
 * Fixed-window counters in the rate_limits table, for things like failed sign-ins: at most $limit hits per key in
 * each window of $windowSeconds. The count is bumped with one atomic INSERT ... ON DUPLICATE KEY UPDATE, so
 * concurrent requests cannot slip past it.
 */
class RateLimiter
{
    public function __construct(private Database $db) {}

    /** True while $key has fewer than $limit hits in the current window. Does not count a hit. */
    public function allowed(string $key, int $limit, int $windowSeconds): bool
    {
        return $this->hits($key, $windowSeconds) < max(1, $limit);
    }

    /** Count one hit for $key and return the hits in the current window, this one included. */
    public function hit(string $key, int $windowSeconds): int
    {
        $window = $this->window($windowSeconds);
        $this->db->execute(
            // No VALUES() in the update: MySQL deprecates it, and MariaDB lacks MySQL's replacement (row aliases).
            'INSERT INTO rate_limits (bucket, window_start, hits) VALUES (:bucket, :window, 1)
             ON DUPLICATE KEY UPDATE hits = IF(window_start = :same_window, hits + 1, 1),
                                     window_start = :new_window',
            ['bucket' => self::bucket($key), 'window' => $window, 'same_window' => $window, 'new_window' => $window]
        );
        return $this->hits($key, $windowSeconds);
    }

    public function clear(string $key): void
    {
        $this->db->execute('DELETE FROM rate_limits WHERE bucket = :bucket', ['bucket' => self::bucket($key)]);
    }

    private function hits(string $key, int $windowSeconds): int
    {
        return (int)$this->db->fetchValue(
            'SELECT hits FROM rate_limits WHERE bucket = :bucket AND window_start = :window',
            ['bucket' => self::bucket($key), 'window' => $this->window($windowSeconds)]
        );
    }

    private function window(int $windowSeconds): int
    {
        $windowSeconds = max(1, $windowSeconds);
        return intdiv(time(), $windowSeconds) * $windowSeconds;
    }

    /** Keys may hold addresses or names: store a fixed-length hash instead. */
    private static function bucket(string $key): string
    {
        return hash('sha256', $key);
    }
}
