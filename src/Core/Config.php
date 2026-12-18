<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The server's settings (docs/CORE_SPEC.md#settings), built in three layers, each overriding the one before one level
 * deep per section: config/config.php (the defaults), config/local.php (this server's own file) and environment
 * variables.
 */
final class Config
{
    /** The environment variables read, and the setting each one sets. */
    private const ENV = [
        'DB_HOST' => 'database.host',
        'DB_PORT' => 'database.port',
        'DB_NAME' => 'database.database',
        'DB_USER' => 'database.username',
        'DB_PASS' => 'database.password',
        'APP_DEBUG' => 'app.debug',
        'REALMFORGE_RULESET' => 'game.ruleset',
        'ADMIN_PASSWORD_HASH' => 'security.admin_password',
        'CRON_KEY' => 'scheduler.cron_key',
        'ALLOW_HTTP_SESSIONS' => 'security.allow_http_sessions',
    ];

    /** @return array<string,mixed> */
    public static function load(): array
    {
        $defaults = require dirname(__DIR__, 2) . '/config/config.php';
        $local = LocalConfig::load();
        $config = self::overlay($defaults, $local);
        $configured = isset($local['database']);

        foreach (self::ENV as $variable => $setting) {
            $value = getenv($variable);
            if ($value === false) {
                continue;
            }
            [$section, $key] = explode('.', $setting, 2);
            $config[$section][$key] = $value;
            $configured = $configured || $section === 'database';
        }
        if ($configured) {
            $config['database']['configured'] = true;
        }
        return self::typed($config);
    }

    /**
     * $over laid on $base: a section both hold as arrays is merged key by key, anything else is replaced.
     * @param array<string,mixed> $base @param array<string,mixed> $over
     * @return array<string,mixed>
     */
    public static function overlay(array $base, array $over): array
    {
        foreach ($over as $section => $values) {
            $base[$section] = is_array($values) && is_array($base[$section] ?? null)
                ? array_replace($base[$section], $values)
                : $values;
        }
        return $base;
    }

    /** Give settings that may arrive as text (from the environment) their proper types. */
    private static function typed(array $config): array
    {
        $config['database']['port'] = (int)$config['database']['port'];
        foreach (['app' => 'debug', 'security' => 'allow_http_sessions'] as $section => $key) {
            $config[$section][$key] = filter_var($config[$section][$key], FILTER_VALIDATE_BOOLEAN);
        }
        $config['app']['url'] = (string)($config['app']['url'] ?? '');
        $config['game']['ruleset'] = (string)$config['game']['ruleset'];
        $config['security']['admin_password'] = (string)$config['security']['admin_password'];
        $config['scheduler']['cron_key'] = (string)$config['scheduler']['cron_key'];
        return $config;
    }
}
