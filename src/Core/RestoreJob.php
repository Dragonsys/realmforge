<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The state of a running restore (RestoreService), kept in a file in the backups folder and not in the database: the database is
 * what is being replaced, and the file's existence is what puts the site in maintenance (App checks it before anything else).
 * It is written atomically, and one step at a time runs under a lock on a second file.
 */
final class RestoreJob
{
    public const FILE = 'restore-job.json';
    private const LOCK = 'restore-job.lock';

    public function __construct(private string $dir) {}

    /** True while a restore is running, or has stopped on an error and waits for the admin. */
    public static function active(string $dir): bool
    {
        return is_file($dir . '/' . self::FILE);
    }

    public function exists(): bool
    {
        return self::active($this->dir);
    }

    /** @return array<string,mixed>|null null when there is no job, or the file cannot be read */
    public function read(): ?array
    {
        $text = is_file($this->path()) ? file_get_contents($this->path()) : false;
        $state = $text === false ? null : json_decode($text, true);
        return is_array($state) ? $state : null;
    }

    /** Start a job; false when one exists already. @param array<string,mixed> $state */
    public function create(array $state): bool
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("Could not make the backup folder $this->dir");
        }
        $file = @fopen($this->path(), 'xb');
        if ($file === false) {
            return false;
        }
        $ok = fwrite($file, json_encode($state, JSON_THROW_ON_ERROR)) !== false;
        $ok = fclose($file) && $ok;
        if (!$ok) {
            @unlink($this->path());
            throw new \RuntimeException('Could not write the restore job file');
        }
        return true;
    }

    /** @param array<string,mixed> $state */
    public function write(array $state): void
    {
        $temp = $this->path() . '.tmp';
        if (file_put_contents($temp, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($temp, $this->path())) {
            throw new \RuntimeException('Could not write the restore job file');
        }
    }

    public function remove(): void
    {
        @unlink($this->path());
    }

    /**
     * Take the lock for one step; null when another request holds it.
     * @return resource|null
     */
    public function lock()
    {
        $file = @fopen($this->dir . '/' . self::LOCK, 'cb');
        if ($file === false) {
            return null;
        }
        if (!flock($file, LOCK_EX | LOCK_NB)) {
            fclose($file);
            return null;
        }
        return $file;
    }

    /** @param resource $lock from lock() */
    public function unlock($lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    public function path(): string
    {
        return $this->dir . '/' . self::FILE;
    }
}
