<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * A mark that ends every session at once (docs/CORE_SPEC.md#backups). A restore replaces the accounts, so a session made before it
 * could name a player who is someone else now (or does not exist yet and gets the same id later). The mark is a file in the
 * backups folder, not a table, so a restore cannot bring an old one back. Each session remembers the mark it was started under; a
 * session whose mark is not the file's is emptied. No file means no mark, and a session with none matches it.
 */
final class SessionEpoch
{
    private const KEY = '_epoch';
    public const FILE = 'session-epoch';

    /** The mark kept in the backups folder $dir; '' when there is none. */
    public static function current(?string $dir): string
    {
        $file = $dir === null ? '' : $dir . '/' . self::FILE;
        return $file !== '' && is_file($file) ? trim((string)file_get_contents($file)) : '';
    }

    /** Make a new mark: every session started before it ends at its next request. */
    public static function bump(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Could not make the backup folder $dir");
        }
        file_put_contents($dir . '/' . self::FILE, bin2hex(random_bytes(16)), LOCK_EX);
    }

    /**
     * Empty $session when it was started under another mark than $epoch, and stamp it with $epoch.
     * @param array<string,mixed> $session
     * @return bool true when the session was emptied
     */
    public static function apply(array &$session, string $epoch): bool
    {
        if ((string)($session[self::KEY] ?? '') === $epoch) {
            return false;
        }
        $session = $epoch === '' ? [] : [self::KEY => $epoch];
        return true;
    }
}
