<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What the module host keeps for a module between a player's moves (table module_state): named values per module,
 * owner (the family's key for a player's character, such as `empire:12`) and round, read and written only through
 * Play::state() and Play::keep(). Names that start with an underscore are the engine's own: the daily count lives here
 * as `_daily`, out of the module's sight. Call it inside the move's transaction, with the owner's row locked.
 */
final class ModuleState
{
    /** A name a module may keep a value under. */
    public const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /** The engine's own counter of moves in a UTC day. */
    private const DAILY = '_daily';

    /** The largest value a module may keep under one name, as JSON (the column is TEXT). */
    public const MAX_VALUE = 60000;

    public function __construct(private Database $db, private Clock $clock) {}

    /**
     * Everything the module kept for the owner in the round.
     * @return array<string,mixed>
     */
    public function all(string $module, string $ownerKey, int $roundId): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT name, value FROM module_state WHERE module = :m AND owner_key = :o AND round_id = :r ORDER BY name',
            ['m' => $module, 'o' => $ownerKey, 'r' => $roundId]
        ) as $row) {
            if (!str_starts_with((string)$row['name'], '_')) {
                $out[(string)$row['name']] = json_decode((string)$row['value'], true);
            }
        }
        return $out;
    }

    /**
     * Store values; a null forgets that name, and names not given stay.
     * @param array<string,mixed> $values
     * @throws \InvalidArgumentException for a bad name; ModuleError for a value too large or not plain data
     */
    public function keep(string $module, string $ownerKey, int $roundId, array $values): void
    {
        $json = [];
        foreach ($values as $name => $value) {
            if (preg_match(self::NAME_PATTERN, (string)$name) !== 1) {
                throw new \InvalidArgumentException("A state name is lower-case letters, digits and _, starting with a letter: '$name'");
            }
            if ($value === null) {
                $json[(string)$name] = null;
                continue;
            }
            try {
                $encoded = json_encode($value, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new ModuleError("The state '$name' is not plain data that can be stored.");
            }
            if (strlen($encoded) > self::MAX_VALUE) {
                throw new ModuleError("The state '$name' is larger than " . self::MAX_VALUE . ' bytes.');
            }
            $json[(string)$name] = $encoded;
        }
        foreach ($json as $name => $encoded) {
            $this->write($module, $ownerKey, $roundId, $name, $encoded);
        }
    }

    /** The moves the owner has made with the module today (a UTC day). */
    public function movesToday(string $module, string $ownerKey, int $roundId): int
    {
        $row = $this->db->fetchValue(
            'SELECT value FROM module_state WHERE module = :m AND owner_key = :o AND round_id = :r AND name = :n',
            ['m' => $module, 'o' => $ownerKey, 'r' => $roundId, 'n' => self::DAILY]
        );
        $daily = $row === null ? null : json_decode((string)$row, true);
        return is_array($daily) && ($daily['day'] ?? null) === $this->day() ? (int)($daily['moves'] ?? 0) : 0;
    }

    /** Count one more move today. */
    public function countMove(string $module, string $ownerKey, int $roundId): void
    {
        $this->write($module, $ownerKey, $roundId, self::DAILY,
            (string)json_encode(['day' => $this->day(), 'moves' => $this->movesToday($module, $ownerKey, $roundId) + 1]));
    }

    /** A round's state goes with the round. */
    public static function purgeRound(Database $db, int $roundId): void
    {
        $db->execute('DELETE FROM module_state WHERE round_id = :r', ['r' => $roundId]);
    }

    /** A module's state goes when the module is removed and the admin chooses to drop its data. */
    public static function purgeModule(Database $db, string $module): void
    {
        $db->execute('DELETE FROM module_state WHERE module = :m', ['m' => $module]);
    }

    private function day(): int
    {
        return intdiv($this->clock->now(), 86400);
    }

    private function write(string $module, string $ownerKey, int $roundId, string $name, ?string $encoded): void
    {
        $key = ['m' => $module, 'o' => $ownerKey, 'r' => $roundId, 'n' => $name];
        if ($encoded === null) {
            $this->db->execute('DELETE FROM module_state WHERE module = :m AND owner_key = :o AND round_id = :r AND name = :n', $key);
            return;
        }
        $this->db->execute(
            'INSERT INTO module_state (module, owner_key, round_id, name, value, updated_at) VALUES (:m, :o, :r, :n, :v, :t)
             ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
            $key + ['v' => $encoded, 't' => $this->clock->now(), 'v2' => $encoded, 't2' => $this->clock->now()]
        );
    }
}
