<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Version;

/**
 * The game's listing for the game list (docs/GAME_LIST.md, format 1): a small JSON document built from the game's live
 * state on every request and answered at /.well-known/game-listing.json while the admin has the listing on
 * (GameListSettings). The engine never sends it anywhere: the list reads it.
 */
final class GameListing
{
    /** Where the listing is answered. */
    public const PATH = '/.well-known/game-listing.json';

    /** The version of the listing format. */
    public const FORMAT = 1;

    /** The engine's key in the list; it never changes (the list groups games by it). */
    public const ENGINE_KEY = 'realmforge';

    /** The JSON flags the listing is written with. */
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** Days back that count a player as active (`active_players`). */
    public const ACTIVE_DAYS = 7;

    /** The longest name the list takes. */
    private const NAME_MAX = 80;

    /**
     * @param array<string,mixed> $ruleset the running ruleset (key, name, family)
     * @param ?string $baseUrl the game's address with no closing slash (baseUrl()), or null when it is not known
     */
    public function __construct(
        private GameListSettings $settings,
        private FamilyGame $game,
        private array $ruleset,
        private Lang $lang,
        private Images $images,
        private Clock $clock,
        private ?string $baseUrl,
    ) {}

    /**
     * The game's public address: the `app.url` setting when it is a good address, otherwise the scheme and host of the request
     * (https when the request came over HTTPS, directly or through a proxy that says so). No closing slash. Null when neither is
     * usable: a bad `app.url`, or a host that is not a plain name with an optional port.
     * @param array<string,mixed> $config @param array<string,mixed> $server the request's server variables
     */
    public static function baseUrl(array $config, array $server): ?string
    {
        $set = trim((string)($config['app']['url'] ?? ''));
        if ($set !== '') {
            return GameListSettings::addressProblem($set) === null ? GameListSettings::normalizeAddress($set) : null;
        }
        $host = strtolower((string)($server['HTTP_HOST'] ?? ''));
        if (preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?(:\d{1,5})?$/', $host) !== 1) {
            return null;
        }
        return (Session::isHttps($server) ? 'https' : 'http') . '://' . $host;
    }

    /** The address the admin gives the list's join page, or leave page: `<list>/<action>?url=<game address, URL-encoded>`. */
    public static function link(string $listAddress, string $action, string $gameUrl): string
    {
        return $listAddress . '/' . $action . '?url=' . rawurlencode($gameUrl);
    }

    /**
     * The listing as it is now, or null while the game is not listed or its address is not known. Fields that are not set are
     * left out: `round` with no round running, `icon` with no favicon of the ruleset's own.
     * @return ?array<string,mixed>
     */
    public function build(): ?array
    {
        $values = $this->settings->get();
        if ($this->baseUrl === null || !$this->settings->listed($values)) {
            return null;
        }
        $round = $this->game->rounds()->current();
        $icon = $this->images->favicon();
        $listing = [
            'format' => self::FORMAT,
            'url' => $this->baseUrl,
            'name' => mb_substr((string)$this->ruleset['name'], 0, self::NAME_MAX),
            'description' => $values['description'],
            'language' => $this->lang->locale(),
            'engine' => ['key' => self::ENGINE_KEY, 'name' => 'RealmForge', 'version' => self::version()],
            'game' => ['key' => (string)$this->ruleset['key'], 'name' => (string)$this->ruleset['name'],
                'family' => (string)($this->ruleset['family'] ?? '')],
            'signup_open' => $this->game->signupOpen(),
        ] + $this->counts($values['show_players'], $values['show_active_players'], $round);
        if ($round !== null) {
            $listing['round'] = ['name' => $round['name'], 'starts_at' => self::time($round['starts_at']),
                'ends_at' => self::time($round['ends_at'])];
        }
        if ($icon !== null) {
            $listing['icon'] = $this->baseUrl . $icon;
        }
        $listing['updated_at'] = self::time($this->updatedAt($round));
        return $listing;
    }

    /** The listing as JSON, compact or pretty-printed, or null while there is none (build()). */
    public function json(bool $pretty = false): ?string
    {
        $listing = $this->build();
        return $listing === null ? null : json_encode($listing, self::JSON_FLAGS | ($pretty ? JSON_PRETTY_PRINT : 0) | JSON_THROW_ON_ERROR);
    }

    /**
     * When the listing's details last changed, as far as the engine can tell: the later of the time the admin saved the
     * listing's settings and the time the running round started (when it has). The time now when neither is known.
     * @param ?array{starts_at:int} $round
     */
    private function updatedAt(?array $round): int
    {
        $now = $this->clock->now();
        $times = array_filter([$this->settings->updatedAt(), $round !== null && $round['starts_at'] <= $now ? $round['starts_at'] : null],
            static fn(?int $t): bool => $t !== null);
        return $times === [] ? $now : max($times);
    }

    /**
     * `players` and `active_players`, each on its own: a whole number while the admin shows it, null while the admin hides it. With
     * no round both are 0. Active players are those who spent a turn in the last ACTIVE_DAYS days, and when both counts are sent the
     * active ones are never more than the players.
     * @param ?array{round_id:int} $round
     * @return array{players:?int, active_players:?int}
     */
    private function counts(bool $showPlayers, bool $showActive, ?array $round): array
    {
        if ($round === null) {
            return ['players' => $showPlayers ? 0 : null, 'active_players' => $showActive ? 0 : null];
        }
        $players = $showPlayers ? $this->game->playerCount($round['round_id']) : null;
        $active = $showActive ? $this->game->activePlayerCount($round['round_id'], $this->clock->now() - self::ACTIVE_DAYS * 86400) : null;
        if ($players !== null && $active !== null) {
            $active = min($players, $active);
        }
        return ['players' => $players, 'active_players' => $active];
    }

    /** The engine's version as MAJOR.MINOR.PATCH: a pre-release suffix such as -dev is left off. */
    private static function version(): string
    {
        return (string)preg_replace('/[-+].*$/', '', Version::VERSION);
    }

    /** A Unix time as ISO 8601 in UTC with a Z. */
    private static function time(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
