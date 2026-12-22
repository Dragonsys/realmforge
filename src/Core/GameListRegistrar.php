<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Version;

/**
 * The game tells the game list about itself (docs/GAME_LIST.md, "Registering"): one small form post with the game's own
 * address, to `<list>/register` when the admin turns the listing on or saves it while on, and to `<list>/unregister` when the
 * admin turns it off, and again, as an update, whenever something the listing says has changed while the game is listed (changed()).
 * The list answers from what it reads at the game's own listing, so the game sends no key and no data
 * about itself beyond its address. The last result is kept (a separate `game_list_result` row in `settings`, which the
 * Settings reset keeps) for the admin's Game list page. Nothing here throws and nothing blocks a save: a list that is down,
 * slow or unhappy only leaves a result to read, and the admin can register again.
 */
final class GameListRegistrar
{
    /** The `settings` row that holds the last result (JSON). */
    public const NAME = 'game_list_result';

    /** Seconds the list may take to answer. */
    public const TIMEOUT = 10;

    /** Seconds the list may take to answer an update the game sends by itself after a change (an admin or the scheduler is waiting on it). */
    public const CHANGE_TIMEOUT = 5;

    /** The key under which the updates after a change are queued (Database::afterCommit()), so many changes send one. */
    private const CHANGED_KEY = 'game-list';

    /** The longest reason from the list that is kept. */
    private const ERROR_MAX = 300;

    /** What the list may say about each request (`status` of an `ok` answer). */
    private const STATUSES = ['register' => ['added', 'updated'], 'unregister' => ['removed', 'still-listed', 'not-listed']];

    /** @param string $appUrl the `app.url` setting: the game's address, which is what is registered */
    public function __construct(
        private Database $db,
        private Clock $clock,
        private ListTransport $transport,
        private GameListSettings $settings,
        private string $appUrl,
    ) {}

    /**
     * The registrar of a server: it reads the game's address from `app.url` in $config and sends with $transport, the best the
     * server has when none is given (tests give a fake one).
     * @param array<string,mixed> $config
     */
    public static function forServer(Database $db, Clock $clock, array $config, ?ListTransport $transport = null): self
    {
        return new self($db, $clock, $transport ?? self::defaultTransport(), new GameListSettings($db, $clock),
            (string)($config['app']['url'] ?? ''));
    }

    /** Have the game tell this registrar whenever a round starts, ends or is renamed (RoundService::onChange()). */
    public function watch(FamilyGame $game): void
    {
        $game->rounds()->onChange($this->changed(...));
    }

    /** The best transport this server has: curl when the extension is loaded, otherwise PHP's http stream wrapper. */
    public static function defaultTransport(): ListTransport
    {
        return extension_loaded('curl') ? new CurlListTransport() : new StreamListTransport();
    }

    /** The address the game registers: `app.url` when it is a good address, otherwise null (the request's host is not guessed). */
    public function gameUrl(): ?string
    {
        $url = trim($this->appUrl);
        return $url !== '' && GameListSettings::addressProblem($url) === null ? GameListSettings::normalizeAddress($url) : null;
    }

    /** Why the game cannot register now, or null when it can. */
    public function skipReason(): ?string
    {
        if ($this->gameUrl() !== null) {
            return null;
        }
        return trim($this->appUrl) === ''
            ? 'The game cannot register itself until app.url is set to the address players use, for example https://rf.example.org (in config/local.php).'
            : 'The game cannot register itself because app.url is not an https:// address with no path.';
    }

    /**
     * What to do after the admin's settings were saved (and the save committed): register when the game is listed now (it was just
     * turned on, or it is on and was saved again), unregister when it was listed and is not any more, nothing otherwise.
     * @param array{enabled:bool, description:string, show_players:bool, show_active_players:bool, address:string} $before the choices before the save
     * @param array{enabled:bool, description:string, show_players:bool, show_active_players:bool, address:string} $after the choices now
     * @return ?array<string,mixed> the stored result (see last()), or null when nothing was sent
     */
    public function afterSave(array $before, array $after): ?array
    {
        if ($this->settings->listed($after)) {
            return $this->register($after['address']);
        }
        return $this->settings->listed($before) ? $this->unregister($before['address']) : null;
    }

    /**
     * Something the listing says has changed (a round started, ended or was renamed, the ruleset was switched): update the list
     * straight away, with the same registration the admin's save sends, so it reads the listing again. It waits for the change to
     * commit (Database::afterCommit(): never inside the change's transaction, and a change that rolls back sends nothing), several
     * changes before then send once, and it sends nothing while the game is not listed or does not know its own address. The
     * result is kept like any other; nothing here throws, so a list that is down or slow never undoes or fails the change.
     */
    public function changed(): void
    {
        $this->db->afterCommit(function (): void {
            $values = $this->settings->get();
            if ($this->settings->listed($values) && $this->gameUrl() !== null) {
                $this->run('register', $values['address'], self::CHANGE_TIMEOUT);
            }
        }, self::CHANGED_KEY);
    }

    /** @return array<string,mixed> the stored result */
    public function register(string $listAddress): array
    {
        return $this->run('register', $listAddress);
    }

    /** @return array<string,mixed> the stored result */
    public function unregister(string $listAddress): array
    {
        return $this->run('unregister', $listAddress);
    }

    /**
     * The last result, or null when the game never registered or the stored value is not whole:
     * `action` (register or unregister), `at` (Unix time), `list` (the list's address), `ok`, `kind` (`answered`: the list said ok;
     * `refused`: the list said no; `unreachable`: no usable answer; `skipped`: nothing was sent), `status` (the list's
     * `added`, `updated`, `removed`, `still-listed` or `not-listed`, else null), `name` (the name the list gave, else null) and
     * `error` (the reason, else null).
     * @return ?array{action:string, at:int, list:string, ok:bool, kind:string, status:?string, name:?string, error:?string}
     */
    public function last(): ?array
    {
        try {
            $value = $this->db->fetchValue('SELECT value FROM settings WHERE name = :n', ['n' => self::NAME]);
        } catch (\PDOException) {
            return null;
        }
        $d = is_string($value) ? json_decode($value, true) : null;
        if (!is_array($d) || !in_array($d['action'] ?? null, ['register', 'unregister'], true) || !is_int($d['at'] ?? null)
            || !is_string($d['list'] ?? null) || !is_bool($d['ok'] ?? null)
            || !in_array($d['kind'] ?? null, ['answered', 'refused', 'unreachable', 'skipped'], true)) {
            return null;
        }
        return ['action' => $d['action'], 'at' => $d['at'], 'list' => $d['list'], 'ok' => $d['ok'], 'kind' => $d['kind'],
            'status' => is_string($d['status'] ?? null) ? $d['status'] : null, 'name' => is_string($d['name'] ?? null) ? $d['name'] : null,
            'error' => is_string($d['error'] ?? null) ? $d['error'] : null];
    }

    /**
     * The result as one plain sentence for the admin, with its full stop (the page escapes it).
     * @param array{action:string, at:int, list:string, ok:bool, kind:string, status:?string, name:?string, error:?string} $r
     */
    public static function describe(array $r): string
    {
        $host = (string)parse_url($r['list'], PHP_URL_HOST);
        $port = parse_url($r['list'], PHP_URL_PORT);
        $host .= is_int($port) ? ':' . $port : '';
        $when = gmdate('Y-m-d H:i', $r['at']) . ' UTC';
        $reason = (string)$r['error'];
        $text = match (true) {
            $r['kind'] === 'skipped' => rtrim($reason, '.'),
            $r['kind'] === 'refused' => 'The list refused it: ' . $reason . ' (' . $when . ')',
            $r['kind'] === 'unreachable' => 'Could not reach the list: ' . $reason . ' (' . $when . ')',
            $r['status'] === 'added' => 'Listed on ' . $host . ' (added ' . $when . ')',
            $r['status'] === 'updated' => 'Listed on ' . $host . ' (updated ' . $when . ')',
            $r['status'] === 'removed' => 'Removed from ' . $host . ' (' . $when . ')',
            $r['status'] === 'still-listed' => $host . ' still lists the game, because its listing still answers (' . $when . ')',
            default => 'The game was not on ' . $host . ' (' . $when . ')',
        };
        return $text . '.';
    }

    /** @return array<string,mixed> */
    private function run(string $action, string $listAddress, int $timeout = self::TIMEOUT): array
    {
        $result = $this->send($action, $listAddress, $timeout);
        try {
            $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $now = $this->clock->now();
            $this->db->execute(
                'INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, :t) ON DUPLICATE KEY UPDATE value = :v2, updated_at = :t2',
                ['n' => self::NAME, 'v' => $json, 't' => $now, 'v2' => $json, 't2' => $now]
            );
        } catch (\PDOException | \JsonException) {
            // the result is only a note for the admin; a save never fails over it
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private function send(string $action, string $listAddress, int $timeout): array
    {
        $result = ['action' => $action, 'at' => $this->clock->now(), 'list' => $listAddress, 'ok' => false, 'kind' => 'skipped',
            'status' => null, 'name' => null, 'error' => null];
        $game = $this->gameUrl();
        if ($game === null) {
            return array_replace($result, ['error' => $this->skipReason()]);
        }
        if (GameListSettings::addressProblem($listAddress, true) !== null) {
            return array_replace($result, ['error' => 'Nothing was sent: the list\'s address must be an https:// address (http:// only for a list on this computer).']);
        }
        $headers = [
            'User-Agent: RealmForge/' . Version::VERSION . ' (+' . $game . ')',
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ];
        try {
            $reply = $this->transport->post(GameListSettings::normalizeAddress($listAddress) . '/' . $action,
                http_build_query(['url' => $game]), $headers, $timeout);
        } catch (\Throwable $e) {
            $reply = new ListReply(0, '', $e->getMessage());
        }
        return array_replace($result, $this->interpret($action, $reply));
    }

    /**
     * What a reply means: the fields of the result it decides (`ok`, `kind`, `status`, `name`, `error`).
     * @return array<string,mixed>
     */
    private function interpret(string $action, ListReply $reply): array
    {
        if ($reply->error !== null) {
            return ['kind' => 'unreachable', 'error' => self::clean($reply->error)];
        }
        $d = json_decode($reply->body, true);
        if (!is_array($d) || !is_bool($d['ok'] ?? null)) {
            return ['kind' => 'unreachable', 'error' => 'it answered HTTP ' . $reply->status . ' with something this game cannot read'];
        }
        if ($d['ok'] === false) {
            $reason = is_string($d['error'] ?? null) ? self::clean($d['error']) : '';
            return ['kind' => 'refused', 'error' => $reason !== '' ? $reason : 'HTTP ' . $reply->status];
        }
        $status = $d['status'] ?? null;
        if (!in_array($reply->status, [200, 201], true) || !is_string($status) || !in_array($status, self::STATUSES[$action], true)) {
            return ['kind' => 'unreachable', 'error' => 'it answered HTTP ' . $reply->status . ' with an answer this game does not know'];
        }
        $name = is_string($d['name'] ?? null) ? self::clean($d['name']) : '';
        return ['ok' => true, 'kind' => 'answered', 'status' => $status, 'name' => $name !== '' ? mb_substr($name, 0, 80) : null];
    }

    /** Text from the list as one plain line: no control or format characters (bidi overrides included), white space as single spaces, cut to ERROR_MAX. */
    private static function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = preg_replace('/[\p{C}\p{Z}]+/u', ' ', $text) ?? '';
        return mb_substr(trim($text), 0, self::ERROR_MAX);
    }
}
