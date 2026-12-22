<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The admin's choices for the game list (docs/GAME_LIST.md): whether the game is listed (off until the admin turns it
 * on), the description players read there, whether the player count and the active player count are public (each on its own),
 * and the list's address. They are one server setting, `game_list` in the `settings` table (JSON
 * `{"enabled":..,"description":..,"show_players":..,"show_active_players":..,"address":..}`), with no migration: a setting stored
 * before the two counts had a switch each has no `show_active_players`, and then `show_players` decides both. Settings::reset() and the ruleset switch leave it alone: it is the admin's own opt-in, not a config key.
 */
final class GameListSettings
{
    public const NAME = 'game_list';

    public const DEFAULT_ADDRESS = 'https://games.dragonsys.org';

    public const DESCRIPTION_MAX = 500;

    private const ADDRESS_MAX = 255;

    public function __construct(private Database $db, private Clock $clock) {}

    /**
     * The stored choices, or the defaults (not listed, no description, both counts shown, the default list) when there
     * are none or the table is not there yet. A setting stored with only `show_players` (from before each count had its own
     * switch) turns both counts on or off with it.
     * @return array{enabled:bool, description:string, show_players:bool, show_active_players:bool, address:string}
     */
    public function get(): array
    {
        $data = $this->stored()[0];
        $address = is_string($data['address'] ?? null) ? $data['address'] : '';
        return [
            'enabled' => ($data['enabled'] ?? false) === true,
            'description' => is_string($data['description'] ?? null) ? $data['description'] : '',
            'show_players' => ($data['show_players'] ?? true) !== false,
            'show_active_players' => ($data['show_active_players'] ?? $data['show_players'] ?? true) !== false,
            'address' => self::addressProblem($address, true) === null ? self::normalizeAddress($address) : self::DEFAULT_ADDRESS,
        ];
    }

    /** When the choices were last saved (Unix time), or null when they never were. */
    public function updatedAt(): ?int
    {
        return $this->stored()[1];
    }

    /**
     * Whether the game is listed: the admin turned the listing on and there is a description to show. The listing file
     * answers 404 and the footer has no link otherwise.
     * @param ?array{enabled:bool, description:string, show_players:bool, show_active_players:bool, address:string} $values the choices, or null to read them
     */
    public function listed(?array $values = null): bool
    {
        $values ??= $this->get();
        return $values['enabled'] && $values['description'] !== '';
    }

    /** The footer's "Find other games" link: the list's view for RealmForge, or null while the game is not listed. */
    public function footerUrl(): ?string
    {
        $values = $this->get();
        return $this->listed($values) ? $values['address'] . '/' . GameListing::ENGINE_KEY : null;
    }

    /**
     * Store the choices from a form (a box left unticked is off; an empty address is the default list). Nothing is stored unless
     * every value is good.
     * @param array<string,mixed> $input
     * @return array<string,string> the problems, by field (`description`, `address`); none when saved
     */
    public function save(array $input): array
    {
        $enabled = (bool)Field::parse('bool', 0, 1, $input['enabled'] ?? null)[0];
        $showPlayers = (bool)Field::parse('bool', 0, 1, $input['show_players'] ?? null)[0];
        $showActive = (bool)Field::parse('bool', 0, 1, $input['show_active_players'] ?? null)[0];
        $description = self::cleanText($input['description'] ?? null);
        $address = trim(is_scalar($input['address'] ?? null) ? (string)$input['address'] : '');
        $address = $address === '' ? self::DEFAULT_ADDRESS : $address;

        $problems = [];
        if (!mb_check_encoding($description, 'UTF-8') || preg_match('/[^\P{Cc}\n]/u', $description) === 1) {
            $problems['description'] = 'must be plain text: no control characters';
        } elseif (mb_strlen($description) > self::DESCRIPTION_MAX) {
            $problems['description'] = 'must be at most ' . self::DESCRIPTION_MAX . ' characters';
        } elseif ($enabled && $description === '') {
            $problems['description'] = 'is needed while the game is listed (1 to ' . self::DESCRIPTION_MAX . ' characters)';
        }
        $problem = self::addressProblem($address, true);
        if ($problem !== null) {
            $problems['address'] = $problem;
        }
        if ($problems !== []) {
            return $problems;
        }
        $json = json_encode(['enabled' => $enabled, 'description' => $description, 'show_players' => $showPlayers,
            'show_active_players' => $showActive, 'address' => self::normalizeAddress($address)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->db->transaction(function (Database $db) use ($json): void {
            $db->execute(
                'INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t) ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
                ['n' => self::NAME, 'v' => $json, 't' => $this->clock->now(), 'v2' => $json, 't2' => $this->clock->now()]
            );
        });
        return [];
    }

    /**
     * Why $address cannot be an address, or null when it can: an https:// address with a host (and maybe a port), no sign-in
     * details, no path beyond a closing slash, no query and no fragment. With $allowLocalHttp (the list's address) a plain
     * http:// address is good too when its host is this computer (see isLocalHost()), so a test list can run beside the game.
     */
    public static function addressProblem(string $address, bool $allowLocalHttp = false): ?string
    {
        $wrong = 'must be an https:// address with no path, such as ' . self::DEFAULT_ADDRESS;
        if (strlen($address) > self::ADDRESS_MAX || preg_match('/[\s<>"\'\\\\?#]/', $address) === 1) {
            return $wrong;
        }
        $https = str_starts_with($address, 'https://');
        $url = $https || ($allowLocalHttp && str_starts_with($address, 'http://')) ? parse_url($address) : false;
        if (!is_array($url) || ($url['host'] ?? '') === '' || isset($url['user']) || isset($url['pass'])
            || !in_array($url['path'] ?? '', ['', '/'], true) || filter_var($address, FILTER_VALIDATE_URL) === false
            || (!$https && !self::isLocalHost($url['host']))) {
            return $wrong;
        }
        return null;
    }

    /** Whether $host is this computer: `localhost`, a name ending in `.localhost` or `.test`, or an IPv4 address in 127.0.0.0/8. */
    public static function isLocalHost(string $host): bool
    {
        $host = strtolower($host);
        return $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.test')
            || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.'));
    }

    /** A good address without its closing slash. */
    public static function normalizeAddress(string $address): string
    {
        return rtrim($address, '/');
    }

    /** Text from a form with its line breaks as `\n` and no space around it. */
    private static function cleanText(mixed $raw): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", is_scalar($raw) ? (string)$raw : ''));
    }

    /** @return array{0:array<string,mixed>, 1:?int} the stored choices and when they were saved */
    private function stored(): array
    {
        try {
            $row = $this->db->fetchOne('SELECT value, updated_at FROM settings WHERE name = :n', ['n' => self::NAME]);
        } catch (\PDOException) {
            return [[], null];
        }
        $data = $row === null ? null : json_decode((string)$row['value'], true);
        return is_array($data) ? [$data, (int)$row['updated_at']] : [[], null];
    }
}
