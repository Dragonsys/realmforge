<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The admin's choices for the language-model driver of computer players (docs/CORE_SPEC.md#the-language-model-driver): the
 * master switch, the endpoint, the default model, the budgets and the price estimate, and the API key. Three rows of the
 * `settings` table:
 *
 * - `computer_llm` (JSON): everything but the key, over the defaults of config `computer_llm`. Money is in US dollars here and
 *   in millionths of a dollar ("micro") wherever it is added up.
 * - `computer_llm_key`: the key the admin typed. It is write-only: nothing returns it, only its last four characters are ever
 *   shown, and it is never written to a log, the admin log, an exception or a call's row. It is not encrypted, so it is in
 *   backups of the database; the admin page says so. Without it the key may come from `computer_llm_key` in config/local.php;
 *   the admin's value wins.
 * - `computer_llm_beat`: when the worker last ran (its heartbeat).
 *
 * Settings::reset() leaves all of them alone (every name that starts with `computer`).
 */
final class ComputerLlmSettings
{
    public const NAME = 'computer_llm';
    public const KEY_NAME = 'computer_llm_key';
    public const BEAT_NAME = 'computer_llm_beat';

    /** A worker whose heartbeat is older than this many seconds is taken to be gone, and its players play with the built-in strategy. */
    public const BEAT_STALE = 900;

    /**
     * max_tokens: the most tokens one answer may use, a reasoning model's thinking included (too small, and such a model is cut off
     * before it answers). Dollars: wake_cost the most one session of one player may spend; player_day and global_day the daily caps. price_in and
     * price_out: dollars per million tokens, used to estimate a cost when the provider reports none (conservative).
     * @var array{enabled:bool, base_url:string, model:string, chat:bool, steps:int, max_tokens:int, wake_cost:float, player_day:float, global_day:float, price_in:float, price_out:float}
     */
    public const DEFAULTS = [
        'enabled' => false,
        'base_url' => 'https://openrouter.ai/api/v1',
        'model' => '',
        'chat' => true,
        'steps' => 8,
        'max_tokens' => 3000,
        'wake_cost' => 0.25,
        'player_day' => 1.0,
        'global_day' => 10.0,
        'price_in' => 3.0,
        'price_out' => 15.0,
    ];

    /** @var array{0:int,1:int} the range of `max_tokens` */
    private const TOKENS = [300, 32000];

    /** @var array<string,array{0:float,1:float}> the range of each money setting, in dollars */
    private const MONEY = ['wake_cost' => [0.001, 100.0], 'player_day' => [0.001, 1000.0], 'global_day' => [0.001, 10000.0],
        'price_in' => [0.0, 1000.0], 'price_out' => [0.0, 1000.0]];

    /** @var ?array<string,mixed> */
    private ?array $cache = null;

    /** @param array<string,mixed> $config the server settings: the `computer_llm` defaults and `computer_llm_key` from config/local.php */
    public function __construct(private Database $db, private Clock $clock, private array $config = []) {}

    /**
     * Every setting, with what the admin stored over the defaults.
     * @return array{enabled:bool, base_url:string, model:string, chat:bool, steps:int, max_tokens:int, wake_cost:float, player_day:float, global_day:float, price_in:float, price_out:float}
     */
    public function get(): array
    {
        if ($this->cache === null) {
            $base = self::clean(is_array($this->config[self::NAME] ?? null) ? $this->config[self::NAME] : [], self::DEFAULTS);
            $stored = $this->read(self::NAME);
            $this->cache = self::clean(is_array($stored) ? $stored : [], $base);
        }
        /** @var array{enabled:bool, base_url:string, model:string, chat:bool, steps:int, max_tokens:int, wake_cost:float, player_day:float, global_day:float, price_in:float, price_out:float} $out */
        $out = $this->cache;
        return $out;
    }

    /** Dollars as millionths of a dollar. */
    public static function micro(float $dollars): int
    {
        return (int)round($dollars * 1_000_000);
    }

    /**
     * Check a form and store it; nothing is stored unless every value is good. A bool missing from the form is off.
     * @param array<string,mixed> $input
     * @return array<string,string> problems by field (none when saved)
     */
    public function save(array $input): array
    {
        $problems = [];
        $values = [];
        foreach (['enabled', 'chat'] as $flag) {
            $values[$flag] = Field::parse('bool', 0, 1, $input[$flag] ?? null)[0];
        }
        [$values['model'], $problem] = Field::parse('string', 0, 96, $input['model'] ?? '');
        if ($problem !== null) {
            $problems['model'] = $problem;
        } elseif ($values['model'] !== '' && preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,95}$#', (string)$values['model']) !== 1) {
            $problems['model'] = 'may hold letters, digits and . _ : / @ + - only';
        }
        $url = trim(is_string($input['base_url'] ?? null) ? $input['base_url'] : '');
        if (!self::goodUrl($url)) {
            $problems['base_url'] = 'must be an https:// address (http:// only for localhost)';
        }
        $values['base_url'] = rtrim($url, '/');
        [$values['steps'], $problem] = Field::parse('int', 1, 30, $input['steps'] ?? null);
        if ($problem !== null) {
            $problems['steps'] = $problem;
        }
        // a form without the field keeps the value it has
        [$values['max_tokens'], $problem] = Field::parse('int', self::TOKENS[0], self::TOKENS[1], $input['max_tokens'] ?? $this->get()['max_tokens']);
        if ($problem !== null) {
            $problems['max_tokens'] = $problem;
        }
        foreach (self::MONEY as $name => [$min, $max]) {
            $raw = trim(is_scalar($input[$name] ?? null) ? (string)$input[$name] : '');
            if (preg_match('/^\d{1,5}(\.\d{1,6})?$/', $raw) !== 1 || (float)$raw < $min || (float)$raw > $max) {
                $problems[$name] = "must be an amount in dollars from $min to $max";
                continue;
            }
            $values[$name] = (float)$raw;
        }
        if ($problems !== []) {
            return $problems;
        }
        $json = json_encode(self::clean($values, self::DEFAULTS), JSON_THROW_ON_ERROR);
        $this->write(self::NAME, $json);
        $this->cache = null;
        return [];
    }

    /** An address the worker may post to: https, or http to this machine. */
    public static function goodUrl(string $url): bool
    {
        if (strlen($url) > 200 || preg_match('#^(https?)://([A-Za-z0-9.-]+|\[::1\])(:\d{1,5})?(/[A-Za-z0-9._~/%-]*)?$#', $url, $m) !== 1) {
            return false;
        }
        return $m[1] === 'https' || in_array($m[2], ['localhost', '127.0.0.1', '[::1]'], true);
    }

    // ------------------------------------------------------------------ the key

    /** Whether the character set and length of $key could be an API key. */
    public static function goodKey(string $key): bool
    {
        return preg_match('/^[\x21-\x7E]{8,300}$/', $key) === 1;
    }

    /** The key the worker uses: the one the admin typed, else config/local.php's, else null. */
    public function key(): ?string
    {
        $typed = $this->read(self::KEY_NAME);
        if (is_string($typed) && self::goodKey($typed)) {
            return $typed;
        }
        $file = $this->config[self::KEY_NAME] ?? null;
        return is_string($file) && self::goodKey(trim($file)) ? trim($file) : null;
    }

    /**
     * Whether there is a key, where it came from and its last four characters, which is all the admin page ever shows.
     * @return array{set:bool, source:string, tail:string}
     */
    public function keyState(): array
    {
        $typed = $this->read(self::KEY_NAME);
        $source = is_string($typed) && self::goodKey($typed) ? 'admin' : (is_string($this->config[self::KEY_NAME] ?? null)
            && self::goodKey(trim($this->config[self::KEY_NAME])) ? 'file' : '');
        $key = $this->key();
        // a short key shows nothing of itself
        return ['set' => $key !== null, 'source' => $source, 'tail' => $key !== null && strlen($key) >= 16 ? substr($key, -4) : ''];
    }

    /** Store the key (the caller checked it with goodKey()). */
    public function setKey(string $key): void
    {
        $this->write(self::KEY_NAME, json_encode($key, JSON_THROW_ON_ERROR));
    }

    /** Forget the typed key; a key in config/local.php, if any, applies again. */
    public function clearKey(): void
    {
        $this->db->execute('DELETE FROM settings WHERE name = :n', ['n' => self::KEY_NAME]);
    }

    // ------------------------------------------------------------------ the worker's heartbeat

    public function beat(): void
    {
        $this->write(self::BEAT_NAME, json_encode($this->clock->now(), JSON_THROW_ON_ERROR));
    }

    /** When the worker last ran, or null. */
    public function lastBeat(): ?int
    {
        $v = $this->read(self::BEAT_NAME);
        return is_int($v) ? $v : null;
    }

    /** Whether the worker has run lately. */
    public function workerHealthy(): bool
    {
        $beat = $this->lastBeat();
        return $beat !== null && $this->clock->now() - $beat <= self::BEAT_STALE;
    }

    // ------------------------------------------------------------------ storage

    private function read(string $name): mixed
    {
        try {
            $value = $this->db->fetchValue('SELECT value FROM settings WHERE name = :n', ['n' => $name]);
        } catch (\PDOException) {
            return null;
        }
        return $value === null ? null : json_decode((string)$value, true);
    }

    private function write(string $name, string $json): void
    {
        $this->db->execute(
            'INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t) ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
            ['n' => $name, 'v' => $json, 't' => $this->clock->now(), 'v2' => $json, 't2' => $this->clock->now()]
        );
    }

    /**
     * $values as far as they are good, over $base.
     * @param array<string,mixed> $values @param array<string,mixed> $base
     * @return array<string,mixed>
     */
    private static function clean(array $values, array $base): array
    {
        $out = $base;
        foreach (['enabled', 'chat'] as $key) {
            if (is_bool($values[$key] ?? null)) {
                $out[$key] = $values[$key];
            }
        }
        if (is_string($values['model'] ?? null) && ($values['model'] === '' || preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,95}$#', $values['model']) === 1)) {
            $out['model'] = $values['model'];
        }
        if (is_string($values['base_url'] ?? null) && self::goodUrl($values['base_url'])) {
            $out['base_url'] = rtrim($values['base_url'], '/');
        }
        if (is_int($values['steps'] ?? null) && $values['steps'] >= 1 && $values['steps'] <= 30) {
            $out['steps'] = $values['steps'];
        }
        if (is_int($values['max_tokens'] ?? null) && $values['max_tokens'] >= self::TOKENS[0] && $values['max_tokens'] <= self::TOKENS[1]) {
            $out['max_tokens'] = $values['max_tokens'];
        }
        foreach (self::MONEY as $key => [$min, $max]) {
            $v = $values[$key] ?? null;
            if ((is_int($v) || is_float($v)) && $v >= $min && $v <= $max) {
                $out[$key] = (float)$v;
            }
        }
        return $out;
    }
}
