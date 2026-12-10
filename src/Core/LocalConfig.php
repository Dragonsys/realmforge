<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * config/local.php, this server's own settings (docs/CORE_SPEC.md#settings): the database connection, the ruleset,
 * the admin password hash and the cron key. The installer and the command-line scripts write it; git ignores it, so
 * upgrades never touch it. REALMFORGE_LOCAL_CONFIG names a different file (the tests use it).
 */
final class LocalConfig
{
    public static function path(): string
    {
        $override = getenv('REALMFORGE_LOCAL_CONFIG');
        return is_string($override) && $override !== '' ? $override : dirname(__DIR__, 2) . '/config/local.php';
    }

    /** @return array<string,mixed> the saved settings, or [] when there are none */
    public static function load(): array
    {
        $path = self::path();
        if (!is_file($path)) {
            return [];
        }
        $saved = require $path;
        return is_array($saved) ? $saved : [];
    }

    /** True when this PHP process may create or replace the file. */
    public static function writable(): bool
    {
        $path = self::path();
        $folder = dirname($path);
        if (!is_dir($folder) || !is_writable($folder)) {
            return false;
        }
        return !is_file($path) || is_writable($path);
    }

    /** The file's PHP source for $values. */
    public static function render(array $values): string
    {
        $header = [
            '<?php',
            '',
            "// This server's own settings, written by RealmForge on " . gmdate('Y-m-d H:i') . ' UTC.',
            '// Keep this file private: it holds the database password. Environment variables, when set, override it.',
            '// Change the admin password with: php scripts/set_admin_password.php',
            '',
        ];
        return implode("\n", $header) . "\nreturn " . self::literal($values, 0) . ";\n";
    }

    /**
     * Merge $values into the saved settings and replace the file in one step (a temporary file renamed into place).
     * @return array{ok: bool, error?: string, contents: string} on failure, contents is what the file should hold
     */
    public static function save(array $values): array
    {
        $contents = self::render(Config::overlay(self::load(), $values));
        $path = self::path();
        $cannot = ['ok' => false, 'error' => 'The web server cannot write ' . $path . '.', 'contents' => $contents];
        if (!self::writable()) {
            return $cannot;
        }
        $temporary = sprintf('%s.%s.tmp', $path, bin2hex(random_bytes(4)));
        if (@file_put_contents($temporary, $contents, LOCK_EX) === false) {
            return $cannot;
        }
        @chmod($temporary, 0640);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            return ['ok' => false, 'error' => 'Could not replace ' . $path . '.', 'contents' => $contents];
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        return ['ok' => true, 'contents' => $contents];
    }

    /** A PHP literal for $value: short arrays, one entry per line, four-space indents. */
    private static function literal(mixed $value, int $depth): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }
        if ($value === []) {
            return '[]';
        }
        $indent = str_repeat('    ', $depth);
        $out = "[\n";
        foreach ($value as $key => $item) {
            $out .= $indent . '    ' . var_export($key, true) . ' => ' . self::literal($item, $depth + 1) . ",\n";
        }
        return $out . $indent . ']';
    }
}
