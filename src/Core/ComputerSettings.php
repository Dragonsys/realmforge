<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The admin's choices for computer players (docs/CORE_SPEC.md#computer-players), one server setting, `computer` in the
 * `settings` table (JSON), laid over the defaults of config `computer` (config/config.php, config/local.php). They are edited on
 * the Computer players page, not on the Settings page, since the mixes are lists. Settings::reset() leaves them alone.
 *
 * - target: how many computer players the engine keeps in a round (0: none; the admin may still add players by hand).
 * - mix, difficulties: how the engine picks a new player's personality and difficulty, as a weight for each (0 leaves it out).
 * - attackable: human players may attack and cast ops on computer players; off keeps them out of every target list and refuses.
 * - churn: they join and leave during a round, and a fallen one is replaced; off fills the target when the round starts and
 *   leaves it there.
 * - disclosure: a short note on the front page and the Round page says the game has computer players (never which).
 * - batch: how many players one run of the timed task wakes; max_actions: the most moves one session plays.
 * - The daily rhythm (Core\ComputerSchedule): each local day a player's play window opens up to `drift_hours` earlier or later than its
 *   usual hour and is `length_percent` per cent shorter or longer, it holds up to `session_drift` sessions more or fewer, `day_off_percent`
 *   per cent of the days are a day off, and on `extra_percent` per cent of the other days it also plays once outside its window.
 * The language-model driver's own choices (the switch, the model, the key, the budgets) are Core\ComputerLlmSettings.
 */
final class ComputerSettings
{
    public const NAME = 'computer';

    /** The personalities a mix may weigh (a family's strategy may know fewer). */
    public const PERSONALITIES = ['builder', 'raider', 'trader', 'turtle'];

    public const DIFFICULTIES = ['easy', 'normal', 'hard'];

    /**
     * @var array{target:int, mix:array<string,int>, difficulties:array<string,int>, attackable:bool, churn:bool, disclosure:bool,
     *     batch:int, max_actions:int, drift_hours:int, length_percent:int, session_drift:int, day_off_percent:int, extra_percent:int}
     */
    public const DEFAULTS = [
        'target' => 0,
        'mix' => ['builder' => 3, 'raider' => 2, 'trader' => 2, 'turtle' => 2],
        'difficulties' => ['easy' => 2, 'normal' => 3, 'hard' => 1],
        'attackable' => true,
        'churn' => false,
        'disclosure' => true,
        'batch' => 5,
        'max_actions' => 40,
        'drift_hours' => 2,
        'length_percent' => 40,
        'session_drift' => 2,
        'day_off_percent' => 14,
        'extra_percent' => 20,
    ];

    /** The daily-rhythm settings and their ranges: name => [min, max]. */
    public const RHYTHM = ['drift_hours' => [0, 6], 'length_percent' => [0, 80], 'session_drift' => [0, 4], 'day_off_percent' => [0, 50],
        'extra_percent' => [0, 100]];

    /** The setting row that remembers when the timed task last topped the round up. */
    private const TOPPED_UP = self::NAME . '_topup';

    /** @var ?array<string,mixed> */
    private ?array $cache = null;

    /** @param array<string,mixed> $config the server settings, whose `computer` section holds the defaults */
    public function __construct(private Database $db, private Clock $clock, private array $config = []) {}

    /**
     * Every setting, with what the admin stored over the defaults.
     * @return array{target:int, mix:array<string,int>, difficulties:array<string,int>, attackable:bool, churn:bool, disclosure:bool,
     *     batch:int, max_actions:int, drift_hours:int, length_percent:int, session_drift:int, day_off_percent:int, extra_percent:int}
     */
    public function get(): array
    {
        if ($this->cache === null) {
            $base = self::clean(is_array($this->config['computer'] ?? null) ? $this->config['computer'] : [], self::DEFAULTS);
            try {
                $value = $this->db->fetchValue('SELECT value FROM settings WHERE name = :n', ['n' => self::NAME]);
            } catch (\PDOException) {
                $value = null;
            }
            $stored = $value === null ? null : json_decode((string)$value, true);
            $this->cache = self::clean(is_array($stored) ? $stored : [], $base);
        }
        /** @var array{target:int, mix:array<string,int>, difficulties:array<string,int>, attackable:bool, churn:bool, disclosure:bool, batch:int, max_actions:int, drift_hours:int, length_percent:int, session_drift:int, day_off_percent:int, extra_percent:int} $out */
        $out = $this->cache;
        return $out;
    }

    /**
     * Check a form and store it; nothing is stored unless every value is good. A bool missing from the form is off, a
     * missing weight is 0.
     * @param array<string,mixed> $input
     * @return array<string,string> problems by field (none when saved)
     */
    public function save(array $input): array
    {
        $problems = [];
        $values = [];
        $take = static function (string $name, string $type, int $min, int $max, mixed $raw) use (&$values, &$problems): void {
            [$values[$name], $problem] = Field::parse($type, $min, $max, $raw);
            if ($problem !== null) {
                $problems[$name] = $problem;
            }
        };
        $take('target', 'int', 0, 500, $input['target'] ?? null);
        $take('batch', 'int', 1, 50, $input['batch'] ?? null);
        $take('max_actions', 'int', 5, 200, $input['max_actions'] ?? null);
        $now = $this->get();
        foreach (self::RHYTHM as $name => [$min, $max]) {
            // a form without the field (an older caller) leaves the stored value as it is
            $take($name, 'int', $min, $max, $input[$name] ?? (string)$now[$name]);
        }
        foreach (['attackable', 'churn', 'disclosure'] as $flag) {
            $take($flag, 'bool', 0, 1, $input[$flag] ?? null);
        }
        foreach (['mix' => self::PERSONALITIES, 'difficulties' => self::DIFFICULTIES] as $name => $keys) {
            $weights = [];
            $bad = false;
            foreach ($keys as $key) {
                $raw = $input[$name . '_' . $key] ?? '';
                [$weights[$key], $problem] = Field::parse('int', 0, 100, $raw === '' ? '0' : $raw);
                if ($problem !== null) {
                    $problems[$name . '_' . $key] = $problem;
                    $bad = true;
                }
            }
            $values[$name] = $weights;
            if (!$bad && array_sum($weights) < 1) {
                $problems[$name] = 'needs at least one choice with a weight above 0';
            }
        }
        if ($problems !== []) {
            return $problems;
        }
        $this->store($values);
        return [];
    }

    /** Set only the target count (the admin removed an engine-added player, so the count falls with it). */
    public function setTarget(int $target): void
    {
        $this->store(['target' => max(0, min(500, $target))] + $this->get());
    }

    /** Forget the choices, so the config's defaults apply again. */
    public function clear(): void
    {
        $this->db->execute('DELETE FROM settings WHERE name = :n', ['n' => self::NAME]);
        $this->cache = null;
    }

    /** The round the engine last filled the target for (so a game that does not churn fills once a round), or null. */
    public function filledRound(): ?int
    {
        $v = $this->db->fetchValue('SELECT value FROM settings WHERE name = :n', ['n' => self::NAME . '_fill']);
        return $v === null ? null : (int)json_decode((string)$v, true);
    }

    /** Note that the target is filled for the round (null: fill it again at the next run). */
    public function markFilled(?int $roundId): void
    {
        if ($roundId === null) {
            $this->db->execute('DELETE FROM settings WHERE name = :n', ['n' => self::NAME . '_fill']);
            return;
        }
        $this->db->execute('INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t) ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
            ['n' => self::NAME . '_fill', 'v' => json_encode($roundId), 't' => $this->clock->now(), 'v2' => json_encode($roundId),
                't2' => $this->clock->now()]);
    }

    /** Whether the timed task may top the round up now: it does so about every ten minutes, though the task itself runs every minute. */
    public function topUpDue(): bool
    {
        $v = $this->db->fetchValue('SELECT value FROM settings WHERE name = :n', ['n' => self::TOPPED_UP]);
        return $v === null || (int)json_decode((string)$v, true) + 540 <= $this->clock->now();
    }

    /** Note that the round was just topped up. */
    public function markToppedUp(): void
    {
        $now = $this->clock->now();
        $this->db->execute('INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t) ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
            ['n' => self::TOPPED_UP, 'v' => json_encode($now), 't' => $now, 'v2' => json_encode($now), 't2' => $now]);
    }

    /** @param array<string,mixed> $values */
    private function store(array $values): void
    {
        $json = json_encode(self::clean($values, self::DEFAULTS), JSON_THROW_ON_ERROR);
        $this->db->execute(
            'INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t) ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
            ['n' => self::NAME, 'v' => $json, 't' => $this->clock->now(), 'v2' => $json, 't2' => $this->clock->now()]
        );
        // a changed target (or mix) is filled again at the next run, in a game that does not churn
        $this->markFilled(null);
        $this->cache = null;
    }

    /**
     * $values as far as they are good, over $base.
     * @param array<string,mixed> $values @param array<string,mixed> $base
     * @return array<string,mixed>
     */
    private static function clean(array $values, array $base): array
    {
        $out = $base;
        foreach (['target' => [0, 500], 'batch' => [1, 50], 'max_actions' => [5, 200]] + self::RHYTHM as $key => [$min, $max]) {
            if (is_int($values[$key] ?? null) && $values[$key] >= $min && $values[$key] <= $max) {
                $out[$key] = $values[$key];
            }
        }
        foreach (['attackable', 'churn', 'disclosure'] as $key) {
            if (is_bool($values[$key] ?? null)) {
                $out[$key] = $values[$key];
            }
        }
        foreach (['mix' => self::PERSONALITIES, 'difficulties' => self::DIFFICULTIES] as $name => $keys) {
            if (!is_array($values[$name] ?? null)) {
                continue;
            }
            $weights = [];
            foreach ($keys as $key) {
                $w = $values[$name][$key] ?? 0;
                $weights[$key] = is_int($w) && $w >= 0 && $w <= 100 ? $w : 0;
            }
            if (array_sum($weights) > 0) {
                $out[$name] = $weights;
            }
        }
        return $out;
    }
}
