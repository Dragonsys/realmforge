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
        'rounds.name' => ['string', 1, 64, 'Pattern for the name of rounds started on their own, when no name is left to give ({n} is the number)'],
        'rounds.names' => ['string', 0, 14000, 'Names for rounds started on their own, one per line (each is used once; empty for none)'],
        'rounds.name_order' => ['string', 0, 8, 'Order of the names above (in_order is the order written)'],
        'rounds.modifiers' => ['string', 0, 200, 'Round modifiers of rounds started on their own (keys split by commas; empty for none)'],
        'rounds.goal' => ['string', 0, 64, 'Goal of rounds started on their own (a goal key, or key:target for a first-to goal; empty for none)'],
        'rounds.season' => ['string', 0, 32, 'Season of rounds started on their own (a season key; it replaces their length, modifiers and goal; empty for none)'],
        'rounds.hall_of_fame' => ['int', 1, 100, 'Places kept in the Hall of Fame'],
        'messages.per_hour' => ['int', 1, 1000, 'Messages one player may send in an hour'],
        'turns.warn_percent' => ['int', 1, 100, 'Warn players when stored turns reach this percent of the cap'],
        'targets.idle_hours' => ['int', 1, 8760, 'Hours without a turn spent after which the War page may hide an empire as idle'],
        'themes.offered' => ['string', 0, 200, 'Themes players may choose from (theme keys split by commas; empty for all of the ruleset\'s)'],
        'themes.default' => ['string', 0, 32, 'The theme players have until they choose one, and visitors not signed in see (a theme key; empty for the ruleset\'s own)'],
        'reports.stale_minutes' => ['int', 1, 43200, 'Minutes after which a report about another empire is greyed out'],
        'scheduler.run_on_page_load' => ['bool', 0, 1, 'Run due tasks during page loads'],
        'backups.enabled' => ['bool', 0, 1, 'Make backups in the background'],
        'backups.interval_hours' => ['int', 1, 720, 'Hours between backups'],
        'backups.keep' => ['int', 1, 100, 'Finished backups to keep'],
        'modules.verify' => ['bool', 0, 1, 'Install only modules whose files match a tested version'],
        'rulesets.verify' => ['bool', 0, 1, 'Install or switch to only rulesets whose files match a tested version'],
        'api.enabled' => ['bool', 0, 1, 'Answer the JSON API'],
        'api.per_minute' => ['int', 1, 10000, 'API requests one token may make in a minute'],
    ];

    /** The ruleset the admin switched to (RulesetSwitch); it wins over config game.ruleset. */
    public const RULESET = 'game.ruleset';

    public function __construct(private Database $db, private Clock $clock) {}

    /** The ruleset the admin switched to, or null (none stored, or the table is not there yet). */
    public function ruleset(): ?string
    {
        try {
            $value = $this->db->fetchValue('SELECT value FROM settings WHERE name = :n', ['n' => self::RULESET]);
        } catch (\PDOException) {
            return null;
        }
        $key = $value === null ? null : json_decode((string)$value, true);
        return is_string($key) && preg_match(Rulesets::KEY_PATTERN, $key) === 1 ? Rulesets::canonical($key) : null;
    }

    /**
     * The ruleset the server runs: REALMFORGE_RULESET when set (test servers), else the one the admin switched to,
     * else config game.ruleset.
     * @param array<string,mixed> $config
     */
    public static function serverRuleset(Database $db, array $config): string
    {
        $stored = getenv('REALMFORGE_RULESET') === false ? (new self($db, new Clock()))->ruleset() : null;
        return Rulesets::canonical($stored ?? (string)($config['game']['ruleset'] ?? ''));
    }

    public function setRuleset(string $key): void
    {
        $key = Rulesets::canonical($key);
        $this->db->execute(
            'INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t) ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
            ['n' => self::RULESET, 'v' => json_encode($key), 't' => $this->clock->now(), 'v2' => json_encode($key),
                't2' => $this->clock->now()]
        );
    }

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
            [$value, $problem] = Field::parse($type, $min, $max, $input[str_replace('.', '__', $name)] ?? null);
            if ($problem !== null) {
                $problems[$name] = $problem;
            } else {
                $values[$name] = $value;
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

    /**
     * Forget every stored setting, so config/config.php and config/local.php apply again; the ruleset, the navigation
     * choices (NavigationSettings, which has its own button) and the game list's opt-in (GameListSettings) and last result
     * (GameListRegistrar) and the computer players' choices, key and heartbeat (ComputerSettings and ComputerLlmSettings, edited on their own page) stay.
     */
    public function reset(): void
    {
        // every name that starts with `computer` is the computer players' (ComputerSettings, ComputerLlmSettings and their notes)
        $this->db->execute("DELETE FROM settings WHERE name NOT IN (:n, :nav, :list, :result) AND name NOT LIKE 'computer%'",
            ['n' => self::RULESET, 'nav' => NavigationSettings::NAME, 'list' => GameListSettings::NAME, 'result' => GameListRegistrar::NAME]);
    }
}
