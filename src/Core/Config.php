<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The server's settings: the defaults in config/config.php, then config/local.php (written by the installer), then
 * environment variables, each overriding the one before.
 */
final class Config
{
    /** Environment variable => [section, key] for the settings that may come from the environment. */
    private const ENV = [
        'DB_HOST' => ['database', 'host'],
        'DB_PORT' => ['database', 'port'],
        'DB_NAME' => ['database', 'database'],
        'DB_USER' => ['database', 'username'],
        'DB_PASS' => ['database', 'password'],
        'APP_DEBUG' => ['app', 'debug'],
        'REALMFORGE_RULESET' => ['game', 'ruleset'],
        'ADMIN_PASSWORD_HASH' => ['security', 'admin_password'],
        'CRON_KEY' => ['scheduler', 'cron_key'],
        'ALLOW_HTTP_SESSIONS' => ['security', 'allow_http_sessions'],
    ];

    /** @return array<string,mixed> */
    public static function load(): array
    {
        $config = require dirname(__DIR__, 2) . '/config/config.php';
        $local = LocalConfig::load();

        // config/local.php overrides the defaults, one level deep per section.
        foreach ($local as $section => $values) {
            $config[$section] = is_array($values) && is_array($config[$section] ?? null)
                ? array_replace($config[$section], $values)
                : $values;
        }
        if (isset($local['database'])) {
            $config['database']['configured'] = true;
        }

        foreach (self::ENV as $variable => [$section, $key]) {
            $value = getenv($variable);
            if ($value === false) {
                continue;
            }
            $config[$section][$key] = $value;
            if ($section === 'database') {
                $config['database']['configured'] = true;
            }
        }

        $config['database']['port'] = (int)$config['database']['port'];
        $config['app']['debug'] = filter_var($config['app']['debug'], FILTER_VALIDATE_BOOLEAN);
        $config['security']['allow_http_sessions'] = filter_var($config['security']['allow_http_sessions'], FILTER_VALIDATE_BOOLEAN);
        foreach ([['game', 'ruleset'], ['security', 'admin_password'], ['scheduler', 'cron_key']] as [$section, $key]) {
            $config[$section][$key] = (string)$config[$section][$key];
        }
        return $config;
    }
}
