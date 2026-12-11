<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Server settings an admin may change in the admin panel. Each one overrides the same key of config/config.php and
 * is stored in the `settings` table as JSON. Only the keys in EDITABLE can be stored; anything else (database,
 * passwords, keys) stays in config/local.php.
 */
final class Settings
{
    /**
     * key => [type, min, max, what it does]; type is bool, int or string (min and max are lengths for a string).
     * @var array<string,array{0:string,1:int,2:int,3:string}>
     */
    public const EDITABLE = [
        'rounds.auto_start' => ['bool', 0, 1, 'Start the next round on its own after the pause'],
        'rounds.pause_hours' => ['int', 0, 720, 'Hours between rounds started on their own'],
        'rounds.days' => ['int', 1, 365, 'Length in days of rounds started on their own'],
        'rounds.name' => ['string', 1, 64, 'Name of rounds started on their own ({n} is the number)'],
        'rounds.hall_of_fame' => ['int', 1, 100, 'Places kept in the Hall of Fame'],
        'messages.per_hour' => ['int', 1, 1000, 'Messages one player may send in an hour'],
        'scheduler.run_on_page_load' => ['bool', 0, 1, 'Run due tasks during page loads'],
        'backups.enabled' => ['bool', 0, 1, 'Make backups in the background'],
        'backups.interval_hours' => ['int', 1, 720, 'Hours between backups'],
        'backups.keep' => ['int', 1, 100, 'Finished backups to keep'],
        'api.enabled' => ['bool', 0, 1, 'Answer the JSON API'],
        'api.per_minute' => ['int', 1, 10000, 'API requests one token may make in a minute'],
    ];

    public function __construct(private Database $db, private Clock $clock) {}

    /**
     * The stored settings; none when the table is not there yet (before the migration).
     * @return array<string,bool|int|string>
     */
    public function stored(): array
    {
        try {
            $rows = $this->db->fetchAll('SELECT name, value FROM settings');
        } catch (\PDOException) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $name = (string)$r['name'];
            if (isset(self::EDITABLE[$name])) {
                $out[$name] = json_decode((string)$r['value'], true);
            }
        }
        return $out;
    }

    /** $config with the stored settings laid over it. */
    public function apply(array $config): array
    {
        foreach ($this->stored() as $name => $value) {
            [$section, $key] = explode('.', $name, 2);
            $config[$section][$key] = $value;
        }
        return $config;
    }

    /** Every editable setting's value in $config (null when it has none). @return array<string,mixed> */
    public static function current(array $config): array
    {
        $out = [];
        foreach (array_keys(self::EDITABLE) as $name) {
            [$section, $key] = explode('.', $name, 2);
            $out[$name] = $config[$section][$key] ?? null;
        }
        return $out;
    }

    /**
     * Store the settings in $input (a form: name => text; a bool missing from the form is off). Nothing is stored
     * unless every value is good.
     * @param array<string,mixed> $input
     * @return array<string,string> problems, by setting name (none when saved)
     */
    public function save(array $input): array
    {
        $values = [];
        $problems = [];
        foreach (self::EDITABLE as $name => [$type, $min, $max]) {
            $field = str_replace('.', '__', $name);
            $raw = $input[$field] ?? null;
            if ($type === 'bool') {
                $values[$name] = in_array($raw, ['1', 'on', 'true', true, 1], true);
                continue;
            }
            $text = trim(is_scalar($raw) ? (string)$raw : '');
            if ($type === 'int') {
                if (preg_match('/^\d{1,9}$/', $text) !== 1 || (int)$text < $min || (int)$text > $max) {
                    $problems[$name] = "must be a whole number from $min to $max";
                    continue;
                }
                $values[$name] = (int)$text;
            } elseif (mb_strlen($text) < $min || mb_strlen($text) > $max) {
                $problems[$name] = "must be $min to $max characters";
            } else {
                $values[$name] = $text;
            }
        }
        if ($problems !== []) {
            return $problems;
        }
        $this->db->transaction(function (Database $db) use ($values): void {
            foreach ($values as $name => $value) {
                $db->execute(
                    'INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t)
                     ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
                    ['n' => $name, 'v' => json_encode($value), 't' => $this->clock->now(),
                        'v2' => json_encode($value), 't2' => $this->clock->now()]
                );
            }
        });
        return [];
    }

    /** Forget every stored setting, so config/config.php and config/local.php apply again. */
    public function reset(): void
    {
        $this->db->execute('DELETE FROM settings');
    }
}
