<?php

declare(strict_types=1);

namespace Realmforge\Core;

/**
 * config/local.php: this server's own settings (database connection, ruleset, admin password hash, cron key), written
 * by the web installer (public/setup/) or the command-line scripts. It is git-ignored, so upgrades never overwrite it.
 * config/config.php reads it; environment variables, when set, take precedence over it.
 * REALMFORGE_LOCAL_CONFIG points at a different file (the tests use it).
 */
final class LocalConfig
{
    public static function path(): string
    {
        return getenv('REALMFORGE_LOCAL_CONFIG') ?: dirname(__DIR__, 2) . '/config/local.php';
    }

    /** @return array<string,mixed> the saved settings, or [] when there is no file yet */
    public static function load(): array
    {
        $path = self::path();
        if (!is_file($path)) {
            return [];
        }
        $data = require $path;
        return is_array($data) ? $data : [];
    }

    /** True when this PHP process can create or replace the file. */
    public static function writable(): bool
    {
        $path = self::path();
        $dir = dirname($path);
        return is_file($path) ? is_writable($path) && is_writable($dir) : is_dir($dir) && is_writable($dir);
    }

    /** The PHP source of a local.php holding $values. */
    public static function render(array $values): string
    {
        return "<?php\n\n"
            . "// This server's own settings, written by Realmforge on " . gmdate('Y-m-d H:i') . " UTC.\n"
            . "// Keep this file private: it holds the database password. Environment variables, when set, override it.\n"
            . "// Change the admin password with: php scripts/set_admin_password.php\n\n"
            . 'return ' . self::export($values) . ";\n";
    }

    /**
     * Merge $values into the saved settings (one level deep per section) and write the file atomically.
     * @return array{ok: bool, error?: string, contents: string}
     */
    public static function save(array $values): array
    {
        $merged = self::load();
        foreach ($values as $section => $settings) {
            $merged[$section] = is_array($settings) && is_array($merged[$section] ?? null)
                ? array_replace($merged[$section], $settings)
                : $settings;
        }
        $contents = self::render($merged);
        $path = self::path();
        if (!self::writable()) {
            return ['ok' => false, 'error' => 'The web server cannot write ' . $path . '.', 'contents' => $contents];
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $contents, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'The web server cannot write ' . $path . '.', 'contents' => $contents];
        }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return ['ok' => false, 'error' => 'Could not replace ' . $path . '.', 'contents' => $contents];
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        return ['ok' => true, 'contents' => $contents];
    }

    /** var_export with short arrays and four-space indents. */
    private static function export(mixed $value, int $depth = 0): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }
        if ($value === []) {
            return '[]';
        }
        $pad = str_repeat('    ', $depth + 1);
        $lines = [];
        foreach ($value as $k => $v) {
            $lines[] = $pad . var_export($k, true) . ' => ' . self::export($v, $depth + 1) . ',';
        }
        return "[\n" . implode("\n", $lines) . "\n" . str_repeat('    ', $depth) . ']';
    }
}
