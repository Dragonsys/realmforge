<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The web paths of the game's own pages, as the running ruleset names them (docs/RULESETS.md#paths, docs/CORE_SPEC.md#game-paths).
 * The engine writes every game page by its engine path (`/empire`, `/empire/bank`, `/messages/3`); a ruleset's `paths` section
 * gives some of them another address (`'empire' => 'cart'` shows `/empire/bank` as `/cart/bank`). Every link, form action and
 * redirect to a game page goes through url(), so a page never names a path by hand.
 *
 * The map's keys and values are paths without a leading slash. The longest key that is a whole-segment prefix of a path wins,
 * and the rest of the path (placeholder values, a query string, a fragment) follows unchanged. A path no key starts is left as
 * it is, and so is anything that is not a path of this site (an https:// address, a relative link). With no map every path is
 * returned as given.
 *
 * The map is checked when the ruleset loads (Rulesets\RulesetSchema); this class trusts it.
 */
final class GamePaths
{
    /** A segment of a mapped path: lowercase letters, digits and dashes. */
    public const SEGMENT = '/^[a-z0-9-]+$/';

    /**
     * First segments a mapped path may not take, because the core, the admin, the API, the assets or the modules answer there.
     * (A module's pages sit under /m/<name>/, a ruleset class's pages under /r/<key>/: both are in the list, so no module route
     * can meet a mapped path.)
     */
    public const RESERVED = ['account', 'admin', 'api', 'assets', 'cron', 'favicon.ico', 'hall-of-fame', 'login', 'logout', 'm',
        'map', 'module', 'modules', 'news', 'privacy', 'public', 'r', 'rankings', 'register', 'round', 'ruleset', 'setup',
        'signup', 'site.webmanifest', 'theme.css', 'webcron.php', '.well-known'];

    /** @var array<string,string> engine path (no leading slash) => the ruleset's path */
    private array $map = [];
    /** @var list<array{0:list<string>, 1:list<string>}> segments of an engine path and of the ruleset's, longest engine path first */
    private array $forward = [];
    /** @var list<array{0:list<string>, 1:list<string>}> the same the other way round */
    private array $backward = [];

    /** @param array<string,string> $map as the ruleset's `paths` section gives it (RulesetInterface::paths()) */
    public function __construct(array $map = [])
    {
        foreach ($map as $from => $to) {
            $from = trim((string)$from, '/');
            $to = trim((string)$to, '/');
            if ($from !== '' && $to !== '' && $from !== $to) {
                $this->map[$from] = $to;
                $this->forward[] = [self::segments($from), self::segments($to)];
                $this->backward[] = [self::segments($to), self::segments($from)];
            }
        }
        self::longestFirst($this->forward);
        self::longestFirst($this->backward);
    }

    /** The paths of a game that renames none. */
    public static function none(): self
    {
        return new self();
    }

    /** True when the ruleset renames at least one path. */
    public function mapped(): bool
    {
        return $this->map !== [];
    }

    /** @return array<string,string> engine path => the ruleset's path (no leading slash, longest first) */
    public function map(): array
    {
        return $this->map;
    }

    /**
     * The ruleset's address for an engine path, such as /empire/offers/12/accept; a query string or fragment is kept. Anything
     * that does not start with one slash, or that no key of the map starts, comes back as given.
     */
    public function url(string $path): string
    {
        return self::rewrite($path, $this->forward);
    }

    /**
     * The engine path for an address of the ruleset (what url() turns into it), for a form's `back` field and the like. An
     * address that is not mapped, including an engine path itself, comes back as given.
     */
    public function engine(string $path): string
    {
        return self::rewrite($path, $this->backward);
    }

    /**
     * Whether two route patterns can answer the same request: they have as many segments, and in each place the segments are equal
     * or one of them is a {placeholder}. Used to check that the mapped routes stay apart.
     */
    public static function collides(string $a, string $b): bool
    {
        $x = self::segments($a);
        $y = self::segments($b);
        if (count($x) !== count($y)) {
            return false;
        }
        foreach ($x as $i => $segment) {
            if ($segment !== $y[$i] && !self::placeholder($segment) && !self::placeholder($y[$i])) {
                return false;
            }
        }
        return true;
    }

    /** Whether $path (a ruleset's value) is one or more valid segments joined by /, with no slash at either end. */
    public static function valid(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> the segments of a path, without the empty ones at its ends */
    public static function segments(string $path): array
    {
        $path = trim($path, '/');
        return $path === '' ? [] : explode('/', $path);
    }

    private static function placeholder(string $segment): bool
    {
        return strlen($segment) > 2 && $segment[0] === '{' && str_ends_with($segment, '}');
    }

    /** @param list<array{0:list<string>, 1:list<string>}> $rules */
    private static function longestFirst(array &$rules): void
    {
        usort($rules, static fn(array $a, array $b): int => count($b[0]) <=> count($a[0]));
    }

    /** @param list<array{0:list<string>, 1:list<string>}> $rules prefix and replacement, longest prefix first */
    private static function rewrite(string $url, array $rules): string
    {
        if ($rules === [] || !str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return $url;
        }
        $cut = strcspn($url, '?#');
        $segments = explode('/', substr($url, 1, $cut - 1));
        foreach ($rules as [$prefix, $to]) {
            if (array_slice($segments, 0, count($prefix)) === $prefix) {
                return '/' . implode('/', [...$to, ...array_slice($segments, count($prefix))]) . substr($url, $cut);
            }
        }
        return $url;
    }
}
